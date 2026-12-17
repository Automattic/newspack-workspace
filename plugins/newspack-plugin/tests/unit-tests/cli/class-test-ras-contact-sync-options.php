<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.Commenting.FileComment.Missing
/**
 * Tests the `wp newspack esp sync` option parser (NPPD-1883).
 *
 * @package Newspack\Tests
 */

use Newspack\CLI\RAS_Contact_Sync;
use Newspack\Reader_Activation\Integrations;

require_once dirname( __DIR__, 3 ) . '/includes/cli/class-ras-contact-sync.php';
require_once dirname( __DIR__ ) . '/integrations/class-failing-sample-integration.php';
require_once dirname( __DIR__, 2 ) . '/mocks/newsletters-mocks.php';

/**
 * Pre-flight parsing of --skip-lists / --fields.
 *
 * @group Contact_Sync_Options
 */
class Test_RAS_Contact_Sync_Options extends WP_UnitTestCase {

	public static function set_up_before_class() {
		parent::set_up_before_class();
		// Content Access fields must be available for the resolver to accept them.
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
	}

	/**
	 * Invoke the private static parse_sync_options() via reflection.
	 *
	 * @param array       $assoc_args     Associative CLI args.
	 * @param string|null $integration_id Optional integration scope.
	 * @return array|\WP_Error
	 */
	private function parse( array $assoc_args, $integration_id = null ) {
		$parse_method = new \ReflectionMethod( RAS_Contact_Sync::class, 'parse_sync_options' );
		$parse_method->setAccessible( true );
		return $parse_method->invoke( null, $assoc_args, $integration_id );
	}

	/**
	 * A backfill updates only the contacts an integration already has unless
	 * the operator asks for the rest to be created.
	 */
	public function test_defaults_when_no_options_passed() {
		$options = $this->parse( [] );
		$this->assertSame(
			[
				'skip_lists'    => false,
				'fields'        => null,
				'existing_only' => true,
			],
			$options
		);
	}

	public function test_skip_lists_flag_sets_true() {
		$options = $this->parse( [ 'skip-lists' => true ] );
		$this->assertTrue( $options['skip_lists'] );
		$this->assertNull( $options['fields'] );
	}

	public function test_create_missing_flag_turns_existing_only_off() {
		$options = $this->parse( [ 'create-missing' => true ] );
		$this->assertFalse( $options['existing_only'] );
		$this->assertFalse( $options['skip_lists'] );
		$this->assertNull( $options['fields'] );
	}

	/**
	 * On Mailchimp a --skip-lists push updates the reader's existing member of
	 * the synced audience and leaves its status alone, so an update-only
	 * backfill is the one way to write fields without touching statuses.
	 */
	public function test_skip_lists_accepted_on_mailchimp_provider() {
		update_option( 'newspack_newsletters_service_provider', 'mailchimp' );

		$unscoped = $this->parse( [ 'skip-lists' => true ] );
		$scoped   = $this->parse( [ 'skip-lists' => true ], 'esp' );

		delete_option( 'newspack_newsletters_service_provider' );

		foreach ( [ $unscoped, $scoped ] as $options ) {
			$this->assertIsArray( $options );
			$this->assertTrue( $options['skip_lists'] );
			$this->assertTrue( $options['existing_only'] );
		}
	}

