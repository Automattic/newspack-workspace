<?php
/**
 * Tests for the full-screen sign-in page.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account;
use Newspack\Reader_Activation;
use Newspack\Sign_In_Page;

/**
 * In page mode, a signed-out reader signs in on a page of its own, with the
 * site's logo, an optional image and a link back to where they were.
 *
 * @group Sign_In_Page
 */
class Newspack_Test_Sign_In_Page_Template extends WP_UnitTestCase {
	/**
	 * The native account page.
	 *
	 * @var int
	 */
	private $account_page_id;

	/**
	 * Set up a native account page in page mode.
	 */
	public function set_up() {
		parent::set_up();
		if ( My_Account::woocommerce_owns_shell() ) {
			$this->markTestSkipped( 'WooCommerce is active; native path not exercised.' );
		}
		$this->set_permalink_structure( '/%postname%/' );
		$this->account_page_id = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_name'  => 'my-account',
				'post_title' => 'My Account',
			]
		);
		update_option( My_Account::PAGE_ID_OPTION, $this->account_page_id );
		Reader_Activation::update_setting( 'sign_in_display', 'page' );
	}

	/**
	 * Sign out.
	 */
	public function tear_down() {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Visit the account page.
	 *
	 * @param array $query Query arguments.
	 */
	private function visit_account( $query = [] ) {
		$this->go_to( add_query_arg( $query, get_permalink( $this->account_page_id ) ) );
	}

	/**
	 * Visit the account page carrying a URL to return to.
	 *
	 * @param string $return_url URL to return to.
	 */
	private function visit_account_returning_to( $return_url ) {
		$this->visit_account( [ 'redirect' => rawurlencode( $return_url ) ] );
	}

	/**
	 * The template WordPress loads for the request, as its template loader picks it.
	 *
	 * @return string
	 */
	private function resolve_template() {
		return apply_filters( 'template_include', apply_filters( 'page_template', 'theme.php', 'page', [ 'page.php' ] ) );
	}

	/**
	 * Create an image attachment.
	 *
	 * @return int Attachment ID.
	 */
	private function create_image() {
		return self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
	}

	/**
	 * Render the page.
	 *
	 * @return string
	 */
	private function render_page() {
		ob_start();
		include Sign_In_Page::get_template_path();
		return ob_get_clean();
	}

	/**
	 * Signed out in page mode, the account page loads the sign-in page; otherwise its usual template.
	 */
	public function test_account_page_uses_the_standalone_template() {
		My_Account::maybe_register_native_hooks();
		$this->visit_account();
		$this->assertSame( Sign_In_Page::get_template_path(), $this->resolve_template() );

		Reader_Activation::update_setting( 'sign_in_display', 'modal' );
		$this->assertStringEndsWith( 'templates/v1/login.php', $this->resolve_template() );

		Reader_Activation::update_setting( 'sign_in_display', 'page' );
		$user_id = self::factory()->user->create();
		update_user_meta( $user_id, Reader_Activation::READER, true );
		update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, true );
		wp_set_current_user( $user_id );
		$this->visit_account();
		$this->assertStringEndsWith( 'templates/v1/my-account.php', $this->resolve_template() );
	}

	/**
	 * The page has the form and the back link, and none of the theme's header.
	 */
	public function test_rendered_page_has_no_theme_chrome() {
		$this->visit_account();

		$html = $this->render_page();

		$this->assertMatchesRegularExpression( '/class="[^"]*\\bnewspack-reader-auth"/', $html );
		$this->assertStringContainsString( 'newspack-sign-in-page__back', $html );
		$this->assertStringContainsString( get_echo( [ Newspack\Newspack_UI_Icons::class, 'print_svg' ], [ 'chevronLeft' ] ), $html );
		$this->assertSame( 0, did_action( 'get_header' ) );
	}

	/**
	 * The body classes say where the image sits, if there is one.
	 */
	public function test_body_classes_follow_the_image_setting() {
		$this->visit_account();
		$classes = Sign_In_Page::body_class( [ 'has-sidebar' ] );
		$this->assertContains( 'newspack-ui', $classes );
		$this->assertContains( 'newspack-sign-in-page', $classes );
		$this->assertContains( 'newspack-sign-in-page--image-none', $classes );
		$this->assertNotContains( 'has-sidebar', $classes );

		Reader_Activation::update_setting( 'sign_in_image', $this->create_image() );
		Reader_Activation::update_setting( 'sign_in_image_position', 'left' );
		$this->assertContains( 'newspack-sign-in-page--image-start', Sign_In_Page::body_class( [] ) );

		Reader_Activation::update_setting( 'sign_in_image_position', 'right' );
		$this->assertContains( 'newspack-sign-in-page--image-end', Sign_In_Page::body_class( [] ) );

		Reader_Activation::update_setting( 'sign_in_display', 'modal' );
		$this->assertSame( [ 'has-sidebar' ], Sign_In_Page::body_class( [ 'has-sidebar' ] ) );
	}

	/**
	 * The back link goes to the page to return to, or home until the script finds a story.
	 */
	public function test_back_link_follows_redirect_story_or_home() {
		$this->visit_account();
		$link = Sign_In_Page::get_back_link();
		$this->assertSame( home_url( '/' ), $link['url'] );
		$this->assertSame( 'Back to homepage', $link['label'] );
		$this->assertNotSame( '', $link['story_label'] );
		$this->assertStringContainsString( 'data-story-label=', $this->render_page() );

		$this->visit_account_returning_to( home_url( '/' ) );
		$link = Sign_In_Page::get_back_link();
		$this->assertSame( home_url( '/' ), $link['url'] );
		$this->assertSame( 'Back to homepage', $link['label'] );
		$this->assertSame( '', $link['story_label'] );
		$this->assertStringNotContainsString( 'data-story-label=', $this->render_page() );

		$story = get_permalink( self::factory()->post->create() );
		$this->visit_account_returning_to( $story );
		$link = Sign_In_Page::get_back_link();
		$this->assertSame( $story, $link['url'] );
		$this->assertSame( 'Continue reading', $link['label'] );
		$this->assertSame( '', $link['story_label'] );

		$about = get_permalink( self::factory()->post->create( [ 'post_type' => 'page' ] ) );
		$this->visit_account_returning_to( $about );
		$link = Sign_In_Page::get_back_link();
		$this->assertSame( $about, $link['url'] );
		$this->assertSame( 'Back to previous page', $link['label'] );

		$this->visit_account_returning_to( 'https://evil.example.test/' );
		$link = Sign_In_Page::get_back_link();
		$this->assertSame( home_url( '/' ), $link['url'] );
		$this->assertSame( 'Back to homepage', $link['label'] );
	}

	/**
	 * The logo is the one chosen for the page, else My Account's site icon, else the site's logo, else its title, else nothing.
	 */
	public function test_logo_falls_back_to_site_icon_then_site_logo_then_title_then_nothing() {
		$this->visit_account();
		$site_icon_id = $this->create_image();
		update_option( 'site_icon', $site_icon_id );
		$site_logo_id = $this->create_image();
		set_theme_mod( 'custom_logo', $site_logo_id );
		$logo_id = $this->create_image();
		Reader_Activation::update_setting( 'sign_in_logo', $logo_id );
		$this->assertStringContainsString( wp_get_attachment_image_url( $logo_id, 'full' ), Sign_In_Page::get_logo_html() );
		$this->assertStringContainsString( 'alt="' . esc_attr( get_bloginfo( 'name' ) ) . '"', Sign_In_Page::get_logo_html() );

		Reader_Activation::update_setting( 'sign_in_logo', 0 );
		$html = Sign_In_Page::get_logo_html();
		$this->assertStringContainsString( 'src="' . esc_url( get_site_icon_url( 192 ) ) . '"', $html );
		$this->assertStringContainsString( 'alt="' . esc_attr( get_bloginfo( 'name' ) ) . '"', $html );
		$this->assertStringNotContainsString( wp_get_attachment_image_url( $site_logo_id, 'full' ), $html );
		$this->assertStringContainsString( 'width="192" height="192"', $html );

		delete_option( 'site_icon' );
		$this->assertStringContainsString( wp_get_attachment_image_url( $site_logo_id, 'full' ), Sign_In_Page::get_logo_html() );

		set_theme_mod( 'custom_logo', false );
		$this->assertStringContainsString( esc_html( get_bloginfo( 'name' ) ), Sign_In_Page::get_logo_html() );

		update_option( 'blogname', '' );
		$this->assertSame( '', Sign_In_Page::get_logo_html() );
	}

	/**
	 * The site icon follows the filter My Account's navigation uses, so both show the same image.
	 */
	public function test_logo_follows_the_my_account_site_logo_filter() {
		$this->visit_account();
		$filter = function () {
			return 'https://example.test/account-logo.png';
		};
		add_filter( 'newspack_my_account_site_logo_url', $filter );
		$html = Sign_In_Page::get_logo_html();
		$page = $this->render_page();
		remove_filter( 'newspack_my_account_site_logo_url', $filter );

		$this->assertStringContainsString( 'src="https://example.test/account-logo.png"', $html );
		$this->assertTrue( Sign_In_Page::logo_has_name( $html ) );
		$this->assertMatchesRegularExpression( '#<h1 class="newspack-sign-in-page__logo">\s*<img [^>]*alt="#', $page );
	}

	/**
	 * The image loads first, and says nothing to screen readers.
	 */
	public function test_image_is_decorative() {
		$this->visit_account();
		$this->assertSame( '', Sign_In_Page::get_image_html() );

		Reader_Activation::update_setting( 'sign_in_image', $this->create_image() );
		$html = Sign_In_Page::get_image_html();
		$this->assertStringContainsString( 'alt=""', $html );
		$this->assertStringContainsString( 'fetchpriority="high"', $html );
		$this->assertStringContainsString( 'newspack-sign-in-page__image', $html );
		$this->assertStringContainsString( 'newspack-sign-in-page__image', $this->render_page() );
	}

	/**
	 * Phones, which hide the image, get a blank in its place instead of downloading it.
	 */
	public function test_image_is_not_downloaded_below_the_tablet_breakpoint() {
		$this->visit_account();
		Reader_Activation::update_setting( 'sign_in_image', $this->create_image() );
		$html = Sign_In_Page::get_image_html();

		$this->assertMatchesRegularExpression( '#^<picture><source media="\(max-width: ' . ( Sign_In_Page::IMAGE_MIN_WIDTH - 1 ) . 'px\)" srcset="data:image/[^"]+" />.*<img [^>]*class="newspack-sign-in-page__image"[^>]*></picture>$#s', $html );
		$this->assertStringContainsString( 'fetchpriority="high"', $html );
	}

	/**
	 * The image shows from newspack-ui's tablet breakpoint, and the logo is sized for the form's width.
	 */
	public function test_sizes_match_the_stylesheet() {
		$scss = NEWSPACK_ABSPATH . 'src/newspack-ui/scss/variables/';
		$this->assertSame( 1, preg_match( '/\$tablet_width:\s*(\d+)px;/', file_get_contents( $scss . '_breakpoints.scss' ), $tablet ) ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
		$this->assertSame( (int) $tablet[1], Sign_In_Page::IMAGE_MIN_WIDTH );
		$this->assertSame( 1, preg_match( '/--newspack-ui-width-s:\s*(\d+)px;/', file_get_contents( $scss . '_index.scss' ), $width ) ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
		$this->assertSame( (int) $width[1], Sign_In_Page::LOGO_WIDTH );
	}

	/**
	 * The site's name, as its logo or its title, is the page's one top-level heading.
	 */
	public function test_logo_is_the_page_heading() {
		$this->visit_account();
		$this->assertSame( 1, preg_match_all( '#<h1 class="newspack-sign-in-page__logo">\s*<span class="newspack-sign-in-page__site-name">' . preg_quote( esc_html( get_bloginfo( 'name' ) ), '#' ) . '</span>\s*</h1>#', $this->render_page() ) );

		set_theme_mod( 'custom_logo', $this->create_image() );
		$html = $this->render_page();
		$this->assertSame( 1, substr_count( $html, '<h1' ) );
		$this->assertMatchesRegularExpression( '#<h1 class="newspack-sign-in-page__logo">\s*<img [^>]*alt="' . preg_quote( esc_attr( get_bloginfo( 'name' ) ), '#' ) . '"#', $html );
		set_theme_mod( 'custom_logo', false );
	}

	/**
	 * The logo chosen for the page is the heading too, named by its alt text.
	 */
	public function test_page_logo_is_the_page_heading() {
		$this->visit_account();
		$logo_id = $this->create_image();
		update_post_meta( $logo_id, '_wp_attachment_image_alt', 'The Daily Example' );
		Reader_Activation::update_setting( 'sign_in_logo', $logo_id );

		$html = $this->render_page();
		$this->assertSame( 1, substr_count( $html, '<h1' ) );
		$this->assertMatchesRegularExpression( '#<h1 class="newspack-sign-in-page__logo">\s*<img [^>]*alt="The Daily Example"#', $html );
	}

	/**
	 * A logo with no alt text, on a site with no title, is shown without an empty heading.
	 */
	public function test_logo_without_a_name_is_not_a_heading() {
		$this->visit_account();
		update_option( 'blogname', '' );
		$logo_id = $this->create_image();
		Reader_Activation::update_setting( 'sign_in_logo', $logo_id );

		$html = $this->render_page();
		$this->assertStringContainsString( wp_get_attachment_image_url( $logo_id, 'full' ), $html );
		$this->assertStringNotContainsString( '<h1', $html );
	}

	/**
	 * On the page, the Continue link still follows a redirect off the site, as OAuth sign-in needs.
	 */
	public function test_continue_link_still_follows_oauth_on_the_page() {
		$this->visit_account_returning_to( 'https://oauth.example.test/authorize' );

		ob_start();
		Reader_Activation::render_auth_form( false );
		$auth_form_html = ob_get_clean();

		$this->assertSame( 1, preg_match( '/<a href="([^"]*)" class="auth-callback/', $auth_form_html, $matches ) );
		$this->assertSame( 'https://oauth.example.test/authorize', html_entity_decode( $matches[1] ) );
	}

	/**
	 * The front-end script knows when it runs on the sign-in page.
	 */
	public function test_script_flags_the_sign_in_page() {
		$this->visit_account();
		Reader_Activation::enqueue_scripts();
		$this->assertStringContainsString( '"sign_in_page":"1"', wp_scripts()->get_data( Reader_Activation::SCRIPT_HANDLE, 'data' ) );
	}
}
