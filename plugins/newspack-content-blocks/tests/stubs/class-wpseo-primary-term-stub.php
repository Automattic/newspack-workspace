<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Test stub for Yoast SEO's \WPSEO_Primary_Term.
 *
 * The newspack-content-blocks test suite runs without Yoast SEO loaded. This stub
 * stands in for its global class so the tests can exercise the primary-category
 * lookup from inside the plugin's namespace.
 *
 * @package Newspack_Content_Blocks
 */

if ( ! class_exists( 'WPSEO_Primary_Term' ) ) {
	/**
	 * Minimal stub of Yoast SEO's WPSEO_Primary_Term class.
	 */
	class WPSEO_Primary_Term { // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound
		/**
		 * Primary term ID returned by get_primary_term(). Set by the test.
		 *
		 * @var int|false
		 */
		public static $stub_term_id = false;

		/**
		 * Accept Yoast's constructor arguments.
		 *
		 * @param string $taxonomy_name Taxonomy name (ignored by the stub).
		 * @param int    $post_id       Post ID (ignored by the stub).
		 */
		public function __construct( $taxonomy_name, $post_id ) {} // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found

		/**
		 * Return the stubbed primary term ID.
		 *
		 * @return int|false
		 */
		public function get_primary_term() {
			return self::$stub_term_id;
		}
	}
}
