<?php
/**
 * Tests Newspack's My Account with Audience Management off, which only the Newspack
 * Block Theme gets.
 *
 * @package Newspack\Tests
 */

use Newspack\Block_Theme_Guard;
use Newspack\Emails;
use Newspack\Group_Subscription_MyAccount;
use Newspack\My_Account_UI_V1;
use Newspack\Reader_Activation;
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
		require_once __DIR__ . '/../../mocks/wc-mocks.php';
		require_once __DIR__ . '/../../mocks/newsletters-mocks.php';
		if ( ! class_exists( 'WooCommerce' ) ) {
			eval( 'class WooCommerce {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test-only stub, isolated to a separate process.
		}
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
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
}
