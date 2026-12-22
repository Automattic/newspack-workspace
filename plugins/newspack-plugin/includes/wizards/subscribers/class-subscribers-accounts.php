<?php
/**
 * Subscribers wizard account actions.
 *
 * Fixes for a reader whose subscription sits on a different account from the
 * one they sign in with. Audience Management signs readers in by email, so a
 * reader who types an email that is not on their subscription account gets a
 * new, empty account and meets the paywall. Two fixes, from the person profile:
 *
 * - Change email: the subscription account takes the email the reader uses.
 *   When an empty account already holds that email, it is deleted first, so
 *   the email is free. Orders, saved cards, the Stripe customer and the
 *   newsletter contact all stay with the subscription account.
 * - Move subscription: one individual subscription changes customer, for when
 *   both accounts have history of their own and neither can be deleted.
 *
 * An empty account on its own profile also lists the accounts it most likely
 * duplicates (likely_accounts()), so the admin who finds a reader by the email
 * they gave lands one click from the fix.
 *
 * @package Newspack
 */

namespace Newspack;

use Newspack\Reader_Activation\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Account actions for the Subscribers wizard.
 */
class Subscribers_Accounts {

	/**
	 * REST base under the Newspack namespace, matching the wizard's slug.
	 *
	 * @var string
	 */
	const REST_BASE = '/wizard/newspack-subscribers';

	/**
	 * The subscription statuses a move or a billing-email change applies to:
	 * the ones that still renew or still grant access.
	 *
	 * @var string[]
	 */
	const LIVE_STATUSES = [ 'active', 'on-hold', 'pending-cancel' ];

	/**
	 * How many likely accounts an empty account's profile lists.
	 *
	 * @var int
	 */
	const LIKELY_ACCOUNTS_LIMIT = 5;

	/**
	 * How many accounts with a matching name or email are considered for that
	 * list. Most hold no subscription and are dropped, so a common name needs
	 * more candidates than the list shows.
	 *
	 * @var int
	 */
	const LIKELY_ACCOUNTS_CANDIDATES = 50;

	/**
	 * The shortest email local part that is matched against other accounts.
	 * Shorter ones ("jo@") match unrelated people too often.
	 *
	 * @var int
	 */
	const MIN_LOCAL_PART_LENGTH = 3;

