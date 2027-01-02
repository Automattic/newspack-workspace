<?php
/**
 * Tests for the URL the sign-in page returns the reader to.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account;
use Newspack\My_Account_Sign_In_Redirect;
use Newspack\Sign_In_Page;

/**
 * The sign-in page returns the reader to any page on the site, never off it.
 *
 * @group Sign_In_Page
 */
class Newspack_Test_Sign_In_Page_Return_Url extends WP_UnitTestCase {
	/**
	 * The native account page.
	 *
	 * @var int
	 */
	private $account_page_id;

	/**
	 * Set up a native account page with an extra endpoint.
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
		add_filter( 'newspack_my_account_endpoints', fn( $endpoints ) => $endpoints + [ 'group' => 'Group' ] );
	}

	/**
	 * The return URL for a query carrying the given redirect value.
	 *
	 * @param mixed $url Redirect value.
	 * @return string
	 */
	private function return_url( $url ) {
		return Sign_In_Page::get_return_url_from_query( [ 'redirect' => $url ] );
	}

	/**
	 * Pages on the site are returned as given.
	 */
	public function test_accepts_same_site_urls() {
		foreach ( [ home_url( '/2026/12/story/' ), home_url( '/?s=x' ), home_url( '/' ) ] as $url ) {
			$this->assertSame( $url, $this->return_url( $url ), $url );
		}
	}

	/**
	 * An account URL keeps a query string only when its arguments are allowed and numeric.
	 */
	public function test_account_url_keeps_only_allowed_arguments() {
		$url = home_url( '/my-account/?newspack_test_id=12' );
		$this->assertSame( '', $this->return_url( $url ) );

		$allow = fn( $args ) => array_merge( $args, [ 'newspack_test_id' ] );
		add_filter( 'newspack_my_account_sign_in_return_query_args', $allow );
		$this->assertSame( $url, $this->return_url( $url ) );
		$this->assertSame( '', $this->return_url( home_url( '/my-account/?newspack_test_id=12&key=abc' ) ) );
		remove_filter( 'newspack_my_account_sign_in_return_query_args', $allow );
	}

	/**
	 * A host in any case is accepted, and comes back in lower case.
	 */
	public function test_accepts_a_mixed_case_host() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$url  = str_replace( $host, strtoupper( $host ), home_url( '/story/' ) );
		$this->assertSame( home_url( '/story/' ), $this->return_url( $url ) );
	}

	/**
	 * A same-site URL on the other scheme comes back on the site's scheme.
	 */
	public function test_normalizes_the_scheme_to_the_site() {
		update_option( 'home', 'https://' . wp_parse_url( home_url(), PHP_URL_HOST ) );
		$this->assertSame( home_url( '/story/' ), $this->return_url( set_url_scheme( home_url( '/story/' ), 'http' ) ) );
		$this->assertStringStartsWith( 'https://', home_url( '/story/' ) );
	}

	/**
	 * Return URLs that lead off the site, or are not URLs at all.
	 *
	 * @return array
	 */
	public function rejected_return_urls() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		return [
			'empty'                => [ '' ],
			'other site'           => [ 'https://evil.example.test/' ],
			'protocol-relative'    => [ '//evil.example.test/' ],
			'backslash'            => [ '/\\evil.example.test' ],
			'subdomain of another' => [ 'https://' . $host . '.evil.example.test/' ],
			'javascript'           => [ 'javascript:alert(1)' ],
			'credentials'          => [ str_replace( '://', '://user:pass@', home_url( '/' ) ) ],
			'array'                => [ [ home_url( '/' ) ] ],
			'relative'             => [ '/story/' ],
			'explicit port'        => [ 'https://' . $host . ':8443/' ],
			'account via dot-dot'  => [ home_url( '/x/../my-account/?redirect=' . rawurlencode( home_url( '/story/' ) ) ) ],
			'account via dot'      => [ home_url( '/./my-account/?redirect=' . rawurlencode( home_url( '/story/' ) ) ) ],
			'account via %2e'      => [ home_url( '/%2e/my-account/?redirect=' . rawurlencode( home_url( '/story/' ) ) ) ],
		];
	}

	/**
	 * Return URLs off the site are dropped.
	 *
	 * @dataProvider rejected_return_urls
	 *
	 * @param mixed $url Redirect value.
	 */
	public function test_rejected_return_urls( $url ) {
		$this->assertSame( '', $this->return_url( $url ) );
	}

	/**
	 * On an https site, the account page reached over http is still the sign-in page.
	 */
	public function test_rejects_the_sign_in_page_over_http_on_an_https_site() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		update_option( 'home', 'https://' . $host );
		$this->assertSame( '', $this->return_url( 'http://' . $host . '/my-account/?redirect=' . rawurlencode( home_url( '/story/' ) ) ) );
	}

	/**
	 * The sign-in page never returns the reader to itself with a return URL of its own.
	 */
	public function test_rejects_the_sign_in_page_itself() {
		$account_url = My_Account::get_endpoint_url();
		$this->assertSame( '', $this->return_url( add_query_arg( 'redirect', rawurlencode( home_url( '/story/' ) ), $account_url ) ) );
		$this->assertSame( '', $this->return_url( add_query_arg( 'foo', 'bar', $account_url ) ) );
		$this->assertSame( $account_url, $this->return_url( $account_url ) );
		$group_url = My_Account::get_endpoint_url( 'group', '83' );
		$this->assertSame( $group_url, $this->return_url( $group_url ) );
	}

	/**
	 * Only valid return URLs are added to the sign-in page URL.
	 */
	public function test_get_url_adds_only_valid_returns() {
		$account_url = My_Account::get_endpoint_url();
		$this->assertSame(
			add_query_arg( 'redirect', rawurlencode( home_url( '/story/' ) ), $account_url ),
			Sign_In_Page::get_url( home_url( '/story/' ) )
		);
		$this->assertSame( $account_url, Sign_In_Page::get_url( 'https://evil.example.test/' ) );
		$this->assertSame( $account_url, Sign_In_Page::get_url() );
	}

	/**
	 * The current URL is the page being viewed, except on the account page and outside page views.
	 */
	public function test_current_url_is_empty_on_the_account_page_and_in_rest() {
		$this->go_to( My_Account::get_endpoint_url() );
		$this->assertSame( '', Sign_In_Page::get_current_url() );

		$this->go_to( add_query_arg( 'redirect', rawurlencode( home_url( '/story/' ) ), My_Account::get_endpoint_url() ) );
		$this->assertSame( '', Sign_In_Page::get_current_url() );

		$this->go_to( home_url( '/story/' ) );
		$this->assertSame( home_url( '/story/' ), Sign_In_Page::get_current_url() );

		$this->go_to( home_url( '/story/?redirect=' . rawurlencode( home_url( '/other/' ) ) ) );
		$this->assertSame( home_url( '/story/' ), Sign_In_Page::get_current_url() );

		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->assertSame( '', Sign_In_Page::get_current_url() );
	}

	/**
	 * The account-only return URL check still rejects other pages.
	 */
	public function test_existing_account_only_check_is_unchanged() {
		$this->assertSame( '', My_Account_Sign_In_Redirect::get_return_url_from_query( [ 'redirect' => home_url( '/story/' ) ] ) );
	}
}
