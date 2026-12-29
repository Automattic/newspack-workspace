<?php
/**
 * REST API class for Newspack Group Subscriptions.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Settings class.
 */
class Group_Subscription_API {
	const NAMESPACE = 'newspack-group-subscription/v1';

	/**
	 * Shortest search term /search-users will answer. Below this the term matches
	 * most of the reader base, and every match carries an email address.
	 */
	const SEARCH_USERS_MIN_LENGTH = 2;

	/**
	 * Rows each of the two /search-users queries returns at most. The endpoint
	 * feeds a picker, so a term broad enough to hit the cap is one the caller
	 * should narrow rather than page through. The cap applies before the
	 * is_eligible_member() post-filter, so it has to leave headroom for
	 * ineligible matches.
	 */
	const SEARCH_USERS_LIMIT = 50;
	/**
	 * Initialize hooks.
	 */
	public static function init() {
		\add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
	}

	/**
	 * Register REST API routes.
	 */
	public static function register_routes() {
		// The group management REST routes back the reader-facing My Account UX
		// and the admin meta box, both gated behind the Access Control feature
		// flag. Don't register the routes on un-migrated sites.
		if ( ! Content_Gate::is_newspack_feature_enabled() ) {
			return;
		}
		\register_rest_route(
			self::NAMESPACE,
			'/search-users',
			[
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => [ __CLASS__, 'api_search_users' ],
				'permission_callback' => [ __CLASS__, 'admin_permission_callback' ],
				'args'                => [
					'search'          => [
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
					'subscription_id' => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);
		\register_rest_route(
			self::NAMESPACE,
			'/members',
			[
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => [ __CLASS__, 'api_update_members' ],
				'permission_callback' => [ __CLASS__, 'permission_callback' ],
				'args'                => [
					'subscription_id'   => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'members_to_add'    => [
						'type'     => 'array',
						'items'    => [
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						],
						'required' => false,
					],
					'members_to_remove' => [
						'type'     => 'array',
						'items'    => [
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						],
						'required' => false,
					],
				],
			]
		);
		\register_rest_route(
			self::NAMESPACE,
			'/name',
			[
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => [ __CLASS__, 'api_update_name' ],
				'permission_callback' => [ __CLASS__, 'permission_callback' ],
				'args'                => [
					'subscription_id' => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'name'            => [
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
					'keep_existing'   => [
						'type'    => 'boolean',
						'default' => false,
					],
				],
			]
		);
		\register_rest_route(
			self::NAMESPACE,
			'/invite',
			[
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => [ __CLASS__, 'api_invite' ],
				'permission_callback' => [ __CLASS__, 'permission_callback' ],
				'args'                => [
					'subscription_id' => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'email'           => [
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_email',
					],
				],
			]
		);
		// Invite a pasted list and/or a CSV at once. Without `confirm` it only reports
		// what would happen, so the caller can show the list before anything is sent.
		// With it, a list that doesn't fit the free seats is refused whole, and nothing
		// is sent.
		\register_rest_route(
			self::NAMESPACE,
			'/invite-bulk',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ __CLASS__, 'api_invite_bulk' ],
				'permission_callback' => [ __CLASS__, 'permission_callback' ],
				'args'                => [
					'subscription_id' => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'emails'          => [
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => [ Group_Subscription_Bulk_Invite::class, 'sanitize_input' ],
						'validate_callback' => 'rest_validate_request_arg',
					],
					'csv'             => [
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => [ Group_Subscription_Bulk_Invite::class, 'sanitize_input' ],
						'validate_callback' => 'rest_validate_request_arg',
					],
					'confirm'         => [
						'type'    => 'boolean',
						'default' => false,
					],
				],
			]
		);
		\register_rest_route(
			self::NAMESPACE,
			'/invite',
			[
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => [ __CLASS__, 'api_cancel_invite' ],
				'permission_callback' => [ __CLASS__, 'permission_callback' ],
				'args'                => [
					'subscription_id' => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'email'           => [
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_email',
					],
				],
			]
		);
		\register_rest_route(
			self::NAMESPACE,
			'/invite-link',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ __CLASS__, 'api_generate_invite_link' ],
				'permission_callback' => [ __CLASS__, 'permission_callback' ],
				'args'                => [
					'subscription_id' => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);
		\register_rest_route(
			self::NAMESPACE,
			'/invite-link',
			[
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => [ __CLASS__, 'api_delete_invite_link' ],
				'permission_callback' => [ __CLASS__, 'permission_callback' ],
				'args'                => [
					'subscription_id' => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);
		// Promote/demote a manager. There is no My Account REST equivalent — the
		// reader-facing surface posts a form to admin_post_ — but the rule and the
		// state gate are the same, so the route belongs here beside the member and
		// invite routes rather than in the wizard, keeping one capability model.
		\register_rest_route(
			self::NAMESPACE,
			'/manager',
			[
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => [ __CLASS__, 'api_set_manager_role' ],
				'permission_callback' => [ __CLASS__, 'role_permission_callback' ],
				// Each arg pairs its sanitizer with `rest_validate_request_arg`: WP only
				// injects the default validator when an arg declares NO
				// sanitize_callback, so `enum`/`minimum` on an arg that sanitizes are
				// inert unless the validator is named explicitly.
				'args'                => [
					'subscription_id' => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'user_id'         => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'role'            => [
						'type'              => 'string',
						'required'          => true,
						'enum'              => [ 'manager', 'member' ],
						'validate_callback' => 'rest_validate_request_arg',
					],
				],
			]
		);
		// Adjust the group's seat limit. Admin-only: capacity is sold to the owner,
		// so changing it is a publisher decision with no My Account equivalent.
		\register_rest_route(
			self::NAMESPACE,
			'/seat-limit',
			[
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => [ __CLASS__, 'api_update_seat_limit' ],
				'permission_callback' => [ __CLASS__, 'admin_permission_callback' ],
				'args'                => [
					'subscription_id' => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'limit'           => [
						'type'              => 'integer',
						'required'          => true,
						'minimum'           => 0,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					],
				],
			]
		);
		// Whether the owner holds a seat. Admin-only: the owner's own control is the
		// admin-post form on their My Account group page.
		\register_rest_route(
			self::NAMESPACE,
			'/owner-seat',
			[
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => [ __CLASS__, 'api_set_owner_seat' ],
				'permission_callback' => [ __CLASS__, 'admin_permission_callback' ],
				'args'                => [
					'subscription_id' => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'holds_seat'      => [
						'type'     => 'boolean',
						'required' => true,
					],
				],
			]
		);
		// Hand the group to another reader. Admin-only; see admin_permission_callback().
		\register_rest_route(
			self::NAMESPACE,
			'/owner',
			[
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => [ __CLASS__, 'api_change_owner' ],
				'permission_callback' => [ __CLASS__, 'admin_permission_callback' ],
				'args'                => [
					'subscription_id' => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'user_id'         => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					],
				],
			]
		);
	}

	/**
	 * Permission callback for managing group subscriptions.
	 *
	 * Shared by every route in the namespace apart from the admin-only ones, which
	 * use {@see self::admin_permission_callback()}, and the role change, which uses
	 * {@see self::role_permission_callback()}.
	 *
	 * @param \WP_REST_Request $request The request object.
	 * @return bool Whether the caller may manage the subscription named in the request.
	 */
	public static function permission_callback( $request ) {
		// Neither branch below can legitimately pass for an anonymous caller, so this
		// turns away nothing that works today. It is the boundary at which a regression
		// in either branch would otherwise become an unauthenticated grant.
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$subscription_id = $request->get_param( 'subscription_id' );
		$subscription    = WooCommerce_Subscriptions::sanitize_subscription( $subscription_id );
		if ( ! $subscription ) {
			return false;
		}
		return current_user_can( 'manage_woocommerce' ) || Group_Subscription::user_is_manager( get_current_user_id(), $subscription );
	}

	/**
	 * Permission callback for changing who manages a group.
	 *
	 * Stricter than permission_callback(): promoting and demoting managers is the
	 * owner's call alone, with store admins acting on their behalf. Deferring to
	 * Group_Subscription::user_can_manage_roles() keeps this identical to the rule
	 * the My Account form handler applies.
	 *
	 * @param \WP_REST_Request $request The request object.
	 *
	 * @return bool Whether the user may change roles in this group.
	 */
	public static function role_permission_callback( \WP_REST_Request $request ): bool {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $request->get_param( 'subscription_id' ) );
		if ( ! $subscription ) {
			return false;
		}
		return Group_Subscription::user_can_manage_roles( get_current_user_id(), $subscription );
	}

	/**
	 * Permission callback for the admin-only group routes.
	 *
	 * Owners and managers are refused on all three routes that use it:
	 * - `/search-users` answers about the site's user records, while managing a
	 *   group only authorizes the caller for that group's subscription.
	 * - `/seat-limit` is a publisher decision about what the group was sold.
	 * - `/owner` moves billing, which belongs to the publisher to reassign.
	 *
	 * @param \WP_REST_Request $request The request object.
	 * @return bool Whether the caller is a store admin acting on a real group.
	 */
	public static function admin_permission_callback( $request ) {
		return current_user_can( 'manage_woocommerce' ) && self::permission_callback( $request );
	}

	/**
	 * Resolve the manager an invite link should be minted or deleted as.
	 *
	 * The link itself belongs to the subscription, but Group_Subscription_Invite
	 * still requires a manager to act as, and refuses anyone else. An admin is not
	 * a manager of the groups they administer, so minting under their own ID would
	 * be refused; they act as the owner instead. When this returns 0 minting is
	 * refused outright, while a store admin may still revoke — see
	 * api_delete_invite_link().
	 *
	 * For an owner or a manager this returns their own ID, so the reader-facing
	 * path is unchanged.
	 *
	 * This is why an admin's two ways of inviting are attributed to two different
	 * people, which is intended rather than an oversight. An email invitation
	 * records its actual sender and names them to the recipient
	 * (Group_Subscription_Invite::resolve_invite_sender()); a link records the
	 * manager it was minted as, and an admin is not one. Read the split as what
	 * each thing is: the email is a message from a person, the link is an artifact
	 * of the group. Attributing the email to the owner too would misdirect the
	 * reply.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 *
	 * @return int The manager user ID to act as, or 0 when there is none.
	 */
	public static function resolve_link_manager_id( \WC_Subscription|int $subscription ): int {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription ) {
			return 0;
		}
		$current_user_id = get_current_user_id();
		if ( $current_user_id && Group_Subscription::user_is_manager( $current_user_id, $subscription ) ) {
			return $current_user_id;
		}
		if ( current_user_can( 'manage_woocommerce' ) ) {
			return (int) $subscription->get_user_id();
		}
		return 0;
	}

	/**
	 * The rejection for an invite-link call that resolves to no manager.
	 *
	 * There is nobody to act as when resolve_link_manager_id() returns 0 — an
	 * ownerless subscription, or a caller who is neither a manager nor a store
	 * admin. Minting a link under user 0 would attach it to no account, so the
	 * call is refused rather than passed through. Revoking is not refused for a
	 * store admin: see api_delete_invite_link().
	 *
	 * @return \WP_Error
	 */
	private static function no_link_manager_error(): \WP_Error {
		return new \WP_Error(
			'newspack_group_subscription_no_link_manager',
			sprintf(
				/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
				__( 'This %s has no owner to hold an invite link.', 'newspack-plugin' ),
				Group_Subscription::get_label_lower( 'singular' )
			),
			[ 'status' => 403 ]
		);
	}

	/**
	 * Promote a member to manager, or demote a manager back to a member.
	 *
	 * @param \WP_REST_Request $request The request object.
	 *
	 * @return \WP_REST_Response|\WP_Error The response object.
	 */
	public static function api_set_manager_role( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$subscription_id = $request->get_param( 'subscription_id' );
		// Match the member/invite endpoints: terminal-state subscriptions accept no
		// changes. 409 Conflict, the shared "can't write in this state" status.
		if ( ! Group_Subscription_MyAccount::is_subscription_manageable( $subscription_id ) ) {
			return new \WP_Error(
				'newspack_group_subscription_not_manageable',
				sprintf(
					/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
					__( 'This %s is no longer active, so its managers can\'t be changed.', 'newspack-plugin' ),
					Group_Subscription::get_label_lower( 'singular' )
				),
				[ 'status' => 409 ]
			);
		}
		$user_id = $request->get_param( 'user_id' );
		$result  = 'manager' === $request->get_param( 'role' )
			? Group_Subscription::add_manager( $subscription_id, $user_id )
			: Group_Subscription::remove_manager( $subscription_id, $user_id );
		if ( \is_wp_error( $result ) ) {
			return $result;
		}
		// Echo the resulting manager list so the client can re-render roles without
		// inferring what the server decided.
		return \rest_ensure_response(
			[ 'managers' => array_values( array_map( 'intval', Group_Subscription::get_managers( $subscription_id ) ) ) ]
		);
	}

	/**
	 * Update a group's seat limit.
	 *
	 * A maintenance action, not a billing one: it moves capacity only and never
	 * charges, refunds or changes the subscription's status. Selling the extra
	 * seats is a separate, deliberate step.
	 *
	 * @param \WP_REST_Request $request The request object.
	 *
	 * @return \WP_REST_Response|\WP_Error The response object.
	 */
	public static function api_update_seat_limit( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$subscription_id = $request->get_param( 'subscription_id' );
		$subscription    = WooCommerce_Subscriptions::sanitize_subscription( $subscription_id );
		// Only a real group has a seat limit to move. Mirror api_get_group() and the
		// /manager route (via add_manager()/remove_manager()): a non-group subscription
		// is a 404, not a silent write of limit meta onto something that is not a group.
		if ( ! Group_Subscription::is_group_subscription( $subscription ) ) {
			return new \WP_Error(
				'newspack_group_subscription_not_found',
				sprintf(
					/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
					__( 'That %s could not be found.', 'newspack-plugin' ),
					Group_Subscription::get_label_lower( 'singular' )
				),
				[ 'status' => 404 ]
			);
		}
		if ( ! Group_Subscription_MyAccount::is_subscription_manageable( $subscription_id ) ) {
			return new \WP_Error(
				'newspack_group_subscription_not_manageable',
				sprintf(
					/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
					__( 'This %s is no longer active, so its seat limit can\'t be changed.', 'newspack-plugin' ),
					Group_Subscription::get_label_lower( 'singular' )
				),
				[ 'status' => 409 ]
			);
		}
		$limit = (int) $request->get_param( 'limit' );
		$reserved     = self::reserved_seats( $subscription );

		// 0 is the unlimited sentinel, not "no seats", so it is always acceptable
		// however many seats are committed. Any other value must cover what the
		// group has already promised, so a reduction can't strand a member or a
		// pending invitation.
		if ( $limit > 0 && $limit < $reserved ) {
			return new \WP_Error(
				'newspack_group_subscription_seat_limit_too_low',
				sprintf(
					/* translators: %d: the number of seats already committed to members and pending invitations. */
					__( 'The seat limit cannot be lower than the %d seats already committed to members and pending invitations.', 'newspack-plugin' ),
					$reserved
				),
				[ 'status' => 400 ]
			);
		}

		Group_Subscription_Settings::update_subscription_settings( $subscription, [ 'limit' => $limit ] );
		$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );
		// Echo the stored value: normalize_limit() raises any non-zero limit to a
		// floor of 2, so what was asked for and what was saved can differ.
		return \rest_ensure_response( [ 'seatLimit' => (int) $settings['limit'] ] );
	}

