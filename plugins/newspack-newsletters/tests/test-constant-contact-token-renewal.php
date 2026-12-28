<?php
/**
 * Tests for renewing the Constant Contact access token.
 *
 * @package Newspack_Newsletters
 */

/**
 * An expired Constant Contact access token is renewed before it is used.
 */
class Test_Constant_Contact_Token_Renewal extends WP_UnitTestCase {

	const ACCESS_TOKEN_OPTION  = 'newspack_newsletters_constant_contact_api_access_token';
	const REFRESH_TOKEN_OPTION = 'newspack_newsletters_constant_contact_api_refresh_token';
	const LOCK_OPTION          = 'newspack_newsletters_constant_contact_token_renewal_lock';

	/**
	 * Token endpoint URLs requested during a test.
	 *
	 * @var string[]
	 */
	private $token_requests = [];

	/**
	 * Authorization headers sent to the Constant Contact API during a test.
	 *
	 * @var string[]
	 */
	private $api_authorizations = [];

	/**
	 * Body the mocked token endpoint responds with, or an error for a failed connection.
	 *
	 * @var array|WP_Error
	 */
	private $token_response = [];

	/**
	 * Start each test with an expired access token and a refresh token.
	 */
	public function set_up() {
		parent::set_up();
		// Set the keys first: changing them clears the stored tokens.
		update_option( 'newspack_newsletters_constant_contact_api_key', 'test-key' );
		update_option( 'newspack_newsletters_constant_contact_api_secret', 'test-secret' );
		update_option( self::ACCESS_TOKEN_OPTION, self::make_token( time() - HOUR_IN_SECONDS ) );
		update_option( self::REFRESH_TOKEN_OPTION, 'old-refresh-token' );

		$this->token_requests     = [];
		$this->api_authorizations = [];
		$this->token_response     = [
			'access_token'  => self::make_token( time() + DAY_IN_SECONDS ),
			'refresh_token' => 'new-refresh-token',
		];
		add_filter( 'pre_http_request', [ $this, 'mock_http' ], 10, 3 );
	}

	/**
	 * Build an unsigned access token in the shape Constant Contact issues.
	 *
	 * @param int      $expires Expiry timestamp.
	 * @param string[] $scopes  Granted scopes.
	 *
	 * @return string
	 */
	private static function make_token( $expires, $scopes = [ 'offline_access', 'account_read', 'contact_data', 'campaign_data' ] ) {
		$payload = [
			'exp' => $expires,
			'scp' => $scopes,
		];
		return 'header.' . base64_encode( wp_json_encode( $payload ) ) . '.signature'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Mock the Constant Contact token endpoint and API.
	 *
	 * @param false|array $response Short-circuit response.
	 * @param array       $args     Request arguments.
	 * @param string      $url      Request URL.
	 *
	 * @return false|array|WP_Error
	 */
	public function mock_http( $response, $args, $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( 'authz.constantcontact.com' === $host ) {
			$this->token_requests[] = $url;
			if ( is_wp_error( $this->token_response ) ) {
				return $this->token_response;
			}
			$body = $this->token_response;
		} elseif ( 'api.cc.email' === $host ) {
			$this->api_authorizations[] = $args['headers']['Authorization'];
			$body                       = [ 'contacts' => [] ];
		} else {
			return $response;
		}
		return [
			'headers'  => [],
			'body'     => wp_json_encode( $body ),
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
		];
	}

	/**
	 * Get a provider with no state from earlier calls, as a new request would.
	 *
	 * @return Newspack_Newsletters_Constant_Contact
	 */
	private static function new_request() {
		return Newspack_Newsletters_Constant_Contact::instance();
	}

	/**
	 * Hold the renewal lock, as another request that is renewing would.
	 *
	 * @param int $since Timestamp the lock was taken at.
	 */
	private static function hold_lock( $since ) {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->options,
			[
				'option_name'  => self::LOCK_OPTION,
				'option_value' => $since,
				'autoload'     => 'off',
			]
		);
	}

	/**
	 * A contact lookup, the first call a signup makes, sends the renewed token.
	 */
	public function test_contact_lookup_sends_renewed_token() {
		self::new_request()->get_contact_data( 'reader@example.com' );

		$this->assertCount( 1, $this->token_requests );
		$this->assertStringContainsString( 'refresh_token=old-refresh-token', $this->token_requests[0] );
		$this->assertSame( [ 'Bearer ' . $this->token_response['access_token'] ], $this->api_authorizations );
		$this->assertSame( $this->token_response['access_token'], get_option( self::ACCESS_TOKEN_OPTION ) );
		$this->assertSame( 'new-refresh-token', get_option( self::REFRESH_TOKEN_OPTION ) );
	}

	/**
	 * The connection check that guards campaign syncs and sends renews too.
	 */
	public function test_connection_check_renews_expired_token() {
		$this->assertTrue( self::new_request()->has_valid_connection() );
	}

