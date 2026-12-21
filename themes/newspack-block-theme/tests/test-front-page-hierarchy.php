<?php
/**
 * Front page template hierarchy tests.
 *
 * @package Newspack_Block_Theme
 */

/**
 * Tests which template renders the site's front page.
 */
class Test_Front_Page_Hierarchy extends WP_UnitTestCase {
	/**
	 * Reset the template WordPress last resolved.
	 */
	public function set_up() {
		parent::set_up();
		unset( $GLOBALS['_wp_current_template_id'] );
	}

	/**
	 * A front page of latest posts falls through to the home template, which lists them,
	 * instead of the front page template, which would print one post's content.
	 */
	public function test_latest_posts_front_page_skips_front_page_template() {
		update_option( 'show_on_front', 'posts' );

		$this->assertSame( '', get_front_page_template() );
		$this->assertNotSame( '', get_home_template() );
		$this->assertStringEndsWith( '//home', $GLOBALS['_wp_current_template_id'] );
	}

	/**
	 * A static front page keeps the front page template.
	 */
	public function test_static_front_page_uses_front_page_template() {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', self::factory()->post->create( [ 'post_type' => 'page' ] ) );

		$this->assertNotSame( '', get_front_page_template() );
		$this->assertStringEndsWith( '//front-page', $GLOBALS['_wp_current_template_id'] );
	}
}
