<?php
/**
 * Tests for where links to a reader's orders lead in My Account.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account_Donations;
use Newspack\My_Account_Invoices;
use Newspack\My_Account_UI_V1;
use Newspack\Reader_Activation;
use Newspack\WooCommerce_Products;

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Test file mixes WooCommerce stubs with the test class.

require_once __DIR__ . '/../../mocks/wc-mocks.php';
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

/**
 * A donation or subscription payment opens its invoice, and its order page sends its
 * owner on to the invoice, the page to pay, or the subscription or section it belongs
 * to. Any other order, such as a shop product, keeps its order page.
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
	 * as WooCommerce does, give each account endpoint its own URL, and let redirects
	 * reach the stubbed hosts.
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
			'newspack_test_wc_account_url',
			function( $url, $endpoint ) {
				return $url . '/' . $endpoint . '/';
			},
			10,
			2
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
		$opens_invoice          = new ReflectionProperty( My_Account_Invoices::class, 'opens_invoice' );
		$opens_invoice->setAccessible( true );
		$opens_invoice->setValue( null, [] );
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
				'items'        => $data['items'] ?? [ new WC_Order_Item_Product( [ 'product_id' => $data['product_id'] ] ) ],
			]
		);
	}

	/**
	 * Create a one-off donation.
	 *
	 * @param array $data Order data, as create_order() takes it.
	 * @return WC_Order
	 */
	private function create_donation( array $data = [] ): WC_Order {
		return $this->create_order( array_merge( [ 'product_id' => $this->donation_product_id ], $data ) );
	}

	/**
	 * Create a renewal payment for a reader's subscription.
	 *
	 * @param string $status    Order status.
	 * @param string $date_paid Payment date, or an empty string when unpaid.
	 * @return WC_Order
	 */
	private function create_renewal( string $status, string $date_paid = '2025-06-01 12:00:00' ): WC_Order {
		$subscription = wcs_create_subscription(
			[
				'id'             => 5000,
				'customer_id'    => $this->reader_id,
				'status'         => 'active',
				'view_order_url' => 'https://example.test/my-account/view-subscription/5000/',
			]
		);
		$renewal = wcs_create_renewal_order( $subscription );
		$renewal->data['status']    = $status;
		$renewal->data['total']     = 10;
		$renewal->data['date_paid'] = $date_paid;
		return $renewal;
	}

	/**
	 * Request an order's page as a reader and return where it redirects.
	 *
	 * @param int      $order_id Order ID.
	 * @param int|null $user_id  Reader, the order's owner by default.
	 * @return string|null The redirect's location, or null when there is none.
	 */
	private function follow_view_order( int $order_id, ?int $user_id = null ): ?string {
		global $wp;
		$GLOBALS['newspack_test_is_account_page'] = true;
		$wp->query_vars                           = [ 'view-order' => (string) $order_id ];
		wp_set_current_user( $user_id ?? $this->reader_id );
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
	 * Links to a paid donation's or subscription payment's page lead to its invoice,
	 * whoever is signed in, as when an email is sent. Links to an unpaid one, and to any
	 * other order, keep the order page's URL.
	 */
	public function test_view_order_url_points_paid_donations_and_subscription_payments_at_their_invoice() {
		add_filter( 'woocommerce_get_view_order_url', [ My_Account_Invoices::class, 'filter_view_order_url' ], 10, 2 );
		wp_set_current_user( 0 );

		foreach ( [ 'completed', 'processing', 'refunded' ] as $status ) {
			$donation = $this->create_donation( [ 'status' => $status ] );
			$this->assertSame( My_Account_Invoices::get_invoice_url( $donation ), $donation->get_view_order_url(), $status );
		}
		$renewal = $this->create_renewal( 'completed' );
		$this->assertSame( My_Account_Invoices::get_invoice_url( $renewal ), $renewal->get_view_order_url() );

		$unpaid = $this->create_donation(
			[
				'status'    => 'failed',
				'date_paid' => '',
			]
		);
		$this->assertSame( 'https://example.test/my-account/view-order/' . $unpaid->get_id(), $unpaid->get_view_order_url() );

		$product_order = $this->create_order();
		$this->assertSame( 'https://example.test/my-account/view-order/' . $product_order->get_id(), $product_order->get_view_order_url() );
	}

	/**
	 * A reader's paid donation or subscription payment's page redirects to its invoice.
	 */
	public function test_own_paid_donation_and_renewal_redirect_to_their_invoice() {
		$donation = $this->create_donation();
		$this->assertSame( My_Account_Invoices::get_invoice_url( $donation ), $this->follow_view_order( $donation->get_id() ) );

		$renewal = $this->create_renewal( 'completed' );
		$this->assertSame( My_Account_Invoices::get_invoice_url( $renewal ), $this->follow_view_order( $renewal->get_id() ) );
	}

	/**
	 * A donation or subscription payment awaiting payment redirects to the page to pay for it.
	 */
	public function test_unpaid_payment_needing_payment_redirects_to_pay() {
		$donation = $this->create_donation(
			[
				'status'    => 'pending',
				'date_paid' => '',
			]
		);
		$this->assertSame( $donation->get_checkout_payment_url(), $this->follow_view_order( $donation->get_id() ) );

		$renewal = $this->create_renewal( 'failed', '' );
		$this->assertSame( $renewal->get_checkout_payment_url(), $this->follow_view_order( $renewal->get_id() ) );
	}

	/**
	 * A reader whose account is locked until they verify their email goes back to My
	 * Account, not to the page to pay.
	 */
	public function test_locked_reader_is_sent_to_my_account() {
		update_user_meta( $this->reader_id, Reader_Activation::READER, true );
		$donation = $this->create_donation(
			[
				'status'    => 'pending',
				'date_paid' => '',
			]
		);
		$this->assertSame( wc_get_page_permalink( 'myaccount' ), $this->follow_view_order( $donation->get_id() ) );
	}

	/**
	 * A payment with nothing to open or pay redirects to its subscription's page, or to the
	 * Donations page when it has no subscription.
	 */
	public function test_payment_without_invoice_or_amount_due_redirects_to_where_it_belongs() {
		$renewal = $this->create_renewal( 'cancelled', '' );
		$this->assertSame( 'https://example.test/my-account/view-subscription/5000/', $this->follow_view_order( $renewal->get_id() ) );

		$donation = $this->create_donation(
			[
				'status'    => 'cancelled',
				'date_paid' => '',
			]
		);
		$this->assertSame( 'https://example.com/my-account/' . My_Account_Donations::get_host_endpoint() . '/', $this->follow_view_order( $donation->get_id() ) );
	}

	/**
	 * Any other order, such as a shop product, keeps WooCommerce's order page.
	 */
	public function test_other_orders_keep_their_order_page() {
		foreach ( [ 'completed', 'pending', 'cancelled' ] as $status ) {
			$product_order = $this->create_order( [ 'status' => $status ] );
			$this->assertNull( $this->follow_view_order( $product_order->get_id() ), $status );
			$this->assertFalse( is_404(), $status );
		}
	}

	/**
	 * An order that buys a shop product alongside a donation keeps its order page, as it
	 * stays on the Orders page: its total is not all a donation.
	 */
	public function test_mixed_donation_and_product_order_keeps_its_order_page() {
		add_filter( 'woocommerce_get_view_order_url', [ My_Account_Invoices::class, 'filter_view_order_url' ], 10, 2 );
		$mixed = $this->create_order(
			[
				'items' => [
					new WC_Order_Item_Product( [ 'product_id' => $this->donation_product_id ] ),
					new WC_Order_Item_Product( [ 'product_id' => $this->other_product_id ] ),
				],
			]
		);

		$this->assertFalse( My_Account_Invoices::opens_invoice( $mixed ) );
		$this->assertSame( 'https://example.test/my-account/view-order/' . $mixed->get_id(), $mixed->get_view_order_url() );
		$this->assertNull( $this->follow_view_order( $mixed->get_id() ) );
		$this->assertFalse( is_404() );
	}

	/**
	 * Whether an order opens its invoice is worked out once per order, and again once the
	 * order changes.
	 */
	public function test_opens_invoice_is_worked_out_again_when_the_order_changes() {
		$order = $this->create_donation();
		$this->assertTrue( My_Account_Invoices::opens_invoice( $order ) );

		$order->data['items'][] = new WC_Order_Item_Product( [ 'product_id' => $this->other_product_id ] );
		$this->assertTrue( My_Account_Invoices::opens_invoice( $order ) );

		My_Account_Invoices::flush_statement_cache( $order->get_id(), $order );
		$this->assertFalse( My_Account_Invoices::opens_invoice( $order ) );
	}

	/**
	 * A plugin can keep the order page for a payment it adds its own details to, as
	 * Newspack Listings does for a listing subscription.
	 */
	public function test_filter_keeps_the_order_page() {
		add_filter( 'woocommerce_get_view_order_url', [ My_Account_Invoices::class, 'filter_view_order_url' ], 10, 2 );
		add_filter( 'newspack_my_account_order_opens_invoice', '__return_false' );
		$renewal = $this->create_renewal( 'completed' );

		$this->assertFalse( My_Account_Invoices::opens_invoice( $renewal ) );
		$this->assertSame( 'https://example.test/my-account/view-order/' . $renewal->get_id(), $renewal->get_view_order_url() );
		$this->assertNull( $this->follow_view_order( $renewal->get_id() ) );
		$this->assertFalse( is_404() );
		$this->assertStringContainsString( 'aria-label="View order number ' . $renewal->get_order_number() . '"', self::render_number( $renewal ) );
	}

	/**
	 * Someone else's donation answers with a 404 and no redirect, so nothing about it leaks,
	 * even for a visitor WooCommerce lets view it, as it does a group member.
	 */
	public function test_someone_elses_payment_is_not_found() {
		$donation = $this->create_donation( [ 'customer_id' => $this->other_reader_id ] );
		$this->assertNull( $this->follow_view_order( $donation->get_id() ) );
		$this->assertTrue( is_404() );

		$GLOBALS['wp_query']->init();
		add_filter(
			'map_meta_cap',
			function( $caps, $cap, $user_id, $args ) use ( $donation ) {
				return 'view_order' === $cap && (int) ( $args[0] ?? 0 ) === $donation->get_id() && (int) $user_id === $this->reader_id ? [ 'read' ] : $caps;
			},
			20,
			4
		);
		wp_set_current_user( $this->reader_id );
		$this->assertTrue( current_user_can( 'view_order', $donation->get_id() ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's meta capability.
		$this->assertNull( $this->follow_view_order( $donation->get_id() ) );
		$this->assertTrue( is_404() );
	}

	/**
	 * A reader's own subscription opened through the order page goes to the subscription's page.
	 */
	public function test_own_subscription_redirects_to_its_page() {
		$subscription = wcs_create_subscription(
			[
				'id'             => 5001,
				'customer_id'    => $this->reader_id,
				'status'         => 'active',
				'view_order_url' => 'https://example.test/my-account/view-subscription/5001/',
			]
		);
		$this->assertSame( 'https://example.test/my-account/view-subscription/5001/', $this->follow_view_order( $subscription->get_id() ) );
	}

	/**
	 * A signed-out visitor gets WooCommerce's sign-in form, and nothing changes without
	 * the My Account UI invoices build on.
	 */
	public function test_signed_out_and_core_my_account_are_left_alone() {
		$donation = $this->create_donation();
		$this->assertNull( $this->follow_view_order( $donation->get_id(), 0 ) );
		$this->assertFalse( is_404() );

		add_filter(
			'newspack_my_account_version',
			function() {
				return '0.0.0';
			}
		);
		$this->assertNull( $this->follow_view_order( $donation->get_id() ) );
		$this->assertFalse( is_404() );
	}

	/**
	 * A paid payment's number opens its invoice in a new tab and says so, and an unpaid
	 * one's is plain text, leaving "Pay now" as the row's one link. Any other order's
	 * number opens its order page.
	 */
	public function test_order_number_opens_the_invoice_only_for_paid_payments() {
		wp_set_current_user( $this->reader_id );
		$renewal = $this->create_renewal( 'completed' );
		$html    = self::render_number( $renewal );
		$this->assertStringContainsString( 'href="' . My_Account_Invoices::get_invoice_url( $renewal ) . '" target="_blank" rel="noopener"', $html );
		$this->assertStringContainsString( 'aria-label="View invoice for order number ' . $renewal->get_order_number() . ' (opens in a new tab)"', $html );

		$failed = $this->create_donation(
			[
				'status'    => 'failed',
				'date_paid' => '',
			]
		);
		$this->assertSame( '#' . $failed->get_order_number(), trim( self::render_number( $failed ) ) );

		$product_order = $this->create_order();
		$html          = self::render_number( $product_order );
		$this->assertStringContainsString( 'href="' . $product_order->get_view_order_url() . '" aria-label="View order number ' . $product_order->get_order_number() . '"', $html );
		$this->assertStringNotContainsString( 'target=', $html );
	}

	/**
	 * On the Donations page, a paid one-off donation's date opens its invoice in a new tab;
	 * an unpaid one's date is plain text beside its "Pay now" link.
	 */
	public function test_one_off_donation_rows_open_the_invoice() {
		wp_set_current_user( $this->reader_id );
		$paid   = $this->create_donation();
		$failed = $this->create_donation(
			[
				'status'    => 'failed',
				'date_paid' => '',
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
