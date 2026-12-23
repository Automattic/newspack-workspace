<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class ModalCheckoutDataTest
 *
 * @package Newspack_Blocks
 */

use Newspack_Blocks\Modal_Checkout\Checkout_Data;

require_once __DIR__ . '/class-newspack-subscription-products-stub.php';

// These stubs assume WooCommerce is absent from the blocks PHPUnit bootstrap.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed
if ( ! class_exists( 'WC_Product' ) ) {
	/**
	 * Minimal WooCommerce product stub for checkout data tests.
	 */
	class WC_Product {
		/**
		 * Product ID.
		 *
		 * @var int
		 */
		private $id;

		/**
		 * Product type.
		 *
		 * @var string
		 */
		private $type;

		/**
		 * Child product IDs.
		 *
		 * @var int[]
		 */
		private $children;

		/**
		 * Product price.
		 *
		 * @var string
		 */
		private $price;

		/**
		 * Product name.
		 *
		 * @var string
		 */
		private $name;

		/**
		 * Parent product ID.
		 *
		 * @var int
		 */
		private $parent_id;

		/**
		 * Post status.
		 *
		 * @var string
		 */
		private $status;

		/**
		 * Constructor.
		 *
		 * @param int    $id        Product ID.
		 * @param string $type      Product type.
		 * @param int[]  $children  Child product IDs.
		 * @param string $price     Product price.
		 * @param string $name      Product name.
		 * @param int    $parent_id Parent product ID.
		 * @param string $status    Post status.
		 */
		public function __construct( $id = 1, $type = 'simple', $children = [], $price = '1', $name = 'Product', $parent_id = 0, $status = 'publish' ) {
			$this->id        = $id;
			$this->type      = $type;
			$this->children  = $children;
			$this->price     = $price;
			$this->name      = $name;
			$this->parent_id = $parent_id;
			$this->status    = $status;
		}

		/**
		 * Check the product type.
		 *
		 * @param string|string[] $type Product type.
		 * @return bool
		 */
		public function is_type( $type ) {
			return is_array( $type ) ? in_array( $this->type, $type, true ) : $this->type === $type;
		}

		/**
		 * Get the product type.
		 *
		 * @return string
		 */
		public function get_type() {
			return $this->type;
		}

		/**
		 * Get the product ID.
		 *
		 * @return int
		 */
		public function get_id() {
			return $this->id;
		}

		/**
		 * Get child product IDs.
		 *
		 * @return int[]
		 */
		public function get_children() {
			return $this->children;
		}

		/**
		 * Get the product price.
		 *
		 * @return string
		 */
		public function get_price() {
			return $this->price;
		}

		/**
		 * Get the product parent ID.
		 *
		 * @return int
		 */
		public function get_parent_id() {
			return $this->parent_id;
		}

		/**
		 * Get the product name.
		 *
		 * @return string
		 */
		public function get_name() {
			return $this->name;
		}

		/**
		 * Get the post status.
		 *
		 * @return string
		 */
		public function get_status() {
			return $this->status;
		}
	}
}

if ( ! class_exists( 'WC_Product_Variation' ) ) {
	/**
	 * Minimal WooCommerce variation stub.
	 */
	class WC_Product_Variation extends WC_Product {
	}
}

if ( ! class_exists( 'WC_Order_Item_Product' ) ) {
	/**
	 * Minimal order line item stub.
	 */
	class WC_Order_Item_Product {
		/**
		 * Product ID.
		 *
		 * @var int
		 */
		private $product_id;

		/**
		 * Line subtotal.
		 *
		 * @var string
		 */
		private $subtotal;

		/**
		 * Line-item quantity.
		 *
		 * @var int
		 */
		private $quantity;

		/**
		 * Variation ID.
		 *
		 * @var int
		 */
		private $variation_id;

		/**
		 * Constructor.
		 *
		 * @param int    $product_id   Product ID.
		 * @param string $subtotal     Line subtotal.
		 * @param int    $quantity     Line-item quantity.
		 * @param int    $variation_id Variation ID.
		 */
		public function __construct( $product_id, $subtotal = '25', $quantity = 1, $variation_id = 0 ) {
			$this->product_id   = $product_id;
			$this->subtotal     = $subtotal;
			$this->quantity     = $quantity;
			$this->variation_id = $variation_id;
		}

		public function get_product_id() {
			return $this->product_id;
		}

		public function get_variation_id() {
			return $this->variation_id;
		}

		public function get_subtotal() {
			return $this->subtotal;
		}

		public function get_quantity() {
			return $this->quantity;
		}
	}
}

