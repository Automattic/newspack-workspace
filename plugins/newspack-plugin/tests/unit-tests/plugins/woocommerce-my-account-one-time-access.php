<?php
/**
 * Tests for access from one-time purchases on the My Account Subscriptions page.
 *
 * @package Newspack\Tests
 */

use Newspack\Content_Gate;
use Newspack\My_Account_Donations;
use Newspack\My_Account_One_Time_Access;
use Newspack\My_Account_Subscriptions;
use Newspack\WooCommerce_My_Account;

require_once __DIR__ . '/../../mocks/wc-mocks.php';
require_once __DIR__ . '/../../mocks/wc-my-account.php';

/**
 * The Subscriptions page lists what each one-time purchase gives the reader.
 *
 * @group My_Account_One_Time_Access
 */
class Newspack_Test_My_Account_One_Time_Access extends WP_UnitTestCase {

	/**
	 * A pass granting 30 days.
	 */
	const MONTH_PASS = 9301;

	/**
	 * A pass granting access with no end.
	 */
	const LIFETIME_PASS = 9302;

	/**
	 * A pass granting one month.
	 */
	const CALENDAR_PASS = 9303;

	/**
	 * A product a subscription rule names.
	 */
	const SUBSCRIPTION_PRODUCT = 9304;

	/**
	 * A pass that grants access only alongside a subscription.
	 */
	const ADD_ON_PASS = 9305;

	/**
	 * A pass sold in variations, which its rule names by the parent product.
	 */
	const VARIABLE_PASS = 9306;

	/**
	 * The signed-in reader.
	 *
	 * @var int
	 */
	private $reader_id;

