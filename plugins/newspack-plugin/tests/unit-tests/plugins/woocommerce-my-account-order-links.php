<?php
/**
 * Tests for where links to a reader's orders lead in My Account.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account_Invoices;
use Newspack\My_Account_UI_V1;
use Newspack\WooCommerce_Products;

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Test file mixes WooCommerce stubs with the test class.

require_once __DIR__ . '/../../mocks/wc-mocks.php';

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

if ( ! function_exists( 'wc_get_account_orders_actions' ) ) {
	/**
	 * Stub for WooCommerce wc_get_account_orders_actions(): Pay for an order awaiting
	 * payment, View for every order, then the filter plugins use to change them.
	 *
	 * @param WC_Order $order Order.
	 * @return array[]
	 */
	function wc_get_account_orders_actions( $order ) {
		$actions = [];
		if ( $order->needs_payment() ) {
			$actions['pay'] = [
				'url'  => $order->get_checkout_payment_url(),
				'name' => 'Pay',
			];
		}
		$actions['view'] = [
			'url'  => $order->get_view_order_url(),
			'name' => 'View',
		];
		return apply_filters( 'woocommerce_my_account_my_orders_actions', $actions, $order );
	}
}

if ( ! function_exists( 'wc_get_account_endpoint_url' ) ) {
	/**
	 * Stub for WooCommerce wc_get_account_endpoint_url().
	 *
	 * @param string $endpoint Endpoint.
	 * @return string
	 */
	function wc_get_account_endpoint_url( $endpoint ) {
		return 'https://example.test/my-account/' . $endpoint . '/';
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
		return ucfirst( str_replace( 'wc-', '', $status ) );
	}
}