if ( ! class_exists( 'WC_Cart' ) ) {
	/**
	 * Minimal WooCommerce cart stub whose get_cart() returns pre-set line items.
	 */
	class WC_Cart {
		/**
		 * Cart items, keyed by cart item key.
		 *
		 * @var array
		 */
		private $items;

		/**
		 * Constructor.
		 *
		 * @param array $items Cart items, keyed by cart item key.
		 */
		public function __construct( $items ) {
			$this->items = $items;
		}

		/**
		 * Get cart items.
		 *
		 * @return array
		 */
		public function get_cart() {
			return $this->items;
		}
	}
}

if ( ! class_exists( 'WC_Subscriptions_Product' ) ) {
	/**
	 * Minimal WC_Subscriptions_Product stub exposing only what get_price_summary() reads.
	 */
	class WC_Subscriptions_Product {
		/**
		 * Billing interval.
		 *
		 * @param WC_Product $product Product.
		 * @return int
		 */
		public static function get_interval( $product ) {
			unset( $product );
			return 1;
		}

		/**
		 * Trial length.
		 *
		 * @param WC_Product $product Product.
		 * @return int
		 */
		public static function get_trial_length( $product ) {
			unset( $product );
			return 0;
		}

		/**
		 * Trial period.
		 *
		 * @param WC_Product $product Product.
		 * @return string
		 */
		public static function get_trial_period( $product ) {
			unset( $product );
			return '';
		}

		/**
		 * Sign-up fee, read from a test-controlled global so a single test can set it.
		 *
		 * @param WC_Product $product Product.
		 * @return float
		 */
		public static function get_sign_up_fee( $product ) {
			unset( $product );
			return $GLOBALS['newspack_blocks_test_sign_up_fee'] ?? 0;
		}
	}
}

if ( ! function_exists( 'wc_get_product' ) ) {
	/**
	 * Minimal wc_get_product stub.
	 *
	 * @param int $product_id Product ID.
	 * @return WC_Product|null
	 */
	function wc_get_product( $product_id ) {
		if ( isset( $GLOBALS['newspack_blocks_test_products'][ $product_id ] ) ) {
			return $GLOBALS['newspack_blocks_test_products'][ $product_id ];
		}
		return new WC_Product( $product_id );
	}
}
if ( ! class_exists( 'Newspack_Test_Checkout_AB_Tests_Stub' ) ) {
	/**
	 * Stand-in for the Campaigns A/B tests class, which this suite does not load.
	 * A test aliases it to `Newspack_Popups_AB_Tests` in a separate process.
	 */
	class Newspack_Test_Checkout_AB_Tests_Stub {
		/**
		 * What `get_popup_ab_fields()` returns.
		 *
		 * @var array|null
		 */
		public static $fields = null;

		/**
		 * The arguments of the last call.
		 *
		 * @var array
		 */
		public static $last_args = [];

		/**
		 * The prompt's test fields, as Campaigns reports them.
		 *
		 * @param int  $popup_id Prompt ID.
		 * @param bool $validate Whether to check the test is running.
		 * @return array|null
		 */
		public static function get_popup_ab_fields( $popup_id, $validate = false ) {
			self::$last_args = [ $popup_id, $validate ];
			return self::$fields;
		}
	}
}
// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound
/**
 * Modal checkout data tests.
 */
class Newspack_Blocks_Modal_Checkout_Data_Test extends WP_UnitTestCase_Blocks {
	/**
	 * Clean up product fixtures.
	 */
	public function tear_down() {
		unset(
			$GLOBALS['newspack_blocks_test_products'],
			$GLOBALS['newspack_blocks_test_sign_up_fee'],
			$GLOBALS['newspack_blocks_test_last_wcs_price_string_args']
		);
		\Newspack\Subscription_Products::$stub_subscription_only_ids = [];
		parent::tear_down();
	}

