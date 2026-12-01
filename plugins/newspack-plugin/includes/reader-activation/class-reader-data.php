<?php
/**
 * Reader Activation Data Library Class.
 *
 * @package Newspack
 */

namespace Newspack;

use Newspack\Memberships;

require_once NEWSPACK_ABSPATH . 'includes/reader-activation/cli/class-sync-reader-data-cli.php';

defined( 'ABSPATH' ) || exit;

/**
 * Reader Data Class.
 */
final class Reader_Data {

	// Maximum number of items per user.
	const MAX_ITEMS = 100;

	// Scheduled follow-up check of a reader's newsletter subscription.
	const RECHECK_HOOK = 'newspack_reader_data_newsletter_recheck';

	// Seconds between newsletter checks a reader can request.
	const NEWSLETTER_CHECK_INTERVAL = 30;

	// Seconds before the follow-up check runs.
	const RECHECK_DELAY = 120;

	/**
	 * Reader activity to push.
	 *
	 * @var array
	 */
	private static $reader_activity = [];

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
		add_action( 'wp', [ __CLASS__, 'setup_reader_activity' ] );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'config_script' ] );
		add_action( 'init', [ __CLASS__, 'register_data_event_handlers' ] );
		add_filter( 'newspack_session_hydration_response', [ __CLASS__, 'add_reader_data_to_hydration' ], 10, 2 );
		add_action( self::RECHECK_HOOK, [ __CLASS__, 'handle_recheck' ], 10, 1 );
	}

	/**
	 * Add reader data items to the session hydration response.
	 *
	 * @param array $data    Hydration response data.
	 * @param int   $user_id The authenticated user's ID.
	 *
	 * @return array Filtered response data.
	 */
	public static function add_reader_data_to_hydration( $data, $user_id ) {
		$data['reader_data_items'] = self::get_data( $user_id );
		return $data;
	}

	/**
	 * Enumerate read-only keys.
	 *
	 * Server is the source of truth for these keys, and they
	 * shouldn't be written to or deleted by the client.
	 *
	 * This list is surfaced to the client as
	 * `newspack_reader_data.read_only_keys` to allow browser-side
	 * validation and more graceful error handling.
	 *
	 * Implemented in a filter hook to permit plugins to alter the list.
	 *
	 * @return string[] Names of read-only keys.
	 */
	public static function get_read_only_keys() {
		$keys = [
			'active_memberships',
			'active_subscriptions',
			'is_former_donor',
			'newsletter_subscribed_lists',
			'is_newsletter_subscriber',
		];

		// Contact pull writes these from the integration, so the browser must not.
		$keys = array_merge( $keys, Reader_Data_Trust::get_incoming_field_keys() );

		// is_donor is only read-only when the platform has a secure server-side
		// mechanism to manage donor status. Currently only WooCommerce has this
		// via the donation_new data event. Non-Woo platforms (RevEngine, other) rely
		// on client-side writes from the donor landing page.
		//
		// Note: when is_donor is NOT read-only, any authenticated reader can
		// set it via the REST API. This is an intentional trade-off — is_donor
		// is used for segmentation and analytics, not access control. Consumers
		// that need to distinguish server-verified from client-asserted donor
		// status should check Donations::has_server_side_donor_tracking().
		if ( Donations::has_server_side_donor_tracking() ) {
			$keys[] = 'is_donor';
		}

		/**
		 * Filters the list of read-only reader data keys.
		 *
		 * This list is used for both client-side configuration (via wp_localize_script)
		 * and server-side REST API enforcement. A key added here also becomes one that
		 * reader-data access rules trust (see Reader_Data_Trust::get_trusted_keys()).
		 * A callback relying on page-context conditionals (is_page, get_the_ID, etc.)
		 * therefore does not reach REST API enforcement, but does change which rules
		 * can match on the page where it applies.
		 *
		 * @param string[] $keys Names of read-only keys.
		 */
		return apply_filters( 'newspack_reader_data_read_only_keys', $keys );
	}

	/**
	 * Enumerate browser-only keys.
	 *
	 * These keys change on most page views and nothing on the server reads them,
	 * so sending them would cost a REST request per logged-in page view. The
	 * browser store never sends them, and never hydrates them, so a copy stored
	 * before a key became browser-only can't overwrite the browser's.
	 *
	 * `pageviews` is the Campaigns prompt-frequency counter, so a logged-in
	 * reader's prompt frequency counts per device, as an anonymous reader's
	 * always has.
	 *
	 * @return string[] Names of browser-only keys.
	 */
	public static function get_local_keys(): array {
		/**
		 * Filters the list of browser-only reader data keys.
		 *
		 * Only list a key nothing on the server reads: its stored value stops updating.
		 *
		 * @param string[] $keys Names of browser-only keys.
		 */
		$keys = apply_filters( 'newspack_reader_data_local_keys', [ 'pageviews', 'referrer' ] );
		// Removing a default leaves a gap in the keys, which would reach the
		// browser as a JSON object instead of a list and break the store.
		return array_values( (array) $keys );
	}

	/**
	 * Register all data event handlers.
	 */
	public static function register_data_event_handlers() {
		/* Update reader data items on data event dispatches */
		Data_Events::register_handler( [ __CLASS__, 'update_newsletter_subscribed_lists' ], 'newsletter_subscribed' );
		Data_Events::register_handler( [ __CLASS__, 'update_newsletter_subscribed_lists' ], 'newsletter_updated' );
		Data_Events::register_handler( [ __CLASS__, 'set_is_donor' ], 'donation_new' );
		Data_Events::register_handler( [ __CLASS__, 'set_is_former_donor' ], 'donation_subscription_cancelled' );
		Data_Events::register_handler( [ __CLASS__, 'update_active_subscriptions' ], 'product_subscription_changed' );
		Data_Events::register_handler( [ __CLASS__, 'update_active_memberships' ], 'membership_status_active' );
		Data_Events::register_handler( [ __CLASS__, 'update_active_memberships' ], 'membership_status_inactive' );
		Data_Events::register_handler( [ __CLASS__, 'check_newsletter_subscription' ], 'reader_logged_in' );
		Data_Events::register_handler( [ __CLASS__, 'check_product_subscriptions' ], 'reader_logged_in' );
		Data_Events::register_handler( [ __CLASS__, 'check_memberships' ], 'reader_logged_in' );
	}

	/**
	 * The browser store's configuration.
	 *
	 * @return array
	 */
	public static function get_config(): array {
		/**
		 * Filters the localStorage store item prefix.
		 *
		 * @param string $store_prefix Prefix.
		 */
		$store_prefix = apply_filters(
			'newspack_reader_data_store_prefix',
			sprintf( 'np_reader_%d_', \get_current_blog_id() )
		);

		$is_switched_session = self::is_switched_session();

		/**
		 * Allows for "temporary" reader data for things like previews.
		 * If true, the store will use sessionStorage instead of localStorage and
		 * skip hydration, which is why a switched session has its own flag: it
		 * must still hydrate the reader's stored data.
		 */
		$is_temporary = apply_filters( 'newspack_reader_data_store_is_temp_session', false );

		$config = [
			'store_prefix'        => $store_prefix,
			'is_temporary'        => (bool) $is_temporary,
			'is_switched_session' => $is_switched_session,
			'reader_activity'     => self::$reader_activity,
			'read_only_keys'      => self::get_read_only_keys(),
			'local_keys'          => self::get_local_keys(),
			'api_url'             => \get_rest_url( null, NEWSPACK_API_NAMESPACE . '/reader-data' ),
			'session_url'         => \get_rest_url( null, NEWSPACK_API_NAMESPACE . '/reader/session' ),
			'nonce_url'           => \admin_url( 'admin-ajax.php?action=' . Reader_Activation\Session_Hydration::NONCE_ACTION ),
		];

		if ( \is_user_logged_in() ) {
			$config = array_merge( $config, Reader_Activation\Session_Hydration::get_nonce_data() );
			$config['items'] = self::get_data( \get_current_user_id() );
		}

		return $config;
	}

	/**
	 * Add config to the data script.
	 */
	public static function config_script() {
		wp_localize_script( Reader_Activation::SCRIPT_HANDLE, 'newspack_reader_data', self::get_config() );
	}

	/**
	 * Register routes.
	 */
	public static function register_routes() {
		\register_rest_route(
			NEWSPACK_API_NAMESPACE,
			'/reader-data',
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'api_update_item' ],
				'permission_callback' => [ __CLASS__, 'permission_callback' ],
				'args'                => [
					'key'   => [
						'type' => 'string',
					],
					'value' => [
						'type' => 'string',
					],
					'items' => [
						'type'          => 'object',
						// Bounds one request's work. Core rejects a larger batch whole, and
						// the browser keeps every key of a rejected request pending, so this
						// must stay well above what one sync tick sends: a handful of keys.
						'maxProperties' => self::MAX_ITEMS,
					],
				],
			]
		);
		\register_rest_route(
			NEWSPACK_API_NAMESPACE,
			'/reader-data',
			[
				'methods'             => 'DELETE',
				'callback'            => [ __CLASS__, 'api_delete_item' ],
				'permission_callback' => [ __CLASS__, 'permission_callback' ],
				'args'                => [
					'key' => [
						'type' => 'string',
					],
				],
			]
		);
		\register_rest_route(
			NEWSPACK_API_NAMESPACE,
			'/reader-data/newsletter-check',
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'api_check_newsletter_subscription' ],
				'permission_callback' => [ __CLASS__, 'permission_callback' ],
				'args'                => [],
			]
		);
	}

	/**
	 * Whether an admin is browsing as this reader through the User Switching
	 * plugin. Such a session reads the reader's stored data but must never write
	 * it: the browser it runs in carries the admin's own history and device, so
	 * anything it computes describes the admin, not the reader.
	 *
	 * @return bool
	 */
	public static function is_switched_session(): bool {
		return function_exists( 'current_user_switched' ) && (bool) \current_user_switched();
	}

	/**
	 * Whether the current user can write reader data through the API.
	 *
	 * @return bool|WP_Error
	 */
	public static function permission_callback(): bool|\WP_Error {
		if ( ! \is_user_logged_in() ) {
			return false;
		}
		if ( self::is_switched_session() ) {
			return new \WP_Error(
				'newspack_reader_data_switched_session',
				__( 'Reader data cannot be changed while switched into this account.', 'newspack-plugin' ),
				[ 'status' => 403 ]
			);
		}
		return true;
	}

	/**
	 * Get the user meta key.
	 *
	 * @param string $key Key.
	 */
	public static function get_meta_key_name( $key ) {
		return 'newspack_reader_data_item_' . $key;
	}

	/**
	 * Get reader data.
	 *
	 * @param string $user_id User ID.
	 * @param string $key     Optional key to return.
	 *
	 * @return mixed Key data if provided, array of data or false if key not found.
	 */
	public static function get_data( $user_id, $key = '' ) {
		$user_keys = \get_user_meta( $user_id, 'newspack_reader_data_keys', true );
		if ( ! $user_keys ) {
			return ! empty( $key ) ? false : [];
		}

		if ( $key ) {
			if ( ! in_array( $key, $user_keys, true ) ) {
				return false;
			}
			return \get_user_meta( $user_id, self::get_meta_key_name( $key ), true );
		}

		$data = [];
		foreach ( $user_keys as $key ) {
			$data[ $key ] = \get_user_meta( $user_id, self::get_meta_key_name( $key ), true );
		}

		return $data;
	}

	/**
	 * Whether the reader's boolean data item is true.
	 *
	 * Booleans are stored JSON-encoded, so a false comes back from get_data() as
	 * the string "false", which PHP treats as true. This decodes it the way the
	 * browser store does, so a flag reads the same on both sides.
	 *
	 * @param int    $user_id User ID.
	 * @param string $key     Key.
	 *
	 * @return bool Whether the stored value decodes to a truthy value. False when the item was never set.
	 */
	public static function get_bool( int $user_id, string $key ): bool {
		$value = self::get_data( $user_id, $key );
		return is_string( $value ) && (bool) json_decode( $value );
	}

	/**
	 * The reader's last-known matching segment IDs (term IDs as strings), or [].
	 *
	 * Client-computed snapshot: a best-effort record of the reader's segment
	 * membership as of their last page view, written by the browser via the
	 * `matched_segments` reader-data item — not a live re-evaluation. Consumers
	 * must treat it as client-asserted.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return string[] Matching segment IDs, or [] when unknown/malformed.
	 */
	public static function get_matched_segments( int $user_id ): array {
		$raw = self::get_data( $user_id, 'matched_segments' );
		$ids = is_string( $raw ) ? json_decode( $raw, true ) : ( is_array( $raw ) ? $raw : [] );
		if ( ! is_array( $ids ) ) {
			return [];
		}
		// Client-asserted JSON: drop non-scalar members (e.g. a nested array in a
		// malformed `[[1,2],3]` payload) before stringifying, so a bad payload can't
		// raise an "Array to string conversion" warning or yield "Array" entries.
		return array_values( array_map( 'strval', array_filter( $ids, 'is_scalar' ) ) );
	}

	/**
	 * The reader's stored newsletter list IDs (as strings), or null when unknown.
	 *
	 * Null means the selection cannot be trusted: nothing was ever stored, or the
	 * stored value is not a plain JSON list. A list that lost its shape (a JSON
	 * object left by an earlier writer) may also have dropped later changes, so a
	 * consumer that publishes the selection, like the Newsletter Selection ESP
	 * field, must treat it as unknown rather than as a partial answer. The
	 * newsletter data event handler repairs such a value on the next change.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return string[]|null List IDs (possibly empty), or null when unknown.
	 */
	public static function get_newsletter_subscribed_lists( int $user_id ): ?array {
		$raw = self::get_data( $user_id, 'newsletter_subscribed_lists' );
		if ( false === $raw ) {
			return null;
		}
		$ids = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		// array_is_list() is PHP 8.1+ and the plugin's floor is 8.0.
		if ( ! is_array( $ids ) || $ids !== array_values( $ids ) ) {
			return null;
		}
		return array_values( array_map( 'strval', array_filter( $ids, 'is_scalar' ) ) );
	}

	/**
	 * The product IDs of the non-donation subscriptions the reader holds, or [].
	 *
	 * Holding means owning the subscription, being the recipient of a gift, or
	 * having a seat in an enabled group subscription. A gift's buyer does not hold
	 * it.
	 *
	 * The list is stored JSON-encoded, so once the reader's last subscription
	 * ends, get_data() returns the string "[]", which PHP treats as non-empty.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return array Product IDs. Empty when the reader has none, or the item was never set.
	 */
	public static function get_active_subscriptions( int $user_id ): array {
		return self::decode_item_list( self::get_data( $user_id, 'active_subscriptions' ) );
	}

	/**
	 * Decode a stored list-type reader data item (active_memberships,
	 * active_subscriptions) into an array of IDs.
	 *
	 * Values written through update_item() are JSON arrays, but legacy writers
	 * stored a bare scalar (`123`) or a comma-separated list (`123,456`) — the
	 * shapes the sync-memberships CLI produced before NPPM-3205. Recover those
	 * instead of letting a data event handler fatal on them: the handler then
	 * writes the list back through update_item(), repairing the stored value.
	 *
	 * @param mixed $value Stored item value.
	 *
	 * @return array List of IDs.
	 */
	private static function decode_item_list( mixed $value ): array {
		// A writer that handed update_user_meta() a real array gets it back
		// unserialized; pass it through rather than resetting the reader's list.
		if ( is_array( $value ) ) {
			return array_values( array_filter( $value, 'is_scalar' ) );
		}
		// Explicit empty-string check: a stored "0" is a value, not an absence,
		// matching the falsy-zero contract documented on validate_prepared_item().
		if ( ! is_string( $value ) || '' === $value ) {
			return [];
		}
		$decoded = json_decode( $value );
		if ( is_array( $decoded ) ) {
			return array_values( array_filter( $decoded, 'is_scalar' ) );
		}
		if ( is_numeric( $decoded ) ) {
			return [ $decoded ];
		}
		if ( preg_match( '/^\d+(,\d+)*$/', $value ) ) {
			return array_map( 'intval', explode( ',', $value ) );
		}
		return [];
	}

	/**
	 * Stringify and sanitize a value for storage.
	 *
	 * @param mixed $value Value.
	 *
	 * @return string|WP_Error The storable string, or error object if unencodable.
	 */
	private static function prepare_item_value( $value ) {
		if ( ! is_string( $value ) ) {
			$value = wp_json_encode( $value );
		}

		// A value that could not be JSON-encoded (e.g. NAN, a resource) is unusable.
		if ( false === $value ) {
			return new \WP_Error( 'invalid_value', __( 'Invalid value.', 'newspack' ), [ 'status' => 400 ] );
		}

		return sanitize_text_field( $value );
	}

	/**
	 * Read the reader's registered data keys.
	 *
	 * @param string $user_id User ID.
	 *
	 * @return string[] The reader's data keys.
	 */
	private static function get_item_keys( $user_id ) {
		$user_keys = \get_user_meta( $user_id, 'newspack_reader_data_keys', true );
		return $user_keys ? $user_keys : [];
	}

	/**
	 * Validate an already-prepared value against the per-reader key cap.
	 *
	 * Split from validate_item() so update_item() can reuse the value it
	 * prepared and the keys it read, instead of doing both twice.
	 *
	 * @param string   $user_id   User ID.
	 * @param string   $key       Key.
	 * @param string   $value     Prepared (stringified, sanitized) value.
	 * @param string[] $user_keys The reader's current data keys.
	 *
	 * @return true|WP_Error True if the write would be accepted, error object otherwise.
	 */
	private static function validate_prepared_item( $user_id, $key, $value, $user_keys ) {
		// Only an empty string is invalid. A falsy-but-meaningful scalar must
		// still store: a numeric zero JSON-encodes to the string "0", which PHP
		// treats as falsy, so a loose `! $value` check would reject legitimate
		// zero values (a donation count, a score). On the integrations pull path
		// that rejection is permanent — the reader fails every pull and is
		// re-enqueued indefinitely — so the value could never be stored.
		if ( '' === $value ) {
			return new \WP_Error( 'invalid_value', __( 'Invalid value.', 'newspack' ), [ 'status' => 400 ] );
		}

		$is_new_key = ! in_array( $key, $user_keys, true );

		// Read-only keys have no cap by default. Only the server writes them and
		// the browser cannot add to them, so they don't grow without bound, and a
		// refused write would leave a trusted key unset, which an exclusion rule
		// reads as passing. The read-only list is read only when the exemption
		// can matter: a new key for a reader already at the default cap.
		$at_default_cap    = $is_new_key && count( $user_keys ) >= self::MAX_ITEMS;
		$default_max_items = $at_default_cap && in_array( $key, self::get_read_only_keys(), true ) ? PHP_INT_MAX : self::MAX_ITEMS;

		/**
		 * Filter the maximum number of items per user.
		 *
		 * @param int    $max_items Maximum number of items. PHP_INT_MAX for a new
		 *                          read-only key once the reader holds MAX_ITEMS
		 *                          keys, MAX_ITEMS otherwise.
		 * @param int    $user_id   User ID.
		 * @param string $key       Key.
		 * @param string $value     Value.
		 */
		$max_items = apply_filters( 'newspack_reader_data_max_items', $default_max_items, $user_id, $key, $value );

		// The cap bounds how many keys a reader accumulates, so only a NEW key
		// can breach it — refreshing an already-stored item doesn't grow the
		// list. Enforcing it unconditionally would strand an at-cap reader:
		// their stored fields could never be updated again, and since a rejected
		// write is permanent-class on the pull path, every re-pull would fail
		// with no operator remedy short of deleting reader data.
		if ( $is_new_key && count( $user_keys ) >= $max_items ) {
			return new \WP_Error( 'too_many_items', __( 'Too many items.', 'newspack' ), [ 'status' => 400 ] );
		}

		return true;
	}

	/**
	 * Whether a reader data item would be accepted by update_item().
	 *
	 * Both rejection causes are deterministic and depend only on the value and
	 * the reader's key list, so callers that preview writes — the integrations
	 * backfill dry-run — can report them without persisting.
	 *
	 * @param string   $user_id      User ID.
	 * @param string   $key          Key.
	 * @param mixed    $value        Value.
	 * @param string[] $pending_keys Optional. Keys an in-progress preview has already
	 *                               accepted but not persisted, so a batch of new keys
	 *                               is validated against the count it would really
	 *                               reach. These join the reader's stored keys for both
	 *                               the cap count and the membership test, so a caller
	 *                               must only pass keys this method already accepted —
	 *                               passing a key that would not fit reports a write
	 *                               that would really be rejected. Nothing is persisted
	 *                               here, so a bad value misreports rather than
	 *                               corrupts. Default empty.
	 *
	 * @return true|WP_Error True if the write would be accepted, error object otherwise.
	 */
	public static function validate_item( $user_id, $key, $value, $pending_keys = [] ) {
		$value = self::prepare_item_value( $value );
		if ( \is_wp_error( $value ) ) {
			return $value;
		}

		$user_keys = self::get_item_keys( $user_id );
		if ( ! empty( $pending_keys ) ) {
			$user_keys = array_values( array_unique( array_merge( $user_keys, $pending_keys ) ) );
		}

		return self::validate_prepared_item( $user_id, $key, $value, $user_keys );
	}

	/**
	 * Update reader data item.
	 *
	 * @param string $user_id User ID.
	 * @param string $key     Key.
	 * @param string $value   Value.
	 * @param bool   $server_written Whether the server is the source of the value. False for values relayed from a client.
	 *
	 * @return true|WP_Error True on success, error object on failure.
	 */
	public static function update_item( $user_id, $key, $value, bool $server_written = true ) {
		$value = self::prepare_item_value( $value );
		if ( \is_wp_error( $value ) ) {
			return $value;
		}

		$user_keys = self::get_item_keys( $user_id );

		$is_valid = self::validate_prepared_item( $user_id, $key, $value, $user_keys );
		if ( \is_wp_error( $is_valid ) ) {
			return $is_valid;
		}

		if ( ! in_array( $key, $user_keys, true ) ) {
			$user_keys[] = $key;
			\update_user_meta( $user_id, 'newspack_reader_data_keys', $user_keys );
		}

		\update_user_meta( $user_id, self::get_meta_key_name( $key ), $value );
		if ( $server_written ) {
			Reader_Data_Trust::set_mark( (int) $user_id, $key );
		} else {
			Reader_Data_Trust::clear_mark( (int) $user_id, $key );
		}

		/**
		 * Fires after a reader data item is updated.
		 *
		 * @param int    $user_id User ID.
		 * @param string $key     Key.
		 * @param string $value   Value.
		 */
		do_action( 'newspack_reader_data_updated', $user_id, $key, $value );
		return true;
	}

	/**
	 * Delete user data item.
	 *
	 * @param string $user_id User ID.
	 * @param string $key     Key.
	 */
	private static function delete_item( $user_id, $key ) {
		$user_keys = \get_user_meta( $user_id, 'newspack_reader_data_keys', true );
		if ( ! $user_keys ) {
			$user_keys = [];
		}
		if ( in_array( $key, $user_keys, true ) ) {
			$user_keys = array_diff( $user_keys, [ $key ] );
			\update_user_meta( $user_id, 'newspack_reader_data_keys', $user_keys );
		}
		\delete_user_meta( $user_id, self::get_meta_key_name( $key ) );
		Reader_Data_Trust::clear_mark( (int) $user_id, $key );

		/**
		 * Fires after a reader data item is deleted.
		 *
		 * @param int         $user_id User ID.
		 * @param string      $key     Key.
		 * @param string|null $value   Value. Null when the item is deleted.
		 */
		do_action( 'newspack_reader_data_updated', $user_id, $key, null );
		return true;
	}

	/**
	 * API callback to update an item, or a batch of items.
	 *
	 * @param WP_REST_Request $request Request object.
	 *
	 * @return WP_REST_Response
	 */
	public static function api_update_item( $request ) {
		$items = $request->get_param( 'items' );
		if ( null !== $items ) {
			return self::api_update_items( $items );
		}
		$key   = $request->get_param( 'key' );
		$value = $request->get_param( 'value' );
		if ( ! $key || ! $value ) {
			return new \WP_Error( 'invalid_params', __( 'Invalid parameters.', 'newspack' ), [ 'status' => 400 ] );
		}
		if ( in_array( $key, self::get_read_only_keys(), true ) ) {
			return new \WP_Error( 'read_only_key', __( 'This key is read-only.', 'newspack' ), [ 'status' => 403 ] );
		}
		// Value must be a valid stringified JSON.
		if ( null === json_decode( $value ) ) {
			return new \WP_Error( 'invalid_value', __( 'Invalid value.', 'newspack' ), [ 'status' => 400 ] );
		}
		$res = self::update_item( \get_current_user_id(), $key, $value, false );
		if ( \is_wp_error( $res ) ) {
			return $res;
		}
		return new \WP_REST_Response( [ 'success' => true ] );
	}

	/**
	 * Apply a batch of item writes, as the browser store sends every pending key
	 * in one request. A null value deletes the key.
	 *
	 * Keys are applied independently and rejections are reported per key in a
	 * successful response. A rejected key stays pending in the browser, so failing
	 * the whole batch would hold every other key back on each page load.
	 *
	 * @param mixed $items Map of keys to stringified JSON values; a null value deletes its key.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	private static function api_update_items( mixed $items ): \WP_REST_Response|\WP_Error {
		if ( ! is_array( $items ) || empty( $items ) ) {
			return new \WP_Error( 'invalid_params', __( 'Invalid parameters.', 'newspack' ), [ 'status' => 400 ] );
		}
		$user_id        = \get_current_user_id();
		$read_only_keys = self::get_read_only_keys();
		$errors         = [];
		foreach ( $items as $key => $value ) {
			$key = (string) $key;
			if ( '' === $key ) {
				$errors[ $key ] = 'invalid_params';
			} elseif ( in_array( $key, $read_only_keys, true ) ) {
				$errors[ $key ] = 'read_only_key';
			} elseif ( null === $value ) {
				self::delete_item( $user_id, $key );
			} elseif ( ! is_string( $value ) || null === json_decode( $value ) ) {
				$errors[ $key ] = 'invalid_value';
			} else {
				$result = self::update_item( $user_id, $key, $value, false );
				if ( \is_wp_error( $result ) ) {
					$errors[ $key ] = $result->get_error_code();
				}
			}
		}
		return new \WP_REST_Response(
			[
				'success' => true,
				'errors'  => (object) $errors,
			]
		);
	}

	/**
	 * API callback to delete an item.
	 *
	 * @param WP_REST_Request $request Request object.
	 *
	 * @return WP_REST_Response
	 */
	public static function api_delete_item( $request ) {
		$key = $request->get_param( 'key' );
		if ( ! $key ) {
			return new \WP_Error( 'invalid_params', __( 'Invalid parameters.', 'newspack' ), [ 'status' => 400 ] );
		}
		if ( in_array( $key, self::get_read_only_keys(), true ) ) {
			return new \WP_Error( 'read_only_key', __( 'This key is read-only.', 'newspack' ), [ 'status' => 403 ] );
		}
		self::delete_item( \get_current_user_id(), $key );
		return new \WP_REST_Response( [ 'success' => true ] );
	}

	/**
	 * API callback to check the current reader's newsletter subscription with
	 * the newsletter provider. The request carries nothing: the stored value
	 * comes only from the provider's answer.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function api_check_newsletter_subscription() {
		$user_id = \get_current_user_id();
		if ( ! self::claim_newsletter_check( $user_id ) ) {
			return new \WP_Error( 'rate_limited', __( 'Please wait before checking again.', 'newspack-plugin' ), [ 'status' => 429 ] );
		}

		self::refresh_newsletter_subscription_and_recheck( $user_id );

		$stored = self::get_data( $user_id, 'is_newsletter_subscriber' );
		return new \WP_REST_Response(
			[
				'items' => [
					'is_newsletter_subscriber' => false === $stored ? null : $stored,
				],
			]
		);
	}

	/**
	 * Claim the reader's newsletter check slot, which the REST route and the
	 * third-party signup hooks share, so one form submit reaching both asks the
	 * provider once.
	 *
	 * The slot is taken before the lookup runs, which keeps back-to-back calls from
	 * both reaching the provider. It is not an atomic lock: two requests reading
	 * the transient at the same moment can both claim it.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool Whether the slot was free and is now claimed.
	 */
	public static function claim_newsletter_check( int $user_id ): bool {
		$transient_key = 'newspack_reader_data_nl_check_' . $user_id;
		if ( false !== \get_transient( $transient_key ) ) {
			return false;
		}
		\set_transient( $transient_key, time(), self::NEWSLETTER_CHECK_INTERVAL );
		return true;
	}

	/**
	 * Check a reader's newsletter subscription, and queue a follow-up check
	 * when the provider could be asked but did not show a subscription. A
	 * provider can lag behind a signup form.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool|null Whether the reader is subscribed, or null when it could not be checked.
	 */
	public static function refresh_newsletter_subscription_and_recheck( int $user_id ): ?bool {
		$is_subscriber = self::refresh_newsletter_subscription( $user_id );
		// Where no lookup can run, a follow-up check could only fail the same way.
		if ( true !== $is_subscriber && self::can_check_newsletter_subscription() ) {
			self::schedule_recheck( $user_id );
		}
		return $is_subscriber;
	}

	/**
	 * Whether the newsletter provider can be asked for a reader's lists.
	 *
	 * @return bool
	 */
	public static function can_check_newsletter_subscription(): bool {
		if ( ! class_exists( '\Newspack_Newsletters' ) || ! class_exists( '\Newspack_Newsletters_Subscription' ) ) {
			return false;
		}
		if ( ! \Newspack_Newsletters::is_service_provider_configured() ) {
			return false;
		}
		return \Newspack_Newsletters_Subscription::has_subscription_management();
	}

	/**
	 * Queue one follow-up check of the reader's newsletter subscription. Does
	 * nothing when one is already queued.
	 *
	 * @param int $user_id User ID.
	 */
	public static function schedule_recheck( int $user_id ): void {
		if ( \wp_next_scheduled( self::RECHECK_HOOK, [ $user_id ] ) ) {
			return;
		}
		\wp_schedule_single_event( time() + self::RECHECK_DELAY, self::RECHECK_HOOK, [ $user_id ] );
	}

	/**
	 * Run a queued follow-up check.
	 *
	 * @param int $user_id User ID.
	 */
	public static function handle_recheck( $user_id ): void {
		self::refresh_newsletter_subscription( (int) $user_id );
	}

	/**
	 * Check a reader's newsletter subscription with the newsletter provider and
	 * store the result.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool|null Whether the reader is subscribed, or null when it could not be checked.
	 */
	public static function refresh_newsletter_subscription( int $user_id ): ?bool {
		if ( ! self::can_check_newsletter_subscription() ) {
			return null;
		}
		$user = \get_userdata( $user_id );
		if ( ! $user || empty( $user->user_email ) ) {
			return null;
		}
		return self::store_newsletter_subscription( $user_id, $user->user_email );
	}

	/**
	 * Look up the email's lists with the newsletter provider and store them for
	 * the reader.
	 *
	 * @param int    $user_id User ID.
	 * @param string $email   Email address to look up.
	 *
	 * @return bool|null Whether the reader is subscribed, or null when the lookup failed.
	 */
	private static function store_newsletter_subscription( int $user_id, string $email ): ?bool {
		$subscribed_lists = \Newspack_Newsletters_Subscription::get_contact_lists( $email );
		if ( is_wp_error( $subscribed_lists ) || ! is_array( $subscribed_lists ) ) {
			return null;
		}
		// The providers answer [] for a failed contact lookup as well as for a
		// contact on no lists. Only trust an empty read when the contact itself
		// is readable; otherwise a transient ESP error would store "unsubscribed
		// from everything" and the next sync would push that to the ESP. The
		// second lookup only happens for readers on no lists. A contact that
		// does not exist is treated like one that could not be read, so a reader
		// deleted at the ESP keeps their stored lists: the conservative side,
		// since a blank pushed by mistake cannot be recovered. Known gap:
		// ActiveCampaign fetches the lists in a second request and answers []
		// when that one fails, which this check cannot tell from a real empty.
		if ( empty( $subscribed_lists ) && is_wp_error( \Newspack_Newsletters_Subscription::get_contact_data( $email ) ) ) {
			return null;
		}
		$is_subscriber = ! empty( $subscribed_lists );
		self::update_item( $user_id, 'is_newsletter_subscriber', $is_subscriber );
		self::update_item( $user_id, 'newsletter_subscribed_lists', wp_json_encode( $subscribed_lists ) );
		return $is_subscriber;
	}

	/**
	 * Keep the reader's newsletter lists in step with the newsletter data events.
	 *
	 * `lists` (newsletter_subscribed) and `lists_added` (newsletter_updated)
	 * both mean "now on these lists": subscribe() is additive at the ESP and
	 * fires for contacts that already exist, so neither replaces the stored
	 * set. The result is always re-indexed, because array_diff() keeps keys and
	 * a keyed array encodes as a JSON object that get_newsletter_subscribed_lists()
	 * does not accept as a list. A value an earlier removal left in that shape
	 * (`{"1":"list-2"}`) still carries the IDs as its values, so it is decoded
	 * as an array and repaired here rather than reset.
	 *
	 * A removal-only event for a reader with no known stored set records
	 * nothing. "No longer on X" says nothing about the other lists, while a
	 * stored empty list means "on no lists", which the Newsletter Selection
	 * field publishes as a blank value over whatever the ESP holds. A reader on
	 * a list at the ESP with nothing stored here (an account that predates the
	 * item, or a subscription made at the ESP) reaches this path when they
	 * leave that list. The selection stays unknown until a login or a subscribe
	 * event establishes it.
	 *
	 * @param int   $timestamp Timestamp.
	 * @param array $data      Data.
	 */
	public static function update_newsletter_subscribed_lists( $timestamp, $data ) {
		if ( ! isset( $data['user_id'] ) ) {
			return;
		}
		// Payload entries are held to the same shape as the stored value: a
		// nested array would reach array_diff() and raise a notice.
		$as_list = static fn( $lists ) => is_array( $lists ) ? array_filter( $lists, 'is_scalar' ) : [];
		$added   = array_merge( $as_list( $data['lists'] ?? null ), $as_list( $data['lists_added'] ?? null ) );
		$removed = $as_list( $data['lists_removed'] ?? null );
		if ( empty( $added ) && empty( $removed ) ) {
			return;
		}
		$stored = self::get_data( $data['user_id'], 'newsletter_subscribed_lists' );
		$stored = is_string( $stored ) ? json_decode( $stored, true ) : $stored;
		if ( empty( $added ) && ! is_array( $stored ) ) {
			return;
		}
		$lists = array_values( array_unique( array_merge( array_diff( $as_list( $stored ), $removed ), $added ) ) );
		self::update_item( $data['user_id'], 'is_newsletter_subscriber', ! empty( $lists ) );
		self::update_item( $data['user_id'], 'newsletter_subscribed_lists', wp_json_encode( $lists ) );
	}

	/**
	 * Set the user as a donor.
	 *
	 * @param int   $timestamp Timestamp.
	 * @param array $data      Data.
	 */
	public static function set_is_donor( $timestamp, $data ) {
		self::update_item( $data['user_id'], 'is_donor', true );
		self::update_item( $data['user_id'], 'is_former_donor', false );
	}

	/**
	 * Set the user as a former donor.
	 *
	 * Cancelling one recurring donation doesn't end a reader's other donations, so
	 * `is_donor` takes the status recomputed from their orders where the platform
	 * can compute one. Elsewhere it is `false`, as the event implies.
	 *
	 * @param int   $timestamp Timestamp.
	 * @param array $data      Data.
	 */
	public static function set_is_former_donor( $timestamp, $data ) {
		$user_id = (int) $data['user_id'];
		// One handler request can run several queued events, so a status cached
		// before this cancellation could be stale.
		Donations::reset_donor_status_cache( $user_id );
		$is_donor = Donations::compute_is_donor( $user_id );
		self::update_item( $data['user_id'], 'is_donor', is_bool( $is_donor ) ? $is_donor : false );
		self::update_item( $data['user_id'], 'is_former_donor', true );
	}

	/**
	 * Setup reader activity for push.
	 */
	public static function setup_reader_activity() {
		self::$reader_activity = [];

		/**
		 * Article view activity.
		 */
		if ( is_singular( 'post' ) ) {
			global $post;
			$activity = [
				'action' => 'article_view',
				'data'   => [
					'post_id'    => get_the_ID(),
					'permalink'  => get_permalink(),
					'categories' => wp_get_post_categories( get_the_ID(), [ 'fields' => 'ids' ] ),
					'tags'       => wp_get_post_tags( get_the_ID(), [ 'fields' => 'ids' ] ),
					'author'     => $post->post_author,
				],
			];

			/**
			 * Filters the 'article_view' reader activity.
			 *
			 * @param array $activity Activity.
			 */
			$activity = apply_filters( 'newspack_reader_activity_article_view', $activity );

			// Allow the filter to short-circuit the activity.
			if ( ! empty( $activity ) ) {
				self::$reader_activity[] = $activity;
			}
		}

		/**
		 * Filter the reader activity to push to the client.
		 *
		 * @param array $reader_activity Reader activity.
		 */
		self::$reader_activity = apply_filters( 'newspack_reader_activity', self::$reader_activity );
	}

	/**
	 * Data event handler to check if the user is subscribed to a newsletter and
	 * set the data item.
	 *
	 * @param int   $timestamp Timestamp.
	 * @param array $data      Data.
	 */
	public static function check_newsletter_subscription( $timestamp, $data ) {
		if ( empty( $data['user_id'] ) || empty( $data['email'] ) ) {
			return;
		}
		if ( ! class_exists( '\Newspack_Newsletters' ) || ! class_exists( '\Newspack_Newsletters_Subscription' ) ) {
			return;
		}
		// Looks up the email the login event carries, not the one on the user record.
		self::store_newsletter_subscription( (int) $data['user_id'], (string) $data['email'] );
	}

	/**
	 * Data event handler for `product_subscription_changed`: update the
	 * `active_subscriptions` lists the change affects. See
	 * Active_Subscriptions_Reader_Data::handle_product_subscription_changed().
	 *
	 * This method stays because Data_Events stores its callable in the Action
	 * Scheduler args of a failed handler's retry, and drops a queued retry whose
	 * handler is no longer callable.
	 *
	 * @param int   $timestamp Timestamp.
	 * @param array $data      Data.
	 */
	public static function update_active_subscriptions( $timestamp, $data ) {
		Active_Subscriptions_Reader_Data::handle_product_subscription_changed( (array) $data );
	}

	/**
	 * Data event handler to recompute a user's `active_subscriptions` list on
	 * login, so a subscription that ended without an event (an edit made in the
	 * database, or a gift's recipient being cleared) stops being listed. See
	 * Active_Subscriptions_Reader_Data::refresh().
	 *
	 * @param int   $timestamp Timestamp.
	 * @param array $data      Data.
	 */
	public static function check_product_subscriptions( $timestamp, $data ) {
		if ( empty( $data['user_id'] ) || empty( $data['email'] ) ) {
			return;
		}

		Active_Subscriptions_Reader_Data::refresh( (int) $data['user_id'] );
	}

	/**
	 * Data event handler to update a user's list of active memberships.
	 *
	 * @param int   $timestamp Timestamp.
	 * @param array $data      Data.
	 */
	public static function update_active_memberships( $timestamp, $data ) {
		if ( empty( $data['user_id'] ) || empty( $data['plan_id'] ) ) {
			return;
		}

		$active_memberships = self::decode_item_list( self::get_data( $data['user_id'], 'active_memberships' ) );
		if ( ! isset( $data['status_after'] ) || in_array( $data['status_after'], Memberships::$active_statuses, true ) ) {
			$active_memberships[] = $data['plan_id'];
		} else {
			$active_memberships = array_values( array_diff( $active_memberships, [ $data['plan_id'] ] ) );
		}

		$active_memberships = array_values( array_unique( $active_memberships ) );
		self::update_item( $data['user_id'], 'active_memberships', $active_memberships );
	}

	/**
	 * Data event handler to check if the user has active memberships and
	 * set the data item on login.
	 *
	 * @param int   $timestamp Timestamp.
	 * @param array $data      Data.
	 */
	public static function check_memberships( $timestamp, $data ) {
		if ( empty( $data['user_id'] ) || empty( $data['email'] ) ) {
			return;
		}

		if ( ! class_exists( 'WC_Memberships' ) || ! function_exists( 'wc_memberships_get_user_memberships' ) ) {
			return;
		}

		$active_memberships = \wc_memberships_get_user_memberships( $data['user_id'], [ 'status' => Memberships::$active_statuses ] );
		if ( empty( $active_memberships ) ) {
			return;
		}

		$membership_plans = [];
		foreach ( $active_memberships as $membership ) {
			$membership_plans[] = $membership->get_plan_id();
		}
		$membership_plans = array_values( array_unique( $membership_plans ) );
		self::update_item( $data['user_id'], 'active_memberships', $membership_plans );
	}

	/**
	 * Compute the reader's active membership plan IDs from WooCommerce Memberships.
	 *
	 * Lists stored before the server marked its writes are only rewritten at the
	 * reader's next login or membership change, so reader-data rules recompute
	 * them here instead of failing paying members until then.
	 *
	 * When the stored list holds the same plans, it is returned as stored, so a
	 * rule written against its exact form keeps matching.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return array<int|string>|null Plan IDs, which keep their stored form when
	 *                                the stored list is returned, or null when
	 *                                WooCommerce Memberships is unavailable.
	 */
	public static function compute_active_memberships( int $user_id ): ?array {
		if ( $user_id <= 0 ) {
			return null;
		}

		/**
		 * Filters the computed active membership plan IDs. An array replaces the
		 * WooCommerce Memberships lookup; any other return value is ignored.
		 *
		 * @param array|null $plan_ids Plan IDs, or null to compute them.
		 * @param int        $user_id  User ID.
		 */
		$plan_ids = apply_filters( 'newspack_reader_data_compute_active_memberships', null, $user_id );
		if ( ! is_array( $plan_ids ) ) {
			if ( ! class_exists( 'WC_Memberships' ) || ! function_exists( 'wc_memberships_get_user_memberships' ) ) {
				return null;
			}
			$plan_ids = [];
			foreach ( \wc_memberships_get_user_memberships( $user_id, [ 'status' => Memberships::$active_statuses ] ) as $membership ) {
				$plan_ids[] = $membership->get_plan_id();
			}
		}
		$plan_ids = array_values( array_unique( array_map( 'intval', $plan_ids ) ) );

		$stored     = self::decode_item_list( self::get_data( $user_id, 'active_memberships' ) );
		$stored_ids = array_values( array_unique( array_map( 'intval', $stored ) ) );
		$sorted_ids = $plan_ids;
		sort( $stored_ids );
		sort( $sorted_ids );
		if ( ! empty( $stored ) && count( $stored ) === count( $stored_ids ) && $stored_ids === $sorted_ids ) {
			return $stored;
		}
		return $plan_ids;
	}
}
Reader_Data::init();
