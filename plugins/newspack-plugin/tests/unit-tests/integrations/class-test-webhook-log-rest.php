<?php
/**
 * Tests for the webhook log REST routes of the Integrations wizard.
 *
 * @package Newspack\Tests\Unit\Integrations
 */

namespace Newspack\Tests\Unit\Integrations;

use Newspack\Audience_Integrations;
use Newspack\Reader_Activation\Integrations;
use Newspack\Reader_Activation\Integrations\Webhook_Log;

require_once __DIR__ . '/class-sample-integration.php';
require_once __DIR__ . '/class-webhook-sample-integration.php';

/**
 * Webhook log REST test case.
 *
 * @group integrations
 * @group webhook-log
 */
class Test_Webhook_Log_Rest extends \WP_UnitTestCase {

	const ROUTE_BASE = '/newspack/v1/wizard/newspack-audience-integrations/settings';

	/**
	 * Set up the test environment before each test.
	 */
	public function set_up() {
		parent::set_up();
		$this->reset_integrations();
		$integration = new \Webhook_Sample_Integration( 'hooks', 'Hooks' );
		Integrations::register( $integration );
		$integration->register_webhooks();
		Integrations::register( new \Sample_Integration( 'plain', 'Plain' ) );
	}

	/**
	 * Tear down the test environment after each test.
	 */
	public function tear_down() {
		$this->reset_integrations();
		Integrations::register_integrations();
		global $wp_rest_server;
		$wp_rest_server = null;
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
	 * Record a request, overriding only what the test is about.
	 *
	 * @param array $overrides Arguments to override.
	 * @return int The row ID.
	 */
	private function record( array $overrides = [] ): int {
		return Webhook_Log::record(
			array_merge(
				[
					'integration_id' => 'hooks',
					'endpoint'       => 'contact-updated',
					'method'         => 'POST',
					'status'         => Webhook_Log::STATUS_SUCCESS,
					'http_status'    => 200,
					'action'         => 'store',
					'email'          => 'reader@example.test',
					'user_id'        => 7,
					'fields'         => [ 'level' ],
					'duration_ms'    => 12,
				],
				$overrides
			)
		);
	}

	/**
	 * A REST server with the wizard's routes, signed in as an administrator.
	 *
	 * @return \WP_REST_Server
	 */
	private function server_as_admin(): \WP_REST_Server {
		global $wp_rest_server;
		$wp_rest_server = null;
		add_action( 'rest_api_init', [ new Audience_Integrations(), 'register_api_endpoints' ] );
		$server = rest_get_server();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		return $server;
	}

	/**
	 * Request the list through the REST server.
	 *
	 * @param \WP_REST_Server $server The server.
	 * @param array           $params Query parameters.
	 * @param string          $id     The integration.
	 * @return \WP_REST_Response
	 */
	private function get_list( \WP_REST_Server $server, array $params = [], string $id = 'hooks' ) {
		$request = new \WP_REST_Request( 'GET', self::ROUTE_BASE . '/' . $id . '/webhook-log' );
		$request->set_query_params( $params );
		return $server->dispatch( $request );
	}

	/**
	 * Both routes sit behind the wizard's capability check.
	 */
	public function test_list_requires_the_wizard_capability() {
		$server = $this->server_as_admin();
		$row_id = $this->record();

		$routes = $server->get_routes( NEWSPACK_API_NAMESPACE );
		$this->assertArrayHasKey( self::ROUTE_BASE . '/(?P<integration_id>[a-zA-Z0-9_-]+)/webhook-log', $routes );
		$this->assertArrayHasKey( self::ROUTE_BASE . '/(?P<integration_id>[a-zA-Z0-9_-]+)/webhook-log/(?P<id>[0-9]+)', $routes );

		foreach ( [ 0, self::factory()->user->create( [ 'role' => 'subscriber' ] ) ] as $user_id ) {
			wp_set_current_user( $user_id );
			$this->assertSame( 403, $this->get_list( $server )->get_status() );
			$this->assertSame( 403, $server->dispatch( new \WP_REST_Request( 'GET', self::ROUTE_BASE . '/hooks/webhook-log/' . $row_id ) )->get_status() );
		}
	}

	/**
	 * The list holds the integration's own rows, and travels with the
	 * retention windows the screen names when it finds nothing.
	 */
	public function test_list_returns_only_the_requested_integrations_rows_with_retention_days() {
		$server = $this->server_as_admin();
		$row_id = $this->record( [ 'reader_created' => true ] );
		$this->record( [ 'integration_id' => 'plain' ] );

		$response = $this->get_list( $server );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $data['total'] );
		$this->assertSame( 1, $data['page'] );
		$this->assertSame( 25, $data['per_page'] );
		$this->assertSame( Webhook_Log::get_retention_days(), $data['retention_days'] );
		$this->assertCount( 1, $data['items'] );
		$item = $data['items'][0];
		$this->assertSame( $row_id, $item['id'] );
		$this->assertSame( 'contact-updated', $item['endpoint'] );
		$this->assertSame( 'POST', $item['method'] );
		$this->assertSame( 'success', $item['status'] );
		$this->assertSame( 200, $item['http_status'] );
		$this->assertSame( 'store', $item['action'] );
		$this->assertSame( 'reader@example.test', $item['email'] );
		$this->assertSame( 7, $item['user_id'] );
		$this->assertSame( 1, $item['reader_created'] );
		$this->assertSame( [ 'level' ], $item['fields'] );
		$this->assertSame( 0, $item['repeat_count'] );
		$this->assertSame( 12, $item['duration_ms'] );
		$this->assertArrayHasKey( 'updated_at', $item );
		$this->assertArrayNotHasKey( 'integration_id', $item );
	}

