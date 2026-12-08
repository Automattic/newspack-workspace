<?php
/**
 * My Account: access from one-time purchases, on the Subscriptions page.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the access a reader holds through Access Control's one-time purchase
 * rule. Access Control keeps no membership records, so each entry is read from
 * the paid order and the duration the gates give its product.
 *
 * Status and end date follow the gate's own cutoff, which counts the duration
 * back from the current time (Access_Rules::get_one_time_purchase_cutoff()).
 * Counting months back is not the inverse of counting them forward from the
 * purchase: around the end of a month the two disagree by up to three days, so
 * an end date added on the calendar could show access as active while the gate
 * already denies it.
 */
class My_Account_One_Time_Access {
	/**
	 * Most orders listed for one reader. The oldest are dropped first.
	 */
	const MAX_ORDERS = 50;

	/**
	 * Orders read in one batch.
	 */
	const BATCH_SIZE = 5;

	/**
	 * How long a reader's empty answer is cached, short so that one read overlapping
	 * the flush of a new payment cannot hide the purchase for long.
	 */
	const EMPTY_CACHE_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Object cache group for each reader's matching order IDs.
	 */
	const CACHE_GROUP = 'newspack_one_time_access';

	/**
	 * Per-request memo of each reader's entries.
	 *
	 * @var array<int, array[]>
	 */
	private static array $entries_cache = [];

