<?php // phpcs:disable WordPress.Files.FileName.InvalidClassFileName, Generic.Files.OneObjectStructurePerFile.MultipleFound
/**
 * Jetpack Search package stub for tests.
 *
 * Mirrors the surface of the package shipped in the standalone Jetpack Search
 * plugin. Behavior is toggled via the static properties.
 *
 * @package Newspack\Tests
 */

namespace Automattic\Jetpack\Search;

if ( ! class_exists( __NAMESPACE__ . '\Module_Control' ) ) {
	/**
	 * Minimal Module_Control stub.
	 */
	class Module_Control {
		/**
		 * Whether the search module should report as active.
		 *
		 * @var bool
		 */
		public static $test_is_active = false;

		/**
		 * Whether instant search should report as enabled.
		 *
		 * @var bool
		 */
		public static $test_is_instant_search_enabled = false;

		/**
		 * Whether the search module is active.
		 *
		 * @return bool
		 */
		public function is_active() {
			return self::$test_is_active;
		}

		/**
		 * Whether instant search is enabled.
		 *
		 * @return bool
		 */
		public function is_instant_search_enabled() {
			return self::$test_is_instant_search_enabled;
		}
	}
}
