<?php
/**
 * Tests for sending signed-out readers from My Account to the sign-in modal.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account;
use Newspack\My_Account_Sign_In_Redirect;
use Newspack\Reader_Activation;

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
	 * Set up a native account page with extra endpoints.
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
		add_filter(
			'newspack_my_account_endpoints',
			fn( $endpoints ) => $endpoints + [
				'group'           => 'Group',
				'lost-password'   => 'Lost password',
				'customer-logout' => 'Sign out',
				'join-team'       => 'Join team',
			]
		);
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	/**
	 * Restore the request method and sign out.
	 */
	public function tear_down() {
		if ( null === $this->request_method ) {
			unset( $_SERVER['REQUEST_METHOD'] );
		} else {
			$_SERVER['REQUEST_METHOD'] = $this->request_method;
		}
		wp_set_current_user( 0 );
		parent::tear_down();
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
	 * Assert that the request keeps the signed-out account page: no redirect URL,
	 * and the hooked handler sends nothing.
	 *
	 * @param string $message Failure message.
	 */
	private function assert_keeps_signed_out_page( $message = '' ) {
		$this->assertSame( '', My_Account_Sign_In_Redirect::get_redirect_url(), $message );
		$this->throw_on_redirect();
		My_Account_Sign_In_Redirect::redirect_reader();
	}

	/**
	 * The handler runs on template_redirect after the token and form handlers at the default priority.
	 */
	public function test_handler_runs_after_the_token_handlers() {
		$this->assertSame( 20, has_action( 'template_redirect', [ My_Account_Sign_In_Redirect::class, 'redirect_reader' ] ) );
	}

	/**
	 * A signed-out reader on an endpoint is redirected, uncached, to the homepage with the modal open.
	 *
	 * Runs in a separate process, where no output has been sent yet, so
	 * nocache_headers() gets as far as sending headers.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_signed_out_reader_is_sent_uncached_to_sign_in_on_the_homepage() {
		$this->visit_account( 'group', '83' );
		$sent_no_cache_headers = false;
		add_filter(
			'nocache_headers',
			function ( $headers ) use ( &$sent_no_cache_headers ) {
				$sent_no_cache_headers = true;
				return $headers;
			}
		);
		$this->throw_on_redirect();

		$location = '';
		try {
			My_Account_Sign_In_Redirect::redirect_reader();
		} catch ( Exception $e ) {
			$location = $e->getMessage();
		}

		$this->assertSame( $this->sign_in_url( get_permalink( $this->account_page_id ) . 'group/83/' ), $location );
		$this->assertTrue( $sent_no_cache_headers );
	}

	/**
	 * The account root returns the reader to the account root.
	 */
	public function test_return_url_for_the_account_root() {
		$this->visit_account();

		$this->assertSame( $this->sign_in_url( get_permalink( $this->account_page_id ) ), My_Account_Sign_In_Redirect::get_redirect_url() );
	}

	/**
	 * A signed-in reader keeps My Account.
	 */
	public function test_signed_in_reader_keeps_my_account() {
		wp_set_current_user( self::factory()->user->create() );
		$this->visit_account( 'group', '83' );

		$this->assert_keeps_signed_out_page();
	}

	/**
	 * Links that act on an account, and every other query string.
	 *
	 * @return array
	 */
	public function query_strings() {
		return [
			'password reset key'  => [
				[
					'key'   => 'abc',
					'login' => 'reader',
				],
			],
			'reset password'      => [ [ 'reset-password' => 'nonce' ] ],
			'magic link request'  => [ [ 'magic-link' => 'nonce' ] ],
			'account deletion'    => [
				[
					'delete-account-form' => 'nonce',
					'token'               => 'abc',
				],
			],
			'account deleted'     => [ [ 'account-deleted' => '1' ] ],
			'verify email change' => [ [ 'verify-email-change' => 'secret' ] ],
			'cancel email change' => [ [ 'cancel-email-change' => 'secret' ] ],
			'message'             => [
				[
					'message'  => 'Done',
					'is_error' => '0',
				],
			],
			'magic link result'   => [ [ 'np_auth_link_result' => '0' ] ],
			'OAuth or invite'     => [ [ 'redirect' => 'https://example.test/oauth/authorize' ] ],
			'campaign tracking'   => [ [ 'utm_source' => 'newsletter' ] ],
		];
	}

	/**
	 * Any query string keeps the signed-out page.
	 *
	 * @dataProvider query_strings
	 *
	 * @param array $query Query arguments.
	 */
	public function test_any_query_string_keeps_the_signed_out_page( $query ) {
		$this->visit_account( '', '', $query );

		$this->assert_keeps_signed_out_page();
	}

	/**
	 * Endpoints that work signed out.
	 *
	 * @return array
	 */
	public function signed_out_endpoints() {
		return [
			'lost password'                => [ 'lost-password' ],
			'sign out'                     => [ 'customer-logout' ],
			'WooCommerce Teams invitation' => [ 'join-team' ],
		];
	}

	/**
	 * Endpoints that work signed out keep the signed-out page.
	 *
	 * @dataProvider signed_out_endpoints
	 *
	 * @param string $endpoint Endpoint slug.
	 */
	public function test_signed_out_endpoints_keep_the_signed_out_page( $endpoint ) {
		$this->visit_account( $endpoint, '' );

		$this->assert_keeps_signed_out_page();
	}

	/**
	 * Form submissions, such as the sign-in form posting to the account page, are never redirected.
	 */
	public function test_post_requests_keep_the_signed_out_page() {
		$this->visit_account();
		$_SERVER['REQUEST_METHOD'] = 'POST';

		$this->assert_keeps_signed_out_page();
	}

	/**
	 * Pages other than My Account are not redirected.
	 */
	public function test_other_pages_are_not_redirected() {
		$this->go_to( get_permalink( self::factory()->post->create( [ 'post_type' => 'page' ] ) ) );

		$this->assert_keeps_signed_out_page();
	}

	/**
	 * Filters that leave the site without the sign-in modal.
	 *
	 * @return array
	 */
	public function sites_without_the_modal() {
		return [
			'modal off'                    => [ 'newspack_reader_activation_should_render_auth' ],
			'Audience Management disabled' => [ 'newspack_reader_activation_enabled' ],
		];
	}

	/**
	 * Without the modal, the signed-out page stays.
	 *
	 * @dataProvider sites_without_the_modal
	 *
	 * @param string $filter Filter that turns the modal off.
	 */
	public function test_sites_without_the_modal_keep_the_signed_out_page( $filter ) {
		$this->visit_account();
		add_filter( $filter, '__return_false' );

		$this->assert_keeps_signed_out_page();
	}

	/**
	 * Sites can keep the signed-out page, or send readers to another page on the site, but not off it.
	 */
	public function test_filter_can_change_the_sign_in_page_within_the_site() {
		$this->visit_account();
		$sign_in_page = home_url( '/sign-in/?redirect=' . rawurlencode( get_permalink( $this->account_page_id ) ) );

		add_filter( 'newspack_my_account_sign_in_redirect_url', fn() => $sign_in_page );
		$this->assertSame( $sign_in_page, My_Account_Sign_In_Redirect::get_redirect_url() );

		add_filter( 'newspack_my_account_sign_in_redirect_url', fn() => 'https://elsewhere.example.test/sign-in/', 11 );
		$this->assert_keeps_signed_out_page( 'off-site' );

		add_filter( 'newspack_my_account_sign_in_redirect_url', '__return_empty_string', 12 );
		$this->assert_keeps_signed_out_page( 'opted out' );
	}

	/**
	 * When My Account is the front page, it keeps the signed-out page.
	 */
	public function test_account_page_on_the_front_page_keeps_the_signed_out_page() {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->account_page_id );
		$this->go_to( home_url( '/' ) );
		$this->assertTrue( My_Account::is_account_page() );

		$this->assert_keeps_signed_out_page();
	}

	/**
	 * URLs that are not an account URL on this site. `{origin}`, `{host}`,
	 * `{scheme}` and `{account}` stand for the site's and the account page's.
	 *
	 * @return array
	 */
	public function rejected_return_urls() {
		return [
			'empty'               => [ '' ],
			'relative'            => [ '/my-account/' ],
			'another site'        => [ 'https://evil.example.test/my-account/' ],
			'protocol-relative'   => [ '//evil.example.test/my-account/' ],
			'another scheme'      => [ 'ftp://{host}/my-account/' ],
			'another port'        => [ '{origin}:8443/my-account/' ],
			'script'              => [ 'javascript:alert(1)//{host}/my-account/' ],
			'credentials'         => [ '{scheme}://user:pass@{host}/my-account/' ],
			'query string'        => [ '{account}?delete-account-form=nonce' ],
			'fragment'            => [ '{account}#section' ],
			'steps out'           => [ '{account}../wp-admin/' ],
			'encoded steps out'   => [ '{account}%2e%2e/wp-admin/' ],
			'path that starts so' => [ '{origin}/my-account-2/' ],
			'homepage'            => [ '{origin}/' ],
			'admin'               => [ '{origin}/wp-admin/' ],
		];
	}

	/**
	 * Only this site's account page and its endpoints are accepted as the page to return to.
	 *
	 * @dataProvider rejected_return_urls
	 *
	 * @param string $url URL template.
	 */
	public function test_rejected_return_urls( $url ) {
		$account_url = get_permalink( $this->account_page_id );
		$parts       = wp_parse_url( $account_url );
		$url         = strtr(
			$url,
			[
				'{origin}'  => $parts['scheme'] . '://' . $parts['host'],
				'{host}'    => $parts['host'],
				'{scheme}'  => $parts['scheme'],
				'{account}' => $account_url,
			]
		);

		$this->assertFalse( My_Account_Sign_In_Redirect::is_account_url( $url ), $url );
	}

	/**
	 * The account page and its endpoints are accepted.
	 */
	public function test_account_urls_are_accepted() {
		$account_url = get_permalink( $this->account_page_id );

		$this->assertTrue( My_Account_Sign_In_Redirect::is_account_url( $account_url ) );
		$this->assertTrue( My_Account_Sign_In_Redirect::is_account_url( $account_url . 'group/83/' ) );
		$this->assertTrue( My_Account_Sign_In_Redirect::is_account_url( untrailingslashit( $account_url ) ) );
	}

	/**
	 * A return URL may carry query arguments the filter allows, and only with numeric
	 * values; any other argument or value is still turned away.
	 */
	public function test_allowed_query_arguments_are_accepted() {
		$account_url = get_permalink( $this->account_page_id ) . 'subscriptions/';
		$allow       = fn( $args ) => array_merge( $args, [ 'thing_id', 'thing_start' ] );

		$this->assertFalse( My_Account_Sign_In_Redirect::is_account_url( $account_url . '?thing_id=12' ), 'An argument nobody allowed is turned away.' );

		add_filter( 'newspack_my_account_sign_in_return_query_args', $allow );
		$this->assertTrue( My_Account_Sign_In_Redirect::is_account_url( $account_url . '?thing_id=12&thing_start=12' ) );
		foreach ( [
			'?thing_id=12&other=1',
			'?thing_id=abc',
			'?thing_id=12abc',
			'?thing_id[]=12',
			'?thing_id=',
			'?thing_id=12#section',
			'?',
		] as $query ) {
			$this->assertFalse( My_Account_Sign_In_Redirect::is_account_url( $account_url . $query ), $query );
		}
		remove_filter( 'newspack_my_account_sign_in_return_query_args', $allow );
	}

	/**
	 * A gift's return URL is allowed, so signing in on the homepage brings its recipient
	 * back to the gift with its "Start gift" confirmation open.
	 */
	public function test_gift_return_url_is_accepted() {
		$this->assertTrue( My_Account_Sign_In_Redirect::is_account_url( get_permalink( $this->account_page_id ) . 'subscriptions/?newspack_gift_id=12&newspack_gift_start=12' ) );
	}

	/**
	 * An account page on the homepage has no account URL to return to.
	 */
	public function test_account_page_on_the_homepage_has_no_account_url() {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->account_page_id );

		$this->assertFalse( My_Account_Sign_In_Redirect::is_account_url( home_url( '/' ) ) );
	}

	/**
	 * The page a reader signs in on reads the return URL only when it is an account URL.
	 */
	public function test_sign_in_return_url() {
		$account_url = get_permalink( $this->account_page_id ) . 'group/83/';

		$this->go_to( add_query_arg( 'redirect', rawurlencode( $account_url ), home_url( '/' ) ) );
		$this->assertSame( $account_url, My_Account_Sign_In_Redirect::get_sign_in_return_url() );

		$this->go_to( add_query_arg( 'redirect', rawurlencode( 'https://evil.example.test/my-account/' ), home_url( '/' ) ) );
		$this->assertSame( '', My_Account_Sign_In_Redirect::get_sign_in_return_url() );
	}

	/**
	 * Text written into the link is never shown in the auth form.
	 */
	public function test_crafted_message_in_url_is_not_shown_in_the_auth_form() {
		$this->go_to(
			add_query_arg(
				[
					'reader_authenticated' => '1',
					'message'              => 'Your account is locked. Call 555-0100.',
				],
				home_url( '/' )
			)
		);
		ob_start();
		Reader_Activation::render_auth_form( false );
		$html = ob_get_clean();
		$this->assertNotSame( '', $html );
		$this->assertStringNotContainsString( 'Call 555-0100', $html );
	}

	/**
	 * Render the auth form and return its Continue link.
	 *
	 * @return string The auth-callback href.
	 */
	private function get_continue_link() {
		ob_start();
		Reader_Activation::render_auth_form( false );
		$auth_form_html = ob_get_clean();
		$this->assertSame( 1, preg_match( '/<a href="([^"]*)" class="auth-callback/', $auth_form_html, $matches ) );
		return html_entity_decode( $matches[1] );
	}

	/**
	 * On the homepage, the Continue link goes to the requested account page, and nowhere else.
	 */
	public function test_continue_link_on_the_homepage_goes_only_to_the_account_page() {
		$account_url = get_permalink( $this->account_page_id ) . 'group/83/';

		$this->go_to( add_query_arg( 'redirect', rawurlencode( $account_url ), home_url( '/' ) ) );
		$this->assertSame( $account_url, $this->get_continue_link() );

		$this->go_to( add_query_arg( 'redirect', rawurlencode( 'https://evil.example.test/' ), home_url( '/' ) ) );
		$this->assertSame( '#', $this->get_continue_link() );
	}

	/**
	 * On My Account, the Continue link still follows a redirect off the site, as OAuth sign-in needs.
	 */
	public function test_continue_link_on_my_account_still_follows_oauth() {
		$this->visit_account( '', '', [ 'redirect' => rawurlencode( 'https://oauth.example.test/authorize' ) ] );

		$this->assertSame( 'https://oauth.example.test/authorize', $this->get_continue_link() );
	}

	/**
	 * The page a reader signs in on stays out of search results; the plain homepage doesn't.
	 */
	public function test_sign_in_page_is_not_indexed() {
		$this->go_to( add_query_arg( 'redirect', rawurlencode( get_permalink( $this->account_page_id ) ), home_url( '/' ) ) );
		$this->assertStringContainsString( 'noindex', get_echo( 'wp_robots' ) );

		$this->go_to( home_url( '/' ) );
		$this->assertStringNotContainsString( 'noindex', get_echo( 'wp_robots' ) );
	}

	/**
	 * The page a reader signs in on keeps the story they came from for My Account's exit link.
	 */
	public function test_sign_in_page_keeps_the_remembered_story() {
		$this->go_to( add_query_arg( 'redirect', rawurlencode( get_permalink( $this->account_page_id ) ), home_url( '/' ) ) );
		$this->assertSame( 'keep', My_Account::get_exit_link_page_role() );

		$this->go_to( add_query_arg( 'redirect', rawurlencode( 'https://evil.example.test/' ), home_url( '/' ) ) );
		$this->assertSame( 'forget', My_Account::get_exit_link_page_role() );
	}

	/**
	 * Stub WooCommerce owning My Account at https://example.com/myaccount/, with
	 * its account page set to a real page and the current endpoint read from a global.
	 *
	 * @return int The WooCommerce account page ID.
	 */
	private function stub_woocommerce() {
		update_option( 'home', 'https://example.com' );
		update_option( 'siteurl', 'https://example.com' );
		$page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		update_option( 'woocommerce_myaccount_page_id', $page_id );
		eval( // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test-only stand-ins for WooCommerce, isolated to a separate process.
			'class WooCommerce {}
			function WC() {
				return (object) [
					"query" => new class() {
						public function get_current_endpoint() {
							return $GLOBALS["newspack_test_wc_endpoint"] ?? "";
						}
					},
				];
			}
			function wc_get_page_id( $page ) {
				return (int) get_option( "woocommerce_" . $page . "_page_id" );
			}
			function wc_get_page_permalink( $page ) {
				return "https://example.com/myaccount/";
			}
			function wc_get_account_endpoint_url( $endpoint ) {
				return "https://example.com/myaccount/";
			}
			function wc_get_endpoint_url( $endpoint, $value, $permalink ) {
				return $permalink . $endpoint . "/" . ( $value ? $value . "/" : "" );
			}
			function is_account_page() {
				return true;
			}'
		);
		require_once NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/class-woocommerce-my-account.php';
		$this->assertTrue( My_Account::woocommerce_owns_shell() );
		return $page_id;
	}

	/**
	 * On WooCommerce, an endpoint with a value returns the reader to it, and lost-password keeps its page.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_woocommerce_account_page() {
		$page_id = $this->stub_woocommerce();
		$this->go_to( get_permalink( $page_id ) );

		$GLOBALS['newspack_test_wc_endpoint'] = 'view-subscription';
		set_query_var( 'view-subscription', '123' );
		$this->assertSame(
			'https://example.com/?redirect=' . rawurlencode( 'https://example.com/myaccount/view-subscription/123/' ) . '#signin_modal',
			My_Account_Sign_In_Redirect::get_redirect_url()
		);

		$GLOBALS['newspack_test_wc_endpoint'] = 'lost-password';
		$this->assert_keeps_signed_out_page();
	}

	/**
	 * On WooCommerce, other pages that carry the account shortcode and WooCommerce's own My Account keep the signed-out page.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_woocommerce_shortcode_pages_and_core_my_account_keep_the_signed_out_page() {
		$page_id = $this->stub_woocommerce();

		$this->go_to( get_permalink( self::factory()->post->create( [ 'post_type' => 'page' ] ) ) );
		$this->assert_keeps_signed_out_page( 'page with the account shortcode' );

		$this->go_to( get_permalink( $page_id ) );
		$this->assertNotSame( '', My_Account_Sign_In_Redirect::get_redirect_url() );
		add_filter( 'newspack_my_account_version', fn() => '0.0.0' );
		$this->assert_keeps_signed_out_page( 'WooCommerce My Account' );
	}

	/**
	 * The homepage URL that opens the modal on its verification step and returns the reader to the given URL.
	 *
	 * @param string $return_url Account URL to return to.
	 * @return string
	 */
	private function verify_url( $return_url ) {
		return home_url( '/' ) . '?redirect=' . rawurlencode( $return_url ) . '#verify_modal';
	}

	/**
	 * Sign in a reader whose email is not verified.
	 *
	 * @return int User ID.
	 */
	private function sign_in_unverified_reader() {
		$user_id = self::factory()->user->create();
		update_user_meta( $user_id, Reader_Activation::READER, true );
		update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, false );
		wp_set_current_user( $user_id );
		return $user_id;
	}

	/**
	 * Assert that the request keeps My Account as it is for the signed-in reader: no redirect URL, and nothing sent.
	 *
	 * @param string $message Failure message.
	 */
	private function assert_keeps_verify_screen( $message = '' ) {
		$this->assert_keeps_signed_out_page( $message );
	}

	/**
	 * A signed-in reader who has not verified their email is redirected, uncached, to the homepage with the modal on its verification step.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_unverified_reader_is_sent_uncached_to_verify_on_the_homepage() {
		$this->sign_in_unverified_reader();
		$this->visit_account( 'group', '83' );
		$this->throw_on_redirect();
		$sent_no_cache_headers = false;
		add_filter(
			'nocache_headers',
			function ( $headers ) use ( &$sent_no_cache_headers ) {
				$sent_no_cache_headers = true;
				return $headers;
			}
		);

		$location = '';
		try {
			My_Account_Sign_In_Redirect::redirect_reader();
		} catch ( Exception $e ) {
			$location = $e->getMessage();
		}

		$this->assertSame( $this->verify_url( get_permalink( $this->account_page_id ) . 'group/83/' ), $location );
		$this->assertTrue( $sent_no_cache_headers );
	}

	/**
	 * The account root returns the reader to the account root.
	 */
	public function test_unverified_reader_returns_to_the_account_root() {
		$this->sign_in_unverified_reader();
		$this->visit_account();

		$this->assertSame( $this->verify_url( get_permalink( $this->account_page_id ) ), My_Account_Sign_In_Redirect::get_redirect_url() );
	}

	/**
	 * A verified reader, and a signed-in user who is not a reader, keep My Account.
	 */
	public function test_verified_readers_and_other_users_keep_my_account() {
		$user_id = $this->sign_in_unverified_reader();
		update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, true );
		$this->visit_account();
		$this->assert_keeps_verify_screen( 'verified reader' );

		$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin_id );
		$this->assert_keeps_verify_screen( 'not a reader' );
	}

	/**
	 * An unverified reader who reaches My Account with a query string, such as the result of asking for a link, keeps the verification prompt.
	 *
	 * @dataProvider query_strings
	 *
	 * @param array $query Query arguments.
	 */
	public function test_any_query_string_keeps_the_verify_screen( $query ) {
		$this->sign_in_unverified_reader();
		$this->visit_account( '', '', $query );

		$this->assert_keeps_verify_screen();
	}

	/**
	 * Endpoints that must stay reachable keep the account page for an unverified reader.
	 *
	 * @dataProvider signed_out_endpoints
	 *
	 * @param string $endpoint Endpoint slug.
	 */
	public function test_signed_out_endpoints_keep_the_verify_screen( $endpoint ) {
		$this->sign_in_unverified_reader();
		$this->visit_account( $endpoint, '' );

		$this->assert_keeps_verify_screen();
	}

	/**
	 * Form submissions and other pages are not redirected for an unverified reader.
	 */
	public function test_posts_and_other_pages_keep_the_verify_screen() {
		$this->sign_in_unverified_reader();
		$this->visit_account();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->assert_keeps_verify_screen( 'POST' );

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->go_to( get_permalink( self::factory()->post->create( [ 'post_type' => 'page' ] ) ) );
		$this->assert_keeps_verify_screen( 'other page' );
	}

	/**
	 * Without the modal, or when My Account is the front page, the verification prompt stays.
	 *
	 * @dataProvider sites_without_the_modal
	 *
	 * @param string $filter Filter that turns the modal off.
	 */
	public function test_sites_without_the_modal_keep_the_verify_screen( $filter ) {
		$this->sign_in_unverified_reader();
		$this->visit_account();
		add_filter( $filter, '__return_false' );

		$this->assert_keeps_verify_screen();
	}

	/**
	 * When My Account is the front page, the verification prompt stays, so the redirect cannot loop.
	 */
	public function test_account_page_on_the_front_page_keeps_the_verify_screen() {
		$this->sign_in_unverified_reader();
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->account_page_id );
		$this->go_to( home_url( '/' ) );

		$this->assert_keeps_verify_screen();
	}

	/**
	 * A site that lets unverified readers into My Account has nothing to redirect.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_sites_that_allow_access_without_verification_keep_my_account() {
		define( 'NEWSPACK_ALLOW_MY_ACCOUNT_ACCESS_WITHOUT_VERIFICATION', true );
		$this->sign_in_unverified_reader();
		$this->visit_account();

		$this->assert_keeps_verify_screen();
	}

	/**
	 * The filter sees whether the reader has to verify, and can send them elsewhere on the site or keep the prompt.
	 */
	public function test_filter_receives_whether_the_reader_must_verify() {
		$args = [];
		add_filter(
			'newspack_my_account_sign_in_redirect_url',
			function ( $url, $return_url, $must_verify ) use ( &$args ) {
				$args[] = $must_verify;
				return $url;
			},
			10,
			3
		);
		$this->visit_account();
		My_Account_Sign_In_Redirect::get_redirect_url();
		$this->sign_in_unverified_reader();
		My_Account_Sign_In_Redirect::get_redirect_url();
		$this->assertSame( [ false, true ], $args );

		add_filter( 'newspack_my_account_sign_in_redirect_url', '__return_empty_string', 11 );
		$this->assert_keeps_verify_screen();
	}

	/**
	 * The page script gets the page to return to, and a nonce to send a code, only for an unverified reader on the redirect target.
	 */
	public function test_script_data_carries_the_return_url_and_nonce_for_an_unverified_reader() {
		$account_url = get_permalink( $this->account_page_id );
		$config      = function () {
			wp_dequeue_script( Reader_Activation::SCRIPT_HANDLE );
			wp_deregister_script( Reader_Activation::SCRIPT_HANDLE );
			Reader_Activation::enqueue_scripts();
			$data = (string) wp_scripts()->get_data( Reader_Activation::SCRIPT_HANDLE, 'data' );
			preg_match( '/=\s*(\{.*\});/s', $data, $matches );
			return json_decode( $matches[1] ?? '{}', true );
		};

		$this->go_to( add_query_arg( 'redirect', rawurlencode( $account_url ), home_url( '/' ) ) );
		$this->sign_in_unverified_reader();
		$data = $config();
		$this->assertSame( $account_url, $data['account_return_url'] );
		$this->assertNotEmpty( $data['account_verification_nonce'] );

		$this->go_to( home_url( '/' ) );
		$data = $config();
		$this->assertArrayNotHasKey( 'account_return_url', $data );
		$this->assertArrayNotHasKey( 'account_verification_nonce', $data );

		$this->go_to( add_query_arg( 'redirect', rawurlencode( 'https://evil.example.test/' ), home_url( '/' ) ) );
		$data = $config();
		$this->assertArrayNotHasKey( 'account_return_url', $data );

		$user_id = get_current_user_id();
		update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, true );
		$this->go_to( add_query_arg( 'redirect', rawurlencode( $account_url ), home_url( '/' ) ) );
		$data = $config();
		$this->assertSame( $account_url, $data['account_return_url'] );
		$this->assertArrayNotHasKey( 'account_verification_nonce', $data );
	}

	/**
	 * Ask the verification endpoint to send a code, and return the URL the emailed link returns to.
	 *
	 * @param array $post Extra POST fields.
	 * @return string|null The redirect URL given to the email, or null when no email was sent.
	 */
	private function request_verification_code( $post = [] ) {
		$redirect = null;
		\Newspack\Magic_Link::clear_user_tokens( wp_get_current_user() );
		add_filter(
			'newspack_magic_link_email_config',
			function ( $config, $type, $user, $redirect_to ) use ( &$redirect ) {
				$redirect = $redirect_to;
				return $config;
			},
			10,
			4
		);
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			function () {
				return function () {
					throw new Exception( 'done' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				};
			}
		);
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$_POST                  = array_merge( [ 'nonce' => wp_create_nonce( 'newspack_reader_registration_verification' ) ], $post );
		$_REQUEST               = $_POST;
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		ob_start();
		try {
			\Newspack\Blocks\ReaderRegistration\process_verification_request();
		} catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
		}
		ob_end_clean();
		return $redirect;
	}

	/**
	 * The emailed verification link returns to the account page the reader asked for, and only to an account page.
	 */
	public function test_emailed_verification_link_returns_to_the_requested_account_page() {
		$this->sign_in_unverified_reader();
		$account_url = get_permalink( $this->account_page_id ) . 'group/83/';

		$this->assertSame( $account_url, $this->request_verification_code( [ 'redirect' => $account_url ] ) );
		$this->assertSame( '', $this->request_verification_code( [ 'redirect' => 'https://evil.example.test/my-account/' ] ) );
		$this->assertSame( '', $this->request_verification_code( [ 'redirect' => $account_url . '?delete-account-form=nonce' ] ) );
		$this->assertSame( '', $this->request_verification_code() );
	}

	/**
	 * A reader who has to verify and whose browser has no JavaScript gets a link to the account page's own verification prompt.
	 */
	public function test_noscript_link_leads_to_the_verify_prompt_only_for_an_unverified_reader_on_the_redirect_target() {
		$account_url = get_permalink( $this->account_page_id ) . 'group/83/';
		$this->go_to( add_query_arg( 'redirect', rawurlencode( $account_url ), home_url( '/' ) ) );

		$this->assertSame( '', get_echo( [ My_Account_Sign_In_Redirect::class, 'render_noscript_link' ] ), 'signed out' );

		$user_id = $this->sign_in_unverified_reader();
		$html    = get_echo( [ My_Account_Sign_In_Redirect::class, 'render_noscript_link' ] );
		$this->assertStringContainsString( '<noscript>', $html );
		$this->assertStringContainsString( esc_url( add_query_arg( 'verify', 'manual', $account_url ) ), $html );

		$this->go_to( home_url( '/' ) );
		$this->assertSame( '', get_echo( [ My_Account_Sign_In_Redirect::class, 'render_noscript_link' ] ), 'no return URL' );

		$this->go_to( add_query_arg( 'redirect', rawurlencode( $account_url ), home_url( '/' ) ) );
		update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, true );
		$this->assertSame( '', get_echo( [ My_Account_Sign_In_Redirect::class, 'render_noscript_link' ] ), 'verified' );
	}

	/**
	 * An unverified reader gets one card, with a single button to the verify modal, and a verified reader gets none.
	 */
	public function test_verify_card_is_printed_only_for_an_unverified_reader() {
		$this->go_to( home_url( '/' ) );
		$this->assertSame( '', get_echo( [ My_Account_Sign_In_Redirect::class, 'print_verify_card' ] ), 'signed out' );

		$user_id = $this->sign_in_unverified_reader();
		$html    = get_echo( [ My_Account_Sign_In_Redirect::class, 'print_verify_card' ] );
		$this->assertStringContainsString( 'newspack-ui__box', $html );
		$this->assertStringContainsString( 'Verify your email', $html );
		$this->assertStringContainsString( esc_url( $this->verify_url( get_permalink( $this->account_page_id ) ) ), $html );
		$this->assertSame( 1, substr_count( $html, '<a ' ), 'one action' );
		$this->assertStringNotContainsStringIgnoringCase( 'password', $html );

		update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, true );
		$this->assertSame( '', get_echo( [ My_Account_Sign_In_Redirect::class, 'print_verify_card' ] ), 'verified' );
	}

	/**
	 * Print the card or the account page's verification template and return the markup.
	 *
	 * @param bool $template Whether to include verify.php instead of printing the card.
	 * @return string
	 */
	private function render_verify_card( $template = false ) {
		$file = NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/verify.php';
		return get_echo(
			function () use ( $template, $file ) {
				if ( $template ) {
					include $file;
					return;
				}
				My_Account_Sign_In_Redirect::print_verify_card();
			}
		);
	}

	/**
	 * Assert the card's action emails a link, with no modal link and no password.
	 *
	 * @param string $html Card markup.
	 */
	private function assert_card_sends_a_link( $html ) {
		$this->assertStringContainsString( 'newspack-ui__box', $html );
		$this->assertStringContainsString( 'Send me a link', $html );
		$this->assertStringContainsString( \Newspack\WooCommerce_My_Account::SEND_MAGIC_LINK_PARAM . '=', $html );
		$this->assertStringNotContainsString( 'verify_modal', $html );
		$this->assertSame( 1, substr_count( $html, '<a ' ), 'one action' );
		$this->assertStringNotContainsStringIgnoringCase( 'password', $html );
	}

	/**
	 * Without the sign-in modal, the card emails a link instead.
	 */
	public function test_verify_card_sends_a_link_without_the_modal() {
		$this->sign_in_unverified_reader();
		add_filter( 'newspack_reader_activation_should_render_auth', '__return_false' );

		$this->assertFalse( My_Account_Sign_In_Redirect::verifies_with_modal() );
		$this->assertSame( '', My_Account_Sign_In_Redirect::get_verify_url() );
		$this->assert_card_sends_a_link( $this->render_verify_card() );
	}

	/**
	 * The fallback request the modal sends readers to when it fails keeps the card but emails a link, so the reader doesn't loop back to the modal.
	 */
	public function test_verify_card_sends_a_link_on_the_manual_verify_request() {
		$this->sign_in_unverified_reader();
		$this->visit_account();
		$_GET['verify'] = 'manual';

		$this->assertFalse( My_Account_Sign_In_Redirect::verifies_with_modal() );
		$this->assert_card_sends_a_link( $this->render_verify_card( true ) );
		unset( $_GET['verify'] );
	}

	/**
	 * The My Account page prints the same card, linking to the modal when it can verify.
	 */
	public function test_account_page_prints_the_card_in_every_case() {
		$this->sign_in_unverified_reader();
		$this->visit_account();

		$html = $this->render_verify_card( true );
		$this->assertStringContainsString( 'newspack-ui__box', $html );
		$this->assertStringContainsString( 'verify_modal', $html );
		$this->assertStringNotContainsString( 'newspack-verify-account-message', $html );

		add_filter( 'newspack_reader_activation_should_render_auth', '__return_false' );
		$html = $this->render_verify_card( true );
		$this->assert_card_sends_a_link( $html );
		$this->assertStringNotContainsString( 'newspack-verify-account-message', $html );
	}

	/**
	 * A link that needs the reader signed in sends them to the homepage modal, returning
	 * to the account URL, with its own arguments for the page they sign in on.
	 */
	public function test_sign_in_url_opens_the_modal_with_extra_arguments() {
		$return_url = get_permalink( $this->account_page_id ) . 'edit-account/';

		$url = My_Account_Sign_In_Redirect::get_sign_in_url( $return_url, [ 'example-flag' => 1 ] );

		$this->assertStringStartsWith( home_url( '/' ) . '?', $url );
		$this->assertStringContainsString( 'redirect=' . rawurlencode( $return_url ), $url );
		$this->assertStringContainsString( 'example-flag=1', $url );
		$this->assertStringEndsWith( '#signin_modal', $url );
	}

	/**
	 * The sign-in URL follows the same filter as the My Account redirect: a page on the
	 * site replaces the modal, and an empty or off-site one leaves the account URL.
	 */
	public function test_sign_in_url_follows_the_redirect_filter() {
		$return_url   = get_permalink( $this->account_page_id );
		$sign_in_page = home_url( '/sign-in/?redirect=' . rawurlencode( $return_url ) . '#signin_modal' );

		add_filter( 'newspack_my_account_sign_in_redirect_url', fn() => $sign_in_page );
		$url = My_Account_Sign_In_Redirect::get_sign_in_url( $return_url, [ 'example-flag' => 1 ] );
		$this->assertStringStartsWith( home_url( '/sign-in/?' ), $url );
		$this->assertStringContainsString( 'example-flag=1', $url );
		$this->assertStringEndsWith( '#signin_modal', $url );

		add_filter( 'newspack_my_account_sign_in_redirect_url', fn() => 'https://elsewhere.example.test/sign-in/', 11 );
		$this->assertSame( add_query_arg( 'example-flag', 1, $return_url ), My_Account_Sign_In_Redirect::get_sign_in_url( $return_url, [ 'example-flag' => 1 ] ), 'off-site' );

		add_filter( 'newspack_my_account_sign_in_redirect_url', '__return_empty_string', 12 );
		$this->assertSame( add_query_arg( 'example-flag', 1, $return_url ), My_Account_Sign_In_Redirect::get_sign_in_url( $return_url, [ 'example-flag' => 1 ] ), 'opted out' );
	}

	/**
	 * A URL that isn't My Account gets no modal: the reader goes to it as it is.
	 */
	public function test_sign_in_url_for_a_non_account_url_keeps_the_url() {
		$url = home_url( '/story/' );

		$this->assertSame( add_query_arg( 'example-flag', 1, $url ), My_Account_Sign_In_Redirect::get_sign_in_url( $url, [ 'example-flag' => 1 ] ) );
	}
}
