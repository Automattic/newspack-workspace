<?php
/**
 * Tests for the webhook result value object and for declaring endpoints.
 *
 * @package Newspack\Tests\Unit\Integrations
 */

namespace Newspack\Tests\Unit\Integrations;

use Newspack\Reader_Activation\Integrations\Webhook_Result;

require_once __DIR__ . '/class-sample-integration.php';
require_once __DIR__ . '/class-webhook-sample-integration.php';

/**
 * Webhook result and declaration test case.
 *
 * @group integrations
 */
class Test_Webhook_Result extends \WP_UnitTestCase {

	/**
	 * Each factory says what the handler wants done, and nothing else.
	 */
	public function test_each_factory_sets_its_type_and_payload() {
		$store = Webhook_Result::store(
			'reader@example.test',
			[ 'level' => 'gold' ],
			[
				'create_if_missing' => true,
				'display_name'      => 'A Reader',
				'unknown_option'    => 'dropped',
			]
		);
		$this->assertSame( 'store', $store->get_type() );
		$this->assertSame( 'reader@example.test', $store->get_reader() );
		$this->assertSame( [ 'level' => 'gold' ], $store->get_data() );
		$this->assertSame(
			[
				'create_if_missing'       => true,
				'display_name'            => 'A Reader',
				'send_verification_email' => true,
			],
			$store->get_options()
		);

		$this->assertSame(
			[
				'create_if_missing'       => false,
				'display_name'            => '',
				'send_verification_email' => true,
			],
			Webhook_Result::store( 12, [] )->get_options(),
			'Creating a reader is opt-in; emailing a created reader is opt-out.'
		);
		$this->assertFalse( Webhook_Result::store( 12, [], [ 'send_verification_email' => false ] )->get_options()['send_verification_email'] );

		$pull = Webhook_Result::pull( 12 );
		$this->assertSame( 'pull', $pull->get_type() );
		$this->assertSame( 12, $pull->get_reader() );
		$this->assertSame( [], $pull->get_data() );

		$queue = Webhook_Result::queue_pull( [ 'a@example.test', 12 ] );
		$this->assertSame( 'queue_pull', $queue->get_type() );
		$this->assertSame( [ 'a@example.test', 12 ], $queue->get_readers() );
		$this->assertNull( $queue->get_reader() );

		$ignored = Webhook_Result::ignored( 'event_not_handled' );
		$this->assertSame( 'ignored', $ignored->get_type() );
		$this->assertSame( 'event_not_handled', $ignored->get_code() );
		$this->assertSame( 200, $ignored->get_http_status() );

		$error = Webhook_Result::error( 'bad_payload', 'The payload has no contact.', 400 );
		$this->assertSame( 'error', $error->get_type() );
		$this->assertSame( 'bad_payload', $error->get_code() );
		$this->assertSame( 'The payload has no contact.', $error->get_message() );
		$this->assertSame( 400, $error->get_http_status() );
	}

	/**
	 * A batch of one is a single reader: it is handled in the request.
	 */
	public function test_queue_pull_of_one_reader_becomes_a_pull() {
		$result = Webhook_Result::queue_pull( [ 'only@example.test' ] );

		$this->assertSame( 'pull', $result->get_type() );
		$this->assertSame( 'only@example.test', $result->get_reader() );
		$this->assertSame( [], $result->get_readers() );
	}

	/**
	 * An empty batch stays a batch: there is no reader to pull.
	 */
	public function test_queue_pull_of_no_readers_stays_a_batch() {
		$result = Webhook_Result::queue_pull( [] );

		$this->assertSame( 'queue_pull', $result->get_type() );
		$this->assertSame( [], $result->get_readers() );
	}

	/**
	 * An error is the site's failure unless the handler says otherwise, and a
	 * status that is not an error status is not accepted for one.
	 */
	public function test_error_defaults_to_500() {
		$this->assertSame( 500, Webhook_Result::error( 'boom', 'It broke.' )->get_http_status() );
		$this->assertSame( 500, Webhook_Result::error( 'boom', 'It broke.', 200 )->get_http_status() );
		$this->assertSame( 500, Webhook_Result::error( 'boom', 'It broke.', 999 )->get_http_status() );
	}