	/**
	 * Set whether the group's owner holds a seat.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function api_set_owner_seat( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$subscription_id = (int) $request->get_param( 'subscription_id' );
		if ( ! Group_Subscription_MyAccount::is_subscription_manageable( $subscription_id ) ) {
			return new \WP_Error(
				'newspack_group_subscription_not_manageable',
				sprintf(
					/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
					__( 'This %s is no longer active, so its seats can\'t be changed.', 'newspack-plugin' ),
					Group_Subscription::get_label_lower( 'singular' )
				),
				[ 'status' => 409 ]
			);
		}
		$holds_seat = (bool) $request->get_param( 'holds_seat' );
		$result     = Group_Subscription::set_owner_seat( $subscription_id, $holds_seat );
		return \is_wp_error( $result ) ? $result : \rest_ensure_response( [ 'ownerHoldsSeat' => $holds_seat ] );
	}

	/**
	 * Change a group's owner.
	 *
	 * @param \WP_REST_Request $request The request object.
	 *
	 * @return \WP_REST_Response|\WP_Error The response object.
	 */
	public static function api_change_owner( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$subscription_id = $request->get_param( 'subscription_id' );
		if ( ! Group_Subscription_MyAccount::is_subscription_manageable( $subscription_id ) ) {
			return new \WP_Error(
				'newspack_group_subscription_not_manageable',
				sprintf(
					/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
					__( 'This %s is no longer active, so its owner can\'t be changed.', 'newspack-plugin' ),
					Group_Subscription::get_label_lower( 'singular' )
				),
				[ 'status' => 409 ]
			);
		}
		$result = Group_Subscription::change_owner( $subscription_id, (int) $request->get_param( 'user_id' ) );
		if ( \is_wp_error( $result ) ) {
			return $result;
		}
		return \rest_ensure_response( [ 'ownerId' => (int) $request->get_param( 'user_id' ) ] );
	}

