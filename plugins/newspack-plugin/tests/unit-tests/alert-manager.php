<?php
/**
 * Tests the Alert_Manager functionality.
 *
 * @package Newspack\Tests
 */

use Newspack\Alert_Manager;
use Newspack\Reader_Activation\Integrations;

/**
 * Test the Alert_Manager class.
 */
class Newspack_Test_Alert_Manager extends WP_UnitTestCase {

	/**
	 * Alerts captured by capture_alerts(), keyed by type then severity.
	 *
	 * @var array
	 */
	private $captured = [];

	/**
	 * The `pre_get_scheduled_event` filter set by set_health_check_next_run().
	 *
	 * @var callable|null
	 */
	private $next_run_filter = null;

	/**
	 * Report the hourly health check as scheduled, as it is on a site where
	 * it runs, so tests that don't set it get its normal escalation path.
	 */
	public function set_up() {
		parent::set_up();
		$this->set_health_check_next_run( time() + HOUR_IN_SECONDS );
	}

	/**
	 * Clean up hooks between tests to prevent callback leaking.
	 */
	public function tear_down() {
		if ( $this->next_run_filter ) {
			remove_filter( 'pre_get_scheduled_event', $this->next_run_filter );
			$this->next_run_filter = null;
		}
		parent::tear_down();
		remove_all_actions( 'newspack_alert' );
		remove_all_actions( 'newspack_log' );
		remove_all_actions( 'newspack_integration_health_changed' );
		remove_all_filters( 'newspack_integration_health_issue_url' );
		remove_all_filters( 'newspack_alert_pattern_rules' );
		remove_all_filters( 'newspack_alert_failure_record' );
		delete_option( Alert_Manager::FAILURE_LOG_OPTION );
		delete_option( Alert_Manager::HEALTH_STATE_OPTION );
		delete_option( Alert_Manager::SYNC_REFUSAL_OPTION );
		wp_clear_scheduled_hook( Alert_Manager::PATTERN_SCAN_HOOK );
		$this->captured = [];
	}

	/**
	 * Test that sync retry exhaustion triggers unified newspack_alert.
	 */
	public function test_sync_exhaustion_triggers_unified_alert() {
		$alert_fired = false;
		$alert_data  = null;
		add_action(
			'newspack_alert',
			function ( $data ) use ( &$alert_fired, &$alert_data ) {
				$alert_fired = true;
				$alert_data  = $data;
			}
		);

		do_action(
			'newspack_sync_retry_exhausted',
			[
				'integration_id' => 'esp',
				'contact'        => [ 'email' => 'test@example.com' ],
				'context'        => 'Reader registered',
				'retry_count'    => 5,
				'reason'         => 'Invalid API key',
			]
		);

		$this->assertTrue( $alert_fired, 'newspack_alert should fire.' );
		$this->assertEquals( 'sync_retry_exhausted', $alert_data['type'] );
		$this->assertEquals( 'error', $alert_data['severity'] );
		$this->assertArrayHasKey( 'message', $alert_data );
		$this->assertArrayHasKey( 'context', $alert_data );
		$this->assertArrayHasKey( 'timestamp', $alert_data );
	}

	/**
	 * Test that a permanent config-level failure forwards at warning severity
	 * (Watch). The hourly health check observes the same account state and
	 * owns the Slack escalation, so this path no longer pages.
	 */
	public function test_permanent_failure_alert() {
		$alerts = [];
		add_action(
			'newspack_alert',
			function ( $data ) use ( &$alerts ) {
				$alerts[] = $data;
			}
		);

		do_action(
			'newspack_sync_permanent_failure',
			[
				'integration_id' => 'esp',
				'user_id'        => 1,
				'context'        => 'Reader registered',
				'reason'         => 'Payment Required',
			]
		);

		$this->assertCount( 1, $alerts, 'The permanent failure should fire newspack_alert.' );
		$this->assertEquals( 'sync_permanent_failure', $alerts[0]['type'] );
		$this->assertEquals( 'warning', $alerts[0]['severity'], 'Permanent config failures reach the log, not Slack.' );
		$this->assertStringContainsString( 'Permanent config sync failure for integration "esp"', $alerts[0]['message'] );
	}

	/**
	 * Test that a permanent config failure is reported once an hour per
	 * integration: the account state is site-level, and the push log keeps
	 * the per-contact history.
	 */
	public function test_permanent_config_failure_reports_once_an_hour_per_integration() {
		$this->capture_alerts( 'sync_permanent_failure' );

		foreach ( [ 'esp', 'esp', 'crm' ] as $integration_id ) {
			do_action(
				'newspack_sync_permanent_failure',
				[
					'integration_id' => $integration_id,
					'user_id'        => 1,
					'context'        => 'Reader registered',
					'reason'         => 'Payment Required',
					'error_class'    => 'permanent_config',
				]
			);
		}

		$this->assertSame( [ 'esp', 'crm' ], array_column( array_column( $this->captured['sync_permanent_failure']['warning'], 'context' ), 'integration_id' ) );
	}

	/**
	 * Test that both permanent-failure classes stay out of Slack, and that
	 * the deletion-path message still names the dropped deletion signal.
	 */
	public function test_permanent_failure_classes_both_stay_out_of_slack() {
		$alerts = [];
		add_action(
			'newspack_alert',
			function ( $data ) use ( &$alerts ) {
				$alerts[] = $data;
			}
		);

		do_action(
			'newspack_sync_permanent_failure',
			[
				'integration_id' => 'esp',
				'email'          => 'gone@example.com',
				'mode'           => 'flag',
				'context'        => 'Account deletion',
				'reason'         => 'Your merge fields were invalid.',
				'error_class'    => 'permanent_contact',
			]
		);
		do_action(
			'newspack_sync_permanent_failure',
			[
				'integration_id' => 'esp',
				'user_id'        => 1,
				'context'        => 'Reader registered',
				'reason'         => 'Payment Required',
				'error_class'    => 'permanent_config',
			]
		);

		$this->assertCount( 2, $alerts );
		$this->assertEquals( 'warning', $alerts[0]['severity'] );
		$this->assertStringContainsString( 'deletion signal was not propagated', $alerts[0]['message'] );
		$this->assertEquals( 'warning', $alerts[1]['severity'] );
	}

	/**
	 * A permanent config failure pages only where the hourly health check
	 * isn't running, since nothing else then observes a disabled or unpaid
	 * account, and either way a repeat within the hour reports nothing. A run
	 * that is late but within HEALTH_STREAK_MAX_GAP still counts as running,
	 * so a slow WP-Cron doesn't page through this path.
	 *
	 * @dataProvider data_health_check_schedules
	 *
	 * @param int|null $next_run_offset   Seconds from now to the check's next run, or null when it is not scheduled.
	 * @param string   $expected_severity Severity of the failure's hourly report.
	 */
	public function test_permanent_config_failure_pages_only_while_the_health_check_is_not_running( $next_run_offset, $expected_severity ) {
		$this->set_health_check_next_run( null === $next_run_offset ? false : time() + $next_run_offset );
		$this->capture_alerts( 'sync_permanent_failure' );

		$payload = [
			'integration_id' => 'esp',
			'email'          => 'reader@example.test',
			'context'        => 'Reader registered',
			'reason'         => 'API Access has been disabled for this account.',
			'error_class'    => 'permanent_config',
		];
		do_action( 'newspack_sync_permanent_failure', $payload );
		do_action( 'newspack_sync_permanent_failure', $payload );

		$this->assertCount( 1, $this->captured['sync_permanent_failure'][ $expected_severity ] );
		$this->assertCount( 1, array_merge( ...array_values( $this->captured['sync_permanent_failure'] ) ), 'A repeat within the hour reports nothing.' );
	}

	/**
	 * Health-check schedules: switched off (not scheduled), a cron that
	 * stopped firing (overdue beyond the gap), and two that still run.
	 */
	public function data_health_check_schedules() {
		return [
			'not scheduled'          => [ null, 'error' ],
			'cron stalled'           => [ -Alert_Manager::HEALTH_STREAK_MAX_GAP - 1, 'error' ],
			'next run ahead'         => [ HOUR_IN_SECONDS, 'warning' ],
			'overdue within the gap' => [ -Alert_Manager::HEALTH_STREAK_MAX_GAP + MINUTE_IN_SECONDS, 'warning' ],
		];
	}

	/**
	 * An account that refuses writes but still answers the health check's
	 * read passes the check, so the refused push is the only signal. It
	 * waits for the integration's next check, and the pass alerts for it,
	 * once: later refusals and passes from the same account problem add
	 * nothing.
	 */
	public function test_refused_push_alerts_once_when_the_next_health_check_passes() {
		$this->capture_alerts( 'sync_permanent_failure' );

		$this->refuse_push( 'esp' );
		$this->assertCount( 0, $this->captured['sync_permanent_failure']['error'], 'The refusal waits for the check.' );

		// The refusals began two days before the latest one.
		$first_refused_at                 = time() - 2 * DAY_IN_SECONDS;
		$state                            = get_option( Alert_Manager::SYNC_REFUSAL_OPTION );
		$state['esp']['first_refused_at'] = $first_refused_at;
		update_option( Alert_Manager::SYNC_REFUSAL_OPTION, $state, false );

		$this->pass_health_check( 'esp' );
		$this->assertCount( 1, $this->captured['sync_permanent_failure']['error'] );
		$message = $this->captured['sync_permanent_failure']['error'][0]['message'];
		$this->assertStringContainsString( 'Integration "Mock esp" passes its health check', $message );
		$this->assertStringContainsString( 'since ' . gmdate( 'Y-m-d H:i', $first_refused_at ), $message );
		$this->assertStringEndsWith( 'Last error: Payment Required', $message );

		$this->refuse_push( 'esp' );
		$this->pass_health_check( 'esp' );
		$this->assertCount( 1, $this->captured['sync_permanent_failure']['error'], 'One alert per account problem.' );
		$this->assertCount( 2, $this->captured['sync_permanent_failure']['warning'], 'Every hourly report still reaches the log.' );
	}

