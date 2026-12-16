<?php
/**
 * Tests the Reader Registration Block server-side form handler (process_form).
 *
 * @package Newspack\Tests
 */

use Newspack\Reader_Activation;

require_once __DIR__ . '/../mocks/filter-input-post-mock.php';

/**
 * Test the Reader Registration Block's process_form() branching.
 *
 * The process_form() handler reads request data via filter_input( INPUT_POST, ... )
 * and responds via wp_send_json(); it is exercised through WP_Ajax_UnitTestCase so
 * the die/JSON handlers are captured rather than terminating the process.
 *
 * @group reader-registration-block
 */
class Newspack_Test_Reader_Registration_Block extends WP_Ajax_UnitTestCase {

	/**
	 * Set up each test.
	 */
	public function set_up() {
		parent::set_up();
		// register_reader() refuses to run while logged in with $authenticate = true,
		// which process_form() uses; ensure a logged-out visitor.
		wp_set_current_user( 0 );
		// send_form_response() only emits JSON when the request looks like a JSON request.
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
	}

	/**
	 * Clean up after each test.
	 */
	public function tear_down() {
		unset( $_SERVER['HTTP_ACCEPT'] );
		unset( $_POST['newspack_reader_registration'], $_POST['npe'], $_POST['email'] );
		parent::tear_down();
	}

	/**
	 * Invoke process_form() for the given email and capture the JSON response.
	 *
	 * The handler ends in wp_send_json(), which echoes JSON then calls wp_die();
	 * WP_Ajax_UnitTestCase's die handler throws and drains the output buffer into
	 * $this->_last_response.
	 *
	 * @param string $email Email to submit via the `npe` field.
	 * @return array Decoded JSON response body, or [] if none.
	 */
	private function submit_registration( $email ) {
		$_POST['newspack_reader_registration'] = 'newspack_reader_registration';
		$_POST['npe']                          = $email;

		$this->_last_response = '';
		try {
			\Newspack\Blocks\ReaderRegistration\process_form();
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e );
		} catch ( WPDieException $e ) {
			unset( $e );
		}
		// WP_Ajax_UnitTestCase's die handler closed the buffer it opened in set_up;
		// reopen one so tear_down's buffer level matches (PHPUnit flags mismatches as risky).
		ob_start();

