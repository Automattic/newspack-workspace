<?php
/**
 * Reader abilities on access: what a reader can read, granting it, and
 * taking it away.
 *
 * @package Newspack
 */

namespace Newspack\Abilities;

use Newspack\Complimentary_Access;
use Newspack\Group_Subscription;
use Newspack\Group_Subscription_MyAccount;
use Newspack\Memberships;
use Newspack\WooCommerce_Subscriptions_Gifting;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Access comes from a subscription under Access Control, and from a
 * membership plan where WooCommerce Memberships is still active. Grant and
 * revoke take a `method` naming which:
 *
 * - `group`: add a reader to a group subscription, or remove them. A group
 *   manager may do this for their own group, under the rules the group's
 *   member routes apply: only while the group is active, and never removing
 *   the owner or a peer manager. No money moves.
 * - `complimentary`: a $0 subscription on a product flagged complimentary,
 *   created as an admin grant, or the cancellation of one. Store staff only.
 * - `membership`: a WooCommerce Memberships plan. Store staff only, and only
 *   while that plugin is active, and never a membership a subscription pays
 *   for: cancelling that is a money action.
 */
final class Access_Abilities {
	const GET    = 'newspack/get-reader-access';
	const GRANT  = 'newspack/grant-access';
	const REVOKE = 'newspack/revoke-access';

	const LIST_COMPLIMENTARY_PRODUCTS = 'newspack/list-complimentary-products';

	/**
	 * Most complimentary products the list returns.
	 */
	const MAX_COMPLIMENTARY_PRODUCTS = 50;

	const METHOD_GROUP         = 'group';
	const METHOD_COMPLIMENTARY = 'complimentary';
	const METHOD_MEMBERSHIP    = 'membership';

