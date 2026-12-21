<?php
/**
 * Tests for Newspack\My_Account_UI_V1_Passwords.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account_UI_V1_Passwords;
use Newspack\Reader_Activation;

// filter_input( INPUT_POST, ... ) is empty under PHPUnit, so route it through $_POST;
// otherwise validate_password_reset() bails on the `action` check and every test passes vacuously.
require_once dirname( __DIR__, 3 ) . '/mocks/filter-input-mock.php';

// wc_clean() parses the reset cookie, and wc_add_notice() records notices.
require_once dirname( __DIR__, 3 ) . '/mocks/wc-mocks.php';

// Only loaded on `init` when WooCommerce is active, which it isn't in the test env.
require_once dirname( __DIR__, 4 ) . '/includes/plugins/woocommerce/my-account/class-my-account-ui-v1-passwords.php';

/**
 * Tests for Newspack\My_Account_UI_V1_Passwords.
 *
 * @group My_Account
 */
class Newspack_Test_My_Account_UI_V1_Passwords extends WP_UnitTestCase {
	/**
	 * Tear down the test: clear the simulated request, reset cookie and current user.
	 */
	public function tear_down() {
		$_POST = [];
		unset( $_GET[ My_Account_UI_V1_Passwords::RESET_PASSWORD_URL_PARAM ], $_COOKIE[ 'wp-resetpass-' . COOKIEHASH ] ); // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Create a logged-in reader whose password is stored the way WooCommerce's
	 * reset flow stores it: a hash of the slashed $_POST value.
	 *
	 * @param string $password Plain-text password.
	 * @return WP_User
	 */
	private function create_reader( $password ) {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		update_user_meta( $user_id, Reader_Activation::READER, true );
		wp_set_password( wp_slash( $password ), $user_id );
		wp_set_current_user( $user_id );
		return get_userdata( $user_id );
	}

	/**
	 * Simulate submitting the Edit Account password form. WordPress slashes
	 * $_POST on every request (wp_magic_quotes()), so the values are slashed here too.
	 *
	 * @param mixed $current_password Submitted current password.
	 */
	private function submit_current_password( $current_password ) {
		$_POST = wp_slash(
			[
				'action'           => My_Account_UI_V1_Passwords::RESET_PASSWORD_ACTION,
				'current_password' => $current_password,
			]
		);
	}

	/**
	 * Valid passwords containing characters that HTML-escaping or slashing would alter.
	 *
	 * @return array
	 */
	public function special_character_passwords() {
		return [
			'ampersand'       => [ 'Example&Password1' ],
			'angle brackets'  => [ 'Ex<am>ple1' ],
			'lone less-than'  => [ 'Ex<ample1' ],
			'single quote'    => [ "O'Brien-Pass1" ],
			'double quote'    => [ 'Say"Cheese1' ],
			'backslash'       => [ 'Back\\slash1' ],
			'percent-encoded' => [ 'Pct%41word1' ],
			'double space'    => [ 'Two  spaces1' ],
		];
	}

	/**
	 * The correct current password is accepted regardless of special characters.
	 *
	 * @dataProvider special_character_passwords
	 *
	 * @param string $password Plain-text password.
	 */
	public function test_accepts_correct_password_with_special_characters( $password ) {
		$user = $this->create_reader( $password );
		$this->submit_current_password( $password );

		$errors = My_Account_UI_V1_Passwords::validate_password_reset( new WP_Error(), $user );

		$this->assertFalse( $errors->has_errors(), 'Unexpected errors: ' . implode( ', ', $errors->get_error_codes() ) );
	}

	/**
	 * An incorrect current password is still rejected, including the HTML-escaped
	 * form of the real password.
	 */
	public function test_rejects_incorrect_password() {
		$user = $this->create_reader( 'Example&Password1' );
		$this->submit_current_password( 'Example&amp;Password1' );

		$errors = My_Account_UI_V1_Passwords::validate_password_reset( new WP_Error(), $user );

		$this->assertSame( [ 'invalid_current_password' ], $errors->get_error_codes() );
	}

	/**
	 * A missing or non-string current password is reported as missing and never
	 * reaches wp_check_password().
	 */
	public function test_requires_current_password() {
		$user = $this->create_reader( 'Example&Password1' );

		$this->submit_current_password( '' );
		$errors = My_Account_UI_V1_Passwords::validate_password_reset( new WP_Error(), $user );
		$this->assertSame( [ 'missing_current_password' ], $errors->get_error_codes() );

		$this->submit_current_password( [ 'Example&Password1' ] );
		$errors = My_Account_UI_V1_Passwords::validate_password_reset( new WP_Error(), $user );
		$this->assertSame( [ 'missing_current_password' ], $errors->get_error_codes() );
	}

	/**
	 * Store a password reset key for a user in the reset cookie, as WooCommerce
	 * does when the link from the password reset email is opened.
	 *
	 * @param WP_User $user User the key is for.
	 * @return string The key.
	 */
	private function set_reset_cookie( $user ) {
		$key = get_password_reset_key( $user );

		// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		$_COOKIE[ 'wp-resetpass-' . COOKIEHASH ] = $user->ID . ':' . $key;
		return $key;
	}

	/**
	 * Simulate submitting a new password from Account Settings.
	 *
	 * @param bool $from_email Whether it is the modal opened by the password reset email,
	 *                         rather than the Update password form.
	 */
	private function submit_new_password( $from_email ) {
		$_POST = wp_slash(
			[
				'action'                           => My_Account_UI_V1_Passwords::RESET_PASSWORD_ACTION,
				'woocommerce-reset-password-nonce' => wp_create_nonce( 'reset_password' ),
			]
		);
		if ( $from_email ) {
			$_GET[ My_Account_UI_V1_Passwords::RESET_PASSWORD_URL_PARAM ] = wp_create_nonce( 'newspack_my_account_reset_password' );
		}
	}

	/**
	 * Get the reset key and login handed to WooCommerce.
	 *
	 * @return array
	 */
	private function get_posted_reset() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput
		$posted = [
			'key'   => $_POST['reset_key'] ?? null,
			'login' => $_POST['reset_login'] ?? null,
		];
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput
		return $posted;
	}

