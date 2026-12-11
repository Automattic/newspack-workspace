<?php
/**
 * Tests the registration page recorded for readers who register on the page My Account sends them to.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account;
use Newspack\Reader_Activation;

/**
 * A reader who registers in the modal that My Account opened registered on My Account, not the homepage.
 *
 * @group My_Account_Sign_In_Redirect
 */
class Newspack_Test_My_Account_Sign_In_Redirect_Registration extends WP_Ajax_UnitTestCase {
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
		unset( $_POST['reader-activation-auth-form'], $_POST['action'], $_POST['npe'], $_SERVER['HTTP_REFERER'] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Register a new reader through the auth form submitted from a page.
	 *
	 * @param string $page_url The page the form is on.
	 * @param string $email    The new reader's email address.
	 * @return string The registration page recorded for the reader.
	 */
	private function register_from( $page_url, $email ) {
		$_SERVER['HTTP_REFERER']              = $page_url;
		$_POST['reader-activation-auth-form'] = '1';
		$_POST['action']                      = 'signin';
		$_POST['npe']                         = $email;

		try {
			Reader_Activation::process_auth_form();
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e );
		} catch ( WPDieException $e ) {
			unset( $e );
		}
		ob_start();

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
}
