<?php
/**
 * Newspack Network Node endpoint for reader support work done from the Hub.
 *
 * @package Newspack
 */

namespace Newspack_Network\Node;

use Newspack_Network\Crypto;
use Newspack_Network\Debugger;
use Newspack_Network\Used_Nonces;
use Newspack_Network\Woocommerce\Events;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Lets the Hub cancel, refund, or change access on this Node, on behalf of someone
 * signed in to the Hub.
 *
 * The work is done by the Newspack plugin's reader abilities, as the account on this
 * Node with the same email. Someone with no account here, or without the needed
 * capability, is refused, so the Hub never grants more than they hold on this site.
 *
 * The other signed endpoints sign only a timestamp and an endpoint ID. This one takes
 * its whole request from the encrypted message, because the request can move money: an
 * intercepted signature can't be used with a different order or amount.
 */
class Reader_Actions_Endpoint {

	const ROUTE = '/reader-actions';

	/**
	 * Names this endpoint inside the encrypted message, so a message made for another
	 * one is never accepted here.
	 */
	const ENDPOINT_ID = 'reader-actions';

	const OPERATION_PREVIEW                = 'preview';
	const OPERATION_RUN                    = 'run';
	const OPERATION_COMPLIMENTARY_PRODUCTS = 'complimentary-products';
	const OPERATION_READER_DETAILS         = 'reader-details';

	const OPERATIONS = [
		self::OPERATION_PREVIEW,
		self::OPERATION_RUN,
		self::OPERATION_COMPLIMENTARY_PRODUCTS,
		self::OPERATION_READER_DETAILS,
	];

	/**
	 * Most orders to return with a reader's details. The reader ability returns no more.
	 */
	const DETAILS_ORDER_LIMIT = 50;

	/**
	 * How far apart the two sites' clocks can be, in seconds.
	 */
	const FRESHNESS = 60;

	/**
	 * The abilities the Hub can use here.
	 */
	const ABILITIES = [
		'newspack/refund-order',
		'newspack/refund-subscription',
		'newspack/cancel-subscription',
		'newspack/grant-access',
		'newspack/revoke-access',
		'newspack/send-password-reset',
		'newspack/request-email-change',
	];

	/**
	 * IDs of the orders and subscriptions the running ability changed.
	 *
	 * @var array{orders: array<int, true>, subscriptions: array<int, true>}
	 */
	private static array $changed = [
		'orders'        => [],
		'subscriptions' => [],
	];

	/**
	 * Runs the initialization.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
	}

	/**
	 * Registers the route.
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			'newspack-network/v1',
			self::ROUTE,
			[
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ __CLASS__, 'handle' ],
					// The encrypted message is the authentication; handle() opens it before anything else.
					'permission_callback' => '__return_true',
				],
			]
		);
	}

	/**
	 * Handles a request from the Hub.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle( WP_REST_Request $request ) {
		$message = self::open( $request );
		if ( is_wp_error( $message ) ) {
			Debugger::log( 'Reader action refused: ' . $message->get_error_message() );
			return $message;
		}
		if ( self::OPERATION_COMPLIMENTARY_PRODUCTS === $message['operation'] ) {
			return self::complimentary_products();
		}
		if ( self::OPERATION_READER_DETAILS === $message['operation'] ) {
			return self::reader_details( (string) ( $message['reader'] ?? '' ) );
		}

		$ability = self::ability( (string) ( $message['ability'] ?? '' ) );
		if ( is_wp_error( $ability ) ) {
			return $ability;
		}
		$operator = get_user_by( 'email', (string) ( $message['operator'] ?? '' ) );
		if ( ! $operator ) {
			return new WP_Error(
				'newspack_network_operator_not_found',
				__( 'You have no account on this site. Ask one of its administrators to add you with the same email.', 'newspack-network' ),
				[ 'status' => 403 ]
			);
		}

		$previous_user = get_current_user_id();
		wp_set_current_user( $operator->ID );
		try {
			return self::act( $message, $ability );
		} finally {
			wp_set_current_user( $previous_user );
		}
	}

	/**
	 * Decrypts and checks the message.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array|WP_Error
	 */
	private static function open( WP_REST_Request $request ): array|WP_Error {
		$nonce     = $request->get_param( 'nonce' );
		$decrypted = Crypto::decrypt_message( $request->get_param( 'message' ), Settings::get_secret_key(), $nonce );
		$message   = is_string( $decrypted ) ? json_decode( $decrypted, true ) : null;
		if ( ! is_array( $message ) || self::ENDPOINT_ID !== ( $message['endpoint_id'] ?? null ) ) {
			return new WP_Error( 'newspack-network-authentication-error', 'Invalid Signature', [ 'status' => 401 ] );
		}
		if ( ! is_int( $message['timestamp'] ?? null ) || abs( time() - $message['timestamp'] ) > self::FRESHNESS ) {
			return new WP_Error( 'newspack-network-authentication-error', 'Signature expired', [ 'status' => 401 ] );
		}
		if ( ! in_array( $message['operation'] ?? null, self::OPERATIONS, true ) ) {
			return new WP_Error( 'newspack_network_unknown_operation', 'Unknown operation', [ 'status' => 400 ] );
		}
		// Claimed last, so only a message that passed every other check uses up its nonce.
		if ( Used_Nonces::CLAIMED !== Used_Nonces::claim( $nonce ) ) {
			return new WP_Error( 'newspack-network-authentication-error', 'Signature already used', [ 'status' => 401 ] );
		}
		Used_Nonces::complete( $nonce );
		return $message;
	}

