<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Test stub for \Newspack\Content_Gate.
 *
 * The newspack-content-blocks test suite runs without newspack-plugin loaded, so the
 * real class is absent. This holds only the listing context, so tests can check
 * that restricted content is rendered inside it.
 *
 * @package Newspack_Content_Blocks
 */

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Test stub deliberately impersonates the plugin's \Newspack\Content_Gate.
namespace Newspack;

if ( ! class_exists( __NAMESPACE__ . '\Content_Gate' ) ) {
	/**
	 * Minimal stub of the plugin's Content_Gate class.
	 */
	class Content_Gate {
		/**
		 * Whether a callback is running in the listing context.
		 *
		 * @var bool
		 */
		private static $is_listing_context = false;

		/**
		 * Whether the listing context is on.
		 *
		 * @return bool
		 */
		public static function is_listing_context() {
			return self::$is_listing_context;
		}

		/**
		 * Run a callback in the listing context.
		 *
		 * @param callable $build Callback.
		 * @return mixed The callback's return value.
		 */
		public static function in_listing_context( $build ) {
			$previous                 = self::$is_listing_context;
			self::$is_listing_context = true;
			try {
				return $build();
			} finally {
				self::$is_listing_context = $previous;
			}
		}
	}
}
