<?php
/**
 * Tests the replies the My Account photo form gets when it is sent with fetch.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account_Avatar;

/**
 * Test My_Account_Avatar::handle_request(), which ends in wp_send_json(). Run
 * through WP_Ajax_UnitTestCase so its die is caught instead of ending the run.
 */
class Newspack_Test_My_Account_Avatar_Requests extends WP_Ajax_UnitTestCase {
	/**
	 * Clean up after each test.
	 */
	public function tear_down() {
		unset( $_SERVER['HTTP_ACCEPT'] );
		$_POST = [];
		parent::tear_down();
	}

	/**
	 * Run the form handler and return its decoded JSON reply.
	 *
	 * @return array|null Decoded reply, or null when it printed nothing.
	 */
	private function handle_request(): ?array {
		$this->_last_response = '';
		$buffer_level         = ob_get_level();
		try {
			My_Account_Avatar::handle_request();
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e );
		} catch ( WPDieException $e ) {
			unset( $e );
		}
		while ( ob_get_level() < $buffer_level ) {
			ob_start();
		}
		return '' === $this->_last_response ? null : json_decode( $this->_last_response, true );
	}

	/**
	 * A photo form sent with fetch after the reader signed out gets an error
	 * telling them to reload, rather than the page's HTML.
	 */
	public function test_signed_out_fetch_is_told_to_reload() {
		wp_set_current_user( 0 );
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		$_POST                  = [
			'action'                        => My_Account_Avatar::ACTION,
			My_Account_Avatar::SUBMIT_FIELD => 'remove',
		];

		$reply = $this->handle_request();

		$this->assertIsArray( $reply );
		$this->assertFalse( $reply['success'] );
		$this->assertSame( My_Account_Avatar::get_error_message( 'expired' ), $reply['message'] );
	}

	/**
	 * Without fetch, a signed-out post and another form's post are left to the
	 * rest of the page, as before.
	 */
	public function test_other_requests_are_left_alone() {
		wp_set_current_user( 0 );
		$_POST = [ 'action' => My_Account_Avatar::ACTION ];
		$this->assertNull( $this->handle_request() );

		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		$_POST                  = [ 'action' => 'save_account_details' ];
		$this->assertNull( $this->handle_request() );
	}
}
