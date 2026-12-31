<?php
/**
 * Newspack Group Subscriptions - My Account integration.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * My Account integration class.
 */
class Group_Subscription_MyAccount {
	/**
	 * Manage members endpoint slug.
	 */
	const MANAGE_MEMBERS_ENDPOINT = 'manage-members';

	/**
	 * Group page endpoint slug.
	 */
	const GROUP_ENDPOINT = 'group';

	/**
	 * Nonce action for the invite member form.
	 */
	const INVITE_NONCE_ACTION = 'newspack_group_subscription_invite';

	/**
	 * Nonce action for the cancel invite form.
	 */
	const CANCEL_INVITE_NONCE_ACTION = 'newspack_group_subscription_cancel_invite';

	/**
	 * Nonce action for the remove member form.
	 */
	const REMOVE_MEMBER_NONCE_ACTION = 'newspack_group_subscription_remove_member';

	/**
	 * Nonce action for the leave-group (self-removal) form.
	 */
	const LEAVE_GROUP_NONCE_ACTION = 'newspack_group_subscription_leave_group';

	/**
	 * Nonce action for the make/remove manager forms.
	 */
	const SET_MANAGER_ROLE_NONCE_ACTION = 'newspack_group_subscription_set_manager_role';

	/**
	 * Nonce action for the form where the owner gives up or takes a seat.
	 */
	const SET_OWNER_SEAT_NONCE_ACTION = 'newspack_group_subscription_set_owner_seat';

	/**
	 * Rows a members or invitations table needs before its search field is worth showing.
	 *
	 * @var int
	 */
	const SEARCH_MIN_ROWS = 11;

	/**
	 * Register hooks for the My Account group subscription UI.
	 */
	public static function init() {
		// Gate the entire reader-facing group management surface behind the
		// Access Control feature flag. None of these hooks need to run on sites
		// that haven't been migrated, and the `group` endpoint / management
		// flows should not exist there. The flag composes with the
		// `is_group_page_available()` redirect in `resolve_group_landing()`, which the
		// post-checkout prompt also checks before linking to the group page: the
		// flag is the outer gate, the Memberships check the inner redirect.
		if ( ! Content_Gate::is_newspack_feature_enabled() ) {
			return;
		}
		add_action( 'init', [ __CLASS__, 'flush_rewrite_rules' ] );
		add_filter( 'woocommerce_get_query_vars', [ __CLASS__, 'add_manage_members_endpoint' ] );
		add_filter( 'woocommerce_get_query_vars', [ __CLASS__, 'add_group_endpoint' ] );
		add_action( 'woocommerce_account_' . self::GROUP_ENDPOINT . '_endpoint', [ __CLASS__, 'resolve_group_landing' ] );
		add_action( 'template_redirect', [ __CLASS__, 'redirect_legacy_manage_members' ] );
		add_action( 'template_redirect', [ __CLASS__, 'redirect_one_seat_group_page' ] );
		add_filter( 'wcs_get_users_subscriptions', [ __CLASS__, 'inject_member_group_subscriptions' ], 15, 2 );
		add_filter( 'map_meta_cap', [ __CLASS__, 'grant_group_member_view_order_cap' ], 15, 4 );
		// Remove a departing user from their group memberships before WooCommerce
		// Subscriptions' `delete_user` cascade (priority 10) force-deletes their
		// subscriptions, so the cascade never sees a group owner's subscription as
		// belonging to the member being deleted. See NPPM-3021.
		add_action( 'delete_user', [ __CLASS__, 'remove_deleted_user_from_groups' ], 5 );
		add_action( 'wpmu_delete_user', [ __CLASS__, 'remove_deleted_user_from_groups' ], 5 );
		add_filter( 'wcs_view_subscription_actions', [ __CLASS__, 'view_subscription_actions' ], 13, 3 );
		add_action( 'admin_post_' . self::INVITE_NONCE_ACTION, [ __CLASS__, 'handle_invite_member' ] );
		add_action( 'admin_post_' . self::CANCEL_INVITE_NONCE_ACTION, [ __CLASS__, 'handle_cancel_invite' ] );
		add_action( 'admin_post_' . self::REMOVE_MEMBER_NONCE_ACTION, [ __CLASS__, 'handle_remove_member' ] );
		add_action( 'admin_post_' . self::LEAVE_GROUP_NONCE_ACTION, [ __CLASS__, 'handle_leave_group' ] );
		add_action( 'admin_post_' . self::SET_MANAGER_ROLE_NONCE_ACTION, [ __CLASS__, 'handle_set_manager_role' ] );
		add_action( 'admin_post_' . self::SET_OWNER_SEAT_NONCE_ACTION, [ __CLASS__, 'handle_set_owner_seat' ] );
	}

	/**
	 * Flush rewrite rules for My Account endpoints for group subscriptions.
	 *
	 * The `group` endpoint is now only registered (via `add_group_endpoint()`)
	 * when the Access Control feature flag is on. The option version is bumped
	 * so the first request after the flag turns on re-flushes and regenerates
	 * the endpoint's rewrite rule, regardless of any rules persisted by an
	 * earlier ungated release. On flag-off sites this never runs (the hook is
	 * not registered), so the option stays unset and a later flag flip flushes.
	 */
	public static function flush_rewrite_rules() {
		$rewrite_rules_updated_option_name = 'newspack_group_subscription_rewrite_rules_updated_v3';
		if ( false === get_option( $rewrite_rules_updated_option_name ) ) {
			flush_rewrite_rules(); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules
			update_option( $rewrite_rules_updated_option_name, true );
		}
	}

	/**
	 * Build a URL to a specific group's page.
	 *
	 * @param \WC_Subscription|int $subscription Subscription or subscription ID.
	 *
	 * @return string The URL.
	 */
	public static function get_group_url( $subscription ) {
		$subscription_id = $subscription instanceof \WC_Subscription
			? $subscription->get_id()
			: absint( $subscription );
		return wc_get_endpoint_url(
			self::GROUP_ENDPOINT,
			$subscription_id,
			wc_get_page_permalink( 'myaccount' )
		);
	}

