<?php
/**
 * Tests for sending signed-out readers from My Account to the sign-in modal.
 *
 * @package Newspack\Tests
 */

use Newspack\Magic_Link;
use Newspack\My_Account;

/**
 * A signed-out reader who asks for My Account signs in through the modal on the
 * homepage and comes back to the account page they asked for.
 *
 * @group My_Account_Sign_In_Redirect
 */
class Newspack_Test_My_Account_Sign_In_Redirect extends WP_UnitTestCase {
	/**
	 * The native account page.
	 *
	 * @var int
	 */
	private $account_page_id;

	/**
	 * The request method before the test.
	 *
	 * @var string|null
	 */
	private $request_method;

	/**
	 * Set up a native account page with a `group` endpoint.
	 */
	public function set_up() {
		parent::set_up();
		$this->request_method = $_SERVER['REQUEST_METHOD'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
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
		add_filter( 'newspack_my_account_endpoints', [ $this, 'add_endpoints' ] );
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	/**
	 * Restore globals and filters.
	 */
	public function tear_down() {
		remove_filter( 'newspack_my_account_endpoints', [ $this, 'add_endpoints' ] );
		remove_all_filters( 'newspack_reader_activation_enabled' );
		remove_all_filters( 'newspack_reader_activation_should_render_auth' );
		remove_all_filters( 'newspack_my_account_sign_in_redirect_url' );
		remove_all_filters( 'wp_redirect' );
		delete_option( My_Account::PAGE_ID_OPTION );
		delete_option( 'show_on_front' );
		delete_option( 'page_on_front' );
		if ( null === $this->request_method ) {
			unset( $_SERVER['REQUEST_METHOD'] );
		} else {
			$_SERVER['REQUEST_METHOD'] = $this->request_method;
		}
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Endpoints the tests visit.
	 *
	 * @param array $endpoints Endpoint slugs => labels.
	 * @return array
	 */
	public function add_endpoints( $endpoints ) {
		return $endpoints + [
			'group'           => 'Group',
			'lost-password'   => 'Lost password',
			'customer-logout' => 'Sign out',
		];
	}

	/**
	 * Visit the account page, or one of its endpoints.
	 *
	 * @param string $endpoint Endpoint slug, or '' for the account root.
	 * @param string $value    Endpoint value.
	 * @param array  $query    Query arguments.
	 */
	private function visit_account( $endpoint = '', $value = '', $query = [] ) {
		$this->go_to( add_query_arg( $query, get_permalink( $this->account_page_id ) ) );
		if ( '' !== $endpoint ) {
			global $wp;
			$wp->query_vars[ $endpoint ] = $value;
			set_query_var( $endpoint, $value );
		}
	}

	/**
	 * The homepage URL that opens the modal and returns the reader to the given URL.
	 *
	 * @param string $return_url Account URL to return to.
	 * @return string
	 */
	private function sign_in_url( $return_url ) {
		return home_url( '/' ) . '?redirect=' . rawurlencode( $return_url ) . '#signin_modal';
	}

	/**
	 * Throw the location of any redirect, which stands in for the redirect and the exit after it.
	 */
	private function throw_on_redirect() {
		// phpcs:disable WordPressVIPMinimum.Hooks.AlwaysReturnInFilter.TerminatingInsteadOfReturn, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stands in for the redirect and the exit after it.
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new Exception( $location );
			}
		);
		// phpcs:enable
	}

	/**
	 * A signed-out reader on the account root is sent to the homepage with the modal open.
	 */
	public function test_signed_out_reader_on_account_root_is_sent_to_sign_in_on_the_homepage() {
		$this->visit_account();

		$this->assertSame(
			$this->sign_in_url( get_permalink( $this->account_page_id ) ),
			My_Account::get_sign_in_redirect_url()
		);
	}

	/**
	 * The return URL is the endpoint the reader asked for, such as a group.
	 */
	public function test_return_url_is_the_requested_endpoint() {
		$this->visit_account( 'group', '83' );

		$this->assertSame(
			$this->sign_in_url( get_permalink( $this->account_page_id ) . 'group/83/' ),
			My_Account::get_sign_in_redirect_url()
		);
	}

	/**
	 * A signed-in reader keeps My Account.
	 */
	public function test_signed_in_reader_is_not_redirected() {
		wp_set_current_user( self::factory()->user->create() );
		$this->visit_account( 'group', '83' );

		$this->assertSame( '', My_Account::get_sign_in_redirect_url() );
	}

	/**
	 * Links that act on an account carry a key or token in the query string, and keep the signed-out page.
	 */
	public function test_any_query_string_keeps_the_signed_out_page() {
		$queries = [
			[
				'key'   => 'abc',
				'login' => 'reader',
			],
			[ 'reset-password' => 'nonce' ],
			[ 'magic-link' => 'nonce' ],
			[
				'delete-account-form' => 'nonce',
				'token'               => 'abc',
			],
			[ 'account-deleted' => '1' ],
			[ 'verify-email-change' => 'secret' ],
			[ 'cancel-email-change' => 'secret' ],
			[
				'message'  => 'Done',
				'is_error' => '0',
			],
			[ Magic_Link::AUTH_ACTION_RESULT => '0' ],
			[ 'redirect' => 'https://example.org/oauth/authorize' ],
			[ 'utm_source' => 'newsletter' ],
		];
		foreach ( $queries as $query ) {
			$this->visit_account( '', '', $query );
			$this->assertSame( '', My_Account::get_sign_in_redirect_url(), wp_json_encode( $query ) );
		}
	}

	/**
	 * Lost-password and sign-out endpoints keep the signed-out page.
	 */
	public function test_lost_password_and_sign_out_endpoints_keep_the_signed_out_page() {
		foreach ( [ 'lost-password', 'customer-logout' ] as $endpoint ) {
			$this->visit_account( $endpoint, '' );
			$this->assertSame( '', My_Account::get_sign_in_redirect_url(), $endpoint );
		}
	}

	/**
	 * Form submissions, such as the sign-in form posting to the account page, are never redirected.
	 */
	public function test_post_requests_are_not_redirected() {
		$this->visit_account();
		$_SERVER['REQUEST_METHOD'] = 'POST';

		$this->assertSame( '', My_Account::get_sign_in_redirect_url() );
	}

	/**
	 * Pages other than My Account are not redirected.
	 */
	public function test_other_pages_are_not_redirected() {
		$this->go_to( get_permalink( self::factory()->post->create( [ 'post_type' => 'page' ] ) ) );

		$this->assertSame( '', My_Account::get_sign_in_redirect_url() );
	}

	/**
	 * Without the modal, or without Audience Management, the signed-out page stays.
	 */
	public function test_sites_without_the_modal_keep_the_signed_out_page() {
		$this->visit_account();
		add_filter( 'newspack_reader_activation_should_render_auth', '__return_false' );
		$this->assertSame( '', My_Account::get_sign_in_redirect_url() );

		remove_all_filters( 'newspack_reader_activation_should_render_auth' );
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		$this->assertSame( '', My_Account::get_sign_in_redirect_url() );
	}

	/**
	 * Sites can keep the signed-out page.
	 */
	public function test_filter_keeps_the_signed_out_page() {
		$this->visit_account();
		add_filter( 'newspack_my_account_sign_in_redirect_url', '__return_empty_string' );

		$this->assertSame( '', My_Account::get_sign_in_redirect_url() );
	}

	/**
	 * Even when My Account is the front page, the sign-in URL doesn't redirect again.
	 */
	public function test_sign_in_url_never_redirects_again() {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->account_page_id );
		$this->go_to( home_url( '/' ) );
		$this->assertTrue( My_Account::is_account_page() );
		$sign_in_url = My_Account::get_sign_in_redirect_url();
		$this->assertNotSame( '', $sign_in_url );

		$this->go_to( $sign_in_url );

		$this->assertSame( '', My_Account::get_sign_in_redirect_url() );
	}

