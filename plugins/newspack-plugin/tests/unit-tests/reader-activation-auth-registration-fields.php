<?php
/**
 * Tests custom registration fields in the reader auth form.
 *
 * @package Newspack\Tests
 */

use Newspack\Reader_Activation;

/**
 * Site code prints registration fields on `newspack_registration_before_form_fields`.
 * The auth form signs readers in and registers them from one email field, so the
 * fields get a step of their own, and only when a reader can see at least one of them.
 */
class Newspack_Test_RA_Auth_Registration_Fields extends WP_Ajax_UnitTestCase {

	const NEW_READER_EMAIL = 'new-reader@example.test';

	/**
	 * Set up each test.
	 */
	public function set_up() {
		parent::set_up();
		// The auth form is for signed-out visitors.
		wp_set_current_user( 0 );
		add_filter( 'pre_wp_mail', '__return_true' );
	}

	/**
	 * Clean up after each test.
	 */
	public function tear_down() {
		remove_filter( 'pre_wp_mail', '__return_true' );
		remove_all_actions( 'newspack_registration_before_form_fields' );
		remove_filter( 'send_auth_cookies', '__return_true', 20 );
		remove_all_filters( 'newspack_auth_intention_expiration' );
		$_POST = [];
		parent::tear_down();
	}

	/**
	 * Print the given markup where site code prints its registration fields.
	 *
	 * @param string $markup The markup to print.
	 */
	private function print_registration_fields( string $markup ) {
		add_action(
			'newspack_registration_before_form_fields',
			function () use ( $markup ) {
				echo $markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
		);
	}

	/**
	 * Print a required text field inside a wrapper, the way a site's callback would,
	 * and a required field that the browser holds back while it is disabled.
	 */
	private function print_required_field() {
		$this->print_registration_fields( "\n<div class=\"wrapper\">\n\t<label>Zip code <input type=\"text\" name=\"zip_code\" required></label>\n\t<input name=\"company\" required disabled>\n</div>\n" );
	}

	/**
	 * Render the auth form, with the IDs that differ on every render taken out.
	 *
	 * @return string The form markup.
	 */
	private function render_form(): string {
		ob_start();
		Reader_Activation::render_auth_form();
		return preg_replace( '/newspack-reader-auth-\d+/', 'newspack-reader-auth-N', ob_get_clean() );
	}

	/**
	 * Submit the auth form and capture the JSON response.
	 *
	 * @param string $action The form step.
	 * @param array  $fields Extra posted fields.
	 * @return array The decoded response.
	 */
	private function submit_form( string $action, array $fields = [] ): array {
		$_POST = array_merge(
			[
				'reader-activation-auth-form' => '1',
				'action'                      => $action,
				'npe'                         => self::NEW_READER_EMAIL,
			],
			$fields
		);

		$this->_last_response = '';
		try {
			Reader_Activation::process_auth_form();
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e );
		} catch ( WPAjaxDieStopException $e ) {
			unset( $e );
		}
		// Reopen a buffer so tear_down's buffer level matches.
		ob_start();

		$decoded = json_decode( $this->_last_response, true );
		return is_array( $decoded ) ? $decoded : [];
	}

	/**
	 * Output a reader cannot see, such as the hidden inputs Campaigns prints, adds nothing to the form.
	 */
	public function test_form_is_unchanged_without_a_visible_field() {
		$plain_form = $this->render_form();
		$this->assertStringNotContainsString( 'data-action="register"', $plain_form );
		$this->assertStringNotContainsString( '<fieldset', $plain_form );

		$this->print_registration_fields( " \n<div><input type=\"hidden\" name=\"newspack_popup_id\" value=\"1\" /></div>\n" );
		$this->assertSame( $plain_form, $this->render_form() );
	}

	/**
	 * The fields stay disabled until the script opens the registration step, so they
	 * cannot block the sign-in steps or travel with their requests.
	 */
	public function test_visible_fields_render_in_a_disabled_registration_step() {
		$this->print_required_field();

		$document = new DOMDocument();
		libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="utf-8"?><div>' . $this->render_form() . '</div>' );
		libxml_clear_errors();
		$xpath = new DOMXPath( $document );

		$this->assertSame( 1, $xpath->query( '//fieldset[@data-action="register"][@disabled]//input[@name="zip_code"]' )->length );
		$this->assertSame( 1, $xpath->query( '//button[@type="submit"][contains(@data-action, "register")]' )->length );
	}

	/**
	 * Without a registration step, an unknown email registers from the email step.
	 */
	public function test_unknown_email_registers_at_once_without_a_visible_field() {
		$this->print_registration_fields( '<input type="hidden" name="newspack_popup_id" value="1" />' );

		// A form from a cache can still claim the step after the site stops printing a field.
		$response = $this->submit_form( 'signin', [ Reader_Activation::AUTH_FORM_REGISTRATION_STEP => '1' ] );

		$this->assertSame( 1, $response['data']['registered'] );
		$this->assertNotFalse( get_user_by( 'email', self::NEW_READER_EMAIL ) );
	}

	/**
	 * With a registration step, an unknown email is sent to it, and no account exists
	 * until that step is submitted with its required fields.
	 */
	public function test_unknown_email_goes_through_the_registration_step() {
		$this->print_required_field();
		$form_has_the_step = [ Reader_Activation::AUTH_FORM_REGISTRATION_STEP => '1' ];
		$intended_emails   = [];
		// The test suite turns auth cookies off, and the filter below runs only when they are on.
		add_filter( 'send_auth_cookies', '__return_true', 20 );
		add_filter(
			'newspack_auth_intention_expiration',
			function ( $expiration, $email ) use ( &$intended_emails ) {
				$intended_emails[] = $email;
				return $expiration;
			},
			10,
			2
		);

		$response = $this->submit_form( 'signin', $form_has_the_step );
		$this->assertSame( 'register', $response['data']['action'] );
		$this->assertFalse( get_user_by( 'email', self::NEW_READER_EMAIL ) );
		// The script fills the email input from this cookie while the step is open.
		$this->assertSame( [ self::NEW_READER_EMAIL ], $intended_emails );

		// The browser accepts a required value of only spaces. A site with a captcha checks it
		// after this, so the reader can correct the field without a new captcha token.
		add_filter( 'newspack_recaptcha_verify_captcha', '__return_true' );
		$response = $this->submit_form( 'register', $form_has_the_step + [ 'zip_code' => ' ' ] );
		remove_filter( 'newspack_recaptcha_verify_captcha', '__return_true' );
		$this->assertSame( 'missing_registration_fields', $response['data']['errors'] ? array_key_first( $response['data']['errors'] ) : '' );
		$this->assertFalse( get_user_by( 'email', self::NEW_READER_EMAIL ) );

		$response = $this->submit_form( 'register', $form_has_the_step + [ 'zip_code' => '90210' ] );
		$this->assertSame( 1, $response['data']['registered'] );
		$this->assertNotFalse( get_user_by( 'email', self::NEW_READER_EMAIL ) );
	}

	/**
	 * A page served from a cache can hold a form from before the site added its fields.
	 * It has no step to show, so its new readers register from the email step.
	 */
	public function test_form_without_the_step_still_registers() {
		$this->print_required_field();

		$response = $this->submit_form( 'signin' );

		$this->assertSame( 1, $response['data']['registered'] );
	}
}
