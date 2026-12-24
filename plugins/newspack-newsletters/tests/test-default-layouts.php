<?php
/**
 * Class Test Default Layouts
 *
 * @package Newspack_Newsletters
 */

/**
 * Tests the layouts bundled with the plugin.
 */
class Default_Layouts_Test extends WP_UnitTestCase {
	/**
	 * No bundled layout loads anything from a staging site.
	 */
	public function test_bundled_layouts_have_no_staging_urls() {
		$files = glob( NEWSPACK_NEWSLETTERS_PLUGIN_FILE . 'includes/layouts/*.json' );

		$this->assertNotEmpty( $files );
		foreach ( $files as $file ) {
			$this->assertStringNotContainsString( 'newspackstaging.com', file_get_contents( $file ), basename( $file ) ); // phpcs:ignore
		}
	}

	/**
	 * The sample portrait resolves to the file shipped with the plugin.
	 */
	public function test_sample_portrait_is_served_by_the_plugin() {
		$url     = plugins_url( 'assets/sample-posts/portrait.jpg', NEWSPACK_NEWSLETTERS_PLUGIN_FILE . 'newspack-newsletters.php' );
		$layouts = array_column( Newspack_Newsletters_Layouts::get_default_layouts(), 'post_content', 'ID' );

		$this->assertFileExists( NEWSPACK_NEWSLETTERS_PLUGIN_FILE . 'assets/sample-posts/portrait.jpg' );
		foreach ( [ 3, 4 ] as $layout_id ) {
			$this->assertStringContainsString( 'src="' . $url . '"', $layouts[ $layout_id ] );
		}
		$this->assertStringNotContainsString( '__SAMPLE_PORTRAIT_URL__', implode( '', $layouts ) );
	}
}
