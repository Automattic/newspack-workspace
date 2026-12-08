<?php
/**
 * Tests where the auth form sends a reader after signing in on My Account.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account;
use Newspack\Reader_Activation;
use Newspack\WooCommerce_My_Account;

/**
 * A signed-out reader who opens a My Account endpoint sees the sign-in form in
 * its place. Signing in must return them to that endpoint, not the account root.
 */
class Newspack_Test_RA_Auth_Callback extends WP_UnitTestCase {

	/**
	 * Render the auth form on a My Account endpoint and return the "Continue" link target.
	 *
	 * @param string $endpoint       The current My Account endpoint, '' for the account root.
	 * @param string $endpoint_value The endpoint's value, such as a group's subscription ID.
	 * @return string The auth-callback href.
	 */
	private function get_auth_callback_url( $endpoint, $endpoint_value = '' ) {
		$GLOBALS['newspack_test_wc_endpoint'] = $endpoint;
		set_query_var( $endpoint, $endpoint_value );

		ob_start();
		Reader_Activation::render_auth_form( false );
		$auth_form_html = ob_get_clean();

		$this->assertSame( 1, preg_match( '/<a href="([^"]*)" class="auth-callback/', $auth_form_html, $matches ) );
		return html_entity_decode( $matches[1] );
	}

	/**
	 * Without WooCommerce, the native account page returns the reader to the requested endpoint too.
	 */
	public function test_signing_in_on_native_my_account_returns_to_the_requested_endpoint() {
		$this->set_permalink_structure( '/%postname%/' );
		$account_page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		update_option( My_Account::PAGE_ID_OPTION, $account_page_id );
		$add_group_endpoint = fn( $endpoints ) => $endpoints + [ 'group' => 'Group' ];
		add_filter( 'newspack_my_account_endpoints', $add_group_endpoint );

		$this->go_to( get_permalink( $account_page_id ) );
		global $wp;
		$wp->query_vars['group'] = '63';
		set_query_var( 'group', '63' );

		ob_start();
		Reader_Activation::render_auth_form( false );
		$auth_form_html = ob_get_clean();

		remove_filter( 'newspack_my_account_endpoints', $add_group_endpoint );
		$this->assertSame( 1, preg_match( '/<a href="([^"]*)" class="auth-callback/', $auth_form_html, $matches ) );
		$this->assertSame( get_permalink( $account_page_id ) . 'group/63/', html_entity_decode( $matches[1] ) );
	}

