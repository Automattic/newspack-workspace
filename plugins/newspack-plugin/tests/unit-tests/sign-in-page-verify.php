<?php
/**
 * Tests for verifying a reader's email on the sign-in page.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account;
use Newspack\Reader_Activation;
use Newspack\Sign_In_Page;

/**
 * In page mode, a signed-in reader who must verify their email enters the code
 * on the sign-in page, then goes where they were headed.
 *
 * @group Sign_In_Page
 */
class Newspack_Test_Sign_In_Page_Verify extends WP_UnitTestCase {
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
		My_Account::maybe_register_native_hooks();
	}

	/**
	 * Sign out and clear the request.
	 */
	public function tear_down() {
		unset( $_REQUEST['nonce'], $_POST['nonce'], $_POST['redirect'], $_SERVER['HTTP_ACCEPT'] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Sign in a reader.
	 *
	 * @param bool $verified Whether their email is verified.
	 * @return int User ID.
	 */
	private function sign_in_reader( $verified = false ) {
		$user_id = self::factory()->user->create();
		update_user_meta( $user_id, Reader_Activation::READER, true );
		update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, $verified );
		wp_set_current_user( $user_id );
		return $user_id;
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
	 * The template WordPress loads for the request.
	 *
	 * @return string
	 */
	private function resolve_template() {
		return apply_filters( 'template_include', apply_filters( 'page_template', 'theme.php', 'page', [ 'page.php' ] ) );
	}

	/**
	 * The reader-activation script's data.
	 *
	 * @return array
	 */
	private function script_config() {
		$GLOBALS['wp_scripts'] = null;
		Reader_Activation::enqueue_scripts();
		$data = wp_scripts()->get_data( Reader_Activation::SCRIPT_HANDLE, 'data' );
		$this->assertSame( 1, preg_match( '/var newspack_ras_config = (\{.*\});/', $data, $matches ) );
		return json_decode( $matches[1], true );
	}

	/**
	 * An unverified reader gets the page, with the sign-in form, not the account pages.
	 */
	public function test_unverified_reader_gets_the_page_with_the_form() {
		$this->sign_in_reader();
		$this->visit_account();

		$this->assertSame( Sign_In_Page::get_template_path(), $this->resolve_template() );

		ob_start();
		include Sign_In_Page::get_template_path();
		$html = ob_get_clean();

		$this->assertMatchesRegularExpression( '/class="[^"]*\\bnewspack-reader-auth"/', $html );
		$this->assertStringContainsString( 'name="otp_code"', $html );
		$this->assertStringNotContainsString( 'newspack-my-account__verify-card', $html );
	}

	/**
	 * The modal's form is left out: it would end the flow for a reader who is already signed in.
	 */
	public function test_verify_page_has_no_sign_in_modal() {
		$this->sign_in_reader();
		$this->visit_account();
		$this->assertStringNotContainsString( 'newspack-reader-auth-modal', get_echo( [ Reader_Activation::class, 'render_auth_modal' ] ) );

		$this->visit_account( [ 'verify' => 'manual' ] );
		$this->assertStringContainsString( 'newspack-reader-auth-modal', get_echo( [ Reader_Activation::class, 'render_auth_modal' ] ) );
	}

	/**
	 * Asking to be emailed a link keeps the account page's own prompt, and a verified reader gets their account.
	 */
	public function test_manual_verify_and_verified_reader_get_the_account_pages() {
		$this->sign_in_reader();
		$this->visit_account( [ 'verify' => 'manual' ] );
		$this->assertStringEndsWith( 'templates/v1/my-account.php', $this->resolve_template() );

		$this->sign_in_reader( true );
		$this->visit_account();
		$this->assertStringEndsWith( 'templates/v1/my-account.php', $this->resolve_template() );
	}

	/**
	 * The script can send the code, and knows where the reader goes once verified.
	 */
	public function test_script_data_carries_the_nonce_and_return_url() {
		$this->sign_in_reader();
		$story = home_url( '/story/' );
		$this->visit_account( [ 'redirect' => rawurlencode( $story ) ] );

		$config = $this->script_config();

		$this->assertSame( '1', $config['sign_in_page'] );
		$this->assertSame( $story, $config['sign_in_return_url'] );
		$this->assertSame( 1, wp_verify_nonce( $config['account_verification_nonce'], 'newspack_reader_registration_verification' ) );
	}

	/**
	 * Without a page to return to, the reader goes to My Account.
	 */
	public function test_return_url_defaults_to_my_account() {
		$this->sign_in_reader();
		$this->visit_account();

		$this->assertSame( My_Account::get_endpoint_url(), $this->script_config()['sign_in_return_url'] );
	}

	/**
	 * Off the page, the script carries none of it.
	 */
	public function test_script_data_only_on_a_verify_request() {
		$this->sign_in_reader();
		$this->visit_account( [ 'verify' => 'manual' ] );

		$config = $this->script_config();

		$this->assertArrayNotHasKey( 'sign_in_return_url', $config );
		$this->assertArrayNotHasKey( 'account_verification_nonce', $config );
	}

	/**
	 * Without JavaScript the reader gets a link to the account page's own prompt.
	 */
	public function test_noscript_link_on_the_page() {
		$this->sign_in_reader();
		$this->visit_account();

		$this->assertStringContainsString(
			esc_url( add_query_arg( 'verify', 'manual', My_Account::get_endpoint_url() ) ),
			get_echo( [ Newspack\My_Account_Sign_In_Redirect::class, 'render_noscript_link' ] )
		);
	}

	/**
	 * Ask for a verification code by email, as the sign-in page's form does.
	 *
	 * @param string $redirect The page the form asks the emailed link to return to.
	 * @return string|null The URL the emailed link returns the reader to.
	 */
	private function request_emailed_link( $redirect ) {
		$this->sign_in_reader();
		add_filter( 'pre_wp_mail', '__return_true' );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			fn() => function () {
				throw new WPDieException();
			}
		);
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
		$nonce                  = wp_create_nonce( 'newspack_reader_registration_verification' );
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		$_REQUEST['nonce']      = $nonce;
		$_POST['nonce']         = $nonce;
		$_POST['redirect']      = $redirect;

		ob_start();
		try {
			Newspack\Blocks\ReaderRegistration\process_verification_request();
		} catch ( WPDieException $e ) {
			unset( $e );
		}
		ob_end_clean();

		return $link_redirect;
	}

	/**
	 * The emailed code's link returns the reader to the page they came from.
	 */
	public function test_emailed_link_returns_to_the_story() {
		$this->assertSame( home_url( '/story/' ), $this->request_emailed_link( home_url( '/story/' ) ) );
	}

	/**
	 * The emailed code's link never leads off the site.
	 */
	public function test_emailed_link_drops_an_off_site_page() {
		$this->assertSame( '', $this->request_emailed_link( 'https://evil.example.test/' ) );
	}

	/**
	 * In modal mode, the emailed code's link returns only to an account page, as before.
	 */
	public function test_emailed_link_in_modal_mode_drops_a_story() {
		Reader_Activation::update_setting( 'sign_in_display', 'modal' );
		$this->assertSame( '', $this->request_emailed_link( home_url( '/story/' ) ) );
	}
}
