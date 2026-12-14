<?php
/**
 * Tests for the integrations webhook routes and request lifecycle.
 *
 * @package Newspack\Tests\Unit\Integrations
 */

namespace Newspack\Tests\Unit\Integrations;

use Newspack\Reader_Activation\Integrations;
use Newspack\Reader_Activation\Integrations\Contact_Cron;
use Newspack\Reader_Activation\Integrations\Contact_Pull;
use Newspack\Reader_Activation\Integrations\Webhook_Log;
use Newspack\Reader_Activation\Integrations\Webhook_Result;
use Newspack\Reader_Activation\Integrations\Webhooks;
use Newspack\Reader_Data;

require_once __DIR__ . '/class-webhook-sample-integration.php';

/**
 * Webhooks test case.
 *
 * Whatever an endpoint is sent, the platform gets an answer and the request
 * gets exactly one row in the log.
 *
 * @group integrations
 * @group webhook-log
 */
class Test_Webhooks extends \WP_UnitTestCase {

	const ROUTE = '/newspack/v1/integrations/hooks/webhooks/contact-updated';

	/**
	 * The integration receiving the requests.
	 *
	 * @var \Webhook_Sample_Integration
	 */
	private $integration;

	/**
	 * A reader the requests refer to.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * Set up the test environment before each test.
	 */
	public function set_up() {
		parent::set_up();
		\Webhook_Sample_Integration::reset();
		$this->reset_integrations();
		$this->integration = new \Webhook_Sample_Integration( 'hooks', 'Hooks' );
		Integrations::register( $this->integration );
		Integrations::enable( 'hooks' );
		$this->integration->register_webhooks();
		update_option( 'newspack_integration_incoming_fields_hooks', [ 'level' => [ 'name' => 'Level' ] ] );
		$this->user_id = $this->factory()->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => 'reader@example.com',
			]
		);
		$this->start_rest_server();
		$write_failure_reported = new \ReflectionProperty( Webhook_Log::class, 'write_failure_reported' );
		$write_failure_reported->setAccessible( true );
		$write_failure_reported->setValue( null, false );
	}

	/**
	 * Tear down the test environment after each test.
	 */
	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		delete_option( 'newspack_integration_incoming_fields_hooks' );
		delete_option( 'newspack_integration_incoming_fields_other' );
		delete_option( Integrations::OPTION_NAME );
		\Webhook_Sample_Integration::reset();
		$this->reset_integrations();
		Integrations::register_integrations();
		parent::tear_down();
	}

	/**
	 * Reset the static integrations registry so each test starts clean.
	 */
	private function reset_integrations() {
		$property = ( new \ReflectionClass( Integrations::class ) )->getProperty( 'integrations' );
		$property->setAccessible( true );
		$property->setValue( null, [] );
	}

	/**
	 * Start a REST server that knows the routes of the registered integrations.
	 */
	private function start_rest_server() {
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
	}

	/**
	 * Enable a second incoming field, so one write can pass and another fail.
	 */
	private function enable_level_and_plan() {
		update_option(
			'newspack_integration_incoming_fields_hooks',
			[
				'level' => [ 'name' => 'Level' ],
				'plan'  => [ 'name' => 'Plan' ],
			]
		);
	}

	/**
	 * Send a request to an endpoint.
	 *
	 * @param string $route  The route.
	 * @param string $method The HTTP method.
	 * @return \WP_REST_Response
	 */
	private function send( string $route = self::ROUTE, string $method = 'POST' ) {
		return rest_do_request( new \WP_REST_Request( $method, $route ) );
	}

	/**
	 * Every row of an integration, newest first.
	 *
	 * @param string $integration_id The integration.
	 * @return array[]
	 */
	private function rows( string $integration_id = 'hooks' ): array {
		return Webhook_Log::query(
			[
				'integration_id' => $integration_id,
				'per_page'       => 100,
			]
		)['items'];
	}

	/**
	 * The one row a request must have written.
	 *
	 * @return array
	 */
	private function last_row(): array {
		$rows = $this->rows();
		$this->assertCount( 1, $rows, 'The request wrote exactly one row.' );
		return $rows[0];
	}

	/**
	 * Whether a reader is staged for the pull queue.
	 *
	 * @param int $user_id The reader.
	 * @return bool
	 */
	private function is_staged( int $user_id ): bool {
		return '' !== get_user_meta( $user_id, Contact_Cron::PULL_PENDING_META, true );
	}

	/**
	 * Assert a response's status code and body.
	 *
	 * @param \WP_REST_Response $response The response.
	 * @param int               $status   The expected status code.
	 * @param array             $body     The expected body.
	 */
	private function assert_response( $response, int $status, array $body ) {
		$this->assertSame( $status, $response->get_status() );
		$this->assertSame( $body, $response->get_data() );
	}

	/**
	 * The route is there whether or not the integration is on, so a request
	 * to a disabled integration is answered and logged by us.
	 */
	public function test_route_exists_for_each_declared_endpoint_even_when_the_integration_is_disabled() {
		Integrations::disable( 'hooks' );
		$this->start_rest_server();

		$routes = rest_get_server()->get_routes();
		$found  = array_filter( array_keys( $routes ), fn( $route ) => false !== strpos( $route, '/integrations/' ) && false !== strpos( $route, 'hooks' ) );

		$this->assertCount( 2, $found );
		$this->assertSame( 'integration_inactive', $this->send( '/newspack/v1/integrations/hooks/webhooks/ping', 'GET' )->get_data()['code'], 'Our route answered, not the REST server.' );
		$this->assertSame( 'rest_no_route', $this->send( '/newspack/v1/integrations/hooks/webhooks/undeclared' )->get_data()['code'] );
		$this->assertSame( 'rest_no_route', $this->send( self::ROUTE, 'GET' )->get_data()['code'], 'An endpoint answers only the methods it declared.' );
	}

	/**
	 * A request is handled by the endpoint its URL names. A query argument or
	 * a body key called `endpoint` or `integration_id` is the platform's data,
	 * or an attempt to pick another handler, and decides nothing.
	 *
	 * @dataProvider requests_naming_another_endpoint
	 *
	 * @param callable $add_params Adds the conflicting parameters to a request.
	 */
	public function test_the_url_decides_which_endpoint_handles_a_request( callable $add_params ) {
		\Webhook_Sample_Integration::$next_result = Webhook_Result::ignored( 'handled-by-contact-updated' );
		$request                                  = new \WP_REST_Request( 'POST', self::ROUTE );
		$add_params( $request );

		$response = rest_get_server()->dispatch( $request );

		$this->assert_response(
			$response,
			200,
			[
				'status' => 'ignored',
				'code'   => 'handled-by-contact-updated',
			]
		);
		$row = $this->last_row();
		$this->assertSame( 'contact-updated', $row['endpoint'] );
		$this->assertSame( [ 'contact-updated' ], \Webhook_Sample_Integration::$authenticated_endpoints );
	}

	/**
	 * Data provider.
	 *
	 * @return array[]
	 */
	public function requests_naming_another_endpoint() {
		return [
			'query arguments' => [
				function ( $request ) {
					$request->set_query_params(
						[
							'endpoint'       => 'ping',
							'integration_id' => 'other',
						]
					);
				},
			],
			'a JSON body'     => [
				function ( $request ) {
					$request->set_header( 'Content-Type', 'application/json' );
					$request->set_body( '{"endpoint":"ping","integration_id":"other"}' );
				},
			],
			'a form body'     => [
				function ( $request ) {
					$request->set_body_params(
						[
							'endpoint'       => 'no-such-endpoint',
							'integration_id' => 'no-such-integration',
						]
					);
				},
			],
		];
	}

	/**
	 * Unauthenticated requests cannot make up endpoint names to add a log row
	 * each: they are all rejections of the endpoint they were sent to.
	 */
	public function test_made_up_endpoint_names_do_not_add_log_rows() {
		\Webhook_Sample_Integration::$auth_result = new \WP_Error( 'bad_signature', 'Signature mismatch.' );
		foreach ( [ 'junk-1', 'junk-2', 'junk-3' ] as $made_up ) {
			$request = new \WP_REST_Request( 'POST', self::ROUTE );
			$request->set_query_params( [ 'endpoint' => $made_up ] );
			rest_get_server()->dispatch( $request );
		}

		$row = $this->last_row();
		$this->assertSame( 'contact-updated', $row['endpoint'] );
		$this->assertSame( 2, $row['repeat_count'] );
	}

	/**
	 * A disabled integration answers 404 and never reaches authentication.
	 */
	public function test_disabled_integration_answers_404_and_logs_rejected_integration_inactive() {
		Integrations::disable( 'hooks' );

		$response = $this->send();

		$this->assert_response(
			$response,
			404,
			[
				'status' => 'rejected',
				'code'   => 'integration_inactive',
			]
		);
		$row = $this->last_row();
		$this->assertSame( Webhook_Log::STATUS_REJECTED, $row['status'] );
		$this->assertSame( 404, $row['http_status'] );
		$this->assertSame( 'integration_inactive', $row['error_code'] );
		$this->assertSame( 'contact-updated', $row['endpoint'] );
		$this->assertSame( 'POST', $row['method'] );
		$this->assertSame( [], \Webhook_Sample_Integration::$authenticated_endpoints );
		$this->assertSame( 0, \Webhook_Sample_Integration::$handler_calls );
	}

	/**
	 * Enabled but not connected is inactive too.
	 */
	public function test_integration_not_set_up_answers_404_and_logs_rejected_integration_inactive() {
		\Webhook_Sample_Integration::$is_set_up_value = false;

		$response = $this->send();

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'integration_inactive', $this->last_row()['error_code'] );
		$this->assertSame( 0, \Webhook_Sample_Integration::$handler_calls );
	}

	/**
	 * A request the integration does not recognise is refused with its reason.
	 */
	public function test_failed_authentication_answers_401_and_logs_rejected_with_the_error_code() {
		\Webhook_Sample_Integration::$auth_result = new \WP_Error( 'bad_signature', 'Signature mismatch.' );

		$response = $this->send();

		$this->assert_response(
			$response,
			401,
			[
				'status' => 'rejected',
				'code'   => 'bad_signature',
			]
		);
		$row = $this->last_row();
		$this->assertSame( Webhook_Log::STATUS_REJECTED, $row['status'] );
		$this->assertSame( 401, $row['http_status'] );
		$this->assertSame( 'bad_signature', $row['error_code'] );
		$this->assertSame( 'Signature mismatch.', $row['error_message'] );
		$this->assertSame( [ 'contact-updated' ], \Webhook_Sample_Integration::$authenticated_endpoints );
		$this->assertSame( 0, \Webhook_Sample_Integration::$handler_calls );
	}

	/**
	 * Only `true` lets a request through.
	 *
	 * @dataProvider authentication_results_that_are_not_true
	 *
	 * @param mixed $auth_result What authenticate_webhook() returned.
	 */
	public function test_authentication_returning_false_is_rejected( $auth_result ) {
		\Webhook_Sample_Integration::$auth_result = $auth_result;

		$response = $this->send();

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'authentication_failed', $this->last_row()['error_code'] );
		$this->assertSame( 0, \Webhook_Sample_Integration::$handler_calls );
	}

	/**
	 * Data provider.
	 *
	 * @return array[]
	 */
	public function authentication_results_that_are_not_true() {
		return [
			'false'  => [ false ],
			'null'   => [ null ],
			'1'      => [ 1 ],
			'string' => [ 'yes' ],
		];
	}

	/**
	 * An authenticator that throws has not authenticated anything. A request
	 * that makes it throw, such as one sent without the signature header it
	 * expects, is refused like any other, and repeats collapse into one row:
	 * otherwise anyone could fill the log before authentication.
	 */
	public function test_an_authenticator_that_throws_is_a_rejection_that_collapses() {
		$throw = function () {
			throw new \TypeError( 'hash_equals(): Argument #2 must be of type string, null given' );
		};
		add_filter( 'newspack_test_webhook_authentication', $throw );

		$first  = $this->send();
		$second = $this->send();
		remove_filter( 'newspack_test_webhook_authentication', $throw );

		$this->assert_response(
			$first,
			401,
			[
				'status' => 'rejected',
				'code'   => 'authentication_error',
			]
		);
		$this->assertSame( 401, $second->get_status() );
		$row = $this->last_row();
		$this->assertSame( Webhook_Log::STATUS_REJECTED, $row['status'] );
		$this->assertSame( 1, $row['repeat_count'] );
		$this->assertStringContainsString( 'TypeError', $row['error_message'] );
		$this->assertSame( 0, \Webhook_Sample_Integration::$handler_calls );
	}

	/**
	 * Messages from integrations and platforms like to name the contact.
	 */
	public function test_addresses_in_a_logged_message_are_masked() {
		\Webhook_Sample_Integration::$auth_result = new \WP_Error( 'unknown_sender', 'No contact for reader@example.com, or for /contacts?email=reader%40example.com.' );

		$this->send();

		$this->assertSame( 'No contact for [email], or for /contacts?email=[email].', $this->last_row()['error_message'] );
	}

	/**
	 * The routes are not advertised in the public index of the REST API.
	 */
	public function test_routes_are_left_out_of_the_rest_index() {
		$index  = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/newspack/v1' ) )->get_data();
		$listed = array_filter( array_keys( $index['routes'] ), fn( $route ) => false !== strpos( $route, '/integrations/' ) && false !== strpos( $route, '/webhooks/' ) );

		$this->assertSame( [], $listed );
	}

	/**
	 * A handler that throws, as one reading a missing key of a malformed body
	 * does, is the site's failure: answered, logged, and no fatal.
	 */
	public function test_handler_exception_answers_500_and_logs_failed() {
		\Webhook_Sample_Integration::$next_exception = new \TypeError( 'Cannot access offset of type string: reader@example.com' );

		$response = $this->send();

		$this->assert_response(
			$response,
			500,
			[
				'status' => 'failed',
				'code'   => 'handler_exception',
			]
		);
		$row = $this->last_row();
		$this->assertSame( Webhook_Log::STATUS_FAILED, $row['status'] );
		$this->assertSame( 500, $row['http_status'] );
		$this->assertSame( 'handler_exception', $row['error_code'] );
		$this->assertStringContainsString( 'TypeError', $row['error_message'] );
		$this->assertStringNotContainsString( 'reader@example.com', $row['error_message'], 'An exception message can quote the payload, so it is not kept.' );
		$this->assertFalse( Webhooks::is_handling_request() );
	}

	/**
	 * The REST server refuses a body that claims to be JSON and is not, before
	 * any callback runs. For a webhook that would be a request nobody logged,
	 * so it goes through the lifecycle like any other: the integration is
	 * checked, the request authenticated, and the handler decides.
	 */
	public function test_a_malformed_json_body_is_handled_and_logged() {
		\Webhook_Sample_Integration::$next_result = function ( $request ) {
			return null === $request->get_json_params()
				? Webhook_Result::error( 'bad_payload', 'The body is not JSON.', 400 )
				: Webhook_Result::ignored( 'parsed' );
		};
		$request = new \WP_REST_Request( 'POST', self::ROUTE );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( 'not json at all' );

		$response = rest_get_server()->dispatch( $request );

		$this->assert_response(
			$response,
			400,
			[
				'status' => 'failed',
				'code'   => 'bad_payload',
			]
		);
		$this->assertSame( Webhook_Log::STATUS_FAILED, $this->last_row()['status'] );
		$this->assertSame( 1, \Webhook_Sample_Integration::$handler_calls );
	}

	/**
	 * A malformed body from a sender that fails authentication is a rejection
	 * like any other, and never reaches the handler.
	 */
	public function test_a_malformed_json_body_is_still_authenticated() {
		\Webhook_Sample_Integration::$auth_result = new \WP_Error( 'bad_signature', 'Signature mismatch.' );
		$request                                  = new \WP_REST_Request( 'POST', self::ROUTE );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( '{"truncated":' );

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'bad_signature', $this->last_row()['error_code'] );
		$this->assertSame( 0, \Webhook_Sample_Integration::$handler_calls );
	}

	/**
	 * Other routes keep the REST server's own answer to a malformed body.
	 */
	public function test_a_malformed_json_body_on_another_route_is_still_refused() {
		$request = new \WP_REST_Request( 'POST', '/wp/v2/posts' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( 'not json at all' );

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_json', $response->get_data()['code'] );
	}

	/**
	 * A handler must say what it wants done.
	 *
	 * @dataProvider handler_returns_that_are_not_a_result
	 *
	 * @param mixed $returned What the handler returned.
	 */
	public function test_handler_returning_a_non_result_answers_500_and_logs_failed( $returned ) {
		\Webhook_Sample_Integration::$next_result = $returned;

		$response = $this->send();

		$this->assertSame( 500, $response->get_status() );
		$row = $this->last_row();
		$this->assertSame( Webhook_Log::STATUS_FAILED, $row['status'] );
		$this->assertSame( 'invalid_handler_result', $row['error_code'] );
	}

	/**
	 * Data provider.
	 *
	 * @return array[]
	 */
	public function handler_returns_that_are_not_a_result() {
		return [
			'nothing'  => [ null ],
			'true'     => [ true ],
			'an array' => [ [ 'status' => 'success' ] ],
			'an error' => [ new \WP_Error( 'x', 'y' ) ],
		];
	}

	/**
	 * A handler's own error decides the status code and the code logged.
	 */
	public function test_error_result_uses_its_http_status_and_code() {
		\Webhook_Sample_Integration::$next_result = Webhook_Result::error( 'bad_payload', 'No contact in the payload for reader@example.com.', 400 );

		$response = $this->send();

		$this->assert_response(
			$response,
			400,
			[
				'status' => 'failed',
				'code'   => 'bad_payload',
			]
		);
		$row = $this->last_row();
		$this->assertSame( Webhook_Log::STATUS_FAILED, $row['status'] );
		$this->assertSame( 400, $row['http_status'] );
		$this->assertSame( 'No contact in the payload for [email].', $row['error_message'], 'An address in a message is masked.' );
	}

	/**
	 * Nothing to do is a 200, so the platform does not send it again.
	 */
	public function test_ignored_result_answers_200_and_logs_ignored() {
		\Webhook_Sample_Integration::$next_result = Webhook_Result::ignored( 'event_not_handled' );

		$response = $this->send();

		$this->assert_response(
			$response,
			200,
			[
				'status' => 'ignored',
				'code'   => 'event_not_handled',
			]
		);
		$row = $this->last_row();
		$this->assertSame( Webhook_Log::STATUS_IGNORED, $row['status'] );
		$this->assertSame( '', $row['action'] );
		$this->assertSame( 0, $row['user_id'] );
	}

	/**
	 * The store shape: values from the payload are stored, and the log and
	 * the response name the field, never its value.
	 */
	public function test_store_updates_the_reader_and_logs_success_with_field_keys_only() {
		\Webhook_Sample_Integration::$next_result = Webhook_Result::store(
			' Reader@Example.com ',
			[
				'level'   => 'gold-secret-value',
				'ignored' => 'not an incoming field',
			]
		);

		$response = $this->send();

		$this->assert_response( $response, 200, [ 'status' => 'success' ] );
		$this->assertSame( '"gold-secret-value"', Reader_Data::get_data( $this->user_id, 'level' ) );
		$row = $this->last_row();
		$this->assertSame( 'store', $row['action'] );
		$this->assertSame( Webhook_Log::STATUS_SUCCESS, $row['status'] );
		$this->assertSame( 200, $row['http_status'] );
		$this->assertSame( $this->user_id, $row['user_id'] );
		$this->assertSame( 'reader@example.com', $row['email'] );
		$this->assertSame( [ 'level' ], $row['fields'] );
		$this->assertSame( 0, $row['reader_created'] );
		$this->assertStringNotContainsString( 'gold-secret-value', wp_json_encode( $row ) );
		$this->assertStringNotContainsString( 'gold-secret-value', wp_json_encode( $response->get_data() ) );
		$this->assertSame( 0, \Webhook_Sample_Integration::$pull_count, 'A store never calls the platform back.' );
	}

	/**
	 * A contact Newspack has no account for is not an error the platform
	 * should retry.
	 *
	 * @dataProvider readers_a_store_cannot_use
	 *
	 * @param mixed  $reader The reader reference.
	 * @param string $code   The code logged.
	 */
	public function test_store_for_an_unknown_reader_logs_ignored_reader_not_found_with_200( $reader, $code ) {
		$this->factory()->user->create(
			[
				'role'       => 'administrator',
				'user_email' => 'staff@example.com',
			]
		);
		$users                                    = count_users()['total_users'];
		\Webhook_Sample_Integration::$next_result = Webhook_Result::store( $reader, [ 'level' => 'gold' ] );

		$response = $this->send();

		$this->assert_response(
			$response,
			200,
			[
				'status' => 'ignored',
				'code'   => $code,
			]
		);
		$row = $this->last_row();
		$this->assertSame( Webhook_Log::STATUS_IGNORED, $row['status'] );
		$this->assertSame( 'store', $row['action'] );
		$this->assertSame( '', $row['email'], 'An address that matched no reader is not kept.' );
		$this->assertSame( $users, count_users()['total_users'] );
	}

	/**
	 * Data provider.
	 *
	 * @return array[]
	 */
	public function readers_a_store_cannot_use() {
		return [
			'unknown address' => [ 'nobody@example.com', 'reader_not_found' ],
			'unknown user ID' => [ 999999, 'reader_not_found' ],
			'not an address'  => [ 'not-an-email', 'invalid_email' ],
			'a staff account' => [ 'staff@example.com', 'not_a_reader' ],
		];
	}

	/**
	 * A store may create the reader, and the row says so.
	 */
	public function test_store_with_create_if_missing_creates_the_reader_and_marks_the_row() {
		\Webhook_Sample_Integration::$next_result = Webhook_Result::store(
			'new@example.com',
			[ 'level' => 'gold' ],
			[
				'create_if_missing' => true,
				'display_name'      => 'New Reader',
			]
		);

		$response = $this->send();

		$this->assert_response( $response, 200, [ 'status' => 'success' ] );
		$user = get_user_by( 'email', 'new@example.com' );
		$this->assertInstanceOf( \WP_User::class, $user );
		$row = $this->last_row();
		$this->assertSame( 1, $row['reader_created'] );
		$this->assertSame( $user->ID, $row['user_id'] );
		$this->assertSame( 'new@example.com', $row['email'] );
		$this->assertSame( [ 'level' ], $row['fields'] );
		$this->assertSame( 0, get_current_user_id() );
	}

	/**
	 * A reader is created whether or not the payload holds anything to store.
	 */
	public function test_store_with_create_if_missing_creates_the_reader_with_nothing_to_store() {
		\Webhook_Sample_Integration::$next_result = Webhook_Result::store( 'new@example.com', [], [ 'create_if_missing' => true ] );

		$response = $this->send();

		$this->assert_response( $response, 200, [ 'status' => 'success' ] );
		$user = get_user_by( 'email', 'new@example.com' );
		$this->assertInstanceOf( \WP_User::class, $user );
		$row = $this->last_row();
		$this->assertSame( 1, $row['reader_created'] );
		$this->assertSame( $user->ID, $row['user_id'] );
		$this->assertSame( [], $row['fields'] );
	}

	/**
	 * A value that cannot be written is the site's failure.
	 */
	public function test_store_with_a_write_error_answers_500_and_logs_failed() {
		// Reader_Data refuses a new key for a reader at the item cap.
		add_filter( 'newspack_reader_data_max_items', '__return_zero' );
		\Webhook_Sample_Integration::$next_result = Webhook_Result::store( 'reader@example.com', [ 'level' => 'gold' ] );

		$response = $this->send();
		remove_filter( 'newspack_reader_data_max_items', '__return_zero' );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'failed', $response->get_data()['status'] );
		$row = $this->last_row();
		$this->assertSame( Webhook_Log::STATUS_FAILED, $row['status'] );
		$this->assertSame( 'reader_data_write_failed', $row['error_code'] );
		$this->assertSame( $this->user_id, $row['user_id'] );
	}

	/**
	 * A store refused on one field may have written another first. The row is
	 * a failure and still names what changed, which may include access.
	 */
	public function test_store_refused_on_one_field_still_logs_the_fields_that_changed() {
		$this->enable_level_and_plan();
		Reader_Data::update_item( $this->user_id, 'level', '"silver"' );
		// Reader_Data refuses a new key for a reader at the item cap, and
		// still updates a key the reader has.
		add_filter( 'newspack_reader_data_max_items', '__return_zero' );
		\Webhook_Sample_Integration::$next_result = Webhook_Result::store(
			'reader@example.com',
			[
				'level' => 'gold',
				'plan'  => 'pro',
			]
		);

		$response = $this->send();
		remove_filter( 'newspack_reader_data_max_items', '__return_zero' );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( '"gold"', Reader_Data::get_data( $this->user_id, 'level' ) );
		$row = $this->last_row();
		$this->assertSame( Webhook_Log::STATUS_FAILED, $row['status'] );
		$this->assertSame( 'reader_data_write_failed', $row['error_code'] );
		$this->assertSame( [ 'level' ], $row['fields'] );
	}

	/**
	 * With incoming sync off, or no incoming field enabled, nothing is stored.
	 *
	 * @dataProvider single_reader_results
	 *
	 * @param callable $result Builds the handler's result.
	 */
	public function test_store_when_pull_is_disabled_logs_ignored_pull_disabled( callable $result ) {
		\Webhook_Sample_Integration::$next_result = $result();
		\Webhook_Sample_Integration::$pull_data   = [ 'level' => 'gold' ];
		$this->integration->update_settings_field_value( 'incoming_sync_enabled', false );

		$response = $this->send();
		delete_option( \Newspack\Reader_Activation\Integration::SETTINGS_OPTION_PREFIX . 'hooks_incoming_sync_enabled' );

		$this->assert_response(
			$response,
			200,
			[
				'status' => 'ignored',
				'code'   => 'pull_disabled',
			]
		);
		$this->assertSame( Webhook_Log::STATUS_IGNORED, $this->last_row()['status'] );
		$this->assertFalse( Reader_Data::get_data( $this->user_id, 'level' ) );
		$this->assertSame( 0, \Webhook_Sample_Integration::$pull_count );
	}

	/**
	 * No incoming field enabled is the same as incoming sync being off.
	 *
	 * @dataProvider single_reader_results
	 *
	 * @param callable $result Builds the handler's result.
	 */
	public function test_single_reader_results_are_ignored_without_incoming_fields( callable $result ) {
		\Webhook_Sample_Integration::$next_result = $result();
		delete_option( 'newspack_integration_incoming_fields_hooks' );

		$response = $this->send();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'pull_disabled', $this->last_row()['error_code'] );
	}

	/**
	 * Data provider.
	 *
	 * @return array[]
	 */
	public function single_reader_results() {
		return [
			'store' => [ fn() => Webhook_Result::store( 'reader@example.com', [ 'level' => 'gold' ] ) ],
			'pull'  => [ fn() => Webhook_Result::pull( 'reader@example.com' ) ],
		];
	}

	/**
	 * The pull shape: the values are fetched from the integration that sent
	 * the request, and from no other.
	 */
	public function test_pull_fetches_from_the_sending_integration_only_and_logs_success() {
		$other = new \Webhook_Sample_Integration( 'other', 'Other' );
		Integrations::register( $other );
		Integrations::enable( 'other' );
		update_option( 'newspack_integration_incoming_fields_other', [ 'level' => [ 'name' => 'Level' ] ] );
		\Webhook_Sample_Integration::$pull_data   = [ 'level' => 'gold' ];
		\Webhook_Sample_Integration::$next_result = Webhook_Result::pull( $this->user_id );

		$response = $this->send();

		$this->assert_response( $response, 200, [ 'status' => 'success' ] );
		$this->assertSame( [ 'hooks' ], \Webhook_Sample_Integration::$pulled_by );
		$this->assertSame( '"gold"', Reader_Data::get_data( $this->user_id, 'level' ) );
		$row = $this->last_row();
		$this->assertSame( 'pull', $row['action'] );
		$this->assertSame( Webhook_Log::STATUS_SUCCESS, $row['status'] );
		$this->assertSame( $this->user_id, $row['user_id'] );
		$this->assertSame( 'reader@example.com', $row['email'] );
		$this->assertSame( [ 'level' ], $row['fields'] );
		$this->assertFalse( $this->is_staged( $this->user_id ) );
		$this->assertSame( [], $this->rows( 'other' ) );
	}

	/**
	 * The platform has no such contact: nothing to pull, and no retry.
	 */
	public function test_pull_with_contact_not_found_at_the_platform_logs_ignored() {
		\Webhook_Sample_Integration::$pull_should_fail = true;
		\Webhook_Sample_Integration::$pull_error_code  = \Newspack\Reader_Activation\Integration::CONTACT_NOT_FOUND_ERROR_CODE;
		\Webhook_Sample_Integration::$next_result      = Webhook_Result::pull( 'reader@example.com' );

		$response = $this->send();

		$this->assert_response(
			$response,
			200,
			[
				'status' => 'ignored',
				'code'   => 'contact_not_found',
			]
		);
		$this->assertSame( Webhook_Log::STATUS_IGNORED, $this->last_row()['status'] );
		$this->assertFalse( $this->is_staged( $this->user_id ) );
	}

	/**
	 * The platform could not be reached: the reader is staged for the pull
	 * queue and the platform is told the request was taken.
	 */
	public function test_pull_with_a_transient_error_stages_the_reader_and_logs_queued_with_the_error() {
		\Webhook_Sample_Integration::$pull_should_fail = true;
		\Webhook_Sample_Integration::$next_result      = Webhook_Result::pull( 'reader@example.com' );

		$response = $this->send();

		$this->assert_response(
			$response,
			200,
			[
				'status' => 'queued',
				'code'   => 'mock_pull_error',
			]
		);
		$row = $this->last_row();
		$this->assertSame( Webhook_Log::STATUS_QUEUED, $row['status'] );
		$this->assertSame( 'pull', $row['action'] );
		$this->assertSame( 'mock_pull_error', $row['error_code'] );
		$this->assertSame( 'Mock pull failed', $row['error_message'] );
		$this->assertSame( $this->user_id, $row['user_id'] );
		$this->assertTrue( $this->is_staged( $this->user_id ) );
	}

	/**
	 * An error no retry can fix is a failure.
	 */
	public function test_pull_with_a_permanent_error_answers_500_and_logs_failed() {
		\Webhook_Sample_Integration::$pull_data   = 'not an array';
		\Webhook_Sample_Integration::$next_result = Webhook_Result::pull( 'reader@example.com' );

		$response = $this->send();

		$this->assertSame( 500, $response->get_status() );
		$row = $this->last_row();
		$this->assertSame( Webhook_Log::STATUS_FAILED, $row['status'] );
		$this->assertSame( 'invalid_pull_payload', $row['error_code'] );
		$this->assertFalse( $this->is_staged( $this->user_id ) );
	}

	/**
	 * A pull refused on one field may have written another first, like a store.
	 */
	public function test_pull_refused_on_one_field_still_logs_the_fields_that_changed() {
		$this->enable_level_and_plan();
		Reader_Data::update_item( $this->user_id, 'level', '"silver"' );
		add_filter( 'newspack_reader_data_max_items', '__return_zero' );
		\Webhook_Sample_Integration::$pull_data   = [
			'level' => 'gold',
			'plan'  => 'pro',
		];
		\Webhook_Sample_Integration::$next_result = Webhook_Result::pull( 'reader@example.com' );

		$response = $this->send();
		remove_filter( 'newspack_reader_data_max_items', '__return_zero' );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( '"gold"', Reader_Data::get_data( $this->user_id, 'level' ) );
		$row = $this->last_row();
		$this->assertSame( Webhook_Log::STATUS_FAILED, $row['status'] );
		$this->assertSame( 'reader_data_write_failed', $row['error_code'] );
		$this->assertSame( [ 'level' ], $row['fields'] );
	}

	/**
	 * An exception during a pull is logged like one thrown in a handler: its
	 * message can quote a reader's values, so it is not kept.
	 */
	public function test_an_exception_during_a_pull_is_logged_without_its_message() {
		\Webhook_Sample_Integration::$pull_data   = [ 'level' => 'gold' ];
		\Webhook_Sample_Integration::$next_result = Webhook_Result::pull( 'reader@example.com' );
		$throw                                    = function () {
			throw new \RuntimeException( 'Could not handle level "gold" of the reader.' );
		};
		add_action( 'newspack_integration_contact_data_before_change', $throw );

		$response = $this->send();
		remove_action( 'newspack_integration_contact_data_before_change', $throw );

		$this->assert_response(
			$response,
			200,
			[
				'status' => 'queued',
				'code'   => 'pull_exception',
			]
		);
		$row = $this->last_row();
		$this->assertSame( 'pull_exception', $row['error_code'] );
		$this->assertStringContainsString( 'RuntimeException thrown at', $row['error_message'] );
		$this->assertStringNotContainsString( 'gold', $row['error_message'] );
		$this->assertTrue( $this->is_staged( $this->user_id ) );
	}

	/**
	 * Only a store that asks for it creates a reader.
	 */
	public function test_pull_never_creates_a_reader() {
		$users                                    = count_users()['total_users'];
		\Webhook_Sample_Integration::$next_result = Webhook_Result::pull( 'nobody@example.com' );

		$response = $this->send();

		$this->assert_response(
			$response,
			200,
			[
				'status' => 'ignored',
				'code'   => 'reader_not_found',
			]
		);
		$this->assertSame( 'pull', $this->last_row()['action'] );
		$this->assertSame( $users, count_users()['total_users'] );
		$this->assertSame( 0, \Webhook_Sample_Integration::$pull_count );
	}

	/**
	 * A payload naming several contacts does no per-reader work in the
	 * request: the known readers are staged and the cron pulls them.
	 */
	public function test_queue_pull_stages_known_readers_and_does_no_pull_in_the_request() {
		$second                                   = $this->factory()->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => 'second@example.com',
			]
		);
		$third                                    = $this->factory()->user->create( [ 'role' => 'subscriber' ] );
		\Webhook_Sample_Integration::$next_result = Webhook_Result::queue_pull( [ 'reader@example.com', 'second@example.com', $third, 'nobody@example.com' ] );

		$response = $this->send();

		$this->assert_response( $response, 200, [ 'status' => 'queued' ] );
		$row = $this->last_row();
		$this->assertSame( Webhook_Log::STATUS_QUEUED, $row['status'] );
		$this->assertSame( 'queue_pull', $row['action'] );
		$this->assertSame( 3, $row['readers_count'] );
		$this->assertSame( 1, $row['readers_unknown'] );
		$this->assertSame( 0, $row['user_id'] );
		$this->assertSame( '', $row['email'] );
		$this->assertSame( 0, \Webhook_Sample_Integration::$pull_count );
		foreach ( [ $this->user_id, $second, $third ] as $user_id ) {
			$this->assertTrue( $this->is_staged( $user_id ) );
		}
	}

	/**
	 * The counts are of readers, not of entries.
	 */
	public function test_queue_pull_counts_a_repeated_reader_once() {
		\Webhook_Sample_Integration::$next_result = Webhook_Result::queue_pull( [ 'reader@example.com', ' READER@example.com ', $this->user_id, 'nobody@example.com', 'nobody@example.com' ] );

		$this->send();

		$row = $this->last_row();
		$this->assertSame( 1, $row['readers_count'] );
		$this->assertSame( 1, $row['readers_unknown'] );
		$this->assertCount( 1, get_user_meta( $this->user_id, Contact_Cron::PULL_PENDING_META, false ) );
	}

	/**
	 * Entries that name nobody are counted and skipped.
	 */
	public function test_queue_pull_ignores_invalid_entries_without_failing() {
		\Webhook_Sample_Integration::$next_result = Webhook_Result::queue_pull( [ 'reader@example.com', '', 0, 'not-an-email', null, [ 'nested' ] ] );

		$response = $this->send();

		$this->assertSame( 200, $response->get_status() );
		$row = $this->last_row();
		$this->assertSame( Webhook_Log::STATUS_QUEUED, $row['status'] );
		$this->assertSame( 1, $row['readers_count'] );
		$this->assertSame( 5, $row['readers_unknown'] );
	}

	/**
	 * A batch with nobody in it is nothing to do.
	 */
	public function test_queue_pull_of_no_readers_is_ignored() {
		\Webhook_Sample_Integration::$next_result = Webhook_Result::queue_pull( [] );

		$response = $this->send();

		$this->assert_response(
			$response,
			200,
			[
				'status' => 'ignored',
				'code'   => 'no_readers',
			]
		);
	}

	/**
	 * A batch over the limit is refused whole, so the platform splits it.
	 */
	public function test_queue_pull_over_the_cap_stages_nothing_and_answers_413() {
		$readers                                  = array_fill( 0, Webhooks::MAX_QUEUED_READERS, 'nobody@example.com' );
		$readers[]                                = 'reader@example.com';
		\Webhook_Sample_Integration::$next_result = Webhook_Result::queue_pull( $readers );

		$response = $this->send();

		$this->assertSame( 501, count( $readers ) );
		$this->assert_response(
			$response,
			413,
			[
				'status' => 'rejected',
				'code'   => 'too_many_readers',
			]
		);
		$row = $this->last_row();
		$this->assertSame( Webhook_Log::STATUS_REJECTED, $row['status'] );
		$this->assertSame( 'queue_pull', $row['action'] );
		$this->assertSame( 0, $row['readers_count'] );
		$this->assertFalse( $this->is_staged( $this->user_id ) );
	}

	/**
	 * The limit is filterable.
	 */
	public function test_queue_pull_cap_is_filterable() {
		$second = $this->factory()->user->create( [ 'role' => 'subscriber' ] );
		$lower  = fn() => 1;
		add_filter( 'newspack_integrations_webhook_max_queued_readers', $lower );
		\Webhook_Sample_Integration::$next_result = Webhook_Result::queue_pull( [ $this->user_id, $second ] );

		$response = $this->send();
		remove_filter( 'newspack_integrations_webhook_max_queued_readers', $lower );

		$this->assertSame( 413, $response->get_status() );
	}

	/**
	 * With the sender's incoming sync off, a batch stages nobody: the queue
	 * would pull those readers from the other integrations instead.
	 */
	public function test_queue_pull_when_pull_is_disabled_stages_nobody() {
		$second                                   = $this->factory()->user->create( [ 'role' => 'subscriber' ] );
		\Webhook_Sample_Integration::$next_result = Webhook_Result::queue_pull( [ $this->user_id, $second ] );
		$this->integration->update_settings_field_value( 'incoming_sync_enabled', false );

		$response = $this->send();
		delete_option( \Newspack\Reader_Activation\Integration::SETTINGS_OPTION_PREFIX . 'hooks_incoming_sync_enabled' );

		$this->assert_response(
			$response,
			200,
			[
				'status' => 'ignored',
				'code'   => 'pull_disabled',
			]
		);
		$this->assertFalse( $this->is_staged( $this->user_id ) );
		$this->assertFalse( $this->is_staged( $second ) );
	}

	/**
	 * A batch stages; it never creates.
	 */
	public function test_queue_pull_never_creates_readers() {
		$users                                    = count_users()['total_users'];
		\Webhook_Sample_Integration::$next_result = Webhook_Result::queue_pull( [ 'new-one@example.com', 'new-two@example.com' ] );

		$this->send();

		$this->assertSame( $users, count_users()['total_users'] );
		$this->assertSame( 2, $this->last_row()['readers_unknown'] );
	}

	/**
	 * A handler is meant to return what it wants done. One that writes
	 * readers itself, in a loop, is not stopped but is flagged.
	 *
	 * @expectedIncorrectUsage Newspack\Reader_Activation\Integrations\Webhooks::handle_request
	 */
	public function test_handler_that_stores_directly_more_than_once_gets_a_warning_on_its_row() {
		$user_id                                  = $this->user_id;
		$integration                              = $this->integration;
		\Webhook_Sample_Integration::$next_result = function () use ( $user_id, $integration ) {
			Contact_Pull::store_contact_data( $user_id, $integration, [ 'level' => 'gold' ] );
			Contact_Pull::store_contact_data( $user_id, $integration, [ 'level' => 'silver' ] );
			return Webhook_Result::ignored( 'done' );
		};

		$response = $this->send();

		$this->assertSame( 200, $response->get_status() );
		$row = $this->last_row();
		$this->assertSame( Webhook_Log::STATUS_IGNORED, $row['status'] );
		$this->assertSame( 'direct_store_in_handler', $row['error_code'] );
		$this->assertStringContainsString( '2', $row['error_message'] );
		$this->assertStringContainsString( 'done', $row['error_message'] );
	}

	/**
	 * One direct store is tolerated, and the framework's own store for the
	 * result is not counted at all.
	 */
	public function test_one_direct_store_is_not_flagged() {
		$user_id                                  = $this->user_id;
		$integration                              = $this->integration;
		\Webhook_Sample_Integration::$next_result = function () use ( $user_id, $integration ) {
			Contact_Pull::store_contact_data( $user_id, $integration, [ 'level' => 'gold' ] );
			return Webhook_Result::store( $user_id, [ 'level' => 'silver' ] );
		};

		$response = $this->send();

		$this->assertSame( 200, $response->get_status() );
		$row = $this->last_row();
		$this->assertSame( Webhook_Log::STATUS_SUCCESS, $row['status'] );
		$this->assertSame( '', $row['error_code'] );
	}

	/**
	 * A store made outside a webhook request is never counted.
	 */
	public function test_stores_outside_a_request_are_not_counted() {
		Contact_Pull::store_contact_data( $this->user_id, $this->integration, [ 'level' => 'gold' ] );
		Contact_Pull::store_contact_data( $this->user_id, $this->integration, [ 'level' => 'silver' ] );
		Contact_Pull::store_contact_data( $this->user_id, $this->integration, [ 'level' => 'bronze' ] );
		\Webhook_Sample_Integration::$next_result = Webhook_Result::ignored( 'done' );

		$this->send();

		$this->assertSame( 'done', $this->last_row()['error_code'] );
		$this->assertFalse( Webhooks::is_handling_request() );
	}

	/**
	 * The log failing must not cost the platform its answer or the reader
	 * their update.
	 */
	public function test_request_is_answered_when_the_log_table_is_missing() {
		\Webhook_Sample_Integration::$next_result = Webhook_Result::store( 'reader@example.com', [ 'level' => 'gold' ] );
		$lose_the_table                           = function ( $query ) {
			$is_existence_probe = 0 === stripos( ltrim( $query ), 'SHOW TABLES' ) && false !== strpos( str_replace( '\\', '', $query ), Webhook_Log::TABLE_NAME );
			return $is_existence_probe
				? "SHOW TABLES LIKE 'table_that_does_not_exist'"
				: str_replace( Webhook_Log::get_table_name(), 'table_that_does_not_exist', $query );
		};
		add_filter( 'query', $lose_the_table );

		$response = $this->send();

		remove_filter( 'query', $lose_the_table );
		Webhook_Log::maybe_create_table();
		$this->assert_response( $response, 200, [ 'status' => 'success' ] );
		$this->assertSame( '"gold"', Reader_Data::get_data( $this->user_id, 'level' ) );
		$this->assertSame( [], $this->rows() );
	}

	/**
	 * Each row says how long the request took.
	 */
	public function test_duration_is_recorded() {
		\Webhook_Sample_Integration::$next_result = function () {
			usleep( 20000 );
			return Webhook_Result::ignored( 'slow' );
		};

		$this->send();

		$this->assertGreaterThanOrEqual( 20, $this->last_row()['duration_ms'] );
	}

	/**
	 * The other endpoint of the same integration is routed to its own handler.
	 */
	public function test_each_endpoint_reaches_its_own_handler() {
		$response = $this->send( '/newspack/v1/integrations/hooks/webhooks/ping', 'GET' );

		$this->assert_response(
			$response,
			200,
			[
				'status' => 'ignored',
				'code'   => 'ping',
			]
		);
		$row = $this->last_row();
		$this->assertSame( 'ping', $row['endpoint'] );
		$this->assertSame( 'GET', $row['method'] );
		$this->assertSame( [ 'ping' ], \Webhook_Sample_Integration::$authenticated_endpoints );
	}
}
