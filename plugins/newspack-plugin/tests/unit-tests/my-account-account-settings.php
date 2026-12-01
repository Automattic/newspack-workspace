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
	 * WooCommerce's notice for a saved account form is replaced; other notices are
	 * left alone. The filter is only hooked with Audience Management on, whose
	 * Account settings form saves the profile alone.
	 */
	public function test_account_saved_notice_names_the_profile() {
		$this->assertSame( 'Profile updated.', WooCommerce_My_Account::filter_account_saved_notice( 'Account details changed successfully.' ) );
		$this->assertSame( 'Address changed successfully.', WooCommerce_My_Account::filter_account_saved_notice( 'Address changed successfully.' ) );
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
	 * labels do, tied to the field a reader types in, unless a pending change
	 * has locked the field.
	 */
	public function test_required_markers_match_what_saving_requires() {
		$user = get_userdata( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		wp_set_current_user( $user->ID );
		$html = $this->render_template( $user );

		preg_match( '/<input[^>]*id="account_first_name"[^>]*>/', $html, $first_name );
		preg_match( '/<input[^>]*id="account_last_name"[^>]*>/', $html, $last_name );
		$this->assertStringNotContainsString( 'aria-required', $first_name[0] );
		$this->assertStringNotContainsString( 'aria-required', $last_name[0] );
		$this->assertStringContainsString(
			'<label for="newspack_account_email">Email address&nbsp;<span class="required" aria-hidden="true">*</span><span class="screen-reader-text">Required</span></label>',
			$html
		);
		preg_match( '/<input[^>]*id="newspack_account_email"[^>]*>/', $html, $email );
		$this->assertMatchesRegularExpression( '/\srequired\s/', $email[0] );
		$this->assertStringContainsString( 'aria-required="true"', $email[0] );

		update_user_meta(
			$user->ID,
			WooCommerce_My_Account::PENDING_EMAIL_CHANGE_TOKENS_META,
			[
				'from'    => $user->user_email,
				'email'   => 'new@example.test',
				'verify'  => 'verify-token',
				'cancel'  => 'cancel-token',
				'expires' => time() + HOUR_IN_SECONDS,
			]
		);
		$html = $this->render_template( $user );
		delete_user_meta( $user->ID, WooCommerce_My_Account::PENDING_EMAIL_CHANGE_TOKENS_META );
		$this->assertStringContainsString( '<label for="newspack_account_email">Email address</label>', $html, 'A pending change locks the field, so it is not marked required.' );
		preg_match( '/<input[^>]*id="newspack_account_email"[^>]*>/', $html, $email );
		$this->assertStringContainsString( 'disabled', $email[0] );
		$this->assertDoesNotMatchRegularExpression( '/\srequired\s/', $email[0] );
		$this->assertStringNotContainsString( 'aria-required', $email[0] );

		add_filter( 'newspack_email_change_enabled', '__return_false' );
		$html = $this->render_template( $user );
		remove_filter( 'newspack_email_change_enabled', '__return_false' );
		$this->assertStringContainsString( '<label for="account_email_display">Email address</label>', $html );
	}
}