	/**
	 * The number of seats a group has already committed: everyone holding one plus
	 * every outstanding invitation.
	 *
	 * Expired invitations are excluded — they hold nothing, so they must not pin the
	 * seat limit up.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 *
	 * @return int The committed seat count.
	 */
	public static function reserved_seats( \WC_Subscription|int $subscription ): int {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription ) {
			return 0;
		}
		$pending_invites = Group_Subscription_Invite::get_invites( $subscription, false );
		return Group_Subscription::get_member_count( $subscription ) + count( $pending_invites );
	}

	/**
	 * User search for group subscription.
	 *
	 * Two queries run: one over the user table's own columns, one over first/last
	 * name meta. Both are bounded by SEARCH_USERS_LIMIT and both skip terms shorter
	 * than SEARCH_USERS_MIN_LENGTH, so the endpoint can't be used to page out the
	 * reader base — every row it returns carries an email address. The bounds sit
	 * inside the `newspack_group_subscription_user_query_args` filter, so a
	 * publisher can still widen them.
	 *
	 * @param \WP_REST_Request $request The request object.
	 *
	 * @return \WP_REST_Response The response object.
	 */
	public static function api_search_users( $request ) {
		if ( ! function_exists( 'wcs_get_subscription' ) ) {
			return \rest_ensure_response( new \WP_Error( 'newspack_group_subscription_api', __( 'WooCommerce Subscriptions is not available.', 'newspack-plugin' ) ) );
		}
		$search          = trim( (string) $request->get_param( 'search' ) );
		$subscription_id = $request->get_param( 'subscription_id' );
		$subscription    = wcs_get_subscription( $subscription_id );
		if ( ! $subscription ) {
			return \rest_ensure_response( new \WP_Error( 'newspack_group_subscription_api_search_users', __( 'Subscription not found.', 'newspack-plugin' ) ) );
		}
		// A term this short matches most of the reader base, and every row below
		// carries an email address, so answer with nothing rather than a dump.
		if ( mb_strlen( $search ) < self::SEARCH_USERS_MIN_LENGTH ) {
			return \rest_ensure_response( [] );
		}
		// The candidate query is intentionally NOT role-restricted. Group_Subscription::is_eligible_member()
		// -- which runs the newspack_group_subscription_member_eligible filter -- is the sole authority on
		// who is an eligible group member: any role can be eligible, and a publisher can opt a staff user
		// in (or an otherwise eligible user out) via that filter. A role__in allowlist here would silently
		// exclude eligible users before the predicate ever runs, so results are post-filtered against
		// is_eligible_member() below instead.
		$exclude   = Group_Subscription::get_members( $subscription );
		$exclude[] = $subscription->get_user_id();
		// Each query is capped at SEARCH_USERS_LIMIT candidates ('number' below); results are
		// then post-filtered through is_eligible_member() below, so a response may hold fewer
		// than the cap. A publisher can raise the cap via the
		// newspack_group_subscription_user_query_args filter. The cap applies before that
		// post-filter, so on a large site a search term whose first SEARCH_USERS_LIMIT matches
		// are all ineligible (e.g. staff) returns an empty list even though eligible matches
		// exist further down; raise the cap via the filter above if that bites.
		$query1 = get_users(
			/**
			 * Filter the user query args for searching for group subscription users.
			 *
			 * @param array $query_args Query args.
			 * @param string $query_type Query type: main_query or meta_query.
			 */
			apply_filters(
				'newspack_group_subscription_user_query_args',
				[
					'number'         => self::SEARCH_USERS_LIMIT,
					'fields'         => [ 'ID', 'user_email', 'display_name' ],
					'exclude'        => $exclude,
					'search'         => "*$search*",
					'search_columns' => [ 'ID', 'user_login', 'user_url', 'user_email', 'user_nicename', 'display_name' ],
				],
				'main_query'
			)
		);
		$exclude = array_values( array_unique( array_merge( $exclude, array_column( $query1, 'ID' ) ) ) );
		$query2  = \get_users(
			/**
			 * Filter the user query args for searching for group subscription users.
			 *
			 * @param array $query_args Query args.
			 * @param string $query_type Query type: main_query or meta_query.
			 */
			\apply_filters(
				'newspack_group_subscription_user_query_args',
				[
					'number'     => self::SEARCH_USERS_LIMIT,
					'fields'     => [ 'ID', 'user_email', 'display_name' ],
					'exclude'    => $exclude,
					'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						'relation' => 'OR',
						[
							'key'     => 'first_name',
							'value'   => $search,
							'compare' => 'LIKE',
						],
						[
							'key'     => 'last_name',
							'value'   => $search,
							'compare' => 'LIKE',
						],
					],
				],
				'meta_query'
			)
		);
		$merged = array_merge( $query1, $query2 );
		if ( ! empty( $merged ) ) {
			// Prime the user and user-meta caches once, up front, so the per-candidate
			// is_eligible_member() predicate below (get_user_by() + meta reads + user_can())
			// hits cache instead of issuing two more queries per candidate.
			\cache_users( array_map( 'intval', \wp_list_pluck( $merged, 'ID' ) ) );
		}
		$users = array_map(
			function( $user ) {
				return [
					'id'   => $user->ID,
					'text' => $user->user_email . ' (#' . $user->ID . ')',
					// A picker that filters its options by label needs the name too, or a
					// reader found by name is hidden again on the client.
					'name' => $user->display_name,
				];
			},
			array_filter(
				$merged,
				function( $user ) {
					return Group_Subscription::is_eligible_member( (int) $user->ID );
				}
			)
		);

		// Sort by ID.
		usort(
			$users,
			function( $a, $b ) {
				return $a['id'] <=> $b['id'];
			}
		);
		return \rest_ensure_response( $users );
	}

	/**
	 * Update members for a group subscription.
	 *
	 * @param \WP_REST_Request $request The request object.
	 *
	 * @return \WP_REST_Response The response object.
	 */
	public static function api_update_members( $request ) {
		$subscription_id = $request->get_param( 'subscription_id' );
		// Match the admin-post handlers: terminal-state subscriptions don't accept member changes.
		// 409 Conflict (not 403) so every "can't write in this state" rejection across this
		// endpoint shares one status with update_members()'s member-limit response.
		if ( ! Group_Subscription_MyAccount::is_subscription_manageable( $subscription_id ) ) {
			return \rest_ensure_response(
				new \WP_Error(
					'newspack_group_subscription_not_manageable',
					sprintf(
						/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
						__( 'This %s is no longer active, so its members can\'t be changed.', 'newspack-plugin' ),
						Group_Subscription::get_label_lower( 'singular' )
					),
					[ 'status' => 409 ]
				)
			);
		}
		$members_to_add    = $request->get_param( 'members_to_add' );
		$members_to_remove = $request->get_param( 'members_to_remove' );
		// The shared permission_callback only proves the actor may manage the group;
		// it doesn't stop a manager from removing a peer manager. Enforce the
		// per-target peer-manager rule here, matching the My Account handler, so a
		// forged request can't do what the UI won't offer.
		foreach ( (array) $members_to_remove as $member_to_remove ) {
			if ( ! Group_Subscription::can_actor_remove_member( get_current_user_id(), $member_to_remove, $subscription_id ) ) {
				return \rest_ensure_response(
					new \WP_Error(
						'newspack_group_subscription_remove_not_allowed',
						sprintf(
							/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
							__( 'You do not have permission to remove this member from the %s.', 'newspack-plugin' ),
							Group_Subscription::get_label_lower( 'singular' )
						),
						[ 'status' => 403 ]
					)
				);
			}
		}
		$results = Group_Subscription::update_members( $subscription_id, $members_to_add ?? [], $members_to_remove ?? [] );
		return \rest_ensure_response( $results );
	}

	/**
	 * Rename a group subscription.
	 *
	 * Renaming is metadata-only, so unlike member/invite changes it is NOT gated on the
	 * subscription's state: an owner can still rename a cancelled or expired group to tell
	 * their groups apart in the picker. An empty name clears the override, so the group
	 * name falls back to the product name and then the default group label.
	 *
	 * @param \WP_REST_Request $request The request object.
	 *
	 * @return \WP_REST_Response The response object, carrying the resolved group name.
	 */
	public static function api_update_name( $request ) {
		$subscription_id = $request->get_param( 'subscription_id' );
		$subscription    = WooCommerce_Subscriptions::sanitize_subscription( $subscription_id );
		if ( ! $subscription ) {
			return \rest_ensure_response(
				new \WP_Error(
					'newspack_group_subscription_not_found',
					__( 'Subscription not found.', 'newspack-plugin' ),
					[ 'status' => 404 ]
				)
			);
		}
		// Cap the length to match the input's maxlength, so a client bypassing the field can't
		// store an oversized name that breaks the header/picker layout. mb_substr() needs no
		// mbstring guard: WP core polyfills it in wp-includes/compat.php. Unlike mb_strtolower(),
		// which core does not polyfill, hence the guard in Group_Subscription::get_label_lower().
		$name = mb_substr( trim( (string) $request->get_param( 'name' ) ), 0, Group_Subscription_Settings::GROUP_NAME_MAX_LENGTH );
		// Best effort, not a lock: a name set between this check and the write still loses.
		$kept = (bool) $request->get_param( 'keep_existing' ) && Group_Subscription_Settings::has_name( $subscription );
		if ( ! $kept ) {
			Group_Subscription_Settings::update_subscription_name( $subscription, $name );
		}
		// Return the resolved name so the client can reflect the fallback when the name was cleared.
		$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );
		return \rest_ensure_response(
			[
				'name' => $settings['name'],
				'kept' => $kept,
			]
		);
	}

	/**
	 * Invite a user to a group subscription.
	 *
	 * @param \WP_REST_Request $request The request object.
	 *
	 * @return \WP_REST_Response The response object.
	 */
	public static function api_invite( $request ) {
		$subscription_id = $request->get_param( 'subscription_id' );
		// Email invitations are new invitations, so gate on active state for parity with
		// api_generate_invite_link() and the admin-post handler (verify_active).
		// 409 Conflict: a state-based rejection, matching the other member/invite gates.
		if ( ! Group_Subscription_MyAccount::is_subscription_active( $subscription_id ) ) {
			return \rest_ensure_response(
				new \WP_Error(
					'newspack_group_subscription_not_active',
					sprintf(
						/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
						__( 'This %s is not active, so new invitations can\'t be issued.', 'newspack-plugin' ),
						Group_Subscription::get_label_lower( 'singular' )
					),
					[ 'status' => 409 ]
				)
			);
		}
		$email  = $request->get_param( 'email' );
		$invite = Group_Subscription_Invite::generate_invite( $subscription_id, $email, true, Group_Subscription_Invite::SOURCE_API );
		return \rest_ensure_response( $invite );
	}

	/**
	 * Preview or send invitations for a list of addresses.
	 *
	 * A preview returns the classification and, when the list would be refused (more
	 * new addresses than free seats, or than one send may carry), the refusal message
	 * as `over_limit`. A confirm re-reads the input rather
	 * than trusting the preview, so the seat guard holds even if the group changed in
	 * between.
	 *
	 * @param \WP_REST_Request $request The request object.
	 *
	 * @return \WP_REST_Response|\WP_Error The preview or outcome, or the refusal.
	 */
	public static function api_invite_bulk( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$subscription_id = $request->get_param( 'subscription_id' );
		if ( ! Group_Subscription_MyAccount::is_subscription_active( $subscription_id ) ) {
			return \rest_ensure_response(
				new \WP_Error(
					'newspack_group_subscription_not_active',
					sprintf(
						/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
						__( 'This %s is not active, so new invitations can\'t be issued.', 'newspack-plugin' ),
						Group_Subscription::get_label_lower( 'singular' )
					),
					[ 'status' => 409 ]
				)
			);
		}
		$emails = (string) $request->get_param( 'emails' );
		$csv    = (string) $request->get_param( 'csv' );
		if ( strlen( $emails ) > Group_Subscription_Bulk_Invite::MAX_INPUT_BYTES || strlen( $csv ) > Group_Subscription_Bulk_Invite::MAX_INPUT_BYTES ) {
			return \rest_ensure_response(
				new \WP_Error( 'newspack_group_subscription_bulk_invite_too_large', __( 'This list is too large. Split it into smaller lists.', 'newspack-plugin' ), [ 'status' => 400 ] )
			);
		}
		$entries = Group_Subscription_Bulk_Invite::parse( $emails, $csv );
		if ( empty( $entries ) ) {
			return \rest_ensure_response(
				new \WP_Error( 'newspack_group_subscription_bulk_invite_empty', __( 'No email addresses were found.', 'newspack-plugin' ), [ 'status' => 400 ] )
			);
		}
		if ( count( $entries ) > Group_Subscription_Bulk_Invite::MAX_ENTRIES ) {
			return \rest_ensure_response(
				new \WP_Error(
					'newspack_group_subscription_bulk_invite_too_many_entries',
					sprintf(
						/* translators: %d: the most entries one list may hold. */
						__( 'A list can hold up to %d entries. Split it into smaller lists.', 'newspack-plugin' ),
						Group_Subscription_Bulk_Invite::MAX_ENTRIES
					),
					[ 'status' => 400 ]
				)
			);
		}
		// Only a store admin, who can see every account anyway, is told up front which
		// addresses belong to accounts the group can't hold.
		$check_eligibility = current_user_can( 'manage_woocommerce' );
		if ( $request->get_param( 'confirm' ) ) {
			$result = Group_Subscription_Bulk_Invite::invite( $subscription_id, $entries, $check_eligibility );
			if ( ! \is_wp_error( $result ) ) {
				$result['summary'] = Group_Subscription_Bulk_Invite::describe( $result );
				$result['outcome'] = Group_Subscription_Bulk_Invite::outcome( $result );
				$result['notice']  = '';
				if ( empty( $result['not_sent'] ) && empty( $result['failed'] ) && empty( $result['invalid'] ) && empty( $result['not_eligible'] ) ) {
					$result['notice'] = My_Account_Flash_Notice::query_args( $result['outcome'], 'success' )[ My_Account_Flash_Notice::QUERY_ARG ] ?? '';
				}
			} elseif ( 'newspack_group_subscription_bulk_invite_over_limit' === $result->get_error_code() ) {
				$data = $result->get_error_data();
				$result->add_data( array_merge( $data, [ 'shortfall' => Group_Subscription_Bulk_Invite::seat_shortfall( $data['requested'], $data['seats_available'] ) ] ) );
			}
			return \rest_ensure_response( $result );
		}
		$preview               = Group_Subscription_Bulk_Invite::classify( $subscription_id, $entries, $check_eligibility );
		$refusal               = Group_Subscription_Bulk_Invite::refusal( $preview );
		$preview['over_limit'] = $refusal ? $refusal->get_error_message() : null;
		$preview['summary']    = Group_Subscription_Bulk_Invite::describe( $preview );
		return \rest_ensure_response( $preview );
	}

	/**
	 * Cancel an invite for a group subscription.
	 *
	 * @param \WP_REST_Request $request The request object.
	 *
	 * @return \WP_REST_Response The response object.
	 */
	public static function api_cancel_invite( $request ) {
		$subscription_id = $request->get_param( 'subscription_id' );
		$email           = $request->get_param( 'email' );
		$result = Group_Subscription_Invite::cancel_invite( $subscription_id, $email );
		return \rest_ensure_response( $result );
	}

	/**
	 * Generate an invite-link for a group subscription.
	 *
	 * @param \WP_REST_Request $request The request object.
	 *
	 * @return \WP_REST_Response The response object.
	 */
	public static function api_generate_invite_link( $request ) {
		$subscription_id = $request->get_param( 'subscription_id' );
		// Only active subscriptions can mint new invitations; otherwise a stale token could be
		// left behind on an inactive sub for later reactivation. Deletion stays allowed for cleanup.
		// 409 Conflict: a state-based rejection, matching the other member/invite gates.
		if ( ! Group_Subscription_MyAccount::is_subscription_active( $subscription_id ) ) {
			return \rest_ensure_response(
				new \WP_Error(
					'newspack_group_subscription_not_active',
					sprintf(
						/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
						__( 'This %s is not active, so new invitations can\'t be issued.', 'newspack-plugin' ),
						Group_Subscription::get_label_lower( 'singular' )
					),
					[ 'status' => 409 ]
				)
			);
		}
		$manager_id = self::resolve_link_manager_id( $subscription_id );
		if ( ! $manager_id ) {
			return \rest_ensure_response( self::no_link_manager_error() );
		}
		$result = Group_Subscription_Invite::generate_link_invite( $subscription_id, $manager_id );
		return \rest_ensure_response( $result );
	}

	/**
	 * Delete an invite-link for a group subscription.
	 *
	 * Unlike minting, this does not require a manager to act as. A store admin may revoke the
	 * link of a group whose owner account is gone: the screen shows that link as active with
	 * Disable enabled, and refusing here would leave it working with no way to turn it off.
	 *
	 * @param \WP_REST_Request $request The request object.
	 *
	 * @return \WP_REST_Response The response object.
	 */
	public static function api_delete_invite_link( $request ) {
		$subscription_id = $request->get_param( 'subscription_id' );
		$manager_id      = self::resolve_link_manager_id( $subscription_id );
		$is_store_admin  = current_user_can( 'manage_woocommerce' );
		if ( ! $manager_id && ! $is_store_admin ) {
			return \rest_ensure_response( self::no_link_manager_error() );
		}
		$result = Group_Subscription_Invite::delete_link_invite( $subscription_id, $manager_id, $is_store_admin );
		return \rest_ensure_response( $result );
	}
}
Group_Subscription_API::init();