	/**
	 * Register the account-action routes.
	 *
	 * Called from Subscribers_Wizard::register_api_endpoints(), so these routes
	 * exist exactly when the wizard's own routes do and share its permission check.
	 *
	 * @param callable $permission_callback The wizard's api_permissions_check.
	 */
	public static function register_routes( $permission_callback ) {
		$id_arg    = [
			'type'              => 'integer',
			'required'          => true,
			'minimum'           => 1,
			'sanitize_callback' => 'absint',
			'validate_callback' => 'rest_validate_request_arg',
		];
		$email_arg = [
			'type'              => 'string',
			'required'          => true,
			'sanitize_callback' => static fn( $email ) => trim( (string) $email ),
		];

		register_rest_route(
			NEWSPACK_API_NAMESPACE,
			self::REST_BASE . '/subscribers/(?P<id>\d+)/email-check',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'api_check_email' ],
				'permission_callback' => $permission_callback,
				'args'                => [
					'id'    => $id_arg,
					'email' => $email_arg,
				],
			]
		);

		register_rest_route(
			NEWSPACK_API_NAMESPACE,
			self::REST_BASE . '/subscribers/(?P<id>\d+)/email',
			[
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => [ __CLASS__, 'api_change_email' ],
				'permission_callback' => $permission_callback,
				'args'                => [
					'id'              => $id_arg,
					'email'           => $email_arg,
					// The empty account the admin agreed to delete. The server deletes
					// only this account, and only if it still holds the email and is
					// still empty, so a stale dialog cannot delete anything else.
					'replace_user_id' => [
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);

		register_rest_route(
			NEWSPACK_API_NAMESPACE,
			self::REST_BASE . '/subscriptions/(?P<id>\d+)/move',
			[
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => [ __CLASS__, 'api_move_subscription' ],
				'permission_callback' => $permission_callback,
				'args'                => [
					'id'          => $id_arg,
					// The reader the admin believes holds the subscription now,
					// cross-checked so a stale tab cannot move another reader's plan.
					'customer_id' => $id_arg,
					'to_user_id'  => $id_arg,
				],
			]
		);
	}

	/**
	 * GET what changing a reader's email to a given address would do.
	 *
	 * The state decides which confirmation the dialog shows:
	 * - `unused`: no account holds the email.
	 * - `empty`: an empty account holds it, and the change deletes that account.
	 * - `has-history`: an account with history holds it. The change is refused,
	 *   and `movableSubscriptions` lists this reader's subscriptions that could
	 *   move to that account instead.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function api_check_email( $request ) {
		$reader = self::get_editable_reader( (int) $request->get_param( 'id' ) );
		if ( \is_wp_error( $reader ) ) {
			return $reader;
		}
		$email  = (string) $request->get_param( 'email' );
		$holder = self::validate_new_email( $reader, $email );
		if ( \is_wp_error( $holder ) ) {
			return $holder;
		}

		$response = [
			'state'                => 'unused',
			'billingSubscriptions' => count( self::paid_live_subscriptions( (int) $reader->ID ) ),
			'reader'               => self::account_summary( $reader ),
		];
		if ( $holder ) {
			$is_empty            = self::is_empty_account( $holder );
			$response['state']   = $is_empty ? 'empty' : 'has-history';
			$response['account'] = self::account_summary( $holder );
			if ( $is_empty ) {
				$refusal               = self::delete_refusal_summary( $holder );
				$response['canDelete'] = ! $refusal;
				if ( $refusal ) {
					$response['deleteRefusal']       = $refusal['message'];
					$response['deleteRefusalReason'] = $refusal['reason'];
				}
			} else {
				$response['movableSubscriptions'] = array_values(
					array_map(
						static function ( $subscription ) {
							$plan = self::plan_name( $subscription );
							return [
								'id'   => (int) $subscription->get_id(),
								'plan' => '' !== $plan ? $plan : __( '(Subscription)', 'newspack-plugin' ),
							];
						},
						array_filter( self::paid_live_subscriptions( (int) $reader->ID ), [ __CLASS__, 'is_movable' ] )
					)
				);
			}
		}
		return \rest_ensure_response( $response );
	}

	/**
	 * POST a new sign-in email for a reader.
	 *
	 * When an empty account holds the email, the admin names it in
	 * `replace_user_id`, and it is deleted first to free the email. The reader's
	 * billing email follows, on the account and on every live subscription they
	 * pay for. A gift the reader received keeps its billing email: that address
	 * belongs to the buyer. Stripe and the ESP are updated as for a reader's own
	 * email change.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function api_change_email( $request ) {
		$reader = self::get_editable_reader( (int) $request->get_param( 'id' ) );
		if ( \is_wp_error( $reader ) ) {
			return $reader;
		}
		$email  = (string) $request->get_param( 'email' );
		$holder = self::validate_new_email( $reader, $email );
		if ( \is_wp_error( $holder ) ) {
			return $holder;
		}

		$deleted_user_id = 0;
		if ( $holder ) {
			if ( (int) $request->get_param( 'replace_user_id' ) !== (int) $holder->ID ) {
				return new \WP_Error(
					'newspack_subscribers_email_in_use',
					__( 'This email belongs to another account. Check the email again and confirm what happens to that account.', 'newspack-plugin' ),
					[ 'status' => 409 ]
				);
			}
			if ( ! self::is_empty_account( $holder ) ) {
				return new \WP_Error(
					'newspack_subscribers_account_not_empty',
					__( 'The account that holds this email has orders, subscriptions or saved cards of its own, so it can\'t be deleted. Move the subscription to that account instead.', 'newspack-plugin' ),
					[ 'status' => 409 ]
				);
			}
			$refusal = self::delete_refusal( $holder );
			if ( $refusal ) {
				return $refusal;
			}
			if ( ! self::delete_empty_account( $holder ) ) {
				return new \WP_Error(
					'newspack_subscribers_delete_failed',
					__( 'The empty account could not be deleted. Nothing was changed.', 'newspack-plugin' ),
					[ 'status' => 500 ]
				);
			}
			$deleted_user_id = (int) $holder->ID;
		}

		$old_email = $reader->user_email;
		$updated   = \wp_update_user(
			[
				'ID'         => (int) $reader->ID,
				'user_email' => $email,
			]
		);
		if ( \is_wp_error( $updated ) ) {
			$message = $deleted_user_id
				/* translators: %s: the error WordPress reported. */
				? sprintf( __( 'The empty account was deleted, but the email could not be changed: %s', 'newspack-plugin' ), $updated->get_error_message() )
				: $updated->get_error_message();
			return new \WP_Error( 'newspack_subscribers_email_change_failed', $message, [ 'status' => 500 ] );
		}

		self::update_billing_email( $reader, $email, $old_email );
		$sync_result = true;
		if ( class_exists( WooCommerce_My_Account::class ) ) {
			// A verification link the reader requested earlier would undo this change.
			WooCommerce_My_Account::clear_pending_email_change( (int) $reader->ID );
			WooCommerce_My_Account::maybe_sync_email_change_with_stripe( (int) $reader->ID, $email );
			$sync_result = WooCommerce_My_Account::sync_email_change_with_esp( (int) $reader->ID, $email, $old_email );
		}

		return \rest_ensure_response(
			[
				'email'               => $email,
				'deletedUserId'       => $deleted_user_id,
				'contactSyncFailures' => self::contact_sync_failures( $sync_result ),
			]
		);
	}

	/**
	 * What to tell the admin about a contact update that failed.
	 *
	 * The email change stands either way, so a failure is reported beside the
	 * success rather than as an error.
	 *
	 * @param true|\WP_Error $sync_result What the sync returned.
	 *
	 * @return array[] One entry per service that was not updated: `service` (its name,
	 *                 empty when the failure was not in one service), `reason` and `willRetry`.
	 */
	private static function contact_sync_failures( bool|\WP_Error $sync_result ): array {
		if ( ! \is_wp_error( $sync_result ) ) {
			return [];
		}
		$failures = $sync_result->get_error_data()['failures'] ?? [ [ 'reason' => implode( '; ', $sync_result->get_error_messages() ) ] ];
		return array_map(
			static function ( $failure ) {
				$integration = Integrations::get_integration( $failure['integration_id'] ?? '' );
				return [
					'service'   => $integration ? $integration->get_name() : '',
					// Services can send HTML entities, which the page would print as they are.
					'reason'    => html_entity_decode( $failure['reason'], ENT_QUOTES ),
					'willRetry' => $failure['will_retry'] ?? false,
				];
			},
			$failures
		);
	}

	/**
	 * POST one individual subscription to another reader.
	 *
	 * The subscription changes customer, and its billing email and name become the
	 * new reader's. Past orders stay with the previous reader. The payment method
	 * stays on the subscription, so renewals keep charging it.
	 *
	 * Refused for group subscriptions (they have their own change-owner flow,
	 * which keeps members and seats consistent), gifts (the buyer and the
	 * recipient are two readers already), subscriptions that no longer renew, and
	 * subscriptions that a WooCommerce Memberships membership depends on.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function api_move_subscription( $request ) {
		$subscription = function_exists( 'wcs_get_subscription' ) ? \wcs_get_subscription( (int) $request->get_param( 'id' ) ) : false;
		if ( ! $subscription ) {
			return new \WP_Error( 'newspack_subscribers_subscription_not_found', __( 'Subscription not found.', 'newspack-plugin' ), [ 'status' => 404 ] );
		}
		$from_id = (int) $subscription->get_customer_id();
		if ( (int) $request->get_param( 'customer_id' ) !== $from_id ) {
			return new \WP_Error(
				'newspack_subscribers_customer_mismatch',
				__( 'This subscription no longer belongs to this reader. Reload the page and try again.', 'newspack-plugin' ),
				[ 'status' => 409 ]
			);
		}
		$refusal = self::move_refusal( $subscription );
		if ( $refusal ) {
			return $refusal;
		}
		$target = self::get_reader( (int) $request->get_param( 'to_user_id' ) );
		if ( \is_wp_error( $target ) ) {
			return $target;
		}
		if ( (int) $target->ID === $from_id ) {
			return new \WP_Error(
				'newspack_subscribers_same_reader',
				__( 'The subscription already belongs to this reader.', 'newspack-plugin' ),
				[ 'status' => 409 ]
			);
		}

		$from = \get_userdata( $from_id );
		// An unpaid renewal order is paid by its customer, so it moves too: the
		// new reader can then pay the order that reactivates an on-hold plan.
		$orders = array_merge( [ $subscription ], self::unpaid_renewals( $subscription ) );
		// Receipts greet the billing name. The billing address stays with the card.
		$first_name = (string) \get_user_meta( (int) $target->ID, 'billing_first_name', true );
		$last_name  = (string) \get_user_meta( (int) $target->ID, 'billing_last_name', true );
		if ( '' === $first_name . $last_name ) {
			$first_name = (string) $target->first_name;
			$last_name  = (string) $target->last_name;
		}
		// Every change is made in memory first: a WooCommerce setter refuses
		// invalid data by throwing, and nothing may be written by then.
		try {
			foreach ( $orders as $order ) {
				$order->set_customer_id( (int) $target->ID );
				$order->set_billing_email( $target->user_email );
				$order->set_billing_first_name( $first_name );
				$order->set_billing_last_name( $last_name );
			}
		} catch ( \WC_Data_Exception $e ) {
			return new \WP_Error( 'newspack_subscribers_move_failed', $e->getMessage(), [ 'status' => 400 ] );
		}
		foreach ( $orders as $order ) {
			$order->save();
		}
		$subscription->add_order_note(
			sprintf(
				/* translators: 1: previous reader's name, 2: previous reader's user ID, 3: new reader's name, 4: new reader's user ID, 5: the acting admin's login. */
				__( 'Moved from %1$s (user #%2$d) to %3$s (user #%4$d) by %5$s from the Subscribers admin.', 'newspack-plugin' ),
				$from ? $from->display_name : __( 'a deleted user', 'newspack-plugin' ),
				$from_id,
				$target->display_name,
				(int) $target->ID,
				\wp_get_current_user()->user_login
			)
		);
		// A customer change fires no subscription status event, so tell the access
		// cache, reader data, premium newsletters and the ESP that both readers changed.
		if ( class_exists( WooCommerce_Subscriptions::class ) ) {
			WooCommerce_Subscriptions::announce_readers_changed( [ $from_id, (int) $target->ID ], $subscription );
		}

		return \rest_ensure_response(
			[
				'subscriptionId' => (int) $subscription->get_id(),
				'customerId'     => (int) $target->ID,
			]
		);
	}

	/**
	 * Whether an account has nothing on it worth keeping, so it can be deleted to
	 * free its email: a reader, not staff or a co-author, with no orders, no
	 * subscriptions (held, gifted or as a group member), no memberships, no posts,
	 * no saved cards and no subscriptions on other network sites.
	 *
	 * @param \WP_User $user The account.
	 *
	 * @return bool
	 */
	public static function is_empty_account( \WP_User $user ): bool {
		return null === self::history_reason( $user );
	}

	/**
	 * The first thing that keeps an account from being empty, in the order
	 * is_empty_account() checks them.
	 *
	 * @param \WP_User $user The account.
	 *
	 * @return string|null 'staff', 'orders', 'subscriptions', 'memberships', 'posts', 'paymentMethods' or 'network'; null when the account is empty.
	 */
	public static function history_reason( \WP_User $user ): ?string {
		$user_id = (int) $user->ID;
		if ( self::is_staff( $user ) ) {
			return 'staff';
		}
		if ( function_exists( 'wc_get_orders' ) && ! empty(
			\wc_get_orders(
				[
					'customer_id' => $user_id,
					'type'        => 'shop_order',
					'limit'       => 1,
					'return'      => 'ids',
				] 
			) 
		) ) {
			return 'orders';
		}
		// The WCS lookup is filtered to include gifts the reader received. Group
		// membership is read from user meta below.
		if ( function_exists( 'wcs_get_users_subscriptions' ) && ! empty( \wcs_get_users_subscriptions( $user_id ) ) ) {
			return 'subscriptions';
		}
		// WCS answers from a per-customer cache, which misses a subscription written
		// straight to the database. A wrong "none" here deletes the account for good.
		if ( function_exists( 'wc_get_orders' ) && function_exists( 'wcs_get_subscription_statuses' ) && ! empty(
			\wc_get_orders(
				[
					'customer_id' => (int) $user->ID,
					'type'        => 'shop_subscription',
					'status'      => array_keys( \wcs_get_subscription_statuses() ),
					'limit'       => 1,
					'return'      => 'ids',
				]
			)
		) ) {
			return 'subscriptions';
		}
		if ( class_exists( Group_Subscription::class ) ) {
			foreach ( [ Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, Group_Subscription::GROUP_SUBSCRIPTION_MANAGER_USER_META_KEY ] as $meta_key ) {
				if ( ! empty( \get_user_meta( $user_id, $meta_key, false ) ) ) {
					return 'subscriptions';
				}
			}
		}
		// A WooCommerce Memberships membership granted by hand has no order and no
		// subscription, and deleting the user deletes it.
		if ( function_exists( 'wc_memberships_get_user_memberships' ) && ! empty( \wc_memberships_get_user_memberships( $user_id ) ) ) {
			return 'memberships';
		}
		// Co-Authors Plus keeps its credits in a taxonomy, so a credited reader need
		// not be the author of any post.
		if ( class_exists( Guest_Contributor_Role::class ) && \user_can( $user, Guest_Contributor_Role::ASSIGNABLE_TO_POSTS_CAPABILITY_NAME ) ) {
			return 'posts';
		}
		if ( self::has_authored_posts( $user_id ) ) {
			return 'posts';
		}
		if ( class_exists( 'WC_Payment_Tokens' ) && ! empty( \WC_Payment_Tokens::get_customer_tokens( $user_id ) ) ) {
			return 'paymentMethods';
		}
		/** This filter is documented in includes/wizards/class-subscribers-wizard.php */
		$network = apply_filters( 'newspack_subscribers_network_subscriptions', [], $user_id );
		return empty( $network ) ? null : 'network';
	}

	/**
	 * The accounts an empty account most likely duplicates: accounts with a live
	 * subscription whose billing email is this account's email, whose name is
	 * this account's name, or whose email has the same local part.
	 *
	 * The caller decides the account is empty first; this only searches.
	 *
	 * @param \WP_User $user The empty account.
	 *
	 * @return array[] Up to LIKELY_ACCOUNTS_LIMIT entries: { id, name, email, plan, reason }.
	 */
	public static function likely_accounts( \WP_User $user ): array {
		$reasons = [];
		$add     = static function ( $user_id, $reason ) use ( &$reasons, $user ) {
			$user_id = (int) $user_id;
			if ( $user_id && $user_id !== (int) $user->ID && ! isset( $reasons[ $user_id ] ) ) {
				$reasons[ $user_id ] = $reason;
			}
		};

		if ( function_exists( 'wc_get_orders' ) ) {
			$by_billing_email = \wc_get_orders(
				[
					'type'     => 'shop_subscription',
					'customer' => $user->user_email,
					'status'   => array_map( static fn( $status ) => 'wc-' . $status, self::LIVE_STATUSES ),
					'limit'    => self::LIKELY_ACCOUNTS_LIMIT * 2,
				]
			);
			foreach ( $by_billing_email as $subscription ) {
				$add( $subscription->get_customer_id(), 'billing-email' );
			}
		}

		// WP_User_Query reads a leading or trailing '*' as a wildcard, which would
		// turn a reader-chosen name like '*' into a match on every account.
		$name = trim( (string) $user->display_name, "* \t\n\r\0\x0B" );
		if ( '' !== $name && false === strpos( $name, '@' ) && $name !== strstr( $user->user_email, '@', true ) ) {
			$by_name = new \WP_User_Query(
				[
					'search'         => $name,
					'search_columns' => [ 'display_name' ],
					'fields'         => 'ID',
					'count_total'    => false,
					'number'         => self::LIKELY_ACCOUNTS_CANDIDATES,
				]
			);
			foreach ( $by_name->get_results() as $user_id ) {
				$add( $user_id, 'name' );
			}
		}

		$local_part = trim( (string) strstr( $user->user_email, '@', true ), '*' );
		if ( strlen( $local_part ) >= self::MIN_LOCAL_PART_LENGTH ) {
			$by_local_part = new \WP_User_Query(
				[
					'search'         => $local_part . '@*',
					'search_columns' => [ 'user_email' ],
					'fields'         => 'ID',
					'count_total'    => false,
					'number'         => self::LIKELY_ACCOUNTS_CANDIDATES,
				]
			);
			foreach ( $by_local_part->get_results() as $user_id ) {
				$add( $user_id, 'email-prefix' );
			}
		}

		$accounts = [];
		foreach ( $reasons as $user_id => $reason ) {
			$candidate = \get_userdata( $user_id );
			$live      = $candidate ? self::paid_live_subscriptions( $user_id ) : [];
			if ( ! $live || ! \is_user_member_of_blog( $user_id ) ) {
				continue;
			}
			$accounts[] = [
				'id'     => $user_id,
				'name'   => self::person_name( $candidate ),
				'email'  => $candidate->user_email,
				'plan'   => self::plan_name( reset( $live ) ),
				'reason' => $reason,
			];
			if ( count( $accounts ) >= self::LIKELY_ACCOUNTS_LIMIT ) {
				break;
			}
		}
		return $accounts;
	}

	/**
	 * Why a subscription can't move to another reader, or null when it can.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 *
	 * @return \WP_Error|null
	 */
	private static function move_refusal( $subscription ): ?\WP_Error {
		if ( class_exists( Group_Subscription_Settings::class ) && ! empty( Group_Subscription_Settings::get_subscription_settings( $subscription )['enabled'] ) ) {
			return new \WP_Error(
				'newspack_subscribers_move_group',
				__( 'This is a group subscription. Use Change owner on the group instead.', 'newspack-plugin' ),
				[ 'status' => 409 ]
			);
		}
		if ( class_exists( WooCommerce_Subscriptions_Gifting::class ) && WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) ) {
			return new \WP_Error(
				'newspack_subscribers_move_gift',
				__( 'This subscription is a gift, so it can\'t move to another reader.', 'newspack-plugin' ),
				[ 'status' => 409 ]
			);
		}
		if ( ! in_array( $subscription->get_status(), self::LIVE_STATUSES, true ) ) {
			return new \WP_Error(
				'newspack_subscribers_move_ended',
				__( 'Only an active, on-hold or pending-cancel subscription can move to another reader.', 'newspack-plugin' ),
				[ 'status' => 409 ]
			);
		}
		if ( self::has_linked_membership( $subscription ) ) {
			return new \WP_Error(
				'newspack_subscribers_move_membership',
				__( 'A WooCommerce Memberships membership depends on this subscription and would stay with the previous reader, so the subscription can\'t move from here.', 'newspack-plugin' ),
				[ 'status' => 409 ]
			);
		}
		return null;
	}

	/**
	 * Whether a WooCommerce Memberships membership, or a team, takes its access
	 * from this subscription. Each has an owner of its own, which a change of
	 * customer doesn't update. The post types exist only while the plugins are
	 * active, so records left behind by a deactivated plugin don't count.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 *
	 * @return bool
	 */
	private static function has_linked_membership( $subscription ): bool {
		$post_types = array_filter( [ 'wc_user_membership', 'wc_memberships_team' ], 'post_type_exists' );
		if ( ! $post_types ) {
			return false;
		}
		return ! empty(
			\get_posts(
				[
					'post_type'      => array_values( $post_types ),
					'post_status'    => array_values( array_diff( \get_post_stati(), [ 'trash', 'auto-draft' ] ) ),
					'meta_key'       => '_subscription_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'     => (string) $subscription->get_id(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'fields'         => 'ids',
					'posts_per_page' => 1,
				]
			)
		);
	}

	/**
	 * A subscription's renewal orders still waiting for payment. They follow the
	 * reader who will pay them; paid orders are history and stay as they are.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 *
	 * @return \WC_Order[]
	 */
	private static function unpaid_renewals( $subscription ): array {
		return array_filter(
			(array) $subscription->get_related_orders( 'all', 'renewal' ),
			static fn( $order ) => is_object( $order ) && $order->needs_payment()
		);
	}

	/**
	 * Whether a subscription can move to another reader.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 *
	 * @return bool
	 */
	public static function is_movable( $subscription ): bool {
		return null === self::move_refusal( $subscription );
	}

	/**
	 * The reader a route acts on, or a 404 when there is none on this site.
	 *
	 * @param int $user_id The user ID.
	 *
	 * @return \WP_User|\WP_Error
	 */
	private static function get_reader( int $user_id ) {
		$user = \get_userdata( $user_id );
		if ( ! $user || ! \is_user_member_of_blog( $user_id, \get_current_blog_id() ) ) {
			return new \WP_Error( 'newspack_subscriber_not_found', __( 'Subscriber not found.', 'newspack-plugin' ), [ 'status' => 404 ] );
		}
		return $user;
	}

	/**
	 * The reader whose email the current admin may change. Staff accounts are
	 * refused: their email changes in Users, where WordPress applies its own
	 * rules on who may edit whom.
	 *
	 * @param int $id The user ID.
	 *
	 * @return \WP_User|\WP_Error
	 */
	private static function get_editable_reader( int $id ) {
		$reader = self::get_reader( $id );
		if ( \is_wp_error( $reader ) ) {
			return $reader;
		}
		if ( self::is_staff( $reader ) ) {
			return new \WP_Error(
				'newspack_subscribers_cannot_edit',
				__( 'This is a staff account. Change its email in Users instead.', 'newspack-plugin' ),
				[ 'status' => 403 ]
			);
		}
		if ( ! \current_user_can( 'edit_user', $id ) ) {
			return new \WP_Error(
				'newspack_subscribers_cannot_edit',
				__( 'You don\'t have permission to change this reader\'s email. Ask an administrator to make this change.', 'newspack-plugin' ),
				[ 'status' => 403 ]
			);
		}
		return $reader;
	}

	/**
	 * Whether the current admin may change this reader's email from the profile.
	 *
	 * @param \WP_User $reader The reader.
	 *
	 * @return bool
	 */
	public static function can_change_email( \WP_User $reader ): bool {
		return ! \is_wp_error( self::get_editable_reader( (int) $reader->ID ) );
	}

	/**
	 * The plans whose billing email follows the reader's when their email changes.
	 *
	 * @param \WP_User $reader The reader.
	 *
	 * @return string[] Plan names.
	 */
	public static function billing_plans( \WP_User $reader ): array {
		return array_values( array_filter( array_map( static fn( $subscription ) => self::plan_name( $subscription ), self::paid_live_subscriptions( (int) $reader->ID ) ) ) );
	}

	/**
	 * Why an empty account can't be deleted from here, as the dialogs show it, or null when it can.
	 *
	 * @param \WP_User $account The empty account.
	 *
	 * @return array|null { reason: 'permission'|'unavailable', message }. `permission`: the admin
	 *                    may not delete users; `unavailable`: nobody can from here, e.g. on multisite.
	 */
	public static function delete_refusal_summary( \WP_User $account ): ?array {
		return self::summarize_delete_refusal( self::delete_refusal( $account ) );
	}

	/**
	 * A refusal to delete an account, as the dialogs show it.
	 *
	 * @param \WP_Error|null $refusal The refusal, or null when the account can be deleted.
	 *
	 * @return array|null { reason: 'permission'|'unavailable', message }, or null without a refusal.
	 */
	private static function summarize_delete_refusal( ?\WP_Error $refusal ): ?array {
		if ( ! $refusal ) {
			return null;
		}
		return [
			'reason'  => 'newspack_subscribers_cannot_delete' === $refusal->get_error_code() ? 'permission' : 'unavailable',
			'message' => $refusal->get_error_message(),
		];
	}

	/**
	 * Why an empty account can't be deleted from here, or null when it can.
	 *
	 * @param \WP_User $account The empty account.
	 *
	 * @return \WP_Error|null
	 */
	private static function delete_refusal( \WP_User $account ): ?\WP_Error {
		// On multisite, wp_delete_user() only removes the user from this site,
		// and the email stays taken network-wide.
		if ( \is_multisite() ) {
			return new \WP_Error(
				'newspack_subscribers_multisite_delete',
				__( 'Deleting an account is not available on a multisite network. Delete the empty account from the network admin first.', 'newspack-plugin' ),
				[ 'status' => 409 ]
			);
		}
		if ( ! \current_user_can( 'delete_user', (int) $account->ID ) ) {
			return new \WP_Error(
				'newspack_subscribers_cannot_delete',
				__( 'You don\'t have permission to delete accounts. Ask an administrator to make this change.', 'newspack-plugin' ),
				[ 'status' => 403 ]
			);
		}
		return null;
	}

	/**
	 * Free an email held by an empty account, so another reader can take it.
	 *
	 * Newspack Network calls this when a reader's email change arrives from
	 * another network site and this site has its own copy of the empty account
	 * the other site deleted. The copy is deleted only when it is empty here
	 * too, by the same checks the Subscribers wizard applies.
	 *
	 * It checks no capability, because a network event has no current user:
	 * the caller authorizes the deletion, as Newspack Network does by verifying
	 * the event's signature. On multisite it deletes nothing, because
	 * wp_delete_user() would leave the email taken network-wide.
	 *
	 * @param \WP_User $account The account holding the email.
	 *
	 * @return bool Whether the account was deleted.
	 */
	public static function free_email( \WP_User $account ): bool {
		if ( \is_multisite() || ! self::is_empty_account( $account ) ) {
			return false;
		}
		return self::delete_empty_account( $account );
	}

	/**
	 * Delete an empty account whose email another reader is about to take.
	 *
	 * The ESP contact sync and the Newspack Network deletion for a deleted reader
	 * both act on the email, which is about to be the other reader's, so both are
	 * cancelled for this one deletion. The Network would otherwise delete that
	 * reader's account on every other site.
	 *
	 * @param \WP_User $account The empty account.
	 *
	 * @return bool Whether the account was deleted.
	 */
	private static function delete_empty_account( \WP_User $account ): bool {
		$account_id = (int) $account->ID;
		$keep_esp   = static function ( $body, $action_name ) use ( $account_id ) {
			if ( 'reader_delete_sync' === $action_name && is_array( $body ) && (int) ( $body['data']['user_id'] ?? 0 ) === $account_id ) {
				return new \WP_Error( 'newspack_subscribers_email_reused', 'The deleted account\'s email now belongs to another reader.' );
			}
			return $body;
		};
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$keep_network = static fn( $should_delete, $email ) => strtolower( (string) $email ) === strtolower( $account->user_email ) ? false : $should_delete;
		\add_filter( 'newspack_data_events_dispatch_body', $keep_esp, 10, 2 );
		\add_filter( 'newspack_network_process_user_deleted', $keep_network, 10, 2 );
		$deleted = \wp_delete_user( $account_id );
		\remove_filter( 'newspack_network_process_user_deleted', $keep_network, 10 );
		\remove_filter( 'newspack_data_events_dispatch_body', $keep_esp, 10 );
		return (bool) $deleted;
	}

	/**
	 * Whether a user authored any post of any type or status, which deleting
	 * the user would delete with it.
	 *
	 * @param int $id The user ID.
	 *
	 * @return bool
	 */
	private static function has_authored_posts( int $id ): bool {
		global $wpdb;
		// Any type and status, private ones included, which WP_Query can't promise.
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->posts} WHERE post_author = %d LIMIT 1", $id ) ); // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Check a new email for a reader, and return the account that holds it.
	 *
	 * @param \WP_User $reader The reader whose email changes.
	 * @param string   $email  The new email, already sanitized.
	 *
	 * @return \WP_User|null|\WP_Error The other account holding the email, null when none does, or why the email can't be used.
	 */
	private static function validate_new_email( \WP_User $reader, string $email ) {
		if ( ! \is_email( $email ) || \sanitize_email( $email ) !== $email ) {
			return new \WP_Error( 'newspack_subscribers_invalid_email', __( 'Enter a valid email address.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}
		if ( 0 === strcasecmp( $email, $reader->user_email ) ) {
			return new \WP_Error( 'newspack_subscribers_same_email', __( 'This reader already signs in with this email.', 'newspack-plugin' ), [ 'status' => 409 ] );
		}
		$holder = \get_user_by( 'email', $email );
		return $holder ? $holder : null;
	}

	/**
	 * Point the reader's billing email at the new address: on the WooCommerce
	 * customer, on every live subscription they pay for, and on those
	 * subscriptions' unpaid renewal orders, whose payment link is emailed there.
	 *
	 * @param \WP_User $reader    The reader.
	 * @param string   $email     The new email.
	 * @param string   $old_email The previous email, for the audit note.
	 */
	private static function update_billing_email( \WP_User $reader, string $email, string $old_email ) {
		if ( class_exists( 'WC_Customer' ) ) {
			$customer = new \WC_Customer( (int) $reader->ID );
			$customer->set_billing_email( $email );
			$customer->save();
		}
		$admin_login = \wp_get_current_user()->user_login;
		foreach ( self::paid_live_subscriptions( (int) $reader->ID ) as $subscription ) {
			$subscription->set_billing_email( $email );
			$subscription->save();
			foreach ( self::unpaid_renewals( $subscription ) as $order ) {
				$order->set_billing_email( $email );
				$order->save();
			}
			$subscription->add_order_note(
				sprintf(
					/* translators: 1: previous email, 2: new email, 3: the acting admin's login. */
					__( 'Billing email changed from %1$s to %2$s by %3$s from the Subscribers admin.', 'newspack-plugin' ),
					$old_email,
					$email,
					$admin_login
				)
			);
		}
	}

	/**
	 * The live subscriptions a reader pays for: they are the customer, gifts they
	 * bought for someone else included, and the subscription still renews.
	 *
	 * @param int        $user_id       The reader's user ID.
	 * @param array|null $subscriptions The reader's subscriptions, when the caller already has them.
	 *
	 * @return \WC_Subscription[]
	 */
	private static function paid_live_subscriptions( int $user_id, ?array $subscriptions = null ): array {
		if ( null === $subscriptions ) {
			if ( ! function_exists( 'wcs_get_users_subscriptions' ) ) {
				return [];
			}
			$subscriptions = \wcs_get_users_subscriptions( $user_id );
		}
		return array_filter(
			$subscriptions,
			static fn( $subscription ) => $subscription instanceof \WC_Subscription
				&& (int) $subscription->get_customer_id() === $user_id
				&& in_array( $subscription->get_status(), self::LIVE_STATUSES, true )
		);
	}

	/**
	 * The account a dialog shows: who it is and what is on it.
	 *
	 * @param \WP_User $user The account.
	 *
	 * @return array { id, name, email, registered, orders, subscriptions, plan, card }.
	 */
	private static function account_summary( \WP_User $user ): array {
		$user_id    = (int) $user->ID;
		$registered = $user->user_registered ? strtotime( $user->user_registered . ' UTC' ) : false;
		$orders     = function_exists( 'wc_get_orders' ) ? \wc_get_orders(
			[
				'paginate'    => true,
				'customer_id' => $user_id,
				'type'        => 'shop_order',
				'limit'       => 1,
				'return'      => 'ids',
			] 
		) : null;
		$all        = function_exists( 'wcs_get_users_subscriptions' ) ? \wcs_get_users_subscriptions( $user_id ) : [];
		$live       = self::paid_live_subscriptions( $user_id, $all );
		$tokens     = class_exists( 'WC_Payment_Tokens' ) ? \WC_Payment_Tokens::get_customer_tokens( $user_id ) : [];
		return [
			'id'            => $user_id,
			'name'          => self::person_name( $user ),
			'email'         => $user->user_email,
			'registered'    => $registered ? \wp_date( 'Y-m-d', $registered ) : null,
			'orders'        => $orders ? (int) $orders->total : 0,
			'subscriptions' => count( $all ),
			'plan'          => $live ? self::plan_name( reset( $live ) ) : '',
			'card'          => self::saved_card( $tokens ),
		];
	}

	/**
	 * An account's default saved card, else its first one.
	 *
	 * @param \WC_Payment_Token[] $tokens The account's payment tokens.
	 *
	 * @return array|null { brand, last4 }, or null when the account has no saved card.
	 */
	private static function saved_card( array $tokens ): ?array {
		$cards = array_values(
			array_filter(
				$tokens,
				static fn( $token ) => $token instanceof \WC_Payment_Token_CC
			)
		);
		if ( ! $cards ) {
			return null;
		}
		$defaults = array_values( array_filter( $cards, static fn( $token ) => $token->is_default() ) );
		$card     = $defaults ? $defaults[0] : $cards[0];
		return [
			'brand' => (string) $card->get_card_type(),
			'last4' => (string) $card->get_last4(),
		];
	}

	/**
	 * Whether a user is staff rather than a reader. Staff accounts are never
	 * deleted from here, whatever is on them.
	 *
	 * @param \WP_User $user The user.
	 *
	 * @return bool
	 */
	private static function is_staff( \WP_User $user ): bool {
		return \user_can( $user, 'edit_posts' ) || ! Reader_Activation::is_user_reader( $user );
	}

	/**
	 * A person's display name, as the wizard shows it: first and last name, then
	 * the display name.
	 *
	 * @param \WP_User $user The user.
	 *
	 * @return string
	 */
	private static function person_name( \WP_User $user ): string {
		$full_name = trim( $user->first_name . ' ' . $user->last_name );
		return '' !== $full_name ? $full_name : (string) $user->display_name;
	}

	/**
	 * A subscription's plan name: its product's name.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 *
	 * @return string
	 */
	private static function plan_name( $subscription ): string {
		$product_id = class_exists( WooCommerce_Subscriptions::class ) ? WooCommerce_Subscriptions::get_subscription_product_id( $subscription ) : 0;
		$product    = $product_id && function_exists( 'wc_get_product' ) ? \wc_get_product( $product_id ) : false;
		return $product ? (string) $product->get_name() : '';
	}
}
