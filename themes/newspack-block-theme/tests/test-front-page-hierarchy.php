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
	 * Reset the template WordPress last resolved.
	 */
	public function tear_down() {
		unset( $GLOBALS['_wp_current_template_id'] );
		parent::tear_down();
	}

	/**
	 * Show a static page on the front page.
	 */
	private function show_page_on_front() {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', self::factory()->post->create( [ 'post_type' => 'page' ] ) );
	}

	/**
	 * Save an edited front page template, as the Site Editor does.
	 */
	private function customize_front_page_template() {
		$template_id = self::factory()->post->create(
			[
				'post_type'    => 'wp_template',
				'post_name'    => 'front-page',
				'post_title'   => 'Front Page',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>Edited</p><!-- /wp:paragraph -->',
			]
		);
		wp_set_post_terms( $template_id, get_stylesheet(), 'wp_theme' );
	}

	/**
	 * Look up the template the Site Editor opens for the front page.
	 *
	 * @return string Template ID.
	 */
	private function lookup_front_page_template() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$request = new WP_REST_Request( 'GET', '/wp/v2/templates/lookup' );
		$request->set_param( 'slug', 'front-page' );
		return (string) ( rest_do_request( $request )->get_data()['id'] ?? '' );
	}

	/**
	 * A front page of latest posts falls through to the home template, which lists them,
	 * instead of the front page template, which would print one post's content.
	 */
	public function test_latest_posts_front_page_renders_home_template() {
		update_option( 'show_on_front', 'posts' );

		$this->assertSame( '', get_front_page_template() );
		get_home_template();
		$this->assertStringEndsWith( '//home', $GLOBALS['_wp_current_template_id'] );
	}

	/**
	 * The Site Editor opens the same template the front end renders.
	 */
	public function test_latest_posts_front_page_opens_home_template_in_site_editor() {
		update_option( 'show_on_front', 'posts' );

		$this->assertNotContains( 'front-page', get_template_hierarchy( 'front-page' ) );
		$this->assertStringEndsWith( '//home', $this->lookup_front_page_template() );
	}

	/**
	 * A static front page keeps the front page template, on the front end and in the Site Editor.
	 */
	public function test_static_front_page_uses_front_page_template() {
		$this->show_page_on_front();

		$this->assertNotSame( '', get_front_page_template() );
		$this->assertStringEndsWith( '//front-page', $GLOBALS['_wp_current_template_id'] );
		$this->assertContains( 'front-page', get_template_hierarchy( 'front-page' ) );
	}

	/**
	 * A front page template edited in the Site Editor keeps rendering a front page of
	 * latest posts, since the publisher may have adapted it for them.
	 */
	public function test_latest_posts_front_page_keeps_customized_front_page_template() {
		update_option( 'show_on_front', 'posts' );
		$this->customize_front_page_template();

		$this->assertNotSame( '', get_front_page_template() );
		$this->assertStringEndsWith( '//front-page', $GLOBALS['_wp_current_template_id'] );
		$this->assertStringEndsWith( '//front-page', $this->lookup_front_page_template() );
	}
}
