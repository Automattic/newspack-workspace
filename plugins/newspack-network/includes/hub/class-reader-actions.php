<?php
/**
 * Newspack Network Hub access to readers' records on the Nodes.
 *
 * @package Newspack
 */

namespace Newspack_Network\Hub;

use Newspack_Network\Crypto;
use Newspack_Network\Hub\Database\Orders as Orders_DB;
use Newspack_Network\Hub\Database\Subscriptions as Subscriptions_DB;
use Newspack_Network\Hub\Stores\Orders;
use Newspack_Network\Hub\Stores\Subscriptions;
use Newspack_Network\Hub\Stores\Woo_Item;
use Newspack_Network\Incoming_Events\Order_Changed;
use Newspack_Network\Incoming_Events\Subscription_Changed;
use Newspack_Network\Node\Reader_Actions_Endpoint;
use Newspack_Network\Site_Role;
use Newspack_Network\Utils\Network;
use WP_Error;

/**
 * Lets staff on the Hub see a reader's orders and subscriptions on the Nodes, and act on
 * them there.
 *
 * Other plugins call this class (Newspack Inbox does), so its public methods are an API.
 * A Node is named by its ID on the Hub. On a site that isn't a Hub there are no sites and
 * no records.
 */
class Reader_Actions {

	/**
	 * Seconds to wait for a Node. A refund waits for the payment provider.
	 */
	const TIMEOUT = 45;

	/**
	 * Seconds to wait for a Node to look something up.
	 */
	const LOOKUP_TIMEOUT = 5;

	/**
	 * Most orders, and most subscriptions, to read for one reader.
	 */
	const RECORD_LIMIT = 500;

	/**
	 * The Nodes.
	 *
	 * @return array{id: int, name: string, url: string}[]
	 */
	public static function get_sites(): array {
		if ( ! Site_Role::is_hub() ) {
			return [];
		}
		return array_map(
			fn( $node ) => [
				'id'   => (int) $node->get_id(),
				'name' => (string) ( $node->get_name() ? $node->get_name() : $node->get_url() ),
				'url'  => (string) $node->get_url(),
			],
			Nodes::get_all_nodes()
		);
	}

	/**
	 * Names of the abilities preview() and run() accept.
	 *
	 * @return string[]
	 */
	public static function get_abilities(): array {
		return Reader_Actions_Endpoint::ABILITIES;
	}

	/**
	 * A reader's orders and subscriptions on the Nodes, from the Hub's synced copies. The
	 * Hub's own are left out.
	 *
	 * @param string $email       The reader's email.
	 * @param int    $order_limit Most orders to return for each Node, newest first.
	 * @return array{orders: array[], subscriptions: array[]}
	 */
	public static function get_records( string $email, int $order_limit = 10 ): array {
		$records  = [
			'orders'        => [],
			'subscriptions' => [],
		];
		$site_ids = array_column( self::get_sites(), 'id' );
		if ( ! $site_ids || '' === $email ) {
			return $records;
		}
		foreach ( self::find( Orders_DB::POST_TYPE_SLUG, $email, $site_ids ) as $post_id ) {
			$order               = Orders::get_item( $post_id );
			$date                = $order->get_date_created();
			$records['orders'][] = self::describe( $order ) + [
				// Null for an order last synced before the Hub kept the date.
				'date' => $date ? $date : null,
			];
		}
		$records['orders'] = self::newest_per_site( $records['orders'], $order_limit );
		foreach ( self::find( Subscriptions_DB::POST_TYPE_SLUG, $email, $site_ids ) as $post_id ) {
			$subscription               = Subscriptions::get_item( $post_id );
			$next_payment_date          = $subscription->get_next_payment_date();
			$end_date                   = $subscription->get_end_date();
			$records['subscriptions'][] = self::describe( $subscription ) + [
				'products'          => array_map( fn( $product ) => (array) $product, $subscription->get_products() ),
				'next_payment_date' => $next_payment_date ? $next_payment_date : null,
				'end_date'          => $end_date ? $end_date : null,
				'billing_period'    => (string) $subscription->get_billing_period(),
				'billing_interval'  => (int) $subscription->get_billing_interval(),
			];
		}
		return $records;
	}