	/**
	 * Set up gates and a reader.
	 */
	public function set_up() {
		parent::set_up();
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
		global $orders_database, $subscriptions_database;
		$orders_database        = [];
		$subscriptions_database = [];

		$this->create_gate(
			[
				[ self::one_time_rule( self::MONTH_PASS, 30, 'days' ) ],
				[ self::one_time_rule( self::LIFETIME_PASS, 0, 'forever' ) ],
				[ self::one_time_rule( self::CALENDAR_PASS, 1, 'months' ) ],
				[
					[
						'slug'  => 'subscription',
						'value' => [ self::SUBSCRIPTION_PRODUCT ],
					],
				],
			]
		);

		$this->reader_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $this->reader_id );
		My_Account_Donations::reset_cache();
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		wp_set_current_user( 0 );
		My_Account_Donations::reset_cache();
		parent::tear_down();
	}

	/**
	 * A one-time purchase rule for one product.
	 *
	 * @param int    $product_id Product ID.
	 * @param int    $value      Duration value.
	 * @param string $unit       Duration unit.
	 * @return array
	 */
	private static function one_time_rule( int $product_id, int $value, string $unit ): array {
		return [
			'slug'  => 'one_time_purchase',
			'value' => [
				'product_ids'    => [ $product_id ],
				'duration_value' => $value,
				'duration_unit'  => $unit,
			],
		];
	}

	/**
	 * Create a published gate with custom access on.
	 *
	 * @param array $access_rules Access rule groups.
	 */
	private function create_gate( array $access_rules ): void {
		$gate_id = $this->factory->post->create(
			[
				'post_type'   => Content_Gate::GATE_CPT,
				'post_status' => 'publish',
			]
		);
		update_post_meta(
			$gate_id,
			'custom_access',
			[
				'active'       => true,
				'access_rules' => $access_rules,
			]
		);
	}

	/**
	 * Create a paid order.
	 *
	 * @param int    $product_id  Product bought.
	 * @param string $created     When the order was created, as strtotime() reads it.
	 * @param int    $customer_id  Customer; the signed-in reader by default.
	 * @param int    $variation_id Variation bought, if any.
	 * @return WC_Order
	 */
	private function buy( int $product_id, string $created, int $customer_id = 0, int $variation_id = 0 ): WC_Order {
		return wc_create_order(
			[
				'customer_id'  => $customer_id ? $customer_id : $this->reader_id,
				'status'       => 'completed',
				'total'        => 10,
				'date_created' => gmdate( 'Y-m-d H:i:s', strtotime( $created ) ),
				'items'        => [
					new WC_Order_Item_Product(
						[
							'product_id'   => $product_id,
							'variation_id' => $variation_id,
							'name'         => 'Pass ' . ( $variation_id ? $variation_id : $product_id ),
						]
					),
				],
			]
		);
	}

	/**
	 * Active purchases are listed with their end date, a purchase with no end last;
	 * an ended one follows them.
	 */
	public function test_lists_active_purchases_then_ended_ones() {
		$lifetime = $this->buy( self::LIFETIME_PASS, '-400 days' );
		$month    = $this->buy( self::MONTH_PASS, '-10 days' );
		$ended    = $this->buy( self::CALENDAR_PASS, '-50 days' );

		$entries = My_Account_One_Time_Access::get_entries( $this->reader_id );

		$this->assertSame( [ $month->get_id(), $lifetime->get_id(), $ended->get_id() ], array_map( fn( $entry ) => $entry['order']->get_id(), $entries ) );
		$this->assertSame( 'Pass ' . self::MONTH_PASS, $entries[0]['name'] );
		$this->assertTrue( $entries[0]['is_active'] );
		$this->assertSame( $month->get_date_created()->getTimestamp() + 30 * DAY_IN_SECONDS, $entries[0]['ends'] );
		$this->assertTrue( $entries[1]['is_active'] );
		$this->assertNull( $entries[1]['ends'], 'Lifetime access has no end date.' );
		$this->assertFalse( $entries[2]['is_active'] );
	}

	/**
	 * A month counted back from the day after the end of February lands past January 31,
	 * so the gate stops granting a month bought on January 31 at the start of March 1.
	 */
	public function test_a_month_from_the_last_day_of_january_ends_when_march_begins() {
		$year = (int) gmdate( 'Y' ) + 1;
		$this->buy( self::CALENDAR_PASS, $year . '-01-31 12:00:00' );

		$entries = My_Account_One_Time_Access::get_entries( $this->reader_id );

		$this->assertSame( gmmktime( 0, 0, 0, 3, 1, $year ), $entries[0]['ends'] );
	}

	/**
	 * A month bought on March 1 ends when the gate's cutoff first reaches it: in a year
	 * without February 29, a month back from March 29 overflows to March 1, three days
	 * before April 1.
	 */
	public function test_a_month_ends_when_the_gate_first_denies_it() {
		$year = (int) gmdate( 'Y' ) + 1;
		while ( checkdate( 2, 29, $year ) ) {
			++$year;
		}
		$purchased = $this->buy( self::CALENDAR_PASS, $year . '-03-01 12:00:00' )->get_date_created()->getTimestamp();

		$entries = My_Account_One_Time_Access::get_entries( $this->reader_id );
		$rule    = [
			'duration_value' => 1,
			'duration_unit'  => 'months',
		];

		$this->assertSame( gmmktime( 12, 0, 0, 3, 29, $year ), $entries[0]['ends'] );
		$this->assertGreaterThanOrEqual( $purchased, Newspack\Access_Rules::get_one_time_purchase_cutoff( $rule, $entries[0]['ends'] ) );
		$this->assertLessThan( $purchased, Newspack\Access_Rules::get_one_time_purchase_cutoff( $rule, $entries[0]['ends'] - 1 ) );
	}

	/**
	 * Every ended purchase stays listed, however long ago it ended, and buying a pass
	 * again lists the new purchase as active beside the ended one.
	 */
	public function test_keeps_long_ended_and_renewed_purchases() {
		$long_ended = $this->buy( self::CALENDAR_PASS, '-400 days' );
		$ended      = $this->buy( self::MONTH_PASS, '-45 days' );
		$renewal    = $this->buy( self::MONTH_PASS, '-5 days' );

		$this->assertSame( [ $renewal->get_id(), $ended->get_id(), $long_ended->get_id() ], array_map( fn( $entry ) => $entry['order']->get_id(), My_Account_One_Time_Access::get_entries( $this->reader_id ) ) );
		$this->assertSame( [ $renewal->get_id() ], array_map( fn( $entry ) => $entry['order']->get_id(), My_Account_One_Time_Access::get_active_entries( $this->reader_id ) ) );
		$this->assertSame( [ $ended->get_id(), $long_ended->get_id() ], array_map( fn( $entry ) => $entry['order']->get_id(), My_Account_One_Time_Access::get_ended_entries( $this->reader_id ) ) );
	}

	/**
	 * Buying another variation of a pass its rule names by the parent product lists
	 * the new purchase as active and keeps the ended one.
	 */
	public function test_another_variation_of_the_same_pass_keeps_the_ended_one() {
		$this->create_gate( [ [ self::one_time_rule( self::VARIABLE_PASS, 30, 'days' ) ] ] );
		$ended   = $this->buy( self::VARIABLE_PASS, '-45 days', 0, self::VARIABLE_PASS * 10 + 1 );
		$renewal = $this->buy( self::VARIABLE_PASS, '-5 days', 0, self::VARIABLE_PASS * 10 + 2 );

		$this->assertSame( [ $renewal->get_id() ], array_map( fn( $entry ) => $entry['order']->get_id(), My_Account_One_Time_Access::get_active_entries( $this->reader_id ) ) );
		$this->assertSame( [ $ended->get_id() ], array_map( fn( $entry ) => $entry['order']->get_id(), My_Account_One_Time_Access::get_ended_entries( $this->reader_id ) ) );
	}

	/**
	 * The Subscriptions page lists active purchases as cards and ended ones as rows of
	 * its history, which takes a heading that covers them.
	 */
	public function test_page_lists_active_purchases_as_cards_and_ended_ones_as_history() {
		$this->buy( self::LIFETIME_PASS, '-400 days' );
		$this->buy( self::MONTH_PASS, '-45 days' );

		ob_start();
		wc_get_template( 'myaccount/my-subscriptions.php', [ 'current_page' => 1 ] );
		$output = ob_get_clean();

		$this->assertSame( 1, substr_count( $output, 'newspack-my-account__subscription-card"' ) );
		$this->assertStringContainsString( 'Pass ' . self::LIFETIME_PASS, $output );
		$this->assertStringContainsString( 'Previous purchases', $output );
		$this->assertStringNotContainsString( 'Previous subscriptions', $output );
		$this->assertStringContainsString( 'woocommerce-orders-table__row--status-expired', $output );
		$this->assertStringContainsString( 'Expired', $output );
		$this->assertStringNotContainsString( 'Ended:', $output );
		$this->assertSame( 1, preg_match( '/<tr\b[^>]*woocommerce-orders-table__row--status-expired.*?<\/tr>/s', $output, $row ) );
		$this->assertStringContainsString( 'class="newspack-ui__status newspack-ui__status--error"', $row[0] );
		$this->assertStringNotContainsString( 'newspack-ui__badge', $row[0] );
	}

	/**
	 * Ended purchases share the history's pages with previous subscriptions, most
	 * recently ended first.
	 */
	public function test_history_merges_ended_purchases_with_previous_subscriptions() {
		update_option( 'posts_per_page', 2 );
		$older        = $this->buy( self::MONTH_PASS, '-200 days' );
		$newer        = $this->buy( self::MONTH_PASS, '-45 days' );
		$subscription = wcs_create_subscription(
			[
				'customer_id'      => $this->reader_id,
				'status'           => 'expired',
				'total'            => 12,
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'times'            => [ 'end' => strtotime( '-100 days' ) ],
				'items'            => [
					new WC_Order_Item_Product(
						[
							'product_id' => self::SUBSCRIPTION_PRODUCT,
							'name'       => 'Digital Subscription',
						]
					),
				],
			]
		);
		My_Account_Donations::reset_cache();

		$first  = My_Account_Subscriptions::get_page( $this->reader_id, 1 );
		$second = My_Account_Subscriptions::get_page( $this->reader_id, 2 );

		$this->assertTrue( $first['has_ended_purchases'] );
		$this->assertSame( 2, $first['max_num_pages'] );
		$this->assertSame( $newer->get_id(), $first['previous'][0]['order']->get_id() );
		$this->assertSame( $subscription, $first['previous'][1] );
		$this->assertSame( $older->get_id(), $second['previous'][0]['order']->get_id() );
	}

	/**
	 * A reader whose only one-time purchases have ended keeps the Subscriptions page,
	 * which lists them as history with no cards.
	 */
	public function test_ended_purchases_alone_keep_the_subscriptions_page() {
		$this->buy( self::MONTH_PASS, '-200 days' );

		$this->assertTrue( My_Account_Donations::current_user_has_subscriptions_page() );
		$this->assertSame( [], My_Account_One_Time_Access::get_active_entries( $this->reader_id ) );

		ob_start();
		wc_get_template( 'myaccount/my-subscriptions.php', [ 'current_page' => 1 ] );
		$output = ob_get_clean();

		$this->assertStringNotContainsString( 'One-time purchases', $output );
		$this->assertStringContainsString( 'Previous purchases', $output );
		$this->assertStringNotContainsString( 'no_subscriptions', $output );
	}

	/**
	 * A product only a subscription rule names is not a one-time purchase, and another
	 * reader's purchase is not this reader's.
	 */
	public function test_leaves_out_subscription_products_and_other_readers_purchases() {
		$other_reader = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$this->buy( self::SUBSCRIPTION_PRODUCT, '-5 days' );
		$this->buy( self::MONTH_PASS, '-5 days', $other_reader );

		$this->assertSame( [], My_Account_One_Time_Access::get_entries( $this->reader_id ) );
		$this->assertCount( 1, My_Account_One_Time_Access::get_entries( $other_reader ) );
	}

	/**
	 * A purchase that a gate counts only alongside another rule gives no access by itself.
	 */
	public function test_leaves_out_purchases_a_gate_pairs_with_another_rule() {
		$this->create_gate(
			[
				[
					self::one_time_rule( self::ADD_ON_PASS, 30, 'days' ),
					[
						'slug'  => 'subscription',
						'value' => [ self::SUBSCRIPTION_PRODUCT ],
					],
				],
			]
		);
		$this->buy( self::ADD_ON_PASS, '-5 days' );

		$this->assertSame( [], My_Account_One_Time_Access::get_entries( $this->reader_id ) );
	}

	/**
	 * WooCommerce's own My Account has no template for the list, so it neither keeps
	 * the Subscriptions page nor stops the redirect to a single subscription.
	 */
	public function test_lists_nothing_on_woocommerce_my_account() {
		$this->buy( self::MONTH_PASS, '-5 days' );
		$use_woocommerce_my_account = fn() => '0.0.0';
		add_filter( 'newspack_my_account_version', $use_woocommerce_my_account );

		$this->assertFalse( My_Account_One_Time_Access::is_enabled() );
		$this->assertSame( [], My_Account_One_Time_Access::get_entries( $this->reader_id ) );
		$this->assertFalse( My_Account_Donations::current_user_has_subscriptions_page() );
		$this->assertTrue( apply_filters( 'wcs_my_account_redirect_to_single_subscription', true ) );

		remove_filter( 'newspack_my_account_version', $use_woocommerce_my_account );
	}

	/**
	 * Without Audience Management the gates are inert, so nothing is listed and a
	 * reader's only subscription is still where the tab leads.
	 */
	public function test_lists_nothing_while_gating_is_inactive() {
		$this->buy( self::MONTH_PASS, '-5 days' );
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		My_Account_One_Time_Access::reset_cache();

		$this->assertFalse( My_Account_One_Time_Access::is_enabled() );
		$this->assertSame( [], My_Account_One_Time_Access::get_entries( $this->reader_id ) );
		$this->assertTrue( apply_filters( 'wcs_my_account_redirect_to_single_subscription', true ) );

		remove_filter( 'newspack_reader_activation_enabled', '__return_false' );
		My_Account_One_Time_Access::reset_cache();
	}

	/**
	 * A reader whose only access is a one-time purchase still has a Subscriptions page,
	 * and a reader with one subscription is not sent past the page that lists the purchase,
	 * even by WooCommerce_My_Account's filter, which answers without reading the value.
	 */
	public function test_one_time_access_keeps_the_subscriptions_page() {
		add_filter( 'wcs_my_account_redirect_to_single_subscription', [ WooCommerce_My_Account::class, 'redirect_to_single_subscription' ] );
		$this->assertFalse( My_Account_Donations::current_user_has_subscriptions_page() );
		$this->assertTrue( apply_filters( 'wcs_my_account_redirect_to_single_subscription', true ) );

		$order = $this->buy( self::MONTH_PASS, '-5 days' );
		do_action( 'woocommerce_new_order', $order->get_id(), $order );
		My_Account_Donations::reset_cache();

		$this->assertTrue( My_Account_Donations::current_user_has_subscriptions_page() );
		$this->assertFalse( apply_filters( 'wcs_my_account_redirect_to_single_subscription', true ) );
	}

	/**
	 * An expired subscription whose last renewal payment failed, with a resubscribe action.
	 *
	 * @param string $ended When the subscription ended, as strtotime() reads it.
	 * @return WC_Subscription
	 */
	private function make_failed_payment_subscription( string $ended ): WC_Subscription {
		$failed       = new WC_Order(
			[
				'status' => 'failed',
				'total'  => 250,
			]
		);
		$subscription = wcs_create_subscription(
			[
				'customer_id'      => $this->reader_id,
				'status'           => 'expired',
				'total'            => 12,
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'times'            => [ 'end' => strtotime( $ended ) ],
				'related_orders'   => [ 'renewal' => [ $failed ] ],
				'items'            => [
					new WC_Order_Item_Product(
						[
							'product_id' => self::SUBSCRIPTION_PRODUCT,
							'name'       => 'Digital Subscription',
						]
					),
				],
			]
		);
		add_filter(
			'wcs_view_subscription_actions',
			function ( $actions ) {
				$actions['resubscribe'] = [
					'url'  => 'https://example.test/?resubscribe=1',
					'name' => 'Resubscribe',
				];
				return $actions;
			}
		);
		My_Account_Donations::reset_cache();
		return $subscription;
	}

	/**
	 * The Subscriptions page markup.
	 *
	 * @return string
	 */
	private function render_page(): string {
		ob_start();
		wc_get_template( 'myaccount/my-subscriptions.php', [ 'current_page' => 1 ] );
		return ob_get_clean();
	}

	/**
	 * A pass that ended after the subscription's failed payment does not hide the
	 * subscription's Subscribe again card.
	 */
	public function test_lead_card_shows_when_a_pass_ended_after_the_failed_payment() {
		$this->make_failed_payment_subscription( '-100 days' );
		$this->buy( self::MONTH_PASS, '-45 days' );

		$output = $this->render_page();

		$this->assertSame( 1, substr_count( $output, 'newspack-my-account__subscription-card"' ) );
		$this->assertStringContainsString( 'Subscribe again', $output );
		$this->assertSame( 1, substr_count( $output, 'woocommerce-orders-table__row ' ), 'Only the pass stays in the table.' );
	}

	/**
	 * An older ended pass does not block the lead card either.
	 */
	public function test_lead_card_shows_with_an_older_ended_pass() {
		$this->make_failed_payment_subscription( '-10 days' );
		$this->buy( self::MONTH_PASS, '-200 days' );

		$this->assertStringContainsString( 'Subscribe again', $this->render_page() );
	}

	/**
	 * No lead card while an active pass is listed.
	 */
	public function test_lead_card_hides_while_a_pass_is_active() {
		$this->make_failed_payment_subscription( '-10 days' );
		$this->buy( self::MONTH_PASS, '-5 days' );

		$this->assertStringNotContainsString( 'Subscribe again', $this->render_page() );
	}

	/**
	 * A purchase sharing its order with another item shows what the reader paid for its
	 * line: after discounts, less refunds, with tax only when prices are shown with tax.
	 */
	public function test_formatted_total_of_a_line_is_what_the_reader_paid() {
		$order = wc_create_order(
			[
				'customer_id'    => $this->reader_id,
				'status'         => 'completed',
				'total'          => 20,
				'currency'       => 'USD',
				'date_created'   => gmdate( 'Y-m-d H:i:s', strtotime( '-5 days' ) ),
				'refunded_items' => [ 71 => 3 ],
				'items'          => [
					new WC_Order_Item_Product(
						[
							'id'         => 70,
							'product_id' => 9399,
							'name'       => 'Tote bag',
							'subtotal'   => 10,
							'total'      => 10,
						]
					),
					new WC_Order_Item_Product(
						[
							'id'         => 71,
							'product_id' => self::MONTH_PASS,
							'name'       => 'Pass',
							'subtotal'   => 10,
							'total'      => 8,
							'taxes'      => [
								'total'    => [ 1 => 1 ],
								'subtotal' => [ 1 => 1 ],
							],
						]
					),
				],
			]
		);
		$entry = My_Account_One_Time_Access::get_entries( $this->reader_id )[0];
		$this->assertSame( $order->get_id(), $entry['order']->get_id() );

		update_option( 'woocommerce_tax_display_cart', 'excl' );
		$this->assertStringContainsString( '5.00', My_Account_One_Time_Access::get_formatted_total( $entry ) );

		update_option( 'woocommerce_tax_display_cart', 'incl' );
		$this->assertStringContainsString( '6.00', My_Account_One_Time_Access::get_formatted_total( $entry ) );
	}

	/**
	 * A reader's order IDs are read once and held per reader, and an order change for
	 * that customer drops them.
	 */
	public function test_order_ids_are_cached_per_reader_until_their_order_changes() {
		$other_reader = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$this->buy( self::MONTH_PASS, '-45 days' );
		$this->buy( self::MONTH_PASS, '-5 days', $other_reader );
		$this->assertCount( 1, My_Account_One_Time_Access::get_entries( $this->reader_id ) );
		$this->assertCount( 1, My_Account_One_Time_Access::get_entries( $other_reader ) );

		$new = $this->buy( self::MONTH_PASS, '-1 days' );
		My_Account_One_Time_Access::reset_cache();
		$this->assertCount( 1, My_Account_One_Time_Access::get_entries( $this->reader_id ), 'The cached order IDs are served.' );

		do_action( 'woocommerce_update_order', $new->get_id(), $new );
		$this->assertCount( 2, My_Account_One_Time_Access::get_entries( $this->reader_id ) );
		$this->assertCount( 1, My_Account_One_Time_Access::get_entries( $other_reader ), 'Another reader is untouched.' );
	}

	/**
	 * A yes or no answer reads one order rather than the history.
	 */
	public function test_existence_check_stops_at_the_first_match() {
		$this->assertFalse( My_Account_One_Time_Access::user_has_entries( $this->reader_id ) );
		$order = $this->buy( self::MONTH_PASS, '-45 days' );
		do_action( 'woocommerce_new_order', $order->get_id(), $order );
		My_Account_One_Time_Access::reset_cache();

		$this->assertTrue( My_Account_One_Time_Access::user_has_entries( $this->reader_id ) );
		$this->assertFalse( wp_cache_get( 'user_' . $this->reader_id, My_Account_One_Time_Access::CACHE_GROUP ), 'A partial read is not cached.' );
	}

	/**
	 * A reader with no matching purchase is a complete answer, cached until an order changes.
	 */
	public function test_an_empty_existence_answer_is_cached_until_an_order_changes() {
		$this->assertFalse( My_Account_One_Time_Access::user_has_entries( $this->reader_id ) );
		$cached = wp_cache_get( 'user_' . $this->reader_id, My_Account_One_Time_Access::CACHE_GROUP );
		$this->assertIsArray( $cached );
		$this->assertSame( [], $cached['ids'] );

		$new = $this->buy( self::MONTH_PASS, '-1 days' );
		My_Account_One_Time_Access::reset_cache();
		$this->assertFalse( My_Account_One_Time_Access::user_has_entries( $this->reader_id ), 'The cached empty answer is served.' );

		do_action( 'woocommerce_new_order', $new->get_id(), $new );
		$this->assertFalse( wp_cache_get( 'user_' . $this->reader_id, My_Account_One_Time_Access::CACHE_GROUP ) );
		$this->assertTrue( My_Account_One_Time_Access::user_has_entries( $this->reader_id ) );
	}

	/**
	 * With the order IDs cached, a yes or no answer reads the first batch only.
	 */
	public function test_warm_cache_existence_check_stops_at_the_first_match() {
		for ( $i = 1; $i <= 8; $i++ ) {
			$this->buy( self::MONTH_PASS, '-' . $i . ' days' );
		}
		$this->assertCount( 8, My_Account_One_Time_Access::get_entries( $this->reader_id ) );
		My_Account_One_Time_Access::reset_cache();

		WC_Order_Factory::$requested = [];
		$this->assertTrue( My_Account_One_Time_Access::user_has_entries( $this->reader_id ) );
		$this->assertCount( My_Account_One_Time_Access::BATCH_SIZE, WC_Order_Factory::$requested );
	}

	/**
	 * A cached ID whose order was deleted makes the batch read throw; the read falls back to
	 * one order at a time and keeps the others, in order.
	 */
	public function test_a_deleted_cached_order_does_not_break_the_read() {
		$first  = $this->buy( self::MONTH_PASS, '-5 days' );
		$second = $this->buy( self::MONTH_PASS, '-3 days' );
		wp_cache_set(
			'user_' . $this->reader_id,
			[
				'hash' => md5( wp_json_encode( [ self::MONTH_PASS, self::LIFETIME_PASS, self::CALENDAR_PASS ] ) ),
				'ids'  => [ $second->get_id(), 999999, $first->get_id() ],
			],
			My_Account_One_Time_Access::CACHE_GROUP
		);

		WC_Order_Factory::$throw_on_missing = true;
		try {
			$entries = My_Account_One_Time_Access::get_entries( $this->reader_id );
		} finally {
			WC_Order_Factory::$throw_on_missing = false;
		}
		$this->assertCount( 2, $entries );
	}

	/**
	 * Cache a reader's empty answer.
	 */
	private function cache_empty_answer(): void {
		$this->assertFalse( My_Account_One_Time_Access::user_has_entries( $this->reader_id ) );
		$this->assertIsArray( wp_cache_get( 'user_' . $this->reader_id, My_Account_One_Time_Access::CACHE_GROUP ) );
		My_Account_One_Time_Access::reset_cache();
	}

	/**
	 * A status change flushes the customer of the order the hook passes as its fourth argument.
	 */
	public function test_status_change_flushes_the_customer_of_the_order() {
		$this->cache_empty_answer();
		$order = $this->buy( self::MONTH_PASS, '-1 days' );
		do_action( 'woocommerce_order_status_changed', $order->get_id(), 'pending', 'completed', $order );
		$this->assertFalse( wp_cache_get( 'user_' . $this->reader_id, My_Account_One_Time_Access::CACHE_GROUP ) );
	}

	/**
	 * A hook that passes only an ID resolves the order to find its customer.
	 */
	public function test_trash_order_flushes_from_the_id_alone() {
		$this->cache_empty_answer();
		$order = $this->buy( self::MONTH_PASS, '-1 days' );
		do_action( 'woocommerce_trash_order', $order->get_id() );
		$this->assertFalse( wp_cache_get( 'user_' . $this->reader_id, My_Account_One_Time_Access::CACHE_GROUP ) );
	}

	/**
	 * A guest order has no reader, so no reader's cache is dropped.
	 */
	public function test_guest_order_flushes_nobody() {
		$this->cache_empty_answer();
		$order = $this->buy( self::MONTH_PASS, '-1 days' );
		$order->set_customer_id( 0 );
		do_action( 'woocommerce_update_order', $order->get_id(), $order );
		$this->assertIsArray( wp_cache_get( 'user_' . $this->reader_id, My_Account_One_Time_Access::CACHE_GROUP ) );
	}

	/**
	 * An ID that resolves to a refund, not an order, leaves the cached IDs in place.
	 */
	public function test_refund_id_flushes_nobody() {
		$this->cache_empty_answer();
		$order  = $this->buy( self::MONTH_PASS, '-1 days' );
		$refund = new WC_Order_Refund( [ 'parent_id' => $order->get_id() ] );
		do_action( 'woocommerce_trash_order', $refund->get_id() );
		$this->assertIsArray( wp_cache_get( 'user_' . $this->reader_id, My_Account_One_Time_Access::CACHE_GROUP ) );
	}

	/**
	 * Restoring an order post from the legacy orders screen flushes its customer; other posts do not.
	 */
	public function test_untrashed_order_post_flushes_the_customer() {
		$this->cache_empty_answer();
		$order = $this->buy( self::MONTH_PASS, '-1 days' );
		$post  = $this->factory->post->create( [ 'post_type' => 'post' ] );
		do_action( 'untrashed_post', $post, 'publish' );
		$this->assertIsArray( wp_cache_get( 'user_' . $this->reader_id, My_Account_One_Time_Access::CACHE_GROUP ), 'A non-order post is ignored.' );

		$order_post       = $this->factory->post->create( [ 'post_type' => 'shop_order' ] );
		$order->data['id'] = $order_post;
		do_action( 'untrashed_post', $order_post, 'wc-completed' );
		$this->assertFalse( wp_cache_get( 'user_' . $this->reader_id, My_Account_One_Time_Access::CACHE_GROUP ) );
	}
}
