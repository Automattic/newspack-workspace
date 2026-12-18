<?php
/**
 * Reader abilities: look a reader up, and change their account.
 *
 * @package Newspack
 */

namespace Newspack\Abilities;

use Newspack\Complimentary_Access;
use Newspack\Group_Subscription;
use Newspack\Reader_Activation;
use Newspack\Subscribers_Payments;
use Newspack\WooCommerce_My_Account;
use Newspack\WooCommerce_Subscriptions_Gifting;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Lookups (read tier) and account changes (account tier). Every lookup takes
 * the reader as `user_id` or `email`.
 */
final class Reader_Abilities {
	const FIND_READER        = 'newspack/find-reader';
	const LIST_ORDERS        = 'newspack/list-reader-orders';
	const LIST_SUBSCRIPTIONS = 'newspack/list-reader-subscriptions';
	const PASSWORD_RESET     = 'newspack/send-password-reset';
	const EMAIL_CHANGE       = 'newspack/request-email-change';

	/**
	 * Most orders a lookup returns.
	 */
	const MAX_ORDERS = 50;

	/**
	 * Most paid orders the lifetime donation totals look through for
	 * donations. A reader past it is counted from their most recent orders,
	 * and the result says so.
	 */
	const MAX_DONATION_ORDERS = 500;

