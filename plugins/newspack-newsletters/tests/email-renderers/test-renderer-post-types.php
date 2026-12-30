<?php
/**
 * Class Renderer Post Types Test
 *
 * @package Newspack_Newsletters
 */

use Newspack\Newsletters\Email_Renderers\Editor_Bootstrap;
use Newspack\Newsletters\Email_Renderers\Renderer_Controller;

/**
 * Tests for post types that opt in to the WC renderer, such as newspack-plugin's
 * transactional emails.
 */
class Test_Renderer_Post_Types extends WP_UnitTestCase {
	/**
	 * Stand-in for a post type registered by another plugin.
	 */
	const OPTED_IN = 'test_email_cpt';

	/**
	 * Turn the renderer on and opt the test post type in.
	 */
	public function set_up() {
		parent::set_up();
		Editor_Bootstrap::init();
		register_post_type( self::OPTED_IN, [ 'public' => false ] );
		add_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
		add_filter(
			'newspack_newsletters_woo_renderer_post_types',
			function ( $post_types ) {
				$post_types[] = self::OPTED_IN;
				return $post_types;
			}
		);
	}

	/**
	 * Clean up the post type and the global post.
	 */
	public function tear_down() {
		if ( post_type_exists( self::OPTED_IN ) ) {
			unregister_post_type( self::OPTED_IN );
		}
		unset( $GLOBALS['post'] );
		delete_option( \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_PALETTE_META );
		parent::tear_down();
	}

	/**
	 * Create a post.
	 *
	 * @param string $post_type Post type.
	 * @param string $content   Block markup.
	 * @return \WP_Post
	 */
	private function create( $post_type, $content = '<!-- wp:paragraph --><p>Hello there</p><!-- /wp:paragraph -->' ) {
		return self::factory()->post->create_and_get(
			[
				'post_type'    => $post_type,
				'post_status'  => 'draft',
				'post_content' => $content,
			]
		);
	}