	/**
	 * What a money ability would do on a Node, for the operator to see before they
	 * confirm it.
	 *
	 * @param int    $site_id The Node.
	 * @param string $ability Ability name.
	 * @param array  $input   The ability's input.
	 * @return array|WP_Error The expectation to send back with run().
	 */
	public static function preview( int $site_id, string $ability, array $input ): array|WP_Error {
		$response = self::request(
			$site_id,
			[
				'operation' => Reader_Actions_Endpoint::OPERATION_PREVIEW,
				'ability'   => $ability,
				'input'     => $input,
				'operator'  => wp_get_current_user()->user_email,
			]
		);
		return is_wp_error( $response ) ? $response : (array) ( $response['expectation'] ?? [] );
	}

	/**
	 * Runs an ability on a Node, as the current user's account there.
	 *
	 * The Hub's copies of the records it changed are up to date when this returns.
	 *
	 * @param int    $site_id The Node.
	 * @param string $ability Ability name.
	 * @param array  $input   The ability's input. A user ID in it is ignored: pass `reader`.
	 * @param array  $options {
	 *     Optional.
	 *
	 *     @type string $reader          Email of the reader, for an ability that takes a user ID.
	 *     @type string $idempotency_key Money only: a repeated key returns the first result.
	 *     @type array  $expectation     Money only: what preview() returned.
	 * }
	 * @return mixed|WP_Error The ability's result.
	 */
	public static function run( int $site_id, string $ability, array $input, array $options = [] ) {
		$response = self::request(
			$site_id,
			array_intersect_key( $options, array_flip( [ 'reader', 'idempotency_key', 'expectation' ] ) ) + [
				'operation' => Reader_Actions_Endpoint::OPERATION_RUN,
				'ability'   => $ability,
				'input'     => $input,
				'operator'  => wp_get_current_user()->user_email,
			]
		);
		$answer   = is_wp_error( $response ) ? $response->get_error_data() : $response;
		self::store_changes( $site_id, is_array( $answer ) ? (array) ( $answer['changed'] ?? [] ) : [] );
		return is_wp_error( $response ) ? $response : ( $response['result'] ?? null );
	}

	/**
	 * The complimentary products a Node can grant. Works in the background too, where no
	 * one is signed in.
	 *
	 * @param int $site_id The Node.
	 * @return array{product_id: int, name: string}[]|WP_Error
	 */
	public static function get_complimentary_products( int $site_id ): array|WP_Error {
		$response = self::request( $site_id, [ 'operation' => Reader_Actions_Endpoint::OPERATION_COMPLIMENTARY_PRODUCTS ], self::LOOKUP_TIMEOUT );
		return is_wp_error( $response ) ? $response : (array) ( $response['products'] ?? [] );
	}