	/**
	 * Register.
	 */
	public static function register() {
		$reader_schema = self::reader_schema();
		$by_reader     = [ __CLASS__, 'reader_from_input' ];

		Registry::register(
			self::FIND_READER,
			[
				'label'            => __( 'Find reader', 'newspack-plugin' ),
				'description'      => __( 'Find a reader account by email or user ID: name, email, when it was created, and whether the email is verified.', 'newspack-plugin' ),
				'tier'             => Registry::TIER_READ,
				'input_schema'     => $reader_schema,
				'output_schema'    => [
					'type'       => 'object',
					'properties' => [
						'user_id'        => [ 'type' => 'integer' ],
						'email'          => [ 'type' => 'string' ],
						'name'           => [ 'type' => 'string' ],
						'registered'     => [ 'type' => 'string' ],
						'email_verified' => [ 'type' => 'boolean' ],
					],
				],
				'reader'           => $by_reader,
				'execute_callback' => [ __CLASS__, 'execute_find_reader' ],
			]
		);

		Registry::register(
			self::PASSWORD_RESET,
			[
				'label'            => __( 'Send password reset link', 'newspack-plugin' ),
				'description'      => __( 'Email the reader a link to set a new password.', 'newspack-plugin' ),
				'tier'             => Registry::TIER_ACCOUNT,
				'input_schema'     => $reader_schema,
				'reader'           => $by_reader,
				// Sending a link changes nothing until the reader uses it.
				'meta'             => [ 'annotations' => [ 'destructive' => false ] ],
				'execute_callback' => [ __CLASS__, 'execute_password_reset' ],
			]
		);

		if ( class_exists( WooCommerce_My_Account::class ) && method_exists( WooCommerce_My_Account::class, 'request_email_change' ) ) {
			Registry::register(
				self::EMAIL_CHANGE,
				[
					'label'            => __( 'Request reader email change', 'newspack-plugin' ),
					'description'      => __( 'Start a change of the reader\'s account email. The new address gets a confirmation link and the current one a notice; the account email changes only once the reader confirms. Propose it when the reader asks to switch to a new address they state.', 'newspack-plugin' ),
					'tier'             => Registry::TIER_ACCOUNT,
					'input_schema'     => [
						'type'       => 'object',
						'properties' => [
							'user_id'   => [
								'type'    => 'integer',
								'minimum' => 1,
							],
							'new_email' => [
								'type'   => 'string',
								'format' => 'email',
							],
						],
						'required'   => [ 'user_id', 'new_email' ],
					],
					'reader'           => $by_reader,
					'changes'          => fn( $input ) => [ 'requested_email' => $input['new_email'] ],
					'execute_callback' => [ __CLASS__, 'execute_email_change' ],
				]
			);
		}

		if ( ! function_exists( 'wc_get_orders' ) ) {
			return;
		}

		Registry::register(
			self::LIST_ORDERS,
			[
				'label'            => __( 'List reader orders', 'newspack-plugin' ),
				'description'      => __( 'The reader\'s most recent orders, donations included, with status, amounts and refunds. Matches guest orders placed with the reader\'s email too, and lists guest orders for an email that has no account. listed_totals adds up the listed orders only, not the reader\'s whole history. Ask for donation_totals to add up every donation the reader made, per currency, with the date of the latest.', 'newspack-plugin' ),
				'tier'             => Registry::TIER_READ,
				'input_schema'     => array_merge_recursive(
					$reader_schema,
					[
						'properties' => [
							'limit'           => [
								'type'    => 'integer',
								'minimum' => 1,
								'maximum' => self::MAX_ORDERS,
								'default' => 10,
							],
							'donation_totals' => [
								'type'        => 'boolean',
								'default'     => false,
								'description' => 'Also add up every donation the reader made. It reads the reader\'s whole order history, so ask only when the question is about their giving.',
							],
						],
					]
				),
				'output_schema'    => [
					'type'       => 'object',
					'properties' => [
						'orders'          => [
							'type'  => 'array',
							'items' => [
								'type'       => 'object',
								'properties' => [
									'order_id'    => [ 'type' => 'integer' ],
									'status'      => [ 'type' => 'string' ],
									'total'       => [ 'type' => 'number' ],
									'refunded'    => [ 'type' => 'number' ],
									'currency'    => [ 'type' => 'string' ],
									'created'     => [ 'type' => [ 'string', 'null' ] ],
									'is_donation' => [ 'type' => 'boolean' ],
								],
							],
						],
						'listed_totals'   => [
							'type'       => 'object',
							'properties' => [
								'paid'     => [ 'type' => 'number' ],
								'refunded' => [ 'type' => 'number' ],
								'failed'   => [ 'type' => 'integer' ],
							],
						],
						'donation_totals' => [
							'type'       => 'object',
							'properties' => [
								'by_currency' => [
									'type'  => 'array',
									'items' => [
										'type'       => 'object',
										'properties' => [
											'currency' => [ 'type' => 'string' ],
											'count'    => [ 'type' => 'integer' ],
											'paid'     => [
												'type' => 'number',
												'description' => 'Before refunds: subtract refunded for what the reader gave.',
											],
											'refunded' => [ 'type' => 'number' ],
											'last_donation' => [ 'type' => [ 'string', 'null' ] ],
										],
									],
								],
								'complete'    => [
									'type'        => 'boolean',
									'description' => 'False when the reader has more paid orders than were looked through, so older donations may be missing.',
								],
							],
						],
					],
				],
				'reader'           => $by_reader,
				'execute_callback' => [ __CLASS__, 'execute_list_orders' ],
			]
		);

		if ( ! function_exists( 'wcs_get_users_subscriptions' ) ) {
			return;
		}

		Registry::register(
			self::LIST_SUBSCRIPTIONS,
			[
				'label'            => __( 'List reader subscriptions', 'newspack-plugin' ),
				'description'      => __( 'Every subscription the reader holds: their own, gifts to them, and groups they belong to. Status, price, next payment, what a refund would return, and whether it is complimentary.', 'newspack-plugin' ),
				'tier'             => Registry::TIER_READ,
				'input_schema'     => $reader_schema,
				'output_schema'    => [
					'type'       => 'object',
					'properties' => [
						'subscriptions' => [
							'type'  => 'array',
							'items' => [
								'type'       => 'object',
								'properties' => [
									'relationship'      => [
										'type' => 'string',
										'enum' => [ 'owner', 'gift_recipient', 'purchaser', 'group_member' ],
									],
									'subscription_id'   => [ 'type' => 'integer' ],
									'status'            => [ 'type' => 'string' ],
									'total'             => [ 'type' => 'number' ],
									'currency'          => [ 'type' => 'string' ],
									'billing_period'    => [ 'type' => 'string' ],
									'next_payment'      => [ 'type' => [ 'string', 'null' ] ],
									'refundable_amount' => [ 'type' => [ 'number', 'null' ] ],
									'complimentary'     => [ 'type' => 'boolean' ],
								],
							],
						],
					],
				],
				'reader'           => $by_reader,
				'execute_callback' => [ __CLASS__, 'execute_list_subscriptions' ],
			]
		);
	}

	/**
	 * The schema of a reader given by user ID or email.
	 */
	public static function reader_schema(): array {
		return [
			'type'        => 'object',
			'properties'  => [
				'user_id' => [
					'type'    => 'integer',
					'minimum' => 1,
				],
				'email'   => [
					'type'   => 'string',
					'format' => 'email',
				],
			],
			'description' => 'Give the reader\'s email or their user ID.',
		];
	}

