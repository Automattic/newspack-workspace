<?php
/**
 * Newspack Hub Woocommerce Generic Woo items store for orders and subscriptions
 *
 * @package Newspack
 */

namespace Newspack_Network\Hub\Stores;

use Newspack_Network\Debugger;
use Newspack_Network\Incoming_Events\Woo_Item_Changed;
use Newspack_Network\Utils\Network;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Class to handle Woocommerce Generic Woo items store for orders and subscriptions
 */
abstract class Woo_Store {
	/**
	 * Gets the post type slug
	 *
	 * @return string
	 */
	abstract protected static function get_post_type_slug();

	/**
	 * Gets the api endpoint prefix
	 *
	 * @return string
	 */
	abstract protected static function get_api_endpoint_prefix();

	/**
	 * Gets the name of the items class
	 *
	 * @return string
	 */
	abstract protected static function get_item_class();

	/**
	 * Gets the post status prefix
	 *
	 * @return string
	 */
	abstract protected static function get_post_status_prefix();

	/**
	 * Gets the post status for the database
	 *
	 * @param string $status The status slug.
	 * @return string The post status.
	 */
	public static function get_post_status_for_db( $status ) {
		if ( 0 === strpos( $status, static::get_post_status_prefix() ) ) {
			return $status;
		}
		return static::get_post_status_prefix() . $status;
	}

	/**
	 * Gets an item by its ID
	 *
	 * @param int $item_id The item ID.
	 * @return ?Woo_Item The Woo_Item object if the item is found.
	 */
	public static function get_item( $item_id ) {
		$item_class = __NAMESPACE__ . '\\' . static::get_item_class();
		$item       = new $item_class( $item_id );
		if ( $item->get_id() ) {
			return $item;
		}
	}

	/**
	 * Returns the local post ID for a given Woo_Item_Changed event.
	 *
	 * If there's no local post for the given Woo_Item_Changed event, creates one.
	 *
	 * @param Woo_Item_Changed $woo_item The Woo_Item_Changed event.
	 * @return int The local post ID.
	 */
	protected static function get_local_id( Woo_Item_Changed $woo_item ) {
		return self::find_local_id( $woo_item ) ?? self::create_item( $woo_item );
	}

	/**
	 * Returns the local post ID for a given Woo_Item_Changed event, if there is one.
	 *
	 * @param Woo_Item_Changed $woo_item The Woo_Item_Changed event.
	 * @return int|null
	 */
	protected static function find_local_id( Woo_Item_Changed $woo_item ): ?int {
		$stored = get_posts(
			[
				'post_type'      => static::get_post_type_slug(),
				'post_status'    => 'any',
				// Two sites can hold an item with the same ID.
				'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'   => 'remote_id',
						'value' => $woo_item->get_id(),
					],
					[
						'key'   => 'node_id',
						'value' => $woo_item->get_node_id(),
					],
				],
				'posts_per_page' => 1,
				'fields'         => 'ids',
			]
		);
		return $stored[0] ?? null;
	}

	/**
	 * Names the reader an item belongs to now, if it has moved since it was stored.
	 *
	 * Any event can be the first to name the new reader, as the move itself can arrive
	 * late or never. An event older than the last one stored names a reader who may no
	 * longer have the item, so it changes nothing.
	 *
	 * @param Woo_Item_Changed $woo_item The Woo_Item_Changed event.
	 * @param int              $local_id The local post ID.
	 * @param array            $update   The post update this store is about to make.
	 * @return array The post update, with the new reader as author if it moved.
	 */
	protected static function with_moved_reader( Woo_Item_Changed $woo_item, int $local_id, array $update ): array {
		// A backfill states the item as it is now, but carries its creation date.
		if ( '' !== $woo_item->get_status_before() ) {
			$timestamp = (int) $woo_item->get_timestamp();
			if ( $timestamp < (int) get_post_meta( $local_id, 'reader_as_of', true ) ) {
				return $update;
			}
			update_post_meta( $local_id, 'reader_as_of', $timestamp );
		}
		$email = (string) $woo_item->get_email();
		if ( 0 === strcasecmp( $email, (string) get_post_meta( $local_id, 'user_email', true ) ) ) {
			return $update;
		}
		$reader                = get_user_by( 'email', $email );
		$update['post_author'] = $reader ? $reader->ID : 0;
		update_post_meta( $local_id, 'user_email', $email );
		update_post_meta( $local_id, 'user_name', $woo_item->get_user_name() );
		return $update;
	}

	/**
	 * Creates a local post for a given Woo_Item_Changed event.
	 *
	 * @param Woo_Item_Changed $woo_item The Woo_Item_Changed event.
	 * @return int The local post ID.
	 */
	protected static function create_item( Woo_Item_Changed $woo_item ) {
		$woo_item_id = $woo_item->get_id();
		$user_id     = 0;
		$user        = get_user_by( 'email', $woo_item->get_email() );
		if ( $user instanceof \WP_User ) {
			$user_id = $user->ID;
		}
		$post_arr = [
			'post_type'   => static::get_post_type_slug(),
			'post_status' => static::get_post_status_for_db( $woo_item->get_status_after() ),
			'post_title'  => '#' . $woo_item_id,
			'post_author' => $user_id,
		];
		$post_id  = wp_insert_post( $post_arr );

		add_post_meta( $post_id, 'remote_id', $woo_item_id );
		add_post_meta( $post_id, 'node_id', $woo_item->get_node_id() );
		add_post_meta( $post_id, 'user_email', $woo_item->get_email() );
		add_post_meta( $post_id, 'user_name', $woo_item->get_user_name() );

		return $post_id;
	}

	/**
	 * Fetches Woo data from the API.
	 *
	 * Note that the format of the output can be slightly different if fetch_data_from_local_api is called.
	 * Objects inside arrays (like line_items) can be arrays, and meta data can be WC_Meta_Data objects.
	 *
	 * @param Woo_Item_Changed $woo_item The Woo_Item_Changed event.
	 * @return object The subscription data.
	 */
	protected static function fetch_data_from_api( Woo_Item_Changed $woo_item ) {
		if ( $woo_item->is_local() ) {
			return self::fetch_data_from_local_api( $woo_item );
		}

		$woo_item_id = $woo_item->get_id();

		$endpoint    = sprintf( '%s/wp-json/wc/v3/%s/%d', $woo_item->get_node()->get_url(), static::get_api_endpoint_prefix(), $woo_item_id );
		$endpoint_id = 'get-woo-' . static::get_api_endpoint_prefix();

		$response = Network::safe_peer_remote_get(
			$endpoint,
			[
				'headers' => $woo_item->get_node()->get_authorization_headers( $endpoint_id ),
			]
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			Debugger::log( 'API request failed' );
			return;
		}

		$body = wp_remote_retrieve_body( $response );

		return json_decode( $body );
	}

	/**
	 * Fetches data from the local API.
	 *
	 * @param Woo_Item_Changed $woo_item The Woo_Item_Changed event.
	 * @return object The subscription data.
	 */
	protected static function fetch_data_from_local_api( Woo_Item_Changed $woo_item ) {

		$woo_item_id = $woo_item->get_id();

		$endpoint = sprintf( '/wc/v3/%s/%d', static::get_api_endpoint_prefix(), $woo_item_id );

		$request = new WP_REST_Request(
			'GET',
			$endpoint
		);

		add_filter( 'woocommerce_rest_check_permissions', '__return_true' );
		$response = rest_get_server()->dispatch( $request );
		remove_filter( 'woocommerce_rest_check_permissions', '__return_true' );

		return (object) $response->get_data();
	}
}