	/**
	 * Only this site's account page and its endpoints are accepted as the page to return to.
	 */
	public function test_is_account_url() {
		$account_url = get_permalink( $this->account_page_id );
		$parts       = wp_parse_url( $account_url );
		$origin      = $parts['scheme'] . '://' . $parts['host'];

		$this->assertTrue( My_Account::is_account_url( $account_url ) );
		$this->assertTrue( My_Account::is_account_url( $account_url . 'group/83/' ) );
		$this->assertTrue( My_Account::is_account_url( untrailingslashit( $account_url ) ) );

		$rejected = [
			'',
			'/my-account/',
			'https://evil.test/my-account/',
			'//evil.test/my-account/',
			str_replace( $parts['scheme'] . '://', 'ftp://', $account_url ),
			$origin . ':8443/my-account/',
			'javascript:alert(1)//' . $parts['host'] . '/my-account/',
			$parts['scheme'] . '://user:pass@' . $parts['host'] . '/my-account/',
			$account_url . '?delete-account-form=nonce',
			$account_url . '#section',
			$account_url . '../wp-admin/',
			$account_url . '%2e%2e/wp-admin/',
			$origin . '/my-account-2/',
			$origin . '/',
			$origin . '/wp-admin/',
		];
		foreach ( $rejected as $url ) {
			$this->assertFalse( My_Account::is_account_url( $url ), $url );
		}
	}