/**
 * A paid order opens its invoice; WooCommerce's order page sends its owner on to the
 * invoice, the page to pay, or the subscription or section the order belongs to.
 *
 * Runs in separate processes so the WooCommerce stubs stay out of other suites.
 *
 * @group My_Account_Order_Links
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Newspack_Test_My_Account_Order_Links extends WP_UnitTestCase {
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
	private $donation_product_id;

	/**
	 * Product that isn't a donation.
	 *
	 * @var int
	 */
	private $other_product_id;

	/**
	 * Set up readers and products, grant view_order to an order's or subscription's owner
	 * as WooCommerce does, and let redirects reach the stubbed hosts.
	 */
	public function set_up() {
		parent::set_up();
		global $orders_database, $subscriptions_database, $products_database;
		$orders_database        = [];
		$subscriptions_database = [];
		$products_database      = [];

		$this->reader_id       = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$this->other_reader_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );

		$this->donation_product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
		$this->other_product_id    = self::factory()->post->create( [ 'post_type' => 'product' ] );
		update_post_meta( $this->donation_product_id, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );

		add_filter(
			'map_meta_cap',
			function( $caps, $cap, $user_id, $args ) {
				if ( 'view_order' !== $cap ) {
					return $caps;
				}
				$order = wc_get_order( (int) ( $args[0] ?? 0 ) );
				return $order && (int) $order->get_customer_id() === (int) $user_id ? [ 'read' ] : [ 'manage_woocommerce' ];
			},
			10,
			4
		);
		add_filter(
			'allowed_redirect_hosts',
			function( $hosts ) {
				return array_merge( $hosts, [ 'example.com', 'example.test' ] );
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
	}

	/**
	 * Put back the globals the tests change.
	 */
	public function tear_down() {
		global $wp, $orders_database, $subscriptions_database, $products_database;
		unset( $GLOBALS['newspack_test_is_account_page'] );
		$wp->query_vars         = [];
		$orders_database        = [];
		$subscriptions_database = [];
		$products_database      = [];
		parent::tear_down();
	}

	/**
	 * Create an order.
	 *
	 * @param array $data Order data: customer, product, total, status and payment date.
	 * @return WC_Order
	 */
	private function create_order( array $data = [] ): WC_Order {
		$data = array_merge(
			[
				'customer_id' => $this->reader_id,
				'product_id'  => $this->other_product_id,
				'total'       => 10,
				'status'      => 'completed',
				'date_paid'   => '2025-06-01 12:00:00',
			],
			$data
		);
		return new WC_Order(
			[
				'customer_id'  => $data['customer_id'],
				'status'       => $data['status'],
				'total'        => $data['total'],
				'currency'     => 'USD',
				'date_paid'    => $data['date_paid'],
				'date_created' => '2025-06-01 12:00:00',
				'items'        => [ new WC_Order_Item_Product( [ 'product_id' => $data['product_id'] ] ) ],
			]
		);
	}

	/**
	 * Request an order's page as the reader and return where it redirects.
	 *
	 * @param WC_Order $order Order.
	 * @return string|null The redirect's location, or null when there is none.
	 */
	private function follow_view_order( WC_Order $order ): ?string {
		global $wp;
		$GLOBALS['newspack_test_is_account_page'] = true;
		$wp->query_vars                           = [ 'view-order' => (string) $order->get_id() ];
		wp_set_current_user( $this->reader_id );
		try {
			My_Account_Invoices::redirect_view_order();
		} catch ( RuntimeException $redirect ) {
			return $redirect->getMessage();
		}
		return null;
	}

	/**
	 * Render an order's number cell.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private static function render_number( WC_Order $order ): string {
		ob_start();
		My_Account_UI_V1::render_order_number_column( $order );
		return (string) ob_get_clean();
	}

	/**
	 * Links to a paid order's page lead to its invoice, whoever is signed in, as when an
	 * email is sent; links to an order with no invoice keep the order page's URL.
	 */
	public function test_view_order_url_points_paid_orders_at_their_invoice() {
		add_filter( 'woocommerce_get_view_order_url', [ My_Account_Invoices::class, 'filter_view_order_url' ], 10, 2 );
		wp_set_current_user( 0 );

		foreach ( [ 'completed', 'processing', 'refunded' ] as $status ) {
			$order = $this->create_order( [ 'status' => $status ] );
			$this->assertSame( My_Account_Invoices::get_invoice_url( $order ), $order->get_view_order_url(), $status );
		}
		foreach ( [ 'pending', 'failed', 'on-hold', 'cancelled', 'refunded' ] as $status ) {
			$order = $this->create_order(
				[
					'status'    => $status,
					'date_paid' => '',
				]
			);
			$this->assertSame( 'https://example.test/my-account/view-order/' . $order->get_id(), $order->get_view_order_url(), $status );
		}
	}

	/**
	 * A reader's paid order's page redirects to its invoice.
	 */
	public function test_own_paid_order_redirects_to_its_invoice() {
		$order = $this->create_order();
		$this->assertSame( My_Account_Invoices::get_invoice_url( $order ), $this->follow_view_order( $order ) );
	}

	/**
	 * An order awaiting payment redirects to the page to pay for it.
	 */
	public function test_unpaid_order_needing_payment_redirects_to_pay() {
		foreach ( [ 'failed', 'pending' ] as $status ) {
			$order = $this->create_order(
				[
					'status'    => $status,
					'date_paid' => '',
				]
			);
			$this->assertSame( $order->get_checkout_payment_url(), $this->follow_view_order( $order ), $status );
		}
	}

	/**
	 * An order with nothing to open or pay redirects to its subscription's page, or to the
	 * section that lists it when it has no subscription.
	 */
	public function test_order_without_invoice_or_payment_redirects_to_where_it_belongs() {
		$subscription = wcs_create_subscription(
			[
				'id'             => 5000,
				'customer_id'    => $this->reader_id,
				'status'         => 'active',
				'view_order_url' => 'https://example.test/my-account/view-subscription/5000/',
			]
		);
		$renewal = wcs_create_renewal_order( $subscription );
		$renewal->data['status']    = 'cancelled';
		$renewal->data['date_paid'] = '';
		$this->assertSame( $subscription->get_view_order_url(), $this->follow_view_order( $renewal ) );

		$plain = $this->create_order(
			[
				'status'    => 'cancelled',
				'date_paid' => '',
			]
		);
		$this->assertSame( wc_get_account_endpoint_url( 'orders' ), $this->follow_view_order( $plain ) );
	}

	/**
	 * Another reader's order answers with a 404 and no redirect, so nothing about it leaks.
	 */
	public function test_other_readers_order_is_not_found() {
		$order = $this->create_order( [ 'customer_id' => $this->other_reader_id ] );
		$this->assertNull( $this->follow_view_order( $order ) );
		$this->assertTrue( is_404() );
	}

	/**
	 * A signed-out visitor gets WooCommerce's sign-in form, and the redirect leaves the
	 * request alone without the My Account UI invoices build on.
	 */
	public function test_signed_out_and_core_my_account_are_left_alone() {
		global $wp;
		$order                                    = $this->create_order();
		$GLOBALS['newspack_test_is_account_page'] = true;
		$wp->query_vars                           = [ 'view-order' => (string) $order->get_id() ];
		wp_set_current_user( 0 );
		My_Account_Invoices::redirect_view_order();
		$this->assertFalse( is_404() );

		add_filter(
			'newspack_my_account_version',
			function() {
				return '0.0.0';
			}
		);
		wp_set_current_user( $this->reader_id );
		My_Account_Invoices::redirect_view_order();
		$this->assertFalse( is_404() );
	}

	/**
	 * A paid order's number opens its invoice in a new tab and says so; any other order's
	 * number is plain text, leaving "Pay now" as the row's one link.
	 */
	public function test_order_number_opens_the_invoice_only_when_there_is_one() {
		wp_set_current_user( $this->reader_id );
		$paid = $this->create_order();
		$html = self::render_number( $paid );
		$this->assertStringContainsString( 'href="' . My_Account_Invoices::get_invoice_url( $paid ) . '" target="_blank" rel="noopener"', $html );
		$this->assertStringContainsString( 'aria-label="View invoice for order number ' . $paid->get_order_number() . ' (opens in a new tab)"', $html );

		$failed = $this->create_order(
			[
				'status'    => 'failed',
				'date_paid' => '',
			]
		);
		$this->assertSame( '#' . $failed->get_order_number(), trim( self::render_number( $failed ) ) );

		$others = $this->create_order( [ 'customer_id' => $this->other_reader_id ] );
		$this->assertStringNotContainsString( '<a', self::render_number( $others ) );
	}

	/**
	 * On the Donations page, a paid one-off donation's date opens its invoice in a new tab;
	 * an unpaid one's date is plain text beside its "Pay now" link.
	 */
	public function test_one_off_donation_rows_open_the_invoice() {
		wp_set_current_user( $this->reader_id );
		$paid   = $this->create_order( [ 'product_id' => $this->donation_product_id ] );
		$failed = $this->create_order(
			[
				'product_id' => $this->donation_product_id,
				'status'     => 'failed',
				'date_paid'  => '',
			]
		);

		$recurring_donations = [];
		$previous_donations  = [ $paid, $failed ];
		$current_page        = 1;
		$max_num_pages       = 1;
		ob_start();
		include NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/my-donations.php';
		$html = (string) ob_get_clean();

		$this->assertSame( 1, preg_match_all( '#<a href="[^"]*/invoice/[^"]*" target="_blank" rel="noopener" aria-label="View invoice for donation from [^"]+ \(opens in a new tab\)"#', $html ) );
		$this->assertStringContainsString( 'href="' . My_Account_Invoices::get_invoice_url( $paid ) . '"', $html );
		$this->assertStringContainsString( 'href="' . esc_url( $failed->get_checkout_payment_url() ) . '"', $html );
		$this->assertStringNotContainsString( 'view-order', $html );
	}
}
