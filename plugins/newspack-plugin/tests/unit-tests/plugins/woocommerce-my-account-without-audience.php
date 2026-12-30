<?php
/**
 * Tests Newspack's My Account with Audience Management off, which only the Newspack
 * Block Theme gets.
 *
 * @package Newspack\Tests
 */

use Newspack\Block_Theme_Guard;
use Newspack\Blocks\My_Account_Button\My_Account_Button_Block;
use Newspack\Emails;
use Newspack\Group_Subscription_MyAccount;
use Newspack\My_Account_Donations;
use Newspack\My_Account_Invoices;
use Newspack\My_Account_UI_V1;
use Newspack\Perfmatters;
use Newspack\Reader_Activation;
use Newspack\Wizards\Newspack\Emails_Section;
use Newspack\WooCommerce_Connection;
use Newspack\WooCommerce_My_Account;

/**
 * Tests for My Account without Audience Management.
 *
 * Runs in separate processes, since the WooCommerce class these tests define can't be
 * removed again.
 *
 * @group my-account-without-audience
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Newspack_Test_WooCommerce_My_Account_Without_Audience extends WP_UnitTestCase {
	/**
	 * Handlers that must only ever be hooked with Newspack's My Account.
	 */
	const ACCOUNT_HOOKS = [
		'template_redirect'                => [ 'handle_messages', 'handle_password_reset_request', 'handle_delete_account', 'redirect_to_account_details', 'edit_account_prevent_email_update', 'handle_cancel_email_change', 'handle_verify_email_change' ],
		'rest_request_before_callbacks'    => [ 'rest_prevent_email_update' ],
		'woocommerce_save_account_details' => [ 'handle_email_change_request' ],
		'init'                             => [ 'load_ui' ],
	];

	/**
	 * Turn Audience Management off and stand in for WooCommerce.
	 */
	public function set_up() {
		parent::set_up();
		if ( ! str_starts_with( $this->getName( false ), 'test_without_newsletters' ) ) {
			require_once __DIR__ . '/../../mocks/newsletters-mocks.php';
		}
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		if ( str_starts_with( $this->getName( false ), 'test_without_woocommerce' ) ) {
			return;
		}
		require_once __DIR__ . '/../../mocks/wc-mocks.php';
		require_once __DIR__ . '/../../mocks/wc-my-account.php';
		foreach ( [ 'subscriptions_database', 'orders_database', 'products_database' ] as $database ) {
			$GLOBALS[ $database ] = [];
		}
		if ( ! class_exists( 'WooCommerce' ) ) {
			eval( 'class WooCommerce {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test-only stub, isolated to a separate process.
		}
	}

	/**
	 * Store the active theme, as a site has it.
	 *
	 * @param string $template Template slug.
	 */
	private function use_theme( $template ) {
		remove_filter( 'pre_update_option_template', [ Block_Theme_Guard::class, 'guard_template' ], 10 );
		update_option( 'template', $template );
	}

	/**
	 * Create a signed-in reader.
	 *
	 * @return int User ID.
	 */
	private function sign_in_reader() {
		$user_id = self::factory()->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => 'reader@example.test',
			]
		);
		wp_set_current_user( $user_id );
		return $user_id;
	}

	/**
	 * The My Account handlers hooked after running the class's own setup.
	 *
	 * @return string[]
	 */
	private function hooked_handlers() {
		WooCommerce_My_Account::init();
		$hooked = [];
		foreach ( self::ACCOUNT_HOOKS as $hook => $handlers ) {
			foreach ( $handlers as $handler ) {
				if ( false !== has_filter( $hook, [ WooCommerce_My_Account::class, $handler ] ) ) {
					$hooked[] = $handler;
				}
			}
		}
		return $hooked;
	}

	/**
	 * The classic theme keeps WooCommerce's My Account: none of the handlers is hooked,
	 * no UI loads, and WordPress still tells readers that their address changed.
	 */
	public function test_classic_theme_keeps_woocommerce_account() {
		$this->use_theme( 'newspack-theme' );

		$this->assertFalse( WooCommerce_My_Account::is_newspack_account_active() );
		$this->assertFalse( WooCommerce_My_Account::is_ui_v1_active() );
		$this->assertSame( [], $this->hooked_handlers() );
		WooCommerce_My_Account::load_ui();
		$this->assertFalse( has_filter( 'wc_get_template', [ My_Account_UI_V1::class, 'wc_get_template' ] ) );
		$this->assertTrue( apply_filters( 'send_email_change_email', true, [], [] ) );

		$items = [
			'dashboard'       => 'Dashboard',
			'downloads'       => 'Downloads',
			'customer-logout' => 'Log out',
		];
		$this->sign_in_reader();
		$this->assertSame( $items, WooCommerce_My_Account::my_account_menu_items( $items ) );
	}

	/**
	 * The Newspack Block Theme gets every handler, the email change guards included.
	 */
	public function test_block_theme_gets_newspack_account() {
		$this->use_theme( 'newspack-block-theme' );

		$this->assertTrue( WooCommerce_My_Account::is_newspack_account_active() );
		$this->assertTrue( WooCommerce_My_Account::is_ui_v1_active() );
		$this->assertSame( array_merge( ...array_values( self::ACCOUNT_HOOKS ) ), $this->hooked_handlers() );
		$this->assertLessThan( 10, has_action( 'template_redirect', [ WooCommerce_My_Account::class, 'edit_account_prevent_email_update' ] ), 'Before WooCommerce saves the form, whichever plugin loads first.' );
		WooCommerce_My_Account::load_ui();
		$this->assertNotFalse( has_filter( 'wc_get_template', [ My_Account_UI_V1::class, 'wc_get_template' ] ) );
	}

	/**
	 * Version overrides count on the classic theme and not on the Block Theme.
	 */
	public function test_version_overrides_do_not_apply_to_the_block_theme() {
		add_filter( 'newspack_my_account_version', fn() => '0.0.0' );

		$this->use_theme( 'newspack-theme' );
		$this->assertSame( '0.0.0', WooCommerce_My_Account::get_version() );

		$this->use_theme( 'newspack-block-theme' );
		$this->assertSame( '1.0.0', WooCommerce_My_Account::get_version() );
	}

	/**
	 * What needs Audience Management stays off: verification never locks the account, and
	 * there is no group page.
	 */
	public function test_audience_management_features_stay_off() {
		$this->use_theme( 'newspack-block-theme' );
		$user_id = $this->sign_in_reader();
		update_user_meta( $user_id, Reader_Activation::READER, true );
		update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, false );

		$this->assertFalse( WooCommerce_My_Account::is_account_locked_for_user( $user_id ) );
		$this->assertFalse( Group_Subscription_MyAccount::is_group_page_available() );
	}

	/**
	 * WooCommerce saves whatever address the account form posts, so the guard puts the
	 * current one back before it does.
	 */
	public function test_posted_email_is_ignored() {
		$this->use_theme( 'newspack-block-theme' );
		$this->sign_in_reader();

		$_POST['account_email'] = 'someone@example.test';
		WooCommerce_My_Account::edit_account_prevent_email_update();
		$posted = $_POST['account_email']; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput
		unset( $_POST['account_email'] );

		$this->assertSame( 'reader@example.test', $posted );
	}

	/**
	 * The REST users endpoint can't change the address either.
	 */
	public function test_rest_email_change_is_refused() {
		$this->use_theme( 'newspack-block-theme' );
		$user_id = $this->sign_in_reader();
		WooCommerce_My_Account::init();

		$request = new WP_REST_Request( 'PUT', '/wp/v2/users/me' );
		$request->set_body_params( [ 'email' => 'someone@example.test' ] );
		$this->assertSame( 403, rest_get_server()->dispatch( $request )->get_status() );
		$this->assertSame( 'reader@example.test', get_userdata( $user_id )->user_email );
	}

	/**
	 * An address only changes through the link sent to it. A reader who was verified
	 * stays so, because that link proves the new address; one who wasn't stays unverified.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $verified Whether the reader had verified the old address.
	 */
	public function test_email_changes_only_through_the_emailed_link( $verified ) {
		$this->use_theme( 'newspack-block-theme' );
		$user_id = $this->sign_in_reader();
		update_user_meta( $user_id, Reader_Activation::READER, true );
		update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, $verified );
		Emails::reset_email_configs_cache();

		$this->assertTrue( WooCommerce_My_Account::request_email_change( $user_id, 'new@example.test' ) );
		$this->assertSame( 'reader@example.test', get_userdata( $user_id )->user_email );

		$tokens = get_user_meta( $user_id, WooCommerce_My_Account::PENDING_EMAIL_CHANGE_TOKENS_META, true );
		reset_phpmailer_instance();
		$this->assertTrue( WooCommerce_My_Account::verify_email_change( $user_id, $tokens['verify'] ) );
		$this->assertSame( 'new@example.test', get_userdata( $user_id )->user_email );
		$this->assertSame( $verified, Reader_Activation::is_reader_verified( get_userdata( $user_id ) ) );

		$told = array_map( fn( $sent ) => $sent['to'][0][0], tests_retrieve_phpmailer_instance()->mock_sent );
		$this->assertContains( 'reader@example.test', $told, 'WordPress tells the old address that the email changed.' );
	}

	/**
	 * Setting a password clears the "without a password" flag, so changing it again asks
	 * for the current one.
	 */
	public function test_password_flag_clears() {
		$this->use_theme( 'newspack-block-theme' );
		$user_id = $this->sign_in_reader();
		WooCommerce_My_Account::init();

		update_user_meta( $user_id, Reader_Activation::WITHOUT_PASSWORD, true );
		reset_password( get_userdata( $user_id ), 'a-new-password' );
		$this->assertFalse( Reader_Activation::is_reader_without_password( $user_id ), 'After a reset.' );

		update_user_meta( $user_id, Reader_Activation::WITHOUT_PASSWORD, true );
		wp_update_user(
			[
				'ID'        => $user_id,
				'user_pass' => 'another-new-password',
			]
		);
		$this->assertFalse( Reader_Activation::is_reader_without_password( $user_id ), 'After an update.' );
	}

	/**
	 * Donations and invoices come with Newspack's My Account, and not on the classic theme.
	 *
	 * @testWith ["newspack-theme", false]
	 *           ["newspack-block-theme", true]
	 *
	 * @param string $theme   Active theme.
	 * @param bool   $has_ours Whether the site gets them.
	 */
	public function test_donations_and_invoices_follow_the_account( $theme, $has_ours ) {
		$this->use_theme( $theme );
		remove_all_actions( 'init' );
		remove_all_filters( 'woocommerce_get_query_vars' );

		My_Account_Donations::init();
		$this->assertSame( $has_ours, false !== has_action( 'init', [ My_Account_Donations::class, 'register_hooks' ] ) );
		My_Account_Invoices::register_hooks();
		$this->assertSame( $has_ours, false !== has_filter( 'woocommerce_get_query_vars', [ My_Account_Invoices::class, 'add_query_vars' ] ) );
	}

	/**
	 * "Forgot password" sends WooCommerce's email, whose link opens My Account, and not
	 * again right away.
	 */
	public function test_forgot_password_sends_woocommerce_email_once() {
		$this->use_theme( 'newspack-block-theme' );
		$user_id = $this->sign_in_reader();
		if ( ! function_exists( 'WC' ) ) {
			eval( 'function WC() { return new class() { public function mailer() {} }; }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test-only stub, isolated to a separate process.
		}
		$logins = [];
		add_action(
			'woocommerce_reset_password_notification',
			function( $login, $key ) use ( &$logins ) {
				$this->assertInstanceOf( WP_User::class, check_password_reset_key( $key, $login ) );
				$logins[] = $login;
			},
			10,
			2
		);
		// Its public caller reads the request with filter_input() and exits after redirecting.
		$send = new ReflectionMethod( WooCommerce_My_Account::class, 'send_password_reset_email' );
		$send->setAccessible( true );

		$this->assertTrue( $send->invoke( null, get_userdata( $user_id ) ) );
		$this->assertWPError( $send->invoke( null, get_userdata( $user_id ) ) );
		$this->assertSame( [ get_userdata( $user_id )->user_login ], $logins );
	}

	/**
	 * Without Newspack Newsletters the site can't email the links that confirm an email
	 * change or an account deletion, so My Account offers neither.
	 */
	public function test_without_newsletters_nothing_waits_for_an_email() {
		$this->use_theme( 'newspack-block-theme' );
		$user_id = $this->sign_in_reader();

		$this->assertFalse( WooCommerce_My_Account::can_email_confirmation_links() );
		$this->assertFalse( WooCommerce_My_Account::is_email_change_enabled() );
		$this->assertWPError( WooCommerce_My_Account::request_email_change( $user_id, 'new@example.test' ) );
		ob_start();
		My_Account_UI_V1::delete_account_modal();
		$this->assertSame( '', ob_get_clean() );

		remove_all_filters( 'newspack_reader_activation_enabled' );
		$this->assertTrue( WooCommerce_My_Account::is_email_change_enabled(), 'Unchanged with Audience Management on.' );
	}

	/**
	 * Publishers can edit the emails My Account sends, and still not the sign-in ones.
	 */
	public function test_account_emails_are_listed_in_settings() {
		$account_emails = [ 'reader-activation-account-deleted', 'reader-activation-change-email', 'reader-activation-change-email-cancel', 'reader-activation-delete-account' ];
		$get_listed     = function() {
			Emails::reset_email_configs_cache();
			$listed = array_filter( array_column( Emails_Section::api_get_email_settings()['newspack_emails'], 'type' ), fn( $type ) => str_starts_with( $type, 'reader-activation-' ) );
			sort( $listed );
			return $listed;
		};

		$this->use_theme( 'newspack-block-theme' );
		$this->assertSame( $account_emails, $get_listed() );
		$this->use_theme( 'newspack-theme' );
		$this->assertSame( [], $get_listed() );
	}

	/**
	 * The header's My Account button links a signed-out reader to the account page, since
	 * there is no sign-in modal, and stays away on the classic theme.
	 */
	public function test_header_button_links_to_the_account_page() {
		$this->use_theme( 'newspack-theme' );
		$this->assertSame( '', My_Account_Button_Block::render_block( [] ) );

		$this->use_theme( 'newspack-block-theme' );
		WP_Block_Supports::$block_to_render = [
			'blockName' => 'newspack/my-account-button',
			'attrs'     => [],
		];
		$button = My_Account_Button_Block::render_block( [] );
		$this->assertStringContainsString( 'href="' . esc_url( \Newspack\My_Account::get_endpoint_url() ) . '"', $button );
		$this->assertStringNotContainsString( 'data-newspack-reader-account-link', $button );
		$this->assertStringContainsString( 'Sign in', $button );
	}

	/**
	 * Signed-out form templates, with what WooCommerce needs from each: the fields its
	 * handlers read, and the hooks other plugins use.
	 *
	 * @return array[]
	 */
	public function signed_out_forms() {
		return [
			'sign in and create an account' => [
				'form-login.php',
				[ 'username', 'password', 'rememberme', 'woocommerce-login-nonce', 'login', 'email', 'woocommerce-register-nonce', 'register' ],
				[ 'woocommerce_before_customer_login_form', 'woocommerce_login_form_start', 'woocommerce_login_form', 'woocommerce_login_form_end', 'woocommerce_register_form_tag', 'woocommerce_register_form_start', 'woocommerce_register_form', 'woocommerce_register_form_end', 'woocommerce_after_customer_login_form' ],
			],
			'lost password'                 => [
				'form-lost-password.php',
				[ 'user_login', 'wc_reset_password', 'woocommerce-lost-password-nonce' ],
				[ 'woocommerce_before_lost_password_form', 'woocommerce_lostpassword_form', 'woocommerce_after_lost_password_form' ],
			],
			'set a new password'            => [
				'form-reset-password.php',
				[ 'password_1', 'password_2', 'reset_key', 'reset_login', 'wc_reset_password', 'woocommerce-reset-password-nonce' ],
				[ 'woocommerce_before_reset_password_form', 'woocommerce_resetpassword_form', 'woocommerce_after_reset_password_form' ],
			],
			'link sent'                     => [
				'lost-password-confirmation.php',
				[],
				[ 'woocommerce_before_lost_password_confirmation_message', 'woocommerce_after_lost_password_confirmation_message' ],
			],
		];
	}

	/**
	 * The Block Theme gets our signed-out forms, which keep WooCommerce's fields and
	 * hooks. The classic theme keeps WooCommerce's templates.
	 *
	 * @dataProvider signed_out_forms
	 *
	 * @param string   $file   Template file.
	 * @param string[] $fields Names of the fields WooCommerce reads.
	 * @param string[] $hooks  Hooks the template fires.
	 */
	public function test_signed_out_forms_keep_woocommerce_fields_and_hooks( $file, $fields, $hooks ) {
		$this->use_theme( 'newspack-theme' );
		$this->assertSame( 'woocommerce.php', My_Account_UI_V1::wc_get_template( 'woocommerce.php', 'myaccount/' . $file ) );

		$this->use_theme( 'newspack-block-theme' );
		update_option( 'woocommerce_enable_myaccount_registration', 'yes' );
		$template = My_Account_UI_V1::wc_get_template( 'woocommerce.php', 'myaccount/' . $file );
		$args     = [
			'key'   => 'reset-key',
			'login' => 'reader',
		];
		ob_start();
		include $template;
		$html = ob_get_clean();

		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( 'woocommerce.php', My_Account_UI_V1::wc_get_template( 'woocommerce.php', 'myaccount/' . $file ), 'A signed-in reader gets WooCommerce\'s.' );

		foreach ( $fields as $field ) {
			$this->assertStringContainsString( 'name="' . $field . '"', $html );
		}
		foreach ( $hooks as $hook ) {
			$this->assertSame( 1, did_action( $hook ), $hook );
		}
		$this->assertSame( 1, substr_count( $html, '<h1' ), 'The card carries the page heading.' );
	}

	/**
	 * Creating an account shows only where WooCommerce allows it.
	 */
	public function test_no_create_account_form_when_registration_is_off() {
		$this->use_theme( 'newspack-block-theme' );
		update_option( 'woocommerce_enable_myaccount_registration', 'no' );
		ob_start();
		include My_Account_UI_V1::wc_get_template( '', 'myaccount/form-login.php' );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'name="login"', $html );
		$this->assertStringNotContainsString( 'name="register"', $html );
	}

	/**
	 * Sign in through one of the site's forms.
	 *
	 * @param string $login    Username or email address.
	 * @param string $password Password.
	 * @param bool   $our_form Whether it is a WooCommerce form.
	 * @return WP_User|WP_Error
	 */
	private function sign_in( $login, $password, $our_form = true ) {
		if ( $our_form ) {
			$_POST = [
				'login'    => 'Sign in',
				'username' => $login,
				'password' => $password,
			];
		}
		$result = wp_authenticate( $login, $password );
		$_POST  = [];
		return $result;
	}

	/**
	 * The sign-in form says the same for an unknown address, an unknown username and a
	 * wrong password. Plugins that count attempts still get WordPress's error codes, and
	 * other forms and the classic theme keep WordPress's messages.
	 */
	public function test_sign_in_errors_do_not_tell_who_has_an_account() {
		$this->use_theme( 'newspack-block-theme' );
		$user = get_userdata( $this->sign_in_reader() );
		wp_set_password( 'the-password', $user->ID );
		My_Account_UI_V1::init();

		$unknown_email    = $this->sign_in( 'nobody@example.test', 'x' );
		$unknown_username = $this->sign_in( 'nobody', 'x' );
		$wrong_password   = $this->sign_in( $user->user_email, 'x' );
		$this->assertSame( 'Your sign-in details are incorrect. Try again.', $unknown_email->get_error_message() );
		$this->assertSame( $unknown_email->get_error_message(), $unknown_username->get_error_message() );
		$this->assertSame( $unknown_email->get_error_message(), $wrong_password->get_error_message() );
		$this->assertSame( [ 'invalid_email', 'invalid_username', 'incorrect_password' ], [ $unknown_email->get_error_code(), $unknown_username->get_error_code(), $wrong_password->get_error_code() ] );
		$this->assertInstanceOf( WP_User::class, $this->sign_in( $user->user_email, 'the-password' ) );

		$this->assertNotSame( $unknown_email->get_error_message(), $this->sign_in( 'nobody', 'x', false )->get_error_message(), 'Another form.' );
		$this->use_theme( 'newspack-theme' );
		$this->assertNotSame( $unknown_email->get_error_message(), $this->sign_in( 'nobody', 'x' )->get_error_message(), 'The classic theme.' );
	}

	/**
	 * WooCommerce takes the nonce by another name too, and from the query string. The
	 * message is as neutral then.
	 *
	 * @testWith ["_POST", "woocommerce-login-nonce"]
	 *           ["_POST", "_wpnonce"]
	 *           ["_GET", "woocommerce-login-nonce"]
	 *           ["_GET", "_wpnonce"]
	 *
	 * @param string $source Where the nonce is.
	 * @param string $name   Its name.
	 */
	public function test_sign_in_errors_are_neutral_however_the_nonce_comes( $source, $name ) {
		$this->use_theme( 'newspack-block-theme' );
		My_Account_UI_V1::init();
		$_POST = [
			'login'    => 'Sign in',
			'username' => 'nobody',
			'password' => 'x',
		];
		$GLOBALS[ $source ][ $name ] = 'nonce';
		$message                     = wp_authenticate( 'nobody', 'x' )->get_error_message();
		$_POST                       = [];
		$_GET                        = [];
		$this->assertSame( 'Your sign-in details are incorrect. Try again.', $message );
	}

	/**
	 * What a login limiter or a captcha says still reaches the reader.
	 */
	public function test_other_plugins_sign_in_errors_come_through() {
		$this->use_theme( 'newspack-block-theme' );
		My_Account_UI_V1::init();
		add_filter( 'authenticate', fn() => new WP_Error( 'too_many_retries', 'Too many attempts. Try again in 20 minutes.' ), 99999 );

		$this->assertSame( 'Too many attempts. Try again in 20 minutes.', $this->sign_in( 'nobody', 'x' )->get_error_message() );
	}

	/**
	 * Where a lost password request is sent before WooCommerce answers it.
	 *
	 * @param WP_User|false $user   The account asked for.
	 * @param WP_Error|null $errors Errors other plugins found.
	 * @return string|null The URL, or null when WooCommerce goes on.
	 */
	private function get_lost_password_redirect( $user, $errors = null ) {
		$redirect = null;
		$capture  = function( $location ) use ( &$redirect ) {
			$redirect = $location;
			throw new Exception( 'redirect_intercepted' );
		};
		add_filter( 'wp_redirect', $capture, 1 );
		add_filter( 'allowed_redirect_hosts', fn( $hosts ) => array_merge( $hosts, [ 'example.com' ] ) );
		$_POST = [
			'wc_reset_password' => 'true',
			'user_login'        => 'reader',
			'_wpnonce'          => 'nonce',
		];
		try {
			My_Account_UI_V1::confirm_unknown_lost_password_request( $errors ?? new WP_Error(), $user );
		} catch ( Exception $e ) {
			$this->assertSame( 'redirect_intercepted', $e->getMessage() );
		}
		$_POST = [];
		remove_filter( 'wp_redirect', $capture, 1 );
		return $redirect;
	}

	/**
	 * An unknown account, and one that can't reset its password, get the confirmation a
	 * known one does. A captcha's error comes first.
	 */
	public function test_lost_password_does_not_tell_who_has_an_account() {
		$this->use_theme( 'newspack-block-theme' );
		$user         = get_userdata( $this->sign_in_reader() );
		$confirmation = add_query_arg( 'reset-link-sent', 'true', wc_get_account_endpoint_url( 'lost-password' ) );

		$this->assertNull( $this->get_lost_password_redirect( $user ), 'WooCommerce emails the link and redirects.' );
		$this->assertSame( $confirmation, $this->get_lost_password_redirect( false ) );
		$this->assertNull( $this->get_lost_password_redirect( false, new WP_Error( 'captcha', 'Please try the captcha again.' ) ) );

		add_filter( 'allow_password_reset', '__return_false' );
		$this->assertSame( $confirmation, $this->get_lost_password_redirect( $user ) );
		add_filter( 'allow_password_reset', fn() => new WP_Error( 'not_allowed', 'Not for this account.' ), 20 );
		$this->assertSame( $confirmation, $this->get_lost_password_redirect( $user ) );
		add_filter( 'allow_password_reset', fn() => 1, 30 );
		$this->assertNull( $this->get_lost_password_redirect( $user ), 'WooCommerce goes by a truthy answer.' );

		$this->use_theme( 'newspack-theme' );
		$this->assertNull( $this->get_lost_password_redirect( false ), 'The classic theme keeps WooCommerce\'s answer.' );
	}

	/**
	 * Creating an account with a registered address says what our own sign-up says, after
	 * other plugins' errors.
	 */
	public function test_registered_address_follows_our_sign_up() {
		$this->use_theme( 'newspack-block-theme' );
		$this->sign_in_reader();
		$_POST = [
			'register' => 'Create account',
			'email'    => 'reader@example.test',
		];

		$errors = My_Account_UI_V1::add_registered_email_error( new WP_Error(), '', '', 'reader@example.test' );
		$this->assertSame( [ 'An account was already registered with this email. Please sign in to continue.' ], $errors->get_error_messages() );
		$this->assertFalse( My_Account_UI_V1::add_registered_email_error( new WP_Error(), '', '', 'new@example.test' )->has_errors() );
		$captcha = My_Account_UI_V1::add_registered_email_error( new WP_Error( 'captcha', 'Please try the captcha again.' ), '', '', 'reader@example.test' );
		$_POST = [];
		$this->assertSame( [ 'Please try the captcha again.' ], $captcha->get_error_messages() );
	}

	/**
	 * An error prints once, in the form it belongs to, with that form's first field
	 * focused and described by it. Other notices stay queued.
	 *
	 * @testWith ["login", "username", "sign-in-error"]
	 *           ["register", "reg_email", "create-account-error"]
	 *
	 * @param string $button   Name of the submitted button.
	 * @param string $field    ID of the form's first field.
	 * @param string $error_id ID of the error.
	 */
	public function test_errors_print_in_the_card( $button, $field, $error_id ) {
		$this->use_theme( 'newspack-block-theme' );
		update_option( 'woocommerce_enable_myaccount_registration', 'yes' );
		if ( ! function_exists( 'wc_kses_notice' ) ) {
			eval( 'function wc_kses_notice( $notice ) { return wp_kses_post( $notice ); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test-only stub, isolated to a separate process.
		}
		$success = [ [ 'notice' => 'Saved.' ] ];
		wc_set_notices(
			[
				'success' => $success,
				'error'   => [ [ 'notice' => '<strong>Error:</strong> Something to fix.' ] ],
			]
		);
		$_POST[ $button ] = '1';
		ob_start();
		include My_Account_UI_V1::wc_get_template( '', 'myaccount/form-login.php' );
		$html = ob_get_clean();
		unset( $_POST[ $button ] );

		$this->assertSame( 1, substr_count( $html, 'Something to fix.' ) );
		$this->assertStringNotContainsString( 'Error:', $html );
		$this->assertStringContainsString( 'id="' . $error_id . '"', $html );
		$this->assertMatchesRegularExpression( '/id="' . $field . '"[^>]* autofocus aria-invalid="true" aria-describedby="' . $error_id . '"/', $html );
		$this->assertSame( 1, substr_count( $html, 'autofocus' ) );
		$this->assertSame( [ 'success' => $success ], wc_get_notices() );
	}

	/**
	 * A page with the account page's title, as the block theme prints it.
	 *
	 * @param string|null $template Template WooCommerce loads below the title, if any.
	 * @param string|null $located  File it loads. Ours by default.
	 * @return string
	 */
	private function get_signed_out_page( $template, $located = null ) {
		$page_id  = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'My account',
			]
		);
		update_option( 'woocommerce_myaccount_page_id', $page_id );
		if ( ! function_exists( 'wc_get_page_id' ) ) {
			eval( 'function wc_get_page_id( $page ) { return (int) get_option( "woocommerce_{$page}_page_id" ); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test-only stub, isolated to a separate process.
		}
		$this->go_to( get_permalink( $page_id ) );
		My_Account_UI_V1::watch_signed_out_page();
		$title = ( new WP_Block( [ 'blockName' => 'core/post-title' ], [ 'postId' => $page_id, 'postType' => 'page' ] ) )->render(); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		if ( $template ) {
			do_action( 'woocommerce_before_template_part', $template, '', $located ?? My_Account_UI_V1::wc_get_template( '', $template ) );
		}
		return apply_filters( 'wp_template_enhancement_output_buffer', '<header></header>' . $title . '<main></main>', '' );
	}

	/**
	 * Templates below the account page's title, with whether the title stays.
	 *
	 * @return array[]
	 */
	public function titles() {
		return [
			'our sign-in form'                  => [ 'myaccount/form-login.php', null, false ],
			'our lost password form'            => [ 'myaccount/form-lost-password.php', null, false ],
			'our password form'                 => [ 'myaccount/form-reset-password.php', null, false ],
			'our confirmation'                  => [ 'myaccount/lost-password-confirmation.php', null, false ],
			'another plugin\'s sign-in form'    => [ 'myaccount/form-login.php', '/plugins/teams/form-login.php', true ],
			'WooCommerce\'s confirm email form' => [ 'myaccount/form-confirm-email.php', '/plugins/woocommerce/form-confirm-email.php', true ],
			'WooCommerce\'s withdrawal form'    => [ 'myaccount/form-order-withdrawal.php', '/plugins/woocommerce/form-order-withdrawal.php', true ],
			'no template'                       => [ null, null, true ],
		];
	}

	/**
	 * The page's title goes only when one of our forms, whose card has the heading, renders.
	 *
	 * @dataProvider titles
	 *
	 * @param string|null $template Template name.
	 * @param string|null $located  File, when it isn't ours.
	 * @param bool        $stays    Whether the title stays.
	 */
	public function test_page_title_goes_only_for_our_forms( $template, $located, $stays ) {
		$this->use_theme( 'newspack-block-theme' );
		$html = $this->get_signed_out_page( $template, $located );

		$this->assertSame( $stays, str_contains( $html, 'My account' ) );
		$this->assertStringNotContainsString( 'newspack-account-title', $html, 'No marker is left.' );
		$this->assertStringContainsString( '<main></main>', $html );
	}

	/**
	 * A signed-in reader's title, and the classic theme's, are left alone.
	 */
	public function test_page_title_stays_for_everyone_else() {
		$this->use_theme( 'newspack-theme' );
		$this->assertStringContainsString( 'My account', $this->get_signed_out_page( 'myaccount/form-login.php', 'any.php' ) );
		$this->assertFalse( has_filter( 'wp_template_enhancement_output_buffer', [ My_Account_UI_V1::class, 'remove_signed_out_page_title' ] ), 'The page is not buffered.' );

		$this->use_theme( 'newspack-block-theme' );
		$this->sign_in_reader();
		$this->get_signed_out_page( null );
		$this->assertFalse( has_filter( 'wp_template_enhancement_output_buffer', [ My_Account_UI_V1::class, 'remove_signed_out_page_title' ] ) );
	}

	/**
	 * A signed-out reader who asks for Orders signs in there and comes back to it, rather
	 * than being sent on as a reader without orders.
	 */
	public function test_signed_out_reader_stays_on_orders() {
		$this->use_theme( 'newspack-block-theme' );
		$GLOBALS['newspack_test_is_account_page'] = true;
		add_filter( 'newspack_test_wc_account_url', fn( $url, $endpoint ) => home_url( '/my-account/' . $endpoint ), 10, 2 );
		$this->go_to( home_url( '/my-account/orders' ) );
		$GLOBALS['wp']->request = 'my-account/orders';
		$redirects              = 0;
		add_filter(
			'wp_redirect',
			function() use ( &$redirects ) {
				++$redirects;
				throw new Exception( 'redirect_intercepted' );
			}
		);

		My_Account_UI_V1::redirect_empty_orders_endpoint();
		$this->assertSame( 0, $redirects );

		$this->sign_in_reader();
		try {
			My_Account_UI_V1::redirect_empty_orders_endpoint();
		} catch ( Exception $e ) {
			$this->assertSame( 'redirect_intercepted', $e->getMessage() );
		}
		unset( $GLOBALS['newspack_test_is_account_page'] );
		$this->assertSame( 1, $redirects, 'A signed-in reader without orders is still sent on.' );
	}

	/**
	 * Receipt emails link to the printable invoice where My Account has one.
	 *
	 * @testWith ["newspack-theme", false]
	 *           ["newspack-block-theme", true]
	 *
	 * @param string $theme       Active theme.
	 * @param bool   $has_invoice Whether the link goes to the invoice.
	 */
	public function test_receipts_link_to_the_invoice( $theme, $has_invoice ) {
		$this->use_theme( $theme );
		$order = new WC_Order(
			[
				'customer_id' => 1,
				'status'      => 'pending',
			]
		);
		$this->assertSame( $has_invoice, WooCommerce_Connection::get_receipt_url( $order ) !== $order->get_view_order_url() );
	}

	/**
	 * Render the Account settings page.
	 *
	 * @return string
	 */
	private function render_account_settings() {
		$user = get_userdata( $this->sign_in_reader() );
		ob_start();
		include dirname( __DIR__, 3 ) . '/includes/plugins/woocommerce/my-account/templates/v1/account-settings.php';
		return ob_get_clean();
	}

	/**
	 * Account settings has a Delete account row where the site can email the link for it.
	 */
	public function test_delete_account_row() {
		$this->use_theme( 'newspack-block-theme' );
		$html = $this->render_account_settings();
		$this->assertStringContainsString( 'id="delete-account"', $html );
		$this->assertStringContainsString( 'name="newspack_account_email"', $html );
	}

	/**
	 * Without Newspack Newsletters it has none, and a line to contact the site about the
	 * email address.
	 */
	public function test_without_newsletters_settings_have_no_delete_row() {
		$this->use_theme( 'newspack-block-theme' );
		$html = $this->render_account_settings();
		$this->assertStringNotContainsString( 'id="delete-account"', $html );
		$this->assertStringNotContainsString( 'name="newspack_account_email"', $html );
		$this->assertStringContainsString( 'contact us', $html );
	}

	/**
	 * With WooCommerce inactive the handlers hooked as the plugin loads do nothing.
	 */
	public function test_without_woocommerce_handlers_do_nothing() {
		$this->use_theme( 'newspack-block-theme' );
		$this->assertFalse( class_exists( 'WooCommerce' ) );
		$this->assertFalse( WooCommerce_My_Account::is_newspack_account_active() );
		$this->assertFalse( function_exists( 'WC' ) );
		$this->sign_in_reader();

		$_GET = [
			'my_account_checkout'                          => '1',
			'change_payment_method'                        => '1',
			WooCommerce_My_Account::VERIFY_EMAIL_CHANGE_PARAM => 'token',
			WooCommerce_My_Account::CANCEL_EMAIL_CHANGE_PARAM => 'token',
		];
		WooCommerce_My_Account::enqueue_scripts();
		WooCommerce_My_Account::handle_verify_email_change();
		WooCommerce_My_Account::handle_cancel_email_change();
		$_GET = [];
		$this->assertFalse( wp_script_is( 'newspack-my-account' ) );
	}

	/**
	 * Perfmatters doesn't delay the script the account pages need, and still does on a
	 * site with WooCommerce's own.
	 *
	 * @testWith ["newspack-theme", true]
	 *           ["newspack-block-theme", false]
	 *
	 * @param string $theme   Active theme.
	 * @param bool   $delayed Whether the script waits for the first interaction.
	 */
	public function test_perfmatters_does_not_delay_the_account_script( $theme, $delayed ) {
		$this->use_theme( $theme );
		$options = Perfmatters::set_defaults( [] );
		$this->assertSame( $delayed, in_array( 'newspack-plugin', $options['assets']['delay_js_inclusions'], true ) );
	}
}
