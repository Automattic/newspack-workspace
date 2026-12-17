<?php
/**
 * Tests for leaving integrations out of a contact sync.
 *
 * @package Newspack\Tests\Unit\Integrations
 */

namespace Newspack\Tests\Unit\Integrations;

use Newspack\Data_Events;
use Newspack\Data_Events\Connectors\Contact_Sync_Connector;
use Newspack\Reader_Activation\Contact_Sync;
use Newspack\Reader_Activation\Integrations;
use Newspack\Reader_Activation\Integrations\Push_Log;

require_once __DIR__ . '/class-deletion-spy-integration.php';
require_once dirname( __DIR__, 2 ) . '/mocks/newsletters-mocks.php';

/**
 * A reader created from an integration's webhook is announced to the other
 * integrations, never back to the platform that reported them.
 *
 * @group integrations
 */
class Test_Contact_Sync_Exclude_Integrations extends \WP_UnitTestCase {

	/**
	 * The two integrations every test pushes to, keyed by ID.
	 *
	 * @var \Deletion_Spy_Integration[]
	 */
	private $spies = [];

	/**
	 * The reader being synced.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * Set up the test environment before each test.
	 */
	public function set_up() {
		parent::set_up();
		add_filter( 'newspack_reader_activation_is_syncing_allowed', '__return_true' );
		$this->reset_integrations();
		$this->clear_scheduled_retries();
		foreach ( [ 'a', 'b' ] as $integration_id ) {
			$spy = new \Deletion_Spy_Integration( $integration_id, 'Spy ' . $integration_id );
			Integrations::register( $spy );
			Integrations::enable( $integration_id );
			$this->spies[ $integration_id ] = $spy;
		}
		$this->user_id = $this->factory()->user->create(
			[
				'user_email' => 'reader@example.test',
				'role'       => 'subscriber',
			]
		);
	}

