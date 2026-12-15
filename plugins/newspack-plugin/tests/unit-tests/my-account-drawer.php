<?php
/**
 * Tests for the My Account drawer.
 *
 * @package Newspack\Tests
 */

use Newspack\Group_Subscription_Invite;
use Newspack\Magic_Link;
use Newspack\My_Account;
use Newspack\My_Account_Drawer;
use Newspack\Reader_Activation;
use Newspack\Renewal_Payment_Link;

/**
 * The drawer renders only for a signed-in user, with a place to load
 * the My Account pages, and sign out.
 */
class Newspack_Test_My_Account_Drawer extends WP_UnitTestCase {
	/**
	 * Native account page, for sites without WooCommerce.
	 *
	 * @var int
	 */
	private int $account_page_id = 0;

	/**
	 * Set up an account page and turn Audience Management on.
	 */
	public function set_up() {
		parent::set_up();
		add_filter( 'newspack_reader_activation_enabled', '__return_true' );
		$this->account_page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		update_option( My_Account::PAGE_ID_OPTION, $this->account_page_id );
		Reader_Activation::update_setting( My_Account_Drawer::SETTING, true );
		$this->go_to( home_url( '/' ) );
	}

	/**
	 * Restore state.
	 */
	public function tear_down() {
		remove_filter( 'newspack_reader_activation_enabled', '__return_true' );
		delete_option( My_Account::PAGE_ID_OPTION );
		delete_option( Reader_Activation::OPTIONS_PREFIX . My_Account_Drawer::SETTING );
		remove_all_filters( 'newspack_my_account_drawer_enabled' );
		switch_theme( WP_DEFAULT_THEME );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Render the drawer.
	 *
	 * @return string Markup.
	 */
	private function render(): string {
		ob_start();
		My_Account_Drawer::render();
		return (string) ob_get_clean();
	}

	/**
	 * Sign in a reader.
	 *
	 * @param array $data User data.
	 * @return WP_User The reader.
	 */
	private function sign_in_reader( array $data = [] ): WP_User {
		$user_id = self::factory()->user->create(
			array_merge(
				[
					'role'         => 'subscriber',
					'user_email'   => 'reader@example.test',
					'display_name' => 'reader',
				],
				$data
			)
		);
		update_user_meta( $user_id, 'np_reader', true );
		wp_set_current_user( $user_id );
		return get_userdata( $user_id );
	}

	/**
	 * A signed-out visitor gets no drawer, so no reader data reaches a page cached for them.
	 */
	public function test_no_drawer_for_signed_out_visitor() {
		$this->assertFalse( My_Account_Drawer::should_render() );
		$this->assertSame( '', $this->render() );
	}

	/**
	 * With Audience Management off, the account link goes to the page as before.
	 */
	public function test_no_drawer_when_audience_management_is_off() {
		$this->sign_in_reader();
		remove_filter( 'newspack_reader_activation_enabled', '__return_true' );
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		$this->assertSame( '', $this->render() );
		remove_filter( 'newspack_reader_activation_enabled', '__return_false' );
	}

	/**
	 * The My Account page keeps its own navigation, so it gets no drawer on top.
	 */
	public function test_no_drawer_on_the_account_page() {
		if ( My_Account::woocommerce_owns_shell() ) {
			$this->markTestSkipped( 'WooCommerce is active; native path not exercised.' );
		}
		$this->sign_in_reader();
		$this->assertTrue( My_Account_Drawer::should_render() );
		$this->go_to( get_permalink( $this->account_page_id ) );
		$this->assertFalse( My_Account_Drawer::should_render() );
	}

	/**
	 * With no account page to open, the account link has nothing to replace.
	 */
	public function test_no_drawer_without_an_account_page() {
		if ( My_Account::woocommerce_owns_shell() ) {
			$this->markTestSkipped( 'WooCommerce is active; native path not exercised.' );
		}
		$this->sign_in_reader();
		delete_option( My_Account::PAGE_ID_OPTION );
		$this->assertFalse( My_Account_Drawer::should_render() );
	}

	/**
	 * On WooCommerce sites the drawer lists WooCommerce's account menu, leaving its
	 * sign-out item to the footer, and signs out through core logout rather than
	 * WooCommerce's endpoint.
	 *
	 * Runs in a separate process so the stubbed WooCommerce class and wc_* helpers
	 * don't leak into the rest of the suite.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_woocommerce_menu_and_sign_out() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			eval( 'class WooCommerce {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test-only stub for the WooCommerce branch.
		}
		if ( ! function_exists( 'wc_get_page_permalink' ) ) {
			/**
			 * Stub: WooCommerce account page permalink.
			 *
			 * @param string $page Page identifier.
			 * @return string
			 */
			function wc_get_page_permalink( $page = '' ) {
				return 'https://example.test/my-account/';
			}
		}
		if ( ! function_exists( 'wc_get_account_endpoint_url' ) ) {
			/**
			 * Stub: WooCommerce account endpoint URL.
			 *
			 * @param string $endpoint Endpoint slug.
			 * @return string
			 */
			function wc_get_account_endpoint_url( $endpoint ) {
				return 'https://example.test/my-account/' . $endpoint . '/';
			}
		}
		if ( ! function_exists( 'wc_get_endpoint_url' ) ) {
			/**
			 * Stub: WooCommerce endpoint URL builder.
			 *
			 * @param string $endpoint  Endpoint slug.
			 * @param string $value     Endpoint value.
			 * @param string $permalink Base permalink.
			 * @return string
			 */
			function wc_get_endpoint_url( $endpoint, $value, $permalink ) {
				return rtrim( $permalink, '/' ) . '/' . $endpoint . '/';
			}
		}
		if ( ! function_exists( 'wc_get_account_menu_items' ) ) {
			/**
			 * Stub: WooCommerce account menu.
			 *
			 * @return array
			 */
			function wc_get_account_menu_items() {
				return [
					'edit-account'    => 'Account settings',
					'subscriptions'   => 'Subscriptions',
					'customer-logout' => 'Log out',
				];
			}
		}
		$this->assertTrue( My_Account::woocommerce_owns_shell() );

