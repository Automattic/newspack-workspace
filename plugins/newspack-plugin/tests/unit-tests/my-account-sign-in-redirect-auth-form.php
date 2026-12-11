<?php
/**
 * Tests the auth form on the page My Account sends a signed-out reader to.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account;
use Newspack\Reader_Activation;

/**
 * A reader who registers or asks for a sign-in link in the modal that My
 * Account opened is treated as being on the account page they asked for.
 *
 * @group My_Account_Sign_In_Redirect
 */
class Newspack_Test_My_Account_Sign_In_Redirect_Auth_Form extends WP_Ajax_UnitTestCase {
	/**
	 * Set up a native account page and a signed-out visitor.
	 */
	public function set_up() {
		parent::set_up();
		if ( My_Account::woocommerce_owns_shell() ) {
			$this->markTestSkipped( 'WooCommerce is active; native path not exercised.' );
		}
		$this->set_permalink_structure( '/%postname%/' );
		update_option( My_Account::PAGE_ID_OPTION, self::factory()->post->create( [ 'post_type' => 'page' ] ) );
		wp_set_current_user( 0 );
		add_filter( 'pre_wp_mail', '__return_true' );
		add_filter( 'newspack_recaptcha_verify_captcha', '__return_false' );
	}

	/**
	 * Clear the submitted form.
	 */
	public function tear_down() {
		unset( $_POST['reader-activation-auth-form'], $_POST['action'], $_POST['npe'], $_POST['redirect_url'], $_SERVER['HTTP_REFERER'] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Submit the auth form, standing in for the request the auth form script sends.
	 *
	 * @param array $fields Form fields.
	 */
	private function submit_auth_form( $fields ) {
		$_POST = array_merge( [ 'reader-activation-auth-form' => '1' ], $fields );
		try {
			Reader_Activation::process_auth_form();
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e );
		} catch ( WPDieException $e ) {
			unset( $e );
		}
		ob_start();
	}

	/**
	 * Register a new reader through the auth form submitted from a page.
	 *
	 * @param string $page_url The page the form is on.
	 * @param string $email    The new reader's email address.
	 * @return string The registration page recorded for the reader.
	 */
	private function register_from( $page_url, $email ) {
		$_SERVER['HTTP_REFERER'] = $page_url;
		$this->submit_auth_form(
			[
				'action' => 'signin',
				'npe'    => $email,
			]
		);

		$user = get_user_by( 'email', $email );
		$this->assertInstanceOf( WP_User::class, $user );
		return get_user_meta( $user->ID, Reader_Activation::REGISTRATION_PAGE, true );
	}

	/**
	 * The registration page is the account page the reader asked for.
	 */
	public function test_registration_page_is_the_requested_account_page() {
		$account_url = My_Account::get_endpoint_url( 'edit-account' );

		$registration_page = $this->register_from( add_query_arg( 'redirect', rawurlencode( $account_url ), home_url( '/' ) ), 'new-reader@example.test' );

		$this->assertSame( $account_url, $registration_page );
	}

	/**
	 * A redirect to anywhere else leaves the page the form was on.
	 */
	public function test_registration_page_ignores_a_redirect_off_my_account() {
		$registration_page = $this->register_from( add_query_arg( 'redirect', rawurlencode( 'https://evil.example.test/my-account/' ), home_url( '/' ) ), 'other-reader@example.test' );

		$this->assertSame( home_url( '/' ), $registration_page );
	}

	/**
	 * Ask for a sign-in link from the page the form is on, and return where the link sends the reader.
	 *
	 * @param string $page_url The page the form is on, which the auth form script posts as the redirect URL.
	 * @return string The page the emailed link returns the reader to.
	 */
	private function request_sign_in_link_from( $page_url ) {
		$email = 'link-reader@example.test';
		Reader_Activation::register_reader( $email, 'Link Reader', false );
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

		$this->submit_auth_form(
			[
				'action'       => 'link',
				'npe'          => $email,
				'redirect_url' => $page_url,
			]
		);

		$this->assertNotNull( $link_redirect, 'No sign-in link was sent.' );
		return $link_redirect;
	}

	/**
	 * The emailed link goes straight to the account page the reader asked for.
	 */
	public function test_emailed_link_returns_to_the_requested_account_page() {
		$account_url = My_Account::get_endpoint_url( 'edit-account' );

		$link_redirect = $this->request_sign_in_link_from( add_query_arg( 'redirect', rawurlencode( $account_url ), home_url( '/' ) ) );

		$this->assertSame( $account_url, $link_redirect );
	}

	/**
	 * A redirect to anywhere else leaves the emailed link on the page the form was on.
	 */
	public function test_emailed_link_ignores_a_redirect_off_my_account() {
		$page_url = add_query_arg( 'redirect', rawurlencode( 'https://evil.example.test/my-account/' ), home_url( '/' ) );

		$this->assertSame( $page_url, $this->request_sign_in_link_from( $page_url ) );
	}

	/**
	 * A checkout started on the page keeps the emailed link on that page, so the checkout resumes.
	 */
	public function test_emailed_link_keeps_a_pending_checkout() {
		$page_url = add_query_arg(
			[
				'redirect' => rawurlencode( My_Account::get_endpoint_url( 'edit-account' ) ),
				'checkout' => '1',
			],
			home_url( '/' )
		);

		$this->assertSame( $page_url, $this->request_sign_in_link_from( $page_url ) );
	}
}