	/**
	 * A check that fails sees the account problem itself and owns its report,
	 * so the refused push is dropped and a later pass doesn't alert for it.
	 */
	public function test_refused_push_does_not_alert_when_the_next_health_check_fails() {
		$this->capture_alerts( 'sync_permanent_failure' );

		$this->refuse_push( 'esp' );
		do_action( 'newspack_integration_health_check_failed', $this->make_health_check_payload( 'esp', [ 'connection_failed' ] ) );
		$this->assertFalse( get_option( Alert_Manager::SYNC_REFUSAL_OPTION ) );

		$this->pass_health_check( 'esp' );
		$this->assertCount( 0, $this->captured['sync_permanent_failure']['error'] );
	}

	/**
	 * One failed check, such as a provider timeout, doesn't end an account
	 * problem that has already alerted, so the refusals after it stay quiet.
	 */
	public function test_refused_push_does_not_alert_again_after_one_failed_health_check() {
		$this->capture_alerts( 'sync_permanent_failure' );

		$this->refuse_push( 'esp' );
		$this->pass_health_check( 'esp' );
		do_action( 'newspack_integration_health_check_failed', $this->make_health_check_payload( 'esp', [ 'connection_failed' ] ) );
		$this->pass_health_check( 'esp' );
		$this->refuse_push( 'esp' );
		$this->pass_health_check( 'esp' );

		$this->assertCount( 1, $this->captured['sync_permanent_failure']['error'] );
	}

	/**
	 * The record is marked before the alert is dispatched, so a
	 * `newspack_alert` handler that throws cannot make the next hourly check
	 * alert again.
	 */
	public function test_refused_push_alert_is_recorded_before_dispatch() {
		$this->refuse_push( 'esp' );

		$thrower = function () {
			throw new \RuntimeException( 'listener failed' );
		};
		add_action( 'newspack_alert', $thrower );
		try {
			$this->pass_health_check( 'esp' );
			$this->fail( 'The listener should have thrown.' );
		} catch ( \RuntimeException $e ) {
			remove_action( 'newspack_alert', $thrower );
		}

		$this->capture_alerts( 'sync_permanent_failure' );
		$this->pass_health_check( 'esp' );
		$this->assertCount( 0, $this->captured['sync_permanent_failure']['error'] );
	}

	/**
	 * A push refused while the check is failing is not recorded: the pass
	 * that ends the streak says nothing about a push refused during it.
	 */
	public function test_refused_push_during_a_failing_health_check_is_not_recorded() {
		$this->capture_alerts( 'sync_permanent_failure' );

		do_action( 'newspack_integration_health_check_failed', $this->make_health_check_payload( 'esp', [ 'connection_failed' ] ) );
		$this->refuse_push( 'esp' );
		$this->assertFalse( get_option( Alert_Manager::SYNC_REFUSAL_OPTION ) );

		$this->pass_health_check( 'esp' );
		$this->assertCount( 0, $this->captured['sync_permanent_failure']['error'] );
	}

	/**
	 * Where the check isn't running the refusal has already alerted by
	 * itself, so a record would alert for it again once the check resumes.
	 */
	public function test_refused_push_is_not_recorded_while_the_health_check_is_not_running() {
		$this->set_health_check_next_run( false );

		$this->refuse_push( 'esp' );

		$this->assertFalse( get_option( Alert_Manager::SYNC_REFUSAL_OPTION ) );
	}

	/**
	 * A record ends after SYNC_REFUSAL_MAX_GAP without a refusal, so the
	 * alert for an old account problem doesn't silence a new one.
	 */
	public function test_refused_push_after_a_long_silence_alerts_again() {
		$this->capture_alerts( 'sync_permanent_failure' );

		$this->refuse_push( 'esp' );
		$this->pass_health_check( 'esp' );
		$this->end_refusal_record( 'esp' );

		$this->refuse_push( 'esp' );
		$this->pass_health_check( 'esp' );

		$this->assertCount( 2, $this->captured['sync_permanent_failure']['error'] );
	}

	/**
	 * Once the account is fixed nothing refuses a push again, so a passing
	 * check is what removes the record a day later.
	 */
	public function test_health_check_pass_removes_an_ended_refusal_record() {
		$this->refuse_push( 'esp' );
		$this->pass_health_check( 'esp' );
		$this->end_refusal_record( 'esp' );

		$this->pass_health_check( 'esp' );
		$this->assertFalse( get_option( Alert_Manager::SYNC_REFUSAL_OPTION ) );
	}

	/**
	 * Records are per integration: one integration's passing check doesn't
	 * alert for another's refused push.
	 */
	public function test_refused_push_records_are_per_integration() {
		$this->capture_alerts( 'sync_permanent_failure' );

		$this->refuse_push( 'esp' );
		$this->pass_health_check( 'crm' );
		$this->assertCount( 0, $this->captured['sync_permanent_failure']['error'] );

		$this->pass_health_check( 'esp' );
		$this->assertSame( [ 'esp' ], array_column( array_column( $this->captured['sync_permanent_failure']['error'], 'context' ), 'integration_id' ) );
	}

	/**
	 * A deletion flag saved without its fields is not an account refusal, so
	 * it opens no record and a passing check doesn't alert for it.
	 */
	public function test_deletion_flag_config_failure_does_not_alert_when_the_health_check_passes() {
		$this->capture_alerts( 'sync_permanent_failure' );

		$this->refuse_push(
			'esp',
			[
				'mode'   => 'flag',
				'reason' => 'The provider saved the deletion flag without these fields: NP_Account_Deleted.',
			]
		);
		$this->assertFalse( get_option( Alert_Manager::SYNC_REFUSAL_OPTION ) );

		$this->pass_health_check( 'esp' );
		$this->assertCount( 0, $this->captured['sync_permanent_failure']['error'] );
	}

	/**
	 * Helper: move an integration's last refused push past
	 * SYNC_REFUSAL_MAX_GAP, as if the account had been fixed a day ago.
	 *
	 * @param string $integration_id Integration ID.
	 */
	private function end_refusal_record( $integration_id ) {
		$state                                       = get_option( Alert_Manager::SYNC_REFUSAL_OPTION );
		$state[ $integration_id ]['last_refused_at'] = time() - Alert_Manager::SYNC_REFUSAL_MAX_GAP - 1;
		update_option( Alert_Manager::SYNC_REFUSAL_OPTION, $state, false );
	}

	/**
	 * Helper: report a contact push the provider refused, as the first one
	 * in a new hour, past the report's hourly limit.
	 *
	 * @param string $integration_id Integration ID.
	 * @param array  $extra          Payload entries to add or override.
	 */
	private function refuse_push( $integration_id, $extra = [] ) {
		delete_transient( 'newspack_alert_pf_' . md5( $integration_id . ( isset( $extra['mode'] ) ? '|deletion' : '' ) ) );
		do_action(
			'newspack_sync_permanent_failure',
			array_merge(
				[
					'integration_id' => $integration_id,
					'user_id'        => 1,
					'email'          => 'reader@example.test',
					'context'        => 'Reader registered',
					'reason'         => 'Payment Required',
					'error_class'    => 'permanent_config',
				],
				$extra
			)
		);
	}

	/**
	 * Helper: pass an integration's health check.
	 *
	 * @param string $integration_id Integration ID.
	 */
	private function pass_health_check( $integration_id ) {
		do_action(
			'newspack_integration_health_check_passed',
			[
				'integration_id'   => $integration_id,
				'integration_name' => 'Mock ' . $integration_id,
			]
		);
	}

	/**
	 * Test that non-transient failure classes stay out of the failure log so
	 * never-fixable failures cannot trip the hourly pattern rules.
	 */
	public function test_record_failure_skips_non_transient_classes() {
		foreach ( [ 'benign', 'permanent_contact', 'permanent_config' ] as $error_class ) {
			Alert_Manager::record_failure(
				[
					'integration_id' => 'esp',
					'contact'        => [ 'email' => 'test@example.com' ],
					'reason'         => 'Some error',
					'error_class'    => $error_class,
				]
			);
		}

		$this->assertEmpty( get_option( Alert_Manager::FAILURE_LOG_OPTION, [] ), 'Non-transient classes must not be recorded.' );

		Alert_Manager::record_failure(
			[
				'integration_id' => 'esp',
				'contact'        => [ 'email' => 'test@example.com' ],
				'reason'         => 'Some error',
				'error_class'    => 'transient',
			]
		);
		Alert_Manager::record_failure(
			[
				'action_name' => 'reader_registered',
				'reason'      => 'Handler failed',
			]
		);

		$this->assertCount( 2, get_option( Alert_Manager::FAILURE_LOG_OPTION, [] ), 'Transient and unclassified failures must be recorded.' );
	}

	/**
	 * Test that data event retry exhaustion triggers unified newspack_alert.
	 */
	public function test_data_event_exhaustion_triggers_unified_alert() {
		$alert_fired = false;
		$alert_data  = null;
		add_action(
			'newspack_alert',
			function ( $data ) use ( &$alert_fired, &$alert_data ) {
				$alert_fired = true;
				$alert_data  = $data;
			}
		);

		do_action(
			'newspack_data_event_retry_exhausted',
			[
				'handler'     => [ 'SomeClass', 'some_method' ],
				'action_name' => 'reader_registered',
				'data'        => [],
				'retry_count' => 5,
				'reason'      => 'Handler threw exception',
			]
		);

		$this->assertTrue( $alert_fired, 'newspack_alert should fire.' );
		$this->assertEquals( 'data_event_retry_exhausted', $alert_data['type'] );
	}

