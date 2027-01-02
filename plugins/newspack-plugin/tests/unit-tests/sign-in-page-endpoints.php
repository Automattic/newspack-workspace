<?php
/**
 * Tests for the signed-out account screens on the sign-in page.
 *
 * @package Newspack\Tests
 */

use Newspack\Group_Subscription_Teams_Invite;
use Newspack\My_Account;
use Newspack\Reader_Activation;
use Newspack\Sign_In_Page;

/**
 * In page mode, the account screens a signed-out reader reaches on WooCommerce,
 * such as lost password, reset password and a group invitation, share the
 * sign-in page's layout. In modal mode they keep the theme's template.
 *
 * @group Sign_In_Page
 */
class Newspack_Test_Sign_In_Page_Endpoints extends WP_UnitTestCase {
	/**
	 * The template the theme would load.
	 */
	const THEME_TEMPLATE = 'theme.php';

	/**
	 * Sign out.
	 */
	public function tear_down() {
		wp_set_current_user( 0 );
		parent::tear_down();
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
	 * Visit the WooCommerce account page, or one of its endpoints.
	 *
	 * @param int    $page_id  The WooCommerce account page ID.
	 * @param string $endpoint Endpoint slug, or '' for the account root.
	 * @param array  $query    Query arguments.
	 */
	private function visit_account( $page_id, $endpoint = '', $query = [] ) {
		$this->go_to( add_query_arg( $query, get_permalink( $page_id ) ) );
		$GLOBALS['newspack_test_wc_endpoint'] = $endpoint;
	}

	/**
	 * Assert that page mode loads the sign-in page template and modal mode keeps the theme's.
	 *
	 * @param string $message Failure message.
	 */
	private function assert_sign_in_page_only_in_page_mode( $message ) {
		Reader_Activation::update_setting( 'sign_in_display', 'page' );
		$this->assertTrue( Sign_In_Page::is_page_request(), $message );
		$this->assertSame( Sign_In_Page::get_template_path(), Sign_In_Page::template_include( self::THEME_TEMPLATE ), $message );

		Reader_Activation::update_setting( 'sign_in_display', 'modal' );
		$this->assertFalse( Sign_In_Page::is_page_request(), $message );
		$this->assertSame( self::THEME_TEMPLATE, Sign_In_Page::template_include( self::THEME_TEMPLATE ), $message );
	}

	/**
	 * The signed-out account root is the sign-in page only in page mode.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_account_root() {
		$this->visit_account( $this->stub_woocommerce() );
		$this->assert_sign_in_page_only_in_page_mode( 'account root' );
		Reader_Activation::update_setting( 'sign_in_display', 'page' );
		$this->assertFalse( Sign_In_Page::is_lost_password_request() );
	}

	/**
	 * The lost password form uses the sign-in page's layout only in page mode.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_lost_password() {
		$this->visit_account( $this->stub_woocommerce(), 'lost-password' );
		$this->assert_sign_in_page_only_in_page_mode( 'lost password' );
		$this->assertFalse( Sign_In_Page::is_lost_password_request(), 'Modal mode has no sign-in page.' );
		Reader_Activation::update_setting( 'sign_in_display', 'page' );
		$this->assertTrue( Sign_In_Page::is_lost_password_request() );
	}

	/**
	 * The reset password form, reached from the emailed link, uses the sign-in page's layout only in page mode.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_reset_password() {
		$this->visit_account(
			$this->stub_woocommerce(),
			'lost-password',
			[
				'key' => 'abc',
				'id'  => (string) self::factory()->user->create(),
			]
		);
		$this->assert_sign_in_page_only_in_page_mode( 'reset password' );
	}

	/**
	 * A group invitation uses the sign-in page's layout only in page mode.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_group_invite() {
		$this->visit_account( $this->stub_woocommerce(), Group_Subscription_Teams_Invite::get_endpoint() );
		$this->assert_sign_in_page_only_in_page_mode( 'group invite' );
	}

	/**
	 * A signed-in reader keeps My Account on every screen.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_signed_in_reader_keeps_my_account() {
		$page_id = $this->stub_woocommerce();
		Reader_Activation::update_setting( 'sign_in_display', 'page' );
		$user_id = self::factory()->user->create();
		update_user_meta( $user_id, Reader_Activation::READER, true );
		update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, true );
		wp_set_current_user( $user_id );

		foreach ( [ '', 'lost-password', Group_Subscription_Teams_Invite::get_endpoint() ] as $endpoint ) {
			$this->visit_account( $page_id, $endpoint );
			$this->assertFalse( Sign_In_Page::is_page_request(), $endpoint );
			$this->assertSame( self::THEME_TEMPLATE, Sign_In_Page::template_include( self::THEME_TEMPLATE ), $endpoint );
		}
	}
}