	/**
	 * Whether the group page renders, rather than redirecting to the dashboard.
	 *
	 * @return bool
	 */
	public static function is_group_page_available(): bool {
		return ! Memberships::is_active() && class_exists( __NAMESPACE__ . '\\My_Account_UI_V1' );
	}

	/**
	 * Add manage members query var.
	 *
	 * @param array $query_vars Query vars.
	 *
	 * @return array
	 */
	public static function add_manage_members_endpoint( $query_vars ) {
		$query_vars[ self::MANAGE_MEMBERS_ENDPOINT ] = self::MANAGE_MEMBERS_ENDPOINT;
		return $query_vars;
	}

	/**
	 * Add group query var.
	 *
	 * @param array $query_vars Query vars.
	 *
	 * @return array
	 */
	public static function add_group_endpoint( $query_vars ) {
		$query_vars[ self::GROUP_ENDPOINT ] = self::GROUP_ENDPOINT;
		return $query_vars;
	}

	/**
	 * Handle the new `group` endpoint.
	 *
	 * @param mixed $value Subscription ID passed as the endpoint value, if any.
	 */
	public static function resolve_group_landing( $value ) {
		if ( ! self::is_group_page_available() ) {
			wp_safe_redirect( wc_get_account_endpoint_url( 'dashboard' ) );
			exit;
		}

		$user_id         = \get_current_user_id();
		$subscription_id = absint( $value );

		if ( $subscription_id ) {
			$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription_id );
			if ( ! $subscription || ! Group_Subscription::user_is_manager( $user_id, $subscription ) ) {
				wp_safe_redirect(
					add_query_arg(
						My_Account_Flash_Notice::query_args(
							sprintf(
								/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
								__( 'You do not have permission to manage this %s.', 'newspack-plugin' ),
								Group_Subscription::get_label_lower( 'singular' )
							),
							'error'
						),
						wc_get_account_endpoint_url( 'dashboard' )
					)
				);
				exit;
			}
			self::render_group_page( $subscription );
			return;
		}

