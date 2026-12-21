<?php
/**
 * Tests the checkout button text when restarting a canceled donation.
 *
 * @package Newspack\Tests
 */

use Newspack\Donations;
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
	 * Put one product in the cart.
	 *
	 * @param bool $donation    Whether the product is a donation.
	 * @param bool $resubscribe Whether the cart restarts a canceled subscription.
	 */
	private function fill_cart( bool $donation, bool $resubscribe ): void {
		wc_create_mock_product(
			[
				'id'   => 9101,
				'name' => 'Monthly',
			]
		);
		if ( $donation ) {
			update_post_meta( 9101, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		}
		$item                                 = [ 'product_id' => 9101 ];
		WC()->cart                            = new WC_Cart( [ 'line' => $item ] );
		$GLOBALS['newspack_test_resubscribe'] = $resubscribe ? $item : false;
	}

	/**
	 * Restarting a canceled donation reads "Restart donation", replacing "Resubscribe".
	 */
	public function test_restarting_a_donation_reads_restart_donation() {
		$this->fill_cart( true, true );
		$this->assertSame( 'Restart donation', apply_filters( 'woocommerce_order_button_text', 'Place order' ) );
		$this->assertSame( 'Restart donation', Donations::resubscribe_order_button_text( 'Resubscribe' ) );
	}

	/**
	 * A regular subscription keeps WooCommerce Subscriptions' "Resubscribe".
	 */
	public function test_resubscribing_to_a_subscription_keeps_resubscribe() {
		$this->fill_cart( false, true );
		$this->assertSame( 'Resubscribe', Donations::resubscribe_order_button_text( 'Resubscribe' ) );
	}

	/**
	 * A new donation keeps "Donate now".
	 */
	public function test_new_donation_keeps_donate_now() {
		$this->fill_cart( true, false );
		$this->assertSame( 'Donate now', apply_filters( 'woocommerce_order_button_text', 'Place order' ) );
	}
}