	/**
	 * Test that get_pattern_rules returns default rules.
	 */
	public function test_get_pattern_rules_returns_defaults() {
		$rules = Alert_Manager::get_pattern_rules();
		$this->assertIsArray( $rules );
		$this->assertCount( 4, $rules );

		$ids = array_column( $rules, 'id' );
		$this->assertContains( 'same_user', $ids );
		$this->assertContains( 'same_event', $ids );
		$this->assertContains( 'same_integration', $ids );
		$this->assertContains( 'same_message', $ids );

		// Each rule has required keys.
		foreach ( $rules as $rule ) {
			$this->assertArrayHasKey( 'id', $rule );
			$this->assertArrayHasKey( 'label', $rule );
			$this->assertArrayHasKey( 'group_by', $rule );
			$this->assertArrayHasKey( 'threshold', $rule );
			$this->assertArrayHasKey( 'interval', $rule );
		}
	}

	/**
	 * Test that pattern rules are filterable.
	 */
	public function test_pattern_rules_are_filterable() {
		$custom_rule = [
			'id'        => 'custom_rule',
			'label'     => 'Custom',
			'group_by'  => 'custom_field',
			'threshold' => 10,
			'interval'  => 7200,
		];
		add_filter(
			'newspack_alert_pattern_rules',
			function ( $rules ) use ( $custom_rule ) {
				$rules[] = $custom_rule;
				return $rules;
			}
		);
		$rules = Alert_Manager::get_pattern_rules();
		$ids   = array_column( $rules, 'id' );
		$this->assertContains( 'custom_rule', $ids );
	}

	/**
	 * Test that each sync failure records a failure entry (not just exhaustion).
	 */
	public function test_sync_failure_records_entry() {

		do_action(
			'newspack_sync_contact_failed',
			[
				'integration_id' => 'mailchimp',
				'contact'        => [ 'email' => 'user@example.com' ],
				'context'        => 'Reader registered',
				'reason'         => 'Invalid API key',
			]
		);

		$log = get_option( Alert_Manager::FAILURE_LOG_OPTION, [] );
		$this->assertCount( 1, $log );
		$this->assertEquals( 'mailchimp', $log[0]['integration_id'] );
		$this->assertEquals( 'user@example.com', $log[0]['contact_email'] );
		$this->assertEquals( 'Invalid API key', $log[0]['reason'] );
		$this->assertNull( $log[0]['action_name'] );
	}

	/**
	 * Test that the failure record is filterable.
	 */
	public function test_failure_record_is_filterable() {

		add_filter(
			'newspack_alert_failure_record',
			function ( $record, $payload ) {
				$record['handler_name'] = is_array( $payload['handler'] ?? null )
					? implode( '::', $payload['handler'] )
					: ( $payload['handler'] ?? null );
				return $record;
			},
			10,
			2
		);

		do_action(
			'newspack_data_event_handler_failed',
			[
				'handler'     => [ 'SomeClass', 'some_method' ],
				'action_name' => 'reader_registered',
				'data'        => [],
				'reason'      => 'Handler threw exception',
			]
		);

		$log = get_option( Alert_Manager::FAILURE_LOG_OPTION, [] );
		$this->assertCount( 1, $log );
		$this->assertArrayHasKey( 'handler_name', $log[0] );
		$this->assertEquals( 'SomeClass::some_method', $log[0]['handler_name'] );
	}

	/**
	 * Test that each data event handler failure records a failure entry.
	 */
	public function test_data_event_failure_records_entry() {

		do_action(
			'newspack_data_event_handler_failed',
			[
				'handler'     => [ 'SomeClass', 'some_method' ],
				'action_name' => 'reader_registered',
				'data'        => [],
				'reason'      => 'Handler threw exception',
			]
		);

		$log = get_option( Alert_Manager::FAILURE_LOG_OPTION, [] );
		$this->assertCount( 1, $log );
		$this->assertEquals( 'reader_registered', $log[0]['action_name'] );
		$this->assertEquals( 'Handler threw exception', $log[0]['reason'] );
		$this->assertNull( $log[0]['integration_id'] );
		$this->assertNull( $log[0]['contact_email'] );
	}

	/**
	 * Test that the scanner fires a pattern alert when threshold is exceeded.
	 */
	public function test_scanner_fires_pattern_alert_above_threshold() {

		// Record 5 failures for the same integration (threshold is 5).
		$log = [];
		for ( $i = 0; $i < 5; $i++ ) {
			$log[] = [
				'timestamp'      => time() - 60,
				'integration_id' => 'mailchimp',
				'contact_email'  => "user{$i}@example.com",
				'action_name'    => null,
				'reason'         => "API timeout {$i}",
			];
		}
		update_option( Alert_Manager::FAILURE_LOG_OPTION, $log, false );

		$alert_fired = false;
		$alert_data  = null;
		add_action(
			'newspack_alert',
			function ( $data ) use ( &$alert_fired, &$alert_data ) {
				if ( 'failure_pattern' === $data['type'] ) {
					$alert_fired = true;
					$alert_data  = $data;
				}
			}
		);

		Alert_Manager::scan_failure_patterns();

		$this->assertTrue( $alert_fired, 'Pattern alert should fire when threshold is met.' );
		$this->assertEquals( 'failure_pattern', $alert_data['type'] );
		$this->assertEquals( 'error', $alert_data['severity'] );
		$this->assertEquals( 'same_integration', $alert_data['context']['rule_id'] );
		$this->assertEquals( 'mailchimp', $alert_data['context']['group_value'] );
		$this->assertEquals( 5, $alert_data['context']['count'] );
	}

	/**
	 * Test that the scanner does NOT fire when below threshold.
	 */
	public function test_scanner_does_not_fire_below_threshold() {

		// Record 4 failures (below threshold of 5).
		$log = [];
		for ( $i = 0; $i < 4; $i++ ) {
			$log[] = [
				'timestamp'      => time() - 60,
				'integration_id' => 'mailchimp',
				'contact_email'  => "user{$i}@example.com",
				'action_name'    => null,
				'reason'         => "API timeout {$i}",
			];
		}
		update_option( Alert_Manager::FAILURE_LOG_OPTION, $log, false );

		$alert_fired = false;
		add_action(
			'newspack_alert',
			function ( $data ) use ( &$alert_fired ) {
				if ( 'failure_pattern' === $data['type'] ) {
					$alert_fired = true;
				}
			}
		);

		Alert_Manager::scan_failure_patterns();

		$this->assertFalse( $alert_fired, 'Pattern alert should NOT fire below threshold.' );
	}

	/**
	 * Test that the scanner ignores failures outside the interval window.
	 */
	public function test_scanner_ignores_old_failures() {

		// Record 5 failures, but all older than the 1-hour interval.
		$log = [];
		for ( $i = 0; $i < 5; $i++ ) {
			$log[] = [
				'timestamp'      => time() - 7200,
				'integration_id' => 'mailchimp',
				'contact_email'  => "user{$i}@example.com",
				'action_name'    => null,
				'reason'         => "API timeout {$i}",
			];
		}
		update_option( Alert_Manager::FAILURE_LOG_OPTION, $log, false );

		$alert_fired = false;
		add_action(
			'newspack_alert',
			function ( $data ) use ( &$alert_fired ) {
				if ( 'failure_pattern' === $data['type'] ) {
					$alert_fired = true;
				}
			}
		);

		Alert_Manager::scan_failure_patterns();

		$this->assertFalse( $alert_fired, 'Pattern alert should NOT fire for old failures.' );
	}

	/**
	 * Test that the scanner does not re-alert the same pattern within the interval.
	 */
	public function test_scanner_deduplicates_alerts() {

		$log = [];
		for ( $i = 0; $i < 5; $i++ ) {
			$log[] = [
				'timestamp'      => time() - 60,
				'integration_id' => 'mailchimp',
				'contact_email'  => "user{$i}@example.com",
				'action_name'    => null,
				'reason'         => "API timeout {$i}",
			];
		}
		update_option( Alert_Manager::FAILURE_LOG_OPTION, $log, false );

		$fire_count = 0;
		add_action(
			'newspack_alert',
			function ( $data ) use ( &$fire_count ) {
				if ( 'failure_pattern' === $data['type'] ) {
					$fire_count++;
				}
			}
		);

		// First scan should fire.
		Alert_Manager::scan_failure_patterns();
		$this->assertEquals( 1, $fire_count, 'First scan should fire the pattern alert.' );

		// Re-add log entries (scanner cleans up, so repopulate).
		update_option( Alert_Manager::FAILURE_LOG_OPTION, $log, false );

		// Second scan should NOT fire (dedup transient active).
		Alert_Manager::scan_failure_patterns();
		$this->assertEquals( 1, $fire_count, 'Second scan should be deduplicated.' );
	}

	/**
	 * Test that firing `newspack_alert` reaches `newspack_log` via the
	 * registered listener with log_level 3 (Alert → Slack) for error severity.
	 */
	public function test_newspack_alert_emits_newspack_log_via_listener() {
		add_action( 'newspack_alert', [ Alert_Manager::class, 'forward_alert_to_log' ] );

		$captured = null;
		add_action(
			'newspack_log',
			function ( $code, $message, $params ) use ( &$captured ) {
				$captured = compact( 'code', 'message', 'params' );
			},
			10,
			3
		);

		do_action(
			'newspack_alert',
			[
				'type'      => 'sync_retry_exhausted',
				'severity'  => 'error',
				'message'   => 'Boom',
				'context'   => [ 'integration_id' => 'mailchimp' ],
				'timestamp' => time(),
			]
		);

		$this->assertNotNull( $captured, 'newspack_log should fire via the newspack_alert listener.' );
		$this->assertSame( 'sync_retry_exhausted', $captured['code'] );
		$this->assertSame( 'Boom', $captured['message'] );
		$this->assertSame( 'error', $captured['params']['type'] );
		$this->assertSame( 3, $captured['params']['log_level'] );
		$this->assertArrayNotHasKey( 'data', $captured['params'], 'Context should not be forwarded as data.' );
	}

