<?php
/**
 * Tests the Media Partners module.
 *
 * @package Newspack\Tests
 */

use Newspack\Media_Partners;

/**
 * Media Partners test case.
 *
 * @group media-partners
 */
class Newspack_Test_Media_Partners extends WP_UnitTestCase {

	/**
	 * Forget earlier media library loads, since core only loads it once per request.
	 */
	public function set_up() {
		parent::set_up();
		unset( $GLOBALS['wp_actions']['wp_enqueue_media'] );
	}

	/**
	 * Leave no screen or loaded media library behind.
	 */
	public function tear_down() {
		unset( $GLOBALS['current_screen'], $GLOBALS['wp_actions']['wp_enqueue_media'] );
		parent::tear_down();
	}

	/**
	 * The logo picker needs the media library on the partner screens, and no other screen should load it.
	 *
	 * @testWith ["edit-tags", "partner", true]
	 *           ["term", "partner", true]
	 *           ["edit-tags", "category", false]
	 *           ["edit", "", false]
	 *
	 * @param string $base     Screen base.
	 * @param string $taxonomy Screen taxonomy.
	 * @param bool   $expected Whether the media library should load.
	 */
	public function test_media_library_loads_only_on_partner_screens( $base, $taxonomy, $expected ) {
		set_current_screen( 'dashboard' );
		$screen           = get_current_screen();
		$screen->base     = $base;
		$screen->taxonomy = $taxonomy;

		Media_Partners::enqueue_media_library();

		$this->assertSame( $expected, (bool) did_action( 'wp_enqueue_media' ) );
	}
}
