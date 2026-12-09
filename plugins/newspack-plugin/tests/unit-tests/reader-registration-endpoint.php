<?php // phpcs:disable WordPress.Files.FileName.InvalidClassFileName, Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test file intentionally defines helper Integration subclasses alongside the main test class.
/**
 * Tests the Frontend Reader Registration REST endpoint.
 *
 * @package Newspack\Tests
 */

use Newspack\Reader_Activation;
use Newspack\Reader_Registration;
use Newspack\Recaptcha;
use Newspack\Reader_Activation\Integrations;
use Newspack\Reader_Activation\Integration;

/**
 * Test integration that supports frontend registration with default HMAC key.
 */
class Test_Frontend_Integration extends Integration {
	/**
	 * Whether this integration supports frontend registration.
	 *
	 * @return bool
	 */
	public function supports_frontend_registration(): bool {
		return true;
	}

	/**
	 * Register settings fields.
	 *
	 * @return array
	 */
	public function register_settings_fields() {
		return [];
	}

	/**
	 * Whether this integration can sync.
	 *
	 * @param bool $return_errors Whether to return errors.
	 * @return bool
	 */
	public function can_sync( $return_errors = false ) {
		return false;
	}

	/**
	 * Push contact data.
	 *
	 * @param array  $contact         Contact data.
	 * @param string $context         Context.
	 * @param array  $existing_contact Existing contact data.
	 * @return bool
	 */
	public function push_contact_data( $contact, $context = '', $existing_contact = null ) {
		return true;
	}
}

/**
 * Test integration with custom key validation.
 * Demonstrates asymmetric key pattern: public key is output to page,
 * but validation uses a different secret key.
 */
class Test_Custom_Key_Integration extends Integration {
	/**
	 * Whether this integration supports frontend registration.
	 *
	 * @return bool
	 */
	public function supports_frontend_registration(): bool {
		return true;
	}

	/**
	 * Get the registration key (public key output to the page).
	 *
	 * @return string
	 */
	public function get_registration_key(): string {
		return 'custom-public-key';
	}

	/**
	 * Validate the registration request using a different secret key.
	 *
	 * @param string           $key     Key to validate.
	 * @param \WP_REST_Request $request The registration request.
	 * @return bool
	 */
	public function validate_registration_request( string $key, $request ): bool {
		return $key === 'custom-secret-key';
	}

	/**
	 * Register settings fields.
	 *
	 * @return array
	 */
	public function register_settings_fields() {
		return [];
	}

	/**
	 * Whether this integration can sync.
	 *
	 * @param bool $return_errors Whether to return errors.
	 * @return bool
	 */
	public function can_sync( $return_errors = false ) {
		return false;
	}

	/**
	 * Push contact data.
	 *
	 * @param array  $contact         Contact data.
	 * @param string $context         Context.
	 * @param array  $existing_contact Existing contact data.
	 * @return bool
	 */
	public function push_contact_data( $contact, $context = '', $existing_contact = null ) {
		return true;
	}
}

/**
 * Test integration that declares the registration metadata key it accepts.
 */
class Test_Meta_Keys_Integration extends Test_Frontend_Integration {
	/**
	 * User meta keys a registration request may set through this integration.
	 *
	 * @return string[]
	 */
	public function get_registration_meta_keys(): array {
		return [ 'partner_member_id' ];
	}
}

/**
 * Test integration that declares a metadata key while reporting no frontend
 * registration support, as a disabled integration does.
 */
class Test_Unsupported_Meta_Keys_Integration extends Test_Meta_Keys_Integration {
	/**
	 * Whether this integration supports frontend registration.
	 *
	 * @return bool
	 */
	public function supports_frontend_registration(): bool {
		return false;
	}
}

/**
 * Tests the Frontend Reader Registration REST endpoint.
 *
 * @group frontend-registration
 */
class Newspack_Test_Frontend_Registration_Endpoint extends WP_UnitTestCase {
	/**
	 * REST server instance.
	 *
	 * @var WP_REST_Server
	 */
	private $server;

	/**
	 * Route for the registration endpoint.
	 *
	 * @var string
	 */
	private static $route = '/newspack/v1/reader-activation/register';

	/**
	 * Test reader email.
	 *
	 * @var string
	 */
	private static $reader_email = 'integration-reader@test.com';

	/**
	 * Test integration ID.
	 *
	 * @var string
	 */
	private static $integration_id = 'test-integration';

	/**
	 * Register the test integration via filter.
	 *
	 * @param array $integrations Registered integrations.
	 * @return array
	 */
	public static function register_test_integration( $integrations ) {
		$integrations[ self::$integration_id ] = 'Test Integration';
		return $integrations;
	}

	/**
	 * Generate the expected HMAC key for a given integration ID.
	 *
	 * @param string $id Integration ID.
	 * @return string
	 */
	private static function generate_key( $id ) {
		return hash_hmac( 'sha256', $id, wp_salt( 'auth' ) );
	}

	/**
	 * Set up each test.
	 */
	public function set_up() {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		$this->server   = $wp_rest_server;
		add_filter( 'newspack_frontend_registration_integrations', [ __CLASS__, 'register_test_integration' ] );
		// Ensure routes are registered — Reader_Activation::init() may have run
		// before IS_TEST_ENV was defined, skipping the rest_api_init hook.
		add_action( 'rest_api_init', [ Reader_Registration::class, 'register_routes' ] );
		do_action( 'rest_api_init' );
		wp_set_current_user( 0 );
	}

