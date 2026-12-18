<?php
/**
 * Mock Integration that declares webhook endpoints.
 *
 * @package Newspack\Tests\Unit\Integrations
 */

use Newspack\Reader_Activation\Integrations\Webhook_Result;

require_once __DIR__ . '/class-failing-sample-integration.php';

/**
 * Test integration with two webhook endpoints whose behaviour tests drive
 * through static properties.
 */
class Webhook_Sample_Integration extends Failing_Sample_Integration {
	/**
	 * What the `contact-updated` handler returns. A callable is called with
	 * the request and its return value is returned.
	 *
	 * @var mixed
	 */
	public static $next_result = null;

	/**
	 * What the `contact-updated` handler throws, when set.
	 *
	 * @var \Throwable|null
	 */
	public static $next_exception = null;

	/**
	 * What authenticate_webhook() returns.
	 *
	 * @var mixed
	 */
	public static $auth_result = true;

	/**
	 * The endpoints authenticate_webhook() was asked about, in order.
	 *
	 * @var string[]
	 */
	public static $authenticated_endpoints = [];

	/**
	 * How many times a handler ran.
	 *
	 * @var int
	 */
	public static $handler_calls = 0;

	/**
	 * IDs of the integrations whose pull ran, in call order. The parent's
	 * counter is shared by every instance, so it cannot tell them apart.
	 *
	 * @var string[]
	 */
	public static $pulled_by = [];

	/**
	 * Whether the integration asks for its own email for readers it creates.
	 *
	 * @var bool
	 */
	public static $own_email = false;

	/**
	 * Whether the integration gets its own email for readers it creates.
	 *
	 * @return bool
	 */
	public function has_reader_created_email(): bool {
		return self::$own_email;
	}

	/**
	 * Declare the endpoints.
	 */
	public function register_webhooks() {
		$this->register_webhook(
			'contact-updated',
			'handle_contact_updated',
			[
				'description' => 'Sent when a contact changes.',
				'example'     => [
					'event' => 'updated',
					'email' => 'reader@example.com',
				],
			]
		);
		$this->register_webhook( 'ping', 'handle_ping', [ 'methods' => 'GET, POST' ] );
	}

	/**
	 * Authenticate a request.
	 *
	 * @param \WP_REST_Request $request  The request.
	 * @param string           $endpoint The endpoint slug.
	 * @return mixed
	 */
	public function authenticate_webhook( \WP_REST_Request $request, string $endpoint ) {
		self::$authenticated_endpoints[] = $endpoint;
		/**
		 * Lets a test make authentication misbehave, such as by throwing.
		 *
		 * @param mixed $auth_result What authentication returns.
		 */
		return apply_filters( 'newspack_test_webhook_authentication', self::$auth_result );
	}

	/**
	 * Pull contact data, noting which integration was asked.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array|\WP_Error
	 */
	public function pull_contact_data( $user_id ) {
		self::$pulled_by[] = $this->get_id();
		return parent::pull_contact_data( $user_id );
	}

	/**
	 * Handle the `contact-updated` endpoint.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return mixed
	 * @throws \Throwable When a test asked for it.
	 */
	public function handle_contact_updated( \WP_REST_Request $request ) {
		++self::$handler_calls;
		if ( self::$next_exception ) {
			throw self::$next_exception;
		}
		return is_callable( self::$next_result ) ? call_user_func( self::$next_result, $request ) : self::$next_result;
	}

	/**
	 * Handle the `ping` endpoint.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return Webhook_Result
	 */
	public function handle_ping( \WP_REST_Request $request ) {
		++self::$handler_calls;
		return Webhook_Result::ignored( 'ping' );
	}

	/**
	 * Declare an endpoint (public wrapper for testing).
	 *
	 * @param string $endpoint The endpoint slug.
	 * @param string $method   The instance method.
	 * @param array  $args     Endpoint arguments.
	 */
	public function test_register_webhook( $endpoint, $method, $args = [] ) {
		$this->register_webhook( $endpoint, $method, $args );
	}

	/**
	 * Reset captured state between tests.
	 */
	public static function reset() {
		parent::reset();
		self::$next_result             = null;
		self::$next_exception          = null;
		self::$auth_result             = true;
		self::$authenticated_endpoints = [];
		self::$handler_calls           = 0;
		self::$pulled_by               = [];
		self::$own_email               = false;
	}
}