	/**
	 * Tear down the test environment after each test.
	 */
	public function tear_down() {
		$this->set_current_event( null );
		$this->clear_scheduled_retries();
		\Newspack_Newsletters_Contacts::reset_calls();
		remove_filter( 'newspack_reader_activation_is_syncing_allowed', '__return_true' );
		delete_option( Integrations::OPTION_NAME );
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
	 * Unschedule every retry a failed push may have left behind.
	 */
	private function clear_scheduled_retries() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			\as_unschedule_all_actions( Contact_Sync::RETRY_HOOK );
		}
	}

	/**
	 * Pretend a data event is, or is no longer, being handled.
	 *
	 * @param string|null $name The event name, or null for none.
	 */
	private function set_current_event( $name ) {
		$property = ( new \ReflectionClass( Data_Events::class ) )->getProperty( 'current_event' );
		$property->setAccessible( true );
		$property->setValue( null, $name );
	}

	/**
	 * Every push log row, keyed by integration ID.
	 *
	 * @return array[]
	 */
	private function get_rows_by_integration(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id ASC', Push_Log::get_table_name() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_column( $rows, null, 'integration_id' );
	}

	/**
	 * The registration event a webhook-created reader fires.
	 *
	 * @param array $metadata Registration metadata.
	 * @return array
	 */
	private function registration_event( array $metadata ): array {
		return [
			'user_id'  => $this->user_id,
			'email'    => 'reader@example.test',
			'metadata' => $metadata,
		];
	}

	/**
	 * The excluded integration gets nothing; the others get the push.
	 */
	public function test_excluded_integration_is_not_pushed_and_the_other_is() {
		$result = Contact_Sync::sync_contact( $this->user_id, 'ctx', false, [ 'exclude_integrations' => [ 'a' ] ] );

		$this->assertTrue( $result );
		$this->assertCount( 0, $this->spies['a']->push_calls );
		$this->assertCount( 1, $this->spies['b']->push_calls );
	}

	/**
	 * Leaving an integration out is not a scoped push: a failure elsewhere is
	 * still retried the usual number of times.
	 */
	public function test_exclusion_alone_keeps_default_retry_behaviour() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			$this->markTestSkipped( 'ActionScheduler not available.' );
		}
		$this->spies['b']->push_result = new \WP_Error( 'provider_down', 'Provider down' );

		Contact_Sync::sync_contact( $this->user_id, 'ctx', false, [ 'exclude_integrations' => [ 'a' ] ] );

		$pending = \as_get_scheduled_actions(
			[
				'hook'   => Contact_Sync::RETRY_HOOK,
				'group'  => Integrations::get_action_group( 'b' ),
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			],
			'ARRAY_A'
		);
		$this->assertCount( 1, $pending, 'The failed push to the other integration is retried.' );
		$this->assertEquals( Contact_Sync::MAX_RETRIES + 1, $this->get_rows_by_integration()['b']['max_attempts'] );
	}

	/**
	 * An integration that was left out has no row in Sync Activity.
	 */
	public function test_excluded_integration_gets_no_push_log_row() {
		Contact_Sync::sync_contact( $this->user_id, 'ctx', false, [ 'exclude_integrations' => [ 'a' ] ] );

		$this->assertSame( [ 'b' ], array_keys( $this->get_rows_by_integration() ) );
	}

	/**
	 * The registration push of a webhook-created reader skips the platform
	 * that reported them.
	 */
	public function test_registration_from_a_webhook_skips_the_sender() {
		Contact_Sync_Connector::reader_registered(
			time(),
			$this->registration_event(
				[
					'registration_method' => 'integration-webhook',
					'integration_id'      => 'a',
				]
			),
			''
		);

		$this->assertCount( 0, $this->spies['a']->push_calls );
		$this->assertCount( 1, $this->spies['b']->push_calls );
	}

	/**
	 * The registration handler runs inside a data event, where a plain sync is
	 * queued until shutdown and the queue keeps only the contact. The sender
	 * must still be left out once the queue is flushed.
	 */
	public function test_registration_from_a_webhook_skips_the_sender_inside_a_data_event() {
		$this->set_current_event( 'reader_registered' );
		Contact_Sync_Connector::reader_registered(
			time(),
			$this->registration_event(
				[
					'registration_method' => 'integration-webhook',
					'integration_id'      => 'a',
				]
			),
			''
		);
		$this->set_current_event( null );
		Contact_Sync::run_queued_syncs();

		$this->assertCount( 0, $this->spies['a']->push_calls );
		$this->assertCount( 1, $this->spies['b']->push_calls );
	}

	/**
	 * Sync Activity names the push for where the reader came from.
	 */
	public function test_registration_from_a_webhook_is_labelled_in_sync_activity() {
		Contact_Sync_Connector::reader_registered(
			time(),
			$this->registration_event(
				[
					'registration_method' => 'integration-webhook',
					'integration_id'      => 'a',
				]
			),
			''
		);
		Contact_Sync_Connector::reader_registered( time(), $this->registration_event( [ 'registration_method' => 'registration-block' ] ), '' );

		$this->assertSame( 'Reader created by an integration webhook', $this->spies['b']->push_calls[0]['context'] );
		$this->assertSame( 'RAS Reader registration', $this->spies['b']->push_calls[1]['context'] );
	}

	/**
	 * Another registration method naming an integration excludes nothing.
	 */
	public function test_integration_id_alone_does_not_exclude() {
		Contact_Sync_Connector::reader_registered(
			time(),
			$this->registration_event(
				[
					'registration_method' => 'registration-block',
					'integration_id'      => 'a',
				]
			),
			''
		);

		$this->assertCount( 1, $this->spies['a']->push_calls );
		$this->assertCount( 1, $this->spies['b']->push_calls );
	}

	/**
	 * An ordinary registration reaches every integration.
	 */
	public function test_ordinary_registration_pushes_to_every_integration() {
		Contact_Sync_Connector::reader_registered( time(), $this->registration_event( [ 'registration_method' => 'registration-block' ] ), '' );

		$this->assertCount( 1, $this->spies['a']->push_calls );
		$this->assertCount( 1, $this->spies['b']->push_calls );
	}
}