	/**
	 * Clean up after each test.
	 */
	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		remove_filter( 'newspack_frontend_registration_integrations', [ __CLASS__, 'register_test_integration' ] );
		remove_action( 'rest_api_init', [ Reader_Registration::class, 'register_routes' ] );
		$user = get_user_by( 'email', self::$reader_email );
		if ( $user ) {
			wp_delete_user( $user->ID );
		}
		// Reset rate limit state for both buckets.
		delete_transient( 'newspack_reg_ip_' . md5( '127.0.0.1' ) );
		wp_cache_delete( 'newspack_reg_ip_' . md5( '127.0.0.1' ), 'newspack_rate_limit' );
		delete_transient( 'newspack_check_email_ip_' . md5( '127.0.0.1' ) );
		wp_cache_delete( 'newspack_check_email_ip_' . md5( '127.0.0.1' ), 'newspack_rate_limit' );
		// Clean up any $_POST pollution.
		unset( $_POST['g-recaptcha-response'] );
		parent::tear_down();
	}

	/**
	 * Helper to make a registration request.
	 *
	 * @param array $body Request body.
	 * @return WP_REST_Response
	 */
	private function do_register_request( $body = [] ) {
		$request = new WP_REST_Request( 'POST', self::$route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
		return $this->server->dispatch( $request );
	}

	/**
	 * Test successful reader registration.
	 */
	public function test_register_new_reader() {
		$response = $this->do_register_request(
			[
				'npe'             => self::$reader_email,
				'integration_id'  => self::$integration_id,
				'integration_key' => self::generate_key( self::$integration_id ),
			]
		);
		$this->assertEquals( 201, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['success'] );
		$this->assertEquals( 'created', $data['status'] );
		$this->assertEquals( self::$reader_email, $data['email'] );
		$this->assertInstanceOf( 'WP_User', get_user_by( 'email', self::$reader_email ) );
	}

	/**
	 * Test duplicate email returns 409.
	 */
	public function test_register_duplicate_email() {
		// Create the user directly to avoid register_reader()'s RAS-enabled check.
		self::factory()->user->create(
			[
				'user_email' => self::$reader_email,
				'role'       => 'subscriber',
			]
		);
		wp_set_current_user( 0 );

		$response = $this->do_register_request(
			[
				'npe'             => self::$reader_email,
				'integration_id'  => self::$integration_id,
				'integration_key' => self::generate_key( self::$integration_id ),
			]
		);
		$this->assertEquals( 409, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'reader_already_exists', $data['code'] );
	}

	/**
	 * Test missing email returns 400.
	 */
	public function test_register_missing_email() {
		$response = $this->do_register_request(
			[
				'integration_id'  => self::$integration_id,
				'integration_key' => self::generate_key( self::$integration_id ),
			]
		);
		$this->assertEquals( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'invalid_email', $data['code'] );
	}

	/**
	 * Test invalid email returns 400.
	 */
	public function test_register_invalid_email() {
		$response = $this->do_register_request(
			[
				'npe'             => 'not-an-email',
				'integration_id'  => self::$integration_id,
				'integration_key' => self::generate_key( self::$integration_id ),
			]
		);
		$this->assertEquals( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'invalid_email', $data['code'] );
	}

	/**
	 * Test missing integration ID returns 400.
	 */
	public function test_register_missing_integration_id() {
		$response = $this->do_register_request(
			[
				'npe'             => self::$reader_email,
				'integration_key' => 'anything',
			]
		);
		$this->assertEquals( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'invalid_integration', $data['code'] );
	}

	/**
	 * Test unregistered integration ID returns 400.
	 */
	public function test_register_unknown_integration_id() {
		$response = $this->do_register_request(
			[
				'npe'             => self::$reader_email,
				'integration_id'  => 'unknown-tool',
				'integration_key' => self::generate_key( 'unknown-tool' ),
			]
		);
		$this->assertEquals( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'invalid_integration', $data['code'] );
	}

	/**
	 * Test wrong integration key returns 403.
	 */
	public function test_register_wrong_integration_key() {
		$response = $this->do_register_request(
			[
				'npe'             => self::$reader_email,
				'integration_id'  => self::$integration_id,
				'integration_key' => 'wrong-key',
			]
		);
		$this->assertEquals( 403, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'invalid_integration_key', $data['code'] );
	}

	/**
	 * An invalid-key rejection must emit a `newspack_log` entry.
	 *
	 * The clients on this path treat a key rejection as final, so the remote
	 * entry is the only operator-visible signal when keys fail site-wide
	 * (a rotated key, a cached page emitting a stale one).
	 */
	public function test_invalid_key_rejection_remote_logs() {
		$captured = [];
		$spy      = function ( $code, $message, $data ) use ( &$captured ) {
			if ( 'newspack_frontend_registration_invalid_key' === $code ) {
				$captured[] = $data;
			}
		};
		add_action( 'newspack_log', $spy, 10, 3 );

		$response = $this->do_register_request(
			[
				'npe'             => self::$reader_email,
				'integration_id'  => self::$integration_id,
				'integration_key' => 'wrong-key',
			]
		);

		remove_action( 'newspack_log', $spy );

		$this->assertEquals( 403, $response->get_status() );
		$this->assertCount( 1, $captured, 'An invalid-key rejection must fire one newspack_log entry.' );
		$this->assertSame( 'debug', $captured[0]['type'] );
		$this->assertSame( self::$integration_id, $captured[0]['data']['integration_id'] );
	}

	/**
	 * A filled honeypot gets the fake success response and creates no user,
	 * whatever integration key comes with it.
	 *
	 * The invalid-key row is the order guard: if the key check ran ahead of
	 * the honeypot, that request would get a 403 instead.
	 *
	 * @dataProvider honeypot_integration_keys
	 * @param bool $valid_key Whether the request carries the valid integration key.
	 */
	public function test_honeypot_returns_fake_success( $valid_key ) {
		$response = $this->do_register_request(
			[
				'npe'             => self::$reader_email,
				'email'           => 'bot-filled@spam.com',
				'integration_id'  => self::$integration_id,
				'integration_key' => $valid_key ? self::generate_key( self::$integration_id ) : 'not-the-key',
			]
		);
		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['success'] );
		// Verify user was NOT actually created.
		$this->assertFalse( get_user_by( 'email', self::$reader_email ) );
	}

	/**
	 * Integration keys to send alongside a filled honeypot.
	 *
	 * @return array
	 */
	public function honeypot_integration_keys() {
		return [
			'valid key'   => [ true ],
			'invalid key' => [ false ],
		];
	}

	/**
	 * Test logged-in user returns current reader data.
	 *
	 * Also the positive control for the gate tests below: their zero-fire
	 * assertions on `newspack_frontend_registration_existing_user` only
	 * guard the ordering if this spy proves the action observably fires on
	 * the passing path, with the payload consumers receive.
	 */
	public function test_register_while_logged_in() {
		$admin_id = self::factory()->user->create(
			[
				'role'       => 'administrator',
				'user_email' => 'admin@test.com',
			]
		);
		wp_set_current_user( $admin_id );

		$fired = [];
		$spy   = function ( $user, $request, $integration_instance ) use ( &$fired ) {
			$fired[] = [ $user, $request, $integration_instance ];
		};
		add_action( 'newspack_frontend_registration_existing_user', $spy, 10, 3 );

		$response = $this->do_register_request(
			[
				'npe'             => self::$reader_email,
				'integration_id'  => self::$integration_id,
				'integration_key' => self::generate_key( self::$integration_id ),
			]
		);

		remove_action( 'newspack_frontend_registration_existing_user', $spy );

		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['success'] );
		$this->assertEquals( 'existing', $data['status'] );
		$this->assertEquals( 'admin@test.com', $data['email'] );

		$this->assertCount( 1, $fired, 'The existing-user action must fire exactly once on the valid logged-in path.' );
		$this->assertSame( $admin_id, $fired[0][0]->ID );
		$this->assertInstanceOf( WP_REST_Request::class, $fired[0][1] );
		$this->assertNull( $fired[0][2], 'Filter-only integrations pass null as the integration instance.' );

		wp_delete_user( $admin_id );
	}

	/**
	 * A logged-in caller must still present a valid integration key.
	 *
	 * Regression test for #816: before it, the logged-in branch ran ahead of the
	 * key check, so any visitor with a session reached integration hooks without
	 * a valid key.
	 *
	 * A 403 only implies the logged-in branch was never reached; it isn't the
	 * security property itself, and a status code could change for unrelated
	 * reasons without this test noticing. The actual property is that
	 * `newspack_frontend_registration_existing_user` — the hook integrations use
	 * to act on a logged-in registration attempt — never fires behind a failed
	 * key check, so this also spies on that action directly.
	 */
	public function test_register_while_logged_in_requires_valid_key() {
		$admin_id = self::factory()->user->create(
			[
				'role'       => 'administrator',
				'user_email' => 'admin-key@test.com',
			]
		);
		wp_set_current_user( $admin_id );

		$fire_count = 0;
		$spy        = function () use ( &$fire_count ) {
			$fire_count++;
		};
		add_action( 'newspack_frontend_registration_existing_user', $spy );

		$response = $this->do_register_request(
			[
				'npe'             => self::$reader_email,
				'integration_id'  => self::$integration_id,
				'integration_key' => 'not-the-key',
			]
		);

		remove_action( 'newspack_frontend_registration_existing_user', $spy );

		$this->assertEquals( 403, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'invalid_integration_key', $data['code'] );
		$this->assertSame( 0, $fire_count, 'newspack_frontend_registration_existing_user must not fire behind a failed integration key check.' );

		wp_delete_user( $admin_id );
	}

	/**
	 * A logged-in caller is subject to the per-IP rate limit.
	 */
	public function test_register_while_logged_in_respects_rate_limit() {
		$set_limit = function () {
			return 1;
		};
		add_filter( 'newspack_frontend_registration_rate_limit', $set_limit );

		$admin_id = self::factory()->user->create(
			[
				'role'       => 'administrator',
				'user_email' => 'admin-rate@test.com',
			]
		);
		wp_set_current_user( $admin_id );

		$fire_count = 0;
		$spy        = function () use ( &$fire_count ) {
			$fire_count++;
		};
		add_action( 'newspack_frontend_registration_existing_user', $spy );

		$body = [
			'npe'             => self::$reader_email,
			'integration_id'  => self::$integration_id,
			'integration_key' => self::generate_key( self::$integration_id ),
		];

		$first = $this->do_register_request( $body );
		$this->assertEquals( 200, $first->get_status() );

		$second = $this->do_register_request( $body );
		$this->assertEquals( 429, $second->get_status() );
		$data = $second->get_data();
		$this->assertEquals( 'rate_limit_exceeded', $data['code'] );

		remove_action( 'newspack_frontend_registration_existing_user', $spy );
		$this->assertSame( 1, $fire_count, 'newspack_frontend_registration_existing_user must fire for the first request only, not behind the rate limit.' );

		remove_filter( 'newspack_frontend_registration_rate_limit', $set_limit );
		wp_delete_user( $admin_id );
	}

	/**
	 * A logged-in caller is subject to the Reader Activation gate.
	 *
	 * Before #816 a session got a 200 here even with Reader Activation switched
	 * off. Reader_Registration::init() only registers the route when Reader
	 * Activation is enabled, so this covers the narrower case where the
	 * `newspack_reader_activation_enabled` filter returns false after the route
	 * was already registered.
	 */
	public function test_register_while_logged_in_when_ras_disabled() {
		$admin_id = self::factory()->user->create(
			[
				'role'       => 'administrator',
				'user_email' => 'admin-ras@test.com',
			]
		);
		wp_set_current_user( $admin_id );

		add_filter( 'newspack_reader_activation_enabled', '__return_false' );

		$fire_count = 0;
		$spy        = function () use ( &$fire_count ) {
			$fire_count++;
		};
		add_action( 'newspack_frontend_registration_existing_user', $spy );

		$response = $this->do_register_request(
			[
				'npe'             => self::$reader_email,
				'integration_id'  => self::$integration_id,
				'integration_key' => self::generate_key( self::$integration_id ),
			]
		);

		remove_action( 'newspack_frontend_registration_existing_user', $spy );

		$this->assertEquals( 403, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'reader_activation_disabled', $data['code'] );
		$this->assertSame( 0, $fire_count, 'newspack_frontend_registration_existing_user must not fire with Reader Activation off.' );

		remove_filter( 'newspack_reader_activation_enabled', '__return_false' );
		wp_delete_user( $admin_id );
	}

	/**
	 * Order guard: reCAPTCHA must run before the logged-in branch.
	 *
	 * The other logged-in guards pin the branch behind the key check, the
	 * rate limit, and the Reader Activation gate; this pins it behind
	 * reCAPTCHA. Forcing verification via the
	 * `newspack_recaptcha_verify_captcha` filter is not enough here —
	 * Recaptcha::verify_captcha() returns true when can_use_captcha() is
	 * false (see test_recaptcha_filter_forces_verification()) — so this
	 * populates real credentials and sends no token, which is rejected as an
	 * invalid token before any siteverify HTTP call.
	 */
	public function test_register_while_logged_in_requires_recaptcha() {
		Recaptcha::update_settings(
			[
				'use_captcha' => true,
				'version'     => 'v3',
				'credentials' => [
					'v3' => [
						'site_key'    => 'test-site-key',
						'site_secret' => 'test-site-secret',
					],
				],
			]
		);

		$admin_id = self::factory()->user->create(
			[
				'role'       => 'administrator',
				'user_email' => 'admin-recaptcha@test.com',
			]
		);
		wp_set_current_user( $admin_id );

		$fire_count = 0;
		$spy        = function () use ( &$fire_count ) {
			$fire_count++;
		};
		add_action( 'newspack_frontend_registration_existing_user', $spy );

		$response = $this->do_register_request(
			[
				'npe'             => self::$reader_email,
				'integration_id'  => self::$integration_id,
				'integration_key' => self::generate_key( self::$integration_id ),
			]
		);

		remove_action( 'newspack_frontend_registration_existing_user', $spy );

		$this->assertEquals( 403, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'recaptcha_failed', $data['code'] );
		$this->assertSame( 0, $fire_count, 'newspack_frontend_registration_existing_user must not fire behind a failed reCAPTCHA check.' );

		foreach ( [ 'use_captcha', 'version', 'credentials' ] as $key ) {
			delete_option( 'newspack_recaptcha_' . $key );
		}
		wp_delete_user( $admin_id );
	}

	/**
	 * Test registration with profile fields.
	 */
	public function test_register_with_profile_fields() {
		$response = $this->do_register_request(
			[
				'npe'             => self::$reader_email,
				'integration_id'  => self::$integration_id,
				'integration_key' => self::generate_key( self::$integration_id ),
				'first_name'      => 'Jane',
				'last_name'       => 'Doe',
			]
		);
		$this->assertEquals( 201, $response->get_status() );
		$user = get_user_by( 'email', self::$reader_email );
		$this->assertInstanceOf( 'WP_User', $user );
		$this->assertEquals( 'Jane', $user->first_name );
		$this->assertEquals( 'Doe', $user->last_name );
		$this->assertStringContainsString( 'Jane', $user->display_name );
	}

	/**
	 * Test registration stores the integration-based registration method.
	 */
	public function test_register_stores_registration_method() {
		$response = $this->do_register_request(
			[
				'npe'             => self::$reader_email,
				'integration_id'  => self::$integration_id,
				'integration_key' => self::generate_key( self::$integration_id ),
			]
		);
		$this->assertEquals( 201, $response->get_status() );
		$user = get_user_by( 'email', self::$reader_email );
		$this->assertEquals(
			'integration-registration-' . self::$integration_id,
			get_user_meta( $user->ID, Reader_Activation::REGISTRATION_METHOD, true )
		);
	}

	/**
	 * Test RAS disabled returns 403.
	 */
	public function test_register_when_ras_disabled() {
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );

		$response = $this->do_register_request(
			[
				'npe'             => self::$reader_email,
				'integration_id'  => self::$integration_id,
				'integration_key' => self::generate_key( self::$integration_id ),
			]
		);
		$this->assertEquals( 403, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'reader_activation_disabled', $data['code'] );

		remove_filter( 'newspack_reader_activation_enabled', '__return_false' );
	}

	/**
	 * Test per-IP rate limiting returns 429.
	 */
	public function test_rate_limit_exceeded() {
		// Lower limit to 2 for testing.
		$set_limit = function() {
			return 2;
		};
		add_filter( 'newspack_frontend_registration_rate_limit', $set_limit );

		$base_body = [
			'integration_id'  => self::$integration_id,
			'integration_key' => self::generate_key( self::$integration_id ),
		];

		// First two requests should succeed or return non-429 errors.
		// Reset current user between requests since successful registration authenticates the reader.
		$this->do_register_request( array_merge( $base_body, [ 'npe' => 'rate1@test.com' ] ) );
		wp_set_current_user( 0 );
		$this->do_register_request( array_merge( $base_body, [ 'npe' => 'rate2@test.com' ] ) );
		wp_set_current_user( 0 );

		// Third request should be rate-limited.
		$response = $this->do_register_request( array_merge( $base_body, [ 'npe' => 'rate3@test.com' ] ) );
		$this->assertEquals( 429, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'rate_limit_exceeded', $data['code'] );

		remove_filter( 'newspack_frontend_registration_rate_limit', $set_limit );

		// Clean up created users.
		foreach ( [ 'rate1@test.com', 'rate2@test.com' ] as $email ) {
			$user = get_user_by( 'email', $email );
			if ( $user ) {
				wp_delete_user( $user->ID );
			}
		}
	}

	/**
	 * Order guard: the rate limit must be checked before the integration key.
	 *
	 * Existing rate-limit coverage (test_rate_limit_exceeded() above) sends a
	 * valid key on every request, so it can't tell the two orderings apart. A
	 * request that is both over the limit AND carries an invalid key must
	 * still be rejected as rate-limited — if the key check ran first, it
	 * would return 403 instead of 429.
	 */
	public function test_rate_limit_precedes_integration_key_check() {
		// Lower limit to 1 for testing.
		$set_limit = function () {
			return 1;
		};
		add_filter( 'newspack_frontend_registration_rate_limit', $set_limit );

		$base_body = [
			'integration_id'  => self::$integration_id,
			'integration_key' => self::generate_key( self::$integration_id ),
		];

		// First request exhausts the limit.
		// Reset current user between requests since successful registration authenticates the reader.
		$priming = $this->do_register_request( array_merge( $base_body, [ 'npe' => 'order-guard-rate1@test.com' ] ) );
		$this->assertEquals( 201, $priming->get_status(), 'The priming request must succeed — the guard is about a successful request exhausting the limit.' );
		wp_set_current_user( 0 );

		// Second request is over the limit AND carries an invalid key — must
		// be rejected as rate-limited, not as an invalid key.
		$response = $this->do_register_request(
			[
				'npe'             => 'order-guard-rate2@test.com',
				'integration_id'  => self::$integration_id,
				'integration_key' => 'not-the-key',
			]
		);
		$this->assertEquals( 429, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'rate_limit_exceeded', $data['code'] );

		remove_filter( 'newspack_frontend_registration_rate_limit', $set_limit );

		// Clean up created user.
		$user = get_user_by( 'email', 'order-guard-rate1@test.com' );
		if ( $user ) {
			wp_delete_user( $user->ID );
		}
	}

	/**
	 * Once the counter has recorded the limit crossing, over-limit requests
	 * must not keep writing to the rate-limit store.
	 *
	 * Without the guard, every rejected request rewrites the transient — a
	 * wp_options write per hit on hosts with no external object cache, and a
	 * window that rolls forward with each hit instead of expiring. The
	 * object-cache branch keeps its atomic incr, so this pins the transient
	 * path explicitly.
	 */
	public function test_rate_limit_store_stops_writing_once_over_limit() {
		// Force the transient branch regardless of the test environment.
		$using_ext_cache = wp_using_ext_object_cache( false );

		$set_limit = function () {
			return 1;
		};
		add_filter( 'newspack_frontend_registration_rate_limit', $set_limit );

		$base_body = [
			'integration_id'  => self::$integration_id,
			'integration_key' => self::generate_key( self::$integration_id ),
		];
		$cache_key = 'newspack_reg_ip_' . md5( '127.0.0.1' );

		// Exhaust the limit, then cross it: the crossing is recorded.
		$this->do_register_request( array_merge( $base_body, [ 'npe' => 'store-write1@test.com' ] ) );
		wp_set_current_user( 0 );
		$crossing = $this->do_register_request( array_merge( $base_body, [ 'npe' => 'store-write2@test.com' ] ) );
		$this->assertEquals( 429, $crossing->get_status() );
		$this->assertSame( 2, (int) get_transient( $cache_key ) );

		// Further over-limit requests are rejected without touching the store.
		$counter_writes = 0;
		$count_writes   = function ( $value ) use ( &$counter_writes ) {
			$counter_writes++;
			return $value;
		};
		add_filter( 'pre_set_transient_' . $cache_key, $count_writes );
		$this->do_register_request( array_merge( $base_body, [ 'npe' => 'store-write3@test.com' ] ) );
		$rejected = $this->do_register_request( array_merge( $base_body, [ 'npe' => 'store-write4@test.com' ] ) );
		remove_filter( 'pre_set_transient_' . $cache_key, $count_writes );
		$this->assertEquals( 429, $rejected->get_status() );
		$this->assertSame( 0, $counter_writes, 'Over-limit requests must not call set_transient() on the counter.' );
		$this->assertSame( 2, (int) get_transient( $cache_key ) );

		remove_filter( 'newspack_frontend_registration_rate_limit', $set_limit );
		wp_using_ext_object_cache( $using_ext_cache );
		delete_transient( $cache_key );

		$user = get_user_by( 'email', 'store-write1@test.com' );
		if ( $user ) {
			wp_delete_user( $user->ID );
		}
	}

	/**
	 * Test that a race condition WP_Error with "existing user" code maps to 409.
	 *
	 * Simulates a race where another request creates the user between
	 * register_reader()'s exists check and its wp_insert_user() call.
	 */
	public function test_race_condition_existing_user_returns_409() {
		$race_email = 'race-test@test.com';

		// This filter fires inside canonize_user_data(), after the exists check
		// but before wp_insert_user(). Creating the user here simulates a race.
		$create_user_during_insert = function( $user_data ) use ( $race_email ) {
			if ( ! empty( $user_data['user_email'] ) && $user_data['user_email'] === $race_email ) {
				wp_insert_user(
					[
						'user_login' => 'race-user',
						'user_email' => $race_email,
						'user_pass'  => wp_generate_password(),
						'role'       => 'subscriber',
					]
				);
			}
			return $user_data;
		};
		add_filter( 'newspack_register_reader_user_data', $create_user_during_insert );

		$response = $this->do_register_request(
			[
				'npe'             => $race_email,
				'integration_id'  => self::$integration_id,
				'integration_key' => self::generate_key( self::$integration_id ),
			]
		);
		$this->assertEquals( 409, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'reader_already_exists', $data['code'] );

		remove_filter( 'newspack_register_reader_user_data', $create_user_during_insert );

		$user = get_user_by( 'email', $race_email );
		if ( $user ) {
			wp_delete_user( $user->ID );
		}
	}

	/**
	 * Test that current_page_url is normalized from the HTTP referer.
	 *
	 * The endpoint should parse the referer, extract the path, and rebuild
	 * it with home_url() — matching the process_auth_form() convention.
	 */
	public function test_current_page_url_normalization() {
		$test_email = 'referer-test@test.com';

		// Set a referer with query params and fragment that should be stripped.
		$_SERVER['HTTP_REFERER'] = home_url( '/sample-page/?foo=bar&baz=1#section' );

		$response = $this->do_register_request(
			[
				'npe'             => $test_email,
				'integration_id'  => self::$integration_id,
				'integration_key' => self::generate_key( self::$integration_id ),
			]
		);
		$this->assertEquals( 201, $response->get_status() );

		$user = get_user_by( 'email', $test_email );
		$this->assertInstanceOf( 'WP_User', $user );

		$registration_page = get_user_meta( $user->ID, Reader_Activation::REGISTRATION_PAGE, true );
		// Should be normalized to just the path on the home URL, no query params.
		$this->assertEquals( home_url( '/sample-page/' ), $registration_page );

		unset( $_SERVER['HTTP_REFERER'] );
		wp_delete_user( $user->ID );
	}

	/**
	 * Test that the reCAPTCHA verify filter controls the verification attempt.
	 *
	 * When the filter returns true, the endpoint enters the verification block
	 * and calls verify_captcha(). In the test environment reCAPTCHA is not
	 * configured, so verify_captcha() short-circuits to true (passes).
	 * This test confirms the filter is respected and the $_POST bridge
	 * sets and cleans up the token correctly.
	 */
	public function test_recaptcha_filter_forces_verification() {
		$captcha_email = 'captcha-test@test.com';
		$token_value   = 'test-recaptcha-token';

		// Force reCAPTCHA verification on, regardless of configuration.
		$force_verify = function() {
			return true;
		};
		add_filter( 'newspack_recaptcha_verify_captcha', $force_verify );

		$response = $this->do_register_request(
			[
				'npe'                  => $captcha_email,
				'integration_id'       => self::$integration_id,
				'integration_key'      => self::generate_key( self::$integration_id ),
				'g-recaptcha-response' => $token_value,
			]
		);
		// verify_captcha() returns true when not configured, so registration succeeds.
		$this->assertEquals( 201, $response->get_status() );
		// Verify $_POST was cleaned up after the bridge.
		$this->assertArrayNotHasKey( 'g-recaptcha-response', $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		remove_filter( 'newspack_recaptcha_verify_captcha', $force_verify );

		$user = get_user_by( 'email', $captcha_email );
		if ( $user ) {
			wp_delete_user( $user->ID );
		}
	}

	/**
	 * Test that the reCAPTCHA verify filter can disable verification.
	 *
	 * When forced off, registration should succeed even if reCAPTCHA
	 * would otherwise be required.
	 */
	public function test_recaptcha_filter_disables_verification() {
		$disable_verify = function() {
			return false;
		};
		add_filter( 'newspack_recaptcha_verify_captcha', $disable_verify );

		$recaptcha_email = 'captcha-disabled@test.com';
		$response        = $this->do_register_request(
			[
				'npe'             => $recaptcha_email,
				'integration_id'  => self::$integration_id,
				'integration_key' => self::generate_key( self::$integration_id ),
			]
		);
		$this->assertEquals( 201, $response->get_status() );

		remove_filter( 'newspack_recaptcha_verify_captcha', $disable_verify );

		$user = get_user_by( 'email', $recaptcha_email );
		if ( $user ) {
			wp_delete_user( $user->ID );
		}
	}

	/**
	 * Test that the integration registry returns filtered integrations.
	 */
	public function test_get_frontend_registration_integrations() {
		// The test integration is registered via the filter in set_up().
		$integrations = Reader_Registration::get_frontend_registration_integrations();
		$this->assertArrayHasKey( self::$integration_id, $integrations );
		$this->assertEquals( 'Test Integration', $integrations[ self::$integration_id ] );
	}

	/**
	 * Test that the integration registry is empty without the filter.
	 */
	public function test_get_frontend_registration_integrations_empty_without_filter() {
		remove_filter( 'newspack_frontend_registration_integrations', [ __CLASS__, 'register_test_integration' ] );

		$integrations = Reader_Registration::get_frontend_registration_integrations();
		$this->assertEmpty( $integrations );

		// Re-add for tear_down consistency.
		add_filter( 'newspack_frontend_registration_integrations', [ __CLASS__, 'register_test_integration' ] );
	}

	/**
	 * Test that integration key generation is deterministic and unique per ID.
	 */
	public function test_integration_key_determinism_and_uniqueness() {
		$key_a_first  = Reader_Registration::get_frontend_registration_key( 'integration-a' );
		$key_a_second = Reader_Registration::get_frontend_registration_key( 'integration-a' );
		$key_b        = Reader_Registration::get_frontend_registration_key( 'integration-b' );

		// Same ID produces the same key.
		$this->assertEquals( $key_a_first, $key_a_second );
		// Different IDs produce different keys.
		$this->assertNotEquals( $key_a_first, $key_b );
		// Keys are 64-character hex strings (SHA-256).
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $key_a_first );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $key_b );
	}

	/**
	 * Test registration via an Integration subclass with default HMAC key.
	 */
	public function test_register_via_integration_subclass() {
		$integration = new Test_Frontend_Integration( 'subclass-test', 'Subclass Test' );
		Integrations::register( $integration );

		$response = $this->do_register_request(
			[
				'npe'             => 'subclass@test.com',
				'integration_id'  => 'subclass-test',
				'integration_key' => $integration->get_registration_key(),
			]
		);
		$this->assertEquals( 201, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['success'] );

		$user = get_user_by( 'email', 'subclass@test.com' );
		if ( $user ) {
			wp_delete_user( $user->ID );
		}
	}

	/**
	 * Test that a custom key validation override is used.
	 */
	public function test_custom_key_validation() {
		$integration = new Test_Custom_Key_Integration( 'custom-key-test', 'Custom Key Test' );
		Integrations::register( $integration );

		// The public key (from get_registration_key) should NOT validate.
		$response = $this->do_register_request(
			[
				'npe'             => 'custom@test.com',
				'integration_id'  => 'custom-key-test',
				'integration_key' => 'custom-public-key',
			]
		);
		$this->assertEquals( 403, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'invalid_integration_key', $data['code'] );

		// The secret key should validate via the custom validate_registration_request().
		$response = $this->do_register_request(
			[
				'npe'             => 'custom@test.com',
				'integration_id'  => 'custom-key-test',
				'integration_key' => 'custom-secret-key',
			]
		);
		$this->assertEquals( 201, $response->get_status() );

		$user = get_user_by( 'email', 'custom@test.com' );
		if ( $user ) {
			wp_delete_user( $user->ID );
		}
	}

	/**
	 * A logged-in request to an Integration with its own validator must pass
	 * that validator before the existing-user action fires.
	 *
	 * The other logged-in tests use a filter-only integration, which takes the
	 * HMAC fallback and passes no instance to the action. This pins the path an
	 * integration with an overridden validate_registration_request() takes.
	 */
	public function test_register_while_logged_in_runs_integration_validator() {
		// Integrations::register() refuses an ID that is already registered, and
		// test_custom_key_validation() registers 'custom-key-test'.
		$integration = new Test_Custom_Key_Integration( 'custom-key-logged-in', 'Custom Key Logged In' );
		Integrations::register( $integration );

		$reader_id = self::factory()->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => 'reader-custom-key@example.test',
			]
		);
		wp_set_current_user( $reader_id );

		$fired_instances = [];
		$spy             = function ( $user, $request, $integration_instance ) use ( &$fired_instances ) {
			$fired_instances[] = $integration_instance;
		};
		add_action( 'newspack_frontend_registration_existing_user', $spy, 10, 3 );

		// The page-emitted key is not one this integration's validator accepts.
		$rejected = $this->do_register_request(
			[
				'npe'             => 'reader-custom-key@example.test',
				'integration_id'  => 'custom-key-logged-in',
				'integration_key' => 'custom-public-key',
			]
		);
		$this->assertEquals( 403, $rejected->get_status() );
		$this->assertEquals( 'invalid_integration_key', $rejected->get_data()['code'] );
		$this->assertCount( 0, $fired_instances, 'The existing-user action must not fire behind the integration validator.' );

		$accepted = $this->do_register_request(
			[
				'npe'             => 'reader-custom-key@example.test',
				'integration_id'  => 'custom-key-logged-in',
				'integration_key' => 'custom-secret-key',
			]
		);

		remove_action( 'newspack_frontend_registration_existing_user', $spy );

		$this->assertEquals( 200, $accepted->get_status() );
		$this->assertEquals( 'existing', $accepted->get_data()['status'] );
		$this->assertCount( 1, $fired_instances );
		$this->assertSame( $integration, $fired_instances[0], 'The action must receive the instance whose validator passed.' );

		wp_delete_user( $reader_id );
	}

	/**
	 * Test that Integration subclass is included in get_frontend_registration_integrations().
	 */
	public function test_integration_subclass_in_registry() {
		$integration = new Test_Frontend_Integration( 'registry-test', 'Registry Test' );
		Integrations::register( $integration );

		$integrations = Reader_Registration::get_frontend_registration_integrations();
		$this->assertArrayHasKey( 'registry-test', $integrations );
		$this->assertEquals( 'Registry Test', $integrations['registry-test'] );
	}

	/**
	 * Helper to make a /check-email preflight request.
	 *
	 * @param array $body Request body.
	 * @return WP_REST_Response
	 */
	private function do_check_email_request( $body = [] ) {
		$request = new WP_REST_Request( 'POST', '/newspack/v1/reader-activation/check-email' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
		return $this->server->dispatch( $request );
	}

	/**
	 * /check-email returns `exists: true` only for accounts that are readers — a
	 * staff / admin / editor that shares the email must surface as `exists: false`
	 * so the endpoint can't be used to enumerate non-reader logins.
	 */
	public function test_check_email_reader_vs_non_reader() {
		$reader_email     = 'check-reader@test.com';
		$non_reader_email = 'check-editor@test.com';
		$reader_id        = Reader_Activation::register_reader( $reader_email, 'Reader' );
		wp_set_current_user( 0 );
		$non_reader_id = self::factory()->user->create(
			[
				'user_email' => $non_reader_email,
				'role'       => 'editor',
			]
		);

		// Reader account → exists: true.
		$response = $this->do_check_email_request( [ 'email' => $reader_email ] );
		$this->assertEquals( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['exists'], 'A reader account must surface as exists:true.' );

		// Non-reader (editor) sharing an email → exists: false (privacy filter).
		$response = $this->do_check_email_request( [ 'email' => $non_reader_email ] );
		$this->assertEquals( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['exists'], 'Non-reader accounts must surface as exists:false to prevent enumeration.' );

		// Unknown email → exists: false.
		$response = $this->do_check_email_request( [ 'email' => 'nobody@test.com' ] );
		$this->assertEquals( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['exists'] );

		// Clean up.
		wp_delete_user( $reader_id );
		wp_delete_user( $non_reader_id );
	}

	/**
	 * /check-email must reject missing or invalid email addresses with a 400 — the
	 * frontend confirmation-modal helper relies on this to fall open via its
	 * res.ok gate instead of treating malformed input as exists:false.
	 */
	public function test_check_email_invalid_email_rejected() {
		// Missing email entirely.
		$response = $this->do_check_email_request( [] );
		$this->assertEquals( 400, $response->get_status(), 'Missing email must return 400.' );

		// Malformed email.
		$response = $this->do_check_email_request( [ 'email' => 'not-an-email' ] );
		$this->assertEquals( 400, $response->get_status(), 'Malformed email must return 400.' );
	}

	/**
	 * /check-email has its own per-IP rate-limit bucket separate from /register so
	 * an enumeration sweep can't be unbounded while still allowing legitimate
	 * users 10 full registrations per hour (1 preflight + 1 register per
	 * submission, each bucket counted independently).
	 */
	public function test_check_email_rate_limit() {
		add_filter(
			'newspack_frontend_registration_rate_limit',
			static function ( $limit, $ip, $bucket = 'registration' ) {
				return 'check_email' === $bucket ? 2 : $limit;
			},
			10,
			3
		);

		$ok1 = $this->do_check_email_request( [ 'email' => 'rl-a@test.com' ] );
		$this->assertEquals( 200, $ok1->get_status(), '1st check-email under the limit must succeed.' );

		$ok2 = $this->do_check_email_request( [ 'email' => 'rl-b@test.com' ] );
		$this->assertEquals( 200, $ok2->get_status(), '2nd check-email under the limit must succeed.' );

		$blocked = $this->do_check_email_request( [ 'email' => 'rl-c@test.com' ] );
		$this->assertEquals( 429, $blocked->get_status(), 'Over-limit check-email must return 429.' );

		remove_all_filters( 'newspack_frontend_registration_rate_limit' );
		delete_transient( 'newspack_check_email_ip_' . md5( '127.0.0.1' ) );
		wp_cache_delete( 'newspack_check_email_ip_' . md5( '127.0.0.1' ), 'newspack_rate_limit' );
	}

	/**
	 * The /check-email rate-limit bucket must NOT consume the /register budget.
	 * A legitimate user submission (1 preflight + 1 register) should still buy 10
	 * full registrations per hour regardless of how many preflights happened.
	 */
	public function test_check_email_does_not_drain_registration_bucket() {
		// Saturate the check-email bucket.
		add_filter(
			'newspack_frontend_registration_rate_limit',
			static function ( $limit, $ip, $bucket = 'registration' ) {
				return 'check_email' === $bucket ? 1 : $limit;
			},
			10,
			3
		);
		$ok      = $this->do_check_email_request( [ 'email' => 'bucket-a@test.com' ] );
		$blocked = $this->do_check_email_request( [ 'email' => 'bucket-b@test.com' ] );
		$this->assertEquals( 200, $ok->get_status() );
		$this->assertEquals( 429, $blocked->get_status(), 'check-email bucket must saturate independently.' );

		// /register cache key must still be untouched.
		$register_attempts = (int) get_transient( 'newspack_reg_ip_' . md5( '127.0.0.1' ) );
		$this->assertSame( 0, $register_attempts, '/register bucket must remain at 0 after exhausting /check-email.' );

		// Object cache fallback path.
		$wp_cache_attempts = (int) wp_cache_get( 'newspack_reg_ip_' . md5( '127.0.0.1' ), 'newspack_rate_limit' );
		$this->assertSame( 0, $wp_cache_attempts, '/register object-cache bucket must remain at 0.' );

		remove_all_filters( 'newspack_frontend_registration_rate_limit' );
		delete_transient( 'newspack_check_email_ip_' . md5( '127.0.0.1' ) );
		wp_cache_delete( 'newspack_check_email_ip_' . md5( '127.0.0.1' ), 'newspack_rate_limit' );
	}

	/**
	 * Metadata sent to the endpoint must not be able to set state the site trusts.
	 * The endpoint is unauthenticated, so reader state (email verification), reader
	 * data (which content gates read) and WordPress account state are all off limits.
	 */
	public function test_register_metadata_cannot_write_reserved_keys() {
		global $wpdb;

		$caps_key = $wpdb->get_blog_prefix() . 'capabilities';
		// The table-prefixed alias of an identity key. get_user_option() reads this
		// ahead of the unprefixed key, so it has to be reserved like the bare key, even
		// when an integration declares it.
		$prefixed_stripe_key = $wpdb->get_blog_prefix() . '_stripe_customer_id';

		$reserved_metadata = [
			'np_reader_email_verified'           => '1',
			'_np_reader_email_verified'          => '1',
			'newspack_reader_data_item_is_donor' => 'injected-reader-data',
			'newspack_reader_data_keys'          => 'injected-key-list',
			'_newspack_group_subscription'       => 'injected-subscription',
			$caps_key                            => 'administrator',
			'wpcom_user_id'                      => '12345',
			'_stripe_customer_id'                => 'cus_attacker',
			$prefixed_stripe_key                 => 'cus_attacker_prefixed',
			'_wcpay_customer_id'                 => 'cus_attacker',
			'_wcpay_customer_id_live'            => 'cus_attacker',
			'_wcpay_customer_id_test'            => 'cus_attacker',
			'session_tokens'                     => 'injected-session',
			'_application_passwords'             => 'injected-password',
		];

		// Declaring a reserved key does not make it writable, so declare every one
		// the request sends.
		$declare = function ( $keys ) use ( $reserved_metadata ) {
			return array_merge( $keys, array_keys( $reserved_metadata ), [ 'partner_member_id' ] );
		};
		add_filter( 'newspack_frontend_registration_meta_keys', $declare );

		$logged = [];
		$spy    = function ( $code, $message, $data ) use ( &$logged ) {
			if ( 0 === strpos( $code, 'newspack_frontend_registration_' ) ) {
				$logged[ $code ] = $data;
			}
		};
		add_action( 'newspack_log', $spy, 10, 3 );

		$response = $this->do_register_request(
			[
				'npe'             => self::$reader_email,
				'integration_id'  => self::$integration_id,
				'integration_key' => self::generate_key( self::$integration_id ),
				'metadata'        => array_merge(
					$reserved_metadata,
					[
						'zz_capabilities'   => 'administrator',
						'partner_member_id' => 'abc-123',
					]
				),
			]
		);

		remove_action( 'newspack_log', $spy );
		remove_filter( 'newspack_frontend_registration_meta_keys', $declare );

		$this->assertEquals( 201, $response->get_status() );
		$user = get_user_by( 'email', self::$reader_email );
		$this->assertInstanceOf( 'WP_User', $user );

		$this->assertFalse(
			Reader_Activation::is_reader_verified( $user ),
			'Request metadata must not be able to mark the reader email-verified.'
		);
		$this->assertSame(
			'',
			get_user_meta( $user->ID, 'newspack_reader_data_item_is_donor', true ),
			'Request metadata must not be able to write reader data that access rules read.'
		);
		$this->assertSame(
			'',
			get_user_meta( $user->ID, '_newspack_group_subscription', true ),
			'Request metadata must not be able to write underscore-prefixed Newspack keys.'
		);
		// Identifiers other systems resolve their own records against. get_user_option()
		// falls back to the unprefixed key, so an unprefixed write is what gets read.
		foreach ( [ 'wpcom_user_id', '_stripe_customer_id', '_wcpay_customer_id', '_wcpay_customer_id_live', '_wcpay_customer_id_test' ] as $identity_key ) {
			$this->assertSame(
				'',
				get_user_meta( $user->ID, $identity_key, true ),
				sprintf( 'Request metadata must not be able to claim another account via "%s".', $identity_key )
			);
			$this->assertFalse(
				get_user_option( $identity_key, $user->ID ),
				sprintf( 'get_user_option() must not resolve a caller-supplied "%s".', $identity_key )
			);
		}

		// The prefixed alias must be blocked at the meta key it would occupy, so that
		// get_user_option( '_stripe_customer_id' ) above keeps resolving to nothing.
		$this->assertSame(
			'',
			get_user_meta( $user->ID, $prefixed_stripe_key, true ),
			'Request metadata must not be able to write the table-prefixed alias of an identity key.'
		);

		// Registration authenticates the new reader, so these two may legitimately hold
		// a real value. What must never happen is a caller-supplied scalar landing in
		// them, which is what their consumers would choke on.
		foreach ( [ 'newspack_reader_data_keys', 'session_tokens', '_application_passwords' ] as $array_key ) {
			$stored = get_user_meta( $user->ID, $array_key, true );
			$this->assertTrue(
				'' === $stored || is_array( $stored ),
				sprintf( 'Request metadata must not be able to write a scalar into "%s".', $array_key )
			);
		}

		// The harm at the capabilities key is not escalation — sanitize_text_field()
		// makes the value a scalar, which core ignores — it is that writing a scalar
		// replaces the role array, stripping the account of every role.
		$caps = get_user_meta( $user->ID, $caps_key, true );
		$this->assertIsArray(
			$caps,
			'Request metadata must not be able to overwrite the capabilities meta.'
		);
		$this->assertArrayNotHasKey( 'administrator', $caps );
		$this->assertNotEmpty( $caps, 'The account keeps the role register_reader() gave it.' );

		// The drop is reported back, so an integration author can tell "saved" from
		// "silently discarded".
		$data = $response->get_data();
		$this->assertArrayHasKey( 'skipped_metadata_keys', $data );
		$this->assertContains( 'np_reader_email_verified', $data['skipped_metadata_keys'] );
		$this->assertNotContains( 'partner_member_id', $data['skipped_metadata_keys'] );

		// The capabilities key under this install's table prefix and one under a
		// prefix this install does not use are reported alike. Reporting only one of
		// them would tell a caller with no account which table prefix the site uses.
		$this->assertContains( $caps_key, $data['skipped_metadata_keys'] );
		$this->assertContains( 'zz_capabilities', $data['skipped_metadata_keys'] );

		// A request for reserved keys is the one worth an operator's attention, so it
		// is logged apart from keys that are only undeclared, and at a higher level.
		$this->assertSame( 'warning', $logged['newspack_frontend_registration_reserved_metadata']['type'] );
		$this->assertSame(
			array_map( 'strval', array_keys( $reserved_metadata ) ),
			$logged['newspack_frontend_registration_reserved_metadata']['data']['keys']
		);
		$this->assertSame(
			[ 'zz_capabilities' ],
			$logged['newspack_frontend_registration_undeclared_metadata']['data']['keys']
		);

		$this->assertSame(
			'abc-123',
			get_user_meta( $user->ID, 'partner_member_id', true ),
			'A declared key outside the reserved set must be saved.'
		);
	}

	/**
	 * Metadata keys no integration declared are not written, whatever they are
	 * named: another plugin may read any user meta key as proof of something.
	 */
	public function test_register_metadata_skips_undeclared_keys() {
		$captured = [];
		$spy      = function ( $code, $message, $data ) use ( &$captured ) {
			if ( 0 === strpos( $code, 'newspack_frontend_registration_' ) ) {
				$captured[ $code ] = $data;
			}
		};
		add_action( 'newspack_log', $spy, 10, 3 );

		$response = $this->do_register_request(
			[
				'npe'             => self::$reader_email,
				'integration_id'  => self::$integration_id,
				'integration_key' => self::generate_key( self::$integration_id ),
				'metadata'        => [
					'partner_member_id'           => 'abc-123',
					'other_plugin_verified_email' => self::$reader_email,
				],
			]
		);

		remove_action( 'newspack_log', $spy );

		$this->assertEquals( 201, $response->get_status() );
		$user = get_user_by( 'email', self::$reader_email );
		$this->assertInstanceOf( 'WP_User', $user );

		foreach ( [ 'partner_member_id', 'other_plugin_verified_email' ] as $key ) {
			$this->assertSame(
				[],
				get_user_meta( $user->ID, $key, false ),
				sprintf( 'Undeclared metadata key "%s" must not be written.', $key )
			);
		}
		$this->assertSame(
			[ 'partner_member_id', 'other_plugin_verified_email' ],
			$response->get_data()['skipped_metadata_keys']
		);

		// An integration that has yet to declare its keys leaves a trail, at the
		// level kept for routine visitor-triggered conditions.
		$this->assertArrayHasKey( 'newspack_frontend_registration_undeclared_metadata', $captured );
		$this->assertSame( 'debug', $captured['newspack_frontend_registration_undeclared_metadata']['type'] );
		$this->assertArrayNotHasKey( 'newspack_frontend_registration_reserved_metadata', $captured );
	}

	/**
	 * The caller chooses the key names, so a log entry takes a bounded slice of
	 * each one. The response still returns the key whole.
	 */
	public function test_register_metadata_log_truncates_long_keys() {
		$long_key = str_repeat( 'k', 200 );
		$logged   = null;
		$spy      = function ( $code, $message, $data ) use ( &$logged ) {
			if ( 'newspack_frontend_registration_undeclared_metadata' === $code ) {
				$logged = $data['data']['keys'];
			}
		};
		add_action( 'newspack_log', $spy, 10, 3 );

		$response = $this->do_register_request(
			[
				'npe'             => self::$reader_email,
				'integration_id'  => self::$integration_id,
				'integration_key' => self::generate_key( self::$integration_id ),
				'metadata'        => [ $long_key => 'abc-123' ],
			]
		);

		remove_action( 'newspack_log', $spy );

		$this->assertEquals( 201, $response->get_status() );
		$this->assertSame( [ substr( $long_key, 0, 64 ) ], $logged );
		$this->assertSame( [ $long_key ], $response->get_data()['skipped_metadata_keys'] );
	}

	/**
	 * An integration registered through the filter declares its keys through the
	 * keys filter, and only those are written.
	 */
	public function test_register_metadata_writes_keys_declared_by_filter() {
		$declare = function ( $keys, $integration_id ) {
			return self::$integration_id === $integration_id ? array_merge( $keys, [ 'partner_member_id' ] ) : $keys;
		};
		add_filter( 'newspack_frontend_registration_meta_keys', $declare, 10, 2 );

		$response = $this->do_register_request(
			[
				'npe'             => self::$reader_email,
				'integration_id'  => self::$integration_id,
				'integration_key' => self::generate_key( self::$integration_id ),
				'metadata'        => [
					'partner_member_id'           => 'abc-123',
					'other_plugin_verified_email' => self::$reader_email,
				],
			]
		);

		remove_filter( 'newspack_frontend_registration_meta_keys', $declare, 10 );

		$this->assertEquals( 201, $response->get_status() );
		$user = get_user_by( 'email', self::$reader_email );
		$this->assertInstanceOf( 'WP_User', $user );

		$this->assertSame( 'abc-123', get_user_meta( $user->ID, 'partner_member_id', true ) );
		$this->assertSame( [], get_user_meta( $user->ID, 'other_plugin_verified_email', false ) );
		$this->assertSame( [ 'other_plugin_verified_email' ], $response->get_data()['skipped_metadata_keys'] );
	}

	/**
	 * An Integration subclass declares its keys on the class, and the declaration
	 * covers that integration's requests only.
	 */
	public function test_register_metadata_writes_keys_declared_by_integration() {
		$integration = new Test_Meta_Keys_Integration( 'meta-keys-test', 'Meta Keys Test' );
		Integrations::register( $integration );

		$response = $this->do_register_request(
			[
				'npe'             => 'meta-keys@example.test',
				'integration_id'  => 'meta-keys-test',
				'integration_key' => $integration->get_registration_key(),
				'metadata'        => [ 'partner_member_id' => 'abc-123' ],
			]
		);
		$this->assertEquals( 201, $response->get_status() );
		$this->assertSame( [], $response->get_data()['skipped_metadata_keys'] );
		$declared_user = get_user_by( 'email', 'meta-keys@example.test' );
		$this->assertInstanceOf( 'WP_User', $declared_user );
		$this->assertSame( 'abc-123', get_user_meta( $declared_user->ID, 'partner_member_id', true ) );

		wp_set_current_user( 0 );
		$response = $this->do_register_request(
			[
				'npe'             => self::$reader_email,
				'integration_id'  => self::$integration_id,
				'integration_key' => self::generate_key( self::$integration_id ),
				'metadata'        => [ 'partner_member_id' => 'abc-123' ],
			]
		);
		$this->assertEquals( 201, $response->get_status() );
		$other_user = get_user_by( 'email', self::$reader_email );
		$this->assertInstanceOf( 'WP_User', $other_user );
		$this->assertSame(
			[],
			get_user_meta( $other_user->ID, 'partner_member_id', false ),
			'A key one integration declared must not be writable through another.'
		);

		wp_delete_user( $declared_user->ID );
	}

	/**
	 * A class's declaration covers the requests its validator checked. When the
	 * class reports no frontend support and its ID is also registered through the
	 * filter, the request is accepted on the filter's key alone, so the class's
	 * keys must not apply.
	 */
	public function test_register_metadata_ignores_keys_declared_by_unsupported_integration() {
		$integration_id = 'unsupported-meta-keys-test';
		Integrations::register( new Test_Unsupported_Meta_Keys_Integration( $integration_id, 'Unsupported Meta Keys Test' ) );
		$register_by_filter = function ( $integrations ) use ( $integration_id ) {
			$integrations[ $integration_id ] = 'Unsupported Meta Keys Test';
			return $integrations;
		};
		add_filter( 'newspack_frontend_registration_integrations', $register_by_filter );

		$response = $this->do_register_request(
			[
				'npe'             => self::$reader_email,
				'integration_id'  => $integration_id,
				'integration_key' => self::generate_key( $integration_id ),
				'metadata'        => [ 'partner_member_id' => 'abc-123' ],
			]
		);

		remove_filter( 'newspack_frontend_registration_integrations', $register_by_filter );

		$this->assertEquals( 201, $response->get_status() );
		$user = get_user_by( 'email', self::$reader_email );
		$this->assertInstanceOf( 'WP_User', $user );
		$this->assertSame(
			[],
			get_user_meta( $user->ID, 'partner_member_id', false ),
			'A key declared by a class whose validator did not run must not be written.'
		);
		$this->assertSame( [ 'partner_member_id' ], $response->get_data()['skipped_metadata_keys'] );
	}

	/**
	 * The declared keys are normalized the way request keys are, and never include
	 * a reserved key.
	 */
	public function test_declared_meta_keys_are_normalized_and_never_reserved() {
		$declare = function () {
			return [ 'Partner_Member_ID', 'np_reader_email_verified', 123, [ 'nested' ], '', 'partner_member_id', 'crm_contact_id' ];
		};
		add_filter( 'newspack_frontend_registration_meta_keys', $declare );
		$keys = Reader_Registration::get_frontend_registration_meta_keys( self::$integration_id );
		remove_filter( 'newspack_frontend_registration_meta_keys', $declare );

		$this->assertSame( [ 'partner_member_id', 'crm_contact_id' ], $keys );

		add_filter( 'newspack_frontend_registration_meta_keys', '__return_false' );
		$keys = Reader_Registration::get_frontend_registration_meta_keys( self::$integration_id );
		remove_filter( 'newspack_frontend_registration_meta_keys', '__return_false' );
		$this->assertSame( [], $keys, 'A filter that returns a non-array declares nothing.' );
	}

	/**
	 * Reserved-key classification, including the case and whitespace variants a
	 * caller could use to try to slip past the guard.
	 */
	public function test_is_reserved_meta_key() {
		global $wpdb;

		$reserved = [
			'np_reader',
			'np_reader_email_verified',
			'_np_reader',
			'newspack_reader_data_keys',
			'newspack_reader_data_item_is_donor',
			'_newspack_anything',
			'wp_capabilities',
			'wp_user_level',
			'wp_2_capabilities',
			'wp_2_user_level',
			$wpdb->base_prefix . 'capabilities',
			$wpdb->base_prefix . '3_capabilities',
			$wpdb->base_prefix . 'user_level',
			'wpcom_user_id',
			'_stripe_customer_id',
			'_wcpay_customer_id',
			'_wcpay_customer_id_live',
			'_wcpay_customer_id_test',
			// Table-prefixed aliases of the identity keys. get_user_option() reads
			// these ahead of the unprefixed key, so the bare key being reserved is
			// not enough on its own.
			'wp__stripe_customer_id',
			'wp__wcpay_customer_id',
			'wp__wcpay_customer_id_live',
			'wp_wpcom_user_id',
			'wp_2__stripe_customer_id',
			$wpdb->base_prefix . '_stripe_customer_id',
			$wpdb->get_blog_prefix() . '_stripe_customer_id',
			// A table-prefixed alias of a reserved-prefix key.
			'wp_newspack_reader_data_keys',
			'session_tokens',
			'_application_passwords',
			'wp_user-settings',
			'wp_user-settings-time',
			$wpdb->base_prefix . 'user-settings',
			$wpdb->base_prefix . 'user-settings-time',
			'default_password_nag',
			'NP_Reader_Email_Verified',
			'  np_reader  ',
			'np\\_reader',
			'',
		];
		foreach ( $reserved as $key ) {
			$this->assertTrue(
				Reader_Registration::is_reserved_meta_key( $key ),
				sprintf( 'Key "%s" must be treated as reserved.', $key )
			);
		}

		$allowed = [
			'partner_member_id',
			// A table-prefixed custom key whose stripped form is not reserved stays
			// writable: stripping wp_ leaves partner_member_id, which no rule reserves.
			// Locks strip_table_prefix against reserving every wp_-prefixed key.
			'wp_partner_member_id',
			'billing_city',
			'nps_score',
			'newspaper_subscriber_id',
			'crm_contact_id',
			'capabilities',
			'user_level',
			'reader_source',
		];
		foreach ( $allowed as $key ) {
			$this->assertFalse(
				Reader_Registration::is_reserved_meta_key( $key ),
				sprintf( 'Key "%s" must stay declarable.', $key )
			);
		}
	}
}
