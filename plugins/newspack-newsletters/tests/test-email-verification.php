<?php
/**
 * Tests the email verification link.
 *
 * @package Newspack_Newsletters
 */

/**
 * The verification link checks its token against a per-user transient whose
 * name is keyed by an HMAC of the email address.
 */
class Email_Verification_Test extends WP_UnitTestCase {

	/**
	 * Reader whose email is being verified.
	 *
	 * @var WP_User
	 */
	private $reader;

	/**
	 * Log a reader in and stop each request at its final redirect, since that
	 * is followed by `exit`.
	 */
	public function set_up() {
		parent::set_up();
		$this->reader = self::factory()->user->create_and_get( [ 'user_email' => 'reader@example.test' ] );
		wp_set_current_user( $this->reader->ID );
		add_filter(
			'wp_redirect',
			function () { // phpcs:ignore WordPressVIPMinimum.Hooks.AlwaysReturnInFilter.TerminatingInsteadOfReturn -- Stops the test before the `exit` that follows the redirect.
				throw new Exception( 'redirected' );
			}
		);
	}

	/**
	 * Clean up request globals.
	 */
	public function tear_down() {
		unset(
			$_GET[ Newspack_Newsletters_Subscription::EMAIL_VERIFIED_CONFIRM ],
			$_GET[ Newspack_Newsletters_Subscription::EMAIL_VERIFIED_REQUEST ],
			$_GET['token']
		);
		parent::tear_down();
	}

	/**
	 * Transient names a link can be stored under: the HMAC-SHA256 form new
	 * links use, and the legacy HMAC-MD5 form.
	 */
	public function transient_hash_algorithms() {
		return [
			'current (sha256)' => [ 'sha256' ],
			'legacy (md5)'     => [ 'md5' ],
		];
	}

	/**
	 * A link verifies whichever of the two names its transient is stored under.
	 *
	 * @dataProvider transient_hash_algorithms
	 *
	 * @param string $algo Hash algorithm of the stored transient name.
	 */
	public function test_link_verifies_email( $algo ) {
		$transient_key = sprintf( 'newspack_newsletters_email_verification_%d_%s', $this->reader->ID, wp_hash( $this->reader->user_email, 'auth', $algo ) );
		set_transient( $transient_key, 'the-token', DAY_IN_SECONDS );
		$_GET[ Newspack_Newsletters_Subscription::EMAIL_VERIFIED_CONFIRM ] = wp_create_nonce( Newspack_Newsletters_Subscription::EMAIL_VERIFIED_CONFIRM );
		$_GET['token'] = 'the-token';

		try {
			Newspack_Newsletters_Subscription::process_email_verification();
			$this->fail( 'Expected the verification to redirect.' );
		} catch ( Exception $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}

		$this->assertTrue( Newspack_Newsletters_Subscription::is_email_verified( $this->reader->ID ) );
		$this->assertFalse( get_transient( $transient_key ), 'The link is single-use.' );
	}

	/**
	 * Requesting a link stores its token under the HMAC-SHA256 name.
	 */
	public function test_requested_link_is_stored_under_sha256_name() {
		$_GET[ Newspack_Newsletters_Subscription::EMAIL_VERIFIED_REQUEST ] = wp_create_nonce( Newspack_Newsletters_Subscription::EMAIL_VERIFIED_REQUEST );

		try {
			Newspack_Newsletters_Subscription::process_email_verification_request();
			$this->fail( 'Expected the request to redirect.' );
		} catch ( Exception $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}

		$this->assertNotEmpty( get_transient( sprintf( 'newspack_newsletters_email_verification_%d_%s', $this->reader->ID, wp_hash( $this->reader->user_email, 'auth', 'sha256' ) ) ) );
	}
}