	/**
	 * The filters the screen offers reach the query.
	 */
	public function test_list_applies_status_endpoint_and_search() {
		$server    = $this->server_as_admin();
		$stored_id = $this->record();
		$failed_id = $this->record(
			[
				'status'   => Webhook_Log::STATUS_FAILED,
				'endpoint' => 'ping',
				'email'    => 'someone@example.test',
				'user_id'  => 9,
			]
		);

		$ids = fn( array $params ) => wp_list_pluck( $this->get_list( $server, $params )->get_data()['items'], 'id' );

		$this->assertSame( [ $failed_id ], $ids( [ 'status' => 'failed' ] ) );
		$this->assertSame( [ $failed_id ], $ids( [ 'endpoint' => 'ping' ] ) );
		$this->assertSame( [ $stored_id ], $ids( [ 'search' => 'reader@example.test' ] ) );
		$this->assertSame( [ $stored_id ], $ids( [ 'search' => 'read' ] ) );
		$this->assertSame( [ $stored_id, $failed_id ], $ids( [ 'order' => 'ASC' ] ) );
		$this->assertSame(
			[ $stored_id ],
			$ids(
				[
					'per_page' => 1,
					'page'     => 2,
				]
			)
		);
		$this->assertSame( 400, $this->get_list( $server, [ 'status' => 'not-a-status' ] )->get_status() );
	}

	/**
	 * One entry, and only through the integration it belongs to.
	 */
	public function test_entry_returns_404_for_a_row_of_another_integration() {
		$server = $this->server_as_admin();
		$row_id = $this->record(
			[
				'status'        => Webhook_Log::STATUS_FAILED,
				'error_code'    => 'boom',
				'error_message' => 'It broke.',
			]
		);

		$own = $server->dispatch( new \WP_REST_Request( 'GET', self::ROUTE_BASE . '/hooks/webhook-log/' . $row_id ) );
		$this->assertSame( 200, $own->get_status() );
		$this->assertSame( $row_id, $own->get_data()['entry']['id'] );
		$this->assertSame( 'It broke.', $own->get_data()['entry']['error_message'] );
		$this->assertArrayNotHasKey( 'integration_id', $own->get_data()['entry'] );

		$other = $server->dispatch( new \WP_REST_Request( 'GET', self::ROUTE_BASE . '/plain/webhook-log/' . $row_id ) );
		$this->assertSame( 404, $other->get_status() );
		$this->assertSame( 'newspack_webhook_log_entry_not_found', $other->get_data()['code'] );

		$missing = $server->dispatch( new \WP_REST_Request( 'GET', self::ROUTE_BASE . '/missing/webhook-log/' . $row_id ) );
		$this->assertSame( 404, $missing->get_status() );
		$this->assertSame( 'newspack_integration_not_found', $missing->get_data()['code'] );
		$this->assertSame( 404, $this->get_list( $server, [], 'missing' )->get_status() );
	}

	/**
	 * A log that cannot be read is a failed load, not an empty table or a
	 * missing entry.
	 */
	public function test_routes_answer_500_when_the_table_cannot_be_read() {
		$server      = $this->server_as_admin();
		$row_id      = $this->record();
		$break_reads = function ( $query ) {
			return str_replace( Webhook_Log::get_table_name(), 'table_that_does_not_exist', $query );
		};
		add_filter( 'query', $break_reads );

		$list  = $this->get_list( $server );
		$entry = $server->dispatch( new \WP_REST_Request( 'GET', self::ROUTE_BASE . '/hooks/webhook-log/' . $row_id ) );

		remove_filter( 'query', $break_reads );

		$this->assertSame( 500, $list->get_status() );
		$this->assertSame( 'newspack_webhook_log_read_failed', $list->get_data()['code'] );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', $list->get_data()['message'] );
		$this->assertSame( 500, $entry->get_status() );
		$this->assertSame( 'newspack_webhook_log_read_failed', $entry->get_data()['code'] );
	}

	/**
	 * The screen shows a publisher the URLs to give the platform.
	 */
	public function test_settings_payload_lists_webhook_endpoints_and_urls() {
		$this->assertSame(
			[
				[
					'endpoint'    => 'contact-updated',
					'url'         => rest_url( 'newspack/v1/integrations/hooks/webhooks/contact-updated' ),
					'methods'     => [ 'POST' ],
					'description' => 'Sent when a contact changes.',
					// An array example reaches the screen as readable JSON.
					'example'     => "{\n    \"event\": \"updated\",\n    \"email\": \"reader@example.com\"\n}",
				],
				[
					'endpoint'    => 'ping',
					'url'         => rest_url( 'newspack/v1/integrations/hooks/webhooks/ping' ),
					'methods'     => [ 'GET', 'POST' ],
					'description' => '',
					'example'     => '',
				],
			],
			Integrations::get_integration_webhooks( 'hooks' )
		);
		$this->assertSame( [], Integrations::get_integration_webhooks( 'plain' ) );
		$this->assertSame( [], Integrations::get_integration_webhooks( 'missing' ) );

		$settings = Integrations::get_all_integration_settings();
		$this->assertSame( Integrations::get_integration_webhooks( 'hooks' ), $settings['hooks']['webhooks'] );
		$this->assertSame( [], $settings['plain']['webhooks'] );
	}
}