	/**
	 * Test severity-to-destination routing. Only known error severities
	 * escalate to Slack (log_level 3); everything else — including
	 * 'warning', unknown values, and a missing severity — lands in Watch
	 * (log_level 2) so unanticipated alert shapes do not page on-call.
	 *
	 * @dataProvider data_severity_routing
	 *
	 * @param array  $alert         Alert payload to forward.
	 * @param string $expected_type Expected forwarded log `type`.
	 * @param int    $expected_lvl  Expected forwarded `log_level`.
	 */
	public function test_severity_routing( $alert, $expected_type, $expected_lvl ) {
		add_action( 'newspack_alert', [ Alert_Manager::class, 'forward_alert_to_log' ] );

		$captured = null;
		add_action(
			'newspack_log',
			function ( $code, $message, $params ) use ( &$captured ) {
				$captured = compact( 'code', 'message', 'params' );
			},
			10,
			3
		);

		do_action( 'newspack_alert', $alert );

		$this->assertNotNull( $captured );
		$this->assertSame( $expected_type, $captured['params']['type'] );
		$this->assertSame( $expected_lvl, $captured['params']['log_level'] );
	}

	/**
	 * Severity routing scenarios.
	 */
	public function data_severity_routing() {
		return [
			'error → Alert/Slack'      => [
				[
					'severity' => 'error',
					'message'  => 'x',
				],
				'error',
				3,
			],
			'critical → Alert/Slack'   => [
				[
					'severity' => 'critical',
					'message'  => 'x',
				],
				'error',
				3,
			],
			'warning → Watch'          => [
				[
					'severity' => 'warning',
					'message'  => 'x',
				],
				'debug',
				2,
			],
			'info → Watch'             => [
				[
					'severity' => 'info',
					'message'  => 'x',
				],
				'debug',
				2,
			],
			'empty severity → Watch'   => [
				[
					'severity' => '',
					'message'  => 'x',
				],
				'debug',
				2,
			],
			'missing severity → Watch' => [ [ 'message' => 'x' ], 'debug', 2 ],
		];
	}

	/**
	 * Test that an alert without a `type` falls back to the default
	 * `newspack_alert` log code.
	 */
	public function test_alert_without_type_uses_default_code() {
		add_action( 'newspack_alert', [ Alert_Manager::class, 'forward_alert_to_log' ] );

		$captured = null;
		add_action(
			'newspack_log',
			function ( $code, $message, $params ) use ( &$captured ) {
				$captured = compact( 'code', 'message', 'params' );
			},
			10,
			3
		);

		do_action(
			'newspack_alert',
			[
				'severity' => 'error',
				'message'  => 'No type here',
			] 
		);

		$this->assertNotNull( $captured );
		$this->assertSame( 'newspack_alert', $captured['code'] );
	}

	/**
	 * Alerts from a staging host are capped at Watch (log_level 2), so a
	 * broken sandbox never pages the on-call channel but still reaches the
	 * log.
	 */
	public function test_staging_site_alerts_are_capped_at_watch() {
		add_action( 'newspack_alert', [ Alert_Manager::class, 'forward_alert_to_log' ] );
		$staging = function () {
			return 'https://sandbox.newspackstaging.com';
		};
		add_filter( 'home_url', $staging );

		$captured = null;
		add_action(
			'newspack_log',
			function ( $code, $message, $params ) use ( &$captured ) {
				$captured = compact( 'code', 'message', 'params' );
			},
			10,
			3
		);

		try {
			do_action(
				'newspack_alert',
				[
					'type'     => 'integration_health_check_failed',
					'severity' => 'error',
					'message'  => 'Boom',
				]
			);
		} finally {
			remove_filter( 'home_url', $staging );
		}

		$this->assertNotNull( $captured, 'The entry must still reach the log.' );
		$this->assertSame( 2, $captured['params']['log_level'] );
		$this->assertSame( 'debug', $captured['params']['type'] );
	}

	/**
	 * Test that a numeric-zero message is still forwarded (it casts to the
	 * non-empty string '0'), unlike (bool) false which casts to ''.
	 */
	public function test_numeric_zero_message_is_forwarded() {
		add_action( 'newspack_alert', [ Alert_Manager::class, 'forward_alert_to_log' ] );

		$captured = null;
		add_action(
			'newspack_log',
			function ( $code, $message, $params ) use ( &$captured ) {
				$captured = compact( 'code', 'message', 'params' );
			},
			10,
			3
		);

		do_action(
			'newspack_alert',
			[
				'severity' => 'error',
				'message'  => 0,
			] 
		);

		$this->assertNotNull( $captured, 'A numeric 0 message should still be forwarded.' );
		$this->assertSame( '0', $captured['message'] );
	}

	/**
	 * Test that a contact email in the alert context is forwarded via
	 * Logger's structured `user_email` param and is NOT interpolated into
	 * the human-readable message that reaches Slack.
	 */
	public function test_contact_email_forwarded_via_user_email_param() {
		add_action( 'newspack_alert', [ Alert_Manager::class, 'forward_alert_to_log' ] );

		$captured = null;
		add_action(
			'newspack_log',
			function ( $code, $message, $params ) use ( &$captured ) {
				$captured = compact( 'code', 'message', 'params' );
			},
			10,
			3
		);

		// Sync/handler exhaustion payload: contact under context.contact.email.
		do_action(
			'newspack_sync_retry_exhausted',
			[
				'integration_id' => 'mailchimp',
				'contact'        => [ 'email' => 'reader@example.com' ],
				'retry_count'    => 5,
				'reason'         => 'Invalid API key',
			]
		);

		$this->assertNotNull( $captured );
		$this->assertSame( 'reader@example.com', $captured['params']['user_email'] );
		$this->assertStringNotContainsString( 'reader@example.com', $captured['message'], 'Email must not leak into the message.' );
	}

	/**
	 * Test that permanent-failure alerts forward the contact email via the
	 * structured `user_email` param for both the contact-sync payload (top-level
	 * `email`) and the deletion payload (keyed on `email`).
	 *
	 * @dataProvider permanent_failure_email_provider
	 *
	 * @param array $payload The newspack_sync_permanent_failure payload.
	 */
	public function test_permanent_failure_email_forwarded_via_user_email_param( $payload ) {
		add_action( 'newspack_alert', [ Alert_Manager::class, 'forward_alert_to_log' ] );

		$captured = null;
		add_action(
			'newspack_log',
			function ( $code, $message, $params ) use ( &$captured ) {
				$captured = compact( 'code', 'message', 'params' );
			},
			10,
			3
		);

		do_action( 'newspack_sync_permanent_failure', $payload );

		$this->assertNotNull( $captured );
		$this->assertSame( 'reader@example.com', $captured['params']['user_email'] );
		$this->assertStringNotContainsString( 'reader@example.com', $captured['message'], 'Email must not leak into the message.' );
	}

	/**
	 * Provides the two permanent-failure payload shapes that carry an email.
	 *
	 * @return array
	 */
	public function permanent_failure_email_provider() {
		return [
			'contact-sync path' => [
				[
					'integration_id' => 'esp',
					'user_id'        => 1,
					'email'          => 'reader@example.com',
					'context'        => 'Reader registered',
					'reason'         => 'Payment Required',
				],
			],
			'deletion path'     => [
				[
					'integration_id' => 'esp',
					'email'          => 'reader@example.com',
					'mode'           => 'delete',
					'context'        => 'Reader deleted',
					'reason'         => 'Payment Required',
				],
			],
		];
	}

	/**
	 * Test that a `same_user` failure pattern (grouped by contact email)
	 * forwards the email via `user_email` and keeps it out of the message.
	 */
	public function test_same_user_pattern_email_forwarded_via_user_email_param() {
		add_action( 'newspack_alert', [ Alert_Manager::class, 'forward_alert_to_log' ] );

		$captured = null;
		add_action(
			'newspack_log',
			function ( $code, $message, $params ) use ( &$captured ) {
				if ( 'failure_pattern' === $code || str_contains( (string) $message, 'Pattern detected' ) ) {
					$captured = compact( 'code', 'message', 'params' );
				}
			},
			10,
			3
		);

		// Five failures for the same contact email (same_user threshold is 5).
		$log = [];
		for ( $i = 0; $i < 5; $i++ ) {
			$log[] = [
				'timestamp'      => time() - 60,
				'integration_id' => "esp{$i}",
				'contact_email'  => 'reader@example.com',
				'action_name'    => "action_{$i}",
				'reason'         => "reason {$i}",
			];
		}
		update_option( Alert_Manager::FAILURE_LOG_OPTION, $log, false );

		Alert_Manager::scan_failure_patterns();

		$this->assertNotNull( $captured, 'A same_user pattern alert should be forwarded.' );
		$this->assertSame( 'reader@example.com', $captured['params']['user_email'] );
		$this->assertStringNotContainsString( 'reader@example.com', $captured['message'], 'Email must not leak into the message.' );
	}

	/**
	 * Test that malformed alerts (non-array, missing or non-scalar message)
	 * do not fire `newspack_log`.
	 *
	 * @dataProvider data_malformed_alerts
	 *
	 * @param mixed $alert The alert payload to forward.
	 */
	public function test_malformed_alert_does_not_emit_log( $alert ) {
		add_action( 'newspack_alert', [ Alert_Manager::class, 'forward_alert_to_log' ] );

		$fired = false;
		add_action(
			'newspack_log',
			function () use ( &$fired ) {
				$fired = true;
			}
		);

		do_action( 'newspack_alert', $alert );

		$this->assertFalse( $fired, 'newspack_log should not fire for malformed alerts.' );
	}

