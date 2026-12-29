<?php
/**
 * Tests for sending readers to the sign-in page.
 *
 * @package Newspack\Tests
 */

use Newspack\Blocks\My_Account_Button\My_Account_Button_Block;
use Newspack\My_Account;
use Newspack\My_Account_Sign_In_Redirect;
use Newspack\Reader_Activation;
use Newspack\Sign_In_Page;

/**
 * In page mode, every way to sign in leads to the account page, which returns
 * the reader to where they were.
 *
 * @group Sign_In_Page
 */
class Newspack_Test_Sign_In_Page_Routing extends WP_UnitTestCase {
	/**
	 * The native account page.
	 *
	 * @var int
	 */
	private $account_page_id;

	/**
	 * The request method before the test.
	 *
	 * @var string|null
	 */
	private $request_method;

	/**
	 * Set up a native account page in page mode.
	 */
	public function set_up() {
		parent::set_up();
		$this->request_method = $_SERVER['REQUEST_METHOD'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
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
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	/**
	 * Restore the request and sign out.
	 */
	public function tear_down() {
		if ( null === $this->request_method ) {
			unset( $_SERVER['REQUEST_METHOD'] );
		} else {
			$_SERVER['REQUEST_METHOD'] = $this->request_method;
		}
		unset( $_POST['reader-activation-auth-form'], $_POST['action'], $_POST['npe'], $_POST['redirect_url'], $_SERVER['HTTP_REFERER'] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * The account page URL.
	 *
	 * @return string
	 */
	private function account_url() {
		return get_permalink( $this->account_page_id );
	}

	/**
	 * The account page URL carrying a URL to return to.
	 *
	 * @param string $return_url URL to return to.
	 * @return string
	 */
	private function account_url_returning_to( $return_url ) {
		return add_query_arg( 'redirect', rawurlencode( $return_url ), $this->account_url() );
	}

	/**
	 * Visit the account page.
	 *
	 * @param array $query Query arguments.
	 */
	private function visit_account( $query = [] ) {
		$this->go_to( add_query_arg( $query, $this->account_url() ) );
	}

	/**
	 * The account link in the header menu.
	 *
	 * @return string
	 */
	private function account_link() {
		return Reader_Activation::nav_menu_items(
			'',
			[
				'theme_location' => 'tertiary-menu',
				'menu_id'        => 'tertiary-menu',
				'menu_class'     => 'menu',
			]
		);
	}

	/**
	 * Sign in a reader whose email is not verified.
	 *
	 * @return int User ID.
	 */
	private function sign_in_unverified_reader() {
		$user_id = self::factory()->user->create();
		update_user_meta( $user_id, Reader_Activation::READER, true );
		update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, false );
		wp_set_current_user( $user_id );
		return $user_id;
	}

	/**
	 * A signed-out reader's account link goes to the page, returning them to the story.
	 */
	public function test_signed_out_account_link_points_at_the_page() {
		$this->go_to( home_url( '/story/' ) );

		$link = $this->account_link();

		$this->assertStringContainsString( 'href="' . esc_url( Sign_In_Page::get_url( home_url( '/story/' ) ) ) . '"', $link );
		$this->assertStringContainsString( 'data-newspack-reader-account-link', $link );
	}

	/**
	 * In modal mode the account link opens the modal, as it always has.
	 */
	public function test_modal_mode_account_link_is_unchanged() {
		Reader_Activation::update_setting( 'sign_in_display', 'modal' );
		$this->go_to( home_url( '/story/' ) );

		$this->assertStringContainsString( 'href="#"', $this->account_link() );
	}

	/**
	 * On the sign-in page the account link keeps the story to return to, without nesting the page in itself.
	 */
	public function test_account_link_on_the_sign_in_page_does_not_nest() {
		$story = home_url( '/story/' );
		$this->visit_account( [ 'redirect' => rawurlencode( $story ) ] );

		$link = $this->account_link();

		$this->assertStringContainsString( 'href="' . esc_url( Sign_In_Page::get_url( $story ) ) . '"', $link );
		$this->assertStringNotContainsString( rawurlencode( rawurlencode( $story ) ), $link );
		$this->assertSame( 1, substr_count( $link, 'redirect=' ) );
	}

	/**
	 * The My Account Button block goes to the page when signed out, and to the account when signed in.
	 */
	public function test_my_account_button_block_points_at_the_page() {
		$this->go_to( home_url( '/story/' ) );

		$html = My_Account_Button_Block::render_block( [] );
		$this->assertStringContainsString( 'href="' . esc_url( Sign_In_Page::get_url( home_url( '/story/' ) ) ) . '"', $html );
		$this->assertStringContainsString( 'data-newspack-reader-account-link', $html );

		wp_set_current_user( self::factory()->user->create() );
		$html = My_Account_Button_Block::render_block( [] );
		$this->assertStringContainsString( 'href="' . esc_url( My_Account::get_endpoint_url() ) . '"', $html );
	}

	/**
	 * A signed-out reader who asks for My Account signs in on it.
	 */
	public function test_signed_out_reader_stays_on_the_page() {
		$this->visit_account();

		$this->assertSame( '', My_Account_Sign_In_Redirect::get_redirect_url() );
	}

	/**
	 * A reader who has to verify their email does it on the page, unless they asked to be emailed a link.
	 */
	public function test_unverified_reader_stays_on_the_page() {
		$this->sign_in_unverified_reader();
		$this->visit_account();

		$this->assertSame( '', My_Account_Sign_In_Redirect::get_redirect_url() );
		$this->assertTrue( Sign_In_Page::is_verify_request() );

		$this->visit_account( [ 'verify' => 'manual' ] );
		$this->assertFalse( Sign_In_Page::is_verify_request() );
	}

	/**
	 * Only page mode verifies on the page.
	 */
	public function test_modal_mode_is_not_a_verify_request() {
		Reader_Activation::update_setting( 'sign_in_display', 'modal' );
		$this->sign_in_unverified_reader();
		$this->visit_account();

		$this->assertFalse( Sign_In_Page::is_verify_request() );
	}

	/**
	 * The verify card sends the reader to the page.
	 */
	public function test_verify_url_points_at_the_page() {
		$this->sign_in_unverified_reader();
		$this->visit_account();

		$this->assertSame( My_Account::get_endpoint_url(), My_Account_Sign_In_Redirect::get_verify_url() );
	}

	/**
	 * An unverified reader sent to verify for one account URL gets a page that returns there,
	 * not that URL itself, which would send them to verify again.
	 */
	public function test_verify_url_carries_where_to_return_to() {
		$this->sign_in_unverified_reader();
		$this->visit_account();
		$return_url = My_Account::get_endpoint_url( 'edit-account' );

		$verify_url = My_Account_Sign_In_Redirect::get_verify_url( $return_url );

		$this->assertSame( My_Account::get_endpoint_url(), strtok( $verify_url, '?' ) );
		wp_parse_str( (string) wp_parse_url( $verify_url, PHP_URL_QUERY ), $query );
		$this->assertSame( $return_url, Sign_In_Page::get_return_url_from_query( $query ) );
	}

	/**
	 * Ask for a sign-in link from a page, and return where the link sends the reader.
	 *
	 * @param string $page_url The page the form is on, which the auth form script posts as the redirect URL.
	 * @param string $email    The reader's email address.
	 * @return string The page the emailed link returns the reader to.
	 */
	private function request_sign_in_link_from( $page_url, $email ) {
		add_filter( 'pre_wp_mail', '__return_true' );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			fn() => function () {
				throw new WPDieException();
			}
		);
		Reader_Activation::register_reader( $email, 'Link Reader', false );
		wp_set_current_user( 0 );
		$link_redirect = null;
		add_filter(
			'newspack_magic_link_email_config',
			function ( $config, $type, $user, $redirect_to ) use ( &$link_redirect ) {
				$link_redirect = $redirect_to;
				return $config;
			},
			10,
			4
		);
		$_SERVER['HTTP_REFERER'] = $page_url;
		$_POST                   = [
			'reader-activation-auth-form' => '1',
			'action'                      => 'link',
			'npe'                         => $email,
			'redirect_url'                => $page_url,
		];

		ob_start();
		try {
			Reader_Activation::process_auth_form();
		} catch ( WPDieException $e ) {
			unset( $e );
		}
		ob_end_clean();

		$this->assertNotNull( $link_redirect, 'No sign-in link was sent.' );
		return $link_redirect;
	}

	/**
	 * The emailed link returns the reader to the story they signed in from, never off the site.
	 */
	public function test_magic_link_returns_to_the_same_site_redirect() {
		$story = home_url( '/story/' );
		$this->assertSame( $story, $this->request_sign_in_link_from( $this->account_url_returning_to( $story ), 'story-reader@example.test' ) );

		$page_url = $this->account_url_returning_to( 'https://evil.example.test/' );
		$this->assertSame( $page_url, $this->request_sign_in_link_from( $page_url, 'other-reader@example.test' ) );
	}

	/**
	 * The sign-in page with a story to return to is kept out of search results; the account page is not.
	 */
	public function test_sign_in_page_with_redirect_is_not_indexed() {
		$this->visit_account( [ 'redirect' => rawurlencode( home_url( '/story/' ) ) ] );
		$this->assertStringContainsString( 'noindex', get_echo( 'wp_robots' ) );

		$this->visit_account();
		$this->assertStringNotContainsString( 'noindex', get_echo( 'wp_robots' ) );
	}

	/**
	 * In modal mode, My Account still sends a signed-out reader to the modal on the homepage.
	 */
	public function test_modal_mode_keeps_the_homepage_redirect() {
		Reader_Activation::update_setting( 'sign_in_display', 'modal' );
		$this->visit_account();

		$this->assertSame(
			home_url( '/' ) . '?redirect=' . rawurlencode( $this->account_url() ) . '#signin_modal',
			My_Account_Sign_In_Redirect::get_redirect_url()
		);
	}

	/**
	 * The front-end script knows how readers sign in.
	 */
	public function test_script_config_carries_the_display() {
		$this->go_to( home_url( '/story/' ) );
		Reader_Activation::enqueue_scripts();
		$config = wp_scripts()->get_data( Reader_Activation::SCRIPT_HANDLE, 'data' );

		$this->assertStringContainsString( '"sign_in_display":"page"', $config );
		$this->assertStringNotContainsString( '"sign_in_page":"1"', $config );
	}

	/**
	 * Register a new reader on a page, and return the auth form's response.
	 *
	 * @param string $page_url The page the form is on, which the auth form script posts as the redirect URL.
	 * @param string $email    The reader's email address.
	 * @return array The response data.
	 */
	private function register_from( $page_url, $email ) {
		add_filter( 'pre_wp_mail', '__return_true' );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			fn() => function () {
				throw new WPDieException();
			}
		);
		$this->go_to( strtok( $page_url, '?' ) );
		$_SERVER['HTTP_REFERER'] = $page_url;
		$_POST                   = [
			'reader-activation-auth-form' => '1',
			'action'                      => 'register',
			'npe'                         => $email,
			'redirect_url'                => $page_url,
		];

		ob_start();
		try {
			Reader_Activation::process_auth_form();
		} catch ( WPDieException $e ) {
			unset( $e );
		}
		$response = json_decode( ob_get_clean(), true );

		$this->assertTrue( ! empty( $response['data']['registered'] ), 'The reader was not registered.' );
		return $response['data'];
	}

	/**
	 * A reader who registers on the page goes on to the page they came from, else to My Account.
	 */
	public function test_registration_on_the_page_returns_to_the_redirect() {
		$story    = home_url( '/story/' );
		$response = $this->register_from( $this->account_url_returning_to( $story ), 'new-story-reader@example.test' );
		$this->assertSame( $story, $response['redirect_to'] );
		$this->assertSame( $story, $response['metadata']['current_page_url'] );

		wp_set_current_user( 0 );
		$response = $this->register_from( $this->account_url(), 'new-account-reader@example.test' );
		$this->assertSame( My_Account::get_endpoint_url(), $response['redirect_to'] );
	}

	/**
	 * In modal mode, registering on the account page works as it always has.
	 */
	public function test_modal_mode_registration_is_unchanged() {
		Reader_Activation::update_setting( 'sign_in_display', 'modal' );
		$story    = home_url( '/story/' );
		$response = $this->register_from( $this->account_url_returning_to( $story ), 'modal-reader@example.test' );

		$this->assertArrayNotHasKey( 'redirect_to', $response );
		$this->assertSame( $this->account_url(), $response['metadata']['current_page_url'] );
	}
}