	/**
	 * Build a minimal WC_Cart stub whose get_cart() returns a single, given item.
	 *
	 * @param array $cart_item Cart item array (product_id, variation_id, quantity, data, ...).
	 * @return WC_Cart
	 */
	private function make_cart( $cart_item ) {
		return new WC_Cart( [ 'cart_item_key' => $cart_item ] );
	}

	/**
	 * Build a simple WC_Product stub for cart/order quantity fixtures.
	 *
	 * @param int    $id    Product ID.
	 * @param string $price Product price.
	 * @return WC_Product
	 */
	private function make_product( $id, $price ) {
		return new WC_Product( $id, 'simple', [], (string) $price, 'Product ' . $id );
	}

	/**
	 * Build a WC_Order stub carrying a single line item and the given order meta.
	 *
	 * @param array $meta Order meta, keyed by meta key.
	 * @return WC_Order
	 */
	private function order_with_meta( array $meta ) {
		$GLOBALS['newspack_blocks_test_products'] = [
			82 => new WC_Product( 82, 'simple', [], '10', 'Product 82' ),
		];
		return new WC_Order( 951, '', [ new WC_Order_Item_Product( 82, '40', 4 ) ], $meta );
	}

	/**
	 * Build a WC_Cart stub whose single item carries product/quantity defaults
	 * plus whatever extra cart-item keys the test needs to assert on.
	 *
	 * @param array $extra Extra cart-item keys.
	 * @return WC_Cart
	 */
	private function cart_with_item( array $extra ) {
		return $this->make_cart(
			array_merge(
				[
					'product_id'   => 83,
					'variation_id' => 0,
					'quantity'     => 1,
					'data'         => $this->make_product( 83, 10 ),
				],
				$extra
			)
		);
	}

	/**
	 * A cart line item's quantity flows into `quantity`, and the per-unit price is
	 * multiplied into `amount` — a cart's price is per unit, unlike an order's.
	 */
	public function test_cart_checkout_data_includes_quantity_and_multiplied_amount() {
		$cart = $this->make_cart( [ 'product_id' => 77, 'variation_id' => 0, 'quantity' => 4, 'data' => $this->make_product( 77, 10 ) ] );
		$data = Checkout_Data::get_checkout_data( $cart );
		$this->assertSame( 4, $data['quantity'] );
		$this->assertSame( 40.0, $data['amount'] );
	}

	/**
	 * A cart item missing `quantity` (version skew, or a non-WooCommerce caller)
	 * must not fatal, and behaves as a single seat. At quantity 1 the multiply is
	 * skipped entirely, so `amount` stays byte-identical to the pre-quantity
	 * behavior (the raw string `get_price()` returns) rather than becoming a float.
	 */
	public function test_cart_checkout_data_defaults_missing_quantity_to_one() {
		$cart = $this->make_cart( [ 'product_id' => 78, 'variation_id' => 0, 'data' => $this->make_product( 78, 10 ) ] );
		$data = Checkout_Data::get_checkout_data( $cart );
		$this->assertSame( 1, $data['quantity'] );
		$this->assertSame( '10', $data['amount'] );
	}

	/**
	 * A product with no price set (`get_price()` returns '', e.g. a blank `_price`
	 * meta) must not fatal when a quantity above one multiplies it. PHP 8 throws a
	 * TypeError on `'' * int`; the multiply must coerce to float first so a
	 * Checkout Button, metering countdown, or gifting CTA pointing at such a
	 * product doesn't white-screen.
	 */
	public function test_cart_checkout_data_handles_empty_price_with_quantity() {
		$cart = $this->make_cart( [ 'product_id' => 81, 'variation_id' => 0, 'quantity' => 3, 'data' => $this->make_product( 81, '' ) ] );
		$data = Checkout_Data::get_checkout_data( $cart );
		$this->assertSame( 3, $data['quantity'] );
		$this->assertSame( 0.0, $data['amount'] );
	}