	/**
	 * Malformed alert payloads.
	 */
	public function data_malformed_alerts() {
		return [
			'non-array'            => [ 'string' ],
			'missing message'      => [ [ 'type' => 'x' ] ],
			'non-scalar message'   => [ [ 'message' => [ 'not', 'a', 'string' ] ] ],
			'empty string message' => [ [ 'message' => '' ] ],
			// (bool) false casts to '' so it is skipped like an empty string.
			'false message'        => [ [ 'message' => false ] ],
		];
	}

	/**
	 * Test that the pattern scan cron event is scheduled.
	 */
	public function test_pattern_scan_is_scheduled() {
		wp_clear_scheduled_hook( Alert_Manager::PATTERN_SCAN_HOOK );

		Alert_Manager::schedule_pattern_scan();

		$this->assertNotFalse(
			wp_next_scheduled( Alert_Manager::PATTERN_SCAN_HOOK ),
			'Pattern scan cron event should be scheduled.'
		);
	}

	/**
	 * Helper: build a health-check failure payload with the given codes.
	 *
	 * @param string   $integration_id Integration ID.
	 * @param string[] $codes          WP_Error codes to attach.
	 * @return array
	 */
	private function make_health_check_payload( $integration_id, array $codes ) {
		$error = new \WP_Error();
		foreach ( $codes as $code ) {
			$error->add( $code, sprintf( 'Mock: %s', $code ) );
		}
		return [
			'integration_id'   => $integration_id,
			'integration_name' => 'Mock ' . $integration_id,
			'error'            => $error,
		];
	}

	/**
	 * Capture `newspack_alert` payloads of one type into $this->captured,
	 * split by severity: 'error' pages Slack, 'warning' reaches the log.
	 * Read $this->captured after firing the actions under test.
	 *
	 * @param string $type The alert type to capture.
	 */
	private function capture_alerts( $type ) {
		$this->captured[ $type ] = [
			'error'   => [],
			'warning' => [],
		];
		add_action(
			'newspack_alert',
			function ( $data ) use ( $type ) {
				if ( $type === ( $data['type'] ?? '' ) && isset( $this->captured[ $type ][ $data['severity'] ?? '' ] ) ) {
					$this->captured[ $type ][ $data['severity'] ][] = $data;
				}
			}
		);
	}

	/**
	 * Helper: move an integration's whole failure streak into the past, as if
	 * the checks had stopped running after its last failure.
	 *
	 * @param string $integration_id Integration ID.
	 * @param int    $seconds        How far back to move the streak.
	 */
	private function age_health_record( $integration_id, $seconds ) {
		$state = get_option( Alert_Manager::HEALTH_STATE_OPTION );
		$state[ $integration_id ]['first_failed_at'] -= $seconds;
		$state[ $integration_id ]['last_failed_at']   = time() - $seconds;
		update_option( Alert_Manager::HEALTH_STATE_OPTION, $state, false );
	}

	/**
	 * Helper: make wp_next_scheduled() report the health check's next run,
	 * without touching the stored cron schedule.
	 *
	 * @param int|false $next_run Unix timestamp of the next run, or false when the check is not scheduled.
	 */
	private function set_health_check_next_run( $next_run ) {
		if ( $this->next_run_filter ) {
			remove_filter( 'pre_get_scheduled_event', $this->next_run_filter );
		}
		$this->next_run_filter = function ( $pre, $hook ) use ( $next_run ) {
			if ( Integrations::HEALTH_CHECK_CRON_HOOK !== $hook ) {
				return $pre;
			}
			if ( false === $next_run ) {
				return false;
			}
			return (object) [
				'hook'      => $hook,
				'timestamp' => $next_run,
				'schedule'  => 'hourly',
				'args'      => [],
				'interval'  => HOUR_IN_SECONDS,
			];
		};
		add_filter( 'pre_get_scheduled_event', $this->next_run_filter, 10, 2 );
	}

	/**
	 * Helper: fail an integration's health check until its record is broken.
	 *
	 * @param string $integration_id Integration ID.
	 */
	private function break_integration( $integration_id ) {
		$payload = $this->make_health_check_payload( $integration_id, [ 'connection_failed' ] );
		for ( $i = 0; $i < Alert_Manager::HEALTH_BROKEN_THRESHOLD; $i++ ) {
			do_action( 'newspack_integration_health_check_failed', $payload );
		}
	}

	/**
	 * Failures below the threshold reach the log at warning severity and
	 * never page.
	 */
	public function test_health_check_failed_below_threshold_is_watch_only() {
		$this->capture_alerts( 'integration_health_check_failed' );

		$payload = $this->make_health_check_payload( 'esp', [ 'connection_failed' ] );
		do_action( 'newspack_integration_health_check_failed', $payload );
		do_action( 'newspack_integration_health_check_failed', $payload );

		$this->assertCount( 0, $this->captured['integration_health_check_failed']['error'], 'Two failures must not page.' );
		$this->assertCount( 2, $this->captured['integration_health_check_failed']['warning'], 'Every failure reaches the log.' );

		$record = get_option( Alert_Manager::HEALTH_STATE_OPTION )['esp'];
		$this->assertSame( 'failing', $record['status'] );
		$this->assertSame( 2, $record['failures'] );
		$this->assertSame( 'Mock: connection_failed', $record['last_error'] );
	}

	/**
	 * The threshold-th consecutive failure pages once and fires the broken
	 * transition; later failures add nothing to Slack.
	 */
	public function test_health_check_failed_pages_once_at_threshold() {
		$this->capture_alerts( 'integration_health_check_failed' );
		$changed = [];
		add_action(
			'newspack_integration_health_changed',
			function ( $data ) use ( &$changed ) {
				$changed[] = $data;
			}
		);

		$payload = $this->make_health_check_payload( 'esp', [ 'connection_failed' ] );
		for ( $i = 0; $i < Alert_Manager::HEALTH_BROKEN_THRESHOLD + 2; $i++ ) {
			do_action( 'newspack_integration_health_check_failed', $payload );
		}

		$this->assertCount( 1, $this->captured['integration_health_check_failed']['error'], 'One outage pages exactly once.' );
		$this->assertCount( Alert_Manager::HEALTH_BROKEN_THRESHOLD + 1, $this->captured['integration_health_check_failed']['warning'], 'Every other failure reaches the log.' );
		$this->assertStringContainsString( 'failed 3 consecutive health checks', $this->captured['integration_health_check_failed']['error'][0]['message'] );

		$this->assertCount( 1, $changed, 'The broken transition fires once.' );
		$this->assertSame( 'broken', $changed[0]['state'] );
		$this->assertSame( 'esp', $changed[0]['integration_id'] );
		$this->assertSame( Alert_Manager::HEALTH_BROKEN_THRESHOLD, $changed[0]['failures'] );
		$this->assertSame( 'other', $changed[0]['error_class'] );

		$record = get_option( Alert_Manager::HEALTH_STATE_OPTION )['esp'];
		$this->assertSame( 'broken', $record['status'] );
		$this->assertSame( Alert_Manager::HEALTH_BROKEN_THRESHOLD + 2, $record['failures'] );
	}

	/**
	 * A publisher-side error is classified on the transition and named in
	 * the page, since that is the part the on-call can act on.
	 */
	public function test_health_check_failed_names_publisher_side_causes() {
		$this->capture_alerts( 'integration_health_check_failed' );
		$payload = [
			'integration_id'   => 'esp',
			'integration_name' => 'Newsletter ESP',
			'error'            => new \WP_Error( 'newspack_newsletters_connection_error', '403: API Access has been disabled for this account.' ),
		];
		for ( $i = 0; $i < Alert_Manager::HEALTH_BROKEN_THRESHOLD; $i++ ) {
			do_action( 'newspack_integration_health_check_failed', $payload );
		}

		$this->assertCount( 1, $this->captured['integration_health_check_failed']['error'] );
		$this->assertStringContainsString( 'on the publisher side', $this->captured['integration_health_check_failed']['error'][0]['message'] );
		$this->assertSame( 'publisher', $this->captured['integration_health_check_failed']['error'][0]['context']['health']['error_class'] );
	}

	/**
	 * Each integration keeps its own record, so two integrations failing
	 * with the same error page independently.
	 */
	public function test_health_check_failed_keeps_one_record_per_integration() {
		$this->capture_alerts( 'integration_health_check_failed' );

		foreach ( [ 'esp', 'crm' ] as $integration_id ) {
			$payload = $this->make_health_check_payload( $integration_id, [ 'connection_failed' ] );
			for ( $i = 0; $i < Alert_Manager::HEALTH_BROKEN_THRESHOLD; $i++ ) {
				do_action( 'newspack_integration_health_check_failed', $payload );
			}
		}

		$this->assertCount( 2, $this->captured['integration_health_check_failed']['error'], 'Distinct integrations each page once.' );
		$this->assertCount( 2, get_option( Alert_Manager::HEALTH_STATE_OPTION ) );
	}