	/**
	 * The homepage reads the return URL only when it is an account URL.
	 */
	public function test_sign_in_return_url_on_the_homepage() {
		$account_url = get_permalink( $this->account_page_id ) . 'group/83/';

		$this->go_to( add_query_arg( 'redirect', rawurlencode( $account_url ), home_url( '/' ) ) );
		$this->assertSame( $account_url, My_Account::get_sign_in_return_url() );

		$this->go_to( add_query_arg( 'redirect', rawurlencode( 'https://evil.test/my-account/' ), home_url( '/' ) ) );
		$this->assertSame( '', My_Account::get_sign_in_return_url() );

		$other_page = get_permalink( self::factory()->post->create( [ 'post_type' => 'page' ] ) );
		$this->go_to( add_query_arg( 'redirect', rawurlencode( $account_url ), $other_page ) );
		$this->assertSame( '', My_Account::get_sign_in_return_url() );
	}

	/**
	 * A reader already signed in on the homepage, as after a magic link, goes on to the account page.
	 */
	public function test_signed_in_reader_on_the_homepage_returns_to_the_account_page() {
		$account_url = get_permalink( $this->account_page_id ) . 'group/83/';
		$this->throw_on_redirect();
		wp_set_current_user( self::factory()->user->create() );
		$this->go_to(
			add_query_arg(
				[
					'redirect'                     => rawurlencode( $account_url ),
					Magic_Link::AUTH_ACTION_RESULT => '1',
				],
				home_url( '/' )
			)
		);

		try {
			My_Account::return_signed_in_reader_to_account();
			$this->fail( 'The signed-in reader was not redirected.' );
		} catch ( Exception $e ) {
			$this->assertSame( add_query_arg( Magic_Link::AUTH_ACTION_RESULT, '1', $account_url ), $e->getMessage() );
		}
	}

	/**
	 * A signed-out reader on the homepage stays there to sign in.
	 */
	public function test_signed_out_reader_on_the_homepage_stays_to_sign_in() {
		$this->throw_on_redirect();
		$this->go_to( add_query_arg( 'redirect', rawurlencode( get_permalink( $this->account_page_id ) ), home_url( '/' ) ) );
		$this->assertSame( get_permalink( $this->account_page_id ), My_Account::get_sign_in_return_url() );

		My_Account::return_signed_in_reader_to_account();
	}

	/**
	 * The homepage a reader is sent to sign in on keeps the story they came from for My Account's exit link.
	 */
	public function test_sign_in_homepage_keeps_the_remembered_story() {
		$this->go_to( add_query_arg( 'redirect', rawurlencode( get_permalink( $this->account_page_id ) ), home_url( '/' ) ) );
		$this->assertSame( 'keep', My_Account::get_exit_link_page_role() );

		$this->go_to( add_query_arg( 'redirect', rawurlencode( 'https://evil.test/' ), home_url( '/' ) ) );
		$this->assertSame( 'forget', My_Account::get_exit_link_page_role() );
	}

	/**
	 * On WooCommerce sites, only Newspack's own My Account sends readers to the modal.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_woocommerce_my_account_v0_keeps_the_signed_out_page() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			eval( 'class WooCommerce {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test-only stub for the WooCommerce branch.
		}
		if ( ! function_exists( 'wc_get_page_permalink' ) ) {
			/**
			 * Stub: WooCommerce page permalink.
			 *
			 * @param string $page Page identifier.
			 * @return string
			 */
			function wc_get_page_permalink( $page = '' ) {
				return 'https://example.test/my-account/';
			}
		}
		require_once NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/class-woocommerce-my-account.php';
		$this->assertTrue( My_Account::woocommerce_owns_shell() );

		$this->assertTrue( My_Account::signs_in_with_modal() );

		add_filter( 'newspack_my_account_version', fn() => '0.0.0' );
		$this->assertFalse( My_Account::signs_in_with_modal() );
	}
}
