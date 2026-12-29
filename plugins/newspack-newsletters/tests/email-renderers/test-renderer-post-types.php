<?php
/**
 * Class Renderer Post Types Test
 *
 * @package Newspack_Newsletters
 */

use Newspack\Newsletters\Email_Renderers\Editor_Bootstrap;
use Newspack\Newsletters\Email_Renderers\Renderer_Controller;

/**
 * Every post type edited as an email uses the WC renderer when it is on, including
 * those added by another plugin, such as newspack-plugin's transactional emails.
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
			'newspack_newsletters_email_editor_cpts',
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
		// The MJML renderer keeps the fonts of its last render, which would reach other tests.
		foreach ( [ 'font_header', 'font_body' ] as $font ) {
			$property = new ReflectionProperty( \Newspack_Newsletters_Renderer::class, $font );
			$property->setAccessible( true );
			$property->setValue( null, null );
		}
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
	 * Request a render from a REST route.
	 *
	 * @param string $method    HTTP method.
	 * @param string $route     Route name.
	 * @param string $post_type Type of the post to render.
	 * @return int Response status.
	 */
	private function request_render( $method, $route, $post_type ) {
		$request = new WP_REST_Request( $method, '/' . \Newspack_Newsletters::API_NAMESPACE . '/' . $route );
		$request->set_param( 'post_id', $this->create( $post_type )->ID );
		$request->set_param( 'content', '' );
		return rest_do_request( $request )->get_status();
	}

	/**
	 * Every post type edited as an email.
	 *
	 * @return array[]
	 */
	public function email_post_types() {
		return [
			'newsletter'  => [ \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT ],
			'layout'      => [ \Newspack_Newsletters_Layouts::NEWSPACK_NEWSLETTERS_LAYOUT_CPT ],
			'ad'          => [ \Newspack_Newsletters\Ads::CPT ],
			'other email' => [ self::OPTED_IN ],
		];
	}

	/**
	 * With the flag on, nothing is rendered with MJML, even for an editor that was
	 * opened earlier and still asks for it.
	 *
	 * @dataProvider email_post_types
	 *
	 * @param string $post_type Post type.
	 */
	public function test_flag_on_never_uses_mjml( $post_type ) {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		\Newspack_Newsletters_Layouts::register_layout_cpt();

		$this->assertTrue( \Newspack_Newsletters_Editor::get_email_editor_data()['use_woo_renderer'] );
		$this->assertSame( 200, $this->request_render( 'GET', 'post-html', $post_type ) );
		$this->assertSame( 409, $this->request_render( 'POST', 'post-mjml', $post_type ) );
	}

	/**
	 * With the flag off, everything is rendered with MJML.
	 *
	 * @dataProvider email_post_types
	 *
	 * @param string $post_type Post type.
	 */
	public function test_flag_off_uses_mjml( $post_type ) {
		add_filter( 'newspack_newsletters_use_woo_renderer', '__return_false', 20 );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		\Newspack_Newsletters_Layouts::register_layout_cpt();

		$this->assertFalse( \Newspack_Newsletters_Editor::get_email_editor_data()['use_woo_renderer'] );
		$this->assertFalse( Renderer_Controller::is_active_for( $post_type ) );
		$this->assertSame( 200, $this->request_render( 'POST', 'post-mjml', $post_type ) );
	}

	/**
	 * A click on an ad is refused unless the ad's saved HTML holds the link, so the WC
	 * render has to keep links in a form the click handler finds.
	 */
	public function test_ad_click_is_accepted_after_a_wc_render() {
		$url = 'https://example.com/spring%20sale/?a=1&b=2';
		$ad  = $this->create( \Newspack_Newsletters\Ads::CPT, '<!-- wp:paragraph --><p><a href="' . esc_url( $url ) . '">Buy</a></p><!-- /wp:paragraph -->' );
		update_post_meta( $ad->ID, \Newspack_Newsletters::EMAIL_HTML_META, wp_slash( Renderer_Controller::render_wc( $ad ) ) );

		$newsletter = $this->create( \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT, '<!-- wp:newspack-newsletters/ad {"adId":"' . $ad->ID . '"} /-->' );
		$this->assertSame( 1, preg_match( '/<a href="([^"]*np_newsletters_click[^"]*)"/', Renderer_Controller::render_wc( $newsletter ), $link ) );
		parse_str( (string) wp_parse_url( html_entity_decode( $link[1] ), PHP_URL_QUERY ), $query );
		$query['em'] = 'reader@example.test';

		$clicked = null;
		add_action(
			'newspack_newsletters_tracking_click',
			function ( $ad_id, $email, $destination ) use ( &$clicked ) {
				$clicked = [ $ad_id, $destination ];
			},
			10,
			3
		);
		$previous_get = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$_GET         = $query;
		wp_set_current_user( 0 );
		try {
			\Newspack_Newsletters\Tracking\Click::handle_click( false );
		} finally {
			$_GET = $previous_get;
		}

		$this->assertSame( $ad->ID, $clicked[0] );
		$this->assertStringStartsWith( 'https://example.com/spring%20sale/', $clicked[1] );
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
		foreach ( [ \Newspack_Newsletters_Layouts::NEWSPACK_NEWSLETTERS_LAYOUT_CPT, \Newspack_Newsletters\Ads::CPT, self::OPTED_IN ] as $post_type ) {
			$this->assertStringNotContainsString( $pixel, Renderer_Controller::render_wc( $this->create( $post_type ) ), $post_type );
		}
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
