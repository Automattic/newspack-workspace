<?php
/**
 * Tests for returning a reader to the account endpoint they asked for.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account;
use Newspack\Reader_Activation;
use Newspack\Sign_In_Page;

/**
 * A signed-out reader who asks for an account endpoint signs in on it, and
 * goes back to it rather than to the account root.
 *
 * @group Sign_In_Page
 */
class Newspack_Test_Sign_In_Page_Endpoint_Return extends WP_UnitTestCase {
	/**
	 * The native account page.
	 *
	 * @var int
	 */
	private $account_page_id;

	/**
	 * Set up a native account page in page mode with a subscriptions endpoint.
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
		add_filter( 'newspack_my_account_endpoints', fn( $endpoints ) => $endpoints + [ 'subscriptions' => 'Subscriptions' ] );
		My_Account::register_endpoints();
		$GLOBALS['wp_rewrite']->flush_rules();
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
		$GLOBALS['wp_scripts'] = null;
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * The subscriptions endpoint URL.
	 *
	 * @return string
	 */
	private function endpoint_url() {
		return My_Account::get_endpoint_url( 'subscriptions' );
	}

	/**
	 * Submit the auth form from a page.
	 *
	 * @param string $page_url The page the form is on.
	 * @param array  $fields   Form fields.
	 * @param bool   $no_js    Whether the browser submits it, rather than the auth form script.
	 * @return array{redirect: ?string, json: ?array}
	 */
	private function submit_from( $page_url, $fields, $no_js = false ) {
		$this->go_to( $page_url );
		$_SERVER['HTTP_REFERER'] = $page_url;
		$_POST                   = array_merge(
			[
				'reader-activation-auth-form' => '1',
				'action'                      => 'signin',
			],
			$no_js ? [ Sign_In_Page::NO_JS_FIELD => '1' ] : [],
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
	 * The reader-activation script's data.
	 *
	 * @return array
	 */
	private function script_config() {
		$GLOBALS['wp_scripts'] = null;
		Reader_Activation::enqueue_scripts();
		$data = wp_scripts()->get_data( Reader_Activation::SCRIPT_HANDLE, 'data' );
		$this->assertSame( 1, preg_match( '/var newspack_ras_config = (\{.*\});/', $data, $matches ) );
		return json_decode( $matches[1], true );
	}

	/**
	 * A new reader who registers on the endpoint goes back to it.
	 */
	public function test_registration_returns_to_the_endpoint() {
		$response = $this->submit_from( $this->endpoint_url(), [ 'npe' => 'endpoint-new@example.test' ] );

		$this->assertSame( 1, $response['json']['data']['registered'] ?? null );
		$this->assertSame( $this->endpoint_url(), $response['json']['data']['redirect_to'] );
	}

	/**
	 * Without JavaScript, a new reader goes back to the endpoint, and an existing one
	 * is emailed a link to it and returned to it with the message.
	 */
	public function test_no_js_returns_to_the_endpoint() {
		$response = $this->submit_from(
			$this->endpoint_url(),
			[
				'action' => 'signin',
				'npe'    => 'endpoint-no-js-new@example.test',
			],
			true
		);
		$this->assertSame( $this->endpoint_url(), $response['redirect'] );

		Reader_Activation::register_reader( 'endpoint-no-js@example.test', '', false );
		wp_set_current_user( 0 );
		$redirects = $this->capture_link_redirects();
		$response  = $this->submit_from(
			$this->endpoint_url(),
			[
				'action' => 'signin',
				'npe'    => 'endpoint-no-js@example.test',
			],
			true
		);

		$this->assertSame( add_query_arg( Sign_In_Page::NOTICE_PARAM, 'sent', $this->endpoint_url() ), $response['redirect'] );
		$this->assertSame( [ $this->endpoint_url() ], $redirects->getArrayCopy() );
	}

	/**
	 * A reader who signs in with a password or a code still continues to the endpoint.
	 */
	public function test_continue_link_still_points_at_the_endpoint() {
		$this->go_to( $this->endpoint_url() );
		ob_start();
		Reader_Activation::render_auth_form( false );
		$html = ob_get_clean();

		$this->assertSame( 1, preg_match( '#<a href="([^"]*)" class="auth-callback#', $html, $matches ) );
		$this->assertSame( esc_url( $this->endpoint_url() ), $matches[1] );
	}

	/**
	 * A page to return to still wins over the endpoint.
	 */
	public function test_redirect_wins_over_the_endpoint() {
		$story    = home_url( '/story/' );
		$response = $this->submit_from(
			add_query_arg( 'redirect', rawurlencode( $story ), $this->endpoint_url() ),
			[ 'npe' => 'endpoint-story@example.test' ]
		);

		$this->assertSame( $story, $response['json']['data']['redirect_to'] );
	}

	/**
	 * A reader who verifies their email on the endpoint goes back to it.
	 */
	public function test_verification_returns_to_the_endpoint() {
		My_Account::maybe_register_native_hooks();
		$user_id = self::factory()->user->create();
		update_user_meta( $user_id, Reader_Activation::READER, true );
		update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, false );
		wp_set_current_user( $user_id );
		$this->go_to( $this->endpoint_url() );

		$this->assertSame( $this->endpoint_url(), $this->script_config()['sign_in_return_url'] );
	}

	/**
	 * Modal mode is unchanged.
	 */
	public function test_modal_mode_is_unchanged() {
		Reader_Activation::update_setting( 'sign_in_display', 'modal' );

		$response = $this->submit_from( $this->endpoint_url(), [ 'npe' => 'endpoint-modal@example.test' ] );

		$this->assertArrayNotHasKey( 'redirect_to', $response['json']['data'] );
	}
}
