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
	 * New password and its re-entry from the last simulated submission.
	 *
	 * @var string[]
	 */
	private $new_passwords = [ '', '' ];

	/**
	 * Error notices queued when WooCommerce counted them, in the last simulated submission.
	 *
	 * @var string[]
	 */
	private $notices_before_move = [];

	/**
	 * Hook the class, which WooCommerce_My_Account does when Newspack's My Account is on.
	 */
	public function set_up() {
		parent::set_up();
		My_Account_UI_V1_Passwords::init();
	}

	/**
	 * Tear down the test: clear the simulated form submission and current user.
	 */
	public function tear_down() {
		$_POST = [];
		unset( $GLOBALS['newspack_test_wc_notices'] );
		$this->clear_field_errors();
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

	/**
	 * Forget the field errors and replaced notices a test left behind.
	 */
	private function clear_field_errors() {
		foreach ( [ 'field_errors', 'replaced_notices' ] as $name ) {
			$property = new ReflectionProperty( My_Account_UI_V1_Passwords::class, $name );
			$property->setAccessible( true );
			$property->setValue( null, [] );
		}
	}

	/**
	 * Simulate submitting the change password form on Account settings.
	 *
	 * @param string $current_password Current password.
	 * @param string $password_1       New password.
	 * @param string $password_2       New password, re-entered.
	 */
	private function submit_password_form( $current_password, $password_1, $password_2 ) {
		$this->new_passwords = [ $password_1, $password_2 ];
		$_POST               = wp_slash(
			[
				'action'                           => My_Account_UI_V1_Passwords::RESET_PASSWORD_ACTION,
				'woocommerce-reset-password-nonce' => wp_create_nonce( 'reset_password' ),
				'current_password'                 => $current_password,
				'password_1'                       => $password_1,
				'password_2'                       => $password_2,
			]
		);
	}

	/**
	 * Queue an error notice the way wc_add_notice() does, in the queue that
	 * wc_get_notices() and wc_set_notices() read and write in these tests.
	 *
	 * @param string $message Notice message.
	 */
	private function add_error_notice( $message ) {
		$notices            = wc_get_notices();
		$notices['error'][] = [
			'notice' => $message,
			'data'   => [],
		];
		wc_set_notices( $notices );
	}

	/**
	 * Run the submission the way WC_Form_Handler::process_reset_password() does for a
	 * valid reset key: it queues its own checks as notices, runs `validate_password_reset`,
	 * queues that hook's errors, then counts the error notices to decide whether to
	 * reset the password. The queue at that point is kept in $notices_before_move.
	 * Then the page loads.
	 *
	 * @param WP_User  $user          The reader.
	 * @param string[] $other_notices Error notices raised earlier in the request.
	 *
	 * @return string[] Error notices left for the top of the page.
	 */
	private function process_submission( $user, $other_notices = [] ) {
		wc_set_notices( [] );
		foreach ( $other_notices as $notice ) {
			$this->add_error_notice( $notice );
		}
		list( $password_1, $password_2 ) = $this->new_passwords;
		if ( empty( $password_1 ) ) {
			$this->add_error_notice( 'Please enter your password.' );
		}
		if ( $password_1 !== $password_2 ) {
			$this->add_error_notice( 'Passwords do not match.' );
		}
		$errors = new WP_Error();
		do_action( 'validate_password_reset', $errors, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		foreach ( $errors->get_error_messages() as $message ) {
			$this->add_error_notice( $message );
		}

		$this->notices_before_move = array_column( wc_get_notices()['error'] ?? [], 'notice' );

		My_Account_UI_V1_Passwords::move_field_errors_inline();

		return array_column( wc_get_notices()['error'] ?? [], 'notice' );
	}

	/**
	 * A wrong current password is shown under that field, pointing to Forgot password,
	 * and not at the top of the page.
	 */
	public function test_wrong_current_password_shows_under_its_field() {
		$user = $this->create_reader( 'Example&Password1' );
		$this->submit_password_form( 'Wrong-Password1', 'New-Password1', 'New-Password1' );

		$this->assertSame( [], $this->process_submission( $user ) );
		$this->assertSame(
			[ 'current_password' => [ "That password didn't work. Try again, or use Forgot password if you can't remember it." ] ],
			My_Account_UI_V1_Passwords::get_field_errors()
		);
	}

	/**
	 * A missing current password is shown under that field.
	 */
	public function test_missing_current_password_shows_under_its_field() {
		$user = $this->create_reader( 'Example&Password1' );
		$this->submit_password_form( '', 'New-Password1', 'New-Password1' );

		$this->assertSame( [], $this->process_submission( $user ) );
		$this->assertSame(
			[ 'current_password' => [ "Enter your current password to confirm it's you." ] ],
			My_Account_UI_V1_Passwords::get_field_errors()
		);
	}

	/**
	 * A missing new password is shown under New password, in our words.
	 */
	public function test_missing_new_password_shows_under_its_field() {
		$user = $this->create_reader( 'Example&Password1' );
		$this->submit_password_form( 'Example&Password1', '', '' );

		$this->assertSame( [], $this->process_submission( $user ) );
		$this->assertSame( [ 'password_1' => [ 'Enter a new password.' ] ], My_Account_UI_V1_Passwords::get_field_errors() );
	}

	/**
	 * Passwords that don't match are flagged on the re-entered one, in our words.
	 */
	public function test_mismatched_passwords_show_under_the_reentered_field() {
		$user = $this->create_reader( 'Example&Password1' );
		$this->submit_password_form( 'Example&Password1', 'New-Password1', 'New-Password2' );

		$this->assertSame( [], $this->process_submission( $user ) );
		$this->assertSame( [ 'password_2' => [ 'Enter the same new password in both fields.' ] ], My_Account_UI_V1_Passwords::get_field_errors() );
	}

	/**
	 * Every field with a problem gets its message, in form order.
	 */
	public function test_each_field_gets_its_own_error() {
		$user = $this->create_reader( 'Example&Password1' );
		$this->submit_password_form( 'Wrong-Password1', 'New-Password1', 'New-Password2' );

		$this->assertSame( [], $this->process_submission( $user ) );
		$this->assertSame( [ 'current_password', 'password_2' ], array_keys( My_Account_UI_V1_Passwords::get_field_errors() ) );
	}

	/**
	 * A password rule another plugin adds is shown under New password, as it wrote it.
	 */
	public function test_other_password_errors_show_under_new_password() {
		$user   = $this->create_reader( 'Example&Password1' );
		$add_it = function ( $errors ) {
			$errors->add( 'password_too_short', 'Use at least 12 characters.' );
		};
		add_action( 'validate_password_reset', $add_it ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		$this->submit_password_form( 'Example&Password1', 'Short1', 'Short1' );

		$this->assertSame( [], $this->process_submission( $user ) );
		$this->assertSame( [ 'password_1' => [ 'Use at least 12 characters.' ] ], My_Account_UI_V1_Passwords::get_field_errors() );
	}

	/**
	 * A field with two problems shows both, so neither disappears from the page.
	 */
	public function test_every_error_on_a_field_shows() {
		$user   = $this->create_reader( 'Example&Password1' );
		$add_it = function ( $errors ) {
			$errors->add( 'password_too_short', 'Use at least 12 characters.' );
		};
		add_action( 'validate_password_reset', $add_it ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		$this->submit_password_form( 'Example&Password1', '', '' );

		$this->assertSame( [], $this->process_submission( $user ) );
		$this->assertSame(
			[ 'password_1' => [ 'Enter a new password.', 'Use at least 12 characters.' ] ],
			My_Account_UI_V1_Passwords::get_field_errors()
		);
	}

	/**
	 * Errors that aren't about a password field stay at the top of the page.
	 */
	public function test_other_errors_stay_page_notices() {
		$user   = $this->create_reader( 'Example&Password1' );
		$add_it = function ( $errors ) {
			$errors->add( 'captcha_failed', 'Complete the security check.' );
		};
		add_action( 'validate_password_reset', $add_it ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		$this->submit_password_form( 'Wrong-Password1', 'New-Password1', 'New-Password1' );

		$this->assertSame(
			[ 'An unrelated notice.', 'Complete the security check.' ],
			$this->process_submission( $user, [ 'An unrelated notice.' ] )
		);
		$this->assertSame( [ 'current_password' ], array_keys( My_Account_UI_V1_Passwords::get_field_errors() ) );
	}

	/**
	 * Codes that only contain "pass", such as a passcode, a passkey or a bypassed
	 * check, aren't about a password field and stay at the top of the page.
	 */
	public function test_codes_that_are_not_about_a_password_stay_page_notices() {
		$user   = $this->create_reader( 'Example&Password1' );
		$add_it = function ( $errors ) {
			$errors->add( 'invalid_passcode', 'Enter the code from your app.' );
			$errors->add( 'captcha_bypass', 'Complete the security check.' );
			$errors->add( 'passkey_required', 'Use your passkey to continue.' );
			$errors->add( 'code_mismatch', 'That code has expired.' );
		};
		add_action( 'validate_password_reset', $add_it ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		$this->submit_password_form( 'Example&Password1', 'New-Password1', 'New-Password1' );

		$this->assertSame(
			[ 'Enter the code from your app.', 'Complete the security check.', 'Use your passkey to continue.', 'That code has expired.' ],
			$this->process_submission( $user )
		);
		$this->assertSame( [], My_Account_UI_V1_Passwords::get_field_errors() );
	}

	/**
	 * The change password modal opens on load for errors shown under its fields,
	 * and stays closed for errors that stay page notices, so they aren't covered.
	 */
	public function test_modal_opens_on_load_only_for_field_errors() {
		$user   = $this->create_reader( 'Example&Password1' );
		$add_it = function ( $errors ) {
			$errors->add( 'expired_key', 'This key is invalid or has already been used.' );
		};
		add_action( 'validate_password_reset', $add_it ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		$this->submit_password_form( 'Example&Password1', 'New-Password1', 'New-Password1' );
		$this->assertSame( [ 'This key is invalid or has already been used.' ], $this->process_submission( $user ) );
		$this->assertFalse( My_Account_UI_V1_Passwords::opens_on_load() );
		remove_action( 'validate_password_reset', $add_it ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.

		$this->submit_password_form( 'Example&Password1', 'New-Password1', 'New-Password2' );
		$this->process_submission( $user );
		$this->assertTrue( My_Account_UI_V1_Passwords::opens_on_load() );

		$this->clear_field_errors();
		$_GET[ My_Account_UI_V1_Passwords::CHANGE_PASSWORD_URL_PARAM ] = '1';
		$this->assertTrue( My_Account_UI_V1_Passwords::opens_on_load() );
		unset( $_GET[ My_Account_UI_V1_Passwords::CHANGE_PASSWORD_URL_PARAM ] );
	}

	/**
	 * A reader without a password gets no change password form, so its errors stay
	 * at the top of the page.
	 */
	public function test_reader_without_password_keeps_page_notices() {
		$user = $this->create_reader( 'Example&Password1' );
		update_user_meta( $user->ID, Reader_Activation::WITHOUT_PASSWORD, true );
		$this->submit_password_form( '', 'New-Password1', 'New-Password2' );

		$this->assertSame( [ 'Passwords do not match.' ], $this->process_submission( $user ) );
		$this->assertSame( [], My_Account_UI_V1_Passwords::get_field_errors() );
	}

	/**
	 * Notices leave the queue only after WooCommerce has counted them to stop the
	 * change. WC_Form_Handler::process_reset_password() runs on `wp_loaded` and
	 * resets the password when it finds no error notice, so the move waits for
	 * `template_redirect`, after every `wp_loaded` callback whatever its priority.
	 */
	public function test_notices_leave_only_after_woocommerce_counts_them() {
		$callback = [ My_Account_UI_V1_Passwords::class, 'move_field_errors_inline' ];
		$this->assertFalse( has_action( 'wp_loaded', $callback ) );
		$this->assertNotFalse( has_action( 'template_redirect', $callback ) );
	}

	/**
	 * Collecting field errors takes nothing away before WooCommerce counts the
	 * notices: a wrong current password stays in the WP_Error that becomes a notice,
	 * and WooCommerce's own mismatch notice is still queued when it counts.
	 */
	public function test_errors_still_stop_the_change() {
		$user = $this->create_reader( 'Example&Password1' );
		$this->submit_password_form( 'Wrong-Password1', 'New-Password1', 'New-Password1' );

		$errors = new WP_Error();
		do_action( 'validate_password_reset', $errors, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		$this->assertContains( 'invalid_current_password', $errors->get_error_codes() );
		$this->assertArrayHasKey( 'current_password', My_Account_UI_V1_Passwords::get_field_errors() );

		$this->submit_password_form( 'Example&Password1', 'New-Password1', 'New-Password2' );
		$this->assertSame( [], $this->process_submission( $user ) );
		$this->assertSame( [ 'Passwords do not match.' ], $this->notices_before_move );
	}

	/**
	 * The emailed reset flow's modal keeps its notices: it has no inline errors.
	 */
	public function test_reset_flow_keeps_page_notices() {
		$user = $this->create_reader( 'Example&Password1' );
		$this->start_reset_flow();
		$this->submit_password_form( '', 'New-Password1', 'New-Password2' );

		$this->assertSame( [ 'Passwords do not match.' ], $this->process_submission( $user ) );
		$this->assertSame( [], My_Account_UI_V1_Passwords::get_field_errors() );
	}

	/**
	 * Submit the password form with the nonce maybe_generate_password_reset_key() checks.
	 */
	private function submit_password_change() {
		$_POST = wp_slash(
			[
				'action'                           => My_Account_UI_V1_Passwords::RESET_PASSWORD_ACTION,
				'woocommerce-reset-password-nonce' => wp_create_nonce( 'reset_password' ),
			]
		);
	}

	/**
	 * Changing the password while signed in doesn't verify the email address:
	 * that takes the emailed link.
	 */
	public function test_signed_in_change_does_not_verify_email() {
		$reader = $this->create_reader( 'Example&Password1' );
		$this->submit_password_change();
		add_action( 'password_reset', [ Reader_Activation::class, 'set_reader_verified' ] );
		add_action( 'password_reset', [ 'Newspack_Newsletters_Subscription', 'set_current_user_email_verified' ] );

		My_Account_UI_V1_Passwords::maybe_generate_password_reset_key();

		$this->assertFalse( has_action( 'password_reset', [ 'Newspack_Newsletters_Subscription', 'set_current_user_email_verified' ] ) );

		// WooCommerce fires this when it saves the new password.
		do_action( 'password_reset', $reader, 'New&Password1' );
		$this->assertFalse( Reader_Activation::is_reader_verified( $reader ) );
	}

	/**
	 * The emailed reset flow still verifies the email address.
	 */
	public function test_reset_flow_verifies_email() {
		$reader = $this->create_reader( 'Example&Password1' );
		$this->start_reset_flow();
		$this->submit_password_change();
		add_action( 'password_reset', [ Reader_Activation::class, 'set_reader_verified' ] );

		My_Account_UI_V1_Passwords::maybe_generate_password_reset_key();

		do_action( 'password_reset', $reader, 'New&Password1' );
		$this->assertTrue( Reader_Activation::is_reader_verified( $reader ) );
	}
}