	/**
	 * What a Node knows about a reader that the Hub keeps no copy of. It asks the Node, so
	 * it can take LOOKUP_TIMEOUT seconds. Works in the background too, where no one is
	 * signed in.
	 *
	 * Orders are the most recent ones, newest first. Donation totals are one per currency,
	 * with `paid` before refunds, and cover the reader's 500 newest paid orders. Groups are those the reader belongs to and doesn't own.
	 *
	 * @param int    $site_id The Node.
	 * @param string $email   The reader's email.
	 * @return array{groups: array[], orders: array[], donation_totals: array[]}|WP_Error An
	 *               error means the details are unknown, not that the reader has none.
	 */
	public static function get_details( int $site_id, string $email ): array|WP_Error {
		$response = self::request(
			$site_id,
			[
				'operation' => Reader_Actions_Endpoint::OPERATION_READER_DETAILS,
				'reader'    => $email,
			],
			self::LOOKUP_TIMEOUT
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( ! isset( $response['groups'], $response['orders'], $response['donation_totals'] ) ) {
			return new WP_Error( 'newspack_network_incomplete_answer', __( 'The site gave an incomplete answer.', 'newspack-network' ), [ 'status' => 502 ] );
		}
		$node_url = ( new Node( $site_id ) )->get_url();
		$link     = fn( $record, $id_key ) => $record + [ 'edit_url' => $node_url . '/wp-admin/post.php?post=' . (int) $record[ $id_key ] . '&action=edit' ];
		return [
			'groups'          => array_map( fn( $group ) => $link( $group, 'subscription_id' ), $response['groups'] ),
			'orders'          => array_map( fn( $order ) => $link( $order, 'order_id' ), $response['orders'] ),
			'donation_totals' => $response['donation_totals'],
		];
	}

	/**
	 * The newest orders of each Node, newest first.
	 *
	 * The order in which the Hub received them says nothing: a backfill sends the newest
	 * first. An order without a date counts as older than any with one, and its ID on the
	 * Node decides between two of those.
	 *
	 * @param array[] $orders Orders.
	 * @param int     $limit  Most orders to keep for each Node.
	 * @return array[]
	 */
	private static function newest_per_site( array $orders, int $limit ): array {
		usort( $orders, fn( $a, $b ) => [ (string) $b['date'], $b['id'] ] <=> [ (string) $a['date'], $a['id'] ] );
		$kept = [];
		return array_values(
			array_filter(
				$orders,
				function ( $order ) use ( &$kept, $limit ) {
					$kept[ $order['site_id'] ] = ( $kept[ $order['site_id'] ] ?? 0 ) + 1;
					return $kept[ $order['site_id'] ] <= $limit;
				}
			)
		);
	}

	/**
	 * Finds a reader's synced items on the given Nodes.
	 *
	 * @param string $post_type The items' post type.
	 * @param string $email     The reader's email.
	 * @param int[]  $site_ids  The Nodes.
	 * @return int[]
	 */
	private static function find( string $post_type, string $email, array $site_ids ): array {
		$post_ids = get_posts(
			[
				'post_type'      => $post_type,
				'post_status'    => 'any',
				'posts_per_page' => self::RECORD_LIMIT,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'DESC',
				// A reader need not have an account on the Hub, so the author can't stand in for the email.
				'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'   => 'user_email',
						'value' => $email,
					],
					[
						'key'     => 'node_id',
						'value'   => $site_ids,
						'compare' => 'IN',
					],
				],
			]
		);
		_prime_post_caches( $post_ids, false );
		return $post_ids;
	}

	/**
	 * What orders and subscriptions have in common.
	 *
	 * @param Woo_Item $item The item.
	 * @return array
	 */
	private static function describe( Woo_Item $item ): array {
		return [
			'site_id'       => (int) $item->get_node()->get_id(),
			'id'            => (int) $item->get_remote_id(),
			'status'        => preg_replace( '/^' . preg_quote( Orders_DB::POST_STATUS_PREFIX, '/' ) . '/', '', (string) $item->get_status() ),
			'total'         => (string) $item->get_total(),
			'currency'      => (string) $item->get_currency(),
			'complimentary' => (bool) get_post_meta( $item->get_id(), 'is_complimentary', true ),
			'edit_url'      => (string) $item->get_edit_link(),
		];
	}

	/**
	 * Applies the records a Node says it changed to the Hub's copies. The events that
	 * report the same changes still arrive, and update the reader's access as well.
	 *
	 * @param int   $site_id The Node.
	 * @param array $changed The records, by type.
	 * @return void
	 */
	private static function store_changes( int $site_id, array $changed ): void {
		if ( ! $changed ) {
			return;
		}
		$url = ( new Node( $site_id ) )->get_url();
		foreach ( $changed['orders'] ?? [] as $order ) {
			( new Order_Changed( $url, $order, time() ) )->always_process_in_hub();
		}
		foreach ( $changed['subscriptions'] ?? [] as $subscription ) {
			( new Subscription_Changed( $url, $subscription, time() ) )->always_process_in_hub();
		}
	}

	/**
	 * Sends an encrypted message to a Node and returns its answer.
	 *
	 * @param int   $site_id The Node.
	 * @param array $message The message.
	 * @param int   $timeout Seconds to wait.
	 * @return array|WP_Error
	 */
	private static function request( int $site_id, array $message, int $timeout = self::TIMEOUT ): array|WP_Error {
		$site = current( array_filter( self::get_sites(), fn( $site ) => $site['id'] === $site_id ) );
		if ( ! $site ) {
			return new WP_Error( 'newspack_network_site_not_found', __( 'This site is not in the network.', 'newspack-network' ), [ 'status' => 404 ] );
		}
		$message['endpoint_id'] = Reader_Actions_Endpoint::ENDPOINT_ID;
		$message['timestamp']   = time();

		$nonce     = Crypto::generate_nonce();
		$encrypted = Crypto::encrypt_message( wp_json_encode( $message ), ( new Node( $site_id ) )->get_secret_key(), $nonce );
		if ( ! is_string( $encrypted ) ) {
			return self::error( $site, 'newspack_network_not_linked', __( 'The site is not linked to this one.', 'newspack-network' ), [ 'status' => 500 ] );
		}

		$response = Network::safe_peer_remote_post(
			untrailingslashit( $site['url'] ) . '/wp-json/newspack-network/v1' . Reader_Actions_Endpoint::ROUTE,
			[
				'timeout' => $timeout, // phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout -- a refund waits for the payment provider.
				'headers' => [ 'Content-Type' => 'application/json' ],
				'body'    => wp_json_encode(
					[
						'message' => $encrypted,
						'nonce'   => $nonce,
					]
				),
			]
		);

		if ( is_wp_error( $response ) && 'newspack_network_unsafe_peer_url' === $response->get_error_code() ) {
			return self::error( $site, 'newspack_network_unsafe_peer_url', __( 'Nothing ran, because the site\'s address could not be used. Check it in Network > Nodes.', 'newspack-network' ), [ 'status' => 502 ] );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code && is_array( $body ) ) {
			return $body;
		}
		if ( 'rest_no_route' === ( $body['code'] ?? '' ) ) {
			return self::error( $site, 'newspack_network_node_outdated', __( 'The site needs a newer version of the Newspack Network plugin.', 'newspack-network' ), [ 'status' => 501 ] );
		}
		if ( isset( $body['code'], $body['message'] ) && self::is_definite( $code, $body ) ) {
			return self::error( $site, (string) $body['code'], (string) $body['message'], (array) ( $body['data'] ?? [] ) + [ 'status' => $code ] );
		}
		if ( $code >= 300 && $code < 400 ) {
			return self::error( $site, 'newspack_network_node_redirects', __( 'Nothing ran, because the site\'s address redirects. Correct it in Network > Nodes.', 'newspack-network' ), [ 'status' => 502 ] );
		}
		// No answer, or one that isn't from the endpoint: the ability may have run.
		return self::error(
			$site,
			'newspack_network_no_answer',
			__( 'The site did not answer. If you were running an action, it may have gone through: check the record there before you try again.', 'newspack-network' ),
			[ 'status' => 502 ]
		);
	}

	/**
	 * Whether an error answer settles what happened on the Node. WordPress reports a crash
	 * as a server error in the same shape as any other, and an ability can crash after it
	 * moved money. So a server error counts only when the endpoint or an ability wrote it.
	 *
	 * @param int   $status The answer's HTTP status.
	 * @param array $body   The answer.
	 * @return bool
	 */
	private static function is_definite( int $status, array $body ): bool {
		return $status < 500 || isset( $body['data']['changed'] ) || str_starts_with( (string) $body['code'], 'newspack_' );
	}

	/**
	 * An error that names the site it came from.
	 *
	 * @param array  $site    The site.
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @param array  $data    Error data.
	 * @return WP_Error
	 */
	private static function error( array $site, string $code, string $message, array $data ): WP_Error {
		return new WP_Error( $code, $site['name'] . ': ' . $message, $data );
	}
}