	/**
	 * Register, when WooCommerce Subscriptions or WooCommerce Memberships is there.
	 */
	public static function register() {
		if ( ! function_exists( 'wcs_get_subscription' ) && ! self::memberships_active() ) {
			return;
		}

		$methods = [ self::METHOD_GROUP, self::METHOD_COMPLIMENTARY ];
		if ( self::memberships_active() ) {
			$methods[] = self::METHOD_MEMBERSHIP;
		}

		Registry::register(
			self::GET,
			[
				'label'            => __( 'Get reader access', 'newspack-plugin' ),
				'description'      => __( 'What gives the reader access to restricted content: subscriptions they hold, groups they belong to, and, where WooCommerce Memberships is active, their memberships.', 'newspack-plugin' ),
				'tier'             => Registry::TIER_READ,
				'input_schema'     => Reader_Abilities::reader_schema(),
				'output_schema'    => [
					'type'       => 'object',
					'properties' => [
						'subscriptions' => [
							'type'  => 'array',
							'items' => [
								'type'       => 'object',
								'properties' => [
									'subscription_id' => [ 'type' => 'integer' ],
									'status'          => [ 'type' => 'string' ],
									'products'        => [
										'type'  => 'array',
										'items' => [ 'type' => 'string' ],
									],
									'product_ids'     => [
										'type'  => 'array',
										'items' => [ 'type' => 'integer' ],
									],
									'complimentary'   => [ 'type' => 'boolean' ],
								],
							],
						],
						'groups'        => [
							'type'  => 'array',
							'items' => [
								'type'       => 'object',
								'properties' => [
									'subscription_id' => [ 'type' => 'integer' ],
									'status'          => [ 'type' => 'string' ],
									'role'            => [
										'type' => 'string',
										'enum' => [ 'manager', 'member' ],
									],
								],
							],
						],
						'memberships'   => [
							'type'  => 'array',
							'items' => [
								'type'       => 'object',
								'properties' => [
									'membership_id' => [ 'type' => 'integer' ],
									'plan'          => [ 'type' => 'string' ],
									'status'        => [ 'type' => 'string' ],
									'ends'          => [ 'type' => [ 'string', 'null' ] ],
								],
							],
						],
					],
				],
				'reader'           => [ Reader_Abilities::class, 'reader_from_input' ],
				'execute_callback' => [ __CLASS__, 'execute_get' ],
			]
		);

		if ( function_exists( 'wcs_get_subscription' ) ) {
			Registry::register(
				self::LIST_COMPLIMENTARY_PRODUCTS,
				[
					'label'            => __( 'List complimentary products', 'newspack-plugin' ),
					'description'      => __( 'The published subscription products flagged as complimentary: the products a complimentary grant can give. Use a listed product_id with grant-access, method "complimentary".', 'newspack-plugin' ),
					'tier'             => Registry::TIER_READ,
					// No `properties`: an empty PHP array would reach clients as a
					// JSON list, which JSON Schema rejects there.
					'input_schema'     => [
						'type'    => 'object',
						'default' => [],
					],
					'output_schema'    => [
						'type'       => 'object',
						'properties' => [
							'products' => [
								'type'  => 'array',
								'items' => [
									'type'       => 'object',
									'properties' => [
										'product_id' => [ 'type' => 'integer' ],
										'name'       => [ 'type' => 'string' ],
									],
								],
							],
							'complete' => [
								'type'        => 'boolean',
								'description' => 'False when more complimentary products exist than were listed. The oldest are listed first.',
							],
						],
					],
					'execute_callback' => [ __CLASS__, 'execute_list_complimentary_products' ],
				]
			);
		}

		Registry::register(
			self::GRANT,
			[
				'label'               => __( 'Grant access', 'newspack-plugin' ),
				'description'         => __( 'Give a reader access: add them to a group subscription (method "group", with subscription_id), give them a complimentary subscription (method "complimentary", with product_id of a complimentary product), or a membership plan (method "membership", with plan_id). Optional length_days ends the grant.', 'newspack-plugin' ),
				'tier'                => Registry::TIER_ACCOUNT,
				'group_scope'         => [ __CLASS__, 'manages_group' ],
				'permission_callback' => [ __CLASS__, 'store_staff_unless_group' ],
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'method'          => [
							'type' => 'string',
							'enum' => $methods,
						],
						'user_id'         => [
							'type'    => 'integer',
							'minimum' => 1,
						],
						'subscription_id' => [
							'type'    => 'integer',
							'minimum' => 1,
						],
						'product_id'      => [
							'type'    => 'integer',
							'minimum' => 1,
						],
						'plan_id'         => [
							'type'    => 'integer',
							'minimum' => 1,
						],
						'length_days'     => [
							'type'    => 'integer',
							'minimum' => 1,
						],
					],
					'required'   => [ 'method', 'user_id' ],
				],
				'reader'              => [ __CLASS__, 'grant_reader' ],
				'changes'             => fn( $input, $output ) => array_merge( [ 'method' => $input['method'] ], $output ),
				'execute_callback'    => [ __CLASS__, 'execute_grant' ],
			]
		);

		Registry::register(
			self::REVOKE,
			[
				'label'               => __( 'Revoke access', 'newspack-plugin' ),
				'description'         => __( 'Take access away: remove a reader from a group subscription (method "group", with subscription_id and user_id), cancel a complimentary subscription (method "complimentary", with subscription_id), or cancel a membership (method "membership", with membership_id). A paid subscription is canceled with the cancel-subscription action instead.', 'newspack-plugin' ),
				'tier'                => Registry::TIER_ACCOUNT,
				'group_scope'         => [ __CLASS__, 'may_remove_from_group' ],
				'permission_callback' => [ __CLASS__, 'store_staff_unless_group' ],
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'method'          => [
							'type' => 'string',
							'enum' => $methods,
						],
						'user_id'         => [
							'type'    => 'integer',
							'minimum' => 1,
						],
						'subscription_id' => [
							'type'    => 'integer',
							'minimum' => 1,
						],
						'membership_id'   => [
							'type'    => 'integer',
							'minimum' => 1,
						],
						'reason'          => Registry::reason_schema(),
					],
					'required'   => [ 'method' ],
				],
				'reader'              => [ __CLASS__, 'access_reader' ],
				'changes'             => fn( $input, $output ) => array_merge( [ 'method' => $input['method'] ], $output ),
				'execute_callback'    => [ __CLASS__, 'execute_revoke' ],
			]
		);
	}

	/**
	 * Complimentary subscriptions and memberships are store records, so their
	 * grant and revoke need store staff, as creating them in WooCommerce does.
	 * The account tier alone also admits administrators without store access.
	 *
	 * @param array $input Input.
	 */
	public static function store_staff_unless_group( array $input ): bool {
		return self::METHOD_GROUP === ( $input['method'] ?? '' ) || current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Group scope for grants: the caller manages the group the input names.
	 *
	 * @param array $input   Input.
	 * @param int   $user_id Caller.
	 */
	public static function manages_group( array $input, int $user_id ): bool {
		return self::METHOD_GROUP === ( $input['method'] ?? '' )
			&& ! empty( $input['subscription_id'] )
			&& true === Group_Subscription::user_is_manager( $user_id, (int) $input['subscription_id'] );
	}

	/**
	 * Group scope for revokes: the group's own removal rule, under which a
	 * manager removes plain members but never the owner or a peer manager.
	 *
	 * @param array $input   Input.
	 * @param int   $user_id Caller.
	 */
	public static function may_remove_from_group( array $input, int $user_id ): bool {
		return self::METHOD_GROUP === ( $input['method'] ?? '' )
			&& ! empty( $input['subscription_id'] )
			&& ! empty( $input['user_id'] )
			&& Group_Subscription::can_actor_remove_member( $user_id, (int) $input['user_id'], (int) $input['subscription_id'] );
	}

	/**
	 * The reader a grant or revoke acts on, and the subscription or membership.
	 *
	 * @param array $input Input.
	 */
	public static function access_reader( array $input ): array {
		if ( ! empty( $input['membership_id'] ) && function_exists( 'wc_memberships_get_user_membership' ) ) {
			$membership = wc_memberships_get_user_membership( (int) $input['membership_id'] );
			return [
				'user_id'     => $membership ? (int) $membership->get_user_id() : 0,
				'object_type' => 'membership',
				'object_id'   => (int) $input['membership_id'],
			];
		}
		$user_id = (int) ( $input['user_id'] ?? 0 );
		if ( ! $user_id && ! empty( $input['subscription_id'] ) && function_exists( 'wcs_get_subscription' ) ) {
			$subscription = wcs_get_subscription( (int) $input['subscription_id'] );
			$user_id      = $subscription ? WooCommerce_Subscriptions_Gifting::get_holder_id( $subscription ) : 0;
		}
		return [
			'user_id'     => $user_id,
			'object_type' => empty( $input['subscription_id'] ) ? null : 'subscription',
			'object_id'   => empty( $input['subscription_id'] ) ? null : (int) $input['subscription_id'],
		];
	}

	/**
	 * The reader a grant acts on. A complimentary or membership grant creates
	 * its object, so the input names none: a subscription_id sent with one is
	 * not what the grant acted on.
	 *
	 * @param array $input Input.
	 */
	public static function grant_reader( array $input ): array {
		// No grant method takes a membership; a group grant names its group.
		unset( $input['membership_id'] );
		if ( self::METHOD_GROUP !== ( $input['method'] ?? '' ) ) {
			unset( $input['subscription_id'] );
		}
		return self::access_reader( $input );
	}

	/**
	 * What gives the reader access.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function execute_get( array $input ) {
		$user = Reader_Abilities::user( $input );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		$access = [
			'subscriptions' => [],
			'groups'        => [],
			'memberships'   => [],
		];
		if ( function_exists( 'wcs_get_users_subscriptions' ) ) {
			foreach ( wcs_get_users_subscriptions( $user->ID ) as $subscription ) {
				if ( ! $subscription instanceof \WC_Subscription || WooCommerce_Subscriptions_Gifting::get_holder_id( $subscription ) !== $user->ID ) {
					continue;
				}
				if ( Group_Subscription::is_seatless_owner( $user->ID, $subscription ) ) {
					continue;
				}
				$access['subscriptions'][] = [
					'subscription_id' => $subscription->get_id(),
					'status'          => $subscription->get_status(),
					'products'        => array_values( array_map( fn( $item ) => $item->get_name(), $subscription->get_items() ) ),
					'product_ids'     => array_values( array_map( fn( $item ) => (int) ( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() ), $subscription->get_items() ) ),
					'complimentary'   => Complimentary_Access::is_complimentary_order( $subscription ),
				];
			}
			foreach ( Group_Subscription::get_group_subscriptions_for_user( $user->ID ) as $group ) {
				$access['groups'][] = [
					'subscription_id' => $group->get_id(),
					'status'          => $group->get_status(),
					'role'            => in_array( $user->ID, Group_Subscription::get_managers( $group ), true ) ? 'manager' : 'member',
				];
			}
		}
		if ( self::memberships_active() && function_exists( 'wc_memberships_get_user_memberships' ) ) {
			foreach ( wc_memberships_get_user_memberships( $user->ID ) as $membership ) {
				$plan                    = $membership->get_plan();
				$access['memberships'][] = [
					'membership_id' => $membership->get_id(),
					'plan'          => $plan ? $plan->get_name() : '',
					'status'        => $membership->get_status(),
					'ends'          => $membership->get_end_date( 'c' ),
				];
			}
		}
		return $access;
	}

	/**
	 * The complimentary products a grant can give: flagged, and published, or
	 * a variation of a published product. The grant refuses any other.
	 *
	 * @return array{products: array[], complete: bool}
	 */
	public static function execute_list_complimentary_products(): array {
		// Variations are listed one by one: the flag lives on each variation,
		// and the grant takes a variation's ID.
		$flagged_ids = Complimentary_Access::flagged_product_ids();
		_prime_post_caches( $flagged_ids );
		$products = [];
		$complete = true;
		foreach ( $flagged_ids as $product_id ) {
			$product = wc_get_product( $product_id );
			if ( ! $product || ! Complimentary_Access::is_complimentary_product( $product ) || ! Complimentary_Access::is_published( $product ) ) {
				continue;
			}
			if ( count( $products ) >= self::MAX_COMPLIMENTARY_PRODUCTS ) {
				$complete = false;
				break;
			}
			$products[] = [
				'product_id' => (int) $product->get_id(),
				'name'       => (string) $product->get_name(),
			];
		}
		return [
			'products' => $products,
			'complete' => $complete,
		];
	}

	/**
	 * Grant access.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function execute_grant( array $input ) {
		$missing = self::missing_input(
			$input,
			[
				self::METHOD_GROUP         => [ 'subscription_id' ],
				self::METHOD_COMPLIMENTARY => [ 'product_id' ],
				self::METHOD_MEMBERSHIP    => [ 'plan_id' ],
			]
		);
		if ( $missing ) {
			return $missing;
		}
		$user = Reader_Abilities::user( [ 'user_id' => $input['user_id'] ] );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		return match ( $input['method'] ) {
			self::METHOD_GROUP         => self::add_to_group( $user->ID, (int) ( $input['subscription_id'] ?? 0 ) ),
			self::METHOD_COMPLIMENTARY => self::grant_complimentary( $user->ID, (int) ( $input['product_id'] ?? 0 ), (int) ( $input['length_days'] ?? 0 ) ),
			self::METHOD_MEMBERSHIP    => self::grant_membership( $user->ID, (int) ( $input['plan_id'] ?? 0 ), (int) ( $input['length_days'] ?? 0 ) ),
			default                    => self::unknown_method(),
		};
	}

	/**
	 * Revoke access.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function execute_revoke( array $input ) {
		$missing = self::missing_input(
			$input,
			[
				self::METHOD_GROUP         => [ 'subscription_id', 'user_id' ],
				self::METHOD_COMPLIMENTARY => [ 'subscription_id' ],
				self::METHOD_MEMBERSHIP    => [ 'membership_id' ],
			]
		);
		if ( $missing ) {
			return $missing;
		}
		return match ( $input['method'] ) {
			self::METHOD_GROUP         => self::remove_from_group( (int) ( $input['user_id'] ?? 0 ), (int) ( $input['subscription_id'] ?? 0 ), $input['reason'] ?? '' ),
			self::METHOD_COMPLIMENTARY => self::revoke_complimentary( (int) ( $input['subscription_id'] ?? 0 ), $input['reason'] ?? '' ),
			self::METHOD_MEMBERSHIP    => self::revoke_membership( (int) ( $input['membership_id'] ?? 0 ), $input['reason'] ?? '' ),
			default                    => self::unknown_method(),
		};
	}

	/**
	 * The refusal for input missing what its method needs, or null. The schema
	 * cannot say which properties each method requires, so this does.
	 *
	 * @param array    $input    Input.
	 * @param string[] $required Required properties by method.
	 */
	private static function missing_input( array $input, array $required ): ?WP_Error {
		$missing = array_values( array_filter( $required[ $input['method'] ?? '' ] ?? [], fn( $property ) => empty( $input[ $property ] ) ) );
		if ( ! $missing ) {
			return null;
		}
		return new WP_Error(
			'newspack_access_input_missing',
			/* translators: 1: access method, 2: comma-separated property names. */
			sprintf( __( 'Method "%1$s" needs: %2$s.', 'newspack-plugin' ), $input['method'], implode( ', ', $missing ) ),
			[
				'status'  => 400,
				'missing' => $missing,
			]
		);
	}

	/**
	 * Add a reader to a group, within its seat limit.
	 *
	 * @param int $user_id         Reader.
	 * @param int $subscription_id Group subscription.
	 * @return array|WP_Error
	 */
	private static function add_to_group( int $user_id, int $subscription_id ) {
		$group = self::group( $subscription_id );
		if ( is_wp_error( $group ) ) {
			return $group;
		}
		if ( in_array( $user_id, Group_Subscription::get_members( $group ), true ) ) {
			return [
				'subscription_id' => $subscription_id,
				'added'           => false,
			];
		}
		if ( ! Group_Subscription::is_eligible_member( $user_id ) ) {
			return new WP_Error( 'newspack_access_not_eligible', __( 'This account cannot join a group.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}
		$result = Group_Subscription::update_members( $group, [ $user_id ] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return [
			'subscription_id' => $subscription_id,
			'added'           => isset( $result['members_added'][ $user_id ] ),
		];
	}

	/**
	 * Remove a reader from a group. The owner holds billing and is never removed.
	 *
	 * @param int   $user_id         Reader.
	 * @param int   $subscription_id Group subscription.
	 * @param mixed $reason          Why, for the group note.
	 * @return array|WP_Error
	 */
	private static function remove_from_group( int $user_id, int $subscription_id, $reason = '' ) {
		$group = self::group( $subscription_id );
		if ( is_wp_error( $group ) ) {
			return $group;
		}
		if ( $user_id === (int) $group->get_user_id() ) {
			return new WP_Error( 'newspack_access_owner_not_removable', __( 'The group\'s owner cannot be removed from it.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}
		$result = Group_Subscription::update_members( $group, [], [ $user_id ] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		// Group_Subscription::update_members() leaves no note of its own.
		if ( isset( $result['members_removed'][ $user_id ] ) ) {
			$group->add_order_note(
				\Newspack\Subscribers_Payments::note_with_reason(
					/* translators: 1: removed user ID, 2: who removed them. */
					sprintf( __( 'Removed user #%1$d from the group via Newspack by %2$s.', 'newspack-plugin' ), $user_id, Actor::label() ),
					$reason
				)
			);
		}
		return [
			'subscription_id' => $subscription_id,
			'removed'         => isset( $result['members_removed'][ $user_id ] ),
		];
	}

	/**
	 * Create a $0 subscription on a complimentary product, as an admin grant.
	 *
	 * @param int $user_id     Reader.
	 * @param int $product_id  Complimentary subscription product.
	 * @param int $length_days Days until it ends; 0 for open-ended.
	 * @return array|WP_Error
	 */
	private static function grant_complimentary( int $user_id, int $product_id, int $length_days ) {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : false;
		if ( ! $product || ! Complimentary_Access::is_complimentary_product( $product ) ) {
			return new WP_Error( 'newspack_access_not_complimentary', __( 'Choose a subscription product flagged as complimentary.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}
		// Checked before anything is created: WooCommerce Subscriptions will not
		// activate an unpublished product, and deleting the subscription it would
		// leave behind cancels it first, which runs cancellation hooks and emails.
		if ( ! Complimentary_Access::is_published( $product ) ) {
			return new WP_Error( 'newspack_access_product_unavailable', __( 'This complimentary product cannot be granted until it is published.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}
		$held = self::held_complimentary_subscription( $user_id, $product->get_id() );
		if ( $held ) {
			return new WP_Error(
				'newspack_access_already_granted',
				$held->has_status( 'pending' )
					? __( 'This reader has a complimentary subscription to this product awaiting review. Activate or delete it before granting again.', 'newspack-plugin' )
					: __( 'This reader already has complimentary access to this product.', 'newspack-plugin' ),
				[
					'status'          => 409,
					'subscription_id' => $held->get_id(),
					'state'           => $held->get_status(),
				]
			);
		}
		$period       = class_exists( '\WC_Subscriptions_Product' ) ? \WC_Subscriptions_Product::get_period( $product ) : '';
		$interval     = class_exists( '\WC_Subscriptions_Product' ) ? (int) \WC_Subscriptions_Product::get_interval( $product ) : 0;
		$subscription = wcs_create_subscription(
			[
				'customer_id'      => $user_id,
				'status'           => 'pending',
				'billing_period'   => $period ? $period : 'month',
				'billing_interval' => $interval > 0 ? $interval : 1,
				'currency'         => get_woocommerce_currency(),
				// An admin grant: complimentary-access reports and the reader's own
				// cancel guard both key on this.
				'created_via'      => 'admin',
			]
		);
		if ( is_wp_error( $subscription ) ) {
			return $subscription;
		}
		$activation_started = false;
		try {
			$item = new \WC_Order_Item_Product();
			$item->set_product( $product );
			$item->set_quantity( 1 );
			$item->set_subtotal( 0 );
			$item->set_total( 0 );
			$subscription->add_item( $item );
			$subscription->set_total( 0 );
			if ( $length_days > 0 ) {
				$subscription->update_dates( [ 'end' => gmdate( 'Y-m-d H:i:s', time() + $length_days * DAY_IN_SECONDS ) ] );
			}
			// Another plugin can still veto activation. The refusal comes before
			// any activation step, and a retry repeats it, so it is reported.
			if ( ! $subscription->can_be_updated_to( 'active' ) ) {
				$subscription->delete( true );
				return new WP_Error( 'newspack_access_activation_refused', __( 'WooCommerce Subscriptions would not activate this complimentary subscription.', 'newspack-plugin' ), [ 'status' => 400 ] );
			}
			$activation_started = true;
			$subscription->update_status(
				'active',
				/* translators: %s: who granted access. */
				sprintf( __( 'Complimentary access granted via Newspack by %s.', 'newspack-plugin' ), Actor::label() )
			);
			$subscription->save();
		} catch ( \Throwable $e ) {
			\Newspack\Logger::error( 'Complimentary grant failed: ' . $e->getMessage(), 'NEWSPACK-READER-ABILITIES' );
			// A grant that failed before activation is a pending subscription the
			// reader never gets. Once activation started, its hooks may have run
			// even if WooCommerce Subscriptions rolled the status back to pending,
			// so the subscription stays for staff to review rather than vanishing.
			if ( ! $activation_started ) {
				$subscription->delete( true );
				return new WP_Error( 'newspack_access_grant_failed', __( 'The complimentary access could not be granted.', 'newspack-plugin' ), [ 'status' => 500 ] );
			}
			$stored = wcs_get_subscription( $subscription->get_id() );
			return new WP_Error(
				'newspack_access_grant_failed',
				__( 'The complimentary subscription was created but did not finish setting up. Review it before granting again.', 'newspack-plugin' ),
				[
					'status'          => 500,
					'subscription_id' => $subscription->get_id(),
					// The stored status: after a PHP error mid-activation, the object in
					// memory can say active while the database still says pending.
					'state'           => $stored ? $stored->get_status() : null,
				]
			);
		}
		return [
			'subscription_id' => $subscription->get_id(),
			'ends'            => $length_days > 0 ? $subscription->get_date( 'end' ) : null,
		];
	}

	/**
	 * The reader's live complimentary subscription to a product, if any, so a
	 * second grant does not stack another one on it.
	 *
	 * @param int $user_id    Reader.
	 * @param int $product_id Product or variation.
	 * @return \WC_Subscription|null
	 */
	private static function held_complimentary_subscription( int $user_id, int $product_id ): ?\WC_Subscription {
		foreach ( wcs_get_users_subscriptions( $user_id ) as $subscription ) {
			if (
				$subscription instanceof \WC_Subscription
				&& WooCommerce_Subscriptions_Gifting::get_holder_id( $subscription ) === $user_id
				// Pending: a grant whose activation failed is kept for review, not retried.
				&& $subscription->has_status( [ 'active', 'on-hold', 'pending-cancel', 'pending' ] )
				&& Complimentary_Access::is_complimentary_order( $subscription )
				&& $subscription->has_product( $product_id )
			) {
				return $subscription;
			}
		}
		return null;
	}

	/**
	 * Cancel a complimentary subscription. A paid one is refused: cancelling
	 * it is a money action.
	 *
	 * @param int   $subscription_id Subscription.
	 * @param mixed $reason          Why, for the cancellation note.
	 * @return array|WP_Error
	 */
	private static function revoke_complimentary( int $subscription_id, $reason = '' ) {
		$subscription = function_exists( 'wcs_get_subscription' ) ? wcs_get_subscription( $subscription_id ) : false;
		if ( ! $subscription ) {
			return new WP_Error( 'newspack_payments_subscription_not_found', __( 'Subscription not found.', 'newspack-plugin' ), [ 'status' => 404 ] );
		}
		if ( ! Complimentary_Access::is_complimentary_order( $subscription ) ) {
			return new WP_Error( 'newspack_access_not_complimentary', __( 'This subscription is paid. Cancel it with the cancel-subscription action, which needs an approval.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}
		if ( ! $subscription->has_status( 'cancelled' ) ) {
			/* translators: %s: who revoked access. */
			$subscription->update_status( 'cancelled', \Newspack\Subscribers_Payments::note_with_reason( sprintf( __( 'Complimentary access revoked via Newspack by %s.', 'newspack-plugin' ), Actor::label() ), $reason ) );
		}
		return [
			'subscription_id' => $subscription_id,
			'cancelled'       => true,
		];
	}

	/**
	 * Grant a WooCommerce Memberships plan.
	 *
	 * @param int $user_id     Reader.
	 * @param int $plan_id     Plan.
	 * @param int $length_days Days until it ends; 0 for the plan's own length.
	 * @return array|WP_Error
	 */
	private static function grant_membership( int $user_id, int $plan_id, int $length_days ) {
		if ( ! self::memberships_active() || ! function_exists( 'wc_memberships_create_user_membership' ) ) {
			return self::memberships_inactive();
		}
		$membership = wc_memberships_create_user_membership(
			[
				'user_id' => $user_id,
				'plan_id' => $plan_id,
			]
		);
		if ( is_wp_error( $membership ) ) {
			return $membership;
		}
		if ( $length_days > 0 ) {
			$membership->set_end_date( gmdate( 'Y-m-d H:i:s', time() + $length_days * DAY_IN_SECONDS ) );
		}
		/* translators: %s: who granted access. */
		$membership->add_note( sprintf( __( 'Granted via Newspack by %s.', 'newspack-plugin' ), Actor::label() ) );
		return [
			'membership_id' => (int) $membership->get_id(),
			'ends'          => $membership->get_end_date( 'c' ),
		];
	}

	/**
	 * Cancel a WooCommerce Memberships membership.
	 *
	 * @param int   $membership_id Membership.
	 * @param mixed $reason        Why, for the cancellation note.
	 * @return array|WP_Error
	 */
	private static function revoke_membership( int $membership_id, $reason = '' ) {
		if ( ! self::memberships_active() || ! function_exists( 'wc_memberships_get_user_membership' ) ) {
			return self::memberships_inactive();
		}
		$membership = wc_memberships_get_user_membership( $membership_id );
		if ( ! $membership ) {
			return new WP_Error( 'newspack_access_membership_not_found', __( 'Membership not found.', 'newspack-plugin' ), [ 'status' => 404 ] );
		}
		$subscription = method_exists( $membership, 'get_subscription' ) ? $membership->get_subscription() : null;
		if ( $subscription && $subscription->has_status( [ 'active', 'on-hold', 'pending-cancel' ] ) ) {
			return new WP_Error( 'newspack_access_membership_paid', __( 'A subscription pays for this membership. Cancel the subscription with the cancel-subscription action, which needs an approval.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}
		if ( 'cancelled' !== $membership->get_status() ) {
			/* translators: %s: who revoked access. */
			$membership->cancel_membership( \Newspack\Subscribers_Payments::note_with_reason( sprintf( __( 'Canceled via Newspack by %s.', 'newspack-plugin' ), Actor::label() ), $reason ) );
		}
		return [
			'membership_id' => $membership_id,
			'cancelled'     => true,
		];
	}

	/**
	 * A group-enabled subscription.
	 *
	 * @param int $subscription_id Subscription.
	 * @return \WC_Subscription|WP_Error
	 */
	private static function group( int $subscription_id ) {
		$subscription = function_exists( 'wcs_get_subscription' ) ? wcs_get_subscription( $subscription_id ) : false;
		if ( ! $subscription || ! Group_Subscription::is_group_subscription( $subscription ) ) {
			return new WP_Error( 'newspack_access_not_a_group', __( 'This is not a group subscription.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}
		if ( ! Group_Subscription_MyAccount::is_subscription_manageable( $subscription ) ) {
			return new WP_Error( 'newspack_group_subscription_not_manageable', __( 'This group is no longer active, so its members cannot change.', 'newspack-plugin' ), [ 'status' => 409 ] );
		}
		return $subscription;
	}

	/**
	 * Whether WooCommerce Memberships is the site's access engine.
	 */
	private static function memberships_active(): bool {
		return class_exists( Memberships::class ) && Memberships::is_active();
	}

	/**
	 * The refusal for a membership method without WooCommerce Memberships.
	 */
	private static function memberships_inactive(): WP_Error {
		return new WP_Error( 'newspack_access_memberships_inactive', __( 'WooCommerce Memberships is not active on this site.', 'newspack-plugin' ), [ 'status' => 400 ] );
	}

	/**
	 * The refusal for a method the schema should have stopped.
	 */
	private static function unknown_method(): WP_Error {
		return new WP_Error( 'newspack_access_unknown_method', __( 'Unknown access method.', 'newspack-plugin' ), [ 'status' => 400 ] );
	}
}
