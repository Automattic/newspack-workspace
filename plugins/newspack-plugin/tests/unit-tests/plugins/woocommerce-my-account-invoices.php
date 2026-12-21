<?php
/**
 * Tests for printable invoices and billing history statements in My Account.
 *
 * @package Newspack\Tests
 */

use Newspack\Gift_Subscriptions;
use Newspack\My_Account_Donations;
use Newspack\My_Account_Invoices;
use Newspack\My_Account_UI_V1;
use Newspack\Reader_Activation;
use Newspack\WooCommerce_Products;

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Test file mixes WooCommerce stubs with the test class.

require_once __DIR__ . '/../../mocks/wc-mocks.php';
require_once __DIR__ . '/../../mocks/wc-account-menu-items.php';
require_once __DIR__ . '/../../mocks/wc-my-account.php';

if ( ! function_exists( 'is_account_page' ) ) {
	/**
	 * Stub for WooCommerce is_account_page().
	 *
	 * @return bool
	 */
	function is_account_page() {
		return $GLOBALS['newspack_test_is_account_page'] ?? false;
	}
}

if ( ! function_exists( 'wc_get_order_types' ) ) {
	/**
	 * Stub for WooCommerce wc_get_order_types().
	 *
	 * @return string[]
	 */
	function wc_get_order_types() {
		return [ 'shop_order', 'shop_order_refund' ];
	}
}

if ( ! function_exists( 'wc_get_order_status_name' ) ) {
	/**
	 * Stub for WooCommerce wc_get_order_status_name().
	 *
	 * @param string $status Status, without the `wc-` prefix.
	 * @return string
	 */
	function wc_get_order_status_name( $status ) {
		$name = ucfirst( str_replace( 'wc-', '', $status ) );
		return 'Cancelled' === $name ? _x( 'Cancelled', 'Order status', 'woocommerce' ) : $name;
	}
}

if ( ! function_exists( 'wc_format_datetime' ) ) {
	/**
	 * Stub for WooCommerce wc_format_datetime().
	 *
	 * @param WC_DateTime $date Date.
	 * @return string
	 */
	function wc_format_datetime( $date ) {
		return $date->date( 'F j, Y' );
	}
}