	/**
	 * A reset cookie counts only for the account it was issued to.
	 */
	public function test_reset_cookie_counts_only_for_its_own_account() {
		$owner = $this->create_reader( 'Example&Password1' );
		$this->set_reset_cookie( $owner );
		$this->assertTrue( My_Account_UI_V1_Passwords::check_password_reset_key() );

		// Another reader signs in while the cookie is still set.
		$this->create_reader( 'Other&Password1' );
		$this->assertFalse( My_Account_UI_V1_Passwords::check_password_reset_key() );
	}

	/**
	 * The modal opened by the password reset email submits the emailed key.
	 */
	public function test_modal_submits_the_emailed_key() {
		$reader = $this->create_reader( 'Example&Password1' );
		$key    = $this->set_reset_cookie( $reader );
		$this->submit_new_password( true );
		add_action( 'password_reset', [ Reader_Activation::class, 'set_reader_verified' ] );
		add_action( 'password_reset', [ 'Newspack_Newsletters_Subscription', 'set_current_user_email_verified' ] );

		My_Account_UI_V1_Passwords::maybe_generate_password_reset_key();

		$this->assertSame(
			[
				'key'   => $key,
				'login' => $reader->user_login,
			],
			$this->get_posted_reset()
		);
		$this->assertNotFalse( has_action( 'password_reset', [ Reader_Activation::class, 'set_reader_verified' ] ) );
		$this->assertNotFalse( has_action( 'password_reset', [ 'Newspack_Newsletters_Subscription', 'set_current_user_email_verified' ] ) );
	}

	/**
	 * The modal can't reset the password of a reader with no emailed key of their own.
	 */
	public function test_modal_needs_the_readers_own_emailed_key() {
		global $wc_mock_notices;
		$wc_mock_notices = [];

		$owner = $this->create_reader( 'Example&Password1' );
		$this->set_reset_cookie( $owner );
		$this->create_reader( 'Other&Password1' );
		$this->submit_new_password( true );
		$_POST['reset_key']   = 'posted-key';
		$_POST['reset_login'] = 'posted-login';

		My_Account_UI_V1_Passwords::maybe_generate_password_reset_key();

		// Posted reset fields are cleared, so nothing reaches WooCommerce's reset handler.
		$this->assertSame(
			[
				'key'   => null,
				'login' => null,
			],
			$this->get_posted_reset()
		);
		$this->assertCount( 1, $wc_mock_notices );
		$this->assertSame( 'error', $wc_mock_notices[0]['type'] );
	}

	/**
	 * The Update password form still gets a key, but changing the password
	 * while signed in doesn't verify the email address.
	 */
	public function test_signed_in_change_does_not_verify_email() {
		$reader = $this->create_reader( 'Example&Password1' );
		$this->submit_new_password( false );
		add_action( 'password_reset', [ Reader_Activation::class, 'set_reader_verified' ] );
		add_action( 'password_reset', [ 'Newspack_Newsletters_Subscription', 'set_current_user_email_verified' ] );

		My_Account_UI_V1_Passwords::maybe_generate_password_reset_key();

		$posted = $this->get_posted_reset();
		$this->assertSame( $reader->user_login, $posted['login'] );
		$this->assertInstanceOf( WP_User::class, check_password_reset_key( $posted['key'], $reader->user_login ) );

		$this->assertFalse( has_action( 'password_reset', [ 'Newspack_Newsletters_Subscription', 'set_current_user_email_verified' ] ) );

		// WooCommerce fires this when it saves the new password.
		do_action( 'password_reset', $reader, 'New&Password1' );
		$this->assertFalse( Reader_Activation::is_reader_verified( $reader ) );
	}
}
