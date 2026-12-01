<?php
/**
 * Tests for the My Account drawer.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account;
use Newspack\My_Account_Drawer;

/**
 * The drawer renders only for a signed-in reader, with their own name, the My
 * Account pages and sign out.
 */
class Newspack_Test_My_Account_Drawer extends WP_UnitTestCase {
	/**
	 * Native account page, for sites without WooCommerce.
	 *
	 * @var int
	 */
	private $account_page_id = 0;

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
		$this->assertStringContainsString( '<h2>Avery</h2>', $html );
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
	 * The drawer greets the reader by first name, else a display name they chose, else
	 * their email address, rather than a name generated from it.
	 */
	public function test_reader_name_falls_back_to_email() {
		$reader = $this->sign_in_reader( [ 'first_name' => 'Avery' ] );
		$this->assertSame( 'Avery', My_Account_Drawer::get_reader_name( $reader ) );

		update_user_meta( $reader->ID, 'first_name', '' );
		$this->assertSame( 'Avery Reader', My_Account_Drawer::get_reader_name( get_userdata( $reader->ID ) ) );

		wp_update_user(
			[
				'ID'           => $reader->ID,
				'display_name' => 'reader',
			]
		);
		$this->assertSame( 'reader@example.test', My_Account_Drawer::get_reader_name( get_userdata( $reader->ID ) ) );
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
