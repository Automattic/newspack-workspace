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

// Only loaded on `init` when WooCommerce is active, which it isn't in the test env.
require_once dirname( __DIR__, 4 ) . '/includes/plugins/woocommerce/my-account/class-my-account-ui-v1-passwords.php';

/**
 * Tests for Newspack\My_Account_UI_V1_Passwords.
 *
 * @group My_Account
 */
class Newspack_Test_My_Account_UI_V1_Passwords extends WP_UnitTestCase {
	/**
	 * Tear down the test: clear the simulated form submission and current user.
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
	 * Adding the reset parameter to the URL doesn't skip the current password check.
	 */
	public function test_reset_parameter_without_a_valid_nonce_still_needs_the_current_password() {
		$user = $this->create_reader( 'Example&Password1' );

		$_GET[ My_Account_UI_V1_Passwords::RESET_PASSWORD_URL_PARAM ] = '1';
		$this->submit_current_password( '' );
		$errors = My_Account_UI_V1_Passwords::validate_password_reset( new WP_Error(), $user );
		$this->assertSame( [ 'missing_current_password' ], $errors->get_error_codes() );

		$this->submit_current_password( 'Wrong-Password1' );
		$errors = My_Account_UI_V1_Passwords::validate_password_reset( new WP_Error(), $user );
		$this->assertSame( [ 'invalid_current_password' ], $errors->get_error_codes() );
	}

	/**
	 * Follow the emailed link: the reader's own reset key passed, so the flow is open and
	 * the URL carries its nonce.
	 */
	private function start_reset_flow() {
		update_user_meta( get_current_user_id(), My_Account_UI_V1_Passwords::RESET_FLOW_META, time() );
		$_GET[ My_Account_UI_V1_Passwords::RESET_PASSWORD_URL_PARAM ] = wp_create_nonce( 'newspack_my_account_reset_password' );
	}

	/**
	 * The emailed reset flow doesn't ask for the current password.
	 */
	public function test_reset_flow_skips_the_current_password() {
		$user = $this->create_reader( 'Example&Password1' );
		$this->start_reset_flow();
		$this->submit_current_password( '' );

		$errors = My_Account_UI_V1_Passwords::validate_password_reset( new WP_Error(), $user );

		$this->assertFalse( $errors->has_errors(), 'Unexpected errors: ' . implode( ', ', $errors->get_error_codes() ) );
	}

	/**
	 * The nonce alone, from browser history after the flow closed or expired, doesn't
	 * skip the current password.
	 */
	public function test_reset_nonce_without_an_open_flow_needs_the_current_password() {
		$user = $this->create_reader( 'Example&Password1' );
		$this->start_reset_flow();
		$this->submit_current_password( '' );

		My_Account_UI_V1_Passwords::end_reset_flow( $user );
		$errors = My_Account_UI_V1_Passwords::validate_password_reset( new WP_Error(), $user );
		$this->assertSame( [ 'missing_current_password' ], $errors->get_error_codes(), 'Closed after a reset.' );

		update_user_meta( $user->ID, My_Account_UI_V1_Passwords::RESET_FLOW_META, time() - My_Account_UI_V1_Passwords::RESET_FLOW_TTL );
		$errors = My_Account_UI_V1_Passwords::validate_password_reset( new WP_Error(), $user );
		$this->assertSame( [ 'missing_current_password' ], $errors->get_error_codes(), 'Expired.' );
	}

	/**
	 * A valid reset key for another account doesn't open the flow for the signed-in reader.
	 */
	public function test_reset_key_must_belong_to_the_signed_in_reader() {
		$other_id  = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$other_key = get_password_reset_key( get_userdata( $other_id ) );
		$user      = $this->create_reader( 'Example&Password1' );

		$_COOKIE[ 'wp-resetpass-' . COOKIEHASH ] = $other_id . ':' . $other_key; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		$this->assertFalse( My_Account_UI_V1_Passwords::check_password_reset_key() );

		$_COOKIE[ 'wp-resetpass-' . COOKIEHASH ] = $user->ID . ':' . get_password_reset_key( $user ); // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		$this->assertTrue( My_Account_UI_V1_Passwords::check_password_reset_key() );
	}
}
