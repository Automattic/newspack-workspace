<?php
/**
 * Tests for paying a name-your-price subscription outside the product's current price limits.
 *
 * @package Newspack\Tests
 */

use Newspack\Name_Your_Price_Payments;

require_once __DIR__ . '/../../../mocks/wc-mocks.php';

/**
 * Name Your Price reads its limits and the requested price through filters, inside
 * callbacks it registers at priority 5. These tests stand in for those callbacks, so
 * they cover which cart items the limits apply to and where a price can come from.
 *
 * @group WooCommerce_Subscriptions_Integration
 */
class Newspack_Test_Name_Your_Price_Payments extends WP_UnitTestCase {
	/**
	 * The cart item keys WooCommerce Subscriptions sets when it takes a payment for
	 * an existing subscription.
	 */
	const PAYMENT_KEYS = [ 'subscription_renewal', 'subscription_resubscribe', 'subscription_initial_payment' ];

	/**
	 * Register the callbacks under test, and the stand-ins for Name Your Price.
	 */
	public function set_up() {
		parent::set_up();
		Name_Your_Price_Payments::add_filters();
		add_filter( 'woocommerce_add_to_cart_validation', [ $this, 'validate_like_name_your_price' ], 5, 6 );
		add_filter( 'woocommerce_add_cart_item_data', [ $this, 'read_requested_price_like_name_your_price' ], 5 );
	}

	/**
	 * Stand-in for WC_Name_Your_Price_Cart::validate_add_cart_item().
	 *
	 * @param bool  $passed         Whether the item passed so far.
	 * @param int   $product_id     Product ID.
	 * @param int   $quantity       Quantity.
	 * @param int   $variation_id   Variation ID.
	 * @param array $variations     Variation attributes.
	 * @param array $cart_item_data Cart item data.
	 * @return bool
	 */
	public function validate_like_name_your_price( $passed, $product_id, $quantity, $variation_id = 0, $variations = [], $cart_item_data = [] ) {
		return $passed && $this->is_within_limits( $cart_item_data['nyp'], new WC_Product( [ 'id' => $product_id ] ) );
	}

	/**
	 * Stand-in for WC_Name_Your_Price_Cart::add_cart_item_data() before 4.0, where a
	 * price in the request replaces the one the cart item already has.
	 *
	 * @param array $cart_item_data Cart item data.
	 * @return array
	 */
	public function read_requested_price_like_name_your_price( $cart_item_data ) {
		$requested_price = apply_filters( 'wc_nyp_get_posted_price', '15', null, '' );
		if ( $requested_price ) {
			$cart_item_data['nyp'] = (float) $requested_price;
		}
		return $cart_item_data;
	}

	/**
	 * Whether a price is within a 10 to 20 range, as filtered.
	 *
	 * @param float      $price   Price.
	 * @param WC_Product $product Product.
	 * @return bool
	 */
	private function is_within_limits( $price, $product ) {
		$minimum = apply_filters( 'wc_nyp_raw_minimum_price', '10', $product->get_id(), $product );
		$maximum = apply_filters( 'wc_nyp_raw_maximum_price', '20', $product->get_id(), $product );
		return ( ! $minimum || $price >= $minimum ) && ( ! $maximum || $price <= $maximum );
	}

