<?php
/**
 * Tests for the My Account drawer.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account;
use Newspack\My_Account_Drawer;

/**
 * The drawer renders only for a signed-in user, with a greeting, their email
 * address, the My Account pages and sign out.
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
		$this->go_to( home_url( '/' ) );
	}

	/**
	 * Restore state.
	 */
	public function tear_down() {
		remove_filter( 'newspack_reader_activation_enabled', '__return_true' );
		delete_option( My_Account::PAGE_ID_OPTION );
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
					'display_name' => 'Avery Reader',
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
	 * sign-out item to the footer, and signs out through WooCommerce's endpoint.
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
		$this->assertStringContainsString( rawurlencode( 'https://example.test/my-account/customer-logout/' ), My_Account_Drawer::get_sign_out_url() );
	}

	/**
	 * A page carrying the drawer is never page-cached, so one user's name and email
	 * can't be served to another visitor.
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
	 * A signed-in reader gets a labelled drawer dialog with their name, the account
	 * pages and sign out.
	 */
	public function test_drawer_renders_for_signed_in_reader() {
		$this->sign_in_reader( [ 'first_name' => 'Avery' ] );
		$html = $this->render();

		$this->assertStringContainsString( 'id="' . My_Account_Drawer::ELEMENT_ID . '"', $html );
		$this->assertStringContainsString( 'newspack-ui__modal-container--drawer', $html );
		$this->assertStringContainsString( 'aria-label="My Account"', $html );
		$this->assertStringContainsString( '<h2>Welcome back, Avery.</h2>', $html );
		$this->assertStringContainsString( 'reader@<wbr>example.test', $html );
		$this->assertStringContainsString( 'action=logout', $html );

		foreach ( My_Account_Drawer::get_menu_items() as $item ) {
			$this->assertStringContainsString( 'href="' . esc_url( $item['url'] ) . '"', $html );
		}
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
	 * The drawer welcomes the reader back by first name when they have one, and
	 * without a name otherwise, never by a display name or their email address.
	 */
	public function test_greeting_uses_the_first_name_only() {
		$reader = $this->sign_in_reader( [ 'first_name' => 'Avery' ] );
		$this->assertSame( 'Welcome back, Avery.', My_Account_Drawer::get_greeting( $reader ) );

		update_user_meta( $reader->ID, 'first_name', '   ' );
		$reader = get_userdata( $reader->ID );
		$this->assertSame( 'Welcome back.', My_Account_Drawer::get_greeting( $reader ) );

		$html = $this->render();
		$this->assertStringContainsString( '<h2>Welcome back.</h2>', $html );
		$this->assertStringNotContainsString( 'Avery Reader', $html );
		$this->assertStringContainsString( 'reader@<wbr>example.test', $html );
	}

	/**
	 * Reader-entered names and site footer links are escaped.
	 */
	public function test_reader_and_footer_text_is_escaped() {
		$reader = $this->sign_in_reader();
		update_user_meta( $reader->ID, 'first_name', '<img src=x onerror=alert(1)>' );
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

		$this->assertStringNotContainsString( '<img src=x', $html );
		$this->assertStringContainsString( '&lt;img src=x', $html );
		$this->assertStringContainsString( 'href="https://example.test/faq/"', $html );
		$this->assertStringContainsString( '&lt;b&gt;FAQ&lt;/b&gt;', $html );
	}
}
