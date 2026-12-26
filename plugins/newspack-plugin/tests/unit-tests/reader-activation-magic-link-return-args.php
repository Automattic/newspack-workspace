<?php
/**
 * Tests that the sign-in email keeps the args of a renewal payment link.
 *
 * @package Newspack\Tests
 */

use Newspack\Magic_Link;
use Newspack\Reader_Activation;

/**
 * A signed-out reader who opens a renewal payment link from an email signs in on the
 * homepage. Signing in from the emailed sign-in link must bring the payment link's
 * args back, so the payment opens.
 *
 * @group renewal-payment-link
 */
class Newspack_Test_RA_Magic_Link_Return_Args extends WP_Ajax_UnitTestCase {

	/**
	 * Clean up after each test.
	 */
	public function tear_down() {
		$_GET  = [];
		$_POST = [];
		unset( $_SERVER['HTTP_REFERER'] );
		parent::tear_down();
	}

	/**
	 * The emailed link points back at the page with the args, and drops the rest of the query.
	 */
	public function test_sign_in_email_links_back_to_the_page_with_the_payment_link_args() {
		Reader_Activation::register_reader( 'renewal-reader@example.test', 'Renewal Reader', false );
		$_SERVER['HTTP_REFERER']              = home_url( '/?np_pay_order=72&np_order_key=wc_order_Ab12Cd34&utm_source=email' );
		$_POST['reader-activation-auth-form'] = '1';
		$_POST['action']                      = 'link';
		$_POST['npe']                         = 'renewal-reader@example.test';

		$emailed_destination = null;
		$capture             = function ( $config_name, $email_type, $user, $redirect_to ) use ( &$emailed_destination ) {
			$emailed_destination = $redirect_to;
			return $config_name;
		};
		add_filter( 'newspack_magic_link_email_config', $capture, 10, 4 );
		try {
			Reader_Activation::process_auth_form();
		} catch ( WPAjaxDieContinueException | WPDieException $e ) {
			unset( $e );
		}
		remove_filter( 'newspack_magic_link_email_config', $capture, 10 );
		// Reopen a buffer so tear_down's buffer level matches (PHPUnit flags mismatches).
		ob_start();

		$this->assertSame( home_url( '/?np_pay_order=72&np_order_key=wc_order_Ab12Cd34' ), $emailed_destination );
	}

	/**
	 * Following the emailed link keeps the args on the page it redirects to.
	 */
	public function test_following_the_sign_in_link_keeps_the_payment_link_args() {
		$_GET = [
			'action'       => Magic_Link::AUTH_ACTION,
			'token'        => 'expired-token',
			'secret'       => 'unknown-secret',
			'np_pay_order' => '72',
			'np_order_key' => 'wc_order_Ab12Cd34',
		];

		$location = null;
		$capture  = function ( $url ) use ( &$location ) {
			$location = $url;
			throw new \Exception( 'redirect_intercepted' );
		};
		add_filter( 'wp_redirect', $capture, 1 );
		try {
			Magic_Link::process_token_request();
		} catch ( \Exception $e ) {
			unset( $e );
		}
		remove_filter( 'wp_redirect', $capture, 1 );

		wp_parse_str( (string) wp_parse_url( (string) $location, PHP_URL_QUERY ), $redirect_args );
		$this->assertSame( '72', $redirect_args['np_pay_order'] ?? null );
		$this->assertSame( 'wc_order_Ab12Cd34', $redirect_args['np_order_key'] ?? null );
	}

	/**
	 * A malformed payment link arg cannot smuggle extra parameters into the redirect.
	 */
	public function test_following_the_sign_in_link_cannot_add_parameters_through_a_payment_link_arg() {
		$_GET = [
			'action'       => Magic_Link::AUTH_ACTION,
			'token'        => 'expired-token',
			'secret'       => 'unknown-secret',
			'np_pay_order' => '72',
			'np_order_key' => 'wc_order_Ab12Cd34&injected=1',
		];

		$location = null;
		$capture  = function ( $url ) use ( &$location ) {
			$location = $url;
			throw new \Exception( 'redirect_intercepted' );
		};
		add_filter( 'wp_redirect', $capture, 1 );
		try {
			Magic_Link::process_token_request();
		} catch ( \Exception $e ) {
			unset( $e );
		}
		remove_filter( 'wp_redirect', $capture, 1 );

		wp_parse_str( (string) wp_parse_url( (string) $location, PHP_URL_QUERY ), $redirect_args );
		$this->assertArrayNotHasKey( 'injected', $redirect_args );
		$this->assertArrayNotHasKey( 'np_pay_order', $redirect_args );
		$this->assertArrayNotHasKey( 'np_order_key', $redirect_args );
	}
}
