<?php
/**
 * Pattern cleanup tests.
 *
 * @package Newspack_Block_Theme
 */

/**
 * Tests where the unwanted pattern cleanup runs.
 */
class Test_Patterns_Cleanup extends WP_UnitTestCase {
	/**
	 * The cleanup loads every pattern file, so it runs where patterns are listed and
	 * never on a front-end request.
	 */
	public function test_cleanup_runs_in_admin_and_rest_only() {
		$callback = [ \Newspack_Block_Theme\Patterns::class, 'remove_registered_patterns' ];

		$this->assertFalse( has_action( 'init', $callback ) );
		$this->assertNotFalse( has_action( 'admin_init', $callback ) );
		$this->assertNotFalse( has_action( 'rest_api_init', $callback ) );
	}

	/**
	 * Core, Jetpack and WooCommerce patterns are unregistered, and the theme's own stay.
	 */
	public function test_cleanup_unregisters_external_patterns_only() {
		$registry = \WP_Block_Patterns_Registry::get_instance();
		$content  = '<!-- wp:paragraph --><p>Test</p><!-- /wp:paragraph -->';
		register_block_pattern(
			'core/test-cleanup',
			[
				'title'   => 'Core',
				'content' => $content,
			] 
		);
		register_block_pattern(
			'jetpack/test-cleanup',
			[
				'title'   => 'Jetpack',
				'content' => $content,
			] 
		);
		register_block_pattern(
			'newspack-block-theme/test-cleanup',
			[
				'title'   => 'Theme',
				'content' => $content,
			] 
		);

		\Newspack_Block_Theme\Patterns::remove_registered_patterns();

		$this->assertFalse( $registry->is_registered( 'core/test-cleanup' ) );
		$this->assertFalse( $registry->is_registered( 'jetpack/test-cleanup' ) );
		$this->assertTrue( $registry->is_registered( 'newspack-block-theme/test-cleanup' ) );
		unregister_block_pattern( 'newspack-block-theme/test-cleanup' );
	}
}
