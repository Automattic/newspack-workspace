<?php
/**
 * Newspack Group Subscriptions.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Main class.
 */
class Group_Subscription {
	/**
	 * Subscription meta holding the ID of an owner who gave up their seat in the group.
	 * Absent while the owner holds one. See is_seatless_owner().
	 */
	const SEATLESS_OWNER_META_KEY = '_newspack_group_subscription_seatless_owner';

	/**
	 * User meta key for group subscription associations.
	 */
	const GROUP_SUBSCRIPTION_USER_META_KEY = '_newspack_group_subscription';

	/**
	 * Per-membership join timestamp meta key prefix.
	 * Full key is `{$prefix}{$subscription_id}` storing a Unix timestamp.
	 */
	const GROUP_SUBSCRIPTION_JOINED_META_KEY_PREFIX = '_newspack_group_subscription_joined_';

	/**
	 * Per-manager user meta key. Repeatable, with the subscription ID as the
	 * value — mirroring the membership storage above. The owner is never
	 * stored: ownership implies management.
	 */
	const GROUP_SUBSCRIPTION_MANAGER_USER_META_KEY = '_newspack_group_subscription_manager';

	/**
	 * Subscription meta key stamping the source WooCommerce Teams team a group
	 * subscription was migrated from. Written by migrate-teams, which keys reuse on
	 * it so one owner's several teams each migrate to their own group subscription
	 * instead of merging into one. Read at runtime by
	 * Group_Subscription_Teams_Invite, which resolves a surviving team invitation
	 * back to the group it became. It lives here rather than on the CLI class
	 * because the CLI is only loaded under WP-CLI.
	 */
	const MIGRATED_TEAM_ID_META_KEY = '_newspack_migrated_team_id';

	/**
	 * Billing fields copied from the new owner when a group changes hands.
	 */
	private const OWNER_BILLING_FIELDS = [ 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'email', 'phone' ];

	/**
	 * Subscription meta key holding the group's slug: a stable identifier that
	 * downstream systems (ESP fields, CRM, segments) key readers on, so a rename
	 * never moves a group's readers to a new identifier. Like a post slug, a
	 * non-Latin name yields a percent-encoded slug. Read it through get_slug().
	 */
	const SLUG_META_KEY = '_newspack_group_subscription_slug';

	/**
	 * Build the per-subscription joined-at user_meta key.
	 *
	 * @param int $subscription_id Subscription ID.
	 *
	 * @return string Meta key.
	 */
	public static function get_member_joined_meta_key( $subscription_id ) {
		return self::GROUP_SUBSCRIPTION_JOINED_META_KEY_PREFIX . absint( $subscription_id );
	}