	/**
	 * The editor drops its MJML-only warnings for an email whose post type is opted in.
	 */
	public function test_opted_in_email_counts_as_woo_rendered_content() {
		$GLOBALS['post'] = $this->create( self::OPTED_IN ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->assertTrue( \Newspack_Newsletters_Editor::get_email_editor_data()['is_woo_rendered_content'] );
	}

	/**
	 * The editor is told to use the WC renderer only for post types it renders.
	 * Layouts and ads stay on MJML, whatever the flag says.
	 */
	public function test_editor_data_follows_the_edited_post_type() {
		$expected = [
			\Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT => true,
			self::OPTED_IN                 => true,
			\Newspack_Newsletters_Layouts::NEWSPACK_NEWSLETTERS_LAYOUT_CPT => false,
			\Newspack_Newsletters\Ads::CPT => false,
		];
		foreach ( $expected as $post_type => $uses_woo_renderer ) {
			$GLOBALS['post'] = $this->create( $post_type ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$this->assertSame( $uses_woo_renderer, \Newspack_Newsletters_Editor::get_email_editor_data()['use_woo_renderer'], $post_type );
		}
	}

	/**
	 * With the flag off, no post type uses the WC renderer.
	 */
	public function test_flag_off_uses_mjml_for_every_post_type() {
		add_filter( 'newspack_newsletters_use_woo_renderer', '__return_false', 20 );
		$this->assertFalse( Renderer_Controller::is_active_for( \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT ) );
		$this->assertFalse( Renderer_Controller::is_active_for( self::OPTED_IN ) );
	}

	/**
	 * The endpoint renders an opted-in post type and still refuses a layout.
	 */
	public function test_post_html_renders_opted_in_post_types_only() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$status = function ( $post_type ) {
			$request = new WP_REST_Request( 'GET', '/' . \Newspack_Newsletters::API_NAMESPACE . '/post-html' );
			$request->set_param( 'post_id', $this->create( $post_type )->ID );
			return rest_do_request( $request )->get_status();
		};
		$this->assertSame( 200, $status( self::OPTED_IN ) );
		$this->assertSame( 404, $status( \Newspack_Newsletters_Layouts::NEWSPACK_NEWSLETTERS_LAYOUT_CPT ) );
	}

	/**
	 * A transactional email can be created while a reader is signing in, when its post
	 * type is not registered.
	 */
	public function test_renders_while_the_post_type_is_not_registered() {
		$post = $this->create( self::OPTED_IN );
		unregister_post_type( self::OPTED_IN );
		$this->assertStringContainsString( 'Hello there', Renderer_Controller::render_wc( $post ) );
	}

	/**
	 * Only newsletters are tracked. Other emails are not sent by a newsletter provider,
	 * so the reader's address in the pixel would never be filled in.
	 */
	public function test_only_newsletters_get_the_tracking_pixel() {
		$pixel = 'np-newsletters-pixel';
		$this->assertStringContainsString( $pixel, Renderer_Controller::render_wc( $this->create( \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT ) ) );
		$this->assertStringNotContainsString( $pixel, Renderer_Controller::render_wc( $this->create( self::OPTED_IN ) ) );
	}

	/**
	 * An opted-in email gets its own fonts and the site palette, including the
	 * `white` and `black` names newspack-plugin stores for text on a brand color.
	 */
	public function test_opted_in_email_gets_fonts_and_named_palette_colors() {
		update_option(
			\Newspack_Newsletters::NEWSPACK_NEWSLETTERS_PALETTE_META,
			wp_json_encode(
				[
					'primary'      => '#003da5',
					'primary-text' => 'white',
				]
			)
		);
		$post = $this->create(
			self::OPTED_IN,
			'<!-- wp:group {"backgroundColor":"primary","textColor":"primary-text"} --><div class="wp-block-group has-primary-text-color has-primary-background-color has-text-color has-background"><!-- wp:paragraph --><p>Footer</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
		);
		update_post_meta( $post->ID, 'font_body', 'Arial, Helvetica, sans-serif' );

		$html = Renderer_Controller::render_wc( $post );

		$this->assertMatchesRegularExpression( '/<td class="email-text-block[^>]*(?<!-)color:\s*#fff(fff)?\b[^>]*>\s*<p[^>]*>Footer/i', $html );
		$this->assertMatchesRegularExpression( '/<body[^>]*font-family:\s*Arial/i', $html );
	}

	/**
	 * A placeholder link is filled in at send with a full URL, so the render must not
	 * put a scheme in front of it.
	 */
	public function test_placeholder_button_link_gets_no_scheme() {
		$button = '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="%s">Go</a></div><!-- /wp:button --></div><!-- /wp:buttons -->';

		$html = Renderer_Controller::render_wc( $this->create( self::OPTED_IN, sprintf( $button, '*MAGIC_LINK_URL*' ) ) );
		$this->assertStringContainsString( 'href="*MAGIC_LINK_URL*"', $html );

		$html = Renderer_Controller::render_wc( $this->create( self::OPTED_IN, sprintf( $button, '*SITE_URL*/shop' ) ) );
		$this->assertStringContainsString( 'href="*SITE_URL*/shop"', $html );
	}

	/**
	 * The default transactional emails store the footer link color as a bare palette
	 * name, which is not a CSS color. The link takes the text color around it, as in
	 * the editor.
	 */
	public function test_link_color_stored_as_a_palette_name_is_ignored() {
		$post = $this->create(
			self::OPTED_IN,
			'<!-- wp:group {"style":{"elements":{"link":{"color":{"text":"primary-text"}}},"color":{"text":"#ffffff"}}} --><div class="wp-block-group has-text-color has-link-color" style="color:#ffffff"><!-- wp:paragraph --><p><a href="https://example.com">Site</a></p><!-- /wp:paragraph --></div><!-- /wp:group -->'
		);

		$html = Renderer_Controller::render_wc( $post );

		$this->assertStringNotContainsString( 'color: primary-text', $html );
		$this->assertMatchesRegularExpression( '#<a href="https://example\.com[^>]*color:\s*inherit#', $html );
	}
}
