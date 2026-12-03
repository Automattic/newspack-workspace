<?php
/**
 * Tests for the integrations webhook log.
 *
 * @package Newspack\Tests\Unit\Integrations
 */

namespace Newspack\Tests\Unit\Integrations;

use Newspack\Reader_Activation\Integrations\Webhook_Log;

/**
 * Webhook log test case.
 *
 * The log is the record of every request an integration's webhook received:
 * one row per request, holding what was done and which field keys changed,
 * never the values.
 *
 * @group integrations
 * @group webhook-log
 */
class Test_Webhook_Log extends \WP_UnitTestCase {

	/**
	 * Set up the test environment before each test.
	 */
	public function set_up() {
		parent::set_up();
		$write_failure_reported = new \ReflectionProperty( Webhook_Log::class, 'write_failure_reported' );
		$write_failure_reported->setAccessible( true );
		$write_failure_reported->setValue( null, false );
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
					'integration_id' => 'sample',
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
	 * Record a rejected request.
	 *
	 * @param array $overrides Arguments to override.
	 * @return int The row ID.
	 */
	private function record_rejected( array $overrides = [] ): int {
		return $this->record(
			array_merge(
				[
					'status'      => Webhook_Log::STATUS_REJECTED,
					'http_status' => 401,
					'action'      => '',
					'email'       => '',
					'user_id'     => 0,
					'fields'      => [],
					'error_code'  => 'bad_signature',
				],
				$overrides
			)
		);
	}

	/**
	 * Pin a row's last-update time.
	 *
	 * @param int    $row_id   The row ID.
	 * @param string $datetime A GMT MySQL datetime.
	 */
	private function set_updated_at( int $row_id, string $datetime ) {
		global $wpdb;
		$wpdb->update( Webhook_Log::get_table_name(), [ 'updated_at' => $datetime ], [ 'id' => $row_id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * A GMT MySQL datetime some time ago.
	 *
	 * @param int $seconds How long ago.
	 * @return string
	 */
	private function ago( int $seconds ): string {
		return gmdate( 'Y-m-d H:i:s', time() - $seconds );
	}

	/**
	 * Count every row in the table.
	 *
	 * @return int
	 */
	private function count_rows(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Webhook_Log::get_table_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * The IDs of a query's items, in the order returned.
	 *
	 * @param array $args Query arguments.
	 * @return int[]
	 */
	private function query_ids( array $args = [] ): array {
		return wp_list_pluck( Webhook_Log::query( array_merge( [ 'integration_id' => 'sample' ], $args ) )['items'], 'id' );
	}

	/**
	 * Make every statement against the table fail, and the table look gone.
	 *
	 * @return callable The query filter, for the test to remove.
	 */
	private function lose_the_table(): callable {
		$lose_the_table = function ( $query ) {
			$is_existence_probe = 0 === stripos( ltrim( $query ), 'SHOW TABLES' ) && false !== strpos( str_replace( '\\', '', $query ), Webhook_Log::TABLE_NAME );
			return $is_existence_probe
				? "SHOW TABLES LIKE 'table_that_does_not_exist'"
				: str_replace( Webhook_Log::get_table_name(), 'table_that_does_not_exist', $query );
		};
		add_filter( 'query', $lose_the_table );
		return $lose_the_table;
	}

	/**
	 * A row comes back as it was recorded, with numbers typed and the field
	 * keys as a list.
	 */
	public function test_record_inserts_a_row_and_get_returns_it_with_fields_decoded() {
		$row_id = $this->record(
			[
				'reader_created' => true,
				'fields'         => [ 'level', 'plan' ],
			]
		);

		$row = Webhook_Log::get( $row_id, 'sample' );

		$this->assertGreaterThan( 0, $row_id );
		$this->assertSame( $row_id, $row['id'] );
		$this->assertSame( 'sample', $row['integration_id'] );
		$this->assertSame( 'contact-updated', $row['endpoint'] );
		$this->assertSame( 'POST', $row['method'] );
		$this->assertSame( Webhook_Log::STATUS_SUCCESS, $row['status'] );
		$this->assertSame( 200, $row['http_status'] );
		$this->assertSame( 'store', $row['action'] );
		$this->assertSame( 'reader@example.test', $row['email'] );
		$this->assertSame( 7, $row['user_id'] );
		$this->assertSame( 1, $row['reader_created'] );
		$this->assertSame( 0, $row['readers_count'] );
		$this->assertSame( 0, $row['readers_unknown'] );
		$this->assertSame( [ 'level', 'plan' ], $row['fields'] );
		$this->assertSame( '', $row['error_code'] );
		$this->assertSame( 0, $row['repeat_count'] );
		$this->assertSame( 12, $row['duration_ms'] );
		$this->assertSame( $row['created_at'], $row['updated_at'] );
	}

	/**
	 * A row is only readable through the integration it belongs to.
	 */
	public function test_get_returns_null_for_a_row_of_another_integration() {
		$row_id = $this->record();

		$this->assertNull( Webhook_Log::get( $row_id, 'other' ) );
		$this->assertNull( Webhook_Log::get( $row_id + 1000, 'sample' ) );
	}

	/**
	 * The log names the fields a request changed. A handler that passes
	 * key => value pairs by mistake must not get the values stored.
	 */
	public function test_fields_stores_keys_only() {
		global $wpdb;
		$row_id   = $this->record( [ 'fields' => [ 'level' ] ] );
		$other_id = $this->record(
			[
				'fields' => [
					'level' => 'gold',
					'notes' => [ 'secret value' ],
				],
			]
		);

		$stored       = $wpdb->get_var( $wpdb->prepare( 'SELECT fields FROM %i WHERE id = %d', Webhook_Log::get_table_name(), $row_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$stored_other = $wpdb->get_var( $wpdb->prepare( 'SELECT fields FROM %i WHERE id = %d', Webhook_Log::get_table_name(), $other_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$this->assertSame( '["level"]', $stored );
		$this->assertStringNotContainsString( 'gold', $stored_other );
		$this->assertStringNotContainsString( 'secret value', $stored_other );
	}

	/**
	 * A long provider message is cut, so one request cannot store megabytes.
	 */
	public function test_a_long_error_message_is_shortened() {
		$row_id = $this->record(
			[
				'status'        => Webhook_Log::STATUS_FAILED,
				'error_code'    => 'boom',
				'error_message' => str_repeat( 'é', 5000 ),
			]
		);

		$this->assertSame( 1000, mb_strlen( Webhook_Log::get( $row_id, 'sample' )['error_message'] ) );
	}

	/**
	 * An unknown status would be invisible to every filter and to cleanup.
	 */
	public function test_a_row_without_a_known_status_or_an_integration_is_not_written() {
		$this->assertSame( 0, $this->record( [ 'status' => 'whatever' ] ) );
		$this->assertSame( 0, $this->record( [ 'integration_id' => '' ] ) );
		$this->assertSame( 0, $this->count_rows() );
	}

	/**
	 * The endpoints are public, so anyone can send requests that fail
	 * authentication. Repeats of the same rejection are counted on one row.
	 */
	public function test_rejected_request_collapses_into_the_latest_matching_row_within_an_hour() {
		$first_id = $this->record_rejected();
		$this->set_updated_at( $first_id, $this->ago( 10 * MINUTE_IN_SECONDS ) );
		$stale = Webhook_Log::get( $first_id, 'sample' )['updated_at'];

		$second_id = $this->record_rejected();

		$row = Webhook_Log::get( $first_id, 'sample' );
		$this->assertSame( $first_id, $second_id );
		$this->assertSame( 1, $this->count_rows() );
		$this->assertSame( 1, $row['repeat_count'] );
		$this->assertGreaterThan( $stale, $row['updated_at'] );
	}

	/**
	 * A different endpoint, error or response is a different thing to report.
	 */
	public function test_rejected_request_for_another_endpoint_or_error_code_does_not_collapse() {
		$this->record_rejected();
		$this->record_rejected( [ 'endpoint' => 'ping' ] );
		$this->record_rejected( [ 'error_code' => 'integration_inactive' ] );
		$this->record_rejected( [ 'http_status' => 404 ] );
		$this->record_rejected( [ 'integration_id' => 'other' ] );

		$this->assertSame( 5, $this->count_rows() );
	}

	/**
	 * Legitimate traffic between two rejections must not defeat the collapse.
	 */
	public function test_rejected_collapse_survives_interleaved_rows() {
		$first_id = $this->record_rejected();
		$this->record();
		$this->record_rejected( [ 'endpoint' => 'ping' ] );
		$this->record_rejected();

		$this->assertSame( 3, $this->count_rows() );
		$this->assertSame( 1, Webhook_Log::get( $first_id, 'sample' )['repeat_count'] );
	}

	/**
	 * After an hour of silence a rejection is news again.
	 */
	public function test_rejected_request_does_not_collapse_into_a_row_older_than_an_hour() {
		$first_id = $this->record_rejected();
		$this->set_updated_at( $first_id, $this->ago( HOUR_IN_SECONDS + MINUTE_IN_SECONDS ) );

		$second_id = $this->record_rejected();

		$this->assertNotSame( $first_id, $second_id );
		$this->assertSame( 2, $this->count_rows() );
		$this->assertSame( 0, Webhook_Log::get( $first_id, 'sample' )['repeat_count'] );
	}

	/**
	 * Every other outcome is one row per request.
	 *
	 * @dataProvider statuses_that_never_collapse
	 *
	 * @param string $status A log status.
	 */
	public function test_non_rejected_rows_never_collapse( $status ) {
		$args = [
			'status'     => $status,
			'email'      => '',
			'user_id'    => 0,
			'error_code' => 'same_code',
		];
		$this->record( $args );
		$this->record( $args );

		$this->assertSame( 2, $this->count_rows() );
	}

	/**
	 * Data provider.
	 *
	 * @return array[]
	 */
	public function statuses_that_never_collapse() {
		return [
			[ Webhook_Log::STATUS_SUCCESS ],
			[ Webhook_Log::STATUS_QUEUED ],
			[ Webhook_Log::STATUS_IGNORED ],
			[ Webhook_Log::STATUS_FAILED ],
		];
	}

	/**
	 * The list answers "what happened on this endpoint" and "what failed".
	 */
	public function test_query_filters_by_status_and_endpoint_and_paginates() {
		$ids = [];
		foreach ( [ 50, 40, 30 ] as $index => $age ) {
			$ids[ $index ] = $this->record();
			$this->set_updated_at( $ids[ $index ], $this->ago( $age ) );
		}
		$failed_id = $this->record(
			[
				'status'   => Webhook_Log::STATUS_FAILED,
				'endpoint' => 'ping',
			]
		);
		$this->set_updated_at( $failed_id, $this->ago( 20 ) );
		$this->record( [ 'integration_id' => 'other' ] );

		$this->assertSame( [ $failed_id, $ids[2], $ids[1], $ids[0] ], $this->query_ids() );
		$this->assertSame( [ $ids[0], $ids[1], $ids[2], $failed_id ], $this->query_ids( [ 'order' => 'ASC' ] ) );
		$this->assertSame( [ $failed_id ], $this->query_ids( [ 'status' => Webhook_Log::STATUS_FAILED ] ) );
		$this->assertSame( [ $failed_id ], $this->query_ids( [ 'endpoint' => 'ping' ] ) );
		$this->assertSame( [ $ids[2], $ids[1], $ids[0] ], $this->query_ids( [ 'endpoint' => 'contact-updated' ] ) );
		$this->assertSame( [ $failed_id, $ids[2] ], $this->query_ids( [ 'per_page' => 2 ] ) );
		$this->assertSame(
			[ $ids[1], $ids[0] ],
			$this->query_ids(
				[
					'per_page' => 2,
					'page'     => 2,
				]
			)
		);
		$this->assertSame( 4, Webhook_Log::query( [ 'integration_id' => 'sample' ] )['total'] );
		$this->assertSame( [ $failed_id, $ids[2], $ids[1], $ids[0] ], $this->query_ids( [ 'status' => 'not-a-status' ] ), 'An unknown status filters nothing.' );
	}

	/**
	 * A publisher looks a reader up by their address, or the start of one.
	 */
	public function test_query_search_matches_a_full_email_and_a_prefix() {
		$reader_id = $this->record();
		$other_id  = $this->record(
			[
				'email'   => 'someone@example.test',
				'user_id' => 9,
			]
		);

		$this->assertSame( [ $reader_id ], $this->query_ids( [ 'search' => 'reader@example.test' ] ) );
		$this->assertSame( [ $reader_id ], $this->query_ids( [ 'search' => 'read' ] ) );
		$this->assertSame( [ $other_id ], $this->query_ids( [ 'search' => 'someone@' ] ) );
		$this->assertSame( [], $this->query_ids( [ 'search' => 'example.test' ] ), 'Only the start of an address matches.' );
		$this->assertSame( [], $this->query_ids( [ 'search' => '%' ] ), 'A wildcard is matched literally.' );
	}

	/**
	 * A full address also finds the rows written for that account under an
	 * earlier address.
	 */
	public function test_query_search_by_email_follows_the_account() {
		$user_id    = $this->factory()->user->create( [ 'user_email' => 'new-address@example.test' ] );
		$earlier_id = $this->record(
			[
				'email'   => 'old-address@example.test',
				'user_id' => $user_id,
			]
		);

		$this->assertSame( [ $earlier_id ], $this->query_ids( [ 'search' => 'new-address@example.test' ] ) );
	}

	/**
	 * A table that cannot be read is an error, not an empty log.
	 */
	public function test_reads_return_wp_error_when_the_table_is_missing() {
		$row_id         = $this->record();
		$lose_the_table = $this->lose_the_table();

		$list = Webhook_Log::query( [ 'integration_id' => 'sample' ] );
		$row  = Webhook_Log::get( $row_id, 'sample' );

		remove_filter( 'query', $lose_the_table );

		$this->assertWPError( $list );
		$this->assertSame( 'newspack_webhook_log_read_failed', $list->get_error_code() );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', $list->get_error_message() );
		$this->assertWPError( $row );
		$this->assertSame( 'newspack_webhook_log_read_failed', $row->get_error_code() );
	}

	/**
	 * Logging must never break a request: a missing table returns 0 without
	 * throwing, is reported once, and is created again on the next request.
	 */
	public function test_record_returns_zero_and_does_not_throw_when_the_table_is_missing() {
		$reported_codes = [];
		$capture_report = function ( $code ) use ( &$reported_codes ) {
			if ( 'newspack_integrations_webhook_log_write_failed' === $code ) {
				$reported_codes[] = $code;
			}
		};
		add_action( 'newspack_log', $capture_report );
		$lose_the_table = $this->lose_the_table();

		$first_row_id  = $this->record();
		$second_row_id = $this->record_rejected();

		remove_filter( 'query', $lose_the_table );
		remove_action( 'newspack_log', $capture_report );

		$this->assertSame( 0, $first_row_id );
		$this->assertSame( 0, $second_row_id );
		$this->assertCount( 1, $reported_codes, 'A broken table reports once, not once per request.' );
		$this->assertFalse( get_option( Webhook_Log::TABLE_VERSION_OPTION ), 'The recorded version is forgotten so the table is created again.' );

		Webhook_Log::maybe_create_table();
	}

	/**
	 * Routine rows go after 30 days; the ones someone may need to look into
	 * stay for 90.
	 */
	public function test_cleanup_deletes_success_after_30_days_and_rejected_after_90() {
		$kept    = [];
		$expired = [];
		foreach ( [ Webhook_Log::STATUS_SUCCESS, Webhook_Log::STATUS_QUEUED, Webhook_Log::STATUS_IGNORED ] as $status ) {
			$kept[]    = $this->record( [ 'status' => $status ] );
			$expired[] = $this->record( [ 'status' => $status ] );
			$this->set_updated_at( end( $kept ), $this->ago( 29 * DAY_IN_SECONDS ) );
			$this->set_updated_at( end( $expired ), $this->ago( 31 * DAY_IN_SECONDS ) );
		}
		foreach ( [ Webhook_Log::STATUS_REJECTED, Webhook_Log::STATUS_FAILED ] as $status ) {
			$kept[]    = $this->record(
				[
					'status'     => $status,
					'error_code' => 'kept',
				]
			);
			$expired[] = $this->record(
				[
					'status'     => $status,
					'error_code' => 'expired',
				]
			);
			$this->set_updated_at( end( $kept ), $this->ago( 89 * DAY_IN_SECONDS ) );
			$this->set_updated_at( end( $expired ), $this->ago( 91 * DAY_IN_SECONDS ) );
		}

		Webhook_Log::cleanup();

		$remaining = $this->query_ids( [ 'per_page' => 100 ] );
		sort( $remaining );
		$this->assertSame( $kept, $remaining );
	}

	/**
	 * The retention windows are filterable, and never below a day.
	 */
	public function test_retention_days_default_and_filter() {
		$this->assertSame(
			[
				'success'  => 30,
				'queued'   => 30,
				'ignored'  => 30,
				'rejected' => 90,
				'failed'   => 90,
			],
			Webhook_Log::get_retention_days()
		);

		$shorten = function ( $days ) {
			$days['success']  = 7;
			$days['rejected'] = 0;
			return $days;
		};
		add_filter( 'newspack_integrations_webhook_log_retention_days', $shorten );
		$days = Webhook_Log::get_retention_days();
		remove_filter( 'newspack_integrations_webhook_log_retention_days', $shorten );

		$this->assertSame( 7, $days['success'] );
		$this->assertSame( 1, $days['rejected'] );
		$this->assertSame( 30, $days['queued'] );
	}

	/**
	 * Erasing a reader removes their rows, under any address, and no one
	 * else's: batch and rejected rows name no reader and must stay.
	 */
	public function test_eraser_deletes_rows_by_email_and_by_account() {
		$user_id    = $this->factory()->user->create( [ 'user_email' => 'reader@example.test' ] );
		$current_id = $this->record( [ 'user_id' => $user_id ] );
		$earlier_id = $this->record(
			[
				'email'   => 'old-address@example.test',
				'user_id' => $user_id,
			]
		);
		$other_id   = $this->record(
			[
				'email'   => 'someone@example.test',
				'user_id' => 0,
			]
		);
		$batch_id   = $this->record(
			[
				'status'        => Webhook_Log::STATUS_QUEUED,
				'action'        => 'queue_pull',
				'email'         => '',
				'user_id'       => 0,
				'readers_count' => 3,
			]
		);

		$response = Webhook_Log::erase_personal_data( 'reader@example.test' );

		$this->assertTrue( $response['items_removed'] );
		$this->assertFalse( $response['items_retained'] );
		$this->assertTrue( $response['done'] );
		$this->assertNull( Webhook_Log::get( $current_id, 'sample' ) );
		$this->assertNull( Webhook_Log::get( $earlier_id, 'sample' ) );
		$this->assertIsArray( Webhook_Log::get( $other_id, 'sample' ) );
		$this->assertIsArray( Webhook_Log::get( $batch_id, 'sample' ) );
		$this->assertArrayHasKey( 'newspack-integrations-webhook-log', apply_filters( 'wp_privacy_personal_data_erasers', [] ) );
	}

	/**
	 * An erasure that could not delete says the data is still there.
	 */
	public function test_an_erasure_that_could_not_delete_reports_the_rows_as_retained() {
		$this->record();
		$lose_the_table = $this->lose_the_table();

		$response = Webhook_Log::erase_personal_data( 'reader@example.test' );

		remove_filter( 'query', $lose_the_table );
		$this->assertFalse( $response['items_removed'] );
		$this->assertTrue( $response['items_retained'] );
		Webhook_Log::maybe_create_table();
	}

	/**
	 * Recording the version relies on dbDelta reading the table back as its
	 * definition; see the push log's test of the same name.
	 */
	public function test_the_table_definition_reads_back_as_applied() {
		$definition         = null;
		$capture_definition = function ( $queries ) use ( &$definition ) {
			$definition = $queries;
			return $queries;
		};
		delete_option( Webhook_Log::TABLE_VERSION_OPTION );
		delete_transient( Webhook_Log::CREATION_RETRY_AFTER );
		add_filter( 'dbdelta_queries', $capture_definition );

		Webhook_Log::maybe_create_table();

		remove_filter( 'dbdelta_queries', $capture_definition );
		preg_match_all( '/\b(?:tiny|small|medium|big)?int(?:eger)?\b(?!\()/i', implode( "\n", (array) $definition ), $integers_without_width );
		$this->assertSame( [], $integers_without_width[0], 'Every integer column declares its display width.' );
		$this->assertSame( [], dbDelta( $definition, false ) );
		$this->assertSame( Webhook_Log::TABLE_VERSION, get_option( Webhook_Log::TABLE_VERSION_OPTION ) );
	}

	/**
	 * The cleanup runs hourly unless the site turned it off.
	 */
	public function test_cleanup_is_scheduled() {
		wp_clear_scheduled_hook( Webhook_Log::CLEANUP_HOOK );

		Webhook_Log::schedule_cleanup();

		$this->assertNotFalse( wp_next_scheduled( Webhook_Log::CLEANUP_HOOK ) );
	}
}