	/**
	 * An order line item's `get_subtotal()` already reflects quantity, so it must
	 * not be multiplied again — only `quantity` itself is surfaced.
	 */
	public function test_order_checkout_data_does_not_double_multiply_amount() {
		$GLOBALS['newspack_blocks_test_products'] = [
			79 => new WC_Product( 79, 'simple', [], '10', 'Product 79' ),
		];
		$order = new WC_Order( 950, '', [ new WC_Order_Item_Product( 79, '40', 4 ) ] );

		$data = Checkout_Data::get_checkout_data( $order );

		$this->assertSame( 4, $data['quantity'] );
		$this->assertSame( '40', $data['amount'], 'The order subtotal already reflects quantity and must not be multiplied again.' );
	}

	/**
	 * The billing period lives on the variation, and the A/B subscription goal
	 * counts checkouts by it, so an order must not report the parent's `once`.
	 */
	public function test_order_for_a_subscription_variation_reports_its_billing_period() {
		$parent_id    = self::factory()->post->create();
		$variation_id = self::factory()->post->create();
		update_post_meta( $variation_id, '_subscription_period', 'month' );

		$GLOBALS['newspack_blocks_test_products'] = [
			$parent_id    => new WC_Product( $parent_id, 'variable-subscription', [ $variation_id ], '', 'Subscription' ),
			$variation_id => new WC_Product( $variation_id, 'subscription_variation', [], '10', 'Monthly', $parent_id ),
		];
		$order = new WC_Order( 952, '', [ new WC_Order_Item_Product( $parent_id, '10', 1, $variation_id ) ] );

		$data = Checkout_Data::get_checkout_data( $order );

		$this->assertSame( 'month', $data['recurrence'] );
	}

	/**
	 * An order that started from a contextual prompt carries the source triple
	 * in the checkout payload, so the success event can report it.
	 */
	public function test_order_checkout_data_carries_contextual_prompt_source() {
		$order = $this->order_with_meta(
			[
				'_newspack_contextual_prompt_post_id'   => 12,
				'_newspack_contextual_prompt_placement' => 'mid',
				'_newspack_contextual_prompt_condition' => 'generic_control',
			]
		);
		$data  = Checkout_Data::get_checkout_data( $order );
		$this->assertSame( 12, (int) $data['contextual_prompt_post_id'] );
		$this->assertSame( 'mid', $data['contextual_prompt_placement'] );
		$this->assertSame( 'generic_control', $data['contextual_prompt_condition'] );
	}

	/**
	 * The same from a cart item, before the order exists.
	 */
	public function test_cart_checkout_data_carries_contextual_prompt_source() {
		$cart = $this->cart_with_item(
			[
				'contextual_prompt_post_id'   => '12',
				'contextual_prompt_placement' => 'end',
				'contextual_prompt_condition' => 'story_aware',
			]
		);
		$data = Checkout_Data::get_checkout_data( $cart );
		$this->assertSame( 'end', $data['contextual_prompt_placement'] );
		$this->assertSame( 'story_aware', $data['contextual_prompt_condition'] );
	}

	/**
	 * A cart item whose contextual prompt condition isn't one of the three
	 * known values is dropped rather than passed through to the checkout
	 * payload; the other, valid keys in the same triple still pass.
	 */
	public function test_cart_checkout_data_drops_invalid_contextual_prompt_condition() {
		$cart = $this->cart_with_item(
			[
				'contextual_prompt_post_id'   => '12',
				'contextual_prompt_placement' => 'end',
				'contextual_prompt_condition' => 'winner',
			]
		);
		$data = Checkout_Data::get_checkout_data( $cart );
		$this->assertArrayNotHasKey( 'contextual_prompt_condition', $data );
		$this->assertSame( 'end', $data['contextual_prompt_placement'] );
		$this->assertSame( 12, (int) $data['contextual_prompt_post_id'] );
	}

	/**
	 * A cart item whose contextual prompt placement isn't one of the known
	 * values is dropped the same way.
	 */
	public function test_cart_checkout_data_drops_invalid_contextual_prompt_placement() {
		$cart = $this->cart_with_item(
			[
				'contextual_prompt_post_id'   => '12',
				'contextual_prompt_placement' => 'sidebar',
				'contextual_prompt_condition' => 'story_aware',
			]
		);
		$data = Checkout_Data::get_checkout_data( $cart );
		$this->assertArrayNotHasKey( 'contextual_prompt_placement', $data );
		$this->assertSame( 'story_aware', $data['contextual_prompt_condition'] );
	}