	/**
	 * A changed error message on an already-broken integration updates the
	 * record and does not page again. The old dedup keyed on message text,
	 * which re-paged every hour for a timeout message carrying a float.
	 */
	public function test_health_check_failed_changed_message_does_not_repage() {
		$this->capture_alerts( 'integration_health_check_failed' );

		$first  = [
			'integration_id'   => 'esp',
			'integration_name' => 'Mock esp',
			'error'            => new \WP_Error( 'connection_failed', 'Request timed out after 20.001555 seconds.' ),
		];
		$second = [
			'integration_id'   => 'esp',
			'integration_name' => 'Mock esp',
			'error'            => new \WP_Error( 'connection_failed', 'Request timed out after 20.002996 seconds.' ),
		];
		for ( $i = 0; $i < Alert_Manager::HEALTH_BROKEN_THRESHOLD; $i++ ) {
			do_action( 'newspack_integration_health_check_failed', $first );
		}
		do_action( 'newspack_integration_health_check_failed', $second );
		do_action( 'newspack_integration_health_check_failed', $second );

		$this->assertCount( 1, $this->captured['integration_health_check_failed']['error'], 'A new message on a broken integration must not page again.' );
		$this->assertSame( 'Request timed out after 20.002996 seconds.', get_option( Alert_Manager::HEALTH_STATE_OPTION )['esp']['last_error'] );
	}

	/**
	 * The record is written BEFORE dispatch so a `newspack_alert` handler
	 * that throws cannot leave the transition unrecorded and page again on
	 * the next hourly cron.
	 */
	public function test_health_check_failed_records_state_before_dispatch() {
		$payload = $this->make_health_check_payload( 'esp', [ 'connection_failed' ] );
		for ( $i = 0; $i < Alert_Manager::HEALTH_BROKEN_THRESHOLD - 1; $i++ ) {
			do_action( 'newspack_integration_health_check_failed', $payload );
		}

		$listener = function () {
			throw new \RuntimeException( 'Simulated handler failure.' );
		};
		add_action( 'newspack_alert', $listener );
		try {
			do_action( 'newspack_integration_health_check_failed', $payload );
		} catch ( \RuntimeException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Expected: the handler is intentionally throwing.
		} finally {
			remove_action( 'newspack_alert', $listener );
		}

		$this->assertSame( 'broken', get_option( Alert_Manager::HEALTH_STATE_OPTION )['esp']['status'], 'The transition must be recorded even when dispatch throws.' );

		$this->capture_alerts( 'integration_health_check_failed' );
		do_action( 'newspack_integration_health_check_failed', $payload );
		$this->assertCount( 0, $this->captured['integration_health_check_failed']['error'], 'The next failure must not page again.' );
	}

	/**
	 * A failing streak interrupted by a gap longer than
	 * HEALTH_STREAK_MAX_GAP starts over, so the next failure neither
	 * completes the old streak nor reports a start date from before the gap.
	 */
	public function test_health_check_failed_restarts_a_streak_after_a_gap() {
		$this->capture_alerts( 'integration_health_check_failed' );

		$payload = $this->make_health_check_payload( 'esp', [ 'connection_failed' ] );
		for ( $i = 0; $i < Alert_Manager::HEALTH_BROKEN_THRESHOLD - 1; $i++ ) {
			do_action( 'newspack_integration_health_check_failed', $payload );
		}
		$this->age_health_record( 'esp', Alert_Manager::HEALTH_STREAK_MAX_GAP + 1 );

		do_action( 'newspack_integration_health_check_failed', $payload );

		$this->assertCount( 0, $this->captured['integration_health_check_failed']['error'], 'A failure after a gap must not complete the old streak.' );
		$record = get_option( Alert_Manager::HEALTH_STATE_OPTION )['esp'];
		$this->assertSame( 1, $record['failures'] );
		$this->assertGreaterThan( time() - HOUR_IN_SECONDS, $record['first_failed_at'] );
	}

	/**
	 * A broken record survives a gap: the outage is already reported and no
	 * passing check observed it end, so failures after the gap page nothing.
	 */
	public function test_health_check_failed_keeps_a_broken_outage_across_a_gap() {
		$this->capture_alerts( 'integration_health_check_failed' );

		$payload = $this->make_health_check_payload( 'esp', [ 'connection_failed' ] );
		for ( $i = 0; $i < Alert_Manager::HEALTH_BROKEN_THRESHOLD; $i++ ) {
			do_action( 'newspack_integration_health_check_failed', $payload );
		}
		$this->age_health_record( 'esp', Alert_Manager::HEALTH_STREAK_MAX_GAP + 1 );

		for ( $i = 0; $i < Alert_Manager::HEALTH_BROKEN_THRESHOLD; $i++ ) {
			do_action( 'newspack_integration_health_check_failed', $payload );
		}

		$this->assertCount( 1, $this->captured['integration_health_check_failed']['error'], 'One outage pages once, gap or not.' );
		$this->assertSame( 'broken', get_option( Alert_Manager::HEALTH_STATE_OPTION )['esp']['status'] );
	}

	/**
	 * A pass after broken fires the recovered transition, logs at warning
	 * severity, and clears the record so a fresh outage can page again.
	 */
	public function test_health_check_passed_after_broken_reports_recovery() {
		$this->capture_alerts( 'integration_health_check_failed' );
		$this->capture_alerts( 'integration_health_check_recovered' );
		$changed = [];
		add_action(
			'newspack_integration_health_changed',
			function ( $data ) use ( &$changed ) {
				$changed[] = $data;
			}
		);

		$failure = $this->make_health_check_payload( 'esp', [ 'connection_failed' ] );
		$pass    = [
			'integration_id'   => 'esp',
			'integration_name' => 'Mock esp',
		];
		for ( $i = 0; $i < Alert_Manager::HEALTH_BROKEN_THRESHOLD; $i++ ) {
			do_action( 'newspack_integration_health_check_failed', $failure );
		}
		do_action( 'newspack_integration_health_check_passed', $pass );

		$this->assertCount( 2, $changed );
		$this->assertSame( 'recovered', $changed[1]['state'] );
		$this->assertSame( 'esp', $changed[1]['integration_id'] );
		$this->assertSame( Alert_Manager::HEALTH_BROKEN_THRESHOLD, $changed[1]['failures'] );
		$this->assertSame( 'Mock: connection_failed', $changed[1]['error'] );

		$this->assertCount( 1, $this->captured['integration_health_check_recovered']['warning'], 'Recovery reaches the log without paging.' );
		$this->assertCount( 0, $this->captured['integration_health_check_recovered']['error'] );
		$this->assertStringContainsString( 'passing again', $this->captured['integration_health_check_recovered']['warning'][0]['message'] );

		$this->assertFalse( get_option( Alert_Manager::HEALTH_STATE_OPTION ), 'The last record clears the option.' );

		for ( $i = 0; $i < Alert_Manager::HEALTH_BROKEN_THRESHOLD; $i++ ) {
			do_action( 'newspack_integration_health_check_failed', $failure );
		}
		$this->assertCount( 2, $this->captured['integration_health_check_failed']['error'], 'A new outage after recovery pages again.' );
	}

	/**
	 * A pass while merely failing (below the threshold) resets the record
	 * silently: nothing was reported, so there is nothing to recover from.
	 */
	public function test_health_check_passed_while_failing_resets_silently() {
		$this->capture_alerts( 'integration_health_check_failed' );
		$this->capture_alerts( 'integration_health_check_recovered' );
		$changed = [];
		add_action(
			'newspack_integration_health_changed',
			function ( $data ) use ( &$changed ) {
				$changed[] = $data;
			}
		);

		$failure = $this->make_health_check_payload( 'esp', [ 'connection_failed' ] );
		$pass    = [
			'integration_id'   => 'esp',
			'integration_name' => 'Mock esp',
		];
		do_action( 'newspack_integration_health_check_failed', $failure );
		do_action( 'newspack_integration_health_check_failed', $failure );
		do_action( 'newspack_integration_health_check_passed', $pass );

		$this->assertCount( 0, $changed, 'No transition below the threshold.' );
		$this->assertCount( 0, $this->captured['integration_health_check_recovered']['warning'] );
		$this->assertFalse( get_option( Alert_Manager::HEALTH_STATE_OPTION ) );

		// The count restarted: two more failures do not reach the threshold.
		do_action( 'newspack_integration_health_check_failed', $failure );
		do_action( 'newspack_integration_health_check_failed', $failure );
		$this->assertCount( 0, $this->captured['integration_health_check_failed']['error'] );
	}

	/**
	 * A pass with no health record and no refusal record is the hourly steady
	 * state and must not write either option.
	 */
	public function test_health_check_passed_when_healthy_writes_nothing() {
		$writes  = 0;
		$counter = function () use ( &$writes ) {
			$writes++;
		};
		$options = [ Alert_Manager::HEALTH_STATE_OPTION, Alert_Manager::SYNC_REFUSAL_OPTION ];
		foreach ( $options as $option ) {
			add_action( 'add_option_' . $option, $counter );
			add_action( 'update_option_' . $option, $counter );
		}
		$changed = [];
		add_action(
			'newspack_integration_health_changed',
			function ( $data ) use ( &$changed ) {
				$changed[] = $data;
			}
		);

		try {
			do_action(
				'newspack_integration_health_check_passed',
				[
					'integration_id'   => 'esp',
					'integration_name' => 'Mock esp',
				]
			);
		} finally {
			foreach ( $options as $option ) {
				remove_action( 'add_option_' . $option, $counter );
				remove_action( 'update_option_' . $option, $counter );
			}
		}

		$this->assertSame( 0, $writes );
		$this->assertCount( 0, $changed );
	}