	/**
	 * The reader account the input names.
	 *
	 * Staff accounts are never a match, even ones that also count as readers:
	 * the account tier resets passwords and starts email changes, and staff
	 * holding it must not reach each other's accounts. Anyone who can edit
	 * posts, manage the store or list users is staff here.
	 *
	 * @param array $input Input with `user_id` or `email`.
	 * @return \WP_User|WP_Error
	 */
	public static function user( array $input ) {
		if ( empty( $input['user_id'] ) && empty( $input['email'] ) ) {
			return new WP_Error( 'newspack_reader_missing', __( 'Give the reader\'s email or their user ID.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}
		$user = ! empty( $input['user_id'] )
			? get_userdata( (int) $input['user_id'] )
			: get_user_by( 'email', sanitize_email( (string) ( $input['email'] ?? '' ) ) );
		$is_staff = $user && ( user_can( $user, 'edit_posts' ) || user_can( $user, 'manage_woocommerce' ) || user_can( $user, 'list_users' ) );
		if ( ! $user || $is_staff || ! Reader_Activation::is_user_reader( $user ) ) {
			return new WP_Error( 'newspack_reader_not_found', __( 'No reader account matches.', 'newspack-plugin' ), [ 'status' => 404 ] );
		}
		return $user;
	}

	/**
	 * The audit reader for input naming a reader.
	 *
	 * @param array $input Input.
	 */
	public static function reader_from_input( array $input ): array {
		$user = self::user( $input );
		return [ 'user_id' => is_wp_error( $user ) ? 0 : $user->ID ];
	}

	/**
	 * Find a reader.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function execute_find_reader( array $input ) {
		$user = self::user( $input );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		return [
			'user_id'        => $user->ID,
			'email'          => $user->user_email,
			'name'           => $user->display_name,
			'registered'     => mysql_to_rfc3339( $user->user_registered ),
			'email_verified' => (bool) get_user_meta( $user->ID, Reader_Activation::EMAIL_VERIFIED, true ),
		];
	}

	/**
	 * Send the password reset email.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function execute_password_reset( array $input ) {
		$user = self::user( $input );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		// By email, which is unique: core resolves a login containing "@" as an
		// email first, so an imported login could name another account.
		$sent = retrieve_password( $user->user_email );
		return is_wp_error( $sent ) ? $sent : [ 'sent' => true ];
	}

	/**
	 * Start an email change.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function execute_email_change( array $input ) {
		$user = self::user( $input );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		$requested = WooCommerce_My_Account::request_email_change( $user->ID, sanitize_email( $input['new_email'] ) );
		return is_wp_error( $requested ) ? $requested : [ 'requested' => true ];
	}

	/**
	 * List orders.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function execute_list_orders( array $input ) {
		$user = self::user( $input );
		// An address with no account at all can still have guest orders.
		$guest = is_wp_error( $user ) && empty( $input['user_id'] ) && ! empty( $input['email'] ) && ! get_user_by( 'email', sanitize_email( (string) $input['email'] ) );
		if ( is_wp_error( $user ) && ! $guest ) {
			return $user;
		}
		$customer = $guest ? [ sanitize_email( (string) $input['email'] ) ] : [ $user->ID, $user->user_email ];
		$orders   = self::customer_orders( $customer, $guest, [ 'limit' => min( self::MAX_ORDERS, (int) ( $input['limit'] ?? 10 ) ) ] );
		$rows   = [];
		$listed_totals = [
			'paid'     => 0.0,
			'refunded' => 0.0,
			'failed'   => 0,
		];
		foreach ( $orders as $order ) {
			$created = $order->get_date_created();
			$rows[]  = [
				'order_id'    => $order->get_id(),
				'status'      => $order->get_status(),
				'total'       => (float) $order->get_total(),
				'refunded'    => (float) $order->get_total_refunded(),
				'currency'    => (string) $order->get_currency(),
				'created'     => $created ? $created->date( DATE_RFC3339 ) : null,
				'is_donation' => class_exists( \Newspack\Donations::class ) && \Newspack\Donations::is_donation_order( $order ),
			];
			if ( $order->is_paid() ) {
				$listed_totals['paid'] += (float) $order->get_total();
			}
			$listed_totals['refunded'] += (float) $order->get_total_refunded();
			if ( $order->has_status( 'failed' ) ) {
				++$listed_totals['failed'];
			}
		}
		$result = [
			'orders'        => $rows,
			'listed_totals' => $listed_totals,
		];
		// Opt-in: it loads up to MAX_DONATION_ORDERS orders and their items.
		if ( ! empty( $input['donation_totals'] ) ) {
			$result['donation_totals'] = self::donation_totals( $customer, $guest );
		}
		return $result;
	}

	/**
	 * A customer's orders, newest first: their own and the guest orders placed
	 * with their email. Another account's order can carry the same billing
	 * address, and it belongs to that account, so it is left out. For a guest
	 * address, that leaves only the orders placed without an account.
	 *
	 * @param array    $customer User ID and email, or the guest email.
	 * @param bool     $guest    Whether the customer is a guest address.
	 * @param array    $query    More wc_get_orders() arguments.
	 * @param int|null $found    Set to how many orders the query matched, before other accounts' orders are left out.
	 * @return \WC_Order[]
	 */
	private static function customer_orders( array $customer, bool $guest, array $query, ?int &$found = null ): array {
		$orders = wc_get_orders(
			array_merge(
				[
					'customer' => $customer,
					'type'     => 'shop_order',
					'orderby'  => 'date',
					'order'    => 'DESC',
				],
				$query
			)
		);
		$found   = count( $orders );
		$owner   = $guest ? 0 : (int) $customer[0];
		$is_ours = fn( $order ) => in_array( (int) $order->get_customer_id(), [ 0, $owner ], true );
		return array_values( array_filter( $orders, $is_ours ) );
	}

	/**
	 * Every donation the customer paid, added up per currency: how many, how
	 * much was paid and refunded, and when the latest was made. An order that
	 * mixes donations with other products counts its donation lines alone, as
	 * the billing statement does.
	 *
	 * @param array $customer User ID and email, or the guest email.
	 * @param bool  $guest    Whether the customer is a guest address.
	 * @return array{by_currency: array[], complete: bool}
	 */
	private static function donation_totals( array $customer, bool $guest ): array {
		$totals = [];
		$orders = [];
		$found  = 0;
		if ( class_exists( \Newspack\Donations::class ) ) {
			// A fully refunded order leaves the paid statuses, and its refund
			// still counts.
			$orders = self::customer_orders(
				$customer,
				$guest,
				[
					'status' => array_merge( wc_get_is_paid_statuses(), [ 'refunded' ] ),
					'limit'  => self::MAX_DONATION_ORDERS + 1,
				],
				$found
			);
		}
		// Counted before other accounts' orders are left out, so a cut-off query never reads as complete.
		$complete = $found <= self::MAX_DONATION_ORDERS;
		foreach ( array_slice( $orders, 0, self::MAX_DONATION_ORDERS ) as $order ) {
			if ( ! \Newspack\Donations::is_donation_order( $order ) ) {
				continue;
			}
			$currency = (string) $order->get_currency();
			$created  = $order->get_date_created();
			if ( ! isset( $totals[ $currency ] ) ) {
				// Orders come newest first, so the first one seen is the latest.
				$totals[ $currency ] = [
					'currency'      => $currency,
					'count'         => 0,
					'paid'          => 0.0,
					'refunded'      => 0.0,
					'last_donation' => $created ? $created->date( DATE_RFC3339 ) : null,
				];
			}
			$amounts = \Newspack\My_Account_Invoices::get_statement_amounts( $order );
			++$totals[ $currency ]['count'];
			$totals[ $currency ]['paid']     += $amounts['amount'] + $amounts['refunded'];
			$totals[ $currency ]['refunded'] += $amounts['refunded'];
		}
		return [
			'by_currency' => array_values( $totals ),
			'complete'    => $complete,
		];
	}

	/**
	 * List subscriptions.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function execute_list_subscriptions( array $input ) {
		$user = self::user( $input );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		// WooCommerce Subscriptions Gifting and group subscriptions extend this
		// list with the gifts a reader holds and the groups they belong to.
		$held = wcs_get_users_subscriptions( $user->ID );
		foreach ( Group_Subscription::get_group_subscriptions_for_user( $user->ID ) as $subscription ) {
			$held[ $subscription->get_id() ] = $subscription;
		}

		$rows = [];
		foreach ( $held as $subscription ) {
			$next   = $subscription->get_date( 'next_payment' );
			$order  = Subscribers_Payments::latest_refundable_order( $subscription );
			$rows[] = [
				'relationship'      => self::relationship( $subscription, $user->ID ),
				'subscription_id'   => $subscription->get_id(),
				'status'            => $subscription->get_status(),
				'total'             => (float) $subscription->get_total(),
				'currency'          => (string) $subscription->get_currency(),
				'billing_period'    => (string) $subscription->get_billing_period(),
				'next_payment'      => $next ? mysql_to_rfc3339( $next ) : null,
				'refundable_amount' => $order ? Subscribers_Payments::order_remaining( $order ) : null,
				'complimentary'     => class_exists( Complimentary_Access::class ) && Complimentary_Access::is_complimentary_order( $subscription ),
			];
		}
		return [ 'subscriptions' => $rows ];
	}

	/**
	 * How a reader holds a subscription: they were given it, they hold their
	 * own, they bought it for someone else, or they belong to its group.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @param int              $user_id      The reader.
	 */
	private static function relationship( $subscription, int $user_id ): string {
		if ( WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) === $user_id ) {
			return 'gift_recipient';
		}
		if ( (int) $subscription->get_customer_id() === $user_id ) {
			return WooCommerce_Subscriptions_Gifting::get_holder_id( $subscription ) === $user_id ? 'owner' : 'purchaser';
		}
		return 'group_member';
	}
}