	/**
	 * A subscription's own price goes in the cart whatever the limits are now, and the
	 * exemption ends with that item: a purchase added next is held to the limits.
	 */
	public function test_only_a_subscription_payment_is_added_outside_the_limits() {
		foreach ( self::PAYMENT_KEYS as $key ) {
			foreach ( [ 5.0, 50.0 ] as $price ) {
				$payment = [
					$key  => [ 'subscription_id' => 1 ],
					'nyp' => $price,
				];
				$this->assertTrue( apply_filters( 'woocommerce_add_to_cart_validation', true, 7, 1, 0, [], $payment ), "$key at $price" );
				$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, 7, 1, 0, [], [ 'nyp' => $price ] ), "Purchase at $price after $key" );
			}
		}
	}

	/**
	 * A price in the request must not replace the subscription's own, or a reader could
	 * edit the payment link and pay less. A purchase still takes its price from there.
	 */
	public function test_a_requested_price_does_not_change_a_subscription_payment() {
		$payment = [
			'subscription_renewal' => [ 'subscription_id' => 1 ],
			'nyp'                  => 50.0,
		];
		$this->assertSame( 50.0, apply_filters( 'woocommerce_add_cart_item_data', $payment, 7, 0, 1 )['nyp'] );
		$this->assertSame( 15.0, apply_filters( 'woocommerce_add_cart_item_data', [], 7, 0, 1 )['nyp'] );
	}

	/**
	 * A payment costs what its line item says, whatever Name Your Price 4.0 answers: here
	 * a price stored at checkout, before staff edited the line item.
	 *
	 * @dataProvider line_item_prices
	 *
	 * @param float $tax                Tax on the line.
	 * @param bool  $prices_include_tax Whether the order's prices include tax.
	 * @param bool  $is_taxable         Whether the product is taxable.
	 * @param float $expected_total     Expected price of all 14 seats.
	 */
	public function test_a_payment_takes_its_price_from_the_line_item( $tax, $prices_include_tax, $is_taxable, $expected_total ) {
		$order = $this->stub(
			[
				'get_id'                 => 1,
				'get_prices_include_tax' => $prices_include_tax,
			]
		);
		$nyp   = $this->get_price_of_payment( 'subscription_renewal', $this->line_item( 1100, $tax, $is_taxable ), $order );
		$this->assertEqualsWithDelta( $expected_total, 14 * $nyp, 0.0001 );
	}

	/**
	 * Data provider. The subtotal is always 1100, for 14 seats.
	 *
	 * @return array[]
	 */
	public function line_item_prices() {
		return [
			'prices exclude tax'                       => [ 220, false, true, 1100 ],
			'prices include the tax on the line'       => [ 220, true, true, 1320 ],
			'prices include tax, reader is not taxed'  => [ 0, true, true, 1100 ],
			'prices include tax, product is not taxed' => [ 220, true, false, 1100 ],
		];
	}

	/**
	 * A first order's subtotal can include a sign-up fee, which must not end up in the
	 * recurring price. The price comes from the pending subscription instead.
	 */
	public function test_a_first_payment_takes_its_price_from_the_subscription() {
		$this->assertEqualsWithDelta( 1100, 14 * $this->get_price_of_first_payment( [ $this->line_item( 1100 ) ] ), 0.0001 );
	}

	/**
	 * Two lines for the same product can't be told apart, so Name Your Price's answer stands.
	 */
	public function test_a_first_payment_does_not_guess_between_two_lines_of_one_product() {
		$this->assertSame( 50.0, $this->get_price_of_first_payment( [ $this->line_item( 1100 ), $this->line_item( 700 ) ] ) );
	}

	/**
	 * The price a first payment gets, for an order line with a sign-up fee in its subtotal.
	 *
	 * @param object[] $subscription_line_items Line items of the pending subscription.
	 * @return float
	 */
	private function get_price_of_first_payment( $subscription_line_items ) {
		global $subscriptions_database;
		$subscriptions_database = [
			601 => $this->stub(
				[
					'get_parent_id' => 501,
					'get_items'     => $subscription_line_items,
				]
			),
		];
		$nyp                    = $this->get_price_of_payment( 'subscription_initial_payment', $this->line_item( 1400 ), new WC_Order( 501 ) );
		$subscriptions_database = [];
		return $nyp;
	}

	/**
	 * Run a line item through the filter that puts it back in the cart, after a stand-in
	 * for Name Your Price has set a price of 50.
	 *
	 * @param string $key       Payment key on the cart item.
	 * @param object $line_item Line item.
	 * @param object $order     Order.
	 * @return float
	 */
	private function get_price_of_payment( $key, $line_item, $order ) {
		add_filter(
			'woocommerce_order_again_cart_item_data',
			function ( $cart_item_data ) {
				$cart_item_data['nyp'] = 50.0;
				return $cart_item_data;
			},
			5
		);
		return apply_filters( 'woocommerce_order_again_cart_item_data', [ $key => [ 'subscription_id' => 1 ] ], $line_item, $order )['nyp'];
	}

	/**
	 * A line item for 14 seats.
	 *
	 * @param float $subtotal   Subtotal, without tax.
	 * @param float $tax        Tax on the subtotal.
	 * @param bool  $is_taxable Whether the product is taxable.
	 * @return object
	 */
	private function line_item( $subtotal, $tax = 0, $is_taxable = false ) {
		return $this->stub(
			[
				'get_product_id' => 7,
				'get_quantity'   => 14,
				'get_subtotal'   => (string) $subtotal,
				'get_taxes'      => [ 'subtotal' => [ 1 => (string) $tax ] ],
				'get_product'    => $this->stub( [ 'is_taxable' => $is_taxable ] ),
			]
		);
	}

	/**
	 * An object with the given methods.
	 *
	 * @param array $return_values Return values, by method name.
	 * @return object
	 */
	private function stub( $return_values ) {
		$stub = $this->getMockBuilder( stdClass::class )->addMethods( array_keys( $return_values ) )->getMock();
		foreach ( $return_values as $method => $return_value ) {
			$stub->method( $method )->willReturn( $return_value );
		}
		return $stub;
	}

	/**
	 * With the limits removed, nothing bounds a price edited in the cart, so a reader
	 * could bring a renewal down to a cent. A purchase can still be edited.
	 */
	public function test_the_price_of_a_payment_cannot_be_edited_in_the_cart() {
		foreach ( self::PAYMENT_KEYS as $key ) {
			$this->assertFalse( apply_filters( 'wc_nyp_show_edit_link_in_cart', true, [ $key => [ 'subscription_id' => 1 ] ], 'item' ), $key );
		}
		$this->assertTrue( apply_filters( 'wc_nyp_show_edit_link_in_cart', true, [ 'nyp' => 15.0 ], 'item' ) );
	}

	/**
	 * Lowering the seats of a renewal would lower the bill and leave the subscription with
	 * all of them. A purchase keeps its own quantity limits, and a payment can be removed.
	 */
	public function test_the_quantity_of_a_payment_cannot_be_changed_in_the_cart() {
		$purchase = [
			'nyp'      => 15.0,
			'quantity' => 14,
		];
		$product  = new WC_Product( [ 'id' => 7 ] );
		foreach ( self::PAYMENT_KEYS as $key ) {
			$payment = $purchase + [ $key => [ 'subscription_id' => 1 ] ];
			foreach ( [ 'minimum', 'maximum' ] as $limit ) {
				$this->assertSame( 14, apply_filters( "woocommerce_store_api_product_quantity_$limit", 1, $product, $payment ), "$key $limit" );
			}
			$this->assertFalse( apply_filters( 'woocommerce_store_api_product_quantity_editable', true, $product, $payment ), $key );
			$this->assertFalse( Name_Your_Price_Payments::validate_cart_update( true, 'item', $payment, 1 ), $key );
			$this->assertTrue( Name_Your_Price_Payments::validate_cart_update( true, 'item', $payment, 0 ), $key );
		}
		$this->assertSame( 1, apply_filters( 'woocommerce_store_api_product_quantity_minimum', 1, $product, $purchase ) );
		$this->assertTrue( apply_filters( 'woocommerce_store_api_product_quantity_editable', true, $product, $purchase ) );
		$this->assertTrue( Name_Your_Price_Payments::validate_cart_update( true, 'item', $purchase, 1 ) );
	}

	/**
	 * Name Your Price checks the cart again at checkout, with each item's own product
	 * object. A purchase of the same product in the same cart is still held to the limits.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_checkout_exempts_the_payment_and_not_a_purchase_of_the_same_product() {
		require_once dirname( __DIR__, 3 ) . '/mocks/wc-cart-global-mock.php';
		$renewed   = new WC_Product( [ 'id' => 7 ] );
		$purchased = new WC_Product( [ 'id' => 7 ] );

		WC()->cart = new WC_Cart(
			[
				'renewal'  => [
					'subscription_renewal' => [ 'subscription_id' => 1 ],
					'data'                 => $renewed,
				],
				'purchase' => [ 'data' => $purchased ],
			]
		);

		$this->assertTrue( $this->is_within_limits( 5.0, $renewed ) );
		$this->assertFalse( $this->is_within_limits( 5.0, $purchased ) );
	}
}
