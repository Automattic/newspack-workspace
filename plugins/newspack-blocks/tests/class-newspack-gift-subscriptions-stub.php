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
		const CART_ITEM_KEY = 'newspack_gift';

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
	}
}