	/**
	 * A cart item whose contextual prompt post id isn't a positive integer is
	 * dropped the same way. Uses a non-numeric id rather than '0': that value
	 * is already falsy and gets dropped by the pre-existing truthiness guard
	 * before is_valid_contextual_prompt_value() ever runs, so it wouldn't
	 * actually exercise that check.
	 */
	public function test_cart_checkout_data_drops_invalid_contextual_prompt_post_id() {
		$cart = $this->cart_with_item(
			[
				'contextual_prompt_post_id'   => 'abc',
				'contextual_prompt_placement' => 'top',
				'contextual_prompt_condition' => 'override',
			]
		);
		$data = Checkout_Data::get_checkout_data( $cart );
		$this->assertArrayNotHasKey( 'contextual_prompt_post_id', $data );
		$this->assertSame( 'top', $data['contextual_prompt_placement'] );
	}

	/**
	 * A cart item whose contextual prompt post id is a mixed numeric/alpha
	 * string still passes is_valid_contextual_prompt_value() (absint() > 0),
	 * so the payload must carry the normalized int, not the raw string.
	 */
	public function test_cart_checkout_data_normalizes_contextual_prompt_post_id() {
		$cart = $this->cart_with_item(
			[
				'contextual_prompt_post_id'   => '12abc',
				'contextual_prompt_placement' => 'top',
				'contextual_prompt_condition' => 'override',
			]
		);
		$data = Checkout_Data::get_checkout_data( $cart );
		$this->assertSame( 12, $data['contextual_prompt_post_id'] );
	}

	/**
	 * A bare product source (no cart or order) carries no `quantity` at all.
	 * Only a cart or order line item has a real seat count to report; for a
	 * bare product, the block's hidden field (or a reader's later in-modal
	 * edit) is the source of truth, and `data-checkout` has nothing to say
	 * about it. Emitting a hardcoded `quantity: 1` here would let it
	 * overwrite that real value when `getCheckoutData()` merges the two.
	 */
	public function test_product_checkout_data_omits_quantity() {
		$product = new WC_Product( 80, 'simple', [], '10', 'Product 80' );

		$data = Checkout_Data::get_checkout_data( $product );

		$this->assertArrayNotHasKey( 'quantity', $data );
		$this->assertSame( '10', $data['amount'] );
	}

	/**
	 * The subscription sign-up fee is charged per seat by WCS, so get_price_summary()
	 * must multiply it by quantity before handing it to wcs_price_string().
	 */
	public function test_price_summary_multiplies_signup_fee_by_quantity() {
		$GLOBALS['newspack_blocks_test_sign_up_fee'] = 5;
		$GLOBALS['newspack_blocks_test_products']    = [
			321 => new WC_Product( 321, 'subscription', [], '10', 'Supporter' ),
		];

		Checkout_Data::get_price_summary( 'Supporter', 10, 'month', 321, 3 );

		$this->assertEquals(
			15,
			$GLOBALS['newspack_blocks_test_last_wcs_price_string_args']['initial_amount'],
			'The sign-up fee should be multiplied by quantity, since WCS charges it per seat.'
		);
	}

	/**
	 * Variable subscription parents should behave like variable products.
	 */
	public function test_variable_subscription_parent_is_marked_variable() {
		$product = new WC_Product( 1406, 'variable-subscription', [ 1407, 1408 ], '', 'Subscription' );

		$GLOBALS['newspack_blocks_test_products'] = [
			1406 => $product,
			1407 => new WC_Product( 1407, 'subscription', [], '10', 'Monthly', 1406 ),
			1408 => new WC_Product( 1408, 'subscription', [], '20', 'Annual', 1406 ),
		];

		$data = Checkout_Data::get_checkout_data( $product );

		$this->assertSame( '1406', $data['product_id'] );
		$this->assertTrue( $data['is_variable'] );
		$this->assertSame( [ 1407, 1408 ], $data['variation_ids'] );
		$this->assertArrayNotHasKey( 'amount', $data );
	}