		$decoded = json_decode( $this->_last_response, true );
		return is_array( $decoded ) ? $decoded : [];
	}

	/**
	 * A non-reader account email returns the auth-modal "Account not found." error,
	 * instead of a silent success response.
	 */
	public function test_non_reader_email_returns_account_not_found() {
		$admin_email = 'admin-nonreader@example.com';
		$admin_id    = $this->factory()->user->create(
			[
				'role'       => 'administrator',
				'user_email' => $admin_email,
			]
		);

		$response = $this->submit_registration( $admin_email );

		$this->assertSame( 'Account not found.', $response['message'] );

		wp_delete_user( $admin_id );
	}

	/**
	 * An existing reader account is not treated as "Account not found"; it hands off to
	 * the auth flow (existing_user with an action), so no error message is surfaced.
	 */
	public function test_existing_reader_email_is_not_account_not_found() {
		$reader_email = 'existing-reader@example.com';
		$reader_id    = Reader_Activation::register_reader( $reader_email, 'Existing Reader', false );

		$response = $this->submit_registration( $reader_email );

		$this->assertNotSame( 'Account not found.', $response['message'] ?? '' );
		$this->assertNotEmpty( $response['data']['existing_user'] );
		$this->assertArrayHasKey( 'action', $response['data'] );

		wp_delete_user( $reader_id );
	}

	/**
	 * A brand-new email creates a reader and returns an authenticated success response
	 * (no "Account not found." error).
	 */
	public function test_new_email_registers_successfully() {
		$new_email = 'brand-new-reader@example.com';

		$response = $this->submit_registration( $new_email );

		$this->assertNotSame( 'Account not found.', $response['message'] ?? '' );
		$this->assertNotEmpty( $response['data']['authenticated'] );
		$this->assertEmpty( $response['data']['existing_user'] );

		$user = get_user_by( 'email', $new_email );
		$this->assertInstanceOf( \WP_User::class, $user );
		wp_delete_user( $user->ID );
	}

	/**
	 * Render the block for a request that carries the given query args.
	 *
	 * @param array $query Query args.
	 * @return string Block HTML.
	 */
	private function render_with_query( $query ) {
		$this->go_to( add_query_arg( $query, home_url( '/' ) ) );
		return \Newspack\Blocks\ReaderRegistration\render_block( [], '' );
	}

	/**
	 * Text written into the link is never shown.
	 */
	public function test_crafted_message_in_url_is_not_shown() {
		add_filter( 'newspack_reader_activation_enabled', '__return_true' );
		$html = $this->render_with_query(
			[
				'newspack_reader' => '0',
				'message'         => 'Your account is locked. Call 555-0100.',
			]
		);
		$this->assertNotSame( '', $html );
		$this->assertStringNotContainsString( 'Call 555-0100', $html );
		remove_filter( 'newspack_reader_activation_enabled', '__return_true' );
	}

	/**
	 * The form submits by POST, so a reader whose browser ran no script sends
	 * their email in the request body, which is where process_form() reads it.
	 * Without the attribute the browser falls back to GET and the email goes
	 * into the address bar, where the handler never sees it.
	 */
	public function test_form_submits_by_post() {
		add_filter( 'newspack_reader_activation_enabled', '__return_true' );
		$rendered = \Newspack\Blocks\ReaderRegistration\render_block( [], '' );
		remove_filter( 'newspack_reader_activation_enabled', '__return_true' );

		$this->assertStringContainsString( '<form', $rendered );
		$this->assertMatchesRegularExpression( '/<form[^>]*method="post"/', $rendered );
	}

	/**
	 * A reader who already has an account and submits with no script is answered,
	 * and the page that answer lands on keeps the form.
	 *
	 * Two things are pinned. `send_form_response()` answers a native POST at all:
	 * held to GET again, such a reader gets an empty reply, because no script is
	 * there to read the JSON. And `render_block()` reads `existing_user` off that
	 * redirect: without it the page swaps the form for "your account was created"
	 * while the reader is signed out and the gate stays up.
	 *
	 * `set_up()` makes every other case in this file look like a JSON request, so
	 * the header is cleared here. The redirect branch ends in `exit`, so a
	 * `wp_redirect` filter takes the location and throws in its place.
	 */
	public function test_post_submit_by_existing_reader_keeps_the_form() {
		$reader_email = 'post-existing-reader@example.com';
		$reader_id    = Reader_Activation::register_reader( $reader_email, 'Existing Reader', false );
		wp_set_current_user( 0 );

		unset( $_SERVER['HTTP_ACCEPT'] );
		// Saved and handed back untouched, so there is nothing to sanitize: this
		// test sets the value it later restores. REQUEST_METHOD goes back as it
		// was because the rest of the process shares it: a later case that reads
		// an absent one errors out.
		$previous_method           = $_SERVER['REQUEST_METHOD'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$_SERVER['REQUEST_METHOD'] = 'POST';

		$location = '';
		$capture  = function ( $target ) use ( &$location ) {
			$location = $target;
			throw new WPDieException( 'redirected' );
		};
		add_filter( 'wp_redirect', $capture );

		$_POST['newspack_reader_registration'] = 'newspack_reader_registration';
		$_POST['npe']                          = $reader_email;
		try {
			\Newspack\Blocks\ReaderRegistration\process_form();
		} catch ( WPDieException $e ) {
			unset( $e );
		} finally {
			remove_filter( 'wp_redirect', $capture );
			if ( null === $previous_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $previous_method;
			}
		}

		$this->assertNotSame( '', $location, 'a submit with no script has to be answered with a redirect' );
		$this->assertStringContainsString( 'newspack_reader=1', $location );
		$this->assertStringContainsString( 'existing_user=1', $location, 'the page needs to know no account was created' );

		// The page that redirect lands on.
		add_filter( 'newspack_reader_activation_enabled', '__return_true' );
		$rendered = $this->render_with_query(
			[
				'newspack_reader' => '1',
				'existing_user'   => '1',
			]
		);
		remove_filter( 'newspack_reader_activation_enabled', '__return_true' );

		$this->assertMatchesRegularExpression( '/<form[^>]*method="post"/', $rendered, 'the reader still needs a way on' );
		// The success copy is in the markup either way: the form carries a hidden
		// copy of that box for its own script to reveal. What must stay away is the
		// box the `$registered` branch prints in place of the form.
		$this->assertStringNotContainsString(
			'<div class="newspack-ui__box newspack-ui__box--success newspack-ui__box--text-center">',
			$rendered,
			'nobody was signed in, so the page must not report a new account'
		);
		$this->assertStringContainsString( 'already have an account', $rendered );

		wp_delete_user( $reader_id );
	}
}