	/**
	 * Per-request memo of whether each reader has any entry.
	 *
	 * @var array<int, bool>
	 */
	private static array $has_entries_cache = [];

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		// After WooCommerce_My_Account's own filter, which answers without reading the value it is given.
		\add_filter( 'wcs_my_account_redirect_to_single_subscription', [ __CLASS__, 'filter_redirect_to_single_subscription' ], 20 );
		\add_action( 'woocommerce_new_order', [ __CLASS__, 'flush_for_order' ], 10, 2 );
		\add_action( 'woocommerce_update_order', [ __CLASS__, 'flush_for_order' ], 10, 2 );
		\add_action( 'woocommerce_before_delete_order', [ __CLASS__, 'flush_for_order' ], 10, 2 );
		\add_action( 'woocommerce_order_status_changed', [ __CLASS__, 'flush_for_status_change' ], 10, 4 );
		\add_action( 'woocommerce_order_refunded', [ __CLASS__, 'flush_for_order_id' ], 10, 1 );
		\add_action( 'woocommerce_trash_order', [ __CLASS__, 'flush_for_order_id' ], 10, 1 );
		\add_action( 'untrashed_post', [ __CLASS__, 'flush_for_post' ], 10, 1 );
		\add_action( 'wp_trash_post', [ __CLASS__, 'flush_for_post' ], 10, 1 );
		\add_action( 'before_delete_post', [ __CLASS__, 'flush_for_post' ], 10, 1 );
	}

	/**
	 * Drop the cached order IDs of the customer an order belongs to.
	 *
	 * @param int            $order_id Order ID.
	 * @param \WC_Order|null $order    The order the hook passes.
	 */
	public static function flush_for_order( $order_id = 0, $order = null ): void {
		self::flush_order( $order );
	}

	/**
	 * Drop the cached order IDs of the customer an order belongs to, on a status change.
	 *
	 * @param int            $order_id Order ID.
	 * @param string         $from     Previous status.
	 * @param string         $to       New status.
	 * @param \WC_Order|null $order    The order the hook passes.
	 */
	public static function flush_for_status_change( $order_id = 0, $from = '', $to = '', $order = null ): void {
		self::flush_order( $order );
	}

	/**
	 * Drop the cached order IDs of the customer an order belongs to, for hooks that pass only an ID.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function flush_for_order_id( $order_id = 0 ): void {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		self::flush_order( \wc_get_order( (int) $order_id ) );
	}

	/**
	 * Drop the cached order IDs of the customer an order post belongs to, for the posts
	 * that the legacy orders screen trashes, restores and deletes without a WooCommerce hook.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function flush_for_post( $post_id = 0 ): void {
		$order_types = function_exists( 'wc_get_order_types' ) ? \wc_get_order_types() : [ 'shop_order' ];
		if ( ! in_array( \get_post_type( (int) $post_id ), $order_types, true ) ) {
			return;
		}
		self::flush_for_order_id( (int) $post_id );
	}

	/**
	 * Drop a customer's cached order IDs. Guest orders have no reader, and an ID can resolve
	 * to a refund rather than an order.
	 *
	 * @param mixed $order The order.
	 */
	private static function flush_order( $order ): void {
		if ( $order instanceof \WC_Order && $order->get_customer_id() ) {
			\wp_cache_delete( self::get_cache_key( (int) $order->get_customer_id() ), self::CACHE_GROUP );
		}
		self::reset_cache();
	}

	/**
	 * Object cache key of a reader's matching order IDs.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	private static function get_cache_key( int $user_id ): string {
		return 'user_' . $user_id;
	}

	/**
	 * The reader's paid orders holding one of the products, newest first, from the
	 * object cache when it holds them. A full read is cached under the reader's own key,
	 * and so is a limited read that finds nothing, which is a complete answer. The
	 * products it was read for must match.
	 *
	 * @param int   $user_id     User ID.
	 * @param int[] $product_ids Product IDs of the one-time purchase rules.
	 * @param int   $max_matches Stop after this many orders, for a yes or no answer; 0 for every order listed.
	 * @return \WC_Order[]
	 */
	private static function get_orders( int $user_id, array $product_ids, int $max_matches = 0 ): array {
		$key    = self::get_cache_key( $user_id );
		$hash   = md5( \wp_json_encode( $product_ids ) );
		$cached = \wp_cache_get( $key, self::CACHE_GROUP );
		if ( is_array( $cached ) && ( $cached['hash'] ?? '' ) === $hash ) {
			$orders = [];
			$chunk  = $max_matches > 0 ? max( $max_matches, self::BATCH_SIZE ) : max( 1, count( $cached['ids'] ) );
			foreach ( array_chunk( $cached['ids'], $chunk ) as $ids ) {
				foreach ( self::read_orders( $ids ) as $order ) {
					if ( (int) $order->get_customer_id() === $user_id && $order->is_paid() ) {
						$orders[] = $order;
						if ( $max_matches > 0 && count( $orders ) >= $max_matches ) {
							return $orders;
						}
					}
				}
			}
			return $orders;
		}
		$orders = Access_Rules::get_paid_orders_with_products( [ $user_id ], $product_ids, null, $max_matches > 0 ? $max_matches : self::MAX_ORDERS );
		if ( 0 === $max_matches || empty( $orders ) ) {
			$ttl = empty( $orders ) ? self::EMPTY_CACHE_TTL : HOUR_IN_SECONDS;
			\wp_cache_set(
				$key,
				[
					'hash' => $hash,
					'ids'  => array_map( fn( $order ) => (int) $order->get_id(), $orders ),
				],
				self::CACHE_GROUP,
				$ttl // phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined -- Both lifetimes are constants of 300 seconds or more.
			);
		}
		return $orders;
	}

	/**
	 * Read orders by ID in one batch, skipping IDs that no longer resolve.
	 *
	 * @param int[] $ids Order IDs.
	 * @return \WC_Order[]
	 */
	private static function read_orders( array $ids ): array {
		$ids = array_map( 'intval', $ids );
		try {
			$orders = class_exists( '\WC_Order_Factory' ) ? \WC_Order_Factory::get_orders( $ids, true ) : array_map( 'wc_get_order', $ids );
		} catch ( \Throwable $e ) {
			$orders = array_map( 'wc_get_order', $ids );
		}
		return array_values( array_filter( (array) $orders, fn( $order ) => $order instanceof \WC_Order ) );
	}

	/**
	 * The product IDs the one-time purchase rules name, or an empty list when the
	 * reader cannot have an entry.
	 *
	 * @param int $user_id User ID.
	 * @return array{0: array[], 1: int[]} Rules, and their product IDs.
	 */
	private static function get_rules_and_products( int $user_id ): array {
		if ( ! $user_id || ! self::is_enabled() || ! function_exists( 'wc_get_orders' ) ) {
			return [ [], [] ];
		}
		$rules = self::get_rules();
		$ids   = [];
		foreach ( $rules as $rule ) {
			$ids = array_merge( $ids, $rule['product_ids'] );
		}
		$ids = array_values( array_unique( $ids ) );
		sort( $ids );
		return [ $rules, $ids ];
	}

	/**
	 * Clear the per-request memo.
	 */
	public static function reset_cache(): void {
		self::$entries_cache     = [];
		self::$has_entries_cache = [];
	}

	/**
	 * Whether the Subscriptions page lists one-time purchases: the site uses Newspack's
	 * My Account, whose template renders the list, Access Control's gates are active, and WooCommerce
	 * Memberships, which lists its own memberships there, is off.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return version_compare( WooCommerce_My_Account::get_version(), '1.0.0', '>=' )
			&& Content_Gate::is_gating_active()
			&& ! Memberships::is_active();
	}

	/**
	 * Whether the reader has a one-time purchase to list, active or ended.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function user_has_entries( int $user_id ): bool {
		if ( isset( self::$entries_cache[ $user_id ] ) ) {
			return ! empty( self::$entries_cache[ $user_id ] );
		}
		if ( isset( self::$has_entries_cache[ $user_id ] ) ) {
			return self::$has_entries_cache[ $user_id ];
		}
		[ $rules, $product_ids ] = self::get_rules_and_products( $user_id );
		self::$has_entries_cache[ $user_id ] = ! empty( $rules ) && ! empty( self::get_orders( $user_id, $product_ids, 1 ) );
		return self::$has_entries_cache[ $user_id ];
	}

	/**
	 * The reader's one-time purchases that still give access, soonest to end first.
	 *
	 * @param int $user_id User ID.
	 * @return array[] Entries, as get_entries() returns them.
	 */
	public static function get_active_entries( int $user_id ): array {
		return array_values( array_filter( self::get_entries( $user_id ), fn( $entry ) => $entry['is_active'] ) );
	}

	/**
	 * The reader's one-time purchases whose access has ended, most recently ended first.
	 *
	 * @param int $user_id User ID.
	 * @return array[] Entries, as get_entries() returns them.
	 */
	public static function get_ended_entries( int $user_id ): array {
		return array_values( array_filter( self::get_entries( $user_id ), fn( $entry ) => ! $entry['is_active'] ) );
	}

	/**
	 * Keep the Subscriptions page, rather than the reader's only subscription, as the
	 * tab's destination when it also lists one-time purchases.
	 *
	 * @param bool $redirect Whether to send the reader to their only subscription.
	 * @return bool
	 */
	public static function filter_redirect_to_single_subscription( $redirect ) {
		if ( ! $redirect ) {
			return false;
		}
		return ! self::user_has_entries( \get_current_user_id() );
	}

	/**
	 * The one-time purchase rule values of every published gate with custom access on.
	 *
	 * @return array[] Sanitized rule values. A rule naming no product or carrying an
	 *                 unreadable duration grants nothing, so it is left out, and so is
	 *                 a rule that shares its group with another: a group grants access
	 *                 only when all its rules pass, so the purchase alone gives none.
	 */
	private static function get_rules(): array {
		$gates = array_merge(
			Content_Gate::get_gates( Content_Gate::GATE_CPT, 'publish' ),
			Content_Gate::get_gates( Content_Gate::GATE_CPT, 'publish', true )
		);
		$rules = [];
		foreach ( $gates as $gate ) {
			if ( \is_wp_error( $gate ) || empty( $gate['custom_access']['active'] ) ) {
				continue;
			}
			foreach ( Access_Rules::normalize_rules( (array) ( $gate['custom_access']['access_rules'] ?? [] ) ) as $group ) {
				$group = array_filter( (array) $group, fn( $rule ) => is_array( $rule ) && isset( $rule['slug'] ) );
				$rule  = reset( $group );
				if ( 1 !== count( $group ) || 'one_time_purchase' !== $rule['slug'] ) {
					continue;
				}
				$value = Access_Rules::sanitize_one_time_purchase_value( $rule['value'] ?? [] );
				if ( empty( $value['product_ids'] ) || false === Access_Rules::get_one_time_purchase_cutoff( $value ) ) {
					continue;
				}
				$rules[ md5( \wp_json_encode( $value ) ) ] = $value;
			}
		}
		return array_values( $rules );
	}

	/**
	 * Every purchase a gate grants access for, listed whether its access is active or has
	 * ended, so buying a pass again adds a purchase rather than replacing the one before.
	 * Active ones come first, soonest to end first; ended ones follow, most recently ended
	 * first. At most MAX_ORDERS orders are read, the newest first.
	 *
	 * @param int $user_id User ID.
	 * @return array[] {
	 *     @type \WC_Order              $order      The paid order.
	 *     @type \WC_Order_Item_Product $item       The order item.
	 *     @type string                 $name       The order item's name.
	 *     @type int                    $purchased  When the order was created.
	 *     @type int|null               $ends       When access ends, or null when it does not.
	 *     @type bool                   $is_active  Whether access is active.
	 * }
	 */
	public static function get_entries( int $user_id ): array {
		if ( isset( self::$entries_cache[ $user_id ] ) ) {
			return self::$entries_cache[ $user_id ];
		}
		self::$entries_cache[ $user_id ] = [];
		[ $rules, $product_ids ]         = self::get_rules_and_products( $user_id );
		if ( empty( $rules ) ) {
			return [];
		}

		$now = time();

		$active = [];
		$ended  = [];
		foreach ( self::get_orders( $user_id, $product_ids ) as $order ) {
			$date_created = $order->get_date_created();
			if ( ! $date_created ) {
				continue;
			}
			$purchased = $date_created->getTimestamp();
			foreach ( $order->get_items() as $item ) {
				$item_ids  = array_filter( [ (int) $item->get_product_id(), (int) $item->get_variation_id() ] );
				$ends      = false;
				$is_active = false;
				foreach ( $rules as $rule ) {
					if ( ! array_intersect( $item_ids, $rule['product_ids'] ) ) {
						continue;
					}
					$rule_ends = self::get_end_timestamp( $purchased, $rule, $now );
					$ends      = null === $rule_ends || null === $ends ? null : max( (int) $ends, $rule_ends );
					$is_active = $is_active || null === $rule_ends || $purchased > Access_Rules::get_one_time_purchase_cutoff( $rule, $now );
				}
				if ( false === $ends ) {
					continue;
				}
				$entry = [
					'order'     => $order,
					'item'      => $item,
					'name'      => (string) $item->get_name(),
					'purchased' => $purchased,
					'ends'      => $ends,
					'is_active' => $is_active,
				];
				if ( $is_active ) {
					$active[] = $entry;
				} else {
					$ended[] = $entry;
				}
			}
		}
		usort( $active, fn( $a, $b ) => [ null === $a['ends'], $a['ends'], $b['purchased'] ] <=> [ null === $b['ends'], $b['ends'], $a['purchased'] ] );
		usort( $ended, fn( $a, $b ) => [ $b['ends'], $b['purchased'] ] <=> [ $a['ends'], $a['purchased'] ] );

		self::$entries_cache[ $user_id ] = array_merge( $active, $ended );
		return self::$entries_cache[ $user_id ];
	}

	/**
	 * When a purchase's access ends under a rule: the first moment the gate's cutoff
	 * reaches the purchase.
	 *
	 * For months that moment falls within the four days before the purchase date
	 * plus the months, at midnight or at the purchase's time of day. Counting back
	 * can also let access back in for a few hours after the first refusal, so for
	 * access the gate still grants at $now this is the next refusal instead.
	 *
	 * @param int   $purchased When the order was created.
	 * @param array $rule      Sanitized rule value with a readable duration.
	 * @param int   $now       Current timestamp.
	 * @return int|null Timestamp, or null for access with no end.
	 */
	private static function get_end_timestamp( int $purchased, array $rule, int $now ): ?int {
		if ( 'forever' === $rule['duration_unit'] ) {
			return null;
		}
		$end = strtotime( sprintf( '+%d %s', $rule['duration_value'], $rule['duration_unit'] ), $purchased );
		if ( 'days' === $rule['duration_unit'] ) {
			return $end;
		}
		$time_of_day = $purchased - strtotime( 'midnight', $purchased );
		$from        = $end - 4 * DAY_IN_SECONDS;
		if ( $purchased > Access_Rules::get_one_time_purchase_cutoff( $rule, $now ) ) {
			$from = max( $from, $now );
		}
		for ( $day = strtotime( 'midnight', $from ); $day < $end; $day = strtotime( '+1 day', $day ) ) {
			foreach ( [ $day, $day + $time_of_day ] as $moment ) {
				if ( Access_Rules::get_one_time_purchase_cutoff( $rule, $moment ) >= $purchased ) {
					return $moment;
				}
			}
		}
		return $end;
	}

	/**
	 * What the reader paid for a one-time purchase: the order's total when the purchase
	 * is all the order holds, so discounts and tax count, else the line's total after
	 * discounts, less what was refunded on it, with tax when the shop shows prices with tax.
	 *
	 * @param array $entry An entry, as get_entries() returns it.
	 * @return string Price markup.
	 */
	public static function get_formatted_total( array $entry ): string {
		$order = $entry['order'];
		if ( 1 === count( $order->get_items() ) ) {
			return (string) $order->get_formatted_order_total();
		}
		$item    = $entry['item'];
		$item_id = $item->get_id();
		$amount  = (float) $item->get_total() - (float) $order->get_total_refunded_for_item( $item_id );
		if ( 'incl' === \get_option( 'woocommerce_tax_display_cart' ) ) {
			$amount += (float) $item->get_total_tax();
			foreach ( array_keys( (array) ( $item->get_taxes()['total'] ?? [] ) ) as $tax_id ) {
				$amount -= (float) $order->get_tax_refunded_for_item( $item_id, $tax_id );
			}
		}
		return \wc_price( $amount, [ 'currency' => $order->get_currency() ] );
	}

	/**
	 * Render the reader's active one-time purchases as cards, in the subscription cards'
	 * pattern. Ended ones are listed with previous subscriptions instead.
	 *
	 * @param int $user_id User ID.
	 */
	public static function render_section( int $user_id ): void {
		$entries = self::get_active_entries( $user_id );
		if ( empty( $entries ) ) {
			return;
		}
		?>
		<section class="newspack-my-account__subscriptions newspack-my-account__subscriptions--one-time">
			<h2><?php esc_html_e( 'One-time purchases', 'newspack-plugin' ); ?></h2>
			<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3 newspack-my-account__subscription-list">
				<?php
				foreach ( $entries as $entry ) :
					if ( null === $entry['ends'] ) {
						$meta = __( 'No end date', 'newspack-plugin' );
					} else {
						/* translators: %s: date access from a one-time purchase ends */
						$meta = sprintf( __( 'Ends: %s', 'newspack-plugin' ), My_Account_Donations::format_timestamp( $entry['ends'] ) );
					}
					My_Account_Subscriptions::render_card(
						[
							'title'        => esc_html( $entry['name'] ),
							'status'       => 'active',
							'status_label' => __( 'Active', 'newspack-plugin' ),
							'meta'         => [ esc_html( $meta ) ],
							'url'          => $entry['order']->get_view_order_url(),
							'action_label' => __( 'View order', 'newspack-plugin' ),
						]
					);
				endforeach;
				?>
			</div>
		</section>
		<?php
	}
}
My_Account_One_Time_Access::init();
