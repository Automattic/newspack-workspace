<?php
/**
 * Tests that Newspack's My Account UI is only switched on by WooCommerce_My_Account.
 *
 * @package Newspack\Tests
 */

use Newspack\Group_Subscription_MyAccount;
use Newspack\WooCommerce_My_Account;

/**
 * Tests for loading the My Account UI.
 *
 * @group woocommerce-my-account-ui-loading
 */
class Newspack_Test_WooCommerce_My_Account_UI_Loading extends WP_UnitTestCase {
	/**
	 * Remove the filters a test adds.
	 */
	public function tear_down() {
		remove_all_filters( 'newspack_reader_activation_enabled' );
		remove_all_filters( 'newspack_my_account_version' );
		parent::tear_down();
	}

	/**
	 * Files holding the UI classes.
	 *
	 * @return array[]
	 */
	public function ui_files() {
		return [
			[ 'class-my-account-ui-v1.php', 'My_Account_UI_V1' ],
			[ 'class-my-account-ui-v1-passwords.php', 'My_Account_UI_V1_Passwords' ],
		];
	}

	/**
	 * Other classes use the UI's helpers with Audience Management off, which autoloads
	 * its file. Loading it must add no hooks. The class is loaded already in tests, so
	 * this loads a renamed copy of the file.
	 *
	 * @dataProvider ui_files
	 *
	 * @param string $file       File name.
	 * @param string $class_name Class name.
	 */
	public function test_loading_the_file_adds_no_hooks( $file, $class_name ) {
		$copy   = $class_name . '_Copy';
		$source = file_get_contents( dirname( __DIR__, 3 ) . '/includes/plugins/woocommerce/my-account/' . $file );
		$path   = wp_tempnam( $file );
		file_put_contents( $path, preg_replace( '/\b' . $class_name . '\b/', $copy, $source ) ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents
		require $path;
		wp_delete_file( $path );

		$this->assertTrue( class_exists( 'Newspack\\' . $copy, false ) );
		$hooked = [];
		foreach ( $GLOBALS['wp_filter'] as $hook_name => $hook ) {
			foreach ( $hook->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( is_array( $callback['function'] ) && 'Newspack\\' . $copy === $callback['function'][0] ) {
						$hooked[] = $hook_name;
					}
				}
			}
		}
		$this->assertSame( [], $hooked );
	}

	/**
	 * With Audience Management on, both parts of the UI are hooked.
	 */
	public function test_ui_is_on_with_audience_management() {
		$this->assertTrue( WooCommerce_My_Account::is_ui_v1_active() );
		WooCommerce_My_Account::load_ui();
		$this->assertNotFalse( has_filter( 'wc_get_template', [ 'Newspack\My_Account_UI_V1', 'wc_get_template' ] ) );
		$this->assertNotFalse( has_filter( 'validate_password_reset', [ 'Newspack\My_Account_UI_V1_Passwords', 'validate_password_reset' ] ) );
	}

	/**
	 * The UI, and the group page whose templates are part of it, are off without
	 * Audience Management and on an older My Account version.
	 */
	public function test_ui_is_off_without_audience_management_or_on_older_versions() {
		$this->assertTrue( Group_Subscription_MyAccount::is_group_page_available() );

		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		$this->assertFalse( WooCommerce_My_Account::is_ui_v1_active() );
		$this->assertFalse( Group_Subscription_MyAccount::is_group_page_available() );
		remove_all_filters( 'newspack_reader_activation_enabled' );

		add_filter( 'newspack_my_account_version', fn() => '0.0.0' );
		$this->assertFalse( WooCommerce_My_Account::is_ui_v1_active() );
		$this->assertFalse( Group_Subscription_MyAccount::is_group_page_available() );
	}

	/**
	 * WooCommerce_My_Account loads the UI on `init` with Audience Management on, and
	 * leaves it alone with it off.
	 */
	public function test_ui_loads_on_init_only_with_audience_management() {
		$load_ui = [ WooCommerce_My_Account::class, 'load_ui' ];
		remove_action( 'init', $load_ui );

		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		WooCommerce_My_Account::init();
		$this->assertFalse( has_action( 'init', $load_ui ) );
		remove_all_filters( 'newspack_reader_activation_enabled' );

		WooCommerce_My_Account::init();
		$this->assertSame( 10, has_action( 'init', $load_ui ) );
	}
}
