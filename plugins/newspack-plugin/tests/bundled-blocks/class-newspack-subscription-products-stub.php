<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Test stub for \Newspack\Subscription_Products.
 *
 * The bundled-blocks suite runs without the rest of newspack-plugin loaded, so the
 * real class is absent. This stub lets a test say which products sell only as a
 * subscription.
 *
 * @package Newspack_Blocks
 */

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Test stub deliberately impersonates the plugin's \Newspack\Subscription_Products.
namespace Newspack;

if ( ! class_exists( __NAMESPACE__ . '\Subscription_Products' ) ) {
	/**
	 * Minimal stub of the plugin's Subscription_Products class.
	 */
	class Subscription_Products {
		/**
		 * Product IDs the stub reports as sold only as a subscription. Set by the test.
		 *
		 * @var int[]
		 */
		public static $stub_subscription_only_ids = [];

		/**
		 * Whether the product can only be bought as a subscription.
		 *
		 * @param int $product Product ID.
		 * @return bool
		 */
		public static function is_subscription_only( $product ): bool {
			return in_array( (int) $product, self::$stub_subscription_only_ids, true );
		}
	}
}
