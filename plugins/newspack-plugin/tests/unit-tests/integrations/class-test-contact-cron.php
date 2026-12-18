<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.Commenting.FileComment.Missing
/**
 * Tests the pull queue's cap, ordering, lock and backlog alert in Contact_Cron.
 *
 * @package Newspack\Tests
 */

use Newspack\Reader_Activation\Integrations;
use Newspack\Reader_Activation\Integrations\Contact_Cron;
use Newspack\Reader_Activation\Integrations\Contact_Pull;
use Newspack\Reader_Data;

require_once __DIR__ . '/class-failing-sample-integration.php';

class Test_Contact_Cron extends WP_UnitTestCase {

	private $integration;

	private $logs = [];

	public function set_up() {
		parent::set_up();
		Failing_Sample_Integration::reset();
		$this->integration = new Failing_Sample_Integration( 'cron_mock', 'Cron Mock' );
		Integrations::register( $this->integration );
		Integrations::enable( 'cron_mock' );
		update_option( 'newspack_integration_incoming_fields_cron_mock', [ 'field_a' => [ 'name' => 'Field A' ] ] );
		Failing_Sample_Integration::$pull_data = [ 'field_a' => 'gold' ];
		$this->logs                            = [];
		add_action( 'newspack_log', [ $this, 'capture_log' ], 10, 3 );
	}

	public function tear_down() {
		remove_action( 'newspack_log', [ $this, 'capture_log' ], 10 );
		remove_all_filters( 'newspack_contact_cron_pull_batch_size' );
		delete_transient( Contact_Cron::PULL_LOCK );
		delete_transient( Contact_Cron::PULL_BACKLOG_ALERTED );
		delete_option( 'newspack_integration_incoming_fields_cron_mock' );
		Integrations::disable( 'cron_mock' );
		Failing_Sample_Integration::reset();
		parent::tear_down();
	}

	public function capture_log( $code, $message, $params ) {
		$this->logs[] = compact( 'code', 'message', 'params' );
	}

	private function backlog_logs() {
		return array_values(
			array_filter(
				$this->logs,
				function ( $log ) {
					return 'newspack_contact_cron_pull_backlog' === $log['code'];
				}
			)
		);
	}

	private function stage( $timestamp ) {
		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		update_user_meta( $user_id, Contact_Cron::PULL_PENDING_META, $timestamp );
		return $user_id;
	}

	private function is_staged( $user_id ) {
		return '' !== get_user_meta( $user_id, Contact_Cron::PULL_PENDING_META, true );
	}

	private function was_pulled( $user_id ) {
		return '"gold"' === Reader_Data::get_data( $user_id, 'field_a' );
	}

	private function schedule_retry( $user_id, $integration_id ) {
		as_schedule_single_action(
			time() + HOUR_IN_SECONDS,
			Contact_Pull::RETRY_HOOK,
			[
				[
					'integration_id' => $integration_id,
					'user_id'        => $user_id,
					'retry_count'    => 1,
				],
			],
			Integrations::get_action_group( $integration_id )
		);
	}

	private function set_batch_size( $size ) {
		add_filter(
			'newspack_contact_cron_pull_batch_size',
			function () use ( $size ) {
				return $size;
			}
		);
	}

	public function test_a_reader_staged_twice_is_pulled_once_and_takes_one_slot() {
		// Two concurrent requests can each stage the same reader.
		$twice = $this->stage( 100 );
		add_user_meta( $twice, Contact_Cron::PULL_PENDING_META, 101 );
		$other = $this->stage( 200 );
		$this->set_batch_size( 2 );

		Contact_Cron::handle_batch();

		$this->assertSame( 2, Failing_Sample_Integration::$pull_count );
		$this->assertTrue( $this->was_pulled( $other ) );
	}

	public function test_pull_batch_is_capped_and_takes_the_oldest_first() {
		// Created newest first, so user ID order cannot stand in for age.
		$newest = $this->stage( 300 );
		$middle = $this->stage( 200 );
		$oldest = $this->stage( 100 );
		$this->set_batch_size( 2 );

		Contact_Cron::handle_batch();

		$this->assertTrue( $this->was_pulled( $oldest ) );
		$this->assertTrue( $this->was_pulled( $middle ) );
		$this->assertFalse( $this->was_pulled( $newest ), 'The reader past the cap waits for a later run.' );
		$this->assertFalse( $this->is_staged( $oldest ) );
		$this->assertFalse( $this->is_staged( $middle ) );
		$this->assertTrue( $this->is_staged( $newest ) );
	}

	/**
	 * A retry fetches its own integration only. A reader waiting on one for
	 * another integration is still pulled from this one, or whatever staged
	 * them, such as a webhook, would be lost.
	 */
	public function test_a_pending_retry_for_another_integration_does_not_hold_the_reader_back() {
		$user_id = $this->stage( 100 );
		$this->schedule_retry( $user_id, 'another_integration' );

		Contact_Cron::handle_batch();

		$this->assertTrue( $this->was_pulled( $user_id ) );
		$this->assertFalse( $this->is_staged( $user_id ) );
	}

