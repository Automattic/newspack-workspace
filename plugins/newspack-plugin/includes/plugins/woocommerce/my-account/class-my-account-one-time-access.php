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
	 * How long an ended purchase stays listed.
	 */
	const ENDED_LISTING_WINDOW = 90 * DAY_IN_SECONDS;

	/**
	 * Most orders read for one reader.
	 */
	const MAX_ORDERS = 50;

	/**
	 * Per-request memo of each reader's entries.
	 *
	 * @var array<int, array[]>
	 */
	private static array $entries_cache = [];

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		// After WooCommerce_My_Account's own filter, which answers without reading the value it is given.
		\add_filter( 'wcs_my_account_redirect_to_single_subscription', [ __CLASS__, 'filter_redirect_to_single_subscription' ], 20 );
	}

	/**
	 * Clear the per-request memo.
	 */
	public static function reset_cache(): void {
		self::$entries_cache = [];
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
	 * Whether the reader has a one-time purchase to list.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function user_has_entries( int $user_id ): bool {
		return ! empty( self::get_entries( $user_id ) );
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
	 * The reader's one-time purchases that give access: each one still active, and each
	 * that ended within ENDED_LISTING_WINDOW unless the reader has bought that product
	 * again since. The product is the one a rule names, so another variation of a
	 * product the rule names counts as buying it again. Active ones come first, soonest to end first; ended ones follow,
	 * most recently ended first.
	 *
	 * @param int $user_id User ID.
	 * @return array[] {
	 *     @type \WC_Order $order      The paid order.
	 *     @type string    $name       The order item's name.
	 *     @type int       $purchased  When the order was created.
	 *     @type int|null  $ends       When access ends, or null when it does not.
	 *     @type bool      $is_active  Whether access is active.
	 * }
	 */
	public static function get_entries( int $user_id ): array {
		if ( isset( self::$entries_cache[ $user_id ] ) ) {
			return self::$entries_cache[ $user_id ];
		}
		self::$entries_cache[ $user_id ] = [];
		if ( ! $user_id || ! self::is_enabled() || ! function_exists( 'wc_get_orders' ) ) {
			return [];
		}
		$rules = self::get_rules();
		if ( empty( $rules ) ) {
			return [];
		}

		$now         = time();
		$listed_from = $now - self::ENDED_LISTING_WINDOW;
		$since       = $listed_from;
		$product_ids = [];
		foreach ( $rules as $rule ) {
			$product_ids = array_merge( $product_ids, $rule['product_ids'] );
			$cutoff      = Access_Rules::get_one_time_purchase_cutoff( $rule, $listed_from );
			$since       = null === $cutoff || null === $since ? null : min( $since, $cutoff - 4 * DAY_IN_SECONDS );
		}
		$product_ids = array_values( array_unique( $product_ids ) );

		$by_product = [];
		foreach ( Access_Rules::get_paid_orders_with_products( [ $user_id ], $product_ids, $since, self::MAX_ORDERS ) as $order ) {
			$date_created = $order->get_date_created();
			if ( ! $date_created ) {
				continue;
			}
			$purchased = $date_created->getTimestamp();
			foreach ( $order->get_items() as $item ) {
				$product_id   = (int) $item->get_product_id();
				$variation_id = (int) $item->get_variation_id();
				$item_ids     = array_filter( [ $product_id, $variation_id ] );
				$named_ids    = [];
				$ends         = false;
				$is_active    = false;
				foreach ( $rules as $rule ) {
					$matched_ids = array_intersect( $item_ids, $rule['product_ids'] );
					if ( ! $matched_ids ) {
						continue;
					}
					$named_ids = array_merge( $named_ids, $matched_ids );
					$rule_ends = self::get_end_timestamp( $purchased, $rule, $now );
					$ends      = null === $rule_ends || null === $ends ? null : max( (int) $ends, $rule_ends );
					$is_active = $is_active || null === $rule_ends || $purchased > Access_Rules::get_one_time_purchase_cutoff( $rule, $now );
				}
				if ( false === $ends ) {
					continue;
				}
				if ( ! $is_active && $ends <= $listed_from ) {
					continue;
				}
				$by_product[ in_array( $product_id, $named_ids, true ) ? $product_id : $variation_id ][] = [
					'order'     => $order,
					'name'      => (string) $item->get_name(),
					'purchased' => $purchased,
					'ends'      => $ends,
					'is_active' => $is_active,
				];
			}
		}

		$active = [];
		$ended  = [];
		foreach ( $by_product as $purchases ) {
			$product_active = array_filter( $purchases, fn( $entry ) => $entry['is_active'] );
			if ( $product_active ) {
				$active = array_merge( $active, array_values( $product_active ) );
				continue;
			}
			usort( $purchases, fn( $a, $b ) => $b['ends'] <=> $a['ends'] );
			$ended[] = $purchases[0];
		}
		usort( $active, fn( $a, $b ) => [ null === $a['ends'], $a['ends'], $b['purchased'] ] <=> [ null === $b['ends'], $b['ends'], $a['purchased'] ] );
		usort( $ended, fn( $a, $b ) => $b['ends'] <=> $a['ends'] );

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
	 * Render the reader's one-time purchases as cards, in the subscription cards' pattern.
	 *
	 * @param int $user_id User ID.
	 */
	public static function render_section( int $user_id ): void {
		$entries = self::get_entries( $user_id );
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
					} elseif ( $entry['is_active'] ) {
						/* translators: %s: date access from a one-time purchase ends */
						$meta = sprintf( __( 'Ends: %s', 'newspack-plugin' ), My_Account_Donations::format_timestamp( $entry['ends'] ) );
					} else {
						/* translators: %s: date access from a one-time purchase ended */
						$meta = sprintf( __( 'Ended: %s', 'newspack-plugin' ), My_Account_Donations::format_timestamp( $entry['ends'] ) );
					}
					My_Account_Subscriptions::render_card(
						[
							'title'        => esc_html( $entry['name'] ),
							'status'       => $entry['is_active'] ? 'active' : 'expired',
							'status_label' => $entry['is_active'] ? __( 'Active', 'newspack-plugin' ) : __( 'Ended', 'newspack-plugin' ),
							'meta'         => [ esc_html( $meta ) ],
							'url'          => My_Account_Invoices::get_viewable_order( $entry['order']->get_id() ) ? My_Account_Invoices::get_invoice_url( $entry['order'] ) : '',
							'new_tab'      => true,
							'action_label' => __( 'View invoice', 'newspack-plugin' ),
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
