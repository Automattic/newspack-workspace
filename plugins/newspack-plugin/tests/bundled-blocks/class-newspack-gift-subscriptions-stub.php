<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Test stub for \Newspack\Gift_Subscriptions.
 *
 * The newspack-blocks test suite runs without newspack-plugin loaded, so the
 * real \Newspack\Gift_Subscriptions class is absent. This stub lets the tests
 * drive the Checkout Button's gift option in isolation.
 *
 * @package Newspack_Blocks
 */

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Test stub deliberately impersonates the plugin's \Newspack\Gift_Subscriptions.
namespace Newspack;

if ( ! class_exists( __NAMESPACE__ . '\Gift_Subscriptions' ) ) {
	/**
	 * Minimal stub of the plugin's Gift_Subscriptions class.
	 */
	class Gift_Subscriptions {
		const CART_ITEM_KEY   = 'newspack_gift';
		const NOTE_MAX_LENGTH = 500;

		/**
		 * Whether the site can offer gifts. Set by the test.
		 *
		 * @var bool
		 */
		public static $stub_available = true;

		/**
		 * Whether the publisher turned gifts on. Set by the test.
		 *
		 * @var bool
		 */
		public static $stub_enabled = true;

		/**
		 * Product IDs the stub reports as giftable. Set by the test.
		 *
		 * @var int[]
		 */
		public static $stub_giftable_product_ids = [];

		/**
		 * Product IDs the stub reports as sold only as a gift. Set by the test.
		 *
		 * @var int[]
		 */
		public static $stub_gift_only_product_ids = [];

		/**
		 * Whether the cart holds a gift. Set by the test.
		 *
		 * @var bool
		 */
		public static $stub_gift_cart = false;

		/**
		 * Whether the page takes a late payment for a gift. Set by the test.
		 *
		 * @var bool
		 */
		public static $stub_paying_gift_order = false;

		/**
		 * What set_cart_gift() reports. Set by the test.
		 *
		 * @var bool
		 */
		public static $stub_set_cart_gift_result = true;

		/**
		 * The values set_cart_gift() was called with.
		 *
		 * @var bool[]
		 */
		public static $stub_set_cart_gift_calls = [];

		/**
		 * Whether the cart holds a gift.
		 *
		 * @return bool
		 */
		public static function is_gift_cart() {
			return self::$stub_gift_cart && self::is_enabled();
		}

		/**
		 * Whether the page takes a late payment for a gift.
		 *
		 * @return bool
		 */
		public static function is_paying_gift_order() {
			return self::$stub_paying_gift_order;
		}

		/**
		 * Turn the cart's item into a gift, or back.
		 *
		 * @param bool $gift Whether the item becomes a gift.
		 * @return bool
		 */
		public static function set_cart_gift( $gift ) {
			self::$stub_set_cart_gift_calls[] = $gift;
			return self::$stub_set_cart_gift_result;
		}

		/**
		 * Whether gift subscriptions can be offered on this site.
		 *
		 * @return bool
		 */
		public static function is_available() {
			return self::$stub_available;
		}

		/**
		 * Whether readers can buy new gifts.
		 *
		 * @return bool
		 */
		public static function is_enabled() {
			return self::$stub_available && self::$stub_enabled;
		}

		/**
		 * Title of the checkout that buys a gift.
		 *
		 * @return string
		 */
		public static function get_checkout_title() {
			return 'Give a subscription';
		}

		/**
		 * Whether a product can be bought as a gift.
		 *
		 * @param int $product Product ID.
		 * @return bool
		 */
		public static function is_giftable_product( $product ) {
			return in_array( (int) $product, self::$stub_giftable_product_ids, true );
		}

		/**
		 * Whether a product is sold only as a gift.
		 *
		 * @param int $product Product ID.
		 * @return bool
		 */
		public static function is_gift_only( $product ) {
			return in_array( (int) $product, self::$stub_gift_only_product_ids, true );
		}

		/**
		 * Price line of a product bought as a gift.
		 *
		 * @param object $product Product.
		 * @return string
		 */
		public static function get_gift_price_label( $product ) {
			return 'Gift price of ' . $product->get_id();
		}

		/**
		 * The dates a gift can be sent on.
		 *
		 * @return array
		 */
		public static function get_send_date_range() {
			return [
				'min' => '2026-12-16',
				'max' => '2027-12-15',
			];
		}

		/**
		 * Tiers a gift button's picker offers, by gift length.
		 *
		 * @param object $product Product.
		 * @return array
		 */
		public static function get_gift_form_tiers( $product ) {
			return [ 'all' => [ 'Gift tiers of ' . $product->get_id() ] ];
		}
	}
}