	/**
	 * A run that no longer checks a broken integration (disabled, or no
	 * longer set up) drops its record and closes the outage as disconnected,
	 * so the integration's next outage pages again.
	 */
	public function test_health_check_run_closes_a_broken_integration_it_no_longer_checks() {
		$this->capture_alerts( 'integration_health_check_failed' );
		$this->capture_alerts( 'integration_health_check_disconnected' );
		$changed = [];
		add_action(
			'newspack_integration_health_changed',
			function ( $data ) use ( &$changed ) {
				$changed[] = $data;
			}
		);

		$failure = $this->make_health_check_payload( 'esp', [ 'connection_failed' ] );
		for ( $i = 0; $i < Alert_Manager::HEALTH_BROKEN_THRESHOLD; $i++ ) {
			do_action( 'newspack_integration_health_check_failed', $failure );
		}
		do_action( 'newspack_integration_health_checks_completed', [] );

		$this->assertFalse( get_option( Alert_Manager::HEALTH_STATE_OPTION ), 'The unchecked integration loses its record.' );
		$this->assertCount( 2, $changed );
		$this->assertSame( 'disconnected', $changed[1]['state'] );
		$this->assertSame( 'esp', $changed[1]['integration_id'] );
		$this->assertSame( 'Mock esp', $changed[1]['integration_name'] );
		$this->assertCount( 1, $this->captured['integration_health_check_disconnected']['warning'], 'The closure reaches the log without paging.' );

		for ( $i = 0; $i < Alert_Manager::HEALTH_BROKEN_THRESHOLD; $i++ ) {
			do_action( 'newspack_integration_health_check_failed', $failure );
		}
		$this->assertCount( 2, $this->captured['integration_health_check_failed']['error'], 'Its next outage pages again.' );
	}

	/**
	 * A run keeps the records of the integrations it checked, and drops the
	 * failing record of one it no longer checks without reporting anything,
	 * since that streak never paged.
	 */
	public function test_health_check_run_keeps_only_the_records_it_checked() {
		$changed = [];
		add_action(
			'newspack_integration_health_changed',
			function ( $data ) use ( &$changed ) {
				$changed[] = $data;
			}
		);

		do_action( 'newspack_integration_health_check_failed', $this->make_health_check_payload( 'esp', [ 'connection_failed' ] ) );
		do_action( 'newspack_integration_health_check_failed', $this->make_health_check_payload( 'crm', [ 'connection_failed' ] ) );
		do_action( 'newspack_integration_health_checks_completed', [ 'esp' ] );

		$this->assertSame( [ 'esp' ], array_keys( get_option( Alert_Manager::HEALTH_STATE_OPTION ) ) );
		$this->assertCount( 0, $changed );
	}

	/**
	 * While an integration is broken, a contact whose retries run out reaches
	 * the log only: the outage has already paged once. An integration that
	 * isn't broken still pages.
	 */
	public function test_sync_retry_exhausted_for_a_broken_integration_does_not_page() {
		$this->break_integration( 'esp' );
		$this->capture_alerts( 'sync_retry_exhausted' );

		foreach ( [ 'esp', 'crm' ] as $integration_id ) {
			do_action(
				'newspack_sync_retry_exhausted',
				[
					'integration_id' => $integration_id,
					'retry_count'    => 5,
					'reason'         => 'API Key Invalid: Your API key may be invalid.',
				]
			);
		}

		$this->assertCount( 1, $this->captured['sync_retry_exhausted']['warning'] );
		$this->assertSame( 'esp', $this->captured['sync_retry_exhausted']['warning'][0]['context']['integration_id'] );
		$this->assertCount( 1, $this->captured['sync_retry_exhausted']['error'] );
		$this->assertSame( 'crm', $this->captured['sync_retry_exhausted']['error'][0]['context']['integration_id'] );
	}

	/**
	 * A deletion whose retries run out pings even while its integration is
	 * broken. The outage's own ping doesn't cover it: once the deletion stops
	 * retrying, nothing re-sends it after the account is fixed, so someone
	 * has to finish it at the provider. One ping an hour per integration
	 * carries the outage; the other readers reach the log.
	 */
	public function test_sync_retry_exhausted_for_deletions_pings_once_an_hour_while_the_integration_is_broken() {
		$this->break_integration( 'esp' );
		$this->capture_alerts( 'sync_retry_exhausted' );

		$deletions = [
			[ 'esp', 'first@example.test' ],
			[ 'esp', 'second@example.test' ],
			[ 'crm', 'third@example.test' ],
		];
		foreach ( $deletions as [ $integration_id, $email ] ) {
			do_action(
				'newspack_sync_retry_exhausted',
				[
					'integration_id' => $integration_id,
					'email'          => $email,
					'mode'           => 'delete',
					'context'        => 'Reader deleted',
					'retry_count'    => 5,
					'reason'         => 'Payment Required',
				]
			);
		}

		$pinged = array_column( array_column( $this->captured['sync_retry_exhausted']['error'], 'context' ), 'email' );
		$this->assertSame( [ 'first@example.test', 'third@example.test' ], $pinged, 'Each integration pings once.' );
		$this->assertStringContainsString( 'deletion', $this->captured['sync_retry_exhausted']['error'][0]['message'] );
		$this->assertStringContainsString( 'Further deletions', $this->captured['sync_retry_exhausted']['error'][0]['message'], 'The ping says later deletions this hour go to the log.' );
		$this->assertCount( 1, $this->captured['sync_retry_exhausted']['warning'], 'The second reader still reaches the log.' );
		$this->assertStringNotContainsString( 'Further deletions', $this->captured['sync_retry_exhausted']['warning'][0]['message'], 'Log-only entries do not repeat the pointer.' );
	}

	/**
	 * A deletion flag saved without its fields is reported apart from the
	 * account failures that share its class: in the same hour, neither holds
	 * back the other, and the deletion's message says it is one.
	 */
	public function test_a_deletion_flag_config_failure_does_not_take_the_account_failure_slot() {
		$this->capture_alerts( 'sync_permanent_failure' );

		do_action(
			'newspack_sync_permanent_failure',
			[
				'integration_id' => 'esp',
				'email'          => 'reader@example.test',
				'mode'           => 'flag',
				'context'        => 'Reader deleted',
				'reason'         => 'The provider saved the deletion flag without these fields: NP_Account_Deleted.',
				'error_class'    => 'permanent_config',
			]
		);
		do_action(
			'newspack_sync_permanent_failure',
			[
				'integration_id' => 'esp',
				'user_id'        => 1,
				'context'        => 'Reader registered',
				'reason'         => 'Payment Required',
				'error_class'    => 'permanent_config',
			]
		);

		$alerts = array_merge( ...array_values( $this->captured['sync_permanent_failure'] ) );
		$this->assertCount( 2, $alerts );
		$this->assertStringContainsString( 'account-deletion', $alerts[0]['message'] );
		$this->assertStringNotContainsString( 'account-deletion', $alerts[1]['message'] );
	}

	/**
	 * A broken integration's contact failures stay out of the failure log, so
	 * its outage doesn't trip the hourly pattern rules. Another
	 * integration's failures are still recorded.
	 */
	public function test_broken_integration_failures_stay_out_of_the_failure_log() {
		$this->break_integration( 'esp' );

		foreach ( [ 'esp', 'crm' ] as $integration_id ) {
			do_action(
				'newspack_sync_contact_failed',
				[
					'integration_id' => $integration_id,
					'contact'        => [ 'email' => 'reader@example.test' ],
					'context'        => 'Reader registered',
					'reason'         => 'API Key Invalid: Your API key may be invalid.',
				]
			);
		}

		$this->assertSame( [ 'crm' ], array_column( get_option( Alert_Manager::FAILURE_LOG_OPTION, [] ), 'integration_id' ) );
	}

	/**
	 * Before the record turns broken, retry exhaustion still pages. An outage
	 * that ends after two failed checks never pages from the health check, and
	 * on a quiet site the pattern rules don't reach their threshold either, so
	 * these alerts are its only page.
	 */
	public function test_sync_retry_exhausted_while_the_check_is_only_failing_still_pages() {
		do_action( 'newspack_integration_health_check_failed', $this->make_health_check_payload( 'esp', [ 'connection_failed' ] ) );
		$this->capture_alerts( 'sync_retry_exhausted' );

		do_action(
			'newspack_sync_retry_exhausted',
			[
				'integration_id' => 'esp',
				'retry_count'    => 5,
				'reason'         => 'Request timed out.',
			]
		);

		$this->assertCount( 1, $this->captured['sync_retry_exhausted']['error'] );
	}

	/**
	 * A broken record the check has stopped updating mutes nothing: only a
	 * check run clears a record, so one left behind by a check that was
	 * switched off would otherwise silence the integration's later outages.
	 */
	public function test_a_stale_broken_record_stops_muting_sync_alerts() {
		$this->break_integration( 'esp' );
		$this->age_health_record( 'esp', Alert_Manager::HEALTH_STREAK_MAX_GAP + 1 );
		$this->capture_alerts( 'sync_retry_exhausted' );

		$payload = [
			'integration_id' => 'esp',
			'contact'        => [ 'email' => 'reader@example.test' ],
			'retry_count'    => 5,
			'reason'         => 'Request timed out.',
		];
		do_action( 'newspack_sync_retry_exhausted', $payload );
		Alert_Manager::record_failure( $payload );

		$this->assertCount( 1, $this->captured['sync_retry_exhausted']['error'], 'Retry exhaustion pages again.' );
		$this->assertSame( [ 'esp' ], array_column( get_option( Alert_Manager::FAILURE_LOG_OPTION, [] ), 'integration_id' ), 'Failures reach the failure log again.' );
	}

	/**
	 * Entries logged while an integration was failing stay in the failure log
	 * after it turns broken; the scan skips them, since its outage has paged.
	 */
	public function test_scanner_skips_a_broken_integrations_entries() {
		$log = [];
		foreach ( [ 'esp', 'crm' ] as $integration_id ) {
			for ( $i = 0; $i < 5; $i++ ) {
				$log[] = [
					'timestamp'      => time() - 60,
					'integration_id' => $integration_id,
					'contact_email'  => "{$integration_id}{$i}@example.com",
					'action_name'    => null,
					'reason'         => "{$integration_id} timeout {$i}",
				];
			}
		}
		update_option( Alert_Manager::FAILURE_LOG_OPTION, $log, false );
		$this->break_integration( 'esp' );
		$this->capture_alerts( 'failure_pattern' );

		Alert_Manager::scan_failure_patterns();

		$this->assertSame( [ 'crm' ], array_column( array_column( $this->captured['failure_pattern']['error'], 'context' ), 'group_value' ) );
	}