		$items = My_Account_Drawer::get_menu_items();
		$this->assertSame( [ 'edit-account', 'subscriptions' ], array_keys( $items ) );
		$this->assertSame( 'https://example.test/my-account/subscriptions/', $items['subscriptions']['url'] );
		$this->assertStringNotContainsString( 'customer-logout', My_Account_Drawer::get_sign_out_url() );
	}

	/**
	 * Signing out from the drawer returns the reader to the page they were on.
	 */
	public function test_sign_out_url_returns_to_current_page() {
		$this->go_to( home_url( '/news/some-story/?utm=1' ) );
		$url = My_Account_Drawer::get_sign_out_url();

		$this->assertStringContainsString( 'action=logout', $url );
		$this->assertStringContainsString( rawurlencode( '/news/some-story/?utm=1' ), $url );
	}

	/**
	 * Arguments that only meant something to the visit that carried them are not
	 * returned with the reader, whether the page came from the request or the REST
	 * route; ordinary arguments stay.
	 *
	 * @dataProvider one_shot_args
	 *
	 * @param string $arg A one-shot query argument.
	 */
	public function test_sign_out_url_drops_one_shot_args( $arg ) {
		$page = home_url( '/news/some-story/' ) . '?' . $arg . '=1&utm=1';

		$this->go_to( $page );
		$from_request = My_Account_Drawer::get_sign_out_url();
		$from_route   = My_Account_Drawer::get_sign_out_url( $page );

		foreach ( [ $from_request, $from_route ] as $url ) {
			$this->assertStringNotContainsString( $arg, $url );
			$this->assertStringContainsString( rawurlencode( '/news/some-story/?utm=1' ), $url );
		}
	}

	/**
	 * The modal checkout's trigger arguments only go when `checkout` is among them,
	 * as they are generic names otherwise.
	 *
	 * @dataProvider checkout_trigger_pages
	 *
	 * @param string $query    Query string of the page the reader is on.
	 * @param string $expected Query string the sign-out link returns to.
	 */
	public function test_sign_out_url_drops_checkout_trigger_args( $query, $expected ) {
		$page = home_url( '/news/some-story/' ) . '?' . $query;

		$this->go_to( $page );
		$from_request = My_Account_Drawer::get_sign_out_url();
		$from_route   = My_Account_Drawer::get_sign_out_url( $page );

		foreach ( [ $from_request, $from_route ] as $url ) {
			$this->assertSame( 1, preg_match( '/redirect_to=([^&"\']+)/', $url, $matches ) );
			$this->assertStringEndsWith( '/news/some-story/' . $expected, urldecode( $matches[1] ) );
		}
	}

	/**
	 * Query strings and what the sign-out link keeps of them.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function checkout_trigger_pages() {
		return [
			'checkout present' => [ 'checkout=1&type=donation&layout=tiers&frequency=month&amount=5&other=1&product_id=7&variation_id=8&utm=1', '?utm=1' ],
			'checkout absent'  => [ 'type=news&amount=5&utm=1', '?type=news&amount=5&utm=1' ],
		];
	}

	/**
	 * One-shot query arguments.
	 *
	 * @return array<string, array{string}>
	 */
	public function one_shot_args() {
		return [
			'renewal order' => [ Renewal_Payment_Link::ORDER_PARAM ],
			'renewal key'   => [ Renewal_Payment_Link::KEY_PARAM ],
			'magic link'    => [ Magic_Link::AUTH_ACTION_RESULT ],
			'group invite'  => [ Group_Subscription_Invite::RESULT_QUERY_ARG ],
		];
	}

	/**
	 * The markup route is not a page the reader can return to: Sign out in the
	 * drawer it prints returns to the page that asked, and to the homepage when that
	 * is missing or on another site.
	 *
	 * @dataProvider markup_route_return_pages
	 *
	 * @param string|null $return_to Value for the return argument, null to leave it out.
	 * @param string      $expected  The path the sign-out link returns to.
	 */
	public function test_markup_route_sign_out_returns_to_the_asking_page( $return_to, $expected ) {
		$this->sign_in_reader();
		$this->go_to( rest_url( NEWSPACK_API_NAMESPACE . My_Account_Drawer::MARKUP_ROUTE ) );

		$params = null === $return_to ? [] : [ My_Account_Drawer::RETURN_ARG => $return_to ];
		$html   = $this->request_markup( $params )->get_data()['html'];

		$this->assertSame( 1, preg_match( '/redirect_to=([^&"\']+)/', $html, $matches ) );
		$this->assertSame( home_url( $expected ), urldecode( $matches[1] ) );
	}

	/**
	 * Return arguments and where the sign-out link goes for each.
	 *
	 * @return array<string, array{string|null, string}>
	 */
	public function markup_route_return_pages() {
		return [
			'same-site page' => [ home_url( '/news/some-story/?utm=1' ), '/news/some-story/?utm=1' ],
			'one-shot args'  => [ home_url( '/news/?np_pay_order=1&np_order_key=abc&utm=1' ), '/news/?utm=1' ],
			'no argument'    => [ null, '/' ],
			'another site'   => [ 'https://evil.example/', '/' ],
		];
	}

	/**
	 * A page carrying the drawer is never page-cached, so one user's email address
	 * and nonces can't be served to another visitor.
	 *
	 * Runs in a separate process so the stubbed batcache_cancel() doesn't leak into
	 * the rest of the suite.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_page_carrying_the_drawer_is_not_page_cached() {
		if ( ! function_exists( 'batcache_cancel' ) ) {
			/**
			 * Stub: Batcache's cancel, recording each call.
			 */
			function batcache_cancel() {
				$GLOBALS['newspack_test_batcache_cancelled'] = ( $GLOBALS['newspack_test_batcache_cancelled'] ?? 0 ) + 1;
			}
		}
		$GLOBALS['newspack_test_batcache_cancelled'] = 0;

		$this->render();
		$this->assertSame( 0, $GLOBALS['newspack_test_batcache_cancelled'] );

		$this->sign_in_reader();
		$this->assertNotSame( '', $this->render() );
		$this->assertSame( 1, $GLOBALS['newspack_test_batcache_cancelled'] );
	}

	/**
	 * A site can turn the drawer off.
	 */
	public function test_drawer_can_be_turned_off() {
		$this->sign_in_reader();
		add_filter( 'newspack_my_account_drawer_enabled', '__return_false' );
		$this->assertSame( '', $this->render() );
		remove_filter( 'newspack_my_account_drawer_enabled', '__return_false' );
	}

	/**
	 * A reader who has not verified their email gets the verify card and Sign out, with no account pages to load, and a verified reader gets the pages.
	 */
	public function test_drawer_has_only_the_verify_card_for_an_unverified_reader() {
		$this->set_permalink_structure( '/%postname%/' );
		$reader = $this->sign_in_reader();
		update_user_meta( $reader->ID, Reader_Activation::EMAIL_VERIFIED, false );
		$html = $this->render();
		$this->assertStringContainsString( 'newspack-my-account__verify-card', $html );
		$this->assertStringContainsString( '#verify_modal', $html );
		$this->assertStringContainsString( 'newspack-my-account__sign-out-link', $html );
		$this->assertStringNotContainsString( 'newspack-reader-account-drawer__nav', $html );
		$this->assertStringNotContainsString( 'data-items-url', $html );
		$this->assertStringNotContainsString( 'newspack-ui__spinner', $html );
		$this->assertStringNotContainsString( 'newspack-reader-account-drawer__alert', $html );
		$this->assertStringNotContainsString( 'newspack-reader-account-drawer__list-template', $html );

		update_user_meta( $reader->ID, Reader_Activation::EMAIL_VERIFIED, true );
		$html = $this->render();
		$this->assertStringNotContainsString( 'newspack-my-account__verify-card', $html );
		$this->assertStringContainsString( 'newspack-reader-account-drawer__nav', $html );
		$this->assertStringContainsString( 'data-items-url', $html );
	}

	/**
	 * The markup the drawer's route gives a reader who signed in on the page matches the unverified drawer.
	 */
	public function test_markup_route_gives_an_unverified_reader_only_the_verify_card() {
		$this->set_permalink_structure( '/%postname%/' );
		$reader = $this->sign_in_reader();
		update_user_meta( $reader->ID, Reader_Activation::EMAIL_VERIFIED, false );
		$html = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/' . NEWSPACK_API_NAMESPACE . My_Account_Drawer::MARKUP_ROUTE ) )->get_data()['html'];
		$this->assertStringContainsString( 'newspack-my-account__verify-card', $html );
		$this->assertStringNotContainsString( 'data-items-url', $html );
	}

	/**
	 * A signed-in reader gets a labelled drawer dialog with sign out,
	 * and a place to load their account pages into. Building those pages is costly, so
	 * rendering the page never does it.
	 */
	public function test_drawer_renders_without_building_the_account_pages() {
		$reader = $this->sign_in_reader( [ 'first_name' => 'Avery' ] );
		update_user_meta( $reader->ID, Reader_Activation::EMAIL_VERIFIED, true );
		$tab_builds = $this->count_tab_builds();
		$html       = $this->render();

		$this->assertSame( 0, $tab_builds->count );
		$this->assertStringContainsString( 'id="' . My_Account_Drawer::ELEMENT_ID . '"', $html );
		$this->assertStringContainsString( 'newspack-ui__modal-container--drawer', $html );
		$this->assertStringContainsString( 'aria-label="My Account"', $html );
		$this->assertStringNotContainsString( '<h2', $html );
		$this->assertMatchesRegularExpression( '/Signed in as.*>reader@example\.test<.*action=logout/s', $html );
		$this->assertStringContainsString( 'data-items-url="' . esc_url( rest_url( NEWSPACK_API_NAMESPACE . My_Account_Drawer::REST_ROUTE ) ) . '"', $html );
		$this->assertStringContainsString( 'data-nonce="' . wp_create_nonce( 'wp_rest' ) . '"', $html );
		$this->assertStringContainsString( 'data-account-url="' . esc_url( My_Account::get_endpoint_url() ) . '"', $html );
		$this->assertStringContainsString( 'newspack-ui__spinner', $html );
		$this->assertMatchesRegularExpression( '/<template class="newspack-reader-account-drawer__list-template">\s*<ul class="newspack-my-account__navigation-list[^"]*">\s*<li class="woocommerce-MyAccount-navigation-link">\s*<a href=""\s+class="newspack-ui__button newspack-ui__button--ghost">/', $html );
		$this->assertStringContainsString( '<div class="newspack-reader-account-drawer__alert" hidden></div>', $html );
		$this->assertMatchesRegularExpression( '/<template class="newspack-reader-account-drawer__alert-template" data-type="warning">\s*<div class="newspack-ui__notice newspack-my-account__alert newspack-ui__notice--warning">.*<p><\/p>.*<a class="newspack-ui__button newspack-ui__button--outline newspack-ui__button--small newspack-ui__button--medium-on-mobile" href=""><\/a>/s', $html );
		$this->assertStringContainsString( 'class="newspack-my-account__navigation-footer"', $html );
		$this->assertStringContainsString( 'class="newspack-ui__link newspack-ui__font--xs newspack-my-account__sign-out-link"', $html );
		$this->assertMatchesRegularExpression( '/<span class="newspack-my-account__sign-out-link-end">out<svg[^>]*newspack-ui__svg-icon--logout/', $html );
		$nav = substr( $html, strpos( $html, 'newspack-reader-account-drawer__nav' ) );
		$this->assertStringNotContainsString( '<li', substr( $nav, 0, strpos( $nav, '</nav>' ) ) );
	}

	/**
	 * Count how many times the account pages are built, through the native tab filter.
	 *
	 * @return object With a `count` property.
	 */
	private function count_tab_builds() {
		$counter = (object) [ 'count' => 0 ];
		add_filter(
			'newspack_my_account_tabs',
			function( $tabs ) use ( $counter ) {
				$counter->count++;
				return $tabs;
			}
		);
		return $counter;
	}

	/**
	 * Request the reader's account pages from the drawer's route.
	 *
	 * @return WP_REST_Response
	 */
	private function request_items() {
		return rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/' . NEWSPACK_API_NAMESPACE . My_Account_Drawer::REST_ROUTE ) );
	}

	/**
	 * A signed-out visitor's page says where to fetch the drawer once they sign in on
	 * it, unless the drawer is off.
	 */
	public function test_signed_out_page_points_to_the_drawer_markup() {
		$url = rest_url( NEWSPACK_API_NAMESPACE . My_Account_Drawer::MARKUP_ROUTE );
		$this->assertSame( $url, My_Account_Drawer::get_markup_url() );

		add_filter( 'newspack_my_account_drawer_enabled', '__return_false' );
		$this->assertSame( '', My_Account_Drawer::get_markup_url() );
		remove_filter( 'newspack_my_account_drawer_enabled', '__return_false' );

		Reader_Activation::update_setting( My_Account_Drawer::SETTING, false );
		$this->assertSame( '', My_Account_Drawer::get_markup_url() );
		Reader_Activation::update_setting( My_Account_Drawer::SETTING, true );

		$this->sign_in_reader();
		$this->assertSame( '', My_Account_Drawer::get_markup_url() );
	}

	/**
	 * A page without the sign-in modal has no way to sign in on it, so it never
	 * fetches the drawer.
	 */
	public function test_page_without_the_sign_in_modal_does_not_point_to_the_drawer_markup() {
		add_filter( 'newspack_reader_activation_should_render_auth', '__return_false' );
		$this->assertSame( '', My_Account_Drawer::get_markup_url() );
		remove_filter( 'newspack_reader_activation_should_render_auth', '__return_false' );
		$this->assertNotSame( '', My_Account_Drawer::get_markup_url() );
	}

	/**
	 * The My Account page has no drawer, so it never fetches one.
	 */
	public function test_account_page_does_not_point_to_the_drawer_markup() {
		if ( My_Account::woocommerce_owns_shell() ) {
			$this->markTestSkipped( 'WooCommerce is active; native path not exercised.' );
		}
		$this->go_to( get_permalink( $this->account_page_id ) );
		$this->assertSame( '', My_Account_Drawer::get_markup_url() );
	}

	/**
	 * Request the drawer's markup.
	 *
	 * @param array $params Query parameters.
	 * @return WP_REST_Response
	 */
	private function request_markup( $params = [] ) {
		$request = new WP_REST_Request( 'GET', '/' . NEWSPACK_API_NAMESPACE . My_Account_Drawer::MARKUP_ROUTE );
		$request->set_query_params( $params );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A non-string return argument is rejected rather than reaching the markup.
	 */
	public function test_markup_route_rejects_an_array_return_argument() {
		$this->sign_in_reader();
		$response = $this->request_markup( [ My_Account_Drawer::RETURN_ARG => [ 'x' ] ] );
		$this->assertSame( 400, $response->get_status() );
	}

	/**
	 * Only a signed-in visitor gets the drawer's markup.
	 */
	public function test_markup_route_requires_sign_in() {
		$this->assertSame( 401, $this->request_markup()->get_status() );
	}

	/**
	 * A reader who signed in on the page gets the drawer the next page would render
	 * for them, never stored by a cache, and none when the drawer is off for them.
	 */
	public function test_markup_route_gives_the_readers_drawer() {
		$this->sign_in_reader();
		$response = $this->request_markup( [ My_Account_Drawer::RETURN_ARG => '/' ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'no-store, private', $response->get_headers()['Cache-Control'] );
		$this->assertSame( $this->render(), $response->get_data()['html'] );
		$this->assertStringContainsString( 'id="' . My_Account_Drawer::ELEMENT_ID . '"', $response->get_data()['html'] );

		add_filter( 'newspack_my_account_drawer_enabled', '__return_false' );
		$this->assertSame( '', $this->request_markup()->get_data()['html'] );
		remove_filter( 'newspack_my_account_drawer_enabled', '__return_false' );
	}

	/**
	 * Only a signed-in visitor can list account pages.
	 */
	public function test_items_route_requires_sign_in() {
		$this->assertSame( 401, $this->request_items()->get_status() );
	}

	/**
	 * The route lists the signed-in reader's own pages, as the My Account navigation
	 * does, even right after another reader's pages were cached, and is never stored
	 * by a cache.
	 */
	public function test_items_route_lists_the_readers_own_pages() {
		$other = self::factory()->user->create();
		add_filter(
			'newspack_my_account_tabs',
			function( $tabs ) use ( $other ) {
				if ( get_current_user_id() === $other ) {
					$tabs['other-readers-page'] = 'Another reader’s page';
				}
				return $tabs;
			}
		);
		wp_set_current_user( $other );
		$this->assertContains( 'other-readers-page', wp_list_pluck( $this->request_items()->get_data()['items'], 'endpoint' ) );

		$this->sign_in_reader();
		$expected = My_Account_Drawer::get_menu_items();
		$response = $this->request_items();
		$items    = $response->get_data()['items'];

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'no-store, private', $response->get_headers()['Cache-Control'] );
		$this->assertSame( array_keys( $expected ), wp_list_pluck( $items, 'endpoint' ) );
		$this->assertSame( array_column( $expected, 'url' ), wp_list_pluck( $items, 'url' ) );
		$this->assertNotContains( 'other-readers-page', wp_list_pluck( $items, 'endpoint' ) );
	}

	/**
	 * Page URLs reach the script only with protocols WordPress allows in links, and a
	 * page whose URL that leaves empty is left out, as the footer links are.
	 */
	public function test_items_route_leaves_out_pages_without_a_safe_url() {
		$this->sign_in_reader();
		$this->assertNotEmpty( $this->request_items()->get_data()['items'] );

		My_Account_Drawer::bust_cache( get_current_user_id() );
		$script_url = function() {
			return 'javascript:alert(1)';
		};
		add_filter( 'page_link', $script_url );
		$items = $this->request_items()->get_data()['items'];
		remove_filter( 'page_link', $script_url );

		$this->assertSame( [], $items );
	}

	/**
	 * Cached pages carry their language, so a reader who switches language gets labels
	 * in the new one rather than the cached ones.
	 */
	public function test_items_are_rebuilt_in_another_language() {
		$this->sign_in_reader();
		$tab_builds = $this->count_tab_builds();

		$this->request_items();
		$locale = function() {
			return 'fr_FR';
		};
		add_filter( 'determine_locale', $locale );
		$this->request_items();
		remove_filter( 'determine_locale', $locale );

		$this->assertSame( 2, $tab_builds->count );
	}

	/**
	 * Cached pages carry the sign-in session, so a reader signed in elsewhere never gets
	 * buttons whose nonces belong to another session.
	 */
	public function test_items_are_rebuilt_in_another_session() {
		// phpcs:disable WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE -- WordPress reads the session token from the sign-in cookie.
		$reader     = $this->sign_in_reader();
		$tab_builds = $this->count_tab_builds();

		$_COOKIE[ LOGGED_IN_COOKIE ] = $reader->user_login . '|' . ( time() + HOUR_IN_SECONDS ) . '|token-one|hmac';
		$this->request_items();
		$this->request_items();
		$this->assertSame( 1, $tab_builds->count );

		$_COOKIE[ LOGGED_IN_COOKIE ] = $reader->user_login . '|' . ( time() + HOUR_IN_SECONDS ) . '|token-two|hmac';
		$this->request_items();
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		// phpcs:enable WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE

		$this->assertSame( 2, $tab_builds->count );
	}

	/**
	 * The pages are built once and served from the object cache after that, until an
	 * order, subscription or membership of that reader changes, they verify, or they
	 * save an address.
	 */
	public function test_items_are_cached_until_the_readers_account_changes() {
		$reader     = $this->sign_in_reader();
		$tab_builds = $this->count_tab_builds();
		$owned      = new class( $reader->ID ) {
			/**
			 * Owner.
			 *
			 * @var int
			 */
			private $user_id;

			/**
			 * Constructor.
			 *
			 * @param int $user_id Owner.
			 */
			public function __construct( $user_id ) {
				$this->user_id = $user_id;
			}

			/**
			 * Owner, as WooCommerce orders report it.
			 *
			 * @return int
			 */
			public function get_customer_id() {
				return $this->user_id;
			}

			/**
			 * Owner, as subscriptions and memberships report it.
			 *
			 * @return int
			 */
			public function get_user_id() {
				return $this->user_id;
			}
		};

		$this->request_items();
		$this->request_items();
		$this->assertSame( 1, $tab_builds->count );

		$this->assertSame( 10, has_action( 'woocommerce_order_status_changed', [ My_Account_Drawer::class, 'bust_for_order' ] ) );
		My_Account_Drawer::bust_for_order( 123, 'pending', 'processing', $owned );
		$this->request_items();
		$this->assertSame( 2, $tab_builds->count );

		$this->assertSame( 10, has_action( 'woocommerce_subscription_status_updated', [ My_Account_Drawer::class, 'bust_for_owner' ] ) );
		$this->assertSame( 10, has_action( 'wc_memberships_user_membership_status_changed', [ My_Account_Drawer::class, 'bust_for_owner' ] ) );
		My_Account_Drawer::bust_for_owner( $owned );
		$this->request_items();
		$this->assertSame( 3, $tab_builds->count );

		do_action( 'newspack_reader_verified', $reader );
		$this->request_items();
		$this->assertSame( 4, $tab_builds->count );

		do_action( 'woocommerce_customer_save_address', $reader->ID, 'billing' );
		$this->request_items();
		$this->assertSame( 5, $tab_builds->count );
	}

	/**
	 * The route gives the Sign out label the My Account sidebar shows, as the native
	 * tabs set it: renamed, or none when the tabs leave it out.
	 */
	public function test_items_route_matches_the_sidebar_sign_out() {
		$this->sign_in_reader();
		$this->assertSame( 'Sign out', $this->request_items()->get_data()['sign_out'] );

		$tabs = function ( $tabs ) {
			$tabs['customer-logout'] = 'Log out';
			return $tabs;
		};
		add_filter( 'newspack_my_account_tabs', $tabs );
		My_Account_Drawer::bust_cache( get_current_user_id() );
		$this->assertSame( 'Log out', $this->request_items()->get_data()['sign_out'] );
		remove_filter( 'newspack_my_account_tabs', $tabs );

		$no_sign_out = function ( $tabs ) {
			unset( $tabs['customer-logout'] );
			return $tabs;
		};
		add_filter( 'newspack_my_account_tabs', $no_sign_out );
		My_Account_Drawer::bust_cache( get_current_user_id() );
		$this->assertNull( $this->request_items()->get_data()['sign_out'] );
		remove_filter( 'newspack_my_account_tabs', $no_sign_out );
	}

	/**
	 * Sign out sits in the footer, never twice as a menu item.
	 */
	public function test_menu_items_leave_out_sign_out() {
		$this->sign_in_reader();
		$items = My_Account_Drawer::get_menu_items();
		$this->assertNotEmpty( $items );
		$this->assertArrayNotHasKey( 'customer-logout', $items );
	}

	/**
	 * A reader whose display name was made from their email address is shown by
	 * email address, above Sign out, escaped, and never by first name.
	 */
	public function test_drawer_shows_the_email_address_only() {
		$this->sign_in_reader(
			[
				'first_name'   => 'Avery',
				'user_email'   => "o'reilly+news@example.test",
				'display_name' => "o'reilly+news",
			]
		);
		$html = $this->render();
		$this->assertStringNotContainsString( 'Avery', $html );
		$this->assertStringContainsString( '<span class="newspack-my-account__signed-in-email" dir="ltr" title="o&#039;reilly+news@example.test">o&#039;reilly+news@example.test</span>', $html );
	}

	/**
	 * Site footer links are escaped.
	 */
	public function test_footer_text_is_escaped() {
		$this->sign_in_reader();
		$footer_items = function() {
			return [
				[
					'url'   => 'https://example.test/faq/',
					'label' => '<b>FAQ</b>',
				],
			];
		};
		add_filter( 'newspack_my_account_navigation_footer_items', $footer_items );
		$html = $this->render();
		remove_filter( 'newspack_my_account_navigation_footer_items', $footer_items );

		$this->assertStringContainsString( 'href="https://example.test/faq/"', $html );
		$this->assertStringContainsString( '&lt;b&gt;FAQ&lt;/b&gt;', $html );
	}

	/**
	 * A reader with a real display name is shown by that name alone, not by email
	 * address, and the name takes the page direction, so it sits beside the avatar in right-to-left pages.
	 */
	public function test_drawer_shows_a_real_display_name_instead_of_the_email() {
		$this->sign_in_reader( [ 'display_name' => 'Avery Reader' ] );
		$html = $this->render();
		$this->assertStringContainsString( '<span class="newspack-my-account__signed-in-email" title="Avery Reader">Avery Reader</span>', $html );
		$this->assertStringContainsString( 'Signed in as', $html );
		$this->assertStringNotContainsString( 'reader@example.test', $html );
	}

	/**
	 * A generic display name falls back to the email address.
	 */
	public function test_drawer_shows_the_email_for_a_generic_display_name() {
		$this->sign_in_reader(
			[
				'user_email'   => 'reader@example.test',
				'display_name' => 'reader',
			]
		);
		$this->assertStringContainsString( '<span class="newspack-my-account__signed-in-email" dir="ltr" title="reader@example.test">reader@example.test</span>', $this->render() );
	}

	/**
	 * An empty name or email counts as a placeholder, and a name the reader saved
	 * on purpose does not, even when it matches the email.
	 */
	public function test_email_derived_display_name_helper() {
		$reader = $this->sign_in_reader(
			[
				'user_email'   => 'jane.doe@example.test',
				'display_name' => 'jane-doe',
			]
		);
		$this->assertTrue( Reader_Activation::has_email_derived_display_name( $reader ) );

		update_user_meta( $reader->ID, Reader_Activation::READER_SAVED_GENERIC_DISPLAY_NAME, 1 );
		$this->assertFalse( Reader_Activation::has_email_derived_display_name( $reader ) );
		$this->assertStringContainsString( 'title="jane-doe"', $this->render() );

		delete_user_meta( $reader->ID, Reader_Activation::READER_SAVED_GENERIC_DISPLAY_NAME );
		$reader->display_name = 'Jane Doe';
		$this->assertFalse( Reader_Activation::has_email_derived_display_name( $reader ) );
		$reader->display_name = '';
		$this->assertTrue( Reader_Activation::has_email_derived_display_name( $reader ) );
		$reader->display_name = 'Jane Doe';
		$reader->user_email   = '';
		$this->assertTrue( Reader_Activation::has_email_derived_display_name( $reader ) );
	}

	/**
	 * Switch to a block theme, or skip when the test site has none.
	 */
	private function use_block_theme(): void {
		switch_theme( 'twentytwentyfour' );
		if ( ! wp_is_block_theme() ) {
			$this->markTestSkipped( 'No block theme available.' );
		}
	}

	/**
	 * A block theme always gets the drawer, even when the setting was saved off.
	 */
	public function test_block_theme_always_gets_the_drawer() {
		$this->use_block_theme();
		$this->sign_in_reader();
		delete_option( Reader_Activation::OPTIONS_PREFIX . My_Account_Drawer::SETTING );
		$this->assertTrue( My_Account_Drawer::is_setting_enabled() );
		$this->assertTrue( My_Account_Drawer::should_render() );

		Reader_Activation::update_setting( My_Account_Drawer::SETTING, false );
		$this->assertTrue( My_Account_Drawer::should_render() );
		$this->assertStringContainsString( 'newspack-reader-account-drawer', $this->render() );
	}

	/**
	 * A classic theme gets the drawer only when the setting is saved on; unset, the
	 * account link goes to the page.
	 */
	public function test_classic_theme_is_off_unless_saved_on() {
		delete_option( Reader_Activation::OPTIONS_PREFIX . My_Account_Drawer::SETTING );
		$this->sign_in_reader();
		$this->assertFalse( wp_is_block_theme() );
		$this->assertFalse( My_Account_Drawer::is_setting_enabled() );
		$this->assertFalse( My_Account_Drawer::should_render() );
		$this->assertSame( '', $this->render() );

		Reader_Activation::update_setting( My_Account_Drawer::SETTING, false );
		$this->assertFalse( My_Account_Drawer::should_render() );

		Reader_Activation::update_setting( My_Account_Drawer::SETTING, true );
		$this->assertTrue( My_Account_Drawer::should_render() );
		$this->assertStringContainsString( 'newspack-reader-account-drawer', $this->render() );
	}

	/**
	 * The filter has the final say over the setting.
	 */
	public function test_filter_wins_over_the_setting() {
		$this->sign_in_reader();
		add_filter( 'newspack_my_account_drawer_enabled', '__return_false' );
		$this->assertTrue( My_Account_Drawer::is_setting_enabled() );
		$this->assertFalse( My_Account_Drawer::should_render() );
		$this->use_block_theme();
		$this->assertFalse( My_Account_Drawer::should_render() );
		remove_all_filters( 'newspack_my_account_drawer_enabled' );
		switch_theme( WP_DEFAULT_THEME );

		Reader_Activation::update_setting( My_Account_Drawer::SETTING, false );
		add_filter( 'newspack_my_account_drawer_enabled', '__return_true' );
		$this->assertTrue( My_Account_Drawer::should_render() );
	}

	/**
	 * The setting is stored as 1 or 0.
	 */
	public function test_setting_is_sanitized_to_a_flag() {
		foreach ( [ 1, '1', true, 'true', 'on' ] as $on ) {
			$this->assertSame( 1, My_Account_Drawer::sanitize( $on ) );
		}
		foreach ( [ 0, '0', false, 'false', '', null ] as $off ) {
			$this->assertSame( 0, My_Account_Drawer::sanitize( $off ) );
		}
		update_option( Reader_Activation::OPTIONS_PREFIX . My_Account_Drawer::SETTING, 'false' );
		$this->assertEquals( 0, get_option( Reader_Activation::OPTIONS_PREFIX . My_Account_Drawer::SETTING ) );
	}
}
