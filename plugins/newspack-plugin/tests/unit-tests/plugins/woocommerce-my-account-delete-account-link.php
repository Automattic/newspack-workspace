<?php
/**
 * Tests for deleting an account from the link in the delete account email.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account_UI_V1;
use Newspack\Reader_Activation;
use Newspack\WooCommerce_My_Account;

/**
 * Test that the emailed link deletes the signed-in reader's account, once.
 *
 * @group My_Account_Delete_Account_Link
 */
class Newspack_Test_My_Account_Delete_Account_Link extends WP_UnitTestCase {

	/**
	 * The signed-in reader.
	 *
	 * @var int
	 */
	private $reader_id;

	/**
	 * Reader IDs whose deletion was announced.
	 *
	 * @var int[]
	 */
	private $deleted = [];

	/**
	 * Sign in a reader who has asked to delete their account.
	 */
	public function set_up() {
		parent::set_up();
		$this->deleted = [];
		remove_all_actions( 'newspack_after_delete_account' );
		add_action(
			'newspack_after_delete_account',
			function ( $user_id ) {
				$this->deleted[] = $user_id;
			}
		);
		$this->reader_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		update_user_meta( $this->reader_id, Reader_Activation::READER, true );
		wp_set_current_user( $this->reader_id );
		set_transient( 'np_reader_account_delete_' . $this->reader_id, 'valid-token', DAY_IN_SECONDS );
	}

	/**
	 * Clear the request and sign out.
	 */
	public function tear_down() {
		$_GET = [];
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Visit the link from the email.
	 *
	 * @param string|null $nonce Form nonce, or null for a valid one.
	 * @param string      $token Token.
	 */
	private function visit_link( $nonce = null, $token = 'valid-token' ) {
		$_GET = [
			WooCommerce_My_Account::DELETE_ACCOUNT_FORM => $nonce ?? wp_create_nonce( WooCommerce_My_Account::DELETE_ACCOUNT_FORM ),
			'token'                                     => $token,
		];
		WooCommerce_My_Account::handle_delete_account();
	}

	/**
	 * A valid link deletes the account and announces it.
	 */
	public function test_valid_link_deletes_the_account() {
		$this->visit_link();

		$this->assertFalse( get_userdata( $this->reader_id ) );
		$this->assertSame( [ $this->reader_id ], $this->deleted );
	}

	/**
	 * Once a link has deleted an account, its token is gone and it can't be used again.
	 */
	public function test_link_is_single_use() {
		$this->visit_link();
		$this->assertFalse( get_transient( 'np_reader_account_delete_' . $this->reader_id ) );

		wp_set_current_user( 0 );
		$this->visit_link();

		$this->assertSame( [ $this->reader_id ], $this->deleted );
	}

	/**
	 * A wrong or missing token deletes nothing and keeps the real one.
	 */
	public function test_wrong_token_deletes_nothing() {
		$this->visit_link( null, 'other-token' );
		$this->visit_link( null, '' );

		$this->assertNotFalse( get_userdata( $this->reader_id ) );
		$this->assertSame( [], $this->deleted );
		$this->assertSame( 'valid-token', get_transient( 'np_reader_account_delete_' . $this->reader_id ) );
	}

	/**
	 * Another reader's valid link can't delete this reader.
	 */
	public function test_another_readers_token_deletes_nothing() {
		$other_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		update_user_meta( $other_id, Reader_Activation::READER, true );
		set_transient( 'np_reader_account_delete_' . $other_id, 'their-token', DAY_IN_SECONDS );

		$this->visit_link( null, 'their-token' );

		$this->assertNotFalse( get_userdata( $this->reader_id ) );
		$this->assertNotFalse( get_userdata( $other_id ) );
		$this->assertSame( [], $this->deleted );
	}

	/**
	 * A bad nonce deletes nothing.
	 */
	public function test_bad_nonce_deletes_nothing() {
		$this->visit_link( 'badnonce' );

		$this->assertNotFalse( get_userdata( $this->reader_id ) );
		$this->assertSame( [], $this->deleted );
		$this->assertSame( 'valid-token', get_transient( 'np_reader_account_delete_' . $this->reader_id ) );
	}

	/**
	 * A visit while signed out does nothing.
	 */
	public function test_signed_out_visit_does_nothing() {
		$nonce = wp_create_nonce( WooCommerce_My_Account::DELETE_ACCOUNT_FORM );
		wp_set_current_user( 0 );

		$this->visit_link( $nonce );

		$this->assertNotFalse( get_userdata( $this->reader_id ) );
		$this->assertSame( [], $this->deleted );
		$this->assertSame( 'valid-token', get_transient( 'np_reader_account_delete_' . $this->reader_id ) );
	}

	/**
	 * Only readers can delete their account this way.
	 */
	public function test_non_reader_deletes_nothing() {
		delete_user_meta( $this->reader_id, Reader_Activation::READER );
		$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		set_transient( 'np_reader_account_delete_' . $admin_id, 'valid-token', DAY_IN_SECONDS );
		wp_set_current_user( $admin_id );

		$this->visit_link();

		$this->assertNotFalse( get_userdata( $admin_id ) );
		$this->assertSame( [], $this->deleted );
	}

	/**
	 * Deleting the account sends the reader to the homepage with the deleted notice.
	 */
	public function test_deleted_account_redirects_home_with_the_notice_flag() {
		$location = null;
		add_filter(
			'wp_redirect',
			function ( $url ) use ( &$location ) { // phpcs:ignore WordPressVIPMinimum.Hooks.AlwaysReturnInFilter.TerminatingInsteadOfReturn
				$location = $url;
				throw new \Exception( 'redirected' );
			}
		);

		try {
			My_Account_UI_V1::handle_after_delete_account();
		} catch ( \Exception $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}

		$this->assertSame( add_query_arg( WooCommerce_My_Account::AFTER_ACCOUNT_DELETION_PARAM, 1, home_url() ), $location );
	}

	/**
	 * A request whose email can't be sent returns an error and leaves no live token.
	 */
	public function test_failed_send_returns_an_error_and_no_token() {
		add_filter( 'pre_wp_mail', '__return_false' );
		$request = new WP_REST_Request( 'POST', '/newspack/v1/delete-account' );
		$request->set_body( wp_json_encode( [ 'user_id' => $this->reader_id ] ) );

		$result = WooCommerce_My_Account::api_request_delete_account( $request );

		$this->assertWPError( $result );
		$this->assertFalse( get_transient( 'np_reader_account_delete_' . $this->reader_id ) );
	}
}
