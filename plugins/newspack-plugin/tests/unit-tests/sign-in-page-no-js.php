<?php
/**
 * Tests for signing in on the sign-in page without JavaScript.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account;
use Newspack\Reader_Activation;
use Newspack\Sign_In_Page;

/**
 * Without JavaScript the sign-in page shows the email step, and submitting it
 * returns the reader to the page with a message rather than to a JSON reply.
 *
 * @group Sign_In_Page
 */
class Newspack_Test_Sign_In_Page_No_Js extends WP_UnitTestCase {
	/**
	 * The native account page.
	 *
	 * @var int
	 */
	private $account_page_id;

	/**
	 * Set up a native account page in page mode, and a signed-out visitor.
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
		wp_set_current_user( 0 );
		add_filter( 'pre_wp_mail', '__return_true' );
		add_filter( 'newspack_recaptcha_verify_captcha', '__return_false' );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			fn() => function () {
				throw new WPDieException();
			}
		);
		add_filter(
			'wp_redirect',
			function ( $location ) { // phpcs:ignore WordPressVIPMinimum.Hooks.AlwaysReturnInFilter.TerminatingInsteadOfReturn
				throw new WPDieException( $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		);
	}

	/**
	 * Clear the request and sign out.
	 */
	public function tear_down() {
		$_POST = [];
		unset( $_SERVER['HTTP_REFERER'], $_SERVER['HTTP_ACCEPT'] );
		delete_option( 'newspack_recaptcha_use_captcha' );
		delete_option( 'newspack_recaptcha_version' );
		delete_option( 'newspack_recaptcha_credentials' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * The account page URL, returning the reader to a URL when one is given.
	 *
	 * @param string $return_url URL to return to.
	 * @return string
	 */
	private function account_url( $return_url = '' ) {
		$url = get_permalink( $this->account_page_id );
		return '' === $return_url ? $url : add_query_arg( 'redirect', rawurlencode( $return_url ), $url );
	}

	/**
	 * Render the auth form on the page being visited.
	 *
	 * @param bool $in_modal Whether the form is the modal's.
	 * @return string
	 */
	private function render_form( $in_modal = false ) {
		ob_start();
		Reader_Activation::render_auth_form( $in_modal );
		return ob_get_clean();
	}

	/**
	 * Submit the auth form from the sign-in page.
	 *
	 * @param string $page_url The sign-in page URL the form posts to.
	 * @param array  $fields   Form fields.
	 * @param bool   $no_js    Whether the browser submits it, rather than the auth form script, which asks for JSON.
	 * @return array{redirect: ?string, json: ?array}
	 */
	private function submit_from( $page_url, $fields, $no_js = true ) {
		$this->go_to( $page_url );
		$_SERVER['HTTP_REFERER'] = $page_url;
		$_POST                   = array_merge(
			[
				'reader-activation-auth-form' => '1',
				Sign_In_Page::NO_JS_FIELD     => '1',
			],
			$fields
		);
		$_SERVER['HTTP_ACCEPT']  = $no_js ? 'text/html,application/xhtml+xml' : 'application/json';

		$redirect = null;
		ob_start();
		try {
			Reader_Activation::process_auth_form();
		} catch ( WPDieException $e ) {
			$redirect = '' !== $e->getMessage() ? $e->getMessage() : null;
		}
		$output = ob_get_clean();

		return [
			'redirect' => $redirect,
			'json'     => json_decode( $output, true ),
		];
	}

	/**
	 * Capture the URL each emailed sign-in link returns the reader to.
	 *
	 * @return ArrayObject The captured URLs.
	 */
	private function capture_link_redirects() {
		$redirects = new ArrayObject();
		add_filter(
			'newspack_magic_link_email_config',
			function ( $config, $type, $user, $redirect_to ) use ( $redirects ) {
				$redirects[] = $redirect_to;
				return $config;
			},
			10,
			4
		);
		return $redirects;
	}

	/**
	 * The page's form shows the email step without JavaScript and submits it as one.
	 */
	public function test_page_form_starts_on_the_email_step() {
		$this->go_to( $this->account_url() );
		$html = $this->render_form();

		$this->assertStringContainsString( '<input type="hidden" name="action" value="signin" />', $html );
		$this->assertStringContainsString( 'newspack-reader-auth--no-js', $html );
		$this->assertStringContainsString( 'name="' . Sign_In_Page::NO_JS_FIELD . '"', $html );
	}

	/**
	 * The modal's form, and the account page's form in modal mode, are unchanged.
	 */
	public function test_modal_and_modal_mode_forms_are_unchanged() {
		$this->go_to( $this->account_url() );
		$modal_html = $this->render_form( true );

		Reader_Activation::update_setting( 'sign_in_display', 'modal' );
		$this->go_to( $this->account_url() );
		$inline_html = $this->render_form();

		foreach ( [ $modal_html, $inline_html ] as $html ) {
			$this->assertStringContainsString( '<input type="hidden" name="action" />', $html );
			$this->assertStringNotContainsString( 'newspack-reader-auth--no-js', $html );
			$this->assertStringNotContainsString( Sign_In_Page::NO_JS_FIELD, $html );
		}
	}

	/**
	 * An existing reader is emailed a link back to the story and returned to the page with a message.
	 */
	public function test_existing_reader_is_emailed_a_link() {
		$story     = home_url( '/story/' );
		$redirects = $this->capture_link_redirects();
		$readers   = [
			'no-password@example.test' => '',
			'password@example.test'    => 'a-password-123',
		];
		foreach ( $readers as $email => $password ) {
			Reader_Activation::register_reader( $email, '', false );
			if ( '' !== $password ) {
				wp_set_password( $password, get_user_by( 'email', $email )->ID );
				delete_user_meta( get_user_by( 'email', $email )->ID, Reader_Activation::WITHOUT_PASSWORD );
			}
			wp_set_current_user( 0 );

			$response = $this->submit_from(
				$this->account_url( $story ),
				[
					'action' => 'signin',
					'npe'    => $email,
				]
			);

			$this->assertSame( add_query_arg( Sign_In_Page::NOTICE_PARAM, 'sent', $this->account_url( $story ) ), $response['redirect'], $email );
		}
		$this->assertSame( [ $story, $story ], $redirects->getArrayCopy() );
	}

	/**
	 * A reader who submits again within the minute is told to check the inbox the link already went to.
	 */
	public function test_second_submit_within_the_minute_points_to_the_inbox() {
		Reader_Activation::register_reader( 'twice@example.test', '', false );
		wp_set_current_user( 0 );
		$fields = [
			'action' => 'signin',
			'npe'    => 'twice@example.test',
		];

		$this->submit_from( $this->account_url(), $fields );
		$second = $this->submit_from( $this->account_url(), $fields );

		$this->assertSame( add_query_arg( Sign_In_Page::NOTICE_PARAM, 'sent', $this->account_url() ), $second['redirect'] );
	}

	/**
	 * A new email registers the reader and returns them to the story.
	 */
	public function test_new_reader_returns_to_the_story() {
		$story    = home_url( '/story/' );
		$response = $this->submit_from(
			$this->account_url( $story ),
			[
				'action' => 'signin',
				'npe'    => 'new-no-js-reader@example.test',
			]
		);

		$this->assertInstanceOf( WP_User::class, get_user_by( 'email', 'new-no-js-reader@example.test' ) );
		$this->assertSame( $story, $response['redirect'] );
	}

	/**
	 * A signed-in reader headed off the site goes to their account instead.
	 */
	public function test_off_site_redirect_goes_to_the_account() {
		$this->go_to( $this->account_url() );
		wp_set_current_user( self::factory()->user->create() );

		$this->assertSame( My_Account::get_endpoint_url(), Sign_In_Page::get_no_js_redirect_url( [ 'redirect_to' => 'https://elsewhere.example/' ] ) );
		$this->assertSame( home_url( '/story/' ), Sign_In_Page::get_no_js_redirect_url( [ 'redirect_to' => home_url( '/story/' ) ] ) );
	}

	/**
	 * With reCAPTCHA on, a new email returns the reader to the page with reCAPTCHA's own message.
	 */
	public function test_new_email_with_recaptcha_shows_its_message() {
		remove_filter( 'newspack_recaptcha_verify_captcha', '__return_false' );
		update_option( 'newspack_recaptcha_use_captcha', true );
		update_option( 'newspack_recaptcha_version', 'v2_invisible' );
		update_option(
			'newspack_recaptcha_credentials',
			[
				'v2_invisible' => [
					'site_key'    => 'test-key',
					'site_secret' => 'test-secret',
				],
			]
		);

		$response = $this->submit_from(
			$this->account_url(),
			[
				'action' => 'signin',
				'npe'    => 'captcha-reader@example.test',
			]
		);

		$this->assertSame( add_query_arg( Sign_In_Page::NOTICE_PARAM, 'captcha', $this->account_url() ), $response['redirect'] );
		$this->assertFalse( get_user_by( 'email', 'captcha-reader@example.test' ) );

		$this->go_to( $response['redirect'] );
		$html = $this->render_form();
		$this->assertStringContainsString( esc_html( Newspack\Recaptcha::get_missing_token_message() ), $html );
		$this->assertStringContainsString( 'newspack-ui__inline-error', $html );
	}

	/**
	 * A staff account is emailed a reminder, and the page says to check the inbox.
	 */
	public function test_staff_account_points_to_the_inbox() {
		$editor_id = self::factory()->user->create(
			[
				'user_email' => 'editor@example.test',
				'role'       => 'editor',
			]
		);

		$response = $this->submit_from(
			$this->account_url(),
			[
				'action' => 'signin',
				'npe'    => 'editor@example.test',
			]
		);

		$this->assertSame( add_query_arg( Sign_In_Page::NOTICE_PARAM, 'sent', $this->account_url() ), $response['redirect'] );
		$this->assertNotEmpty( get_user_meta( $editor_id, Reader_Activation::LAST_EMAIL_DATE, true ) );
	}

	/**
	 * A staff reminder that fails to send returns the reader to the page with the error.
	 */
	public function test_failed_staff_reminder_shows_the_error() {
		self::factory()->user->create(
			[
				'user_email' => 'editor-unsent@example.test',
				'role'       => 'editor',
			]
		);
		remove_filter( 'pre_wp_mail', '__return_true' );
		add_filter( 'pre_wp_mail', '__return_false' );

		$response = $this->submit_from(
			$this->account_url(),
			[
				'action' => 'signin',
				'npe'    => 'editor-unsent@example.test',
			]
		);

		$this->assertSame( add_query_arg( Sign_In_Page::NOTICE_PARAM, 'error', $this->account_url() ), $response['redirect'] );
	}

	/**
	 * A missing email returns the reader to the page with the matching message.
	 */
	public function test_missing_email_returns_to_the_page() {
		$response = $this->submit_from( $this->account_url(), [ 'action' => 'signin' ] );

		$this->assertSame( add_query_arg( Sign_In_Page::NOTICE_PARAM, 'invalid_email', $this->account_url() ), $response['redirect'] );
	}

	/**
	 * The auth form script still gets JSON, and so does modal mode.
	 */
	public function test_script_and_modal_mode_get_json() {
		$fields = [ 'npe' => 'json-reader@example.test' ];

		$script = $this->submit_from( $this->account_url(), $fields, false );

		Reader_Activation::update_setting( 'sign_in_display', 'modal' );
		$modal_mode = $this->submit_from( $this->account_url(), $fields );

		foreach ( [ $script, $modal_mode ] as $response ) {
			$this->assertNull( $response['redirect'] );
			$this->assertSame( 'Invalid request.', $response['json']['message'] );
		}
	}

	/**
	 * The page shows the message the reader was returned with, and nothing for an unknown one.
	 */
	public function test_page_shows_the_returned_message() {
		$this->go_to( add_query_arg( Sign_In_Page::NOTICE_PARAM, 'sent', $this->account_url() ) );
		$this->assertStringContainsString( 'Please check your inbox for an authentication link.', $this->render_form() );

		$this->go_to( add_query_arg( Sign_In_Page::NOTICE_PARAM, 'invalid_email', $this->account_url() ) );
		$html = $this->render_form();
		$this->assertStringContainsString( 'Please enter a valid email address.', $html );
		$this->assertStringContainsString( 'newspack-ui__inline-error', $html );

		$this->go_to( add_query_arg( Sign_In_Page::NOTICE_PARAM, '<b>made-up</b>', $this->account_url() ) );
		$this->assertSame( 1, preg_match( '#<div class="response"\s*>\s*</div>#', $this->render_form() ) );
	}
}