		$managed = Group_Subscription::get_managed_subscriptions_for_user( $user_id );
		if ( 0 === count( $managed ) ) {
			wp_safe_redirect( wc_get_account_endpoint_url( 'dashboard' ) );
			exit;
		}
		if ( 1 === count( $managed ) ) {
			self::render_group_page( $managed[0] );
			return;
		}
		self::render_group_picker( $managed );
	}

	/**
	 * Render the group page shell.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 */
	public static function render_group_page( $subscription ) {
		$args = [
			'subscription' => $subscription,
			'actions'      => \wcs_get_all_user_actions_for_subscription( $subscription, \get_current_user_id() ),
		];
		\wc_get_template( 'myaccount/group.php', $args );
	}

	/**
	 * Render the multi-group picker.
	 *
	 * @param \WC_Subscription[] $managed Managed group subscriptions.
	 */
	public static function render_group_picker( $managed ) {
		\wc_get_template( 'myaccount/group-picker.php', [ 'managed' => $managed ] );
	}

	/**
	 * Send the owner of a one-seat subscription from its group page to the subscription
	 * itself, since one seat is not a group and has no group page. Anyone else falls
	 * through to resolve_group_landing()'s own handling.
	 *
	 * Runs on template_redirect, before any output, for the same reason as
	 * redirect_legacy_manage_members().
	 */
	public static function redirect_one_seat_group_page() {
		global $wp;
		$subscription_id = absint( $wp->query_vars[ self::GROUP_ENDPOINT ] ?? 0 );
		if ( ! $subscription_id || ! is_user_logged_in() ) {
			return;
		}
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription_id );
		if ( ! $subscription || get_current_user_id() !== (int) $subscription->get_user_id() || Group_Subscription::is_group( $subscription ) ) {
			return;
		}
		wp_safe_redirect( $subscription->get_view_order_url() );
		exit;
	}

	/**
	 * Redirect the legacy manage-members endpoint to the new group endpoint.
	 *
	 * Runs on template_redirect, before any output, so wp_safe_redirect() can send
	 * headers — the endpoint content action fires too late (page already rendering).
	 */
	public static function redirect_legacy_manage_members() {
		global $wp;
		if ( ! isset( $wp->query_vars[ self::MANAGE_MEMBERS_ENDPOINT ] ) ) {
			return;
		}
		$subscription_id = absint( $wp->query_vars[ self::MANAGE_MEMBERS_ENDPOINT ] );
		$redirect_url    = $subscription_id
			? wc_get_endpoint_url( self::GROUP_ENDPOINT, $subscription_id, wc_get_page_permalink( 'myaccount' ) )
			: wc_get_endpoint_url( self::GROUP_ENDPOINT, '', wc_get_page_permalink( 'myaccount' ) );
		wp_safe_redirect( $redirect_url, $subscription_id ? 308 : 302 );
		exit;
	}

	/**
	 * Filter the actions a group manager or member can take on a subscription.
	 *
	 * Non-manager group members receive an empty actions array (view-only experience).
	 * Non-group subscriptions and off-account-page requests pass through unchanged.
	 *
	 * @param array            $actions      Actions.
	 * @param \WC_Subscription $subscription Subscription.
	 * @param int              $user_id      The user ID.
	 *
	 * @return array
	 */
	public static function view_subscription_actions( $actions, $subscription, $user_id ) {
		if ( ! function_exists( 'is_account_page' ) || ! \is_account_page() || ! Group_Subscription::is_group_subscription( $subscription ) ) {
			return $actions;
		}

		// Non-manager group members get a view-only experience: no actions.
		if ( Group_Subscription::user_is_member( $user_id, $subscription ) ) {
			return [];
		}

		// Managers reach Members via the new Group sidebar entry / tab — no action button needed.
		return $actions;
	}

	/**
	 * Get subscription ID and redirect URL from POST data.
	 *
	 * @return array{ 0: int, 1: string }
	 */
	private static function get_subscription_context(): array {
		// absint() over ?? 0: the null coalesce covers only an absent field, while a
		// present-but-invalid value validates to false — both must land on the int 0
		// this method's contract promises.
		$subscription_id = absint( filter_input( INPUT_POST, 'subscription_id', FILTER_VALIDATE_INT ) );
		$redirect_url    = self::get_group_url( $subscription_id );
		return [ $subscription_id, $redirect_url ];
	}

	/**
	 * Whether the subscription is in a state that accepts manager-driven changes
	 * (invite, remove-member). Terminal statuses block these writes. Cancel-invite
	 * is exempt (permission-only) so stale invites can be cleaned up afterward.
	 *
	 * @param int|\WC_Subscription $subscription Subscription or ID.
	 *
	 * @return bool
	 */
	public static function is_subscription_manageable( $subscription ): bool {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription instanceof \WC_Subscription ) {
			return false;
		}
		return ! $subscription->has_status( [ 'cancelled', 'expired', 'trash' ] );
	}

	/**
	 * Whether the subscription is active enough to issue new invitations.
	 *
	 * @param int|\WC_Subscription $subscription Subscription or ID.
	 *
	 * @return bool
	 */
	public static function is_subscription_active( $subscription ): bool {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription instanceof \WC_Subscription ) {
			return false;
		}
		return $subscription->has_status( WooCommerce_Connection::ACTIVE_SUBSCRIPTION_STATUSES );
	}

	/**
	 * How many of a group's seats are taken, counted as the invite gate counts them: the
	 * owner (unless they gave theirs up), every member and every pending invitation each
	 * hold one.
	 *
	 * @param \WC_Subscription $subscription The group subscription.
	 *
	 * @return array{used: int, capacity: int|null, free: int|null, people: int, members: int, pending: int}
	 *         `capacity` and `free` are null when the group has no seat limit.
	 */
	public static function get_seats( \WC_Subscription $subscription ): array {
		$people  = Group_Subscription::get_member_count( $subscription );
		$pending = count( Group_Subscription_Invite::get_invites( $subscription, false ) );
		return [
			'used'     => $people + $pending,
			'capacity' => Group_Subscription::get_member_capacity( $subscription ),
			'free'     => Group_Subscription_Bulk_Invite::seats_available( $subscription ),
			'people'   => $people,
			'members'  => count( Group_Subscription::get_members( $subscription ) ),
			'pending'  => $pending,
		];
	}

	/**
	 * Whether a table of this many rows gets a search field.
	 *
	 * @param int $row_count Rows in the members or invitations table.
	 *
	 * @return bool
	 */
	public static function has_search( int $row_count ): bool {
		return $row_count >= self::SEARCH_MIN_ROWS;
	}

	/**
	 * Whether a group has a seat limit and no seat left under it.
	 *
	 * @param array{used: int, capacity: int|null, free: int|null, people: int, members: int, pending: int} $seats Seats, from get_seats().
	 *
	 * @return bool
	 */
	public static function is_full( array $seats ): bool {
		return null !== $seats['free'] && 0 === $seats['free'];
	}

	/**
	 * How much of the seats meter to fill, as a percentage.
	 *
	 * @param array{used: int, capacity: int|null, free: int|null, people: int, members: int, pending: int} $seats Seats, from get_seats().
	 *
	 * @return int
	 */
	public static function get_seats_fill( array $seats ): int {
		if ( self::is_full( $seats ) ) {
			return 100;
		}
		if ( empty( $seats['capacity'] ) ) {
			return 0;
		}
		return (int) min( 100, round( 100 * $seats['used'] / $seats['capacity'] ) );
	}

	/**
	 * What a full group's manager can do to make room, offering only what the group has:
	 * an invitation to cancel, a member to remove, or seats to add. Empty when none applies.
	 *
	 * @param array{used: int, capacity: int|null, free: int|null, people: int, members: int, pending: int} $seats            Seats, from get_seats().
	 * @param bool                                                                                          $can_change_seats Whether the reader can add seats, from can_change_seats().
	 *
	 * @return string Unescaped text.
	 */
	public static function get_free_seat_advice( array $seats, bool $can_change_seats ): string {
		if ( $seats['pending'] > 0 && $seats['members'] > 0 ) {
			return __( 'Remove a member or cancel an invitation to free a seat.', 'newspack-plugin' );
		}
		if ( $seats['pending'] > 0 ) {
			return __( 'Cancel an invitation to free a seat.', 'newspack-plugin' );
		}
		if ( $seats['members'] > 0 ) {
			return __( 'Remove a member to free a seat.', 'newspack-plugin' );
		}
		if ( $can_change_seats ) {
			return __( 'Add seats to invite more people.', 'newspack-plugin' );
		}
		return '';
	}

	/**
	 * Why an invitation can't be sent to a full group, and what would make room.
	 *
	 * @param \WC_Subscription $subscription The group subscription.
	 * @param int              $user_id      The reader trying to invite.
	 *
	 * @return string Unescaped text.
	 */
	public static function get_seat_limit_message( \WC_Subscription $subscription, int $user_id ): string {
		$advice = self::get_free_seat_advice( self::get_seats( $subscription ), self::can_change_seats( $subscription, $user_id ) );
		return trim( self::get_seat_limit_sentence() . ' ' . $advice );
	}

	/**
	 * Why the owner can't take a seat in a full group, and what would make room.
	 *
	 * @param \WC_Subscription $subscription The group subscription.
	 *
	 * @return string Unescaped text.
	 */
	public static function get_owner_seat_full_message( \WC_Subscription $subscription ): string {
		// The advice about adding seats speaks of inviting people, so it is left out.
		return trim( __( 'There\'s no free seat for you right now.', 'newspack-plugin' ) . ' ' . self::get_free_seat_advice( self::get_seats( $subscription ), false ) );
	}

	/**
	 * The sentence that says a group is full.
	 *
	 * @return string Unescaped text.
	 */
	private static function get_seat_limit_sentence(): string {
		return sprintf(
			/* translators: %s: lowercase singular group label. */
			__( 'This %s has reached its seat limit.', 'newspack-plugin' ),
			Group_Subscription::get_label_lower( 'singular' )
		);
	}

	/**
	 * The line under the seat count: what would make room when the group is full, or what
	 * holds the seats while invitations are pending. Empty when the count says it all.
	 *
	 * @param array{used: int, capacity: int|null, free: int|null, people: int, members: int, pending: int} $seats            Seats, from get_seats().
	 * @param bool                                                                                          $can_change_seats Whether the reader can add seats, from can_change_seats().
	 *
	 * @return string Unescaped text.
	 */
	public static function get_seats_hint( array $seats, bool $can_change_seats = false ): string {
		if ( self::is_full( $seats ) ) {
			$advice = self::get_free_seat_advice( $seats, $can_change_seats );
			return '' !== $advice ? $advice : self::get_seat_limit_sentence();
		}
		if ( 0 === $seats['pending'] ) {
			return '';
		}
		return sprintf(
			/* translators: 1: number of people in the group, such as "4 members", 2: number of pending invitations, such as "1 pending invitation" */
			__( '%1$s and %2$s. An invitation holds a seat until it\'s accepted, canceled or expires.', 'newspack-plugin' ),
			sprintf(
				/* translators: %s: number of people in the group */
				_n( '%s member', '%s members', $seats['people'], 'newspack-plugin' ),
				number_format_i18n( $seats['people'] )
			),
			sprintf(
				/* translators: %s: number of pending invitations */
				_n( '%s pending invitation', '%s pending invitations', $seats['pending'], 'newspack-plugin' ),
				number_format_i18n( $seats['pending'] )
			)
		);
	}

	/**
	 * The seat count as a phrase, such as "5 of 6 seats used".
	 *
	 * @param array{used: int, capacity: int|null, free: int|null, people: int, members: int, pending: int} $seats Seats, from get_seats().
	 *
	 * @return string Unescaped text.
	 */
	public static function get_seats_label( array $seats ): string {
		if ( null === $seats['capacity'] ) {
			return sprintf(
				/* translators: %s: number of seats taken */
				_n( '%s seat used', '%s seats used', $seats['used'], 'newspack-plugin' ),
				number_format_i18n( $seats['used'] )
			);
		}
		return sprintf(
			/* translators: 1: number of seats taken, 2: number of seats in the group */
			_n( '%1$s of %2$s seat used', '%1$s of %2$s seats used', $seats['capacity'], 'newspack-plugin' ),
			number_format_i18n( $seats['used'] ),
			number_format_i18n( $seats['capacity'] )
		);
	}

	/**
	 * The heading and line of a group page that has no members and no invitations yet. Capacity
	 * goes in the line, so the page shows no seats meter while the group is empty.
	 *
	 * @param array{used: int, capacity: int|null, free: int|null, people: int, members: int, pending: int} $seats     Seats, from get_seats().
	 * @param bool                                                                                          $is_active Whether the group's subscription is active.
	 *
	 * @return array{heading: string, text: string} Unescaped text; `text` is empty only for an inactive group.
	 */
	public static function get_empty_group_copy( array $seats, bool $is_active ): array {
		$group_label_lower = Group_Subscription::get_label_lower( 'singular' );
		if ( ! $is_active ) {
			return [
				'heading' => __( "You haven't added anyone yet", 'newspack-plugin' ),
				'text'    => '',
			];
		}
		$heading = sprintf(
			/* translators: %s: lowercase singular group label, such as "group" or "team". */
			__( 'Invite people to your %s', 'newspack-plugin' ),
			$group_label_lower
		);
		if ( null === $seats['free'] ) {
			return [
				'heading' => $heading,
				'text'    => __( 'You can add as many people as you like. They get everything your subscription includes, at no extra cost.', 'newspack-plugin' ),
			];
		}
		if ( 1 === $seats['free'] ) {
			return [
				'heading' => $heading,
				'text'    => __( 'You can add 1 person. They get everything your subscription includes, at no extra cost.', 'newspack-plugin' ),
			];
		}
		return [
			'heading' => $heading,
			'text'    => sprintf(
				/* translators: %s: number of people the reader can still invite. */
				_n(
					'You can add up to %s person. They get everything your subscription includes, at no extra cost.',
					'You can add up to %s people. They get everything your subscription includes, at no extra cost.',
					$seats['free'],
					'newspack-plugin'
				),
				number_format_i18n( $seats['free'] )
			),
		];
	}

	/**
	 * The name a group member knows a group subscription by: the name its group was given, as
	 * the `newspack_group_subscription_settings` filter leaves it. The owner who pays for it
	 * keeps the subscription's own name, and so does a member whose group was never named, so
	 * a title is never blank.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @param int              $user_id      The reader looking at it.
	 *
	 * @return string The group's name, or an empty string when the subscription keeps its own name.
	 */
	public static function get_member_title( \WC_Subscription $subscription, int $user_id ): string {
		if (
			$user_id === (int) $subscription->get_user_id()
			|| ! Group_Subscription::is_group_subscription( $subscription )
			|| ! Group_Subscription::user_is_member( $user_id, $subscription )
		) {
			return '';
		}
		// The settings fall back to the product's name for a group never named, so only a group
		// with a name of its own takes its title from them.
		if ( '' === trim( (string) $subscription->get_meta( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'name', true ) ) ) {
			return '';
		}
		$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );
		return trim( (string) ( $settings['name'] ?? '' ) );
	}

	/**
	 * The line a group subscription's card and details show about the group: its seats and a
	 * link to the group page for the owner and the managers, and who shares it for any other
	 * member. The group's name is left out where it already titles the subscription.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @param int              $user_id      The reader looking at it.
	 *
	 * @return string Escaped HTML, or an empty string when the subscription isn't a group.
	 */
	public static function get_group_line( \WC_Subscription $subscription, int $user_id ): string {
		if ( ! Group_Subscription::is_group_subscription( $subscription ) ) {
			return '';
		}
		$settings   = Group_Subscription_Settings::get_subscription_settings( $subscription );
		$group_name = '' === self::get_member_title( $subscription, $user_id ) ? trim( (string) ( $settings['name'] ?? '' ) ) : '';
		$is_owner   = $user_id === (int) $subscription->get_user_id();
		$manages    = $is_owner || Group_Subscription::user_is_manager( $user_id, $subscription );
		$parts      = [];
		if ( $manages ) {
			$seats   = self::get_seats_label( self::get_seats( $subscription ) );
			$parts[] = '' !== $group_name
				? sprintf(
					/* translators: 1: group name, 2: seat count, such as "5 of 6 seats used" */
					\esc_html__( '%1$s: %2$s', 'newspack-plugin' ),
					'<bdi>' . \esc_html( $group_name ) . '</bdi>',
					\esc_html( $seats )
				)
				: \esc_html( $seats );
		} else {
			$owner = \get_user_by( 'id', $subscription->get_user_id() );
			if ( $owner ) {
				$parts[] = \esc_html(
					sprintf(
						/* translators: %s: name of the person who shares the group subscription */
						__( 'Shared by %s', 'newspack-plugin' ),
						newspack_get_user_display_label( $owner )
					)
				);
			}
		}
		if ( $manages && Content_Gate::is_newspack_feature_enabled() && self::is_group_page_available() ) {
			$parts[] = sprintf(
				'<a href="%1$s" class="newspack-ui__link newspack-my-account__overview-nowrap">%2$s</a>',
				\esc_url( self::get_group_url( $subscription ) ),
				\esc_html(
					sprintf(
						/* translators: %s: lowercase singular group label, such as "group" or "team" */
						__( 'Manage %s', 'newspack-plugin' ),
						Group_Subscription::get_label_lower( 'singular' )
					)
				)
			);
		}
		return implode( ' <span aria-hidden="true">&middot;</span> ', $parts );
	}

	/**
	 * The label of the action that takes a member out of a group, such as "Leave group".
	 *
	 * @return string
	 */
	public static function get_leave_label(): string {
		return sprintf(
			/* translators: %s: lowercase singular group label. */
			__( 'Leave %s', 'newspack-plugin' ),
			Group_Subscription::get_label_lower( 'singular' )
		);
	}

	/**
	 * Whether a user may change the number of seats on a group subscription.
	 *
	 * A seat change rides WooCommerce Subscriptions' native switch, which rewrites
	 * the subscription's own line item and bills the difference — so it belongs to
	 * the owner who pays for it, never to a manager, and only while the
	 * subscription is still active. A flat-priced group sells no seats at all, and
	 * a subscription with no line item has nothing for the switch to rewrite.
	 *
	 * The last word belongs to WooCommerce Subscriptions, which refuses a switch
	 * for reasons this class knows nothing about — a payment gateway that cannot
	 * change the billed amount, a subscription with no parent order. A "Change
	 * seats" button it would refuse is a button that goes nowhere.
	 *
	 * @param int|\WC_Subscription $subscription Subscription or ID.
	 * @param int                  $user_id      User ID to check.
	 *
	 * @return bool
	 */
	public static function can_change_seats( $subscription, $user_id ): bool {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription instanceof \WC_Subscription ) {
			return false;
		}
		$user_id = (int) $user_id;
		if ( ! $user_id || $user_id !== (int) $subscription->get_user_id() ) {
			return false;
		}
		if ( ! self::is_subscription_active( $subscription ) ) {
			return false;
		}
		if ( ! Group_Subscription_Settings::is_per_seat( $subscription ) ) {
			return false;
		}
		$seat_item = Group_Subscription_Settings::get_seat_line_item( $subscription );
		if ( ! $seat_item ) {
			return false;
		}
		return self::is_item_switchable( $seat_item, $subscription, $user_id );
	}

	/**
	 * Whether WooCommerce Subscriptions would let this user switch this line item.
	 *
	 * `can_item_be_switched_by_user()` is the same test WooCommerce Subscriptions
	 * applies to its own switch link, so asking it is what keeps our link and
	 * theirs in agreement. Older releases without it fall back to the product-type
	 * gate that decides most of its answer.
	 *
	 * @param \WC_Order_Item_Product $item         The subscription's seat line item.
	 * @param \WC_Subscription       $subscription The subscription.
	 * @param int                    $user_id      User the switch would belong to.
	 *
	 * @return bool
	 */
	private static function is_item_switchable( $item, $subscription, $user_id ): bool {
		if ( method_exists( '\WC_Subscriptions_Switcher', 'can_item_be_switched_by_user' ) ) {
			return (bool) \WC_Subscriptions_Switcher::can_item_be_switched_by_user( $item, $subscription, $user_id );
		}
		if ( function_exists( 'wcs_is_product_switchable_type' ) ) {
			return (bool) wcs_is_product_switchable_type( wcs_get_canonical_product_id( $item ) );
		}
		return true;
	}

	/**
	 * Verify the subscription accepts manager changes, redirecting with an error on failure.
	 *
	 * @param int    $subscription_id Subscription ID.
	 * @param string $redirect_url    URL to redirect to on failure.
	 * @param string $active_tab      Active tab slug for the redirect.
	 */
	private static function verify_manageable( $subscription_id, $redirect_url, $active_tab ): void {
		if ( self::is_subscription_manageable( $subscription_id ) ) {
			return;
		}
		$error_message = sprintf(
			/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
			__( 'This %s is no longer active, so its members can\'t be changed.', 'newspack-plugin' ),
			Group_Subscription::get_label_lower( 'singular' )
		);
		self::redirect(
			new \WP_Error( 'newspack_group_subscription_inactive', $error_message ),
			$redirect_url,
			$active_tab,
			$error_message
		);
	}

	/**
	 * Verify the subscription is active enough to issue invitations, redirecting with an error on failure.
	 *
	 * @param int    $subscription_id Subscription ID.
	 * @param string $redirect_url    URL to redirect to on failure.
	 * @param string $active_tab      Active tab slug for the redirect.
	 */
	private static function verify_active( $subscription_id, $redirect_url, $active_tab ): void {
		if ( self::is_subscription_active( $subscription_id ) ) {
			return;
		}
		$error_message = sprintf(
			/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
			__( 'This %s is not active, so new invitations can\'t be issued.', 'newspack-plugin' ),
			Group_Subscription::get_label_lower( 'singular' )
		);
		self::redirect(
			new \WP_Error( 'newspack_group_subscription_inactive', $error_message ),
			$redirect_url,
			$active_tab,
			$error_message
		);
	}

	/**
	 * Verify the current user has permission to manage the subscription, redirecting on failure.
	 *
	 * @param int         $subscription_id Subscription ID.
	 * @param string      $redirect_url    URL to redirect to on failure.
	 * @param string      $active_tab      Active tab slug for the redirect.
	 * @param string|null $error_message   Error message to display.
	 */
	private static function verify_permission( $subscription_id, $redirect_url, $active_tab, $error_message = null ): void {
		if ( ! $error_message ) {
			$error_message = sprintf(
				/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
				__( 'You do not have permission to manage members for this %s.', 'newspack-plugin' ),
				Group_Subscription::get_label_lower( 'singular' )
			);
		}
		$request = new \WP_REST_Request();
		$request->set_param( 'subscription_id', $subscription_id );
		if ( ! Group_Subscription_API::permission_callback( $request ) ) {
			self::redirect(
				new \WP_Error( 'newspack_group_subscription_permission_denied', $error_message ),
				$redirect_url,
				$active_tab,
				$error_message
			);
		}
	}

	/**
	 * Redirect with a success or error message depending on the action result.
	 *
	 * @param \WP_Error|mixed $result          Result of the action.
	 * @param string          $redirect_url    URL to redirect to.
	 * @param string          $active_tab      Active tab slug for the redirect.
	 * @param string          $success_message Success message to display.
	 */
	private static function redirect( $result, $redirect_url, $active_tab, $success_message ): never {
		$query_args = My_Account_Flash_Notice::query_args(
			is_wp_error( $result ) ? $result->get_error_message() : $success_message,
			is_wp_error( $result ) ? 'error' : 'success'
		);
		$query_args['activeTab'] = $active_tab;
		wp_safe_redirect(
			add_query_arg( $query_args, $redirect_url )
		);
		exit;
	}

	/**
	 * Handle the invite member form submission.
	 */
	public static function handle_invite_member(): never {
		check_admin_referer( self::INVITE_NONCE_ACTION );
		[ $subscription_id, $redirect_url ] = self::get_subscription_context();
		self::verify_permission( $subscription_id, $redirect_url, 'invites' );
		self::verify_active( $subscription_id, $redirect_url, 'invites' );

		// The invite field takes a list, which the page's script sends to the review step
		// instead. A list that reaches this handler anyway would lose its separators, or a
		// `Name <address>` its brackets, to the email filter and could fuse into one
		// valid-looking address, so it is refused. Separators around a single address are
		// only trimmed.
		$typed  = isset( $_POST['newspack-group-subscription-invite-email'] ) ? wp_unslash( $_POST['newspack-group-subscription-invite-email'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only checked for separators here; FILTER_SANITIZE_EMAIL and is_email() clean the address that is used.
		$typed  = trim( (string) $typed, " \t\n\r\0\x0B,;" );
		$email  = (string) filter_var( $typed, FILTER_SANITIZE_EMAIL );
		$invite = preg_match( '/[\s,;<>]/', $typed )
			? new \WP_Error( 'newspack_group_subscription_invite_several_emails', __( 'Enter one email address at a time.', 'newspack-plugin' ) )
			: Group_Subscription_Invite::generate_invite( $subscription_id, $email, true, Group_Subscription_Invite::SOURCE_MY_ACCOUNT );

		self::redirect(
			$invite,
			$redirect_url,
			'invites',
			sprintf(
				/* translators: %1$s: invited email address; %2$s: lowercase singular group label. */
				__( '%1$s has been invited to become a member of this %2$s.', 'newspack-plugin' ),
				$email,
				Group_Subscription::get_label_lower( 'singular' )
			)
		);
	}

	/**
	 * Handle the cancel invite form submission.
	 */
	public static function handle_cancel_invite() {
		check_admin_referer( self::CANCEL_INVITE_NONCE_ACTION );
		[ $subscription_id, $redirect_url ] = self::get_subscription_context();
		self::verify_permission( $subscription_id, $redirect_url, 'invites' );

		$email  = filter_input( INPUT_POST, 'email', FILTER_SANITIZE_EMAIL ) ?? '';
		$result = Group_Subscription_Invite::cancel_invite( $subscription_id, $email );

		self::redirect(
			$result,
			$redirect_url,
			'invites',
			sprintf(
				// translators: %s: The canceled invitation's email address.
				__( 'The invitation for %s has been canceled.', 'newspack-plugin' ),
				$email
			)
		);
	}

	/**
	 * Whether the Newspack v1 My Account UI is active.
	 *
	 * The member-facing protections that hide the owner's billing details live only
	 * in the v1 templates. On the legacy/core WooCommerce UI those protections are
	 * absent, so member subscription access must not be granted there. This mirrors
	 * the conditions under which the v1 templates are actually loaded
	 * (see WooCommerce_My_Account::init): Reader Activation enabled AND version >= 1.0.0.
	 *
	 * @return bool
	 */
	private static function is_v1_my_account_active(): bool {
		return Reader_Activation::is_enabled()
			&& version_compare( WooCommerce_My_Account::get_version(), '1.0.0', '>=' );
	}

	/**
	 * Inject group subscriptions the current user is a member of into the subscriptions list.
	 *
	 * Only runs on My Account pages to avoid side effects (e.g. trial limit checks)
	 * in non-account contexts.
	 *
	 * @param array $subscriptions Existing subscriptions keyed by subscription ID.
	 * @param int   $user_id       The user ID.
	 *
	 * @return array
	 */
	public static function inject_member_group_subscriptions( $subscriptions, $user_id ) {
		// Never inject during a user-deletion cascade. WCS's trash_users_subscriptions()
		// is hooked on `delete_user` and force-deletes every subscription that
		// wcs_get_users_subscriptions() returns; because self-service account deletion
		// runs on the My Account page (is_account_page() is true), injecting a member's
		// group subscription here would feed the *owner's* subscription into that cascade
		// and permanently delete it. See NPPM-3021.
		if ( doing_action( 'delete_user' ) || doing_action( 'wpmu_delete_user' ) ) {
			return $subscriptions;
		}
		if ( ! function_exists( 'is_account_page' ) || ! \is_account_page() ) {
			return $subscriptions;
		}
		// Only augment the list when a member is viewing their OWN account. This keeps the
		// member-injection out of any wcs_get_users_subscriptions( $other_user ) call that
		// runs in an account-page request (admin/cross-user reads, or a contact sync), which
		// must only ever see the subscriptions the user actually owns. See NPPM-3021.
		if ( (int) $user_id !== \get_current_user_id() ) {
			return $subscriptions;
		}
		// The legacy/core My Account UI has no member-safe templates, so don't surface
		// the owner's subscription (and its billing details) there.
		if ( ! self::is_v1_my_account_active() ) {
			return $subscriptions;
		}
		// Don't add Group Subscription features to My Account when Woo Memberships
		// is active. TODO: Remove this once Access Control is fully released.
		// Mirrors the suppression that used to live in Group_Subscription::is_group_subscription(),
		// preserved here at the UI layer now that data-layer callers always see the canonical state.
		if ( Memberships::is_active() ) {
			return $subscriptions;
		}
		$existing_ids        = array_keys( $subscriptions );
		$group_subscriptions = Group_Subscription::get_group_subscriptions_for_user( $user_id );
		foreach ( $group_subscriptions as $group_subscription ) {
			if ( ! ( $group_subscription instanceof \WC_Subscription ) ) {
				continue;
			}
			if ( $group_subscription->has_status( 'trash' ) ) {
				continue;
			}
			if ( in_array( $group_subscription->get_id(), $existing_ids, true ) ) {
				continue;
			}
			$subscriptions[ $group_subscription->get_id() ] = $group_subscription;
		}
		return $subscriptions;
	}

	/**
	 * Remove a user from every group they are a member of before the user is deleted.
	 *
	 * Hooked on `delete_user` (and `wpmu_delete_user`) at priority 5 — ahead of
	 * WooCommerce Subscriptions' WC_Subscriptions_Manager::trash_users_subscriptions()
	 * at the default priority 10, which force-deletes every subscription that
	 * wcs_get_users_subscriptions() returns for the deleted user. Clearing the
	 * departing member's group membership here means the cascade no longer resolves a
	 * group owner's subscription as one of the member's own. This is the primary fix;
	 * the doing_action( 'delete_user' ) guards in inject_member_group_subscriptions()
	 * and grant_group_member_view_order_cap() are defense-in-depth. See NPPM-3021.
	 *
	 * Deleting only the membership meta (not going through update_members()) avoids
	 * that method's side effects, e.g. re-enabling a disabled group subscription.
	 *
	 * @param int $user_id The ID of the user being deleted.
	 */
	public static function remove_deleted_user_from_groups( $user_id ) {
		$group_ids = Group_Subscription::get_group_subscriptions_for_user( $user_id, true );
		$left_ids  = [];
		foreach ( $group_ids as $subscription_id ) {
			if ( \delete_user_meta( $user_id, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $subscription_id ) ) {
				$left_ids[] = $subscription_id;
			}
			\delete_user_meta( $user_id, Group_Subscription::get_member_joined_meta_key( $subscription_id ) );
		}
		if ( ! empty( $left_ids ) ) {
			Group_Subscription::announce_memberships_changed( (int) $user_id, [], $left_ids );
		}
	}

	/**
	 * Grant the `view_order` capability to group subscription members on My Account pages.
	 *
	 * WCS checks current_user_can( 'view_order', $subscription->get_id() ) before rendering
	 * the view-subscription template. WC maps view_order → manage_woocommerce for non-owners.
	 * We override this to 'read' (a primitive cap all logged-in users have) for group members.
	 *
	 * @param string[] $caps    Primitive capabilities required.
	 * @param string   $cap     The meta capability being checked.
	 * @param int      $user_id The user ID.
	 * @param array    $args    Additional arguments; $args[0] is the post/order ID.
	 *
	 * @return string[]
	 */
	public static function grant_group_member_view_order_cap( $caps, $cap, $user_id, $args ) {
		// Don't elevate caps during a user-deletion cascade (defense-in-depth alongside the
		// same guard in inject_member_group_subscriptions()). See NPPM-3021.
		if ( doing_action( 'delete_user' ) || doing_action( 'wpmu_delete_user' ) ) {
			return $caps;
		}
		if ( 'view_order' !== $cap || ! function_exists( 'is_account_page' ) || ! \is_account_page() ) {
			return $caps;
		}
		// Without the v1 member-safe subscription view, granting access would expose
		// the owner's billing details via the stock WooCommerce template.
		if ( ! self::is_v1_my_account_active() ) {
			return $caps;
		}
		$order_id     = isset( $args[0] ) ? absint( $args[0] ) : 0;
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $order_id );
		if ( ! $subscription || $subscription->has_status( 'trash' ) ) {
			return $caps;
		}
		if ( Group_Subscription::user_is_member( $user_id, $subscription ) ) {
			return [ 'read' ];
		}
		return $caps;
	}

	/**
	 * Handle the leave-group form submission (a member removing themselves).
	 *
	 * Unlike manager-driven mutations, this is allowed even on cancelled
	 * subscriptions — a member should always be able to walk away.
	 */
	public static function handle_leave_group() {
		check_admin_referer( self::LEAVE_GROUP_NONCE_ACTION );
		$subscription_id = isset( $_POST['subscription_id'] ) ? absint( wp_unslash( $_POST['subscription_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$user_id         = get_current_user_id();
		$dashboard_url   = function_exists( 'wc_get_account_endpoint_url' )
			? wc_get_account_endpoint_url( 'dashboard' )
			: home_url();

		if ( ! $user_id || ! Group_Subscription::user_is_member( $user_id, $subscription_id ) ) {
			$not_member_message = sprintf(
				/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
				__( 'You are not a member of this %s.', 'newspack-plugin' ),
				Group_Subscription::get_label_lower( 'singular' )
			);
			self::redirect(
				new \WP_Error( 'newspack_group_subscription_not_a_member', $not_member_message ),
				$dashboard_url,
				'',
				$not_member_message
			);
		}

		$result = Group_Subscription::update_members( $subscription_id, [], [ $user_id ] );

		self::redirect(
			$result,
			$dashboard_url,
			'',
			sprintf(
				/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
				__( 'You have left the %s.', 'newspack-plugin' ),
				Group_Subscription::get_label_lower( 'singular' )
			)
		);
	}

	/**
	 * Handle the remove member form submission.
	 */
	public static function handle_remove_member() {
		check_admin_referer( self::REMOVE_MEMBER_NONCE_ACTION );
		[ $subscription_id, $redirect_url ] = self::get_subscription_context();
		self::verify_permission( $subscription_id, $redirect_url, 'members' );
		self::verify_manageable( $subscription_id, $redirect_url, 'members' );

		$member_id = filter_input( INPUT_POST, 'member_id', FILTER_VALIDATE_INT ) ?? 0;
		// verify_permission() only proves the actor may manage this group at all;
		// the peer-manager rule (a manager can't remove another manager) is enforced
		// here so a forged POST can't do what the UI won't offer.
		if ( ! Group_Subscription::can_actor_remove_member( get_current_user_id(), $member_id, $subscription_id ) ) {
			$error_message = sprintf(
				/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
				__( 'You do not have permission to remove this member from the %s.', 'newspack-plugin' ),
				Group_Subscription::get_label_lower( 'singular' )
			);
			self::redirect(
				new \WP_Error( 'newspack_group_subscription_remove_not_allowed', $error_message ),
				$redirect_url,
				'members',
				$error_message
			);
		}
		$result = Group_Subscription::update_members( $subscription_id, [], [ $member_id ] );

		$member_label = newspack_get_user_display_label( $member_id );
		if ( '' === $member_label ) {
			$member_label = (string) $member_id;
		}

		self::redirect(
			$result,
			$redirect_url,
			'members',
			sprintf(
				/* translators: 1: removed member's name or email, 2: lowercase singular group label. */
				__( '%1$s has been removed from this %2$s.', 'newspack-plugin' ),
				$member_label,
				Group_Subscription::get_label_lower( 'singular' )
			)
		);
	}

	/**
	 * Handle the make/remove manager form submission.
	 *
	 * Gated to the subscription owner — or a store admin acting on the owner's
	 * behalf (the admin-side parity). An instant action with no confirm step,
	 * mirroring the admin prototype: promote/demote stays with the person who
	 * owns the billing, so managers cannot change peer roles.
	 */
	public static function handle_set_manager_role() {
		check_admin_referer( self::SET_MANAGER_ROLE_NONCE_ACTION );
		[ $subscription_id, $redirect_url ] = self::get_subscription_context();

		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription_id );
		// Group_Subscription::user_can_manage_roles() is the single authority for
		// this rule, shared with the REST endpoint the admin wizard writes through,
		// so the two surfaces cannot drift. It carries the uid-0 guard that keeps a
		// logged-out request from reading as the owner of an ownerless subscription.
		if ( ! Group_Subscription::user_can_manage_roles( get_current_user_id(), $subscription ) ) {
			$error_message = sprintf(
				/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
				__( 'Only the owner can change who manages this %s.', 'newspack-plugin' ),
				Group_Subscription::get_label_lower( 'singular' )
			);
			self::redirect(
				new \WP_Error( 'newspack_group_subscription_role_permission', $error_message ),
				$redirect_url,
				'members',
				$error_message
			);
		}
		self::verify_manageable( $subscription_id, $redirect_url, 'members' );

		$member_id = absint( filter_input( INPUT_POST, 'member_id', FILTER_VALIDATE_INT ) );
		$role      = 'manager' === filter_input( INPUT_POST, 'role', FILTER_SANITIZE_SPECIAL_CHARS ) ? 'manager' : 'member';
		$result    = 'manager' === $role
			? Group_Subscription::add_manager( $subscription, $member_id )
			: Group_Subscription::remove_manager( $subscription, $member_id );

		$member = get_userdata( $member_id );
		$name   = $member ? newspack_get_user_display_label( $member ) : __( 'This member', 'newspack-plugin' );

		if ( 'manager' === $role ) {
			/* translators: %s: member display name. */
			$success_message = sprintf( __( '%s is now a manager.', 'newspack-plugin' ), $name );
		} else {
			/* translators: %s: member display name. */
			$success_message = sprintf( __( '%s is no longer a manager.', 'newspack-plugin' ), $name );
			// Demoting a manager leaves the group's invite link working, and the two controls sit
			// on the same page, so name the one that does stop a link in circulation. Only when
			// there is a live link to stop: the read runs after the demotion, so a legacy key the
			// removal has just revoked is already gone from it.
			if ( Group_Subscription_Invite::get_link_invite( $subscription ) ) {
				$success_message .= ' ' . __( 'To stop the invite link for this group, regenerate it.', 'newspack-plugin' );
			}
		}

		self::redirect( $result, $redirect_url, 'members', $success_message );
	}

	/**
	 * Handle the form where the owner gives up their seat or takes one again. Only the
	 * owner decides here: site staff have their own control in wp-admin.
	 */
	public static function handle_set_owner_seat(): never {
		check_admin_referer( self::SET_OWNER_SEAT_NONCE_ACTION );
		[ $subscription_id, $redirect_url ] = self::get_subscription_context();

		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription_id );
		if ( ! $subscription || ! get_current_user_id() || get_current_user_id() !== (int) $subscription->get_user_id() ) {
			$error_message = sprintf(
				/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
				__( 'Only the owner of this %s can change this.', 'newspack-plugin' ),
				Group_Subscription::get_label_lower( 'singular' )
			);
			self::redirect( new \WP_Error( 'newspack_group_subscription_owner_seat_permission', $error_message ), $redirect_url, 'members', $error_message );
		}
		self::verify_manageable( $subscription_id, $redirect_url, 'members' );

		$seat = filter_input( INPUT_POST, 'seat', FILTER_SANITIZE_SPECIAL_CHARS );
		if ( ! in_array( $seat, [ 'take', 'give_up' ], true ) ) {
			$error_message = __( 'Something went wrong. Try again.', 'newspack-plugin' );
			self::redirect( new \WP_Error( 'newspack_group_subscription_owner_seat_invalid', $error_message ), $redirect_url, 'members', $error_message );
		}
		$holds_seat = 'take' === $seat;
		$result     = Group_Subscription::set_owner_seat( $subscription, $holds_seat );
		if ( is_wp_error( $result ) && self::is_full( self::get_seats( $subscription ) ) ) {
			// Written for the owner, naming only what they can do to make room.
			$result = new \WP_Error( $result->get_error_code(), self::get_owner_seat_full_message( $subscription ) );
		}
		self::redirect(
			$result,
			$redirect_url,
			'members',
			$holds_seat
				? __( 'You now have a seat.', 'newspack-plugin' )
				: __( 'You gave up your seat.', 'newspack-plugin' )
		);
	}
}
Group_Subscription_MyAccount::init();
