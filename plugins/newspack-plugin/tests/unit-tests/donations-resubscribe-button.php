<?php
/**
 * Tests the checkout button text when restarting a canceled donation.
 *
 * @package Newspack\Tests
 */

use Newspack\WooCommerce_Products;

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Test file mixes a WooCommerce Subscriptions stub with the test class.

require_once __DIR__ . '/../mocks/wc-mocks.php';

/**
 * Checkout button text for resubscribe carts. Runs in separate processes, since the
 * WC() and wcs_cart_contains_resubscribe() stubs would leak into other suites.
 *
 * @group donations
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Newspack_Test_Donations_Resubscribe_Button extends WP_UnitTestCase {
	/**
	 * Load the stubs, inside the separate process.
	 */
	public function set_up() {
		parent::set_up();
		require_once __DIR__ . '/../mocks/wc-cart-global-mock.php';
		if ( ! function_exists( 'wcs_cart_contains_resubscribe' ) ) {
			/**
			 * Stub for WooCommerce Subscriptions' wcs_cart_contains_resubscribe().
			 *
			 * @return array|false
			 */
			function wcs_cart_contains_resubscribe() {
				return $GLOBALS['newspack_test_resubscribe'] ?? false;
			}
		}
		$GLOBALS['newspack_test_resubscribe'] = false;
		global $products_database;
		$products_database = [];
	}

	/**
	 * Put products in the cart, as WooCommerce Subscriptions would for a resubscribe.
	 *
	 * @param bool $donation         Whether the first product is a donation.
	 * @param bool $resubscribe      Whether the first product restarts a canceled subscription.
	 * @param bool $another_donation Whether a second, new donation is in the cart too.
	 */
	private function fill_cart( bool $donation, bool $resubscribe, bool $another_donation = false ): void {
		$this->make_product( 9101, $donation );
		$item  = [ 'product_id' => 9101 ];
		$items = [ 'line' => $item ];
		if ( $another_donation ) {
			$this->make_product( 9102, true );
			$items['other'] = [ 'product_id' => 9102 ];
		}
		WC()->cart                            = new WC_Cart( $items );
		$GLOBALS['newspack_test_resubscribe'] = $resubscribe ? $item : false;
	}

	/**
	 * Create a product.
	 *
	 * @param int  $id       Product ID.
	 * @param bool $donation Whether it's a donation.
	 */
	private function make_product( int $id, bool $donation ): void {
		wc_create_mock_product(
			[
				'id'   => $id,
				'name' => 'Product ' . $id,
			]
		);
		if ( $donation ) {
			update_post_meta( $id, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		}
	}

	/**
	 * Stand in for WooCommerce Subscriptions, which labels any resubscribe cart
	 * "Resubscribe" at priority 15.
	 */
	private function label_resubscribe_carts(): void {
		add_filter(
			'woocommerce_order_button_text',
			fn( $text ) => false !== wcs_cart_contains_resubscribe() ? 'Resubscribe' : $text,
			15
		);
	}

	/**
	 * Restarting a canceled donation reads "Restart donation", replacing "Resubscribe".
	 */
	public function test_restarting_a_donation_reads_restart_donation() {
		$this->label_resubscribe_carts();
		$this->fill_cart( true, true );
		$this->assertSame( 'Restart donation', apply_filters( 'woocommerce_order_button_text', 'Place order' ) );
	}

	/**
	 * A regular subscription keeps WooCommerce Subscriptions' "Resubscribe", even with a
	 * new donation in the same cart.
	 */
	public function test_resubscribing_to_a_subscription_keeps_resubscribe() {
		$this->label_resubscribe_carts();
		$this->fill_cart( false, true, true );
		$this->assertSame( 'Resubscribe', apply_filters( 'woocommerce_order_button_text', 'Place order' ) );
	}

	/**
	 * A new donation keeps "Donate now".
	 */
	public function test_new_donation_keeps_donate_now() {
		$this->fill_cart( true, false );
		$this->assertSame( 'Donate now', apply_filters( 'woocommerce_order_button_text', 'Place order' ) );
	}
}