	/**
	 * A result is built through its factories only.
	 */
	public function test_the_constructor_is_private() {
		$this->assertTrue( ( new \ReflectionClass( Webhook_Result::class ) )->getConstructor()->isPrivate() );
	}

	/**
	 * The slug becomes part of a URL; anything else is refused.
	 *
	 * @expectedIncorrectUsage Newspack\Reader_Activation\Integration::register_webhook
	 */
	public function test_register_webhook_rejects_an_invalid_slug() {
		$integration = new \Webhook_Sample_Integration( 'hooks', 'Hooks' );

		$integration->test_register_webhook( 'Contact Updated', 'handle_ping' );

		$this->assertSame( [], $integration->get_webhooks() );
	}

	/**
	 * A handler that does not exist would only fail when a request arrives.
	 *
	 * @expectedIncorrectUsage Newspack\Reader_Activation\Integration::register_webhook
	 */
	public function test_register_webhook_rejects_a_method_that_does_not_exist() {
		$integration = new \Webhook_Sample_Integration( 'hooks', 'Hooks' );

		$integration->test_register_webhook( 'contact-updated', 'no_such_method' );

		$this->assertSame( [], $integration->get_webhooks() );
	}

	/**
	 * The declared endpoints, with the HTTP methods each accepts.
	 */
	public function test_get_webhooks_lists_declared_endpoints() {
		$integration = new \Webhook_Sample_Integration( 'hooks', 'Hooks' );
		$integration->register_webhooks();

		$this->assertSame(
			[
				'contact-updated' => [
					'method'      => 'handle_contact_updated',
					'methods'     => 'POST',
					'description' => 'Sent when a contact changes.',
					'example'     => [
						'event' => 'updated',
						'email' => 'reader@example.com',
					],
				],
				'ping'            => [
					'method'      => 'handle_ping',
					'methods'     => 'GET, POST',
					'description' => '',
					'example'     => '',
				],
			],
			$integration->get_webhooks()
		);
		$this->assertSame( [], ( new \Sample_Integration( 'plain', 'Plain' ) )->get_webhooks() );
	}

	/**
	 * An endpoint documents itself for the publisher: what it is for, and what
	 * a request to it looks like. Anything that is not text or a payload is
	 * dropped rather than shown.
	 */
	public function test_an_endpoint_carries_its_description_and_example() {
		$integration = new \Webhook_Sample_Integration( 'hooks', 'Hooks' );
		$integration->test_register_webhook(
			'as-text',
			'handle_ping',
			[
				'description' => 'Plain <b>text</b>.',
				'example'     => 'event=updated&email=reader%40example.com',
			]
		);
		$integration->test_register_webhook(
			'wrong-types',
			'handle_ping',
			[
				'description' => [ 'not text' ],
				'example'     => 42,
			]
		);

		$webhooks = $integration->get_webhooks();
		$this->assertSame( 'Plain <b>text</b>.', $webhooks['as-text']['description'] );
		$this->assertSame( 'event=updated&email=reader%40example.com', $webhooks['as-text']['example'] );
		$this->assertSame( '', $webhooks['wrong-types']['description'] );
		$this->assertSame( '', $webhooks['wrong-types']['example'] );
	}

	/**
	 * The URL a publisher gives the platform.
	 */
	public function test_get_webhook_url_is_the_rest_route() {
		$integration = new \Webhook_Sample_Integration( 'hooks', 'Hooks' );

		$this->assertSame( rest_url( 'newspack/v1/integrations/hooks/webhooks/contact-updated' ), $integration->get_webhook_url( 'contact-updated' ) );
	}

	/**
	 * An integration that declares endpoints and forgets authentication is
	 * closed, not open.
	 */
	public function test_base_integration_denies_authentication() {
		$integration = new \Sample_Integration( 'plain', 'Plain' );

		$result = $integration->authenticate_webhook( new \WP_REST_Request( 'POST', '/x' ), 'x' );

		$this->assertWPError( $result );
		$this->assertSame( 'webhook_authentication_not_implemented', $result->get_error_code() );
	}
}