/**
 * Invoices and statements: who may see an invoice, what a statement counts, how
 * the documents are titled and laid out, and the publisher's footer.
 *
 * Runs in separate processes so the WooCommerce stubs stay out of other suites.
 *
 * @group My_Account_Invoices
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Newspack_Test_My_Account_Invoices extends WP_UnitTestCase {
	/**
	 * Reader whose orders are under test.
	 *
	 * @var int
	 */
	private $reader_id;

	/**
	 * Another reader.
	 *
	 * @var int
	 */
	private $other_reader_id;

	/**
	 * One-time donation product.
	 *
	 * @var int
	 */
	private $once_product_id;

	/**
	 * Monthly donation product.
	 *
	 * @var int
	 */
	private $monthly_product_id;

	/**
	 * Product that isn't a donation.
	 *
	 * @var int
	 */
	private $other_product_id;

	/**
	 * Global state tests change, as it was before the test.
	 *
	 * @var array
	 */
	private $saved_globals = [];

	/**
	 * Set up readers and products, and grant view_order to an order's owner as WooCommerce does.
	 */
	public function set_up() {
		parent::set_up();
		global $wp_rewrite, $_wp_theme_features, $orders_database, $subscriptions_database, $products_database;
		$this->saved_globals = [
			'endpoints'        => $wp_rewrite->endpoints,
			'title_tag'        => $_wp_theme_features['title-tag'] ?? null,
			'ext_object_cache' => wp_using_ext_object_cache(),
		];
		$orders_database        = [];
		$subscriptions_database = [];
		$products_database      = [];

		$this->reader_id       = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$this->other_reader_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );

		$this->once_product_id    = self::factory()->post->create( [ 'post_type' => 'product' ] );
		$this->monthly_product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
		$this->other_product_id   = self::factory()->post->create( [ 'post_type' => 'product' ] );
		update_post_meta( $this->once_product_id, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		update_post_meta( $this->monthly_product_id, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );

		add_filter(
			'map_meta_cap',
			function( $caps, $cap, $user_id, $args ) {
				if ( 'view_order' !== $cap ) {
					return $caps;
				}
				$order = wc_get_order( (int) ( $args[0] ?? 0 ) );
				return $order && method_exists( $order, 'get_customer_id' ) && (int) $order->get_customer_id() === (int) $user_id ? [ 'read' ] : [ 'manage_woocommerce' ];
			},
			10,
			4
		);
	}

	/**
	 * Put back every global, flag and loaded value the tests change.
	 */
	public function tear_down() {
		global $wp, $wp_rewrite, $_wp_theme_features, $orders_database, $subscriptions_database, $products_database;
		unset( $GLOBALS['newspack_test_is_account_page'], $GLOBALS['wc_mocks_get_orders_calls'] );
		$wp->query_vars        = [];
		$_GET                  = [];
		$wp_rewrite->endpoints = $this->saved_globals['endpoints'];
		if ( null === $this->saved_globals['title_tag'] ) {
			unset( $_wp_theme_features['title-tag'] );
		} else {
			$_wp_theme_features['title-tag'] = $this->saved_globals['title_tag']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores what a test changed.
		}
		wp_using_ext_object_cache( $this->saved_globals['ext_object_cache'] );
		$orders_database        = [];
		$subscriptions_database = [];
		$products_database      = [];
		$defaults               = ( new ReflectionClass( My_Account_Invoices::class ) )->getDefaultProperties();
		foreach ( [ 'billing_history_printed', 'document_title', 'statement_orders', 'frequency_labels', 'statement_amounts', 'pending_readers', 'opens_invoice' ] as $property ) {
			$reflection = new ReflectionProperty( My_Account_Invoices::class, $property );
			$reflection->setAccessible( true );
			$reflection->setValue( null, $defaults[ $property ] );
		}
		parent::tear_down();
	}

	/**
	 * Create an order.
	 *
	 * @param array $data Order data: customer, product, total, status, date and more.
	 * @return WC_Order
	 */
	private function create_order( array $data ): WC_Order {
		$data = array_merge(
			[
				'customer_id' => $this->reader_id,
				'product_id'  => $this->once_product_id,
				'total'       => 10,
				'status'      => 'completed',
				'date'        => '2025-06-01 12:00:00',
				'currency'    => 'USD',
			],
			$data
		);
		return new WC_Order(
			[
				'customer_id'         => $data['customer_id'],
				'status'              => $data['status'],
				'total'               => $data['total'],
				'currency'            => $data['currency'],
				'date_paid'           => array_key_exists( 'date_paid', $data ) ? $data['date_paid'] : $data['date'],
				'date_created'        => $data['date'],
				'total_refunded'      => $data['total_refunded'] ?? 0,
				'total_tax'           => $data['total_tax'] ?? 0,
				'refunded_items'      => $data['refunded_items'] ?? [],
				'refunded_item_taxes' => $data['refunded_item_taxes'] ?? [],
				'meta'                => $data['meta'] ?? [],
				'items'               => $data['items'] ?? [ new WC_Order_Item_Product( [ 'product_id' => $data['product_id'] ] ) ],
			]
		);
	}

	/**
	 * The IDs of orders.
	 *
	 * @param WC_Order[] $orders Orders.
	 * @return int[]
	 */
	private static function ids( array $orders ): array {
		return array_map(
			function( $order ) {
				return $order->get_id();
			},
			$orders
		);
	}

	/**
	 * A reader can see an invoice for their own order.
	 */
	public function test_owner_can_view_invoice() {
		$order = $this->create_order( [] );
		wp_set_current_user( $this->reader_id );
		$this->assertSame( $order, My_Account_Invoices::get_viewable_order( $order->get_id() ) );
	}

	/**
	 * Another reader's order is refused.
	 */
	public function test_other_readers_order_is_refused() {
		$order = $this->create_order( [] );
		wp_set_current_user( $this->other_reader_id );
		$this->assertNull( My_Account_Invoices::get_viewable_order( $order->get_id() ) );
	}

	/**
	 * Holding view_order for someone else's order, as group members and shop managers can, isn't enough.
	 */
	public function test_view_order_capability_alone_is_refused() {
		$order = $this->create_order( [] );
		$manager = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_userdata( $manager )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $manager );
		$this->assertTrue( current_user_can( 'view_order', $order->get_id() ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's meta capability.
		$this->assertNull( My_Account_Invoices::get_viewable_order( $order->get_id() ) );
	}

	/**
	 * Only paid orders have an invoice: unpaid statuses are refused like someone else's order.
	 */
	public function test_unpaid_orders_have_no_invoice() {
		wp_set_current_user( $this->reader_id );
		$processing = $this->create_order( [ 'status' => 'processing' ] );
		$this->assertSame( $processing, My_Account_Invoices::get_viewable_order( $processing->get_id() ) );

		foreach ( [ 'pending', 'failed', 'on-hold', 'cancelled', 'checkout-draft', 'trash' ] as $status ) {
			$order = $this->create_order(
				[
					'status'    => $status,
					'date_paid' => '',
				]
			);
			$this->assertNull( My_Account_Invoices::get_viewable_order( $order->get_id() ), $status );
			$this->assertSame( [], My_Account_Invoices::add_invoice_action( [], $order ), $status );
		}
	}

	/**
	 * An order refunded after it was paid keeps its invoice; a refunded order that was never paid has none.
	 */
	public function test_refunded_order_keeps_its_invoice_once_paid() {
		wp_set_current_user( $this->reader_id );
		$paid_then_refunded = $this->create_order(
			[
				'status'         => 'refunded',
				'total_refunded' => 10,
			]
		);
		$this->assertSame( $paid_then_refunded, My_Account_Invoices::get_viewable_order( $paid_then_refunded->get_id() ) );

		$never_paid = $this->create_order(
			[
				'status'    => 'refunded',
				'date_paid' => '',
			]
		);
		$this->assertNull( My_Account_Invoices::get_viewable_order( $never_paid->get_id() ) );
	}

	/**
	 * Signed-out visitors, missing orders and subscriptions are refused.
	 */
	public function test_signed_out_missing_and_subscription_are_refused() {
		$order = $this->create_order( [] );
		wp_set_current_user( 0 );
		$this->assertNull( My_Account_Invoices::get_viewable_order( $order->get_id() ) );

		wp_set_current_user( $this->reader_id );
		$this->assertNull( My_Account_Invoices::get_viewable_order( 999999 ) );

		$subscription = wcs_create_subscription(
			[
				'id'          => 5000,
				'customer_id' => $this->reader_id,
				'status'      => 'active',
			]
		);
		$this->assertNull( My_Account_Invoices::get_viewable_order( $subscription->get_id() ) );
	}

	/**
	 * A statement lists paid donations only, after partial refunds, newest first.
	 */
	public function test_statement_counts_paid_donations_only() {
		$one_off  = $this->create_order(
			[
				'total' => 25,
				'date'  => '2025-03-01 12:00:00',
			]
		);
		$parent   = $this->create_order(
			[
				'product_id' => $this->monthly_product_id,
				'date'       => '2025-04-01 12:00:00',
			]
		);
		$renewal  = $this->create_order(
			[
				'product_id' => $this->monthly_product_id,
				'status'     => 'processing',
				'date'       => '2025-05-01 12:00:00',
			]
		);
		$partial  = $this->create_order(
			[
				'total'          => 40,
				'total_refunded' => 15,
				'date'           => '2025-06-01 12:00:00',
			]
		);
		$this->create_order(
			[
				'total'          => 30,
				'total_refunded' => 30,
				'status'         => 'refunded',
				'date'           => '2025-07-01 12:00:00',
			]
		);
		$this->create_order(
			[
				'product_id' => $this->monthly_product_id,
				'status'     => 'failed',
				'date'       => '2025-08-01 12:00:00',
			]
		);
		$this->create_order(
			[
				'status' => 'pending',
				'date'   => '2025-09-01 12:00:00',
			]
		);
		$this->create_order(
			[
				'status' => 'cancelled',
				'date'   => '2025-09-02 12:00:00',
			]
		);
		$this->create_order(
			[
				'product_id' => $this->other_product_id,
				'total'      => 8,
				'date'       => '2025-10-01 12:00:00',
			]
		);
		$this->create_order(
			[
				'customer_id' => $this->other_reader_id,
				'total'       => 100,
				'date'        => '2025-11-01 12:00:00',
			]
		);

		$orders = My_Account_Invoices::get_statement_orders( $this->reader_id, '2025' );
		$this->assertSame( [ $partial->get_id(), $renewal->get_id(), $parent->get_id(), $one_off->get_id() ], self::ids( $orders ) );
		$this->assertSame( [ 'USD' => 70.0 ], My_Account_Invoices::get_totals( $orders ) );
	}

	/**
	 * An order line.
	 *
	 * @param int    $id         Item ID.
	 * @param int    $product_id Product ID.
	 * @param float  $total      Total before tax.
	 * @param float  $tax        Tax on the item.
	 * @param string $type       Item type: `line_item`, `shipping` or `fee`.
	 * @return WC_Order_Item_Product
	 */
	private static function item( int $id, int $product_id, float $total, float $tax = 0, string $type = 'line_item' ): WC_Order_Item_Product {
		return new WC_Order_Item_Product(
			[
				'id'         => $id,
				'type'       => $type,
				'product_id' => $product_id,
				'total'      => $total,
				'taxes'      => [
					'total'    => $tax ? [ 1 => $tax ] : [],
					'subtotal' => $tax ? [ 1 => $tax ] : [],
				],
			]
		);
	}

	/**
	 * In a cart holding a donation and another product, the statement counts the
	 * donation and its own tax, after refunds on the donation alone, never the other
	 * product, its tax or shipping. A refund on the other product leaves the donation whole.
	 */
	public function test_statement_counts_only_the_donation_on_mixed_orders() {
		$mixed           = $this->create_order(
			[
				'total' => 55,
				'date'  => '2025-03-01 12:00:00',
				'items' => [ self::item( 101, $this->other_product_id, 25, 3 ), self::item( 102, $this->once_product_id, 20, 2 ) ],
			]
		);
		$donation_refund = $this->create_order(
			[
				'total'          => 70,
				'total_refunded' => 10,
				'refunded_items' => [ 202 => 10 ],
				'date'           => '2025-04-01 12:00:00',
				'items'          => [ self::item( 201, $this->other_product_id, 25 ), self::item( 202, $this->once_product_id, 40 ) ],
			]
		);
		$product_refund  = $this->create_order(
			[
				'total'          => 65,
				'total_refunded' => 25,
				'refunded_items' => [ 301 => 25 ],
				'date'           => '2025-05-01 12:00:00',
				'items'          => [ self::item( 301, $this->other_product_id, 25 ), self::item( 302, $this->once_product_id, 40 ) ],
			]
		);

		$orders = My_Account_Invoices::get_statement_orders( $this->reader_id, '2025' );
		$this->assertSame( [ $product_refund->get_id(), $donation_refund->get_id(), $mixed->get_id() ], self::ids( $orders ) );
		$this->assertSame( [ 'USD' => 92.0 ], My_Account_Invoices::get_totals( $orders ) );
		$this->assertSame( [ 2025 => [ 'USD' => 92.0 ] ], My_Account_Invoices::get_statement_periods( $this->reader_id )['years'] );
		$this->assertSame( 22.0, My_Account_Invoices::get_statement_amount( $mixed ) );
		$this->assertSame( 30.0, My_Account_Invoices::get_statement_amount( $donation_refund ) );
		$this->assertSame( 40.0, My_Account_Invoices::get_statement_amount( $product_refund ) );

		wp_set_current_user( $this->reader_id );
		$statement = preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( My_Account_Invoices::render_statement( $this->reader_id, '2025' ) ) ) );
		$this->assertStringContainsString( 'Total donated: $92.00', $statement );
		$this->assertStringContainsString( '$30.00 $10.00 refunded', $statement );
		$this->assertStringNotContainsString( '$25.00 refunded', $statement );
	}

	/**
	 * A refund of the tax on a mixed order's donation line comes off the donation.
	 */
	public function test_tax_refunded_on_a_mixed_orders_donation_line_comes_off_the_donation() {
		$order = $this->create_order(
			[
				'total'               => 49,
				'total_refunded'      => 2,
				'refunded_item_taxes' => [ 502 => [ 1 => 2 ] ],
				'items'               => [ self::item( 501, $this->other_product_id, 25 ), self::item( 502, $this->once_product_id, 20, 4 ) ],
			]
		);
		$this->assertSame(
			[
				'amount'   => 22.0,
				'refunded' => 2.0,
			],
			My_Account_Invoices::get_statement_amounts( $order )
		);
	}

	/**
	 * A refund of an amount rather than of lines, on a mixed order, comes off the
	 * donation first and never past it, and the row's refund is what was paid less
	 * what the statement counts.
	 *
	 * @dataProvider amount_only_refunds
	 *
	 * @param float $refund   The amount refunded.
	 * @param float $amount   What the statement counts.
	 * @param float $refunded What the row shows as refunded.
	 */
	public function test_amount_only_refund_on_a_mixed_order_comes_off_the_donation( float $refund, float $amount, float $refunded ) {
		$order = $this->create_order(
			[
				'total'          => 70,
				'total_refunded' => $refund,
				'items'          => [ self::item( 601, $this->once_product_id, 50 ), self::item( 602, $this->other_product_id, 20 ) ],
			]
		);
		$this->assertSame(
			[
				'amount'   => $amount,
				'refunded' => $refunded,
			],
			My_Account_Invoices::get_statement_amounts( $order )
		);
	}

	/**
	 * Cases for test_amount_only_refund_on_a_mixed_order_comes_off_the_donation().
	 *
	 * @return array
	 */
	public function amount_only_refunds(): array {
		return [
			'part of the donation' => [ 15.0, 35.0, 15.0 ],
			'all of the donation'  => [ 50.0, 0.0, 50.0 ],
			'more than donated'    => [ 60.0, 0.0, 50.0 ],
		];
	}

	/**
	 * A gift card that leaves a mixed order taking less than its donation lowers what
	 * the statement counts, without showing as a refund.
	 */
	public function test_gift_card_on_a_mixed_order_is_not_a_refund() {
		$order = $this->create_order(
			[
				'total' => 30,
				'items' => [ self::item( 901, $this->once_product_id, 50 ), self::item( 902, $this->other_product_id, 20 ), self::item( 903, 0, -40, 0, 'fee' ) ],
			]
		);
		$this->assertSame(
			[
				'amount'   => 30.0,
				'refunded' => 0.0,
			],
			My_Account_Invoices::get_statement_amounts( $order )
		);
	}

	/**
	 * A refund of a mixed order's shipping, and of the tax on it, leaves the donation
	 * whole, since it is a refund of a line other than the donation.
	 */
	public function test_refunded_shipping_on_a_mixed_order_leaves_the_donation_whole() {
		$order = $this->create_order(
			[
				'total'               => 81,
				'total_refunded'      => 11,
				'refunded_items'      => [ 1003 => 10 ],
				'refunded_item_taxes' => [ 1003 => [ 1 => 1 ] ],
				'items'               => [ self::item( 1001, $this->once_product_id, 50 ), self::item( 1002, $this->other_product_id, 20 ), self::item( 1003, 0, 10, 1, 'shipping' ) ],
			]
		);
		$this->assertSame(
			[
				'amount'   => 50.0,
				'refunded' => 0.0,
			],
			My_Account_Invoices::get_statement_amounts( $order )
		);
	}

	/**
	 * An order the statement filter adds without a donation in it counts in full.
	 */
	public function test_filtered_in_order_without_a_donation_counts_in_full() {
		$membership = $this->create_order(
			[
				'total' => 8,
				'items' => [ self::item( 401, $this->other_product_id, 8 ) ],
			]
		);
		add_filter( 'newspack_my_account_statement_include_order', '__return_true' );
		$this->assertSame( [ $membership->get_id() ], self::ids( My_Account_Invoices::get_statement_orders( $this->reader_id ) ) );
		$this->assertSame( 8.0, My_Account_Invoices::get_statement_amount( $membership ) );
	}

	/**
	 * Payments fall in the year they were made, either side of midnight on New Year's Eve.
	 */
	public function test_statement_year_boundary() {
		$last_of_2025  = $this->create_order(
			[
				'total' => 10,
				'date'  => '2025-12-31 23:59:59',
			]
		);
		$first_of_2026 = $this->create_order(
			[
				'total' => 20,
				'date'  => '2026-01-01 00:00:00',
			]
		);

		$this->assertSame( [ $last_of_2025->get_id() ], self::ids( My_Account_Invoices::get_statement_orders( $this->reader_id, '2025' ) ) );
		$this->assertSame( [ $first_of_2026->get_id() ], self::ids( My_Account_Invoices::get_statement_orders( $this->reader_id, 2026 ) ) );
		$this->assertSame(
			[
				'all'   => [ 'USD' => 30.0 ],
				'years' => [
					2026 => [ 'USD' => 20.0 ],
					2025 => [ 'USD' => 10.0 ],
				],
			],
			My_Account_Invoices::get_statement_periods( $this->reader_id )
		);
	}

	/**
	 * A payment falls in the year of its local payment time: one made late on New Year's
	 * Eve in New York is in the old year, though it is already January 1 in UTC.
	 */
	public function test_payments_fall_in_the_year_of_their_local_payment_time() {
		$new_years_eve = $this->create_order(
			[
				'total' => 10,
				'date'  => '2025-12-31 22:00:00 America/New_York',
			]
		);
		$new_years_day = $this->create_order(
			[
				'total' => 20,
				'date'  => '2026-01-01 00:30:00 America/New_York',
			]
		);

		$this->assertSame( [ $new_years_eve->get_id() ], self::ids( My_Account_Invoices::get_statement_orders( $this->reader_id, '2025' ) ) );
		$this->assertSame( [ $new_years_day->get_id() ], self::ids( My_Account_Invoices::get_statement_orders( $this->reader_id, '2026' ) ) );
		$this->assertSame(
			[
				2026 => [ 'USD' => 20.0 ],
				2025 => [ 'USD' => 10.0 ],
			],
			My_Account_Invoices::get_statement_periods( $this->reader_id )['years']
		);
	}

	/**
	 * Statements name a donation's frequency as the rest of the product does: Yearly
	 * for an annual donation, and One-time without a subscription.
	 */
	public function test_frequency_labels() {
		$order = $this->create_order( [ 'product_id' => $this->monthly_product_id ] );
		$this->assertSame( 'One-time', My_Account_Invoices::get_frequency_label( $order ) );

		$labels = [
			'year'  => 'Yearly',
			'month' => 'Monthly',
		];
		foreach ( $labels as $period => $label ) {
			$subscription = wcs_create_subscription(
				[
					'customer_id'      => $this->reader_id,
					'status'           => 'active',
					'billing_period'   => $period,
					'billing_interval' => 1,
					'products'         => [ $this->once_product_id ],
				]
			);
			$renewal      = $this->create_order( [ 'meta' => [ '_subscription_renewal' => $subscription->get_id() ] ] );
			$this->assertSame( $label, My_Account_Invoices::get_frequency_label( $renewal ) );
		}
	}

	/**
	 * The invoice of a recurring donation's payment goes back to that donation, and a
	 * subscription's payment to its subscription.
	 */
	public function test_back_link_points_to_the_donation_or_subscription() {
		global $products_database;
		foreach ( [ $this->monthly_product_id, $this->other_product_id ] as $product_id ) {
			$products_database[ $product_id ] = new WC_Product( [ 'id' => $product_id ] );
		}
		wp_set_current_user( $this->reader_id );
		$donation = wcs_create_subscription(
			[
				'customer_id'      => $this->reader_id,
				'status'           => 'active',
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'items'            => [ new WC_Order_Item_Product( [ 'product_id' => $this->monthly_product_id ] ) ],
			]
		);
		$renewal  = $this->create_order( [ 'meta' => [ '_subscription_renewal' => $donation->get_id() ] ] );
		$link     = My_Account_Invoices::get_back_link( $renewal );
		$this->assertSame( 'Back to donation', $link['label'] );
		$this->assertSame( $donation->get_view_order_url(), $link['url'] );

		$membership = wcs_create_subscription(
			[
				'customer_id'      => $this->reader_id,
				'status'           => 'active',
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'items'            => [ new WC_Order_Item_Product( [ 'product_id' => $this->other_product_id ] ) ],
			]
		);
		$renewal    = $this->create_order( [ 'meta' => [ '_subscription_renewal' => $membership->get_id() ] ] );
		$link       = My_Account_Invoices::get_back_link( $renewal );
		$this->assertSame( 'Back to subscription', $link['label'] );
		$this->assertSame( $membership->get_view_order_url(), $link['url'] );
	}

	/**
	 * The invoice of a gift's payment reads "Back to gift", and a regular subscription's
	 * keeps "Back to subscription".
	 */
	public function test_back_link_of_a_gift_invoice_reads_back_to_gift() {
		global $products_database;
		$products_database[ $this->other_product_id ] = new WC_Product( [ 'id' => $this->other_product_id ] );
		wp_set_current_user( $this->reader_id );
		$args = [
			'customer_id'      => $this->reader_id,
			'status'           => 'active',
			'billing_period'   => 'month',
			'billing_interval' => 1,
			'items'            => [ new WC_Order_Item_Product( [ 'product_id' => $this->other_product_id ] ) ],
		];

		$gift = wcs_create_subscription( $args );
		$gift->update_meta_data( \Newspack\Gift_Subscriptions::META_GIFT, '1' );
		$gift->save();
		$link = My_Account_Invoices::get_back_link( $this->create_order( [ 'meta' => [ '_subscription_renewal' => $gift->get_id() ] ] ) );
		$this->assertSame( 'Back to gift', $link['label'] );
		$this->assertSame( $gift->get_view_order_url(), $link['url'] );

		$regular = wcs_create_subscription( $args );
		$link    = My_Account_Invoices::get_back_link( $this->create_order( [ 'meta' => [ '_subscription_renewal' => $regular->get_id() ] ] ) );
		$this->assertSame( 'Back to subscription', $link['label'] );
	}

	/**
	 * A subscription that now belongs to another customer, such as a group handed to a
	 * new owner, is never linked, even when the reader may view it: the invoice falls back
	 * to the subscriptions list.
	 */
	public function test_back_link_skips_a_subscription_that_belongs_to_someone_else() {
		wp_set_current_user( $this->reader_id );
		$subscription = wcs_create_subscription(
			[
				'customer_id'      => $this->other_reader_id,
				'status'           => 'active',
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'items'            => [ new WC_Order_Item_Product( [ 'product_id' => $this->other_product_id ] ) ],
			]
		);
		$grant        = function ( $allcaps, $caps, $args ) use ( $subscription ) {
			if ( 'view_order' === ( $args[0] ?? '' ) && (int) ( $args[2] ?? 0 ) === (int) $subscription->get_id() ) {
				foreach ( $caps as $cap ) {
					$allcaps[ $cap ] = true;
				}
			}
			return $allcaps;
		};
		add_filter( 'user_has_cap', $grant, 10, 3 );
		add_filter( 'newspack_test_wc_account_menu_items', [ $this, 'with_account_lists' ] );
		$url_filter = function ( $url, $endpoint ) {
			return $url . '/' . $endpoint . '/';
		};
		add_filter( 'newspack_test_wc_account_url', $url_filter, 10, 2 );

		$this->assertTrue( current_user_can( 'view_order', $subscription->get_id() ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's meta capability.
		$order = $this->create_order( [ 'meta' => [ '_subscription_renewal' => $subscription->get_id() ] ] );
		$link  = My_Account_Invoices::get_back_link( $order );
		$this->assertSame( 'Back to subscriptions', $link['label'] );
		$this->assertSame( 'https://example.com/my-account/subscriptions/', $link['url'] );
		remove_filter( 'user_has_cap', $grant, 10 );
		remove_filter( 'newspack_test_wc_account_url', $url_filter, 10 );
	}

	/**
	 * An order that starts a new subscription links to it, not to the cancelled one it
	 * resubscribes to, though the mock lists the old one first.
	 */
	public function test_back_link_prefers_the_subscription_the_order_starts() {
		wp_set_current_user( $this->reader_id );
		$data  = [
			'customer_id'      => $this->reader_id,
			'billing_period'   => 'month',
			'billing_interval' => 1,
			'items'            => [ new WC_Order_Item_Product( [ 'product_id' => $this->other_product_id ] ) ],
		];
		$old       = wcs_create_subscription( $data + [ 'status' => 'cancelled' ] );
		$order     = $this->create_order( [ 'meta' => [ '_subscription_resubscribe' => $old->get_id() ] ] );
		$new       = wcs_create_subscription(
			$data + [
				'status'    => 'active',
				'parent_id' => $order->get_id(),
			]
		);
		$this->assertSame( (int) $old->get_id(), (int) wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'any' ] )[0]->get_id() );
		$this->assertSame( $new->get_view_order_url(), My_Account_Invoices::get_back_link( $order )['url'] );
	}

	/**
	 * Without a subscription the link goes to the list that holds the order, and to the
	 * My Account dashboard when that list isn't in the menu.
	 */
	public function test_back_link_falls_back_to_the_list_then_the_dashboard() {
		wp_set_current_user( $this->reader_id );
		$donation = $this->create_order( [] );
		$shop     = $this->create_order( [ 'product_id' => $this->other_product_id ] );
		$this->assertSame( 'Back to orders', My_Account_Invoices::get_back_link( $shop )['label'] );
		$link = My_Account_Invoices::get_back_link( $donation );
		$this->assertSame( 'Back to My Account', $link['label'] );
		$this->assertSame( wc_get_page_permalink( 'myaccount' ), $link['url'] );

		add_filter( 'newspack_test_wc_account_menu_items', [ $this, 'with_account_lists' ] );
		$this->assertSame( 'Back to donations', My_Account_Invoices::get_back_link( $donation )['label'] );
	}

	/**
	 * A page's back link resolves from its endpoint: a donation's renewal order goes back to
	 * the donations, a subscription goes back to the subscriptions unless it is the reader's
	 * only one, and a page the reader can't view gets no link.
	 */
	public function test_page_back_link_follows_the_page_and_the_readers_access() {
		global $products_database;
		foreach ( [ $this->monthly_product_id, $this->other_product_id ] as $product_id ) {
			$products_database[ $product_id ] = new WC_Product( [ 'id' => $product_id ] );
		}
		add_filter( 'newspack_test_wc_account_menu_items', [ $this, 'with_account_lists' ] );
		$url_filter = function ( $url, $endpoint ) {
			return $url . '/' . $endpoint . '/';
		};
		add_filter( 'newspack_test_wc_account_url', $url_filter, 10, 2 );
		$subscription_for = function ( int $customer_id, int $product_id ) {
			return wcs_create_subscription(
				[
					'customer_id'      => $customer_id,
					'status'           => 'active',
					'billing_period'   => 'month',
					'billing_interval' => 1,
					'items'            => [ new WC_Order_Item_Product( [ 'product_id' => $product_id ] ) ],
				]
			);
		};
		$donation = $subscription_for( $this->reader_id, $this->monthly_product_id );
		$renewal  = $this->create_order( [ 'meta' => [ '_subscription_renewal' => $donation->get_id() ] ] );
		$only     = $subscription_for( $this->other_reader_id, $this->other_product_id );

		wp_set_current_user( $this->reader_id );
		$renewal_back_link = My_Account_UI_V1::get_page_back_link( 'view-order', $renewal->get_id() );
		wp_set_current_user( $this->other_reader_id );
		$only_subscription  = My_Account_UI_V1::get_page_back_link( 'view-subscription', $only->get_id() );
		$without_view_order = My_Account_UI_V1::get_page_back_link( 'view-order', $renewal->get_id() );
		$second             = $subscription_for( $this->other_reader_id, $this->other_product_id );
		My_Account_Donations::reset_cache();
		$one_of_two = My_Account_UI_V1::get_page_back_link( 'view-subscription', $second->get_id() );
		remove_filter( 'newspack_test_wc_account_url', $url_filter, 10 );

		$this->assertSame(
			[
				'url'   => 'https://example.com/my-account/donations/',
				'label' => 'Back to donations',
			],
			$renewal_back_link
		);
		$this->assertNull( $only_subscription );
		$this->assertNull( $without_view_order );
		$this->assertSame(
			[
				'url'   => 'https://example.com/my-account/subscriptions/',
				'label' => 'Back to subscriptions',
			],
			$one_of_two
		);
	}

	/**
	 * The invoice renders the back link once, pointing where get_back_link() says; the
	 * statement has none.
	 */
	public function test_invoice_renders_the_back_link_and_the_statement_does_not() {
		wp_set_current_user( $this->reader_id );
		$order = $this->create_invoice_order( [] );
		$html  = My_Account_Invoices::render_invoice( $order );
		$this->assertSame( 1, substr_count( $html, 'newspack-billing-document__back' ) );
		$this->assertStringContainsString( 'href="' . esc_url( My_Account_Invoices::get_back_link( $order )['url'] ) . '"', $html );
		$this->assertSame( 0, substr_count( My_Account_Invoices::render_statement( $this->reader_id, '2025' ), 'newspack-billing-document__back' ) );
	}

	/**
	 * Add the donations and subscriptions lists to the mock account menu.
	 *
	 * @param string[] $items Menu items.
	 * @return string[]
	 */
	public function with_account_lists( $items ) {
		return $items + [
			'donations'     => 'Donations',
			'subscriptions' => 'Subscriptions',
		];
	}

	/**
	 * A payment keeps the frequency it was paid at, read from the order's own line item:
	 * a monthly renewal still reads Monthly after the reader switches to yearly, and the
	 * switch order reads Yearly.
	 */
	public function test_frequency_follows_the_order_line_item() {
		$yearly_product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
		update_post_meta( $yearly_product_id, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		$periods = [
			$this->monthly_product_id => 'month',
			$yearly_product_id        => 'year',
		];
		foreach ( $periods as $product_id => $period ) {
			wc_create_mock_product(
				[
					'id'   => $product_id,
					'type' => 'subscription',
					'meta' => [ '_subscription_period' => $period ],
				]
			);
		}
		$subscription = wcs_create_subscription(
			[
				'customer_id'      => $this->reader_id,
				'status'           => 'active',
				'billing_period'   => 'year',
				'billing_interval' => 1,
			]
		);
		$renewal      = $this->create_order(
			[
				'product_id' => $this->monthly_product_id,
				'meta'       => [ '_subscription_renewal' => $subscription->get_id() ],
			]
		);
		$switch       = $this->create_order(
			[
				'product_id' => $yearly_product_id,
				'meta'       => [ '_subscription_switch' => $subscription->get_id() ],
			]
		);
		$this->assertSame( 'Monthly', My_Account_Invoices::get_frequency_label( $renewal ) );
		$this->assertSame( 'Yearly', My_Account_Invoices::get_frequency_label( $switch ) );
	}

	/**
	 * A renewal of a subscription built by hand or migrated, whose line holds a simple
	 * product, takes its frequency from the subscription.
	 */
	public function test_renewal_with_a_simple_product_reads_its_subscription() {
		wc_create_mock_product(
			[
				'id'   => $this->once_product_id,
				'type' => 'simple',
			]
		);
		$subscription = wcs_create_subscription(
			[
				'customer_id'      => $this->reader_id,
				'status'           => 'active',
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'products'         => [ $this->once_product_id ],
			]
		);
		$renewal      = $this->create_order( [ 'meta' => [ '_subscription_renewal' => $subscription->get_id() ] ] );
		$this->assertSame( 'Monthly', My_Account_Invoices::get_frequency_label( $renewal ) );
	}

	/**
	 * A one-time donation bought in the same order as a subscription reads One-time:
	 * the order is that subscription's first payment, but the subscription doesn't hold
	 * the donation's product.
	 */
	public function test_one_time_donation_beside_a_subscription_reads_one_time() {
		wc_create_mock_product(
			[
				'id'   => $this->once_product_id,
				'type' => 'simple',
			]
		);
		$order = $this->create_order(
			[
				'items' => [ self::item( 701, $this->once_product_id, 20 ), self::item( 702, $this->other_product_id, 10 ) ],
			]
		);
		wcs_create_subscription(
			[
				'customer_id'      => $this->reader_id,
				'status'           => 'active',
				'parent_id'        => $order->get_id(),
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'products'         => [ $this->other_product_id ],
			]
		);
		$this->assertSame( 'One-time', My_Account_Invoices::get_frequency_label( $order ) );
	}

	/**
	 * A paid switch order whose product is gone takes its frequency from the subscription it switched.
	 */
	public function test_switch_order_falls_back_to_its_subscription() {
		$subscription = wcs_create_subscription(
			[
				'customer_id'      => $this->reader_id,
				'status'           => 'active',
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'products'         => [ $this->once_product_id ],
			]
		);
		$switch       = $this->create_order( [ 'meta' => [ '_subscription_switch' => $subscription->get_id() ] ] );
		$this->assertSame( 'Monthly', My_Account_Invoices::get_frequency_label( $switch ) );
	}

	/**
	 * An invoice names a donation line as the Donations page does, by how often it recurs,
	 * and a line that is not a donation by its product name.
	 */
	public function test_invoice_names_donations_as_my_account_does() {
		wp_set_current_user( $this->reader_id );
		$yearly_product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
		update_post_meta( $yearly_product_id, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		foreach ( [
			$this->monthly_product_id => 'month',
			$yearly_product_id        => 'year',
		] as $product_id => $period ) {
			wc_create_mock_product(
				[
					'id'   => $product_id,
					'type' => 'subscription',
					'meta' => [ '_subscription_period' => $period ],
				]
			);
		}
		wc_create_mock_product(
			[
				'id'   => $this->once_product_id,
				'type' => 'simple',
			]
		);

		$names = [
			'Monthly donation'  => [ $this->monthly_product_id, 'Donate: Monthly' ],
			'Yearly donation'   => [ $yearly_product_id, 'Donate: Yearly' ],
			'One-time donation' => [ $this->once_product_id, 'Donate: One-Time' ],
		];
		foreach ( $names as $expected => [ $product_id, $item_name ] ) {
			$order = $this->create_invoice_order(
				[],
				[
					'items' => [
						new WC_Order_Item_Product(
							[
								'product_id' => $product_id,
								'name'       => $item_name,
							]
						),
					],
				]
			);
			$html  = My_Account_Invoices::render_invoice( $order );
			$this->assertStringContainsString( $expected, $html );
			$this->assertStringNotContainsString( 'Donate:', $html );
		}

		$order = $this->create_invoice_order(
			[],
			[
				'items' => [
					new WC_Order_Item_Product(
						[
							'product_id' => $this->other_product_id,
							'name'       => 'Print edition',
						]
					),
				],
			]
		);
		$this->assertStringContainsString( 'Print edition', My_Account_Invoices::render_invoice( $order ) );
	}

	/**
	 * A donation that renews at an interval other than one period reads as recurring, and a
	 * donation whose subscription holds a simple product is named from that subscription.
	 */
	public function test_invoice_names_other_donation_schedules() {
		wc_create_mock_product(
			[
				'id'   => $this->monthly_product_id,
				'type' => 'subscription',
				'meta' => [
					'_subscription_period'          => 'month',
					'_subscription_period_interval' => 3,
				],
			]
		);
		$item = new WC_Order_Item_Product(
			[
				'product_id' => $this->monthly_product_id,
				'name'       => 'Donate: Quarterly',
			]
		);
		$this->assertSame( 'Recurring donation', My_Account_Invoices::get_item_name( $this->create_order( [ 'items' => [ $item ] ] ), $item ) );

		wc_create_mock_product(
			[
				'id'   => $this->once_product_id,
				'type' => 'simple',
			]
		);
		$subscription = wcs_create_subscription(
			[
				'customer_id'      => $this->reader_id,
				'status'           => 'active',
				'billing_period'   => 'week',
				'billing_interval' => 1,
				'products'         => [ $this->once_product_id ],
			]
		);
		$renewal      = $this->create_order( [ 'meta' => [ '_subscription_renewal' => $subscription->get_id() ] ] );
		$item         = new WC_Order_Item_Product(
			[
				'product_id' => $this->once_product_id,
				'name'       => 'Donate',
			]
		);
		$this->assertSame( 'Weekly donation', My_Account_Invoices::get_item_name( $renewal, $item ) );
	}

	/**
	 * Amounts in different currencies are totalled apart, the store's currency first.
	 */
	public function test_statement_totals_by_currency() {
		$this->create_order(
			[
				'total'    => 20,
				'currency' => 'EUR',
				'date'     => '2026-02-01 12:00:00',
			]
		);
		$this->create_order(
			[
				'total' => 10,
				'date'  => '2026-01-01 12:00:00',
			]
		);
		$this->create_order(
			[
				'product_id' => $this->monthly_product_id,
				'total'      => 5.5,
				'date'       => '2026-03-01 12:00:00',
			]
		);

		$this->assertSame(
			[
				'USD' => 15.5,
				'EUR' => 20.0,
			],
			My_Account_Invoices::get_totals( My_Account_Invoices::get_statement_orders( $this->reader_id ) )
		);
	}

	/**
	 * Forget the orders and amounts loaded on this request, as a new request would.
	 */
	private static function start_new_request(): void {
		foreach ( [ 'statement_orders', 'statement_amounts' ] as $property ) {
			$reflection = new ReflectionProperty( My_Account_Invoices::class, $property );
			$reflection->setAccessible( true );
			$reflection->setValue( null, [] );
		}
		$GLOBALS['wc_mocks_get_orders_calls'] = 0;
	}

	/**
	 * Later views of the Donations tab read a reader's statement periods from the object
	 * cache without loading any order, until one of the reader's orders changes.
	 *
	 * @dataProvider order_change_hooks
	 *
	 * @param string $hook The hook WooCommerce fires.
	 * @param array  $args Its arguments, with `order` and `order_id` standing for the changed order.
	 */
	public function test_statement_periods_are_cached_until_an_order_changes( string $hook, array $args ) {
		My_Account_Invoices::register_hooks();
		$this->create_order( [ 'total' => 10 ] );
		$this->assertSame( [ 'USD' => 10.0 ], My_Account_Invoices::get_statement_periods( $this->reader_id )['all'] );

		$changed = $this->create_order( [ 'total' => 5 ] );
		self::start_new_request();
		$this->assertSame( [ 'USD' => 10.0 ], My_Account_Invoices::get_statement_periods( $this->reader_id )['all'] );
		$this->assertSame( 0, $GLOBALS['wc_mocks_get_orders_calls'] );

		self::fire_order_hook( $hook, $args, $changed );
		self::start_new_request();
		$this->assertSame( [ 'USD' => 15.0 ], My_Account_Invoices::get_statement_periods( $this->reader_id )['all'] );
		$this->assertSame( 1, $GLOBALS['wc_mocks_get_orders_calls'] );
	}

	/**
	 * Fire a hook about an order.
	 *
	 * @param string   $hook  The hook.
	 * @param array    $args  Its arguments, with `order`, `order_id` and `post` standing for the order and its post.
	 * @param WC_Order $order The order.
	 */
	private static function fire_order_hook( string $hook, array $args, WC_Order $order ): void {
		$placeholders = [
			'order'    => $order,
			'order_id' => $order->get_id(),
			'post'     => get_post( $order->get_id() ),
		];
		do_action(
			$hook,
			...array_map(
				function( $arg ) use ( $placeholders ) {
					return is_string( $arg ) && isset( $placeholders[ $arg ] ) ? $placeholders[ $arg ] : $arg;
				},
				$args
			)
		);
	}

	/**
	 * Cases for test_statement_periods_are_cached_until_an_order_changes().
	 *
	 * @return array
	 */
	public function order_change_hooks(): array {
		return [
			'status change'   => [ 'woocommerce_order_status_changed', [ 'order_id', 'pending', 'completed', 'order' ] ],
			'refund'          => [ 'woocommerce_order_refunded', [ 'order_id', 9001 ] ],
			'refund deletion' => [ 'woocommerce_refund_deleted', [ 9001, 'order_id' ] ],
			'new order'       => [ 'woocommerce_new_order', [ 'order_id', 'order' ] ],
			'order save'      => [ 'woocommerce_update_order', [ 'order_id', 'order' ] ],
			'trash'           => [ 'woocommerce_trash_order', [ 'order_id' ] ],
			'untrash'         => [ 'woocommerce_untrash_order', [ 'order_id', 'completed' ] ],
			'before delete'   => [ 'woocommerce_before_delete_order', [ 'order_id', 'order' ] ],
		];
	}

	/**
	 * Moving an order to another reader clears the previous reader's cached periods,
	 * and the new reader's.
	 */
	public function test_reassigned_order_clears_both_readers_periods() {
		My_Account_Invoices::register_hooks();
		$order = $this->create_order( [ 'total' => 10 ] );
		$this->assertSame( [ 'USD' => 10.0 ], My_Account_Invoices::get_statement_periods( $this->reader_id )['all'] );
		$this->assertSame( [], My_Account_Invoices::get_statement_periods( $this->other_reader_id ) );

		$order->set_customer_id( $this->other_reader_id );
		self::save_order( $order );
		self::start_new_request();
		$this->assertSame( [], My_Account_Invoices::get_statement_periods( $this->reader_id ) );
		$this->assertSame( [ 'USD' => 10.0 ], My_Account_Invoices::get_statement_periods( $this->other_reader_id )['all'] );
	}

	/**
	 * Save an order, firing the hooks WooCommerce fires around the write.
	 *
	 * @param WC_Order $order The order.
	 */
	private static function save_order( WC_Order $order ): void {
		do_action( 'woocommerce_before_order_object_save', $order, null );
		$order->save();
		do_action( 'woocommerce_update_order', $order->get_id(), $order );
		do_action( 'woocommerce_after_order_object_save', $order, null );
	}

	/**
	 * Remove an order from the store, as its deletion does.
	 *
	 * @param WC_Order $order The order.
	 */
	private static function remove_order( WC_Order $order ): void {
		global $orders_database;
		$orders_database = array_values(
			array_filter(
				$orders_database,
				function( $stored ) use ( $order ) {
					return $stored !== $order;
				}
			)
		);
	}

	/**
	 * A request that reads a reader's periods while an order change is announced but
	 * not yet written still finds the order, and caches what it finds. Once the write
	 * is done, a later request works the periods out again instead of reading that.
	 *
	 * @dataProvider announced_order_writes
	 *
	 * @param string $before_hook The hook WooCommerce or WordPress fires before the write.
	 * @param array  $before_args Its arguments, with `order`, `order_id` and `post` standing for the order and its post.
	 * @param string $after_hook  The hook fired once the write is done.
	 * @param array  $after_args  Its arguments.
	 */
	public function test_a_read_before_an_order_write_lands_is_not_served_after_it( string $before_hook, array $before_args, string $after_hook, array $after_args ) {
		My_Account_Invoices::register_hooks();
		$order             = $this->create_order( [ 'total' => 10 ] );
		$order->data['id'] = self::factory()->post->create( [ 'post_type' => 'shop_order' ] );
		$this->assertSame( [ 'USD' => 10.0 ], My_Account_Invoices::get_statement_periods( $this->reader_id )['all'] );

		$moves_to_another_reader = 'woocommerce_before_order_object_save' === $before_hook;
		$order_being_written     = clone $order;
		if ( $moves_to_another_reader ) {
			$order_being_written->set_customer_id( $this->other_reader_id );
		}
		self::fire_order_hook( $before_hook, $before_args, $order_being_written );
		self::start_new_request();
		$this->assertSame( [ 'USD' => 10.0 ], My_Account_Invoices::get_statement_periods( $this->reader_id )['all'], 'The order is not written yet.' );

		if ( $moves_to_another_reader ) {
			$order->set_customer_id( $this->other_reader_id );
			$order->save();
			$order_being_written->save();
			do_action( 'woocommerce_update_order', $order->get_id(), $order_being_written );
		} else {
			self::remove_order( $order );
		}
		self::fire_order_hook( $after_hook, $after_args, $order_being_written );
		self::start_new_request();
		$this->assertSame( [], My_Account_Invoices::get_statement_periods( $this->reader_id ) );
	}

	/**
	 * Cases for test_a_read_before_an_order_write_lands_is_not_served_after_it().
	 *
	 * @return array
	 */
	public function announced_order_writes(): array {
		return [
			'moved to another reader' => [ 'woocommerce_before_order_object_save', [ 'order', null ], 'woocommerce_after_order_object_save', [ 'order', null ] ],
			'deleted'                 => [ 'woocommerce_before_delete_order', [ 'order_id', 'order' ], 'woocommerce_delete_order', [ 'order_id' ] ],
			'post deleted'            => [ 'before_delete_post', [ 'order_id', 'post' ], 'deleted_post', [ 'order_id', 'post' ] ],
		];
	}

	/**
	 * In a store that keeps orders as posts, trashing, restoring or deleting the post of
	 * an order, or of a refund of one, clears the cached periods of the order's reader.
	 *
	 * @dataProvider post_changes
	 *
	 * @param string $change    The WordPress function that changes the post.
	 * @param string $post_type The post's type: `shop_order` or `shop_order_refund`.
	 */
	public function test_order_post_changes_clear_the_readers_periods( string $change, string $post_type ) {
		My_Account_Invoices::register_hooks();
		$this->create_order( [ 'total' => 10 ] );
		$this->assertSame( [ 'USD' => 10.0 ], My_Account_Invoices::get_statement_periods( $this->reader_id )['all'] );

		$order   = $this->create_order( [ 'total' => 5 ] );
		$post_id = self::factory()->post->create( [ 'post_type' => $post_type ] );
		if ( 'wp_untrash_post' === $change ) {
			wp_trash_post( $post_id );
		}
		if ( 'shop_order_refund' === $post_type ) {
			$refund             = new WC_Order_Refund( [ 'parent_id' => $order->get_id() ] );
			$refund->data['id'] = $post_id;
		} else {
			$order->data['id'] = $post_id;
		}
		self::start_new_request();
		'wp_delete_post' === $change ? wp_delete_post( $post_id, true ) : $change( $post_id );
		self::start_new_request();
		$this->assertSame( [ 'USD' => 15.0 ], My_Account_Invoices::get_statement_periods( $this->reader_id )['all'] );
	}

	/**
	 * Cases for test_order_post_changes_clear_the_readers_periods().
	 *
	 * @return array
	 */
	public function post_changes(): array {
		$cases = [];
		foreach ( [ 'wp_trash_post', 'wp_untrash_post', 'wp_delete_post' ] as $change ) {
			foreach ( [ 'shop_order', 'shop_order_refund' ] as $post_type ) {
				$cases[ $change . ', ' . $post_type ] = [ $change, $post_type ];
			}
		}
		return $cases;
	}

	/**
	 * Cached periods are worked out again once the site's timezone changes, since it decides each payment's year.
	 */
	public function test_cached_statement_periods_follow_the_timezone() {
		$this->create_order( [] );
		My_Account_Invoices::get_statement_periods( $this->reader_id );

		update_option( 'timezone_string', 'America/New_York' );
		self::start_new_request();
		My_Account_Invoices::get_statement_periods( $this->reader_id );
		$this->assertSame( 1, $GLOBALS['wc_mocks_get_orders_calls'] );
	}

	/**
	 * A reader with no donations gets no periods, so no Billing history button.
	 */
	public function test_no_periods_without_donations() {
		$this->create_order( [ 'product_id' => $this->other_product_id ] );
		$this->assertSame( [], My_Account_Invoices::get_statement_periods( $this->reader_id ) );
	}

	/**
	 * Render the Billing history section through its action.
	 *
	 * @param int $heading_level Heading level passed to the action.
	 * @return string
	 */
	private static function render_billing_history( int $heading_level = 2 ): string {
		ob_start();
		do_action( My_Account_Invoices::BILLING_HISTORY_ACTION, $heading_level );
		return (string) ob_get_clean();
	}

	/**
	 * The Billing history section prints once per request, however often its action fires.
	 */
	public function test_billing_history_prints_once() {
		add_action( My_Account_Invoices::BILLING_HISTORY_ACTION, [ My_Account_Invoices::class, 'render_billing_history' ] );
		$this->create_order( [] );
		wp_set_current_user( $this->reader_id );

		$html = self::render_billing_history();
		$this->assertSame( 1, substr_count( $html, 'id="billing-history"' ) );
		$this->assertSame( 1, substr_count( $html, 'data-newspack-billing-history' ) );
		$this->assertSame( 1, substr_count( $html, 'newspack-my-account__billing-history-form' ) );
		$this->assertStringContainsString( '<h2>', $html );

		$this->assertSame( '', self::render_billing_history() );
	}

	/**
	 * The cancel message is plain text, and falls back to the default when empty.
	 */
	public function test_cancel_message_is_plain_text_with_a_default() {
		$default = 'Thank you for your support, even if you can\'t keep donating right now.';
		delete_option( My_Account_Invoices::CANCEL_MESSAGE_OPTION );
		$this->assertSame( $default, My_Account_Invoices::get_cancel_message() );
		$this->assertSame( '', My_Account_Invoices::get_settings()['cancel_message'] );

		$saved = My_Account_Invoices::update_settings( [ 'cancel_message' => "  Thank you <b>so</b> much.<script>alert(1)</script>\nCome back soon.  " ] );
		$this->assertSame( "Thank you so much.\nCome back soon.", $saved['cancel_message'] );
		$this->assertSame( "Thank you so much.\nCome back soon.", My_Account_Invoices::get_cancel_message() );

		My_Account_Invoices::update_settings( [ 'cancel_message' => '   ' ] );
		$this->assertSame( $default, My_Account_Invoices::get_cancel_message() );

		My_Account_Invoices::update_settings( [ 'cancel_message' => [ 'not a string' ] ] );
		$this->assertSame( $default, My_Account_Invoices::get_cancel_message() );
	}

	/**
	 * Saving the footer alone leaves the cancel message as it was.
	 */
	public function test_saving_the_footer_keeps_the_cancel_message() {
		My_Account_Invoices::update_settings( [ 'cancel_message' => 'Thank you.' ] );
		My_Account_Invoices::update_settings( [ 'footer' => 'Tax ID 123' ] );
		$this->assertSame( 'Thank you.', My_Account_Invoices::get_settings()['cancel_message'] );
	}

	/**
	 * The renew button says "Restart donation" for a donation and "Renew subscription" otherwise.
	 */
	public function test_order_again_button_wording() {
		$plain_product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
		foreach ( [ $this->once_product_id, $plain_product_id ] as $product_id ) {
			wc_create_mock_product(
				[
					'id'   => $product_id,
					'type' => 'subscription',
				]
			);
		}
		wp_set_current_user( $this->reader_id );
		$expected = [
			[ 'Restart donation', [ $this->once_product_id ] ],
			[ 'Renew subscription', [ $plain_product_id ] ],
			[ 'Renew subscription', [ $this->once_product_id, $plain_product_id ] ],
		];
		foreach ( $expected as [ $label, $product_ids ] ) {
			global $subscriptions_database;
			$subscriptions_database = [];
			$order                  = $this->create_order( [ 'product_id' => $product_ids[0] ] );
			foreach ( $product_ids as $product_id ) {
				wcs_create_subscription(
					[
						'customer_id' => $this->reader_id,
						'status'      => 'cancelled',
						'parent_id'   => $order->get_id(),
						'items'       => [ new WC_Order_Item_Product( [ 'product_id' => $product_id ] ) ],
					]
				);
			}
			$order_again_url = 'https://example.org/?order_again=1';
			ob_start();
			include dirname( __DIR__, 3 ) . '/includes/plugins/woocommerce/my-account/templates/v1/order-again.php';
			$html = ob_get_clean();
			$this->assertStringContainsString( '>' . $label . '</a>', $html );
		}
	}

	/**
	 * Canceling swaps WooCommerce Subscriptions' cancelled notice for US wording, and donation wording for a donation.
	 */
	public function test_cancelled_notice_uses_us_and_donation_wording() {
		global $subscriptions_database;
		$subscriptions_database = [];
		$cases                  = [
			$this->once_product_id  => 'Your donation has been canceled.',
			$this->other_product_id => 'Your subscription has been canceled.',
		];
		foreach ( array_keys( $cases ) as $product_id ) {
			wc_create_mock_product(
				[
					'id'   => $product_id,
					'type' => 'subscription',
				]
			);
		}
		foreach ( $cases as $product_id => $expected ) {
			wc_set_notices(
				[
					'success' => [
						[
							'notice' => 'Your subscription has been cancelled.',
							'data'   => [],
						],
					],
				] 
			);
			$subscription = wcs_create_subscription(
				[
					'customer_id' => $this->reader_id,
					'status'      => 'cancelled',
					'items'       => [ new WC_Order_Item_Product( [ 'product_id' => $product_id ] ) ],
				]
			);
			My_Account_UI_V1::use_cancelled_notice( $subscription );
			$this->assertSame( [ $expected ], array_column( wc_get_notices()['success'], 'notice' ) );
		}
		unset( $GLOBALS['newspack_test_wc_notices'] );
	}

	/**
	 * Queue a WooCommerce Subscriptions success notice and run a notice swap for a subscription on the given product.
	 *
	 * @param string   $text       The queued notice text.
	 * @param int      $product_id The product on the subscription.
	 * @param callable $swap       The swap callback, given the subscription.
	 * @return string[] The success notices left afterwards.
	 */
	private function swap_notice( $text, $product_id, $swap ) {
		global $subscriptions_database;
		$subscriptions_database = [];
		wc_create_mock_product(
			[
				'id'   => $product_id,
				'type' => 'subscription',
			]
		);
		wc_set_notices(
			[
				'success' => [
					[
						'notice' => $text,
						'data'   => [],
					],
				],
			]
		);
		$subscription = wcs_create_subscription(
			[
				'customer_id' => $this->reader_id,
				'status'      => 'active',
				'items'       => [ new WC_Order_Item_Product( [ 'product_id' => $product_id ] ) ],
			]
		);
		$swap( $subscription );
		$result = array_column( wc_get_notices()['success'], 'notice' );
		unset( $GLOBALS['newspack_test_wc_notices'] );
		return $result;
	}

	/**
	 * Translate WooCommerce Subscriptions' cancelled notice, and optionally the donation wording.
	 *
	 * @param bool $translate_replacement Whether the donation wording is translated too.
	 * @return string[] The success notices left after the swap.
	 */
	private function swap_translated_cancelled_notice( $translate_replacement ) {
		$wcs = function( $translation, $text, $context, $domain ) {
			return 'woocommerce-subscriptions' === $domain && 'Your subscription has been cancelled.' === $text ? 'Votre abonnement a été annulé.' : $translation;
		};
		$own = function( $translation, $text, $domain ) {
			return 'newspack-plugin' === $domain && 'Your donation has been canceled.' === $text ? 'Votre don a été annulé.' : $translation;
		};
		add_filter( 'gettext_with_context', $wcs, 10, 4 );
		if ( $translate_replacement ) {
			add_filter( 'gettext', $own, 10, 3 );
		}
		$result = $this->swap_notice( 'Votre abonnement a été annulé.', $this->once_product_id, [ My_Account_UI_V1::class, 'use_cancelled_notice' ] );
		remove_filter( 'gettext_with_context', $wcs, 10 );
		remove_filter( 'gettext', $own, 10 );
		return $result;
	}

	/**
	 * The swap still happens when both notices are translated.
	 */
	public function test_cancelled_notice_swaps_when_both_translated() {
		$this->assertSame( [ 'Votre don a été annulé.' ], $this->swap_translated_cancelled_notice( true ) );
	}

	/**
	 * The swap is skipped when only WooCommerce Subscriptions' notice is translated.
	 */
	public function test_cancelled_notice_kept_when_only_subscriptions_translated() {
		$this->assertSame( [ 'Votre abonnement a été annulé.' ], $this->swap_translated_cancelled_notice( false ) );
	}

	/**
	 * Keeping a donation swaps the reactivated notice; other subscriptions keep theirs.
	 */
	public function test_reactivated_notice_uses_donation_wording() {
		$text = 'Your subscription has been reactivated.';
		$swap = [ My_Account_UI_V1::class, 'use_donation_reactivated_notice' ];
		$this->assertSame( [ 'Your donation will continue.' ], $this->swap_notice( $text, $this->once_product_id, $swap ) );
		$this->assertSame( [ $text ], $this->swap_notice( $text, $this->other_product_id, $swap ) );
	}

	/**
	 * The statement opens in a new tab, and its button says so to screen readers, as View invoice does.
	 */
	public function test_view_statement_says_it_opens_a_new_tab() {
		add_action( My_Account_Invoices::BILLING_HISTORY_ACTION, [ My_Account_Invoices::class, 'render_billing_history' ] );
		$this->create_order( [] );
		wp_set_current_user( $this->reader_id );
		$html = self::render_billing_history();
		$this->assertMatchesRegularExpression( '#target="_blank"#', $html );
		$this->assertMatchesRegularExpression( '#<button type="submit"[^>]*>\s*View statement\s*<span class="screen-reader-text">\(opens in a new tab\)</span>\s*</button>#', $html );
	}

	/**
	 * Under a host page's own title, the section heading steps down a level.
	 */
	public function test_billing_history_heading_under_host_page() {
		add_action( My_Account_Invoices::BILLING_HISTORY_ACTION, [ My_Account_Invoices::class, 'render_billing_history' ] );
		$this->create_order( [] );
		wp_set_current_user( $this->reader_id );
		$this->assertStringContainsString( '<h3 class="newspack-ui__font--m">', self::render_billing_history( 3 ) );
	}

	/**
	 * A reader without donations to list gets no Billing history section.
	 */
	public function test_no_billing_history_without_donations() {
		add_action( My_Account_Invoices::BILLING_HISTORY_ACTION, [ My_Account_Invoices::class, 'render_billing_history' ] );
		$this->create_order( [ 'product_id' => $this->other_product_id ] );
		wp_set_current_user( $this->reader_id );
		$this->assertSame( '', self::render_billing_history() );

		wp_set_current_user( 0 );
		$this->assertSame( '', self::render_billing_history() );
	}

	/**
	 * The Donations tab template fires the Billing history action with its heading level.
	 */
	public function test_donations_template_fires_billing_history() {
		$fired = [];
		add_action(
			My_Account_Invoices::BILLING_HISTORY_ACTION,
			function( $heading_level ) use ( &$fired ) {
				$fired[] = $heading_level;
			}
		);
		$render = function( $heading_level ) {
			$recurring_donations = [];
			$one_off_donations   = [];
			$current_page        = 1;
			$max_num_pages       = 1;
			ob_start();
			include NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/my-donations.php';
			ob_end_clean();
		};
		$render( 2 );
		$render( 3 );
		$this->assertSame( [ 2, 3 ], $fired );
	}

	/**
	 * On the core WooCommerce My Account, which these pages don't build on, readers get
	 * no invoice action and no Billing history section.
	 */
	public function test_nothing_without_my_account_v1() {
		add_action( My_Account_Invoices::BILLING_HISTORY_ACTION, [ My_Account_Invoices::class, 'render_billing_history' ] );
		$order = $this->create_order( [] );
		wp_set_current_user( $this->reader_id );
		add_filter(
			'newspack_my_account_version',
			function() {
				return '0.0.0';
			}
		);
		$this->assertFalse( My_Account_Invoices::is_available() );
		$this->assertSame( [], My_Account_Invoices::add_invoice_action( [], $order ) );
		$this->assertSame( '', self::render_billing_history() );
	}

	/**
	 * The page title, which browsers use to name a saved PDF, wins over other title filters.
	 */
	public function test_document_title_wins_over_other_filters() {
		wp_set_current_user( $this->reader_id );
		add_filter(
			'pre_get_document_title',
			function() {
				return 'My Account';
			},
			99
		);
		update_option( 'blogname', 'Riverbend Gazette' );
		$html = My_Account_Invoices::render_statement( $this->reader_id, '2025' );
		$this->assertSame( '2025 statement, Riverbend Gazette', wp_get_document_title() );
		$this->assertStringContainsString( '<h1 class="newspack-billing-document__title">2025 statement</h1>', $html );
		$html = My_Account_Invoices::render_statement( $this->reader_id, 'all' );
		$this->assertSame( 'All-time statement, Riverbend Gazette', wp_get_document_title() );
		$this->assertStringContainsString( '<h1 class="newspack-billing-document__title">All-time statement</h1>', $html );
	}

	/**
	 * Both documents print exactly one title tag: the theme's own where it supports
	 * `title-tag`, through core or an SEO plugin that replaces core's tag, and ours on a
	 * block theme outside a block template, so a saved PDF always gets its name.
	 *
	 * @dataProvider title_tag_cases
	 *
	 * @param bool $supports_title_tag Whether the theme supports `title-tag`.
	 * @param bool $seo_plugin_title   Whether a plugin replaces core's title tag with its own.
	 */
	public function test_documents_print_one_title_tag( bool $supports_title_tag, bool $seo_plugin_title ) {
		global $_wp_theme_features;
		if ( $supports_title_tag ) {
			$_wp_theme_features['title-tag'] = true; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- add_theme_support() refuses title-tag after wp_loaded.
		} else {
			unset( $_wp_theme_features['title-tag'] );
		}
		if ( $seo_plugin_title ) {
			remove_action( 'wp_head', '_wp_render_title_tag', 1 );
			add_action(
				'wp_head',
				function() {
					echo '<title>' . wp_get_document_title() . '</title>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test stand-in for an SEO plugin's title tag.
				},
				1
			);
		}
		wp_set_current_user( $this->reader_id );
		update_option( 'blogname', 'Riverbend Gazette' );
		$order = $this->create_invoice_order( [] );

		$invoice = My_Account_Invoices::render_invoice( $order );
		$this->assertSame( 1, substr_count( $invoice, '<title>' ) );
		$this->assertStringContainsString( '<title>Invoice #' . $order->get_order_number() . ', Riverbend Gazette</title>', $invoice );

		$statement = My_Account_Invoices::render_statement( $this->reader_id, '2025' );
		$this->assertSame( 1, substr_count( $statement, '<title>' ) );
		$this->assertStringContainsString( '<title>2025 statement, Riverbend Gazette</title>', $statement );
	}

	/**
	 * Cases for test_documents_print_one_title_tag().
	 *
	 * @return array
	 */
	public function title_tag_cases(): array {
		return [
			'classic theme'                    => [ true, false ],
			'classic theme with an SEO plugin' => [ true, true ],
			'block theme outside a template'   => [ false, false ],
		];
	}

	/**
	 * Create an order that renders as an invoice, with WooCommerce's totals rows.
	 *
	 * @param array $totals Totals rows, keyed as WooCommerce keys them.
	 * @param array $data   Order data, as for create_order().
	 * @return WC_Order
	 */
	private function create_invoice_order( array $totals, array $data = [] ): WC_Order {
		$order = $this->create_order( $data );
		return new class( $order->data, $totals ) extends WC_Order {
			/**
			 * Totals rows.
			 *
			 * @var array
			 */
			private $totals;

			/**
			 * Wrap an order's data.
			 *
			 * @param array $data   Order data.
			 * @param array $totals Totals rows.
			 */
			public function __construct( $data, $totals ) {
				global $orders_database;
				$this->data   = $data;
				$this->meta   = $data['meta'] ?? [];
				$this->totals = $totals;
				foreach ( $orders_database as $index => $stored ) {
					if ( $stored->get_id() === $this->get_id() ) {
						$orders_database[ $index ] = $this;
					}
				}
			}

			/**
			 * Totals rows, as WooCommerce lists them.
			 *
			 * @return array
			 */
			public function get_order_item_totals() {
				return $this->totals;
			}

			/**
			 * A line item's subtotal.
			 *
			 * @param WC_Order_Item_Product $item Line item.
			 * @return string
			 */
			public function get_formatted_line_subtotal( $item ) {
				return wc_price( $this->get_total() );
			}
		};
	}

	/**
	 * The invoice is titled "Invoice", and its page title names the invoice and the site.
	 */
	public function test_invoice_titles() {
		wp_set_current_user( $this->reader_id );
		update_option( 'blogname', 'Riverbend Gazette' );
		$order = $this->create_invoice_order( [] );
		$html  = My_Account_Invoices::render_invoice( $order );
		$this->assertSame( 'Invoice #' . $order->get_order_number() . ', Riverbend Gazette', wp_get_document_title() );
		$this->assertStringContainsString( '<h1 class="newspack-billing-document__title">Invoice</h1>', $html );
	}

	/**
	 * Both documents state the status as plain text, without the status icon My Account
	 * shows, and as "Paid" for every paid status, an order WooCommerce is still
	 * processing included. A payment refunded in part or in full still reads "Paid", as
	 * its row in the billing tables does; the refunds are rows of their own.
	 */
	public function test_status_is_plain_text_and_paid_for_every_paid_status() {
		wp_set_current_user( $this->reader_id );
		foreach ( [ 'completed', 'processing' ] as $status ) {
			$html = My_Account_Invoices::render_invoice( $this->create_invoice_order( [], [ 'status' => $status ] ) );
			$this->assertStringContainsString( '<dd>Paid</dd>', $html, $status );
			$this->assertStringNotContainsString( 'newspack-ui__status', $html, $status );
		}

		$statement = My_Account_Invoices::render_statement( $this->reader_id, '2025' );
		$this->assertSame( 2, substr_count( $statement, '<td role="cell">Paid</td>' ) );
		$this->assertStringNotContainsString( 'Processing', $statement );
		$this->assertStringNotContainsString( 'newspack-ui__status', $statement );

		$refunded = $this->create_invoice_order(
			[],
			[
				'status'         => 'refunded',
				'total_refunded' => 10,
			]
		);
		$this->assertStringContainsString( '<dd>Paid</dd>', My_Account_Invoices::render_invoice( $refunded ) );

		$partly = $this->create_invoice_order( [], [ 'total_refunded' => 4 ] );
		$this->assertStringContainsString( '<dd>Paid</dd>', My_Account_Invoices::render_invoice( $partly ) );
	}

	/**
	 * Statement rows keep their table roles, so screen readers still pair each cell with
	 * its column once phones lay the rows out as a grid.
	 */
	public function test_statement_rows_keep_table_roles() {
		$this->create_order( [ 'date' => '2025-03-01 12:00:00' ] );
		$this->create_order( [ 'date' => '2025-04-01 12:00:00' ] );
		wp_set_current_user( $this->reader_id );
		$html  = My_Account_Invoices::render_statement( $this->reader_id, '2025' );
		$start = strpos( $html, '<table class="newspack-billing-document__table newspack-billing-document__table--statement"' );
		$table = substr( $html, $start, strpos( $html, '</table>', $start ) - $start );
		$this->assertStringContainsString( 'role="table"', $table );
		$this->assertSame( 2, substr_count( $table, 'role="rowgroup"' ) );
		$this->assertSame( 3, substr_count( $table, '<tr role="row">' ) );
		$this->assertSame( 3, substr_count( $table, '<tr' ) );
		$this->assertSame( 5, substr_count( $table, '<th scope="col" role="columnheader"' ) );
		$this->assertSame( 10, substr_count( $table, '<td role="cell"' ) );
		$this->assertSame( 10, substr_count( $table, '<td' ) );
	}

	/**
	 * The documents hold no links besides the invoice's back link: the support email and
	 * invoice numbers are plain text, and links in the publisher's footer keep only their text.
	 */
	public function test_documents_have_no_links() {
		wp_set_current_user( $this->reader_id );
		update_option( My_Account_Invoices::FOOTER_OPTION, 'Read our <a href="https://example.test/terms">terms</a>.' );
		$order = $this->create_invoice_order( [] );
		$main  = function( $html ) {
			return substr( $html, strpos( $html, '<main' ), strpos( $html, '</main>' ) - strpos( $html, '<main' ) );
		};
		foreach ( [ My_Account_Invoices::render_invoice( $order ), My_Account_Invoices::render_statement( $this->reader_id, '2025' ) ] as $html ) {
			$this->assertStringNotContainsString( '<a ', preg_replace( '#<a class="[^"]*newspack-billing-document__back".*?</a>#s', '', $main( $html ) ) );
			$this->assertStringContainsString( 'Read our terms.', $html );
		}
		$this->assertStringContainsString( '<td role="cell">#' . $order->get_order_number() . '</td>', My_Account_Invoices::render_statement( $this->reader_id, '2025' ) );
	}

	/**
	 * The totals leave out the payment method, stated above them, and a subtotal that
	 * only repeats the total; a subtotal that differs from the total stays.
	 */
	public function test_invoice_totals_hide_a_repeated_subtotal() {
		$row   = function( $label, $value ) {
			return [
				'label' => $label,
				'value' => $value,
			];
		};
		$order = $this->create_invoice_order(
			[
				'cart_subtotal'  => $row( 'Subtotal:', wc_price( 10 ) ),
				'order_total'    => $row( 'Total:', wc_price( 10 ) ),
				'payment_method' => $row( 'Payment method:', 'Credit card' ),
			]
		);
		$this->assertSame( [ 'order_total' ], array_keys( My_Account_Invoices::get_invoice_totals( $order ) ) );

		wp_set_current_user( $this->reader_id );
		$html = My_Account_Invoices::render_invoice( $order );
		$this->assertStringNotContainsString( 'total-row--cart_subtotal', $html );
		$this->assertStringContainsString( 'total-row--order_total', $html );

		$refunded = $this->create_invoice_order(
			[
				'cart_subtotal' => $row( 'Subtotal:', '$10.00' ),
				'refund_0'      => $row( 'Refund:', '-' . wc_price( 10 ) ),
				'order_total'   => $row( 'Total:', '<del>$10.00</del> <ins>$0.00</ins>' ),
			],
			[
				'status'         => 'refunded',
				'total_refunded' => 10,
			]
		);
		$this->create_refund( $refunded, 10, '2025-06-02 12:00:00' );
		$this->assertSame( [ 'order_total', 'refund_0', 'net_paid' ], array_keys( My_Account_Invoices::get_invoice_totals( $refunded ) ) );
	}

	/**
	 * Record a refund on an order.
	 *
	 * @param WC_Order $order  The order.
	 * @param float    $amount The amount refunded.
	 * @param string   $date   When it was refunded.
	 * @param string   $reason The publisher's reason.
	 * @return WC_Order_Refund
	 */
	private function create_refund( WC_Order $order, float $amount, string $date, string $reason = '' ): WC_Order_Refund {
		return new WC_Order_Refund(
			[
				'parent_id'    => $order->get_id(),
				'amount'       => $amount,
				'date_created' => $date,
				'reason'       => $reason,
			]
		);
	}

	/**
	 * A refunded payment's invoice states what was paid, not struck through. Right after
	 * the total, each refund follows, oldest first, dated and as a negative amount without
	 * the publisher's reason, then what was paid after refunds, which the printed footer
	 * repeats. Rows other plugins add after the total stay after them.
	 */
	public function test_refunded_invoice_states_what_was_paid() {
		update_option( 'date_format', 'F j, Y' );
		$row   = function( $label, $value ) {
			return [
				'label' => $label,
				'value' => $value,
			];
		};
		$order = $this->create_invoice_order(
			[
				'cart_subtotal' => $row( 'Subtotal:', wc_price( 12 ) ),
				'refund_0'      => $row( 'Refund:', '-' . wc_price( 4 ) . '<br><small>Duplicate charge</small>' ),
				'refund_1'      => $row( 'Refund:', '-' . wc_price( 1 ) ),
				'order_total'   => $row( 'Total:', '<del>' . wc_price( 10 ) . '</del> <ins>' . wc_price( 5 ) . '</ins>' ),
				'other_plugin'  => $row( 'Points earned:', '10' ),
			],
			[
				'total'          => 10,
				'total_refunded' => 5,
			]
		);
		$this->create_refund( $order, 1, '2025-06-03 12:00:00' );
		$this->create_refund( $order, 4, '2025-06-02 12:00:00', 'Duplicate charge' );

		$totals = My_Account_Invoices::get_invoice_totals( $order );
		$this->assertSame( [ 'cart_subtotal', 'order_total', 'refund_0', 'refund_1', 'net_paid', 'other_plugin' ], array_keys( $totals ) );
		$this->assertSame( '$10.00', $totals['order_total']['value'] );
		$this->assertSame( 'Refund on June 2, 2025', $totals['refund_0']['label'] );
		$this->assertSame( '<span aria-hidden="true">&minus;' . wc_price( 4 ) . '</span><span class="screen-reader-text">Refund of $4.00</span>', $totals['refund_0']['value'] );
		$this->assertSame( 'Refund on June 3, 2025', $totals['refund_1']['label'] );
		$this->assertSame( 'Paid after refunds', $totals['net_paid']['label'] );
		$this->assertSame( wc_price( 5 ), $totals['net_paid']['value'] );

		wp_set_current_user( $this->reader_id );
		$html = My_Account_Invoices::render_invoice( $order );
		$this->assertStringContainsString( '$10.00 paid on', $html );
		$this->assertStringNotContainsString( '<del>', $html );
		$this->assertStringNotContainsString( 'Duplicate charge', $html );
		$this->assertStringContainsString( My_Account_Invoices::get_page_footer_css( '#' . $order->get_order_number() . ' · $5.00' ), $html );
	}

	/**
	 * While a canceled gift's order is still owed a refund, its invoice says so after
	 * the total, for the amount not yet refunded, so the table's "refund pending" link
	 * opens a document that agrees with it. Once nothing is owed, the row goes.
	 */
	public function test_invoice_lists_a_pending_refund() {
		$total = [
			'order_total' => [
				'label' => 'Total:',
				'value' => wc_price( 10 ),
			],
		];
		$order = $this->create_invoice_order( $total, [ 'meta' => [ Gift_Subscriptions::ORDER_META_REFUND => 1 ] ] );
		$totals = My_Account_Invoices::get_invoice_totals( $order );
		$this->assertSame( [ 'order_total', 'refund_pending' ], array_keys( $totals ) );
		$this->assertSame( 'Refund pending', $totals['refund_pending']['label'] );
		$this->assertSame( '<span aria-hidden="true">&minus;' . wc_price( 10 ) . '</span><span class="screen-reader-text">$10.00 to be refunded</span>', $totals['refund_pending']['value'] );

		$partly = $this->create_invoice_order(
			$total,
			[
				'total_refunded' => 4,
				'meta'           => [ Gift_Subscriptions::ORDER_META_REFUND => 1 ],
			]
		);
		$this->create_refund( $partly, 4, '2025-06-02 12:00:00' );
		$totals = My_Account_Invoices::get_invoice_totals( $partly );
		$this->assertSame( [ 'order_total', 'refund_0', 'net_paid', 'refund_pending' ], array_keys( $totals ) );
		$this->assertStringContainsString( '$6.00 to be refunded', $totals['refund_pending']['value'] );

		$settled = $this->create_invoice_order(
			$total,
			[
				'status'         => 'refunded',
				'total_refunded' => 10,
				'meta'           => [ Gift_Subscriptions::ORDER_META_REFUND => 1 ],
			]
		);
		$this->create_refund( $settled, 10, '2025-06-02 12:00:00' );
		$this->assertArrayNotHasKey( 'refund_pending', My_Account_Invoices::get_invoice_totals( $settled ) );
	}

	/**
	 * On a site displaying prices with tax included, a refunded invoice's total still
	 * states the tax it includes, as WooCommerce's own total row does.
	 */
	public function test_refunded_invoice_total_keeps_the_included_tax() {
		update_option( 'woocommerce_tax_display_cart', 'incl' );
		$order = $this->create_invoice_order(
			[
				'order_total' => [
					'label' => 'Total:',
					'value' => '<del>$10.00</del> <ins>$6.00</ins>',
				],
			],
			[
				'total'          => 10,
				'total_tax'      => 2,
				'total_refunded' => 4,
			]
		);
		$this->create_refund( $order, 4, '2025-06-02 12:00:00' );
		$totals = My_Account_Invoices::get_invoice_totals( $order );
		$this->assertSame( '$10.00 <small class="includes_tax">(includes $2.00 Tax)</small>', $totals['order_total']['value'] );

		update_option( 'woocommerce_tax_display_cart', 'excl' );
		$totals = My_Account_Invoices::get_invoice_totals( $order );
		$this->assertSame( '$10.00', $totals['order_total']['value'] );
	}

	/**
	 * The summary line states the amount and the day it was paid.
	 */
	public function test_invoice_summary() {
		wp_set_current_user( $this->reader_id );
		$order = $this->create_invoice_order( [], [ 'total' => 50 ] );
		$this->assertMatchesRegularExpression( '/class="newspack-billing-document__summary">\s*\$50\.00 paid on June 1, 2025\s*</', My_Account_Invoices::render_invoice( $order ) );
	}

	/**
	 * The site icon comes from the same filter as My Account's navigation, with an empty
	 * alt since the publisher's name is printed beside it; without one, nothing renders.
	 */
	public function test_site_icon() {
		wp_set_current_user( $this->reader_id );
		$this->assertSame( '', My_Account_Invoices::get_site_icon_url() );
		$this->assertStringNotContainsString( 'newspack-billing-document__site-icon', My_Account_Invoices::render_statement( $this->reader_id, 'all' ) );

		add_filter(
			'newspack_my_account_site_logo_url',
			function() {
				return 'https://example.test/icon.png';
			}
		);
		$this->assertSame( 'https://example.test/icon.png', My_Account_Invoices::get_site_icon_url() );
		$this->assertStringContainsString(
			'<img class="newspack-billing-document__site-icon" src="https://example.test/icon.png" alt="" />',
			My_Account_Invoices::render_statement( $this->reader_id, 'all' )
		);
	}

	/**
	 * A year's period runs through December 31, or through today for the current year;
	 * all time runs from the first payment to today, or reads "All time" without one.
	 */
	public function test_period_label() {
		$this->assertSame( 'January 1, 2025 – December 31, 2025', My_Account_Invoices::get_period_label( '2025', [] ) );

		$today = wp_date( 'F j, Y' );
		$year  = wp_date( 'Y' );
		$this->assertSame( 'January 1, ' . $year . ' – ' . $today, My_Account_Invoices::get_period_label( $year, [] ) );

		$this->assertSame( 'All time', My_Account_Invoices::get_period_label( 'all', [] ) );
		$this->create_order( [ 'date' => '2024-03-05 12:00:00' ] );
		$this->create_order( [ 'date' => '2025-06-01 12:00:00' ] );
		$orders = My_Account_Invoices::get_statement_orders( $this->reader_id );
		$this->assertSame( 'March 5, 2024 – ' . $today, My_Account_Invoices::get_period_label( 'all', $orders ) );

		wp_set_current_user( $this->reader_id );
		$html = My_Account_Invoices::render_statement( $this->reader_id, '2025' );
		$this->assertStringContainsString( '<dt>Period</dt>', $html );
		$this->assertStringContainsString( '<dd>January 1, 2025 – December 31, 2025</dd>', $html );
	}

	/**
	 * The document's printed pages carry its margins, its line and the page count, with
	 * the text escaped so it can't leave its CSS string or the style element.
	 */
	public function test_page_footer_css() {
		$css = My_Account_Invoices::get_page_footer_css( '#79 · $50.00' );
		$this->assertStringStartsWith( '@media print{@page{margin:16mm 14mm 20mm;@bottom-left{content:"', $css );
		$this->assertStringContainsString( 'counter(page)', $css );
		$this->assertStringContainsString( 'counter(pages)', $css );

		$this->assertStringContainsString( '@bottom-left{content:"\\23 79 \\B7  \\24 50\\2E 00";', $css );

		$hostile = My_Account_Invoices::get_page_footer_css( '"}</style><script>alert(1)</script>' );
		$this->assertStringNotContainsString( '<', $hostile );
		$this->assertStringContainsString( 'content:"\\22 \\7D \\3C ', $hostile );

		$this->assertStringNotContainsString( '@bottom-left', My_Account_Invoices::get_page_footer_css( '' ) );
	}

	/**
	 * The Billing history modal starts on the latest complete year, so its button never
	 * asks for a choice; with no complete year yet, it starts on all time.
	 */
	public function test_billing_history_preselects_latest_complete_year() {
		add_action( My_Account_Invoices::BILLING_HISTORY_ACTION, [ My_Account_Invoices::class, 'render_billing_history' ] );
		$year = (int) wp_date( 'Y' );
		$this->create_order( [ 'date' => $year . '-01-02 12:00:00' ] );
		$this->create_order( [ 'date' => ( $year - 1 ) . '-06-01 12:00:00' ] );
		$this->create_order( [ 'date' => ( $year - 3 ) . '-06-01 12:00:00' ] );
		wp_set_current_user( $this->reader_id );

		$html = self::render_billing_history();
		$this->assertSame( 1, substr_count( $html, "checked='checked'" ) );
		$this->assertMatchesRegularExpression( '/value="' . ( $year - 1 ) . '" required checked/', $html );
	}

	/**
	 * With payments in the current year only, the modal starts on all time.
	 */
	public function test_billing_history_preselects_all_time_without_a_complete_year() {
		add_action( My_Account_Invoices::BILLING_HISTORY_ACTION, [ My_Account_Invoices::class, 'render_billing_history' ] );
		$this->create_order( [ 'date' => wp_date( 'Y' ) . '-01-02 12:00:00' ] );
		wp_set_current_user( $this->reader_id );

		$html = self::render_billing_history();
		$this->assertSame( 1, substr_count( $html, "checked='checked'" ) );
		$this->assertMatchesRegularExpression( '/value="all" required checked/', $html );
	}

	/**
	 * The invoice action carries its new-tab label only alongside its target, so the
	 * orders list, which prints no target, keeps WooCommerce's own label.
	 */
	public function test_invoice_action_new_tab_label_only_with_target() {
		$order = $this->create_order( [] );
		wp_set_current_user( $this->reader_id );
		$action = My_Account_Invoices::add_invoice_action( [], $order )[ My_Account_Invoices::INVOICE_ENDPOINT ];
		$this->assertArrayNotHasKey( 'aria-label', $action );
		$this->assertSame( '_blank', $action['target'] );
		$this->assertNotEmpty( $action['target-aria-label'] );
	}

	/**
	 * The endpoints' rewrite rules are regenerated when either is missing, at most once
	 * every ten minutes, and left alone when both are stored or the endpoints aren't
	 * registered.
	 *
	 * @dataProvider rewrite_rules_cases
	 *
	 * @param string[] $registered Endpoints registered with WordPress.
	 * @param string[] $stored     Endpoints whose rules are stored.
	 * @param int|null $claimed    How many seconds ago an earlier flush claimed the lock, if one did.
	 * @param bool     $flushes    Whether rewrite rules should be flushed.
	 */
	public function test_rewrite_rules_self_heal( array $registered, array $stored, ?int $claimed, bool $flushes ) {
		if ( null !== $claimed ) {
			add_option( My_Account_Invoices::REWRITE_FLUSH_LOCK, time() - $claimed, '', false );
		}
		$rules   = $this->stage_rewrite_rules( $registered, $stored );
		$flushed = $this->count_rewrite_flushes();
		My_Account_Invoices::maybe_flush_rewrite_rules();
		$this->assertSame( $flushes, $flushed->count > 0 );

		update_option( 'rewrite_rules', $rules );
		$flushed->count = 0;
		My_Account_Invoices::maybe_flush_rewrite_rules();
		$this->assertSame( 0, $flushed->count, 'A second request within ten minutes must not flush again.' );
	}

	/**
	 * Cases for test_rewrite_rules_self_heal().
	 *
	 * @return array
	 */
	public function rewrite_rules_cases(): array {
		$both = [ My_Account_Invoices::INVOICE_ENDPOINT, My_Account_Invoices::STATEMENT_ENDPOINT ];
		return [
			'both stored'                => [ $both, $both, null, false ],
			'statement missing'          => [ $both, [ My_Account_Invoices::INVOICE_ENDPOINT ], null, true ],
			'invoice missing'            => [ $both, [ My_Account_Invoices::STATEMENT_ENDPOINT ], null, true ],
			'missing but flushed lately' => [ $both, [], 60, false ],
			'missing, earlier claim old' => [ $both, [], 11 * MINUTE_IN_SECONDS, true ],
			'not registered'             => [ [ My_Account_Invoices::INVOICE_ENDPOINT ], [], null, false ],
		];
	}

	/**
	 * With a persistent object cache, the flush is claimed there, once for ten minutes.
	 */
	public function test_rewrite_flush_is_claimed_in_a_persistent_object_cache() {
		$using_cache = wp_using_ext_object_cache( true );
		$both        = [ My_Account_Invoices::INVOICE_ENDPOINT, My_Account_Invoices::STATEMENT_ENDPOINT ];
		$rules       = $this->stage_rewrite_rules( $both, [] );
		$flushed     = $this->count_rewrite_flushes();
		My_Account_Invoices::maybe_flush_rewrite_rules();
		$first_request = $flushed->count;
		update_option( 'rewrite_rules', $rules );
		$flushed->count = 0;
		My_Account_Invoices::maybe_flush_rewrite_rules();
		$second_request = $flushed->count;
		wp_using_ext_object_cache( $using_cache );

		$this->assertSame( 1, $first_request, 'The first request claims the flush.' );
		$this->assertSame( 0, $second_request, 'A second request within ten minutes must not flush again.' );
		$this->assertFalse( get_option( My_Account_Invoices::REWRITE_FLUSH_LOCK ) );
	}

	/**
	 * Register endpoints and store rewrite rules for some of them.
	 *
	 * @param string[] $registered Endpoints registered with WordPress.
	 * @param string[] $stored     Endpoints whose rules are stored.
	 * @return array The stored rules.
	 */
	private function stage_rewrite_rules( array $registered, array $stored ): array {
		global $wp_rewrite;
		$wp_rewrite->endpoints = array_map(
			function( $endpoint ) {
				return [ EP_PAGES, $endpoint, $endpoint ];
			},
			$registered
		);
		$rules = [ '(.?.+?)/orders(/(.*))?/?$' => 'index.php?pagename=$matches[1]&orders=$matches[3]' ];
		foreach ( $stored as $endpoint ) {
			$rules[ '(.?.+?)/' . $endpoint . '(/(.*))?/?$' ] = 'index.php?pagename=$matches[1]&' . $endpoint . '=$matches[3]';
		}
		update_option( 'rewrite_rules', $rules );
		return $rules;
	}

	/**
	 * Count rewrite rule flushes from here on.
	 *
	 * @return object Its `count` property holds the number of flushes.
	 */
	private function count_rewrite_flushes(): object {
		$flushed = (object) [ 'count' => 0 ];
		add_filter(
			'pre_update_option_rewrite_rules',
			function( $value ) use ( $flushed ) {
				++$flushed->count;
				return $value;
			}
		);
		return $flushed;
	}

	/**
	 * Request a printable page through the template_redirect handler, as the reader.
	 *
	 * @param array $query_vars Query vars WordPress parsed.
	 * @param array $query      Query string.
	 */
	private function request_document( array $query_vars, array $query = [] ): void {
		global $wp;
		$GLOBALS['newspack_test_is_account_page'] = true;
		$wp->query_vars                           = $query_vars;
		$_GET                                     = $query;
		wp_set_current_user( $this->reader_id );
		My_Account_Invoices::handle_request();
	}

	/**
	 * A reader whose account is locked until they verify their email is sent back to My Account.
	 */
	public function test_locked_account_is_sent_back_to_my_account() {
		update_user_meta( $this->reader_id, Reader_Activation::READER, true );
		$order = $this->create_order( [] );
		add_filter(
			'allowed_redirect_hosts',
			function( $hosts ) {
				return array_merge( $hosts, [ wp_parse_url( wc_get_page_permalink( 'myaccount' ), PHP_URL_HOST ) ] );
			}
		);
		// phpcs:disable WordPressVIPMinimum.Hooks.AlwaysReturnInFilter.TerminatingInsteadOfReturn, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stands in for the redirect and the exit after it.
		add_filter(
			'wp_redirect',
			function( $location ) {
				throw new RuntimeException( $location );
			}
		);
		// phpcs:enable
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( wc_get_page_permalink( 'myaccount' ) );
		$this->request_document( [ My_Account_Invoices::INVOICE_ENDPOINT => (string) $order->get_id() ] );
	}

	/**
	 * An invoice for an order the reader can't view, and a statement for a period that
	 * isn't one, answer with the theme's 404, without the canonical redirect that would
	 * turn it into a cacheable redirect to My Account.
	 *
	 * @dataProvider not_found_requests
	 *
	 * @param string $endpoint The requested endpoint.
	 * @param string $period   The requested statement period.
	 */
	public function test_unavailable_documents_are_not_found( string $endpoint, string $period ) {
		update_user_meta( $this->reader_id, Reader_Activation::READER, true );
		update_user_meta( $this->reader_id, Reader_Activation::EMAIL_VERIFIED, true );
		$other_readers_order = $this->create_order( [ 'customer_id' => $this->other_reader_id ] );
		$this->assertNotFalse( has_action( 'template_redirect', 'redirect_canonical' ) );

		$this->request_document(
			[ $endpoint => My_Account_Invoices::INVOICE_ENDPOINT === $endpoint ? (string) $other_readers_order->get_id() : '' ],
			[ My_Account_Invoices::PERIOD_PARAM => $period ]
		);
		$this->assertTrue( is_404() );
		$this->assertFalse( has_action( 'template_redirect', 'redirect_canonical' ) );
	}

	/**
	 * Cases for test_unavailable_documents_are_not_found().
	 *
	 * @return array
	 */
	public function not_found_requests(): array {
		return [
			'another reader\'s invoice' => [ My_Account_Invoices::INVOICE_ENDPOINT, '' ],
			'a future year'             => [ My_Account_Invoices::STATEMENT_ENDPOINT, '2999' ],
			'not a period'              => [ My_Account_Invoices::STATEMENT_ENDPOINT, 'last-year' ],
		];
	}

	/**
	 * Statements are on by default. While the publisher offers none, readers get no
	 * Billing history section, and the statement page sends them to Donations.
	 */
	public function test_statements_off_hides_billing_history_and_statement_page() {
		add_action( My_Account_Invoices::BILLING_HISTORY_ACTION, [ My_Account_Invoices::class, 'render_billing_history' ] );
		$this->create_order( [] );
		wp_set_current_user( $this->reader_id );
		$this->assertTrue( My_Account_Invoices::offers_statements() );
		$this->assertTrue( My_Account_Invoices::get_settings()['statements'] );

		My_Account_Invoices::update_settings( [ 'statements' => false ] );
		$this->assertFalse( My_Account_Invoices::offers_statements() );
		$this->assertSame( '', self::render_billing_history() );

		update_user_meta( $this->reader_id, Reader_Activation::READER, true );
		update_user_meta( $this->reader_id, Reader_Activation::EMAIL_VERIFIED, true );
		add_filter(
			'allowed_redirect_hosts',
			function( $hosts ) {
				return array_merge( $hosts, [ wp_parse_url( wc_get_page_permalink( 'myaccount' ), PHP_URL_HOST ) ] );
			}
		);
		// phpcs:disable WordPressVIPMinimum.Hooks.AlwaysReturnInFilter.TerminatingInsteadOfReturn, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stands in for the redirect and the exit after it.
		add_filter(
			'wp_redirect',
			function( $location ) {
				throw new RuntimeException( $location );
			}
		);
		// phpcs:enable
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( wc_get_endpoint_url( My_Account_Donations::get_host_endpoint(), '', wc_get_page_permalink( 'myaccount' ) ) );
		$this->request_document( [ My_Account_Invoices::STATEMENT_ENDPOINT => '' ], [ My_Account_Invoices::PERIOD_PARAM => 'all' ] );
	}

	/**
	 * Turning statements off leaves invoices alone: the order action, the row link, the
	 * invoice itself, and the 404 for an invoice the reader can't view.
	 */
	public function test_statements_off_keeps_invoices() {
		My_Account_Invoices::update_settings( [ 'statements' => false ] );
		update_user_meta( $this->reader_id, Reader_Activation::READER, true );
		update_user_meta( $this->reader_id, Reader_Activation::EMAIL_VERIFIED, true );
		$order               = $this->create_order( [] );
		$other_readers_order = $this->create_order( [ 'customer_id' => $this->other_reader_id ] );
		wp_set_current_user( $this->reader_id );

		$this->assertSame( $order, My_Account_Invoices::get_viewable_order( $order->get_id() ) );
		$this->assertSame( My_Account_Invoices::get_invoice_url( $order ), My_Account_Invoices::add_invoice_action( [], $order )[ My_Account_Invoices::INVOICE_ENDPOINT ]['url'] );
		$this->assertSame( My_Account_Invoices::get_invoice_url( $order ), My_Account_Invoices::get_row_invoice_url( $order ) );
		$this->assertStringContainsString( '<h1 class="newspack-billing-document__title">Invoice</h1>', My_Account_Invoices::render_invoice( $this->create_invoice_order( [] ) ) );

		$this->request_document( [ My_Account_Invoices::INVOICE_ENDPOINT => (string) $other_readers_order->get_id() ] );
		$this->assertTrue( is_404() );
	}

	/**
	 * Only "all" and four-digit years up to the current one are statement periods.
	 */
	public function test_sanitize_period() {
		$this->assertSame( 'all', My_Account_Invoices::sanitize_period( 'all' ) );
		$this->assertSame( '2025', My_Account_Invoices::sanitize_period( '2025' ) );
		$this->assertNull( My_Account_Invoices::sanitize_period( '25' ) );
		$this->assertNull( My_Account_Invoices::sanitize_period( '2025<script>' ) );
		$this->assertNull( My_Account_Invoices::sanitize_period( [ '2025' ] ) );
		$this->assertSame( wp_date( 'Y' ), My_Account_Invoices::sanitize_period( wp_date( 'Y' ) ) );
		$this->assertNull( My_Account_Invoices::sanitize_period( (string) ( (int) wp_date( 'Y' ) + 1 ) ) );
	}

	/**
	 * The footer is saved sanitized, and printed safely at the bottom of the page.
	 */
	public function test_footer_saved_and_output_safely() {
		$this->assertSame( '', My_Account_Invoices::get_settings()['footer'] );

		My_Account_Invoices::update_settings( [ 'footer' => '<strong>Tax ID 12-3456789</strong><script>alert(1)</script><a href="#" onclick="alert(2)">Terms</a>' ] );
		$stored = get_option( My_Account_Invoices::FOOTER_OPTION );
		$this->assertStringContainsString( '<strong>Tax ID 12-3456789</strong>', $stored );
		$this->assertStringNotContainsString( '<script', $stored );
		$this->assertStringNotContainsString( 'onclick', $stored );

		update_option( My_Account_Invoices::FOOTER_OPTION, '<p>No goods or services were provided.</p><script>alert(3)</script>' );
		$this->assertStringNotContainsString( '<script', get_option( My_Account_Invoices::FOOTER_OPTION ) );

		wp_set_current_user( $this->reader_id );
		$html = My_Account_Invoices::render_statement( $this->reader_id, '2025' );
		$this->assertStringContainsString( 'newspack-billing-document__footer', $html );
		$this->assertStringContainsString( 'No goods or services were provided.', $html );
		$this->assertStringNotContainsString( '<script>alert(3)', $html );
	}

	/**
	 * Without a footer, the page has no footer.
	 */
	public function test_no_footer_by_default() {
		wp_set_current_user( $this->reader_id );
		$this->assertStringNotContainsString( 'newspack-billing-document__footer', My_Account_Invoices::render_statement( $this->reader_id, 'all' ) );
	}
}
