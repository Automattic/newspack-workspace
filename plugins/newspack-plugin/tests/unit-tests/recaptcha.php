<?php
/**
 * Tests for the Recaptcha class.
 *
 * @package Newspack\Tests
 */

use Newspack\Recaptcha;

require_once NEWSPACK_ABSPATH . 'tests/mocks/tec-community-events-mocks.php';

/**
 * Class Test_Recaptcha
 */
class Test_Recaptcha extends WP_UnitTestCase {
	/**
	 * Reset options, enqueued scripts, and the TEC page global before each test.
	 */
	public function set_up() {
		parent::set_up();
		delete_option( 'newspack_recaptcha_use_captcha' );
		delete_option( 'newspack_recaptcha_version' );
		delete_option( 'newspack_recaptcha_credentials' );
		wp_dequeue_script( 'newspack-recaptcha' );
		wp_dequeue_script( 'newspack-recaptcha-api' );
		wp_deregister_script( 'newspack-recaptcha' );
		wp_deregister_script( 'newspack-recaptcha-api' );
		wp_dequeue_style( 'newspack-recaptcha' );
		wp_deregister_style( 'newspack-recaptcha' );
		wp_dequeue_script( Recaptcha::CHECKOUT_BLOCK_SCRIPT_HANDLE );
		wp_deregister_script( Recaptcha::CHECKOUT_BLOCK_SCRIPT_HANDLE );
		wp_dequeue_script( 'wc_stripe_express_checkout' );
		wp_deregister_script( 'wc_stripe_express_checkout' );
		$GLOBALS['newspack_test_is_tec_community_page'] = false;
	}

	/**
	 * Configure valid reCAPTCHA v3 credentials so can_use_captcha() returns true.
	 */
	private function enable_recaptcha() {
		update_option( 'newspack_recaptcha_use_captcha', true );
		update_option( 'newspack_recaptcha_version', 'v3' );
		update_option(
			'newspack_recaptcha_credentials',
			[
				'v3'           => [
					'site_key'    => 'test_key',
					'site_secret' => 'test_secret',
				],
				'v2_invisible' => [
					'site_key'    => '',
					'site_secret' => '',
				],
			]
		);
	}

	/**
	 * Normal front-end pages should enqueue Google's reCAPTCHA api.js.
	 */
	public function test_enqueues_api_script_on_normal_page() {
		$this->enable_recaptcha();
		$GLOBALS['newspack_test_is_tec_community_page'] = false;

		Recaptcha::register_scripts();

		$this->assertTrue(
			wp_script_is( 'newspack-recaptcha-api', 'enqueued' ),
			'reCAPTCHA api.js should be enqueued on a normal page when reCAPTCHA is enabled.'
		);
	}

	/**
	 * The TEC Community Events submission page should bail out and not enqueue api.js.
	 */
	public function test_skips_api_script_on_tec_community_page() {
		$this->enable_recaptcha();
		$GLOBALS['newspack_test_is_tec_community_page'] = true;

		Recaptcha::register_scripts();

		$this->assertFalse(
			wp_script_is( 'newspack-recaptcha-api', 'enqueued' ),
			'reCAPTCHA api.js should NOT be enqueued on TEC Community Events submission pages.'
		);
	}

	/**
	 * When reCAPTCHA is disabled, api.js should never be enqueued regardless of page.
	 */
	public function test_does_not_enqueue_when_recaptcha_disabled() {
		delete_option( 'newspack_recaptcha_use_captcha' );
		$GLOBALS['newspack_test_is_tec_community_page'] = false;

		Recaptcha::register_scripts();

		$this->assertFalse(
			wp_script_is( 'newspack-recaptcha-api', 'enqueued' ),
			'reCAPTCHA api.js should not be enqueued when reCAPTCHA is disabled.'
		);
	}

