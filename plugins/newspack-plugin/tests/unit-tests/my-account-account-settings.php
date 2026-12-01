<?php
/**
 * Tests for the Account settings page: its name, its save notice and its form.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account;
use Newspack\WooCommerce_My_Account;

/**
 * Test the Account settings page.
 */
class Newspack_Test_My_Account_Account_Settings extends WP_UnitTestCase {
	/**
	 * Render the Account settings template for a user, without the whitespace
	 * between tags.
	 *
	 * @param WP_User $user User whose settings are shown.
	 *
	 * @return string
	 */
	private function render_template( WP_User $user ): string {
		ob_start();
		include NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/account-settings.php';
		return preg_replace( [ '/>\s+/', '/\s+</' ], [ '>', '<' ], ob_get_clean() );
	}

	/**
	 * The browser tab names the page as the menu and heading do.
	 */
	public function test_edit_account_title_matches_menu() {
		$this->assertSame( 'Account settings', apply_filters( 'woocommerce_endpoint_edit-account_title', 'Account details', 'edit-account', '' ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- WooCommerce's hook name.
	}

	/**
	 * WooCommerce's notice for a saved account form is replaced; other notices are left alone.
	 */
	public function test_account_saved_notice_names_the_profile() {
		$this->assertSame( 'Profile updated.', apply_filters( 'woocommerce_add_success', 'Account details changed successfully.' ) );
		$this->assertSame( 'Address changed successfully.', apply_filters( 'woocommerce_add_success', 'Address changed successfully.' ) );
		$this->assertSame( 'Profile updated.', My_Account::get_save_account_message() );
	}

	/**
	 * The native shell names the endpoint Account settings, in the menu and while
	 * the reader still has to verify their email.
	 */
	public function test_native_labels_say_account_settings() {
		$this->assertSame( 'Account settings', My_Account::get_endpoints()[ My_Account::ENDPOINT_EDIT_ACCOUNT ] );
		$this->assertSame( 'Account settings', My_Account::get_tabs()[ My_Account::ENDPOINT_EDIT_ACCOUNT ] );
	}

	/**
	 * First and last name are optional on save, so they are not announced as
	 * required; Email address is, and its label says so the way the password
	 * labels do, tied to the field a reader types in.
	 */
	public function test_required_markers_match_what_saving_requires() {
		$user = get_userdata( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		wp_set_current_user( $user->ID );
		$this->assertArrayNotHasKey( 'account_first_name', WooCommerce_My_Account::remove_required_fields( [] ) );
		$this->assertArrayNotHasKey( 'account_last_name', WooCommerce_My_Account::remove_required_fields( [] ) );
		$this->assertArrayHasKey( 'account_email', WooCommerce_My_Account::remove_required_fields( [] ) );

		$html = $this->render_template( $user );

		preg_match( '/<input[^>]*id="account_first_name"[^>]*>/', $html, $first_name );
		preg_match( '/<input[^>]*id="account_last_name"[^>]*>/', $html, $last_name );
		$this->assertStringNotContainsString( 'aria-required', $first_name[0] );
		$this->assertStringNotContainsString( 'aria-required', $last_name[0] );
		$this->assertStringContainsString(
			'<label for="newspack_account_email">Email address&nbsp;<span class="required" aria-hidden="true">*</span><span class="screen-reader-text">Required</span></label>',
			$html
		);

		add_filter( 'newspack_email_change_enabled', '__return_false' );
		$html = $this->render_template( $user );
		remove_filter( 'newspack_email_change_enabled', '__return_false' );
		$this->assertStringContainsString( '<label for="account_email_display">Email address</label>', $html );
	}
}
