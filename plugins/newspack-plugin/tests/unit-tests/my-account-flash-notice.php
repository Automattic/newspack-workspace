<?php
/**
 * Tests for My Account flash notices.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account;
use Newspack\My_Account_Flash_Notice;
use Newspack\WooCommerce_My_Account;

/**
 * Test that My Account only shows messages the server stored.
 */
class Newspack_Test_My_Account_Flash_Notice extends WP_UnitTestCase {
	/**
	 * Reset the request and notices.
	 */
	public function tear_down() {
		$_GET = [];
		unset( $GLOBALS['wc_mock_notices'] );
		delete_option( My_Account::PAGE_ID_OPTION );
		delete_option( 'woocommerce_myaccount_page_id' );
		parent::tear_down();
	}

	/**
	 * Point the request at the account page.
	 *
	 * @param array $query Query args to add to the page URL.
	 */
	private function go_to_account_page( $query = [] ) {
		$page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		update_option( My_Account::PAGE_ID_OPTION, $page_id );
		update_option( 'woocommerce_myaccount_page_id', $page_id );
		$this->go_to( add_query_arg( $query, get_permalink( $page_id ) ) );
	}

	/**
	 * Notice messages queued so far, through WooCommerce or Newspack UI.
	 *
	 * @return string[]
	 */
	private function shown_messages() {
		if ( function_exists( 'wc_add_notice' ) ) {
			return array_column( $GLOBALS['wc_mock_notices'] ?? [], 'notice' );
		}
		$property = new ReflectionProperty( \Newspack\Newspack_UI::class, 'notices' );
		$property->setAccessible( true );
		return array_values( array_column( $property->getValue(), 'message' ) );
	}

	/**
	 * Run the handler the active shell uses to show a message from the URL.
	 *
	 * @param array $query Query args on the account page URL.
	 */
	private function show_notice_from_url( $query ) {
		$this->go_to_account_page( $query );
		if ( My_Account::woocommerce_owns_shell() ) {
			WooCommerce_My_Account::handle_messages();
		} else {
			My_Account::maybe_display_notice();
		}
	}

	/**
	 * A message written into the link shows nothing.
	 */
	public function test_crafted_message_shows_nothing() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->show_notice_from_url(
			[
				'message'    => 'Your account is locked. Call 555-0100.',
				'is_error'   => '1',
				'is_success' => '1',
			]
		);
		$this->assertSame( [], $this->shown_messages() );
		$this->assertNull( My_Account_Flash_Notice::get_current() );
	}

	/**
	 * An unknown or malformed token shows nothing.
	 */
	public function test_unknown_token_shows_nothing() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		foreach ( [ 'abcdef0123456789abcd', 'Anything you like', [ 'a' ], '' ] as $token ) {
			$_GET = [ My_Account_Flash_Notice::QUERY_ARG => $token ];
			$this->assertNull( My_Account_Flash_Notice::get_current() );
		}
	}

	/**
	 * A stored message shows once, as stored.
	 */
	public function test_stored_message_shows_once() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$args = My_Account_Flash_Notice::query_args( 'Check your email for a link to set a new password.', 'error' );
		$this->assertSame( [ My_Account_Flash_Notice::QUERY_ARG ], array_keys( $args ) );
		$this->assertStringNotContainsString( 'password', implode( '', $args ) );

		$this->show_notice_from_url( $args );
		$this->assertSame( [ 'Check your email for a link to set a new password.' ], $this->shown_messages() );
		$this->assertSame( 'error', My_Account_Flash_Notice::get_current()['type'] );

		$this->assertNull( $this->read_in_new_request( $args ) );
	}

	/**
	 * Read the notice as a later request would, after the first read consumed it.
	 *
	 * @param array $args Query args.
	 * @return array|null
	 */
	private function read_in_new_request( $args ) {
		$reflection = new ReflectionProperty( My_Account_Flash_Notice::class, 'read' );
		$reflection->setAccessible( true );
		$reflection->setValue( null, [] );
		$_GET = $args;
		return My_Account_Flash_Notice::get_current();
	}

	/**
	 * Another reader's token shows nothing, and markup is stripped.
	 */
	public function test_token_belongs_to_its_reader_and_is_plain_text() {
		$owner = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $owner );
		$args = My_Account_Flash_Notice::query_args( 'Saved <a href="https://example.test">click</a>.', 'success' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertNull( $this->read_in_new_request( $args ) );

		wp_set_current_user( $owner );
		$this->assertSame( 'Saved click.', $this->read_in_new_request( $args )['message'] );
	}

	/**
	 * A logged-out request stores nothing.
	 */
	public function test_logged_out_stores_nothing() {
		wp_set_current_user( 0 );
		$this->assertSame( [], My_Account_Flash_Notice::query_args( 'Hello', 'success' ) );
	}

	/**
	 * The author-account refusal redirects with a token that resolves to its message.
	 */
	public function test_producer_redirects_with_token() {
		if ( ! class_exists( 'Newspack\Guest_Contributor_Role' ) ) {
			$this->markTestSkipped( 'Guest contributor role is not loaded.' );
		}
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $user_id );
		get_userdata( $user_id )->add_cap( \Newspack\Guest_Contributor_Role::ASSIGNABLE_TO_POSTS_CAPABILITY_NAME );

		$captured = null;
		// phpcs:disable WordPressVIPMinimum.Hooks.AlwaysReturnInFilter.TerminatingInsteadOfReturn
		add_filter(
			'wp_redirect',
			function ( $location ) use ( &$captured ) {
				$captured = $location;
				throw new RuntimeException( 'redirected' );
			}
		);
		// phpcs:enable
		try {
			\Newspack\Guest_Contributor_Role::before_delete_account( $user_id );
		} catch ( RuntimeException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
		}
		$this->assertNotNull( $captured );
		parse_str( (string) wp_parse_url( $captured, PHP_URL_QUERY ), $query );
		$this->assertArrayNotHasKey( 'message', $query );
		$this->assertArrayHasKey( My_Account_Flash_Notice::QUERY_ARG, $query );

		$notice = $this->read_in_new_request( $query );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertStringContainsString( 'Please contact a site adminstrator', $notice['message'] );
	}
}