	/**
	 * Mock Google's response, passing only the token "good".
	 */
	private function mock_siteverify() {
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) {
				return [
					'body'     => wp_json_encode(
						[
							'success' => false !== strpos( $url, 'response=good' ),
							'score'   => 0.9,
						]
					),
					'response' => [ 'code' => 200 ],
				];
			},
			10,
			3
		);
	}

	/**
	 * With no argument the token comes from the form, as every existing caller expects.
	 */
	public function test_verify_captcha_defaults_to_the_form_token() {
		$this->enable_recaptcha();
		$this->mock_siteverify();
		$_POST['g-recaptcha-response'] = 'good';

		$result = Recaptcha::verify_captcha();
		unset( $_POST['g-recaptcha-response'] );

		$this->assertTrue( $result );
	}

	/**
	 * The token travels in the siteverify query string, so it must be URL-encoded there.
	 */
	public function test_verify_captcha_encodes_the_token_for_siteverify() {
		$this->enable_recaptcha();
		$seen = '';
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( &$seen ) {
				$seen = $url;
				return [
					'body'     => wp_json_encode(
						[
							'success' => true,
							'score'   => 0.9,
						]
					),
					'response' => [ 'code' => 200 ],
				];
			},
			10,
			3
		);

		Recaptcha::verify_captcha( 'a b&response=good' );

		$this->assertStringContainsString( 'response=a%20b%26response%3Dgood', $seen );
	}

	/**
	 * A token passed in is the only one judged, even when empty.
	 */
	public function test_verify_captcha_prefers_the_given_token() {
		$this->enable_recaptcha();
		$this->mock_siteverify();
		$_POST['g-recaptcha-response'] = 'good';

		$given_bad   = Recaptcha::verify_captcha( 'bad' );
		$given_empty = Recaptcha::verify_captcha( '' );
		unset( $_POST['g-recaptcha-response'] );

		$this->assertWPError( $given_bad );
		$this->assertWPError( $given_empty );
		$this->assertTrue( Recaptcha::verify_captcha( 'good' ) );
	}

	/**
	 * The Checkout block script loads only where the server will ask for its token.
	 */
	public function test_checkout_block_script_follows_the_server_decision() {
		$this->enable_recaptcha();
		do_action( 'wp_enqueue_scripts' );

		add_filter( 'newspack_recaptcha_verify_captcha', '__return_false' );
		Recaptcha::enqueue_checkout_block_script();
		remove_filter( 'newspack_recaptcha_verify_captcha', '__return_false' );
		$this->assertFalse( wp_script_is( Recaptcha::CHECKOUT_BLOCK_SCRIPT_HANDLE, 'enqueued' ) );

		Recaptcha::enqueue_checkout_block_script();
		$this->assertTrue( wp_script_is( Recaptcha::CHECKOUT_BLOCK_SCRIPT_HANDLE, 'enqueued' ) );
	}

	/**
	 * Stripe's express buttons get the token script under v3 on any page they load on.
	 */
	public function test_express_checkout_script_follows_stripe() {
		$this->enable_recaptcha();
		$credentials                 = get_option( 'newspack_recaptcha_credentials' );
		$credentials['v2_invisible'] = [
			'site_key'    => 'test_v2_key',
			'site_secret' => 'test_v2_secret',
		];
		update_option( 'newspack_recaptcha_credentials', $credentials );
		do_action( 'wp_enqueue_scripts' );
		$this->assertFalse( wp_script_is( Recaptcha::CHECKOUT_BLOCK_SCRIPT_HANDLE, 'enqueued' ), 'No express buttons, no script.' );

		// Stripe enqueues its express script at the default priority.
		$enqueue_stripe = function () {
			wp_enqueue_script( 'wc_stripe_express_checkout', 'https://example.test/express-checkout.js', [], '1', true );
		};
		add_action( 'wp_enqueue_scripts', $enqueue_stripe );

		update_option( 'newspack_recaptcha_version', 'v2_invisible' );
		do_action( 'wp_enqueue_scripts' );
		$this->assertFalse( wp_script_is( Recaptcha::CHECKOUT_BLOCK_SCRIPT_HANDLE, 'enqueued' ), 'v2 leaves wallets alone.' );

		update_option( 'newspack_recaptcha_version', 'v3' );
		add_filter( 'newspack_recaptcha_verify_captcha', '__return_false' );
		do_action( 'wp_enqueue_scripts' );
		remove_filter( 'newspack_recaptcha_verify_captcha', '__return_false' );
		$this->assertFalse( wp_script_is( Recaptcha::CHECKOUT_BLOCK_SCRIPT_HANDLE, 'enqueued' ), 'Follows the server decision.' );

		// Start with Stripe's script dequeued, so the check has to run after Stripe's enqueue.
		wp_dequeue_script( 'wc_stripe_express_checkout' );
		do_action( 'wp_enqueue_scripts' );
		remove_action( 'wp_enqueue_scripts', $enqueue_stripe );
		$this->assertTrue( wp_script_is( Recaptcha::CHECKOUT_BLOCK_SCRIPT_HANDLE, 'enqueued' ) );
	}

	/**
	 * Versions a form can be protected with.
	 *
	 * @return array[]
	 */
	public function provide_versions() {
		return [
			'v3'           => [ 'v3' ],
			'v2 invisible' => [ 'v2_invisible' ],
		];
	}

	/**
	 * A form that arrives without a token asks the reader to retry, and to allow reCAPTCHA
	 * if a cookie consent tool or a content blocker is holding it back.
	 *
	 * @dataProvider provide_versions
	 *
	 * @param string $version reCAPTCHA version.
	 */
	public function test_missing_token_asks_for_retry_and_consent( $version ) {
		$this->enable_recaptcha();
		update_option( 'newspack_recaptcha_version', $version );
		update_option(
			'newspack_recaptcha_credentials',
			[
				$version => [
					'site_key'    => 'test_key',
					'site_secret' => 'test_secret',
				],
			]
		);
		unset( $_POST['g-recaptcha-response'] );

		$captcha_error = Recaptcha::verify_captcha();

		$this->assertWPError( $captcha_error );
		$this->assertSame( 'newspack_recaptcha_invalid_token', $captcha_error->get_error_code() );
		$this->assertSame(
			"We couldn't complete the reCAPTCHA check. Please try again. If you haven't accepted cookies or you use a content blocker, allow reCAPTCHA first.",
			$captcha_error->get_error_message()
		);
	}

	/**
	 * A v3 token that Google scores below the threshold gets the generic message:
	 * only the missing-token case names cookies and blockers.
	 */
	public function test_low_v3_score_keeps_generic_error() {
		$this->enable_recaptcha();
		$_POST['g-recaptcha-response'] = 'test-token';
		$mock_siteverify               = function () {
			return [
				'headers'  => [],
				'body'     => wp_json_encode(
					[
						'success' => true,
						'score'   => 0.1,
					]
				),
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
			];
		};
		add_filter( 'pre_http_request', $mock_siteverify );

		$captcha_error = Recaptcha::verify_captcha();

		remove_filter( 'pre_http_request', $mock_siteverify );
		unset( $_POST['g-recaptcha-response'] );
		$this->assertWPError( $captcha_error );
		$this->assertSame( 'newspack_recaptcha_failure', $captcha_error->get_error_code() );
		$this->assertSame( 'Could not complete this request. Please try again later.', $captcha_error->get_error_message() );
	}
}