	/**
	 * The stored value the bug report uses to simulate an expired token.
	 */
	public function test_unreadable_token_is_renewed() {
		update_option( self::ACCESS_TOKEN_OPTION, 'expired' );

		$this->assertTrue( self::new_request()->has_valid_connection() );
		$this->assertCount( 1, $this->token_requests );
	}

	/**
	 * A token that is still good is left alone.
	 */
	public function test_unexpired_token_is_not_renewed() {
		update_option( self::ACCESS_TOKEN_OPTION, self::make_token( time() + HOUR_IN_SECONDS ) );

		self::new_request()->get_contact_data( 'reader@example.com' );

		$this->assertCount( 0, $this->token_requests );
	}

	/**
	 * Renewing can't add a missing scope, so reader requests must not try on every call.
	 */
	public function test_token_missing_a_scope_is_not_renewed_for_readers() {
		$token = self::make_token( time() + HOUR_IN_SECONDS, [ 'contact_data' ] );
		update_option( self::ACCESS_TOKEN_OPTION, $token );

		self::new_request()->get_contact_data( 'reader@example.com' );

		$this->assertCount( 0, $this->token_requests );
		$this->assertSame( [ 'Bearer ' . $token ], $this->api_authorizations );
	}

	/**
	 * Building the authorization link must not contact Constant Contact.
	 */
	public function test_authorization_url_does_not_renew() {
		$this->assertStringContainsString( 'client_id=test-key', self::new_request()->get_oauth_auth_url() );
		$this->assertCount( 0, $this->token_requests );
	}

	/**
	 * Losing the refresh token would force the publisher to authorize again.
	 */
	public function test_refresh_token_is_kept_when_response_omits_it() {
		unset( $this->token_response['refresh_token'] );

		self::new_request()->get_sdk();

		$this->assertSame( $this->token_response['access_token'], get_option( self::ACCESS_TOKEN_OPTION ) );
		$this->assertSame( 'old-refresh-token', get_option( self::REFRESH_TOKEN_OPTION ) );
	}

	/**
	 * After a rejection, reader requests hold off but an admin check tries again.
	 */
	public function test_rejected_renewal_is_only_retried_by_admin_check() {
		$renewed              = $this->token_response;
		$this->token_response = [ 'error' => 'invalid_grant' ];

		self::new_request()->get_sdk();
		self::new_request()->get_sdk();
		$this->assertCount( 1, $this->token_requests );
		$this->assertSame( 'old-refresh-token', get_option( self::REFRESH_TOKEN_OPTION ) );

		$this->token_response = $renewed;
		$this->assertTrue( self::new_request()->verify_token()['valid'] );
		$this->assertCount( 2, $this->token_requests );
	}

	/**
	 * A connection error is retried by the next request, but not within the same one.
	 */
	public function test_connection_error_is_retried_by_next_request() {
		$renewed              = $this->token_response;
		$this->token_response = new WP_Error( 'http_request_failed', 'Timed out' );

		$provider = self::new_request();
		$provider->get_sdk();
		$provider->get_sdk();
		$this->assertFalse( $provider->verify_token()['valid'] );
		$this->assertCount( 1, $this->token_requests );

		$this->token_response = $renewed;
		$this->assertTrue( self::new_request()->has_valid_connection() );
	}

	/**
	 * A request that arrives during a renewal waits for it and uses its token.
	 */
	public function test_waits_for_renewal_in_another_request() {
		self::hold_lock( time() );
		$other_token = self::make_token( time() + DAY_IN_SECONDS + 1 );
		$attempts    = 0;
		// Finish the other renewal after the first failed attempt to take the lock.
		// It writes to the database directly, so this request's option cache stays stale.
		add_filter(
			'query',
			function ( $query ) use ( &$attempts, $other_token ) {
				global $wpdb;
				if ( 0 === strpos( $query, 'INSERT IGNORE' ) && false !== strpos( $query, self::LOCK_OPTION ) && 2 === ++$attempts ) {
					$wpdb->update( $wpdb->options, [ 'option_value' => $other_token ], [ 'option_name' => self::ACCESS_TOKEN_OPTION ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->delete( $wpdb->options, [ 'option_name' => self::LOCK_OPTION ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
				return $query;
			}
		);

		self::new_request()->get_contact_data( 'reader@example.com' );

		$this->assertCount( 0, $this->token_requests );
		$this->assertSame( [ 'Bearer ' . $other_token ], $this->api_authorizations );
		$this->assertSame( $other_token, get_option( self::ACCESS_TOKEN_OPTION ) );
	}

	/**
	 * A lock that is never released delays a request, but does not hang it.
	 */
	public function test_gives_up_waiting_for_a_held_lock() {
		self::hold_lock( time() );

		$this->assertFalse( self::new_request()->has_valid_connection() );
		$this->assertCount( 0, $this->token_requests );
	}

	/**
	 * A lock left behind by a request that died does not block renewals for good.
	 */
	public function test_takes_over_an_abandoned_lock() {
		self::hold_lock( time() - HOUR_IN_SECONDS );

		$this->assertTrue( self::new_request()->has_valid_connection() );
	}
}