	/**
	 * A state-change listener that throws must not cancel the page for the
	 * outage or the log entry for its recovery: the record already holds the
	 * new state, so no later check would send either.
	 */
	public function test_health_changed_listener_that_throws_does_not_cancel_alerts() {
		$this->capture_alerts( 'integration_health_check_failed' );
		$this->capture_alerts( 'integration_health_check_recovered' );
		$this->capture_alerts( 'integration_health_changed_listener_failed' );
		add_action(
			'newspack_integration_health_changed',
			function () {
				throw new \RuntimeException( 'Simulated listener failure.' );
			}
		);

		$this->break_integration( 'esp' );
		do_action(
			'newspack_integration_health_check_passed',
			[
				'integration_id'   => 'esp',
				'integration_name' => 'Mock esp',
			]
		);

		$this->assertCount( 1, $this->captured['integration_health_check_failed']['error'], 'The outage still pages.' );
		$this->assertCount( 1, $this->captured['integration_health_check_recovered']['warning'], 'The recovery still reaches the log.' );
		$this->assertCount( 2, $this->captured['integration_health_changed_listener_failed']['warning'], 'Each failed dispatch reaches the log.' );
	}

	/**
	 * An outage an issue tracks reaches the log with the issue URL instead of
	 * paging, and the URL stays on the record and on the broken change. The
	 * record turns broken only once the answer is in.
	 */
	public function test_health_check_tracked_outage_reaches_the_log_with_its_issue() {
		$this->capture_alerts( 'integration_health_check_failed' );
		$asked   = [];
		$changed = [];
		add_filter(
			'newspack_integration_health_issue_url',
			function ( $issue_url, $change ) use ( &$asked ) {
				$asked[] = $change + [ 'stored_status' => get_option( Alert_Manager::HEALTH_STATE_OPTION )['esp']['status'] ];
				return 'https://linear.app/example/issue/NP-1';
			},
			10,
			2
		);
		add_action(
			'newspack_integration_health_changed',
			function ( $data ) use ( &$changed ) {
				$changed[] = $data;
			}
		);

		$this->break_integration( 'esp' );

		$this->assertCount( 1, $asked, 'Only the broken transition asks for an issue.' );
		$this->assertSame( 'broken', $asked[0]['state'] );
		$this->assertSame( 'failing', $asked[0]['stored_status'], 'The record turns broken only after the answer, so a run that dies waiting asks again.' );
		$this->assertCount( 0, $this->captured['integration_health_check_failed']['error'], 'A tracked outage does not page.' );
		$this->assertStringContainsString( 'Tracked in https://linear.app/example/issue/NP-1.', end( $this->captured['integration_health_check_failed']['warning'] )['message'] );
		$this->assertSame( 'https://linear.app/example/issue/NP-1', get_option( Alert_Manager::HEALTH_STATE_OPTION )['esp']['issue_url'] );
		$this->assertSame( 'https://linear.app/example/issue/NP-1', $changed[0]['issue_url'] );
	}

	/**
	 * The issue URL travels with the outage's closing change, so whoever
	 * opened the issue can update it: on a pass, and on a run that stops
	 * checking the integration.
	 */
	public function test_health_check_issue_url_travels_with_recovery_and_disconnection() {
		add_filter( 'newspack_integration_health_issue_url', fn() => 'https://linear.app/example/issue/NP-1' );
		$changed = [];
		add_action(
			'newspack_integration_health_changed',
			function ( $data ) use ( &$changed ) {
				$changed[ $data['state'] ] = $data;
			}
		);

		$this->break_integration( 'esp' );
		do_action(
			'newspack_integration_health_check_passed',
			[
				'integration_id'   => 'esp',
				'integration_name' => 'Mock esp',
			]
		);
		$this->break_integration( 'crm' );
		do_action( 'newspack_integration_health_checks_completed', [] );

		$this->assertSame( 'https://linear.app/example/issue/NP-1', $changed['recovered']['issue_url'] );
		$this->assertSame( 'https://linear.app/example/issue/NP-1', $changed['disconnected']['issue_url'] );
	}

	/**
	 * An outage pages when nothing usable tracks it: a callback that throws,
	 * or one that returns something other than an absolute https URL.
	 *
	 * @dataProvider data_unusable_issue_urls
	 *
	 * @param callable $callback The issue URL filter callback.
	 */
	public function test_health_check_pages_when_no_usable_issue_tracks_the_outage( $callback ) {
		$this->capture_alerts( 'integration_health_check_failed' );
		add_filter( 'newspack_integration_health_issue_url', $callback );

		$this->break_integration( 'esp' );

		$this->assertCount( 1, $this->captured['integration_health_check_failed']['error'] );
		$this->assertArrayNotHasKey( 'issue_url', get_option( Alert_Manager::HEALTH_STATE_OPTION )['esp'] );
	}

	/**
	 * A callback that throws is reported in the log, since the page that follows
	 * looks the same as an untracked outage's.
	 */
	public function test_health_check_issue_url_callback_failure_is_logged() {
		$this->capture_alerts( 'integration_health_issue_url_failed' );
		add_filter(
			'newspack_integration_health_issue_url',
			// phpcs:ignore WordPressVIPMinimum.Hooks.AlwaysReturnInFilter -- Throwing is what this test is about.
			function () {
				throw new \RuntimeException( 'Simulated hub failure.' );
			}
		);

		$this->break_integration( 'esp' );

		$this->assertCount( 1, $this->captured['integration_health_issue_url_failed']['warning'] );
	}

	/**
	 * Issue URL callbacks that must not stop the page.
	 */
	public function data_unusable_issue_urls() {
		return [
			'throws'            => [
				function () {
					throw new \RuntimeException( 'Simulated hub failure.' );
				},
			],
			'plain http'        => [ fn() => 'http://linear.app/example/issue/NP-1' ],
			'no scheme'         => [ fn() => 'NP-1' ],
			'relative'          => [ fn() => '/issue/NP-1' ],
			'protocol-relative' => [ fn() => '//linear.app/example/issue/NP-1' ],
			'no host'           => [ fn() => 'https:NP-1' ],
			'not a string'      => [ fn() => [ 'https://linear.app/example/issue/NP-1' ] ],
		];
	}

	/**
	 * Health-check errors classify as publisher-side when the ESP account
	 * itself is the problem, and as other for anything else.
	 *
	 * @dataProvider data_health_error_classification
	 *
	 * @param string     $message  The WP_Error message.
	 * @param string     $expected 'publisher' or 'other'.
	 * @param string|int $code     The WP_Error code.
	 * @param mixed      $data     The WP_Error data.
	 */
	public function test_classify_health_error( $message, $expected, $code = 'newspack_newsletters_connection_error', $data = '' ) {
		$method = new \ReflectionMethod( Alert_Manager::class, 'classify_health_error' );
		$method->setAccessible( true );

		$this->assertSame( $expected, $method->invoke( null, new \WP_Error( $code, $message, $data ) ) );
	}

	/**
	 * Messages seen in the alerts channel during the week of 2026-09-16, plus
	 * a status kept outside the message: as a numeric error code with only its
	 * reason phrase as the message, or as `status` in the error data beside a
	 * translated message. The last two rows pin the status forms: one printed
	 * the way a provider prints it, and a connection failure whose duration
	 * only looks like one.
	 */
	public function data_health_error_classification() {
		return [
			'mailchimp invalid key'         => [ "401: Your API key may be invalid, or you've attempted to access the wrong datacenter.", 'publisher' ],
			'mailchimp key disabled'        => [ '401: API key has been disabled', 'publisher' ],
			'mailchimp access disabled'     => [ '403: API Access has been disabled for this account. Please contact customer support.', 'publisher' ],
			'mailchimp unpaid'              => [ 'Payment Required', 'publisher' ],
			'account deactivated'           => [ 'User Disabled: This account has been deactivated.', 'publisher' ],
			'bare 401 from activecampaign'  => [ 'ActiveCampaign REST returned status 401 for /api/3/users/me.', 'publisher' ],
			'status only in the code'       => [ 'Forbidden', 'publisher', 403 ],
			'status only in the error data' => [ 'ActiveCampaign REST a renvoyé le statut 403.', 'publisher', 'activecampaign_http_error', [ 'status' => 403 ] ],
			'error data with a 503 status'  => [ 'ActiveCampaign REST a renvoyé le statut 503.', 'other', 'activecampaign_http_error', [ 'status' => 503 ] ],
			'mailchimp timeout'             => [ 'Request timed out after 20.001555 seconds.', 'other' ],
			'timeout with a 401-like float' => [ 'Request timed out after 401.5 seconds.', 'other' ],
			'service unavailable'           => [ 'Service Unavailable', 'other', 503 ],
			'activecampaign 503'            => [ 'ActiveCampaign REST returned status 503 for /api/3/users/me.', 'other' ],
			'too many requests'             => [ 'Too Many Requests', 'other', 429 ],
			'status opening the message'    => [ '403: Forbidden', 'publisher' ],
			'curl connect after 402 ms'     => [ "cURL error 7: Failed to connect to example.test port 443 after 402 ms: Couldn't connect to server", 'other' ],
		];
	}

	/**
	 * A non-WP_Error value classifies as other rather than throwing.
	 */
	public function test_classify_health_error_without_wp_error() {
		$method = new \ReflectionMethod( Alert_Manager::class, 'classify_health_error' );
		$method->setAccessible( true );

		$this->assertSame( 'other', $method->invoke( null, null ) );
	}
}
