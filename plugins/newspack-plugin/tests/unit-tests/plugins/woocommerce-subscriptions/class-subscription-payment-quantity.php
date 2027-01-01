<?php
/**
 * Tests for the quantity of a payment for an existing subscription.
 *
 * @package Newspack\Tests
 */

use Newspack\Subscription_Payment_Quantity;

require_once __DIR__ . '/../../../mocks/wc-mocks.php';

/**
 * Covers the block cart, through the Store API's quantity filters, and the classic cart,
 * through its update validation.
 *
 * @group WooCommerce_Subscriptions_Integration
 */
class Newspack_Test_Subscription_Payment_Quantity extends WP_UnitTestCase {
	/**
	 * Register the callbacks under test.
	 */
	public function set_up() {
		parent::set_up();
		Subscription_Payment_Quantity::add_filters();
		wc_mocks_reset_notices();
	}

	/**
	 * Lowering the seats of a renewal would lower the bill and leave the subscription with
	 * all of them, whether the plan or the reader sets the price.
	 *
	 * @dataProvider payments
	 *
	 * @param array $payment Cart item that pays for an existing subscription.
	 */
	public function test_the_quantity_of_a_payment_cannot_be_changed_in_the_cart( $payment ) {
		global $wc_mock_notices;
		$product = new WC_Product( [ 'id' => 7 ] );
		foreach ( [ 'minimum', 'maximum' ] as $limit ) {
			$this->assertSame( 14, apply_filters( "woocommerce_store_api_product_quantity_$limit", 1, $product, $payment ), $limit );
		}
		$this->assertFalse( apply_filters( 'woocommerce_store_api_product_quantity_editable', true, $product, $payment ) );
		$this->assertFalse( Subscription_Payment_Quantity::validate_cart_update( true, 'item', $payment, 1 ) );
		$this->assertFalse( Subscription_Payment_Quantity::validate_cart_update( true, 'item', $payment, 15 ) );
		$this->assertNotEmpty( $wc_mock_notices );
	}

	/**
	 * A reader can still remove a payment from the cart, or keep its quantity.
	 *
	 * @dataProvider payments
	 *
	 * @param array $payment Cart item that pays for an existing subscription.
	 */
	public function test_a_payment_can_be_removed_from_the_cart( $payment ) {
		global $wc_mock_notices;
		$this->assertTrue( Subscription_Payment_Quantity::validate_cart_update( true, 'item', $payment, 0 ) );
		$this->assertTrue( Subscription_Payment_Quantity::validate_cart_update( true, 'item', $payment, 14 ) );
		$this->assertEmpty( $wc_mock_notices );
	}

	/**
	 * Data provider: a payment of each kind for 14 seats, with and without a name-your-price price.
	 *
	 * @return array[]
	 */
	public function payments() {
		$payments = [];
		foreach ( [ 'subscription_renewal', 'subscription_resubscribe', 'subscription_initial_payment' ] as $key ) {
			$payment = [
				$key       => [ 'subscription_id' => 1 ],
				'quantity' => 14,
			];

			$payments[ $key ]                    = [ $payment ];
			$payments[ "$key, name your price" ] = [ $payment + [ 'nyp' => 78.57 ] ];
		}
		return $payments;
	}

	/**
	 * A purchase keeps its own quantity limits, in the cart and on the product page.
	 */
	public function test_a_purchase_keeps_its_quantity_limits() {
		$purchase = [ 'quantity' => 14 ];
		$product  = new WC_Product( [ 'id' => 7 ] );
		$this->assertSame( 1, apply_filters( 'woocommerce_store_api_product_quantity_minimum', 1, $product, $purchase ) );
		$this->assertSame( 9999, apply_filters( 'woocommerce_store_api_product_quantity_maximum', 9999, $product, $purchase ) );
		$this->assertTrue( apply_filters( 'woocommerce_store_api_product_quantity_editable', true, $product, $purchase ) );
		$this->assertTrue( Subscription_Payment_Quantity::validate_cart_update( true, 'item', $purchase, 1 ) );
		$this->assertSame( 1, apply_filters( 'woocommerce_store_api_product_quantity_minimum', 1, $product ) );
	}
}
