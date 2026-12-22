<?php
/**
 * Article Subtitle block tests.
 *
 * @package Newspack_Block_Theme
 */

/**
 * Tests the Article Subtitle block.
 */
class Test_Subtitle_Block extends WP_UnitTestCase {
	const BLOCK_NAME = 'newspack-block-theme/article-subtitle';

	/**
	 * Reset the screen and the script queue.
	 */
	public function tear_down() {
		unset( $GLOBALS['current_screen'], $GLOBALS['wp_scripts'], $GLOBALS['wp_styles'] );
		parent::tear_down();
	}

	/**
	 * Block editor screens.
	 *
	 * @return array[]
	 */
	public function data_editor_screens() {
		return [
			'post'        => [ 'post' ],
			'page'        => [ 'page' ],
			'Site Editor' => [ 'site-editor' ],
		];
	}

	/**
	 * The script that registers the block is enqueued with the block.
	 *
	 * @dataProvider data_editor_screens
	 *
	 * @param string $screen Screen ID.
	 */
	public function test_block_script_is_enqueued( $screen ) {
		$handles = WP_Block_Type_Registry::get_instance()->get_registered( self::BLOCK_NAME )->editor_script_handles;
		$this->assertNotEmpty( $handles );

		// An unbuilt checkout has no dist/, so the theme registers no script there.
		if ( ! wp_script_is( $handles[0], 'registered' ) ) {
			wp_register_script( $handles[0], 'https://example.com/editor.js', [], '1', true );
		}

		set_current_screen( $screen );
		get_current_screen()->is_block_editor( true );
		wp_enqueue_registered_block_scripts_and_styles();

		$this->assertTrue( wp_script_is( $handles[0], 'enqueued' ) );
	}
}