	/**
	 * The callback is the requested endpoint, except the lost-password form.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_signing_in_on_my_account_returns_to_the_requested_endpoint() {
		$this->stub_woocommerce();

		$this->assertSame( 'https://example.test/my-account/group/63/', $this->get_auth_callback_url( 'group', '63' ) );
		$this->assertSame( 'https://example.test/my-account/', $this->get_auth_callback_url( '' ) );

		// A signed-in reader has no use for the lost-password form.
		$this->assertSame( 'https://example.test/my-account/', $this->get_auth_callback_url( 'lost-password' ) );
	}

	/**
	 * WooCommerce Subscriptions sends a signed-out reader who opens a renewal payment
	 * link to the account root with its own args, so signing in must keep them.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_signing_in_on_my_account_keeps_the_args_subscriptions_returns_the_reader_with() {
		$this->stub_woocommerce();
		$_GET = [
			'wcs_redirect'    => 'pay_for_order',
			'wcs_redirect_id' => '72',
			'utm_source'      => 'email',
		];

		$this->assertSame( 'https://example.test/my-account/?wcs_redirect=pay_for_order&wcs_redirect_id=72', $this->get_auth_callback_url( '' ) );
	}

	/**
	 * Once signed in, the reader goes on to where WooCommerce's login redirect sends them,
	 * but never off the site.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_signed_in_reader_on_my_account_goes_on_to_the_login_redirect_destination() {
		eval( // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test-only stand-in for WooCommerce's page helpers.
			'function is_account_page() {
				return true;
			}
			function wc_get_page_permalink( $page ) {
				return home_url( "/my-account/" );
			}'
		);
		wp_set_current_user( self::factory()->user->create() );
		$_GET = [
			'wcs_redirect'    => 'pay_for_order',
			'wcs_redirect_id' => '72',
		];
		$payment_url = home_url( '/checkout/order-pay/72/?pay_for_order=true&key=wc_order_test' );

		$redirect_location = function () {
			$location = null;
			$capture  = function ( $url ) use ( &$location ) {
				$location = $url;
				throw new \Exception( 'redirect_intercepted' );
			};
			add_filter( 'wp_redirect', $capture, 1 );
			try {
				WooCommerce_My_Account::redirect_after_sign_in();
			} catch ( \Exception $e ) {
				unset( $e );
			}
			remove_filter( 'wp_redirect', $capture, 1 );
			return $location;
		};

		add_filter( 'woocommerce_login_redirect', fn() => $payment_url );
		$this->assertSame( $payment_url, $redirect_location() );

		remove_all_filters( 'woocommerce_login_redirect' );
		add_filter( 'woocommerce_login_redirect', fn() => 'https://elsewhere.example.test/' );
		$this->assertNull( $redirect_location() );
	}

	/**
	 * A callback that returns the request URL, with the args still on it, must not loop.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_login_redirect_that_returns_the_request_url_does_not_redirect() {
		$this->stub_woocommerce();
		wp_set_current_user( self::factory()->user->create() );
		$_GET = [
			'wcs_redirect'    => 'pay_for_order',
			'wcs_redirect_id' => '72',
		];
		add_filter( 'woocommerce_login_redirect', fn() => home_url( '/my-account/?wcs_redirect=pay_for_order&wcs_redirect_id=72' ) );

		$this->assertNull( $this->redirect_after_sign_in_location() );
	}

	/**
	 * A callback that returns no destination leaves the reader on the account page.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_login_redirect_without_a_destination_does_not_redirect() {
		$this->stub_woocommerce();
		wp_set_current_user( self::factory()->user->create() );
		$_GET = [
			'wcs_redirect'    => 'pay_for_order',
			'wcs_redirect_id' => '72',
		];
		add_filter( 'woocommerce_login_redirect', '__return_empty_string' );

		$this->assertNull( $this->redirect_after_sign_in_location() );
	}

	/**
	 * Only the pair Subscriptions acts on applies the login redirect.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_login_redirect_filter_only_runs_for_the_subscriptions_payment_pair() {
		$this->stub_woocommerce();
		wp_set_current_user( self::factory()->user->create() );
		$filter_runs = 0;
		add_filter(
			'woocommerce_login_redirect',
			function () use ( &$filter_runs ) {
				++$filter_runs;
				return home_url( '/checkout/order-pay/72/' );
			}
		);

		foreach ( [
			[
				'wcs_redirect'    => 'other',
				'wcs_redirect_id' => '72',
			],
			[ 'wcs_redirect' => 'pay_for_order' ],
			[
				'wcs_redirect'    => 'pay_for_order',
				'wcs_redirect_id' => 'abc',
			],
		] as $query ) {
			$_GET = $query;
			$this->assertNull( $this->redirect_after_sign_in_location() );
		}
		$this->assertSame( 0, $filter_runs );

		$_GET = [
			'wcs_redirect'    => 'pay_for_order',
			'wcs_redirect_id' => '72',
		];
		$this->assertSame( home_url( '/checkout/order-pay/72/' ), $this->redirect_after_sign_in_location() );
		$this->assertSame( 1, $filter_runs );
	}

	/**
	 * The reader gets the plain payment page, as when already signed in.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_login_redirect_drops_the_my_account_checkout_marker() {
		$this->stub_woocommerce();
		wp_set_current_user( self::factory()->user->create() );
		$_GET = [
			'wcs_redirect'    => 'pay_for_order',
			'wcs_redirect_id' => '72',
		];
		add_filter( 'woocommerce_login_redirect', fn() => home_url( '/checkout/order-pay/72/?pay_for_order=true&my_account_checkout=1' ) );

		$this->assertSame( home_url( '/checkout/order-pay/72/?pay_for_order=true' ), $this->redirect_after_sign_in_location() );
	}

	/**
	 * Run the post-sign-in redirect and return where it went, if anywhere.
	 *
	 * @return string|null
	 */
	private function redirect_after_sign_in_location() {
		$location = null;
		$capture  = function ( $url ) use ( &$location ) {
			$location = $url;
			throw new \Exception( 'redirect_intercepted' );
		};
		add_filter( 'wp_redirect', $capture, 1 );
		try {
			WooCommerce_My_Account::redirect_after_sign_in();
		} catch ( \Exception $e ) {
			unset( $e );
		}
		remove_filter( 'wp_redirect', $capture, 1 );
		return $location;
	}

	/**
	 * Stub the WooCommerce functions the auth form reads. The separate process keeps
	 * these global definitions away from tests/mocks/wc-mocks.php.
	 */
	private function stub_woocommerce() {
		eval( // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test-only stand-in for WooCommerce's query object.
			'function WC() {
				return (object) [
					"query" => new class() {
						public function get_current_endpoint() {
							return $GLOBALS["newspack_test_wc_endpoint"];
						}
					},
				];
			}
			function is_account_page() {
				return true;
			}
			function wc_get_page_permalink( $page ) {
				return "https://example.test/my-account/";
			}
			function wc_get_endpoint_url( $endpoint, $value, $permalink ) {
				return $permalink . $endpoint . "/" . ( $value ? $value . "/" : "" );
			}'
		);
	}
}