	/**
	 * A Mailchimp --skip-lists push never creates a member, so adding
	 * --create-missing would create no one and count every missing reader as
	 * an error. The pre-flight refuses the pair.
	 */
	public function test_skip_lists_with_create_missing_errors_on_mailchimp_provider() {
		update_option( 'newspack_newsletters_service_provider', 'mailchimp' );

		$unscoped = $this->parse(
			[
				'skip-lists'     => true,
				'create-missing' => true,
			]
		);
		$scoped   = $this->parse(
			[
				'skip-lists'     => true,
				'create-missing' => true,
			],
			'esp'
		);

		delete_option( 'newspack_newsletters_service_provider' );

		foreach ( [ $unscoped, $scoped ] as $result ) {
			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'newspack_esp_sync_skip_lists_create_missing_mailchimp', $result->get_error_code() );
		}
	}

	/**
	 * Other providers accept a list-less upsert, so they can create contacts
	 * without adding them to a list.
	 */
	public function test_skip_lists_with_create_missing_allowed_on_non_mailchimp_provider() {
		update_option( 'newspack_newsletters_service_provider', 'active_campaign' );

		$options = $this->parse(
			[
				'skip-lists'     => true,
				'create-missing' => true,
			]
		);

		delete_option( 'newspack_newsletters_service_provider' );

		$this->assertIsArray( $options );
		$this->assertTrue( $options['skip_lists'] );
		$this->assertFalse( $options['existing_only'] );
	}

	/**
	 * The Mailchimp guard concerns the ESP integration only. Once --integration
	 * scopes the run to a non-ESP integration, the site's ESP takes no part in
	 * it and must not block the run (NPPD-2076 review).
	 */
	public function test_skip_lists_guard_skipped_when_scoped_to_non_esp_integration() {
		Integrations::register( new Failing_Sample_Integration( 'skip_lists_mock', 'Skip Lists Mock' ) );
		Integrations::enable( 'skip_lists_mock' );
		update_option( 'newspack_newsletters_service_provider', 'mailchimp' );
		$assoc_args = [
			'skip-lists'     => true,
			'create-missing' => true,
		];

		$scoped   = $this->parse( $assoc_args, 'skip_lists_mock' );
		$unscoped = $this->parse( $assoc_args );

		delete_option( 'newspack_newsletters_service_provider' );
		Integrations::disable( 'skip_lists_mock' );

		$this->assertIsArray( $scoped, 'A run scoped away from the ESP is unaffected by the ESP guard.' );
		$this->assertTrue( $scoped['skip_lists'] );
		$this->assertInstanceOf( \WP_Error::class, $unscoped, 'An unscoped run still includes the ESP, so the guard applies.' );
		$this->assertSame( 'newspack_esp_sync_skip_lists_create_missing_mailchimp', $unscoped->get_error_code() );
	}

	/**
	 * Regression: the parser must thread the RESOLVED labels into
	 * `$options['fields']`. A prior version resolved and validated the tokens but
	 * left `fields` null, so no compute/push scoping actually happened.
	 */
	public function test_fields_are_threaded_as_resolved_labels() {
		$options = $this->parse( [ 'fields' => 'content access,Content_Access_Source' ] );
		$this->assertIsArray( $options );
		$this->assertSame(
			[ 'Content Access', 'Content Access Source' ],
			$options['fields'],
			'--fields tokens must be resolved to canonical labels and stored in options[fields].'
		);
	}

	public function test_unknown_field_returns_wp_error() {
		$result = $this->parse( [ 'fields' => 'Definitely Not A Field' ] );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'newspack_esp_sync_unknown_field', $result->get_error_code() );
	}

	/**
	 * A requested field that resolves fine but is NOT enabled as an outgoing field
	 * on an active, configured integration must hard-fail the pre-flight (rather
	 * than let the run silently push empty metadata to that integration).
	 */
	public function test_field_not_enabled_on_integration_returns_wp_error() {
		Failing_Sample_Integration::reset();
		$integration = new Failing_Sample_Integration( 'preflight_mock', 'Preflight Mock' );
		Integrations::register( $integration );
		Integrations::enable( 'preflight_mock' );
		// Enable only "Account" — "Content Access" is intentionally omitted.
		$integration->update_enabled_outgoing_fields( [ 'Account' ] );

		$result = $this->parse( [ 'fields' => 'Content Access' ] );

		Integrations::disable( 'preflight_mock' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'newspack_esp_sync_fields_not_enabled', $result->get_error_code() );
	}

	/**
	 * With --integration, the --fields pre-flight must validate against the
	 * target integration only — another active integration missing the field
	 * must not fail the run (NPPD-2076).
	 */
	public function test_fields_validation_scopes_to_target_integration() {
		Failing_Sample_Integration::reset();
		$with_field = new Failing_Sample_Integration( 'scoped_ok', 'Scoped OK' );
		$without    = new Failing_Sample_Integration( 'scoped_missing', 'Scoped Missing' );
		Integrations::register( $with_field );
		Integrations::register( $without );
		Integrations::enable( 'scoped_ok' );
		Integrations::enable( 'scoped_missing' );
		$with_field->update_enabled_outgoing_fields( [ 'Content Access' ] );
		$without->update_enabled_outgoing_fields( [ 'Account' ] );

		$unscoped = $this->parse( [ 'fields' => 'Content Access' ] );
		$scoped   = $this->parse( [ 'fields' => 'Content Access' ], 'scoped_ok' );

		Integrations::disable( 'scoped_ok' );
		Integrations::disable( 'scoped_missing' );

		$this->assertInstanceOf( \WP_Error::class, $unscoped, 'Unscoped: scoped_missing lacks the field, so pre-flight fails.' );
		$this->assertIsArray( $scoped, 'Scoped to scoped_ok: pre-flight passes.' );
		$this->assertSame( [ 'Content Access' ], $scoped['fields'] );
	}

	/**
	 * The same missing-field setup must NOT fail the pre-flight when the
	 * integration's outbound sync is paused: the run skips push-disabled
	 * integrations entirely, so their field selection can't be a reason to block
	 * a backfill of the others.
	 */
	public function test_field_not_enabled_on_push_disabled_integration_is_ignored() {
		Failing_Sample_Integration::reset();
		$integration = new Failing_Sample_Integration( 'preflight_paused', 'Preflight Paused' );
		Integrations::register( $integration );
		Integrations::enable( 'preflight_paused' );
		$integration->update_enabled_outgoing_fields( [ 'Account' ] );
		$integration->update_settings_field_value( 'outgoing_sync_enabled', false );

		$options = $this->parse( [ 'fields' => 'Content Access' ] );

		Integrations::disable( 'preflight_paused' );

		$this->assertIsArray( $options, 'A paused integration must not block the pre-flight.' );
		$this->assertSame( [ 'Content Access' ], $options['fields'] );
	}

	/**
	 * Same for an integration that declares no push capability at all — it never
	 * receives contact data, so it has no say in the backfill's field pre-flight.
	 */
	public function test_field_not_enabled_on_push_incapable_integration_is_ignored() {
		Failing_Sample_Integration::reset();
		$integration = new class( 'preflight_incapable', 'Preflight Incapable' ) extends Failing_Sample_Integration {
			/**
			 * Declare no push capability.
			 *
			 * @return bool
			 */
			public function supports_push(): bool {
				return false;
			}
		};
		Integrations::register( $integration );
		Integrations::enable( 'preflight_incapable' );
		$integration->update_enabled_outgoing_fields( [ 'Account' ] );

		$options = $this->parse( [ 'fields' => 'Content Access' ] );

		Integrations::disable( 'preflight_incapable' );

		$this->assertIsArray( $options, 'A push-incapable integration must not block the pre-flight.' );
		$this->assertSame( [ 'Content Access' ], $options['fields'] );
	}

	/**
	 * An update-only run cannot do its job at an integration that cannot check
	 * for an existing contact, so the run refuses to start rather than tallying
	 * every reader there as an error.
	 */
	public function test_update_only_preflight_rejects_a_push_integration_without_a_lookup() {
		require_once dirname( __DIR__ ) . '/integrations/class-lookupless-sample-integration.php';
		Integrations::register( new Lookupless_Sample_Integration( 'preflight_lookupless', 'Preflight Lookupless' ) );
		Integrations::enable( 'preflight_lookupless' );

		$options = $this->parse( [] );

		Integrations::disable( 'preflight_lookupless' );
		$this->assertInstanceOf( \WP_Error::class, $options );
		$this->assertSame( 'newspack_esp_sync_existing_only_unsupported', $options->get_error_code() );
		$this->assertStringContainsString( 'preflight_lookupless', $options->get_error_message() );
		$this->assertStringContainsString( '--create-missing', $options->get_error_message(), 'The refusal names the flag that lets the run proceed.' );
	}

	/**
	 * Creating contacts is what an integration without a lookup does anyway,
	 * so a run that asks for it has nothing to refuse.
	 */
	public function test_create_missing_lets_a_run_include_an_integration_without_a_lookup() {
		require_once dirname( __DIR__ ) . '/integrations/class-lookupless-sample-integration.php';
		Integrations::register( new Lookupless_Sample_Integration( 'preflight_lookupless', 'Preflight Lookupless' ) );
		Integrations::enable( 'preflight_lookupless' );

		$options = $this->parse( [ 'create-missing' => true ] );

		Integrations::disable( 'preflight_lookupless' );
		$this->assertIsArray( $options );
		$this->assertFalse( $options['existing_only'] );
	}

	public function test_update_only_preflight_ignores_an_integration_outside_the_scope() {
		require_once dirname( __DIR__ ) . '/integrations/class-lookupless-sample-integration.php';
		Integrations::register( new Lookupless_Sample_Integration( 'preflight_lookupless', 'Preflight Lookupless' ) );
		Integrations::enable( 'preflight_lookupless' );

		$options = $this->parse( [], 'esp' );

		Integrations::disable( 'preflight_lookupless' );
		$this->assertIsArray( $options, 'A run scoped to a capable integration is not blocked by an incapable one.' );
		$this->assertTrue( $options['existing_only'] );
	}

	public function test_update_only_preflight_ignores_a_push_disabled_integration() {
		require_once dirname( __DIR__ ) . '/integrations/class-lookupless-sample-integration.php';
		$integration = new Lookupless_Sample_Integration( 'preflight_lookupless_paused', 'Preflight Lookupless Paused' );
		Integrations::register( $integration );
		Integrations::enable( 'preflight_lookupless_paused' );
		$integration->update_settings_field_value( 'outgoing_sync_enabled', false );

		$options = $this->parse( [] );

		Integrations::disable( 'preflight_lookupless_paused' );
		$this->assertIsArray( $options, 'A paused integration takes no part in the run and must not block the pre-flight.' );
	}

	/**
	 * Invoke the private static build_sync_config() via reflection.
	 *
	 * @param array $assoc_args Associative CLI args.
	 * @return array
	 */
	private function build_config( array $assoc_args ) {
		$method = new \ReflectionMethod( RAS_Contact_Sync::class, 'build_sync_config' );
		$method->setAccessible( true );
		return $method->invoke( null, $assoc_args );
	}

	/**
	 * WP_User_Query treats a non-positive `number` as "no LIMIT", which would
	 * turn every batch into the entire reader set and make the paging loops
	 * non-terminating — so invalid input is floored, never passed through
	 * (NPPD-2076 review).
	 */
	public function test_batch_size_floors_non_positive_input_to_one() {
		$this->assertSame( 1, $this->build_config( [ 'batch-size' => '-5' ] )['batch_size'], 'A negative batch size is floored to 1.' );
		$this->assertSame( 1, $this->build_config( [ 'batch-size' => 'abc' ] )['batch_size'], 'A non-numeric batch size (intval → 0) is floored to 1.' );
	}

	public function test_batch_size_default_and_valid_values_are_unchanged() {
		$this->assertSame( 10, $this->build_config( [] )['batch_size'], 'Absent flag keeps the default.' );
		$this->assertSame( 10, $this->build_config( [ 'batch-size' => '0' ] )['batch_size'], 'A literal 0 is empty-string-falsy and keeps the default.' );
		$this->assertSame( 250, $this->build_config( [ 'batch-size' => '250' ] )['batch_size'] );
	}

	/**
	 * A negative offset builds an invalid LIMIT clause: the query returns
	 * nothing and the run reads as a clean "Synced 0 contacts" success over a
	 * window that was never covered (NPPD-2076 review).
	 */
	public function test_offset_floors_negative_input_to_zero() {
		$this->assertSame( 0, $this->build_config( [ 'offset' => '-3' ] )['offset'], 'A negative offset is floored to 0.' );
		$this->assertSame( 7, $this->build_config( [ 'offset' => '7' ] )['offset'] );
	}

	/**
	 * A negative max-batches is truthy against the batch counter, so it would
	 * silently stop the run after the first batch — flooring it to 0 keeps it
	 * meaning "no cap" (NPPD-2076 review).
	 */
	public function test_max_batches_floors_negative_input_to_zero() {
		$this->assertSame( 0, $this->build_config( [ 'max-batches' => '-2' ] )['max_batches'], 'A negative max-batches is floored to 0 (no cap).' );
		$this->assertSame( 0, $this->build_config( [] )['max_batches'], 'Absent flag keeps the no-cap default.' );
		$this->assertSame( 3, $this->build_config( [ 'max-batches' => '3' ] )['max_batches'] );
	}
}