	/**
	 * Get the Unix timestamp at which a user joined a group subscription.
	 *
	 * @param int                  $user_id      The user ID.
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 *
	 * @return int|null Unix timestamp, or null if no record exists.
	 */
	public static function get_member_joined_at( $user_id, $subscription ) {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription || ! $user_id ) {
			return null;
		}
		$stored = \get_user_meta( $user_id, self::get_member_joined_meta_key( $subscription->get_id() ), true );
		return $stored ? (int) $stored : null;
	}

	/**
	 * Per-request cache of [sub_id => decoded_name] maps, keyed by user_id + product filter
	 * + whether subscriptions in payment recovery are included.
	 *
	 * @var array<string,array<int,string>>
	 */
	private static $names_cache = [];

	/**
	 * Per-request cache of the subscriptions a user is a member of, keyed by `user_id|ids_only`.
	 *
	 * @var array<string,array>
	 */
	private static $member_subscriptions_cache = [];

	/**
	 * Per-request cache of the subscriptions a user manages, keyed by `user_id|ids_only`.
	 *
	 * @var array<string,array>
	 */
	private static $managed_subscriptions_cache = [];

	/**
	 * Per-request cache of a group's manager user IDs, keyed by subscription ID.
	 *
	 * A single group render calls get_managers() several times (member table, seat
	 * count, per-row role); each call otherwise runs a get_users() meta query. The
	 * cache is busted by the same user-meta hooks that reset the others.
	 *
	 * @var array<int,int[]>
	 */
	private static $managers_cache = [];

	/**
	 * Per-request cache of a group's member user IDs, keyed by subscription ID.
	 *
	 * @var array<int,int[]>
	 */
	private static $members_cache = [];

	/**
	 * Reset the per-request caches.
	 *
	 * Tests, CLI workers, and invalidation hooks call this to bust the static
	 * memoization in `get_group_names_for_user()` / `get_group_ids_for_user()`,
	 * `get_group_subscriptions_for_user()`, and `get_managed_subscriptions_for_user()`.
	 * Also clears the access source memo, which goes stale on the same subscription
	 * changes: a group's name and the source it grants are reported side by side.
	 * No-op if nothing is cached.
	 */
	public static function reset_cache() {
		self::$names_cache                 = [];
		self::$member_subscriptions_cache  = [];
		self::$managed_subscriptions_cache = [];
		self::$managers_cache              = [];
		self::$members_cache               = [];
		Access_Attribution::reset_memo();
	}

	/**
	 * Register cache invalidation hooks. Called once at plugin load.
	 */
	public static function init() {
		// Subscription status changes (WCS hook fires for any active <-> non-active transition).
		\add_action( 'woocommerce_subscription_status_updated', [ __CLASS__, 'reset_cache' ], 10, 0 );
		// A payment retry is scheduled after the status change, and its date decides payment recovery.
		\add_action( 'woocommerce_subscription_date_updated', [ __CLASS__, 'maybe_reset_cache_on_subscription_date' ], 10, 2 );
		\add_action( 'woocommerce_subscription_date_deleted', [ __CLASS__, 'maybe_reset_cache_on_subscription_date' ], 10, 2 );
		// Group member meta add / remove.
		\add_action( 'added_user_meta', [ __CLASS__, 'maybe_reset_cache_on_user_meta' ], 10, 3 );
		\add_action( 'updated_user_meta', [ __CLASS__, 'maybe_reset_cache_on_user_meta' ], 10, 3 );
		\add_action( 'deleted_user_meta', [ __CLASS__, 'maybe_reset_cache_on_user_meta' ], 10, 3 );
		// Auto-join trusts the same verified flag as email-domain gate rules, so it fires on
		// verification, not registration. Paid checkout verifies without an inbox round trip.
		\add_action( 'newspack_reader_verified', [ __CLASS__, 'auto_join_by_email_domain' ] );
		// The first settings save fixes the slug, so a rename before anything reads it can't move it.
		\add_action( 'newspack_group_subscription_settings_updated', [ __CLASS__, 'ensure_slug' ], 10, 1 );
		\add_action( 'newspack_group_subscription_settings_updated', [ __CLASS__, 'handle_settings_updated_for_seatless_owner' ], 10, 2 );
	}

	/**
	 * Give a group subscription its slug if it has none yet.
	 *
	 * @param \WC_Subscription $subscription The group subscription.
	 */
	public static function ensure_slug( $subscription ): void {
		self::get_slug( $subscription );
	}

	/**
	 * Get a group subscription's slug, creating it from the group name if it has none.
	 *
	 * A stored slug is never changed here. migrate-teams seeds it with the source
	 * team's slug; otherwise the first settings save creates it, and a group never
	 * saved through the settings (enabled by its product alone) gets one on first
	 * read, which writes the subscription's meta. A name another group's slug
	 * already uses gets a numeric suffix, so two groups' readers are never merged
	 * downstream. Two groups with the same name created at the same moment can
	 * still race to the same slug; that is rare enough to accept rather than lock.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 *
	 * @return string The slug, or '' when the subscription has none and is not a group. A group
	 *                that is later disabled keeps its slug, so it is unchanged if re-enabled.
	 */
	public static function get_slug( \WC_Subscription|int $subscription ): string {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription ) {
			return '';
		}
		$slug = (string) $subscription->get_meta( self::SLUG_META_KEY, true );
		if ( '' !== $slug ) {
			return $slug;
		}
		$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );
		if ( empty( $settings['enabled'] ) ) {
			return '';
		}
		$base = \sanitize_title( html_entity_decode( (string) $settings['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( '' === $base ) {
			$base = 'group-' . $subscription->get_id();
		}
		// Groups on one product share its name, so collisions are common: read every
		// slug containing the base once rather than probing one suffix at a time.
		$taken  = self::get_slugs_containing( $base, $subscription->get_id() );
		$slug   = $base;
		$suffix = 2;
		while ( in_array( $slug, $taken, true ) ) {
			$slug = $base . '-' . $suffix;
			++$suffix;
		}
		// Persists the object's pending meta, not its props, which a caller may still be editing.
		$subscription->update_meta_data( self::SLUG_META_KEY, $slug );
		$subscription->save_meta_data();
		return $slug;
	}

	/**
	 * Whether a subscription other than the given one already holds a slug.
	 *
	 * @param string $slug            The slug.
	 * @param int    $subscription_id The subscription asking, which never collides with itself.
	 *
	 * @return bool
	 */
	public static function is_slug_taken( string $slug, int $subscription_id ): bool {
		return in_array( $slug, self::get_slugs_containing( $slug, $subscription_id ), true );
	}

	/**
	 * The slugs of subscriptions, other than the given one, whose slug contains a string.
	 *
	 * @param string $needle          The string to look for.
	 * @param int    $subscription_id The subscription to leave out.
	 *
	 * @return string[]
	 */
	private static function get_slugs_containing( string $needle, int $subscription_id ): array {
		if ( ! function_exists( 'wcs_get_subscriptions' ) ) {
			return [];
		}
		$holders = \wcs_get_subscriptions(
			[
				'subscriptions_per_page' => -1,
				'subscription_status'    => 'any',
				'meta_query'             => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'     => self::SLUG_META_KEY,
						'value'   => $needle,
						'compare' => 'LIKE',
					],
				],
			]
		);
		unset( $holders[ $subscription_id ] );
		return array_map(
			function ( $holder ) {
				return (string) $holder->get_meta( self::SLUG_META_KEY, true );
			},
			array_values( $holders )
		);
	}

	/**
	 * Add a verified reader to every active group subscription that lists their email domain.
	 *
	 * A group with no free seat is skipped: update_members() refuses the add, and the
	 * reader is left out rather than pushing the group over its limit.
	 *
	 * The query loads only the groups whose domain list contains the reader's domain
	 * as a substring, since this runs on a reader's request and a site can hold
	 * thousands of groups. The substring match over-includes ("ample.test" inside
	 * "example.test"), so each candidate is checked exactly below.
	 *
	 * @param \WP_User $user The reader who just verified their email address.
	 */
	public static function auto_join_by_email_domain( $user ) {
		if ( ! function_exists( 'wcs_get_subscriptions' ) ) {
			return;
		}
		$email  = (string) $user->user_email;
		$domain = strtolower( substr( $email, strrpos( $email, '@' ) + 1 ) );
		if ( '' === $domain || false === strpos( $email, '@' ) ) {
			return;
		}
		$subscriptions = \wcs_get_subscriptions(
			[
				'subscriptions_per_page' => -1,
				'subscription_status'    => WooCommerce_Connection::ACTIVE_SUBSCRIPTION_STATUSES,
				'meta_query'             => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'     => Group_Subscription_Settings::EMAIL_DOMAINS_META_KEY,
						'value'   => $domain,
						'compare' => 'LIKE',
					],
				],
			]
		);
		foreach ( $subscriptions as $subscription ) {
			$domains = $subscription->get_meta( Group_Subscription_Settings::EMAIL_DOMAINS_META_KEY, true );
			if (
				(int) $subscription->get_user_id() !== $user->ID
				// Not is_group_subscription(): it reads false on My Account when WC Memberships is
				// active, and the verification link lands there.
				&& self::is_group( $subscription )
				&& Access_Rules::email_matches_domains( $user->user_email, $domains )
			) {
				self::join( $subscription, (int) $user->ID );
			}
		}
	}

	/**
	 * Add a reader who joined a group themselves: by accepting an invitation, following
	 * the invite link, or verifying an address on one of the group's email domains.
	 * Only a reader who wasn't already a member is announced, so a replayed request
	 * announces nothing. Adds made for a reader, by an admin, the API or a migration,
	 * go through update_members() and are not announced.
	 *
	 * @param \WC_Subscription $subscription The group subscription.
	 * @param int              $user_id      The reader joining.
	 * @return array|\WP_Error The update_members() result.
	 */
	public static function join( \WC_Subscription $subscription, int $user_id ) {
		$result = self::update_members( $subscription, [ $user_id ] );
		if ( ! is_wp_error( $result ) && ! empty( $result['members_added'][ $user_id ] ) ) {
			/**
			 * Fires after a reader joins a group subscription themselves, by accepting an
			 * invitation, following the invite link, or verifying an address on one of the
			 * group's email domains. Not fired for members added by an admin, the API or
			 * a migration.
			 *
			 * @param \WC_Subscription $subscription The group subscription joined.
			 * @param int              $user_id      The reader who joined.
			 */
			\do_action( 'newspack_group_subscription_member_joined', $subscription, $user_id );
		}
		return $result;
	}

	/**
	 * Reset the caches only when the date that marks payment recovery changes.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @param string           $date_type    Date type.
	 */
	public static function maybe_reset_cache_on_subscription_date( $subscription, string $date_type ): void {
		if ( 'payment_retry' === $date_type ) {
			self::reset_cache();
		}
	}

	/**
	 * Reset the names cache only when a user-meta change touches our group key.
	 *
	 * @param int|int[] $meta_ids  Meta ID(s).
	 * @param int       $object_id Object ID.
	 * @param string    $meta_key  Meta key.
	 */
	public static function maybe_reset_cache_on_user_meta( $meta_ids, $object_id, $meta_key ) {
		if ( in_array( $meta_key, [ self::GROUP_SUBSCRIPTION_USER_META_KEY, self::GROUP_SUBSCRIPTION_MANAGER_USER_META_KEY ], true ) ) {
			self::reset_cache();
		}
	}

	/**
	 * Check if a subscription is a group subscription: is_group(), except that it answers
	 * false on My Account while WooCommerce Memberships is active.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 *
	 * @return bool Whether the subscription is a group subscription.
	 */
	public static function is_group_subscription( $subscription ) {
		// Don't show Group Subscription features in My Account if Woo Memberships is active. TODO: Remove this once Access Control is fully released.
		if ( Memberships::is_active() && function_exists( 'is_account_page' ) && is_account_page() ) {
			return false;
		}
		return self::is_group( $subscription );
	}

	/**
	 * Whether a subscription is a group: group features are on and it has room for
	 * at least two people, the owner and one more. Unlimited counts as room.
	 *
	 * A subscription with a single seat is the owner's own subscription, whatever its
	 * settings say, unless someone besides the owner already holds a seat in it. That
	 * can only happen when data reached it around the seat limit, such as a plan moved
	 * from flat to per-seat pricing after people joined, and those people keep their
	 * access until the group is sorted out.
	 *
	 * Unlike is_group_subscription(), the answer never depends on the page asking.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 * @param array|null           $settings     The subscription's group settings, when the caller has already read them.
	 *
	 * @return bool
	 */
	public static function is_group( $subscription, ?array $settings = null ): bool {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription ) {
			return false;
		}
		if ( null === $settings ) {
			$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );
		}
		if ( empty( $settings['enabled'] ) ) {
			return false;
		}
		$limit = (int) ( $settings['limit'] ?? 0 );
		if ( $limit <= 0 || $limit >= Group_Subscription_Settings::MIN_SEATS ) {
			return true;
		}
		return ! empty( self::get_members( $subscription ) );
	}

	/**
	 * Get the option name holding a container-label override.
	 *
	 * The one place the key is assembled. Registration and reads both go through it,
	 * so a rename cannot leave writes pointing at the old key while reads move to the
	 * new one — a split that surfaces only as a publisher's override silently ceasing
	 * to take effect.
	 *
	 * @param string $variant Either 'singular' or 'plural'. Unknown variants fall back to singular.
	 *
	 * @return string The option name.
	 */
	public static function get_label_option_key( string $variant = 'singular' ): string {
		return 'newspack_group_subscription_label_' . ( 'plural' === $variant ? 'plural' : 'singular' );
	}

	/**
	 * Get the publisher's raw container-label override.
	 *
	 * Callers that need to tell a custom noun from the default — rather than just
	 * render one — read this instead of get_label().
	 *
	 * @param string $variant Either 'singular' or 'plural'. Unknown variants fall back to singular.
	 *
	 * @return string The trimmed override, or an empty string when the publisher has set none.
	 */
	public static function get_label_override( string $variant = 'singular' ): string {
		return trim( (string) \get_option( self::get_label_option_key( $variant ), '' ) );
	}

	/**
	 * Get the translated default container label.
	 *
	 * @param string $variant Either 'singular' or 'plural'. Unknown variants fall back to singular.
	 *
	 * @return string The translated default.
	 */
	public static function get_default_label( string $variant = 'singular' ): string {
		return 'plural' === $variant
			? __( 'Groups', 'newspack-plugin' )
			: __( 'Group', 'newspack-plugin' );
	}

	/**
	 * Get the publisher-configurable container label.
	 *
	 * @param string $variant Either 'singular' or 'plural'. Unknown variants fall back to singular.
	 *
	 * @return string The override if the publisher has set a non-blank one, otherwise the translated default.
	 */
	public static function get_label( string $variant = 'singular' ): string {
		$override = self::get_label_override( $variant );
		return '' !== $override ? $override : self::get_default_label( $variant );
	}

	/**
	 * Get the lowercased group label for inline use in sentences.
	 *
	 * @param string $variant Either 'singular' or 'plural'.
	 *
	 * @return string The lowercased label.
	 */
	public static function get_label_lower( $variant = 'singular' ) {
		$label = self::get_label( $variant );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $label ) : strtolower( $label );
	}

	/**
	 * The *GROUP_LABEL* placeholder of the group emails: its description for the email
	 * editor, and its value, the site's own lowercase word for a group, escaped for the
	 * email body.
	 *
	 * @return array{label:string,template:string,value:string}
	 */
	public static function get_label_placeholder(): array {
		return [
			'label'    => __( 'your site\'s word for a group, such as "group" or "team"', 'newspack-plugin' ),
			'template' => '*GROUP_LABEL*',
			'value'    => \esc_html( self::get_label_lower( 'singular' ) ),
		];
	}

	/**
	 * Whether a reader owns a group without holding one of its seats. They pay for and
	 * manage the group, but take no seat and get no access through it.
	 *
	 * An owner holds a seat unless they gave it up. The choice names the owner who made
	 * it, so it doesn't pass to the next one. It applies only while the subscription is a
	 * group (see is_group()): otherwise the subscription is the owner's own.
	 *
	 * @param int                  $user_id      The user ID.
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 *
	 * @return bool
	 */
	public static function is_seatless_owner( int $user_id, $subscription ): bool {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		return $user_id > 0
			&& $subscription
			&& $user_id === (int) $subscription->get_meta( self::SEATLESS_OWNER_META_KEY, true )
			&& $user_id === (int) $subscription->get_user_id()
			&& self::is_group( $subscription )
			&& ! in_array( $user_id, array_map( 'intval', self::get_members( $subscription ) ), true );
	}

	/**
	 * Give the owner a seat in their group, or free the one they hold.
	 *
	 * The caller authorises the actor and checks the subscription's state.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 * @param bool                 $holds_seat   Whether the owner is to hold a seat.
	 *
	 * @return true|\WP_Error True on success, including when nothing had to change.
	 */
	public static function set_owner_seat( \WC_Subscription|int $subscription, bool $holds_seat ): bool|\WP_Error {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		$owner_id     = $subscription ? (int) $subscription->get_user_id() : 0;
		if ( ! $owner_id || ! self::is_group( $subscription ) ) {
			return new \WP_Error(
				'newspack_group_subscription_owner_seat',
				/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
				sprintf( __( 'That %s could not be found.', 'newspack-plugin' ), self::get_label_lower( 'singular' ) ),
				[ 'status' => 404 ]
			);
		}
		if ( self::is_seatless_owner( $owner_id, $subscription ) !== $holds_seat ) {
			return true;
		}
		$capacity = self::get_member_capacity( $subscription );
		if ( $holds_seat && null !== $capacity && Group_Subscription_API::reserved_seats( $subscription ) >= $capacity ) {
			return new \WP_Error(
				'newspack_group_subscription_owner_seat',
				sprintf(
					/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
					__( 'This %s has no free seat for the owner. Remove a member, cancel an invitation or add a seat first.', 'newspack-plugin' ),
					self::get_label_lower( 'singular' )
				),
				[ 'status' => 409 ]
			);
		}
		if ( $holds_seat ) {
			$subscription->delete_meta_data( self::SEATLESS_OWNER_META_KEY );
		} else {
			$subscription->update_meta_data( self::SEATLESS_OWNER_META_KEY, $owner_id );
		}
		$subscription->add_order_note(
			sprintf(
				$holds_seat
					/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
					? __( 'The owner now has a seat in the %s.', 'newspack-plugin' )
					/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
					: __( 'The owner no longer has a seat in the %s.', 'newspack-plugin' ),
				self::get_label_lower( 'singular' )
			),
			0,
			true
		);
		$subscription->save();
		if ( ! $holds_seat && in_array( $owner_id, array_map( 'intval', self::get_members( $subscription ) ), true ) ) {
			// An owner can also carry a membership record, which holds a seat of its own.
			self::update_members( $subscription, [], [ $owner_id ] );
		}
		self::announce_owner_seat_changed( $subscription, $owner_id );
		return true;
	}

	/**
	 * Announce the owner who gave up their seat when the group is turned off or on: with
	 * the group off, the subscription is their own again.
	 *
	 * @param \WC_Subscription $subscription The group subscription.
	 * @param string[]         $changed_keys The settings that changed.
	 */
	public static function handle_settings_updated_for_seatless_owner( $subscription, $changed_keys ): void {
		$owner_id = (int) $subscription->get_user_id();
		if (
			$owner_id
			&& in_array( 'enabled', (array) $changed_keys, true )
			&& $owner_id === (int) $subscription->get_meta( self::SEATLESS_OWNER_META_KEY, true )
		) {
			self::announce_owner_seat_changed( $subscription, $owner_id );
		}
	}

	/**
	 * Announce that whether a group's owner reads through it may have changed.
	 *
	 * @param \WC_Subscription $subscription The group subscription.
	 * @param int              $owner_id     The owner.
	 */
	private static function announce_owner_seat_changed( \WC_Subscription $subscription, int $owner_id ): void {
		self::reset_cache();
		self::announce_memberships_changed( $owner_id, [], [] );

		/**
		 * Fires after a group's owner takes a seat in it or gives theirs up, and after the
		 * group of an owner without a seat is turned off or on. Each changes whether they
		 * can read through the group.
		 *
		 * @param \WC_Subscription $subscription The group subscription.
		 * @param int              $owner_id     The owner.
		 * @param bool             $holds_seat   Whether the owner now holds a seat.
		 */
		\do_action( 'newspack_group_subscription_owner_seat_changed', $subscription, $owner_id, ! self::is_seatless_owner( $owner_id, $subscription ) );
	}

	/**
	 * Get the managers of a group subscription.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 *
	 * @return int[] The group manager user IDs.
	 */
	public static function get_managers( $subscription ) {
		$subscription    = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		$subscription_id = $subscription ? $subscription->get_id() : 0;

		if ( isset( self::$managers_cache[ $subscription_id ] ) ) {
			$managers = self::$managers_cache[ $subscription_id ];
		} else {
			// The owner is always a manager: ownership implies management. A falsy owner id
			// is WooCommerce's tombstone for a deleted customer rather than an identity, so
			// it seeds nothing — left in, it matches a caller who is also nobody.
			$owner_id = $subscription ? (int) $subscription->get_user_id() : 0;
			$managers = $owner_id ? [ $owner_id ] : [];
			if ( $subscription ) {
				$stored = \get_users(
					[
						'fields'      => 'ID',
						'count_total' => false,
						'meta_query'  => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
							[
								'key'   => self::GROUP_SUBSCRIPTION_MANAGER_USER_META_KEY,
								'value' => $subscription->get_id(),
							],
						],
					]
				);
				foreach ( $stored as $user_id ) {
					$managers[] = (int) $user_id;
				}
				$managers = array_values( array_unique( $managers ) );
			}
			self::$managers_cache[ $subscription_id ] = $managers;
		}

		/**
		 * Filter the managers of a group subscription.
		 *
		 * @param int[]             $managers     The group manager user IDs (owner plus any promoted managers).
		 * @param \WC_Subscription  $subscription The subscription object.
		 */
		return apply_filters( 'newspack_group_subscription_managers', $managers, $subscription );
	}

	/**
	 * Promote a group member to manager.
	 *
	 * Only an existing member qualifies, and the owner is never stored —
	 * ownership implies management. Storage mirrors membership: a repeatable
	 * user meta with the subscription ID as the value.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 * @param int                  $user_id      The member user ID.
	 *
	 * @return true|\WP_Error True on success.
	 */
	public static function add_manager( $subscription, $user_id ) {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		$user_id      = absint( $user_id );
		if ( ! self::is_group_subscription( $subscription ) ) {
			return new \WP_Error( 'newspack_group_subscription_add_manager', __( 'Subscription not found.', 'newspack-plugin' ), [ 'status' => 404 ] );
		}
		if ( $user_id === (int) $subscription->get_user_id() ) {
			return new \WP_Error( 'newspack_group_subscription_add_manager', __( 'The owner already manages this subscription.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}
		// Read membership from the data layer rather than via user_is_member(), which
		// routes through is_group_subscription() and its My Account side effect. Same
		// reasoning as can_actor_remove_member(): a role decision must not depend on
		// the context it is made from.
		if ( ! in_array( $user_id, array_map( 'intval', self::get_members( $subscription ) ), true ) ) {
			return new \WP_Error( 'newspack_group_subscription_add_manager', __( 'Only an existing member can be made a manager.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}
		if ( ! in_array( $user_id, self::get_managers( $subscription ), true ) ) {
			\add_user_meta( $user_id, self::GROUP_SUBSCRIPTION_MANAGER_USER_META_KEY, $subscription->get_id() );
		}
		return true;
	}

	/**
	 * Demote a manager back to a regular member.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 * @param int                  $user_id      The manager user ID.
	 *
	 * @return true|\WP_Error True on success.
	 */
	public static function remove_manager( $subscription, $user_id ) {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		$user_id      = absint( $user_id );
		if ( ! self::is_group_subscription( $subscription ) ) {
			return new \WP_Error( 'newspack_group_subscription_remove_manager', __( 'Subscription not found.', 'newspack-plugin' ), [ 'status' => 404 ] );
		}
		if ( $user_id === (int) $subscription->get_user_id() ) {
			return new \WP_Error( 'newspack_group_subscription_remove_manager', __( 'The owner cannot be demoted.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}
		if ( ! in_array( $user_id, self::get_managers( $subscription ), true ) ) {
			return new \WP_Error( 'newspack_group_subscription_remove_manager', __( 'This member is not a manager.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}
		\delete_user_meta( $user_id, self::GROUP_SUBSCRIPTION_MANAGER_USER_META_KEY, $subscription->get_id() );
		return true;
	}

	/**
	 * Whether an actor is allowed to remove a target member from a group.
	 *
	 * The single server-side authority for member removal — the My Account
	 * admin-post handler and the REST endpoint both defer to it, so the
	 * peer-manager rule can't be bypassed by forging a request the UI wouldn't
	 * offer. Role model: exactly one owner (the subscription customer, who holds
	 * billing and can never be removed), any number of managers (maintenance, no
	 * billing), and plain members.
	 *
	 * - The owner and store admins (`manage_woocommerce`) may remove anyone but the owner.
	 * - A manager may remove plain members only — never a peer manager of the same group.
	 * - Plain members and outsiders may remove no one.
	 *
	 * @param int                  $actor_id     The user attempting the removal.
	 * @param int                  $target_id    The member being removed.
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 *
	 * @return bool Whether the removal is permitted.
	 */
	public static function can_actor_remove_member( $actor_id, $target_id, $subscription ) {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription ) {
			return false;
		}
		$actor_id  = (int) $actor_id;
		$target_id = (int) $target_id;
		$owner_id  = (int) $subscription->get_user_id();

		// A logged-out / unresolved actor can remove no one — guard before the
		// owner comparison so an actor of 0 never matches an ownerless (owner 0) group.
		if ( ! $actor_id ) {
			return false;
		}

		// The owner holds billing and is never removable from their own group.
		if ( $target_id === $owner_id ) {
			return false;
		}

		// The owner and store admins may remove any non-owner member.
		if ( $actor_id === $owner_id || \user_can( $actor_id, 'manage_woocommerce' ) ) {
			return true;
		}

		// A manager may remove plain members only — never a peer manager. Read the
		// manager list directly (not user_is_manager(), whose is_group_subscription()
		// call has a My Account side effect) so the rule is context-independent.
		$managers = array_map( 'intval', self::get_managers( $subscription ) );
		if ( in_array( $actor_id, $managers, true ) ) {
			return ! in_array( $target_id, $managers, true );
		}

		// Plain members and outsiders cannot remove anyone.
		return false;
	}

	/**
	 * Whether an actor may promote or demote managers of a group.
	 *
	 * The single server-side authority for role changes — the My Account
	 * admin-post handler and the REST endpoint both defer to it, so the
	 * owner-only rule can't be bypassed by forging a request the UI wouldn't
	 * offer. It is deliberately stricter than can_actor_remove_member(): a
	 * manager may maintain plain members, but only the owner decides who else
	 * holds that power, since the owner is the one paying for the group.
	 *
	 * - The owner may change roles in their own group.
	 * - Store admins (`manage_woocommerce`) may act on the owner's behalf.
	 * - Managers, plain members and outsiders may not — a manager who could
	 *   promote could manufacture peers and route around the peer-manager guard
	 *   that can_actor_remove_member() applies to removals.
	 *
	 * @param int                  $actor_id     The user attempting the role change.
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 *
	 * @return bool Whether the role change is permitted.
	 */
	public static function user_can_manage_roles( int $actor_id, \WC_Subscription|int $subscription ): bool {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription ) {
			return false;
		}

		// A logged-out / unresolved actor decides nothing — guard before the owner
		// comparison so an actor of 0 never matches an ownerless (owner 0) group.
		if ( ! $actor_id ) {
			return false;
		}
		if ( $actor_id === (int) $subscription->get_user_id() ) {
			return true;
		}
		return \user_can( $actor_id, 'manage_woocommerce' );
	}

	/**
	 * Whether a subscription renews by charging a payment method on file.
	 *
	 * That payment method belongs to the owner, so a group renewing this way
	 * cannot change owner: the new owner's group would go on charging the
	 * previous owner's card. A manual-renewal subscription only records its
	 * gateway, so it does not count.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 *
	 * @return bool
	 */
	public static function renews_automatically( \WC_Subscription $subscription ): bool {
		return '' !== (string) $subscription->get_payment_method() && ! $subscription->get_requires_manual_renewal();
	}

	/**
	 * Hand a group to another reader.
	 *
	 * The previous owner becomes a plain member, so they keep the group's access,
	 * unless they could not be a member at all (staff, typically): they leave the
	 * group instead, and their seat passes to the new owner. A new owner who was a
	 * member leaves the member list, because ownership is what includes them now.
	 * An owner who holds no seat leaves the group too, and has none to pass on.
	 * Picking a reader from outside the group otherwise needs a free seat, also in
	 * a group with no owner; an invitation already held by the new owner is
	 * fulfilled by the change, so it neither counts against that seat nor survives it.
	 *
	 * The customer and billing details move to the new owner, on the subscription
	 * and on any renewal order still awaiting payment, so the new owner can pay
	 * it. Invite links the previous owner minted are re-attributed so they keep
	 * working, and both people's ESP contacts are re-synced.
	 *
	 * A group gift that started but wasn't handed to its recipient goes to its
	 * recipient alone, and is handed over as starting it would have.
	 *
	 * The caller authorises the actor and checks the subscription's state.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 * @param int                  $new_owner_id The user taking over the group.
	 *
	 * @return true|\WP_Error True on success.
	 */
	public static function change_owner( \WC_Subscription|int $subscription, int $new_owner_id ): bool|\WP_Error {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		$label        = self::get_label_lower( 'singular' );
		if ( ! self::is_group_subscription( $subscription ) ) {
			return new \WP_Error(
				'newspack_group_subscription_change_owner',
				/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
				sprintf( __( 'That %s could not be found.', 'newspack-plugin' ), $label ),
				[ 'status' => 404 ]
			);
		}
		if ( Gift_Group_Subscriptions::can_hand_over( $subscription ) ) {
			return Gift_Group_Subscriptions::hand_over_to_new_owner( $subscription, $new_owner_id );
		}
		if ( Gift_Subscriptions::is_gift( $subscription ) ) {
			return new \WP_Error(
				'newspack_group_subscription_change_owner',
				sprintf(
					/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
					__( 'This %s was given as a gift, so its owner can\'t be changed here.', 'newspack-plugin' ),
					$label
				),
				[ 'status' => 409 ]
			);
		}
		if ( self::renews_automatically( $subscription ) ) {
			return new \WP_Error(
				'newspack_group_subscription_change_owner',
				sprintf(
					/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
					__( 'This %s renews from the owner\'s payment method, so its owner can\'t be changed here.', 'newspack-plugin' ),
					$label
				),
				[ 'status' => 409 ]
			);
		}
		$previous_owner_id = (int) $subscription->get_user_id();
		$previous_owner    = $previous_owner_id ? \get_userdata( $previous_owner_id ) : false;
		$new_owner         = \get_userdata( $new_owner_id );
		if ( ! $new_owner || $new_owner_id === $previous_owner_id || ! self::is_eligible_member( $new_owner ) ) {
			return new \WP_Error(
				'newspack_group_subscription_change_owner',
				__( 'Only a reader who is not already the owner can become the owner.', 'newspack-plugin' ),
				[ 'status' => 400 ]
			);
		}

		$subscription_id = $subscription->get_id();
		$members         = array_map( 'intval', self::get_members( $subscription ) );
		$was_member      = in_array( $new_owner_id, $members, true );
		$new_owner_email = strtolower( $new_owner->user_email );
		$has_invite      = (bool) array_filter(
			Group_Subscription_Invite::get_invites( $subscription, false ),
			fn( $invite ) => strtolower( (string) ( $invite['email'] ?? '' ) ) === $new_owner_email
		);
		$is_seatless     = self::is_seatless_owner( $previous_owner_id, $subscription );
		$previous_joins  = $previous_owner && ! $is_seatless && self::is_eligible_member( $previous_owner );
		// The owner's seat passes to the new owner only when a previous owner leaves
		// it: one who can't be a member, or whose account is gone. A group with no
		// owner at all has no such seat, so an outsider still needs a free one.
		$owner_seat_free = $previous_owner_id && ! $is_seatless && ! $previous_joins;
		$capacity        = self::get_member_capacity( $subscription );
		if ( ! $owner_seat_free && ! $was_member && ! $has_invite && null !== $capacity && Group_Subscription_API::reserved_seats( $subscription ) >= $capacity ) {
			return new \WP_Error(
				'newspack_group_subscription_change_owner',
				sprintf(
					/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
					__( 'This %s has no free seat. Raise the seat limit, or choose a current member as the new owner.', 'newspack-plugin' ),
					$label
				),
				[ 'status' => 409 ]
			);
		}

		$billing = self::get_owner_billing( $new_owner );
		// An unpaid renewal order is checked out by its customer, so it moves too.
		// Paid orders are history and stay with whoever paid them.
		$unpaid_renewals = array_filter(
			(array) $subscription->get_related_orders( 'all', 'renewal' ),
			fn( $order ) => is_object( $order ) && $order->needs_payment()
		);

		// Everything is changed in memory first: a WooCommerce setter refuses
		// invalid data by throwing, and nothing may be written by then.
		try {
			// A manual-renewal group can still record the previous owner's gateway,
			// and so can its unpaid renewal orders. Clearing it stops the new owner
			// switching auto-renewal back on against a payment method that is not
			// theirs, and stops a pending payment retry, which charges the gateway
			// named on the order, from billing the previous owner for it.
			foreach ( array_merge( [ $subscription ], $unpaid_renewals ) as $order ) {
				$order->set_customer_id( $new_owner_id );
				foreach ( $billing as $field => $value ) {
					$order->{ 'set_billing_' . $field }( $value );
				}
				if ( '' !== (string) $order->get_payment_method() ) {
					$order->set_payment_method( '' );
				}
			}
		} catch ( \WC_Data_Exception $e ) {
			return new \WP_Error( 'newspack_group_subscription_change_owner', $e->getMessage(), [ 'status' => 400 ] );
		}
		$subscription->delete_meta_data( self::SEATLESS_OWNER_META_KEY );
		Group_Subscription_Invite::reassign_link_invites( $subscription, $previous_owner_id, $new_owner_id );
		$subscription->add_order_note(
			sprintf(
				/* translators: 1: singular group label (e.g. "Group", "Team"), 2: previous owner's email address, 3: new owner's email address. */
				__( '%1$s owner changed from %2$s to %3$s.', 'newspack-plugin' ),
				self::get_label( 'singular' ),
				$previous_owner ? $previous_owner->user_email : '—',
				$new_owner->user_email
			),
			0,
			true
		);
		$subscription->save();

		// The previous owner joins as a plain member. An ownerless group, one whose
		// owner account is gone, or one whose owner can't be a member has nobody to move.
		// This runs before the renewal orders are saved, so a failing order save
		// cannot leave the previous owner with no place in the group.
		$previous_owner_joined = $previous_joins && ! in_array( $previous_owner_id, $members, true );
		if ( $previous_owner_joined ) {
			\add_user_meta( $previous_owner_id, self::GROUP_SUBSCRIPTION_USER_META_KEY, $subscription_id );
			\update_user_meta( $previous_owner_id, self::get_member_joined_meta_key( $subscription_id ), time() );
		}
		// The owner is in the group by owning it, not as a member or a manager, so
		// those records would describe a role they no longer hold.
		\delete_user_meta( $new_owner_id, self::GROUP_SUBSCRIPTION_USER_META_KEY, $subscription_id );
		\delete_user_meta( $new_owner_id, self::get_member_joined_meta_key( $subscription_id ) );
		\delete_user_meta( $new_owner_id, self::GROUP_SUBSCRIPTION_MANAGER_USER_META_KEY, $subscription_id );
		self::reset_cache();
		if ( $previous_owner ) {
			self::announce_memberships_changed( $previous_owner_id, $previous_owner_joined ? [ $subscription_id ] : [], [] );
		}
		self::announce_memberships_changed( $new_owner_id, [], $was_member ? [ $subscription_id ] : [] );

		foreach ( $unpaid_renewals as $order ) {
			$order->save();
		}
		if ( $has_invite ) {
			$cancelled = Group_Subscription_Invite::cancel_invite( $subscription, $new_owner->user_email );
			if ( \is_wp_error( $cancelled ) ) {
				// Not fatal, since the owner changed, but the stale invite still holds a seat.
				\do_action(
					'newspack_log',
					'newspack_group_subscription_invite_cancel_failed',
					$cancelled->get_error_message(),
					[
						'type' => 'error',
						'data' => [
							'subscription_id' => $subscription_id,
							'member_ids'      => [ $new_owner_id ],
						],
					]
				);
			}
		}
		// Subscription-derived contact fields read the customer's subscriptions,
		// which just changed for both people, and no status hook fires to sync them.
		foreach ( array_filter( [ $previous_owner_id, $new_owner_id ] ) as $user_id ) {
			Reader_Activation\Contact_Sync::schedule_sync( $user_id, sprintf( 'Group subscription %d changed owner.', $subscription_id ), 0 );
		}
		return true;
	}

	/**
	 * The billing details a group takes from its new owner. Renewal invoices go to the
	 * billing contact, so the owner's saved address replaces the previous one, with
	 * their account email and name standing in when they have none. A saved email
	 * WooCommerce would refuse counts as none, so a stale address does not block the change.
	 *
	 * @param \WP_User $owner The new owner.
	 *
	 * @return array<string, string> Values by billing field, without the `billing_` prefix.
	 */
	public static function get_owner_billing( \WP_User $owner ): array {
		$fallbacks = [
			'first_name' => $owner->first_name,
			'last_name'  => $owner->last_name,
			'email'      => $owner->user_email,
		];
		$billing   = [];
		foreach ( self::OWNER_BILLING_FIELDS as $field ) {
			$value = (string) \get_user_meta( $owner->ID, 'billing_' . $field, true );
			if ( 'email' === $field && ! \is_email( $value ) ) {
				$value = '';
			}
			$billing[ $field ] = '' !== $value ? $value : (string) ( $fallbacks[ $field ] ?? '' );
		}
		return $billing;
	}

	/**
	 * Get the group subscriptions a user manages.
	 *
	 * The reverse of `get_managers()`: a user manages a group either by owning
	 * its subscription or by having been promoted to manager of a group they're
	 * a member of. Owned subscriptions are filtered to groups (see is_group()) the
	 * user actually owns (gifted subs where they're only the recipient are
	 * excluded); manager-of subscriptions are read from the user's own manager
	 * meta and filtered the same way.
	 *
	 * @param int  $user_id  The user ID.
	 * @param bool $ids_only If true, return only subscription IDs instead of objects.
	 *
	 * @return \WC_Subscription[]|int[] The group subscriptions the user manages.
	 */
	public static function get_managed_subscriptions_for_user( $user_id, $ids_only = false ) {
		$user_id = (int) $user_id;
		if ( ! $user_id || ! function_exists( 'wcs_get_users_subscriptions' ) ) {
			return [];
		}
		$cache_key = $user_id . '|' . ( $ids_only ? '1' : '0' );
		if ( isset( self::$managed_subscriptions_cache[ $cache_key ] ) ) {
			return self::$managed_subscriptions_cache[ $cache_key ];
		}
		$owned   = \wcs_get_users_subscriptions( $user_id );
		$managed = [];
		foreach ( $owned as $sub ) {
			if ( ! $sub instanceof \WC_Subscription ) {
				continue;
			}
			// wcs_get_users_subscriptions() is filtered to inject subs the user
			// is only a *member* of on account pages. Manager detection must
			// only accept subs the user actually owns.
			if ( (int) $sub->get_customer_id() !== $user_id ) {
				continue;
			}
			if ( ! self::is_group( $sub ) ) {
				continue;
			}
			$managed[] = $ids_only ? $sub->get_id() : $sub;
		}

		// Subscriptions the user manages without owning (a promoted manager),
		// read from their own manager meta — the reverse of get_managers().
		$have_ids   = array_map(
			function ( $sub ) {
				return $sub instanceof \WC_Subscription ? $sub->get_id() : (int) $sub;
			},
			$managed
		);
		$manager_of = array_map( 'absint', (array) \get_user_meta( $user_id, self::GROUP_SUBSCRIPTION_MANAGER_USER_META_KEY, false ) );
		foreach ( $manager_of as $managed_id ) {
			if ( in_array( $managed_id, $have_ids, true ) ) {
				continue;
			}
			$sub = WooCommerce_Subscriptions::sanitize_subscription( $managed_id );
			if ( ! $sub instanceof \WC_Subscription ) {
				continue;
			}
			if ( ! self::is_group( $sub ) ) {
				continue;
			}
			$managed[]  = $ids_only ? $sub->get_id() : $sub;
			$have_ids[] = $managed_id;
		}

		/**
		 * Filter the group subscriptions a user manages.
		 *
		 * @param \WC_Subscription[]|int[] $managed Managed group subscriptions or IDs.
		 * @param int                      $user_id The user ID.
		 */
		$managed = apply_filters( 'newspack_group_subscriptions_managed_for_user', $managed, $user_id );

		self::$managed_subscriptions_cache[ $cache_key ] = $managed;
		return $managed;
	}

	/**
	 * Get the members of a group subscription.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 *
	 * @return int[] Array of user IDs for the group subscription members.
	 */
	public static function get_members( $subscription ) {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription ) {
			return [];
		}
		$subscription_id = $subscription->get_id();
		if ( isset( self::$members_cache[ $subscription_id ] ) ) {
			$members = self::$members_cache[ $subscription_id ];
		} else {
			// Query plain IDs, as Newspack Network's seat sync does for this meta key.
			// WordPress caches user queries by their SQL alone, and `fields => [ 'ID' ]` builds
			// the same SQL but returns objects, so mixed shapes read each other's cached results.
			$members = array_map(
				'intval',
				\get_users(
					[
						'fields'      => 'ID',
						'count_total' => false,
						'meta_query'  => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
							[
								'key'   => self::GROUP_SUBSCRIPTION_USER_META_KEY,
								'value' => $subscription_id,
							],
						],
					]
				)
			);
			self::$members_cache[ $subscription_id ] = $members;
		}

		/**
		 * Filter the members of a group subscription.
		 *
		 * @param int[] $members Array of user IDs for group subscription members.
		 * @param \WC_Subscription $subscription The subscription object.
		 */
		return apply_filters( 'newspack_group_subscription_members', $members, $subscription );
	}

	/**
	 * Get the combined, de-duplicated list of a group's people: the manager(s)/owner
	 * and the members. The owner is listed whether or not they hold a seat; for the
	 * number of seats people hold, see get_member_count().
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 *
	 * @return int[] De-duplicated user IDs of managers and members.
	 */
	public static function get_all_members( $subscription ) {
		$members  = array_map( 'intval', self::get_members( $subscription ) );
		$managers = array_map( 'intval', self::get_managers( $subscription ) );
		// array_filter drops empty IDs (e.g. a subscription with no owner); array_unique
		// guards against a user who is both a manager and a member being counted twice.
		return array_values( array_unique( array_filter( array_merge( $managers, $members ) ) ) );
	}

	/**
	 * Get the number of people holding a seat in a group: the managers, the members and
	 * the owner, unless the owner gave up their seat (see is_seatless_owner()).
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 *
	 * @return int The number of people holding a seat.
	 */
	public static function get_member_count( $subscription ) {
		return count( self::without_seatless_owner( self::get_all_members( $subscription ), $subscription ) );
	}

	/**
	 * Leave out of a list of people the group's owner, when they hold no seat.
	 *
	 * @param int[]                $user_ids     User IDs.
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 *
	 * @return int[]
	 */
	private static function without_seatless_owner( array $user_ids, $subscription ): array {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		$owner_id     = $subscription ? (int) $subscription->get_user_id() : 0;
		return self::is_seatless_owner( $owner_id, $subscription ) ? array_diff( $user_ids, [ $owner_id ] ) : $user_ids;
	}

	/**
	 * Get the total member capacity for a group, or null when there is no limit.
	 *
	 * The configured limit is the group's total capacity *including* the owner: the
	 * owner occupies one of the limited seats rather than sitting free on top of it,
	 * unless they gave theirs up (see is_seatless_owner()).
	 * So the capacity is simply the limit, which keeps the denominator in step with
	 * the owner-inclusive get_member_count() numerator. The member-meta seats left
	 * for everyone but the owner are given by get_member_seat_limit().
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 *
	 * @return int|null The total capacity, or null when unlimited.
	 */
	public static function get_member_capacity( $subscription ) {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription ) {
			return null;
		}
		$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );
		$limit    = isset( $settings['limit'] ) ? (int) $settings['limit'] : 0;
		return $limit > 0 ? $limit : null;
	}

	/**
	 * Get the number of member-meta seats a group can hold, or null when unlimited.
	 *
	 * The configured limit is the total capacity including the owner, so the owner's
	 * seat — the one manager who holds no member meta — is reserved out of it, leaving
	 * `limit - 1` member seats in the common owned case (and all of `limit` when there is
	 * no owner, or the owner holds no seat). This is the threshold the add and invite gates count
	 * member-meta holders against, and it stays in step with get_member_capacity():
	 * capacity = seats + owner.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 *
	 * @return int|null The member-meta seat limit, or null when unlimited.
	 */
	public static function get_member_seat_limit( $subscription ) {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription ) {
			return null;
		}
		$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );
		$limit    = isset( $settings['limit'] ) ? (int) $settings['limit'] : 0;
		if ( $limit <= 0 ) {
			return null;
		}
		// Managers who hold no member seat (in practice just the owner) occupy a seat
		// within the limit; promoted managers already count via their member meta.
		$managers_without_member_seat = array_diff(
			self::without_seatless_owner( array_filter( array_map( 'intval', self::get_managers( $subscription ) ) ), $subscription ),
			array_map( 'intval', self::get_members( $subscription ) )
		);
		return max( 0, $limit - count( $managers_without_member_seat ) );
	}

	/**
	 * Update the member IDs for a group subscription.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 * @param int[]                $members_to_add Group member user IDs to add the subscription.
	 * @param int[]                $members_to_remove Group member user IDs to remove from the subscription.
	 *
	 * @return array|\WP_Error Added/removed results, plus `invites_cancelled`: the emails whose
	 *                         pending invites the additions fulfilled and cancelled.
	 */
	public static function update_members( $subscription, $members_to_add, $members_to_remove = [] ) {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription ) {
			return new \WP_Error( 'newspack_group_subscription_update_members', __( 'Subscription not found.', 'newspack-plugin' ), [ 'status' => 404 ] );
		}
		$subscription_settings = Group_Subscription_Settings::get_subscription_settings( $subscription );

		// If the subscription is not enabled, enable it.
		if ( ! $subscription_settings['enabled'] ) {
			Group_Subscription_Settings::update_subscription_settings( $subscription, [ 'enabled' => true ] );
		}
		$members_to_add    = array_values( array_unique( array_map( 'absint', (array) $members_to_add ) ) );
		$members_to_remove = array_values( array_unique( array_map( 'absint', (array) $members_to_remove ) ) );
		$members_added     = [];
		$members_removed   = [];

		// Remove members. Eligibility gates additions only -- a member who has since become
		// ineligible (a role change, or a filter opt-out) must still be removable, or their
		// meta persists forever: it keeps consuming a seat while the read path hides them.
		// delete_user_meta() is a harmless no-op for an ID that never held membership.
		foreach ( $members_to_remove as $member_id ) {
			if ( \delete_user_meta( $member_id, self::GROUP_SUBSCRIPTION_USER_META_KEY, $subscription->get_id() ) ) {
				\delete_user_meta( $member_id, self::get_member_joined_meta_key( $subscription->get_id() ) );
				// Leaving the group also ends any manager role — no orphaned managers.
				\delete_user_meta( $member_id, self::GROUP_SUBSCRIPTION_MANAGER_USER_META_KEY, $subscription->get_id() );
				// The eligibility guard that used to gate removal is gone (see the note above), so an ID
				// whose user row was deleted out-of-band (orphaned meta) can reach here with no WP_User to
				// read from. Resolve once and fall back to an empty email rather than dereferencing null.
				$member_user = \get_userdata( $member_id );
				$members_removed[ $member_id ] = [
					'email' => $member_user ? $member_user->user_email : '',
					'url'   => \get_edit_user_link( $member_id ),
				];
			}
		}

		// Announced before the limit check below, which can reject the additions after these removals are saved.
		foreach ( array_keys( $members_removed ) as $member_id ) {
			self::announce_memberships_changed( $member_id, [], [ $subscription->get_id() ] );
		}

		// Narrow the additions to the IDs that would genuinely become members: ineligible users and
		// users who already hold this subscription's member meta are no-ops. Filtering them here rather
		// than in the add loop below keeps the limit projection honest -- counting a no-op ID would
		// overstate the post-add total and reject an add that in fact fits.
		$members_to_add = array_values(
			array_filter(
				$members_to_add,
				function ( $member_id ) use ( $subscription ) {
					return self::is_eligible_member( $member_id )
						&& ! in_array( $subscription->get_id(), self::get_group_subscriptions_for_user( $member_id, true ), true );
				}
			)
		);

		// The limit only bounds additions, so skip the check on removal-only calls: a removal can
		// never push a group over its limit, and running it there would spuriously 409 an admin
		// removing a member from an already-over-capacity group (e.g. after lowering the limit).
		// Removals are persisted above; no shipped caller batches add + remove in one call (the admin
		// JS and admin-post handlers split them), so a combined over-limit add can't strand a removal.
		// The threshold is the owner-inclusive member-seat limit, so update_members stays in step with
		// the invite path and get_member_capacity (the owner occupies one of the limited seats).
		// The count and the writes below are not atomic: nothing locks between reading the members
		// and invites here and adding the member meta, so two adds racing for the last seat (two
		// admins, an invite acceptance, or an email-domain auto-join) can both pass this check and
		// both land, leaving the group one seat over. Collisions are rare enough, and one seat over
		// mild enough, that it is accepted rather than locked against.
		$seat_limit = self::get_member_seat_limit( $subscription );
		if ( ! empty( $members_to_add ) && null !== $seat_limit ) {
			// Pending (non-expired) invites reserve a spot, so count them alongside existing members --
			// this matches the invite path's own limit check, so a direct add can't overfill a group
			// that already has invites out. Exclude any invite addressed to a user being added: the
			// add fulfils that invite (it is cancelled below), so it must not double-count against them.
			$existing_members = self::get_members( $subscription );
			$adding_emails    = [];
			foreach ( $members_to_add as $add_id ) {
				$add_user = \get_userdata( $add_id );
				if ( $add_user ) {
					$adding_emails[] = strtolower( $add_user->user_email );
				}
			}
			$pending_invites = array_filter(
				Group_Subscription_Invite::get_invites( $subscription, false ),
				function ( $invite ) use ( $adding_emails ) {
					return empty( $invite['email'] ) || ! in_array( strtolower( $invite['email'] ), $adding_emails, true );
				}
			);
			if ( count( $existing_members ) + count( $pending_invites ) + count( $members_to_add ) > $seat_limit ) {
				return new \WP_Error( 'newspack_group_subscription_update_members', __( 'Member limit reached. Please remove some members or increase the limit.', 'newspack-plugin' ), [ 'status' => 409 ] );
			}
		}

		// A direct add fulfils any outstanding invite to the same email, so cancel it below -- this is
		// what the "cancelled below" note in the limit check above refers to, and it mirrors the invite
		// acceptance path (which cancels on add). Without it the new member and their now-stale invite
		// would both linger, and both count toward the limit. Collect the pending emails once so the add
		// loop can flag only genuine matches, then cancel them in a single write after the loop --
		// cancel_invites() persists the subscription, which is too heavy to repeat per member.
		$pending_invite_emails = [];
		foreach ( Group_Subscription_Invite::get_invites( $subscription, false ) as $invite ) {
			if ( ! empty( $invite['email'] ) ) {
				$pending_invite_emails[] = strtolower( $invite['email'] );
			}
		}
		// Keyed by member ID: cancel_invites() and the caller want the addresses, but the failure log
		// below wants to name the affected members without carrying their addresses (see there).
		$invites_to_cancel = [];

		// Add new members. $members_to_add holds only genuinely-addable eligible members at this point,
		// so the eligibility and duplicate-meta guards live in the filter above rather than here.
		foreach ( $members_to_add as $member_id ) {
			if ( \add_user_meta( $member_id, self::GROUP_SUBSCRIPTION_USER_META_KEY, $subscription->get_id() ) ) {
				\update_user_meta( $member_id, self::get_member_joined_meta_key( $subscription->get_id() ), time() );
				$member_email                = \get_userdata( $member_id )->user_email;
				$members_added[ $member_id ] = [
					'email' => $member_email,
					'url'   => \get_edit_user_link( $member_id ),
				];
				if ( in_array( strtolower( $member_email ), $pending_invite_emails, true ) ) {
					$invites_to_cancel[ $member_id ] = $member_email;
				}
			}
		}

		if ( ! empty( $invites_to_cancel ) ) {
			$cancelled = Group_Subscription_Invite::cancel_invites( $subscription, array_values( $invites_to_cancel ) );
			if ( is_wp_error( $cancelled ) ) {
				// Not fatal -- the members were added -- but it leaves stale invites still consuming
				// seats, so surface it rather than swallowing it. is_group_subscription() returns
				// false in some My Account contexts, which is the likeliest cause.
				// The affected people are named by user ID, not address: the newspack_log pipeline
				// only singles out a top-level `user_email` key for its own handling, which a batch
				// cannot use, so addresses in `data` would be plain payload. The IDs resolve to the
				// same readers, and the stale invites themselves stay on the subscription.
				\do_action(
					'newspack_log',
					'newspack_group_subscription_invite_cancel_failed',
					$cancelled->get_error_message(),
					[
						'type' => 'error',
						'data' => [
							'subscription_id' => $subscription->get_id(),
							'member_ids'      => array_keys( $invites_to_cancel ),
						],
					]
				);
				$invites_to_cancel = [];
			}
		}

		foreach ( array_keys( $members_added ) as $member_id ) {
			self::announce_memberships_changed( $member_id, [ $subscription->get_id() ], [] );
		}

		return [
			'members_added'     => $members_added,
			'members_removed'   => $members_removed,
			// The emails whose pending invites this add fulfilled and cancelled, so callers (the
			// admin JS) can drop the now-stale invite rows instead of leaving them counting a seat.
			// array_values() drops the member-ID keys, so this serializes as a JSON array for the JS.
			'invites_cancelled' => array_values( $invites_to_cancel ),
		];
	}

	/**
	 * Announce that a reader joined or left group subscriptions. Every write of the
	 * membership user meta calls this, so integrations listen here instead of
	 * watching the meta. A change of owner announces both people, with empty ID
	 * lists for whoever's membership meta did not change, because becoming or
	 * ceasing to be the owner changes their standing in the group all the same. So does
	 * a group deleted with its owner's account: its members keep their membership meta.
	 *
	 * @param int   $user_id     The reader.
	 * @param int[] $added_ids   Subscription IDs of groups that gained their membership record.
	 * @param int[] $removed_ids Subscription IDs of groups that lost their membership record. An owner holds no such record, so a member who becomes owner is listed here while staying in the group.
	 */
	public static function announce_memberships_changed( int $user_id, array $added_ids, array $removed_ids ): void {
		/**
		 * Fires after a reader joins or leaves group subscriptions, or their standing in
		 * one changes with no membership record added or removed (both lists empty): the
		 * group got a new owner, or was deleted with its owner's account.
		 *
		 * @param int   $user_id     The reader.
		 * @param int[] $added_ids   Subscription IDs of groups that gained their membership record.
		 * @param int[] $removed_ids Subscription IDs of groups that lost their membership record. An owner holds no such record, so a member who becomes owner is listed here while staying in the group.
		 */
		\do_action( 'newspack_group_subscription_memberships_changed', $user_id, $added_ids, $removed_ids );
	}

	/**
	 * Whether a user may be a member of a group subscription.
	 *
	 * This gates new membership grants (adding a member, accepting an invite) and the read path
	 * (resolving a user's group subscriptions for access). Every user is eligible except an account
	 * Access Control never restricts ({@see Content_Gate::should_skip_access_checks()}), by default
	 * staff, whatever other roles they hold. The content gate lets those accounts read everything,
	 * so they do not need a seat, while everyone else can be restricted by the gate and needs a
	 * path to access through a group. A reader is eligible whatever their capabilities: reader
	 * status is authoritative, and
	 * `Reader_Activation::is_user_reader()` already excludes administrators and editors.
	 * Publishers can opt users in or out via the `newspack_group_subscription_member_eligible` filter.
	 *
	 * It does not gate removal. `update_members()` removes a member by ID regardless of current
	 * eligibility, so a member who loses eligibility after being added (e.g. a role change) can
	 * still be removed and does not keep an unreleased seat. A caller relying on this method as a
	 * public contract should not reinstate an eligibility check on the removal path.
	 *
	 * @param int|\WP_User $user A user ID or WP_User object.
	 *
	 * @return bool Whether the user is an eligible group member.
	 */
	public static function is_eligible_member( $user ) {
		$user = is_a( $user, 'WP_User' ) ? $user : \get_user_by( 'id', (int) $user );
		if ( ! $user || ! $user->exists() ) {
			return false;
		}

		$eligible = Reader_Activation::is_user_reader( $user ) || ! Content_Gate::should_skip_access_checks( $user );

		/**
		 * Filters whether a user is eligible to be a member of a group subscription.
		 *
		 * @param bool $eligible Whether the user is an eligible group member.
		 * @param int  $user_id  The user ID.
		 */
		return (bool) apply_filters( 'newspack_group_subscription_member_eligible', $eligible, $user->ID );
	}

	/**
	 * Check if a user holds group membership (the member meta) for a subscription.
	 *
	 * A promoted manager keeps their membership, so this returns true for managers
	 * too — it reflects the membership record, not an exclusive "member, not manager"
	 * role. Use {@see self::user_is_manager()} to distinguish the manager role.
	 *
	 * @param int                  $user_id The user ID.
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 *
	 * @return bool|null Whether the user is a member of the group subscription, or null if not a group subscription.
	 */
	public static function user_is_member( $user_id, $subscription ) {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! self::is_group_subscription( $subscription ) ) {
			return null;
		}
		$is_member = in_array( $subscription->get_id(), self::get_group_subscriptions_for_user( $user_id, true ), true );

		/**
		 * Filter whether a user is a member (not manager) of a group subscription.
		 *
		 * @param bool $is_member Whether the user is a member of the group subscription.
		 * @param int $user_id The user ID.
		 * @param \WC_Subscription|int $subscription The subscription object or ID.
		 */
		return apply_filters( 'newspack_group_subscription_user_is_member', $is_member, $user_id, $subscription );
	}

	/**
	 * Check if a user is a manager of a group subscription.
	 *
	 * @param int                  $user_id The user ID.
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 *
	 * @return bool|null Whether the user is a manager of the group subscription, or null if not a group subscription.
	 */
	public static function user_is_manager( $user_id, $subscription ) {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! self::is_group_subscription( $subscription ) ) {
			return null;
		}
		// A caller of 0 is "nobody resolved" rather than an identity, so guard before the
		// comparison: a logged-out request must never match an ownerless group. Same
		// reasoning as the actor guard in can_actor_remove_member().
		$user_id    = (int) $user_id;
		$is_manager = $user_id > 0 && in_array( $user_id, self::get_managers( $subscription ), true );

		/**
		 * Filter whether a user is a manager of a group subscription.
		 *
		 * @param bool $is_manager Whether the user is a manager of the group subscription.
		 * @param int $user_id The user ID.
		 * @param \WC_Subscription|int $subscription The subscription object or ID.
		 */
		return apply_filters( 'newspack_group_subscription_user_is_manager', $is_manager, $user_id, $subscription );
	}

	/**
	 * Get the group subscriptions a user is a member of.
	 * Group membership is represented as a repeatable user meta key with the subscription IDs the value.
	 *
	 * @param int  $user_id The user ID.
	 * @param bool $ids_only If true, return only the subscription IDs instead of the subscription objects.
	 *
	 * @return \WC_Subscription[]|int[] The group subscriptions or subscription IDs the user is a member of.
	 */
	public static function get_group_subscriptions_for_user( $user_id, $ids_only = false ) {
		$user_id = (int) $user_id;
		if ( ! function_exists( 'wcs_get_subscription' ) ) {
			return [];
		}
		if ( ! self::is_eligible_member( $user_id ) ) {
			return [];
		}
		$cache_key = $user_id . '|' . ( $ids_only ? '1' : '0' );
		if ( isset( self::$member_subscriptions_cache[ $cache_key ] ) ) {
			return self::$member_subscriptions_cache[ $cache_key ];
		}
		$subscription_ids = array_map( 'absint', \get_user_meta( $user_id, self::GROUP_SUBSCRIPTION_USER_META_KEY, false ) );
		$subscriptions    = [];
		foreach ( $subscription_ids as $subscription_id ) {
			$subscription = \wcs_get_subscription( $subscription_id );
			if ( ! $subscription ) {
				continue;
			}
			// is_group() rather than is_group_subscription(), which has a context-dependent side
			// effect on the My Account page when WC Memberships is active. Data-layer callers must
			// always see the canonical state.
			if ( ! self::is_group( $subscription ) ) {
				continue;
			}
			$subscriptions[] = $ids_only ? $subscription_id : $subscription;
		}

		/**
		 * Filter the group subscriptions a user is a member of.
		 *
		 * @param \WC_Subscription[]|int[] $subscriptions The group subscriptions or subscription IDs the user is a member of.
		 * @param int $user_id The user ID.
		 */
		$subscriptions = apply_filters( 'newspack_group_subscriptions_for_user', $subscriptions, $user_id );

		self::$member_subscriptions_cache[ $cache_key ] = $subscriptions;
		return $subscriptions;
	}

	/**
	 * Get the sorted, deduplicated names of active group subscriptions a user is a member of, or owns with a seat.
	 *
	 * Memoized per request via {@see self::get_settings_map_for_user()} — see that helper for
	 * cache scope, invalidation hooks, and `reset_cache()`.
	 *
	 * @param int        $user_id                  User ID.
	 * @param array|null $product_filter           Optional list of product IDs. If non-empty, only subscriptions
	 *                                             containing at least one of these products contribute a name.
	 *                                             Pass null or an empty array to include every active group sub.
	 * @param bool       $include_payment_recovery Whether to also count on-hold group subscriptions in payment
	 *                                             recovery. Pass the gate's `payment_recovery_grace` setting when
	 *                                             explaining access that gate granted.
	 *
	 * @return string[] Sorted, deduplicated group names.
	 */
	public static function get_group_names_for_user( $user_id, $product_filter = null, bool $include_payment_recovery = false ) {
		$map   = self::get_settings_map_for_user( $user_id, $product_filter, $include_payment_recovery );
		$names = array_values( array_unique( array_values( $map ) ) );
		sort( $names, SORT_NATURAL | SORT_FLAG_CASE );
		return $names;
	}

	/**
	 * Get the IDs of active group subscriptions a user is a member of, or owns with a seat.
	 *
	 * Returns subscription post IDs (not product IDs). Shares the per-request cache with
	 * {@see self::get_group_names_for_user()}, so calling both for the same user is cheap.
	 * Subscriptions in payment recovery are never included.
	 * Suitable for downstream consumers that need an anonymous identifier (e.g., GA4) and
	 * want to avoid serializing publisher-facing group names.
	 *
	 * @param int        $user_id        User ID.
	 * @param array|null $product_filter Optional list of product IDs. Same semantics as
	 *                                   {@see self::get_group_names_for_user()}.
	 *
	 * @return int[] Sorted subscription IDs.
	 */
	public static function get_group_ids_for_user( $user_id, $product_filter = null ) {
		$ids = array_keys( self::get_settings_map_for_user( $user_id, $product_filter ) );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	/**
	 * Build the [sub_id => decoded_name] map for the user, memoized per request.
	 *
	 * Cache scope: class static, keyed by user ID + normalized product filter
	 * + `$include_payment_recovery`.
	 * The cache lives for the duration of the PHP request. Hooks registered in {@see self::init()}
	 * call {@see self::reset_cache()} when subscriptions or group-member meta change so a
	 * long-running CLI worker doesn't serve stale data across jobs. Tests can call
	 * `reset_cache()` directly between cases.
	 *
	 * Gifting note: `WooCommerce_Connection::get_active_subscriptions_for_user()` excludes
	 * gifted subscriptions where the user isn't the recipient. The member branch
	 * (`get_group_subscriptions_for_user()`) doesn't apply that filter — so a gifted group
	 * subscription could be present via membership even when ownership would exclude it.
	 * This mirrors the existing asymmetry in `Access_Rules::has_active_subscription()`.
	 *
	 * @param int        $user_id                  User ID.
	 * @param array|null $product_filter           Optional list of product IDs (same semantics as the public APIs).
	 * @param bool       $include_payment_recovery Whether to also count on-hold subscriptions in payment recovery.
	 *
	 * @return array<int,string> Map of subscription post ID to decoded group name.
	 */
	private static function get_settings_map_for_user( $user_id, $product_filter = null, bool $include_payment_recovery = false ) {
		$user_id = (int) $user_id;
		if ( ! $user_id || ! function_exists( 'wcs_get_subscription' ) ) {
			return [];
		}

		// No blanket eligibility gate here: a user who owns a group subscription sees it
		// regardless of membership eligibility -- ownership isn't membership -- unless
		// they gave up their seat (see is_seatless_owner()). The member
		// branch below (get_group_subscriptions_for_user()) applies its own is_eligible_member()
		// gate, so a non-eligible non-owner still contributes nothing from that side.

		// Normalize the filter so [], null, and unsorted/duplicate inputs share a cache key.
		$normalized_filter = is_array( $product_filter ) && ! empty( $product_filter )
			? array_values( array_unique( array_map( 'absint', $product_filter ) ) )
			: null;
		if ( null !== $normalized_filter ) {
			sort( $normalized_filter, SORT_NUMERIC );
		}
		$cache_key = $user_id . '|' . ( null === $normalized_filter ? '' : implode( ',', $normalized_filter ) ) . '|' . ( $include_payment_recovery ? '1' : '0' );
		if ( isset( self::$names_cache[ $cache_key ] ) ) {
			return self::$names_cache[ $cache_key ];
		}

		$candidates = [];

		// Owned active subscriptions, already filtered by status (and product, if provided) and gifting.
		$owned_ids = WooCommerce_Connection::get_active_subscriptions_for_user(
			$user_id,
			null === $normalized_filter ? [] : $normalized_filter,
			$include_payment_recovery
		);
		foreach ( $owned_ids as $sub_id ) {
			$sub = \wcs_get_subscription( $sub_id );
			if ( $sub && ! self::is_seatless_owner( $user_id, $sub ) ) {
				$candidates[ $sub->get_id() ] = $sub;
			}
		}

		// Member subscriptions (via user meta). Apply status + product filters manually.
		foreach ( self::get_group_subscriptions_for_user( $user_id ) as $sub ) {
			$sub_id = $sub->get_id();
			if ( isset( $candidates[ $sub_id ] ) ) {
				continue;
			}
			$counts = $sub->has_status( WooCommerce_Connection::ACTIVE_SUBSCRIPTION_STATUSES )
				|| ( $include_payment_recovery && WooCommerce_Connection::is_subscription_in_payment_recovery( $sub ) );
			if ( ! $counts ) {
				continue;
			}
			if ( null !== $normalized_filter ) {
				$matches = false;
				foreach ( $normalized_filter as $product_id ) {
					if ( $sub->has_product( $product_id ) ) {
						$matches = true;
						break;
					}
				}
				if ( ! $matches ) {
					continue;
				}
			}
			$candidates[ $sub_id ] = $sub;
		}

		$map = [];
		foreach ( $candidates as $sub_id => $sub ) {
			// Read settings once: it's the authoritative source for `enabled` and `name`.
			$settings = Group_Subscription_Settings::get_subscription_settings( $sub );
			if ( ! self::is_group( $sub, $settings ) ) {
				continue;
			}
			$map[ $sub_id ] = html_entity_decode( (string) $settings['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}

		self::$names_cache[ $cache_key ] = $map;
		return $map;
	}
}
Group_Subscription::init();