	/**
	 * The named ability, if the Hub can use it and this site has it.
	 *
	 * @param string $name Ability name.
	 * @return \WP_Ability|WP_Error
	 */
	private static function ability( string $name ) {
		if ( ! in_array( $name, self::ABILITIES, true ) ) {
			return new WP_Error( 'newspack_network_ability_not_allowed', 'The Hub cannot use this ability.', [ 'status' => 403 ] );
		}
		if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( $name ) ) {
			return new WP_Error(
				'newspack_network_ability_unavailable',
				__( 'This action is not available on this site. It may need WooCommerce or a newer version of the Newspack plugin.', 'newspack-network' ),
				[ 'status' => 501 ]
			);
		}
		return wp_get_ability( $name );
	}

	/**
	 * Previews or runs the ability as the current user.
	 *
	 * @param array       $message The opened message.
	 * @param \WP_Ability $ability The ability.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function act( array $message, $ability ) {
		$input = is_array( $message['input'] ?? null ) ? $message['input'] : [];
		// An approval or idempotency key is part of the message, never of the input.
		// The Hub names readers by email, because account IDs differ from site to site.
		unset( $input['approval_id'], $input['idempotency_key'], $input['user_id'] );
		if ( ! empty( $message['reader'] ) ) {
			$reader = get_user_by( 'email', (string) $message['reader'] );
			if ( ! $reader ) {
				return new WP_Error( 'newspack_network_reader_not_found', __( 'This reader has no account on this site.', 'newspack-network' ), [ 'status' => 404 ] );
			}
			$input['user_id'] = $reader->ID;
		}

		if ( self::OPERATION_PREVIEW === $message['operation'] ) {
			$expectation = self::expectation( $ability, $input );
			return is_wp_error( $expectation ) ? $expectation : new WP_REST_Response( [ 'expectation' => $expectation ] );
		}

		self::watch_changes();
		try {
			$result = self::run( $ability, $input, $message );
		} finally {
			self::unwatch_changes();
		}
		$changed = self::changed_records();
		if ( is_wp_error( $result ) ) {
			// A refund can go through before a later step fails, so an error also says what changed.
			$result->add_data( array_merge( [ 'status' => 400 ], (array) $result->get_error_data(), [ 'changed' => $changed ] ) );
			return $result;
		}
		return new WP_REST_Response(
			[
				'result'  => $result,
				'changed' => $changed,
			]
		);
	}

	/**
	 * Runs the ability.
	 *
	 * A money ability runs only if it would still do what the operator saw when they
	 * confirmed it. A repeated idempotency key skips that check, because the first run
	 * changed what a preview shows; the ability answers it from that first run.
	 *
	 * @param \WP_Ability $ability The ability.
	 * @param array       $input   Its input.
	 * @param array       $message The opened message.
	 * @return mixed|WP_Error
	 */
	private static function run( $ability, array $input, array $message ) {
		if ( ! self::moves_money( $ability ) ) {
			return $ability->execute( $input );
		}
		if ( ! class_exists( '\Newspack\Abilities\Approvals' ) || ! class_exists( '\Newspack\Abilities\Audit_Log' ) ) {
			return new WP_Error( 'newspack_network_ability_unavailable', __( 'This site needs a newer version of the Newspack plugin.', 'newspack-network' ), [ 'status' => 501 ] );
		}
		$key = (string) ( $message['idempotency_key'] ?? '' );
		if ( '' === $key ) {
			return new WP_Error( 'newspack_network_idempotency_key_required', 'A money action needs an idempotency key.', [ 'status' => 400 ] );
		}
		if ( ! \Newspack\Abilities\Audit_Log::find_by_key( $ability->get_name(), $key ) ) {
			$expectation = self::expectation( $ability, $input );
			if ( is_wp_error( $expectation ) ) {
				return $expectation;
			}
			if ( self::canonical_json( $expectation ) !== self::canonical_json( (array) ( $message['expectation'] ?? [] ) ) ) {
				return new WP_Error(
					'newspack_network_expectation_changed',
					__( 'Something changed since you reviewed this action, such as the amount left to refund. Review it again before you confirm.', 'newspack-network' ),
					[ 'status' => 409 ]
				);
			}
		}
		return \Newspack\Abilities\Approvals::approve_and_run( $ability->get_name(), $input, $key );
	}

	/**
	 * What a money ability will do, for the operator to see before they confirm it.
	 *
	 * @param \WP_Ability $ability The ability.
	 * @param array       $input   Its input.
	 * @return array|WP_Error
	 */
	private static function expectation( $ability, array $input ): array|WP_Error {
		if ( ! self::moves_money( $ability ) || ! method_exists( $ability, 'run_preflight' ) || ! method_exists( $ability, 'canonical_input' ) ) {
			return new WP_Error( 'newspack_network_no_preview', 'Only a money action has a preview.', [ 'status' => 400 ] );
		}
		$input = $ability->normalize_input( $input );
		$valid = is_wp_error( $input ) ? $input : $ability->validate_input( $input );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		if ( true !== $ability->check_permissions( $input ) ) {
			return new WP_Error( 'newspack_network_forbidden', __( 'Your account on this site cannot do this.', 'newspack-network' ), [ 'status' => 403 ] );
		}
		$expectation = $ability->run_preflight( $ability->canonical_input( (array) $input ) );
		return is_wp_error( $expectation ) ? $expectation : (array) $expectation;
	}

	/**
	 * Whether the ability moves money, so it runs only when someone approves it.
	 *
	 * @param \WP_Ability $ability The ability.
	 * @return bool
	 */
	private static function moves_money( $ability ): bool {
		$meta = (array) $ability->get_meta();
		return true === ( $meta['newspack']['needs_approval'] ?? null );
	}

	/**
	 * The complimentary products this site can grant. They name no reader, so no operator
	 * is needed: the Hub asks for them in the background too.
	 *
	 * @return WP_REST_Response
	 */
	private static function complimentary_products(): WP_REST_Response {
		$available = function_exists( 'wcs_get_subscription' ) && method_exists( '\Newspack\Abilities\Access_Abilities', 'execute_list_complimentary_products' );
		$listed    = $available ? \Newspack\Abilities\Access_Abilities::execute_list_complimentary_products() : [];
		return new WP_REST_Response( [ 'products' => $listed['products'] ?? [] ] );
	}

	/**
	 * What this site knows about a reader that the Hub keeps no copy of: the groups they
	 * belong to, their orders with the refunded amounts, and their donation totals.
	 *
	 * No operator is needed. The Hub asks in the background too, and it already holds a copy
	 * of every reader's orders and subscriptions on this site.
	 *
	 * @param string $email The reader's email.
	 * @return WP_REST_Response|WP_Error An error when this site can't tell, so that the Hub
	 *                                   never takes a failed lookup for a reader with nothing.
	 */
	private static function reader_details( string $email ): WP_REST_Response|WP_Error {
		if ( ! method_exists( '\Newspack\Abilities\Reader_Abilities', 'execute_list_orders' ) || ! method_exists( '\Newspack\Abilities\Access_Abilities', 'execute_get' ) ) {
			return new WP_Error( 'newspack_network_ability_unavailable', __( 'This site needs a newer version of the Newspack plugin.', 'newspack-network' ), [ 'status' => 501 ] );
		}
		$details = [
			'groups'          => [],
			'orders'          => [],
			'donation_totals' => [],
		];
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return new WP_REST_Response( $details );
		}

		$listed = \Newspack\Abilities\Reader_Abilities::execute_list_orders(
			[
				'email'           => $email,
				'limit'           => self::DETAILS_ORDER_LIMIT,
				'donation_totals' => true,
			]
		);
		if ( is_wp_error( $listed ) ) {
			return $listed;
		}
		$details['orders']          = $listed['orders'];
		$details['donation_totals'] = $listed['donation_totals']['by_currency'];

		// The orders were found, so an unknown reader here is a guest, who has no groups.
		$access = \Newspack\Abilities\Access_Abilities::execute_get( [ 'email' => $email ] );
		if ( is_wp_error( $access ) ) {
			return 'newspack_reader_not_found' === $access->get_error_code() ? new WP_REST_Response( $details ) : $access;
		}
		foreach ( $access['groups'] as $group ) {
			$subscription        = function_exists( 'wcs_get_subscription' ) ? wcs_get_subscription( $group['subscription_id'] ) : false;
			$details['groups'][] = $group + [
				'products' => $subscription ? array_values( array_map( fn( $item ) => (string) $item->get_name(), $subscription->get_items() ) ) : [],
			];
		}
		return new WP_REST_Response( $details );
	}

	/**
	 * Starts noting which orders and subscriptions change.
	 *
	 * @return void
	 */
	private static function watch_changes(): void {
		self::$changed = [
			'orders'        => [],
			'subscriptions' => [],
		];
		add_action( 'woocommerce_order_status_changed', [ __CLASS__, 'note_order' ] );
		add_action( 'woocommerce_order_refunded', [ __CLASS__, 'note_order' ] );
		add_action( 'woocommerce_subscription_status_changed', [ __CLASS__, 'note_subscription' ] );
	}

	/**
	 * Stops noting changes.
	 *
	 * @return void
	 */
	private static function unwatch_changes(): void {
		remove_action( 'woocommerce_order_status_changed', [ __CLASS__, 'note_order' ] );
		remove_action( 'woocommerce_order_refunded', [ __CLASS__, 'note_order' ] );
		remove_action( 'woocommerce_subscription_status_changed', [ __CLASS__, 'note_subscription' ] );
	}

	/**
	 * Notes a changed order.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function note_order( $order_id ): void {
		self::$changed['orders'][ (int) $order_id ] = true;
	}

	/**
	 * Notes a changed subscription.
	 *
	 * @param int $subscription_id Subscription ID.
	 * @return void
	 */
	public static function note_subscription( $subscription_id ): void {
		self::$changed['subscriptions'][ (int) $subscription_id ] = true;
	}

	/**
	 * The changed records as they are now, in the shape of the events that will report
	 * them. Those events reach the Hub a minute or more later, and the operator is looking
	 * at the result now.
	 *
	 * The empty previous status marks each as a statement of the current state, like a
	 * backfill, so it never outranks the events still to come.
	 *
	 * @return array{orders: array[], subscriptions: array[]}
	 */
	private static function changed_records(): array {
		$records = [
			'orders'        => [],
			'subscriptions' => [],
		];
		foreach ( array_keys( self::$changed['orders'] ) as $order_id ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
			if ( $order ) {
				$records['orders'][] = Events::item_changed( $order_id, '', $order->get_status(), $order );
			}
		}
		foreach ( array_keys( self::$changed['subscriptions'] ) as $subscription_id ) {
			$subscription = function_exists( 'wcs_get_subscription' ) ? wcs_get_subscription( $subscription_id ) : false;
			if ( $subscription ) {
				$records['subscriptions'][] = Events::subscription_changed( $subscription_id, '', $subscription->get_status(), $subscription );
			}
		}
		return $records;
	}

	/**
	 * JSON that compares equal after a trip through the Hub and a browser, which can
	 * reorder keys and turn `25.0` into `25`.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function canonical_json( $value ): string {
		$sort = static function ( $item ) use ( &$sort ) {
			if ( is_int( $item ) || is_float( $item ) ) {
				return (float) $item;
			}
			if ( ! is_array( $item ) ) {
				return $item;
			}
			$item = array_map( $sort, $item );
			if ( ! array_is_list( $item ) ) {
				ksort( $item );
			}
			return $item;
		};
		return (string) wp_json_encode( $sort( $value ) );
	}
}
