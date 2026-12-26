<?php
/**
 * Tests for deleting an account from the link in the delete account email.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account;
use Newspack\My_Account_UI_V1;
use Newspack\Newspack_UI;
use Newspack\Reader_Activation;
use Newspack\WooCommerce_My_Account;

// phpcs:disable WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the tests stand in for the browser's cookie.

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
		$_GET    = [];
		$_COOKIE = [];
		$notices = new ReflectionProperty( Newspack_UI::class, 'notices' );
		$notices->setValue( null, [] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Visit the link from the email.
	 *
	 * @param string $token Token.
	 * @param string $flag  Value of the parameter that marks the link; any value marks it.
	 *
	 * @return string|null Where the visit redirected to, or null if it did not redirect.
	 */
	private function visit_link( $token = 'valid-token', $flag = '1' ) {
		$_GET                   = [
			WooCommerce_My_Account::DELETE_ACCOUNT_FORM => $flag,
			'token'                                     => $token,
		];
		$_SERVER['REQUEST_URI'] = '/my-account/edit-account/?' . http_build_query( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return $this->visit();
	}

	/**
	 * Visit a page, running the deletion handler.
	 *
	 * @return string|null Where the visit redirected to, or null if it did not redirect.
	 */
	private function visit() {
		$location = null;
		remove_all_filters( 'wp_redirect' );
		add_filter(
			'wp_redirect',
			function ( $url ) use ( &$location ) { // phpcs:ignore WordPressVIPMinimum.Hooks.AlwaysReturnInFilter.TerminatingInsteadOfReturn
				$location = $url;
				throw new \Exception( 'redirected' );
			}
		);
		try {
			WooCommerce_My_Account::handle_delete_account();
		} catch ( \Exception $e ) {
			unset( $e );
		}
		return $location;
	}

	/**
	 * Assert a refused link redirected to the same page without the link's parameters.
	 *
	 * @param string|null $location Where the visit redirected to.
	 */
	private function assert_redirected_without_link( $location ) {
		$this->assertSame( '/my-account/edit-account/', $location );
	}

	/**
	 * Load My Account, on the account page the plugin keeps when WooCommerce doesn't
	 * own the shell.
	 */
	private function open_account_page() {
		$page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		update_option( My_Account::PAGE_ID_OPTION, $page_id );
		$this->go_to( get_permalink( $page_id ) );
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
	 * A valid link ends on the homepage with the deleted notice flag.
	 */
	public function test_valid_link_ends_on_the_homepage_with_the_notice_flag() {
		add_action( 'newspack_after_delete_account', [ My_Account_UI_V1::class, 'handle_after_delete_account' ] );

		$location = $this->visit_link();

		$this->assertSame( add_query_arg( WooCommerce_My_Account::AFTER_ACCOUNT_DELETION_PARAM, 1, home_url() ), $location );
	}

	/**
	 * The token is used up by the visit that deletes the account.
	 */
	public function test_valid_link_consumes_the_token() {
		$this->visit_link();

		$this->assertFalse( get_transient( 'np_reader_account_delete_' . $this->reader_id ) );
	}

	/**
	 * A wrong or missing token deletes nothing, keeps the real one, and drops the link from the URL.
	 */
	public function test_wrong_token_deletes_nothing() {
		$this->assert_redirected_without_link( $this->visit_link( 'other-token' ) );
		$this->assert_redirected_without_link( $this->visit_link( '' ) );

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

		$this->assert_redirected_without_link( $this->visit_link( 'their-token' ) );

		$this->assertNotFalse( get_userdata( $this->reader_id ) );
		$this->assertNotFalse( get_userdata( $other_id ) );
		$this->assertSame( [], $this->deleted );
	}

	/**
	 * The link needs no session: opened in another browser, or from an email sent
	 * with an older link that carries a nonce, it deletes the account.
	 */
	public function test_link_works_outside_the_session_that_asked_for_it() {
		$this->visit_link( 'valid-token', 'nonce-from-another-session' );

		$this->assertFalse( get_userdata( $this->reader_id ) );
		$this->assertSame( [ $this->reader_id ], $this->deleted );
	}

	/**
	 * A visit while signed out deletes nothing, sends the reader to sign in with the
	 * link's token out of the URL, and keeps the token for after they sign in.
	 */
	public function test_signed_out_visit_keeps_the_token_through_sign_in() {
		wp_set_current_user( 0 );

		$location = $this->visit_link();

		$this->assertStringNotContainsString( 'token', (string) $location );
		$this->assertStringContainsString( WooCommerce_My_Account::DELETE_ACCOUNT_SIGN_IN_PARAM . '=1', (string) $location );
		$this->assertNotFalse( get_userdata( $this->reader_id ) );
		$this->assertSame( [], $this->deleted );
		$this->assertSame( 'valid-token', get_transient( 'np_reader_account_delete_' . $this->reader_id ) );
		$this->assertSame( 'valid-token', $_COOKIE[ WooCommerce_My_Account::DELETE_ACCOUNT_COOKIE ] ?? null );
	}

	/**
	 * The page the reader signs in on tells them that signing in finishes deleting their
	 * account; signed in, it doesn't.
	 */
	public function test_sign_in_page_says_signing_in_finishes_the_deletion() {
		$_GET = [ WooCommerce_My_Account::DELETE_ACCOUNT_SIGN_IN_PARAM => '1' ];
		WooCommerce_My_Account::add_delete_account_sign_in_notice();
		$this->assertStringNotContainsString( 'finish deleting', $this->printed_notices() );

		wp_set_current_user( 0 );
		WooCommerce_My_Account::add_delete_account_sign_in_notice();
		$this->assertStringContainsString( 'Sign in to finish deleting your account.', $this->printed_notices() );
	}

	/**
	 * The snackbar notices the page prints.
	 *
	 * @return string
	 */
	private function printed_notices() {
		ob_start();
		Newspack_UI::print_notices();
		return ob_get_clean();
	}

	/**
	 * Two requests that both read the token can delete the account only once: the one
	 * that removes the token wins.
	 */
	public function test_token_is_claimed_once() {
		$transient_key = 'np_reader_account_delete_' . $this->reader_id;
		delete_transient( $transient_key );
		add_filter( 'pre_transient_' . $transient_key, fn() => 'valid-token' );

		$this->visit_link();

		$this->assertNotFalse( get_userdata( $this->reader_id ) );
		$this->assertSame( [], $this->deleted );
	}

	/**
	 * Once signed in, the reader's next My Account page deletes the account with the
	 * kept token, and uses it up.
	 */
	public function test_signing_in_after_the_link_deletes_the_account() {
		$_COOKIE[ WooCommerce_My_Account::DELETE_ACCOUNT_COOKIE ] = 'valid-token';
		$this->open_account_page();

		$this->visit();

		$this->assertFalse( get_userdata( $this->reader_id ) );
		$this->assertSame( [ $this->reader_id ], $this->deleted );
		$this->assertArrayNotHasKey( WooCommerce_My_Account::DELETE_ACCOUNT_COOKIE, $_COOKIE );
	}

	/**
	 * A kept token acts only on My Account, only for the reader it belongs to, and is
	 * dropped once tried.
	 */
	public function test_kept_token_deletes_only_its_owner_on_my_account() {
		$_COOKIE[ WooCommerce_My_Account::DELETE_ACCOUNT_COOKIE ] = 'valid-token';
		$this->assertNull( $this->visit(), 'Not on My Account.' );
		$this->assertNotFalse( get_userdata( $this->reader_id ) );

		$other_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		update_user_meta( $other_id, Reader_Activation::READER, true );
		wp_set_current_user( $other_id );
		$this->open_account_page();

		$this->assertNotNull( $this->visit() );
		$this->assertNotFalse( get_userdata( $this->reader_id ) );
		$this->assertNotFalse( get_userdata( $other_id ) );
		$this->assertSame( [], $this->deleted );
		$this->assertArrayNotHasKey( WooCommerce_My_Account::DELETE_ACCOUNT_COOKIE, $_COOKIE );
	}

	/**
	 * A signed-out visit to My Account without the link keeps nothing.
	 */
	public function test_signed_out_visit_without_the_link_keeps_nothing() {
		wp_set_current_user( 0 );
		$this->open_account_page();

		$this->assertNull( $this->visit() );
		$this->assertArrayNotHasKey( WooCommerce_My_Account::DELETE_ACCOUNT_COOKIE, $_COOKIE );
	}

	/**
	 * Only readers can delete their account this way.
	 */
	public function test_non_reader_deletes_nothing() {
		$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		set_transient( 'np_reader_account_delete_' . $admin_id, 'valid-token', DAY_IN_SECONDS );
		wp_set_current_user( $admin_id );

		$this->visit_link();

		$this->assertNotFalse( get_userdata( $admin_id ) );
		$this->assertSame( [], $this->deleted );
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