	/**
	 * The plan picker posts only the chosen option's ID, so the modal reads which
	 * options recur from the list rendered on the picker.
	 */
	public function test_grouped_product_lists_its_recurring_options() {
		$product = new WC_Product( 1500, 'grouped', [ 1501, 1502 ], '', 'Plans' );

		$GLOBALS['newspack_blocks_test_products'] = [
			1500 => $product,
			1501 => new WC_Product( 1501, 'subscription', [], '10', 'Monthly' ),
			1502 => new WC_Product( 1502, 'simple', [], '50', 'One-time' ),
		];
		update_post_meta( 1501, '_subscription_period', 'month' );

		$this->assertSame( '1501', Checkout_Data::get_recurring_child_ids( Checkout_Data::get_children( $product ) ) );
	}

	/**
	 * A product sold only on subscription plans has no billing period of its own, so
	 * its recurrence reads "once"; the flag is what tells the modal it recurs.
	 */
	public function test_subscription_only_product_is_flagged() {
		$product = new WC_Product( 1510, 'simple', [], '10', 'Plan only' );

		$GLOBALS['newspack_blocks_test_products'] = [ 1510 => $product ];
		\Newspack\Subscription_Products::$stub_subscription_only_ids = [ 1510 ];

		$data = Checkout_Data::get_checkout_data( $product );

		$this->assertSame( 'once', $data['recurrence'] );
		$this->assertTrue( $data['subscription_only'] );
	}

	/**
	 * A plan picker's option sold only on plans counts as recurring.
	 */
	public function test_grouped_product_lists_subscription_only_options() {
		$product = new WC_Product( 1520, 'grouped', [ 1521, 1522 ], '', 'Plans' );

		$GLOBALS['newspack_blocks_test_products'] = [
			1520 => $product,
			1521 => new WC_Product( 1521, 'simple', [], '10', 'Plan only' ),
			1522 => new WC_Product( 1522, 'simple', [], '50', 'One-time' ),
		];
		\Newspack\Subscription_Products::$stub_subscription_only_ids = [ 1521 ];

		$this->assertSame( '1521', Checkout_Data::get_recurring_child_ids( Checkout_Data::get_children( $product ) ) );
	}

	/**
	 * A subscription created by hand in wp-admin has no parent order. Reading its
	 * purchase details must fall back to its own line items rather than calling
	 * get_items() on the `false` that get_parent() returns, which took down the
	 * modal's completion step with a fatal (NPPD-2170).
	 */
	public function test_subscription_without_a_parent_order_reads_its_own_items() {
		$GLOBALS['newspack_blocks_test_products'] = [
			2170 => new WC_Product( 2170, 'subscription', [], '25', 'Monthly Supporter' ),
		];

		$subscription = new WC_Subscription( [ new WC_Order_Item_Product( 2170, '25' ) ], false, 901 );

		$data = Checkout_Data::get_checkout_data( $subscription );

		$this->assertSame( '2170', $data['product_id'] );
		$this->assertSame( '25', $data['amount'] );

		// The subscription must identify itself as a subscription. Reporting its ID
		// as order_id sends the modal to /view-order/<subscription id>, which nothing
		// links to and which renders WCS's read-only receipt.
		$this->assertArrayNotHasKey( 'order_id', $data );
		$this->assertSame( [ 901 ], $data['subscription_ids'] );
	}

	/**
	 * With a parent order present, its items remain the source of truth.
	 */
	public function test_subscription_with_a_parent_order_reads_the_parent() {
		$GLOBALS['newspack_blocks_test_products'] = [
			2171 => new WC_Product( 2171, 'subscription', [], '99', 'Annual Supporter' ),
		];

		$parent       = new WC_Order( 900, '', [ new WC_Order_Item_Product( 2171, '99' ) ] );
		$subscription = new WC_Subscription( [ new WC_Order_Item_Product( 2170, '25' ) ], $parent, 901 );

		$data = Checkout_Data::get_checkout_data( $subscription );

		$this->assertSame( '2171', $data['product_id'] );
		$this->assertSame( '99', $data['amount'] );

		// The parent order is a real order, so it identifies the purchase.
		$this->assertSame( 900, $data['order_id'] );
	}