	public function test_an_integration_with_a_pending_retry_is_left_to_its_retry() {
		$user_id = $this->stage( 100 );
		$this->schedule_retry( $user_id, 'cron_mock' );

		Contact_Cron::handle_batch();

		$this->assertSame( 0, Failing_Sample_Integration::$pull_count );
		$this->assertFalse( $this->is_staged( $user_id ) );
	}

	public function test_restaging_keeps_the_original_timestamp() {
		$user_id = $this->stage( 100 );
		Contact_Cron::enqueue_for_pull( $user_id );
		$this->assertSame( '100', get_user_meta( $user_id, Contact_Cron::PULL_PENDING_META, true ) );
	}

	public function test_staging_a_reader_who_is_not_staged_records_the_time() {
		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		Contact_Cron::enqueue_for_pull( $user_id );
		$this->assertEqualsWithDelta( time(), (int) get_user_meta( $user_id, Contact_Cron::PULL_PENDING_META, true ), 5 );
	}

	public function test_pull_batch_is_skipped_while_locked_and_push_batch_still_runs() {
		set_transient( Contact_Cron::PULL_LOCK, 1, 60 );
		$pull_user = $this->stage( 100 );
		$push_user = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		Contact_Cron::enqueue_for_push( $push_user );

		Contact_Cron::handle_batch();

		$this->assertTrue( $this->is_staged( $pull_user ), 'A locked pull batch leaves its readers staged.' );
		$this->assertFalse( $this->was_pulled( $pull_user ) );
		$this->assertSame( '', get_user_meta( $push_user, Contact_Cron::PUSH_PENDING_META, true ), 'The push batch runs regardless of the pull lock.' );
		$this->assertNotFalse( get_transient( Contact_Cron::PULL_LOCK ), 'A run that did not take the lock must not release it.' );
	}

	public function test_lock_is_held_while_the_batch_pulls() {
		$this->stage( 100 );
		$held     = null;
		$observer = function () use ( &$held ) {
			$held = false !== get_transient( Contact_Cron::PULL_LOCK );
		};
		add_action( 'newspack_reader_data_updated', $observer );
		Contact_Cron::handle_batch();
		remove_action( 'newspack_reader_data_updated', $observer );
		$this->assertTrue( $held, 'A pull in progress holds the lock that keeps a second run out.' );
	}

	public function test_lock_is_released_after_a_run() {
		$this->stage( 100 );
		Contact_Cron::handle_batch();
		$this->assertFalse( get_transient( Contact_Cron::PULL_LOCK ) );
	}

	public function test_lock_is_released_when_the_batch_throws() {
		$this->stage( 100 );
		$thrower = function ( $meta_ids, $object_id, $meta_key ) {
			if ( Contact_Cron::PULL_PENDING_META === $meta_key ) {
				throw new \RuntimeException( 'boom' );
			}
		};
		add_action( 'deleted_user_meta', $thrower, 10, 3 );
		try {
			Contact_Cron::handle_batch();
			$this->fail( 'The batch should have thrown.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		} finally {
			remove_action( 'deleted_user_meta', $thrower, 10 );
		}
		$this->assertFalse( get_transient( Contact_Cron::PULL_LOCK ) );
	}

	public function test_backlog_alert_fires_when_the_oldest_staged_reader_waited_over_an_hour() {
		$stale       = time() - 2 * HOUR_IN_SECONDS;
		$first_user  = $this->stage( $stale );
		$second_user = $this->stage( $stale + 1 );
		$this->set_batch_size( 1 );

		Contact_Cron::handle_batch();

		$logs = $this->backlog_logs();
		$this->assertCount( 1, $logs );
		$data = $logs[0]['params']['data'];
		$this->assertSame( 1, $data['staged'] );
		$this->assertGreaterThanOrEqual( HOUR_IN_SECONDS, $data['oldest_wait'] );
		$this->assertSame( '', $logs[0]['params']['user_email'], 'The alert names no reader.' );
		$haystack = $logs[0]['message'] . wp_json_encode( $data );
		foreach ( [ $first_user, $second_user ] as $user_id ) {
			$this->assertStringNotContainsString( get_userdata( $user_id )->user_email, $haystack );
		}
		$this->assertArrayNotHasKey( 'user_id', $data );
	}

	public function test_backlog_alert_fires_at_most_once_an_hour() {
		$stale = time() - 2 * HOUR_IN_SECONDS;
		$this->stage( $stale );
		$this->stage( $stale );
		$this->stage( $stale );
		$this->set_batch_size( 1 );

		Contact_Cron::handle_batch();
		Contact_Cron::handle_batch();

		$this->assertCount( 1, $this->backlog_logs() );
	}

	public function test_no_alert_when_the_queue_drains() {
		$this->stage( time() - 2 * HOUR_IN_SECONDS );
		Contact_Cron::handle_batch();
		$this->assertCount( 0, $this->backlog_logs() );
	}

	public function test_no_alert_for_a_backlog_younger_than_an_hour() {
		$this->stage( time() - 60 );
		$this->stage( time() - 60 );
		$this->set_batch_size( 1 );
		Contact_Cron::handle_batch();
		$this->assertCount( 0, $this->backlog_logs() );
	}
}