	/**
	 * A subscription that has a parent order keeps that order's identity, even when
	 * its product type is one the subscription_ids branch skips. A recurring
	 * donation resolves to `donation`, so widening the parentless fallback would
	 * silently move those readers from /view-order/ to /view-subscription/.
	 */
	public function test_donation_subscription_with_a_parent_keeps_order_identity() {
		$GLOBALS['newspack_blocks_test_products'] = [
			2172 => new WC_Product( 2172, 'simple', [], '15', 'Monthly Donation' ),
		];

		$parent       = new WC_Order( 902, '', [ new WC_Order_Item_Product( 2172, '15' ) ] );
		$subscription = new WC_Subscription( [ new WC_Order_Item_Product( 2172, '15' ) ], $parent, 903 );

		$data = Checkout_Data::get_checkout_data( $subscription );

		$this->assertSame( 902, $data['order_id'] );
		$this->assertArrayNotHasKey( 'subscription_ids', $data );
	}

	/**
	 * A subscription or order with no line items has no purchase to summarise.
	 * It must return empty rather than fatalling on the null product the missing
	 * line item would leave behind (NPPD-2170).
	 */
	public function test_source_with_no_line_items_returns_empty() {
		$subscription = new WC_Subscription( [], false, 901 );

		$this->assertSame( [], Checkout_Data::get_checkout_data( $subscription ) );
	}

	/**
	 * The data-checkout attribute must escape values so a product name containing
	 * an apostrophe can't break out of the single-quoted attribute.
	 */
	public function test_data_checkout_attr_escapes_single_quotes() {
		$attr = Checkout_Data::data_checkout_attr( [ 'name' => "Editor's Choice" ] );

		// Single-quote delimited attribute, matching the markup that consumes it.
		$this->assertStringStartsWith( "data-checkout='", $attr );
		$this->assertStringEndsWith( "'", $attr );

		// The apostrophe from the payload is escaped, so it can't terminate the attribute.
		$inner = substr( $attr, strlen( "data-checkout='" ), -1 );
		$this->assertStringNotContainsString( "'", $inner );
		$this->assertStringContainsString( '&#039;', $inner );

		// The escaped value still round-trips back to the original payload.
		$this->assertSame(
			[ 'name' => "Editor's Choice" ],
			json_decode( html_entity_decode( $inner, ENT_QUOTES ), true )
		);
	}

	/**
	 * A checkout from a prompt in a running test carries the test, read from
	 * Campaigns at checkout time with the running-test check on, so the
	 * purchase counts toward that test. Isolated because an alias cannot be
	 * undone.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_checkout_data_carries_the_prompts_ab_test() {
		class_alias( Newspack_Test_Checkout_AB_Tests_Stub::class, 'Newspack_Popups_AB_Tests' );
		Newspack_Test_Checkout_AB_Tests_Stub::$fields = [
			'test_id' => 'spring',
			'variant' => 'b',
		];

		$data = Checkout_Data::get_checkout_data( $this->cart_with_item( [ 'newspack_popup_id' => '41' ] ) );

		$this->assertSame( 'spring', $data['ab_test_id'] );
		$this->assertSame( 'b', $data['ab_variant'] );
		$this->assertSame( [ 41, true ], Newspack_Test_Checkout_AB_Tests_Stub::$last_args );

		// A prompt that isn't in a running test, such as one whose test has ended.
		Newspack_Test_Checkout_AB_Tests_Stub::$fields = null;

		$data = Checkout_Data::get_checkout_data( $this->cart_with_item( [ 'newspack_popup_id' => '41' ] ) );

		$this->assertArrayNotHasKey( 'ab_test_id', $data );
		$this->assertArrayNotHasKey( 'ab_variant', $data );
	}

	/**
	 * Without Campaigns, a checkout from a prompt carries no test.
	 */
	public function test_checkout_data_without_campaigns_has_no_ab_test() {
		$this->assertFalse( class_exists( 'Newspack_Popups_AB_Tests' ), 'Campaigns leaked in, so this was never tested.' );

		$data = Checkout_Data::get_checkout_data( $this->cart_with_item( [ 'newspack_popup_id' => '41' ] ) );

		$this->assertSame( '41', $data['newspack_popup_id'] );
		$this->assertArrayNotHasKey( 'ab_test_id', $data );
	}
}
// phpcs:enable Generic.Files.OneObjectStructurePerFile.MultipleFound
