<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.Commenting.FileComment.Missing
/**
 * Tests the sync options the backfill CLI passes (NPPD-1883, NPPD-2258).
 *
 * Covers three options:
 *   skip_lists    : update the existing member of the configured audience only.
 *   fields        : compute + push only the requested metadata fields.
 *   existing_only : update only the contacts an integration already has.
 *
 * @package Newspack\Tests
 */

use Newspack\Content_Gate;
use Newspack\Data_Events;
use Newspack\Reader_Activation;
use Newspack\Reader_Activation\Contact_Sync;
use Newspack\Reader_Activation\Integration;
use Newspack\Reader_Activation\Integrations;
use Newspack\Reader_Activation\Sync\Metadata;
use Newspack\Reader_Activation\Sync\Contact_Metadata\Content_Gate as Content_Gate_Metadata;

require_once __DIR__ . '/../../mocks/newsletters-mocks.php';
require_once __DIR__ . '/../integrations/class-failing-sample-integration.php';

/**
 * Field-scoped / list-less sync options.
 *
 * @group Contact_Sync_Options
 */
class Test_Contact_Sync_Options extends WP_UnitTestCase {

	/**
	 * Verified reader user ID.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * The three Content Access field labels this backfill targets.
	 *
	 * @var string[]
	 */
	private $content_access_labels = [ 'Content Access', 'Content Access Source', 'Content Access Group' ];

	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__, 2 ) . '/mocks/wc-mocks.php';
		// Feature flag + sync-allowed constants. Defines leak process-wide, but
		// these only *enable* behavior so they can't neutralize other tests.
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
		if ( ! defined( 'NEWSPACK_ALLOW_READER_SYNC' ) ) {
			define( 'NEWSPACK_ALLOW_READER_SYNC', true );
		}
		if ( ! defined( 'NEWSPACK_FORCE_ALLOW_ESP_SYNC' ) ) {
			define( 'NEWSPACK_FORCE_ALLOW_ESP_SYNC', true );
		}
	}

	public function set_up() {
		parent::set_up();
		Content_Gate_Metadata::reset_cache();
		Newspack_Newsletters_Contacts::reset_calls();
		Newspack_Newsletters_Subscription::reset_calls();

		$this->user_id = $this->factory->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => 'reader@example.com',
			]
		);
		Reader_Activation::set_reader_verified( $this->user_id );

		// Configure a Mailchimp master list so ESP::push_contact_data() can sync.
		update_option( 'newspack_newsletters_service_provider', 'mailchimp' );
		$esp = Integrations::get_integration( 'esp' );
		$esp->update_settings_field_value( 'mailchimp_audience_id', '123' );
	}

	public function tear_down() {
		Metadata::flush_fields_cache();
		Content_Gate_Metadata::reset_cache();
		Failing_Sample_Integration::reset();
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( Contact_Sync::RETRY_HOOK );
		}
		parent::tear_down();
	}

	/**
	 * Create a published gate with active custom access rules.
	 *
	 * @param array  $access_rules Access rules array.
	 * @param string $title        Optional gate title.
	 * @return int Gate post ID.
	 */
	private function create_custom_access_gate( $access_rules, $title = 'Options Gate' ) {
		$gate_id = $this->factory->post->create(
			[
				'post_type'   => Content_Gate::GATE_CPT,
				'post_status' => 'publish',
				'post_title'  => $title,
			]
		);
		update_post_meta(
			$gate_id,
			'custom_access',
			[
				'active'       => true,
				'access_rules' => $access_rules,
			]
		);
		return $gate_id;
	}

	/**
	 * An email-domain rule the seeded reader (reader@example.com) passes.
	 *
	 * @return array
	 */
	private function passing_email_domain_rules() {
		return [
			[
				[
					'slug'  => 'email_domain',
					'value' => 'example.com',
				],
			],
		];
	}

	/**
	 * Invoke a private static method of Contact_Sync via reflection.
	 *
	 * @param string $method Method name.
	 * @param array  $args   Positional arguments.
	 * @return mixed
	 */
	private function invoke_contact_sync( $method, array $args ) {
		$reflection_method = new \ReflectionMethod( Contact_Sync::class, $method );
		$reflection_method->setAccessible( true );
		return $reflection_method->invoke( null, ...$args );
	}

	public function test_resolve_field_labels_accepts_raw_keys_and_labels() {
		$resolved = Metadata::resolve_field_labels( [ 'Content_Access', 'Content Access Source' ] );
		$this->assertSame(
			[ 'Content Access', 'Content Access Source' ],
			$resolved,
			'Raw keys and labels must both canonicalize to the display label.'
		);
	}

	public function test_resolve_field_labels_is_case_insensitive() {
		$resolved = Metadata::resolve_field_labels( [ 'content access', 'CONTENT ACCESS GROUP' ] );
		$this->assertSame( [ 'Content Access', 'Content Access Group' ], $resolved );
	}

	/**
	 * The two schemas no longer distinguish any raw key by case alone while
	 * assigning it a different label — the four v2 fields that once did
	 * (Payment_Page, Total_Paid, Last_Payment_Amount, Last_Payment_Date) were
	 * given their own distinct raw keys. The remaining case-only pairs are
	 * the value-equivalent ones (e.g. `account` / `Account`), which share a
	 * label, so exact-case vs case-insensitive resolution can't diverge for
	 * them. This exercises the exact-case-first lookup that guards against a
	 * future field reintroducing the collision, using each renamed field's
	 * legacy and current-schema raw keys.
	 */
	public function test_resolve_field_labels_prefers_exact_case_raw_keys() {
		$this->assertSame( [ 'Payment Page' ], Metadata::resolve_field_labels( [ 'payment_page' ] ) );
		$this->assertSame( [ 'Last Payment Page' ], Metadata::resolve_field_labels( [ 'Last_Payment_Page' ] ) );

		$this->assertSame( [ 'Last Payment Amount' ], Metadata::resolve_field_labels( [ 'last_payment_amount' ] ) );
		$this->assertSame( [ 'Last Subscription Payment Amount' ], Metadata::resolve_field_labels( [ 'Last_Subscription_Payment_Amount' ] ) );

		$this->assertSame( [ 'Last Payment Date' ], Metadata::resolve_field_labels( [ 'last_payment_date' ] ) );
		$this->assertSame( [ 'Last Subscription Payment Date' ], Metadata::resolve_field_labels( [ 'Last_Subscription_Payment_Date' ] ) );

		$this->assertSame( [ 'Total Paid' ], Metadata::resolve_field_labels( [ 'total_paid' ] ) );
		$this->assertSame( [ 'Lifetime Total Paid' ], Metadata::resolve_field_labels( [ 'Lifetime_Total_Paid' ] ) );
	}

	public function test_resolve_field_labels_dedupes_synonymous_tokens() {
		// registration_page and current_page_url both map to 'Registration Page'.
		$resolved = Metadata::resolve_field_labels( [ 'registration_page', 'current_page_url' ] );
		$this->assertSame( [ 'Registration Page' ], $resolved, 'Synonymous raw keys must collapse to one label.' );
	}

	public function test_resolve_field_labels_errors_on_unknown_token() {
		$result = Metadata::resolve_field_labels( [ 'Not A Real Field' ] );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'newspack_esp_sync_unknown_field', $result->get_error_code() );
	}

	public function test_resolve_field_labels_errors_distinctly_on_unavailable_token() {
		// Force a "known but unavailable" field deterministically. Dropping "Account"
		// from the AVAILABLE set only (get_all_fields( true )) via the metadata-keys
		// filter leaves it present in get_all_fields( false ) but absent from ( true ),
		// the exact shape a feature-flag/plugin-gated field takes. In CI every real
		// field is available, so relying on one would leave this branch untested.
		//
		// Both raw keys have to go: the map is merged across schema versions, and
		// the legacy `account` and the new `Account` carry the same label, so
		// leaving either behind keeps the label resolvable.
		$drop_from_available = function ( $keys, $only_available ) {
			if ( $only_available ) {
				unset( $keys['account'], $keys['Account'] );
			}
			return $keys;
		};
		add_filter( 'newspack_ras_metadata_keys', $drop_from_available, 10, 2 );

		$result = Metadata::resolve_field_labels( [ 'Account' ] );

		remove_filter( 'newspack_ras_metadata_keys', $drop_from_available, 10 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame(
			'newspack_esp_sync_unavailable_field',
			$result->get_error_code(),
			'A known-but-unavailable field must return a distinct error code from an unknown one.'
		);
	}

	public function test_compute_legacy_only_returns_requested_content_access_fields() {
		$this->create_custom_access_gate( $this->passing_email_domain_rules() );

		$contact = Metadata::get_contact_with_metadata( $this->user_id, $this->content_access_labels );

		// Computation always yields raw keys; prefixing is prepare_contact()'s job.
		$this->assertArrayHasKey( 'Content_Access', $contact['metadata'] );
		$this->assertArrayNotHasKey(
			'account',
			$contact['metadata'],
			'Legacy_Basic must be skipped when only Content Access fields are requested.'
		);
	}

	public function test_compute_legacy_total_paid_still_runs_legacy_basic() {
		$this->create_custom_access_gate( $this->passing_email_domain_rules() );

		// 'Total Paid' is a payment-field label valued by Legacy_Basic (not Legacy_Payment),
		// so the special case must run Legacy_Basic and skip Content_Gate.
		$contact = Metadata::get_contact_with_metadata( $this->user_id, [ 'Total Paid' ] );

		$this->assertArrayHasKey(
			'account',
			$contact['metadata'],
			'Requesting a payment field must still run Legacy_Basic (which computes all legacy fields).'
		);
		$this->assertArrayNotHasKey(
			'Content_Access',
			$contact['metadata'],
			'Content_Gate must be skipped when only a payment field is requested.'
		);
	}

	/**
	 * Field scoping resolves requested labels against the merged field map,
	 * so only the classes that own them run — whichever schema those classes
	 * belong to. Every other class is skipped, legacy and new alike.
	 */
	public function test_compute_returns_requested_content_access_fields_only() {
		Content_Gate_Metadata::reset_cache();
		$this->create_custom_access_gate( $this->passing_email_domain_rules() );

		$contact = Metadata::get_contact_with_metadata( $this->user_id, $this->content_access_labels );

		$this->assertArrayHasKey( 'Content_Access', $contact['metadata'], 'Computation returns raw (unprefixed) keys.' );
		$this->assertArrayNotHasKey( 'Registration_Date', $contact['metadata'], 'Non-requested new-schema classes must be skipped.' );
		$this->assertArrayNotHasKey( 'account', $contact['metadata'], 'Non-requested legacy classes must be skipped.' );
	}

	/**
	 * Field scoping keeps the sync-control keys. Without `status_if_new`,
	 * Mailchimp's upsert sends `status: subscribed`, so a field-scoped run
	 * subscribed every existing transactional member it updated.
	 */
	public function test_prepare_contact_for_integration_keeps_requested_fields_and_sync_control_keys() {
		$esp     = Integrations::get_integration( 'esp' );
		$options = [
			'skip_lists' => false,
			'fields'     => $this->content_access_labels,
		];

		// Legacy-shaped contact: metadata already prefixed, with an extra basic field and a name.
		$contact = [
			'email'    => 'reader@example.com',
			'name'     => 'Real Name',
			'metadata' => [
				'NP_Content Access'        => 'Yes',
				'NP_Content Access Source' => 'domain',
				'NP_Account'               => '42',
				'status_if_new'            => 'transactional',
			],
		];

		$prepared = $this->invoke_contact_sync( 'prepare_contact_for_integration', [ $esp, $contact, $options ] );

		$this->assertSame( 'reader@example.com', $prepared['email'], 'Email must be preserved.' );
		$this->assertArrayNotHasKey( 'name', $prepared, 'Name must be stripped when field-scoping.' );
		$this->assertSame(
			[ 'NP_Content Access', 'NP_Content Access Source', 'status_if_new' ],
			array_keys( $prepared['metadata'] ),
			'Requested fields and the sync-control keys survive; NP_Account is dropped.'
		);
		$this->assertSame( 'transactional', $prepared['metadata']['status_if_new'] );
	}

	public function test_prepare_contact_for_integration_matches_utm_prefix_labels() {
		$esp     = Integrations::get_integration( 'esp' );
		$options = [
			'skip_lists' => false,
			'fields'     => [ 'Signup UTM: ' ],
		];

		$contact = [
			'email'    => 'reader@example.com',
			'metadata' => [
				'NP_Signup UTM: source' => 'newsletter',
				'NP_Account'            => '42',
			],
		];

		$prepared = $this->invoke_contact_sync( 'prepare_contact_for_integration', [ $esp, $contact, $options ] );

		$this->assertSame(
			[ 'NP_Signup UTM: source' ],
			array_keys( $prepared['metadata'] ),
			'A label ending in ": " must match its suffixed UTM keys.'
		);
	}

	/**
	 * Mailchimp keeps every contact in an audience, so a push that must not
	 * touch lists can only update the reader's existing member of the
	 * configured audience, leaving its subscription status as it is.
	 */
	public function test_skip_lists_updates_the_existing_member_without_changing_its_status() {
		Newspack_Newsletters_Subscription::$contact_data = [
			'reader@example.com' => [ 'lists' => [ '123' => [ 'status' => 'unsubscribed' ] ] ],
		];
		$esp     = Integrations::get_integration( 'esp' );
		$contact = [
			'email'    => 'reader@example.com',
			'metadata' => [
				'NP_Content Access' => 'Yes',
				'status'            => 'subscribed',
				'status_if_new'     => 'subscribed',
			],
		];

		$result = $esp->push_contact_data( $contact, 'ctx', [ 'email' => 'reader@example.com' ], [ 'skip_lists' => true ] );

		$this->assertTrue( $result );
		$this->assertCount( 1, Newspack_Newsletters_Contacts::$upsert_calls );
		$call = Newspack_Newsletters_Contacts::$upsert_calls[0];
		$this->assertSame( '123', $call['master_list_id'], 'The fields go to the configured audience.' );
		$this->assertSame( 'Yes', $call['contact']['metadata']['NP_Content Access'] );
		$this->assertArrayNotHasKey( 'status', $call['contact']['metadata'], 'A status would overwrite the member\'s own.' );
		$this->assertSame( 'transactional', $call['contact']['metadata']['status_if_new'], 'A member that appears after the check is created unable to receive campaigns.' );
		$this->assertNull( $call['existing_contact'], 'Existing contact data makes the upsert send an unsubscribed member back as pending, which mails a confirmation.' );
	}

	/**
	 * A reader with no live member of the configured audience has nothing to
	 * update, and an upsert would create one.
	 */
	public function test_skip_lists_creates_no_member() {
		// No staged contact data: the subscription mock reports the contact as not found.
		$result = Integrations::get_integration( 'esp' )->push_contact_data(
			[
				'email'    => 'reader@example.com',
				'metadata' => [ 'NP_Content Access' => 'Yes' ],
			],
			'ctx',
			null,
			[ 'skip_lists' => true ]
		);

		$this->assertWPError( $result );
		$this->assertSame( Integration::CONTACT_NOT_FOUND_ERROR_CODE, $result->get_error_code() );
		$this->assertEmpty( Newspack_Newsletters_Contacts::$upsert_calls );
	}

	/**
	 * A lookup that failed says nothing about the member, so nothing is
	 * pushed and the caller sees the failure.
	 */
	public function test_skip_lists_passes_a_failed_lookup_through() {
		Newspack_Newsletters_Subscription::$contact_data = [
			'reader@example.com' => new WP_Error( 'newspack_newsletters_mailchimp_search_members', 'Error reaching to search-members endpoint' ),
		];

		$result = Integrations::get_integration( 'esp' )->push_contact_data(
			[
				'email'    => 'reader@example.com',
				'metadata' => [ 'NP_Content Access' => 'Yes' ],
			],
			'ctx',
			null,
			[ 'skip_lists' => true ]
		);

		$this->assertWPError( $result );
		$this->assertSame( 'newspack_newsletters_mailchimp_search_members', $result->get_error_code() );
		$this->assertEmpty( Newspack_Newsletters_Contacts::$upsert_calls );
	}

	public function test_without_skip_lists_passes_configured_master_list() {
		$esp     = Integrations::get_integration( 'esp' );
		$contact = [
			'email'    => 'reader@example.com',
			'metadata' => [ 'NP_Content Access' => 'Yes' ],
		];

		$esp->push_contact_data( $contact, 'ctx', null, [] );

		$this->assertSame(
			'123',
			Newspack_Newsletters_Contacts::$upsert_calls[0]['master_list_id'],
			'Without --skip-lists the configured master list id must be used.'
		);
	}

	public function test_custom_options_suppress_retry_scheduling() {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'ActionScheduler not available.' );
		}
		Failing_Sample_Integration::reset();
		Failing_Sample_Integration::$should_fail = true;
		$integration = new Failing_Sample_Integration( 'failing_opts', 'Failing Opts' );
		Integrations::register( $integration );
		Integrations::enable( 'failing_opts' );

		as_unschedule_all_actions( Contact_Sync::RETRY_HOOK );

		$contact = [
			'email'    => 'reader@example.com',
			'metadata' => [ 'NP_Content Access' => 'Yes' ],
		];
		$this->invoke_contact_sync(
			'push_to_integrations',
			[
				$contact,
				'ctx',
				null,
				[
					'skip_lists' => true,
					'fields'     => $this->content_access_labels,
				],
			]
		);

		$pending = as_get_scheduled_actions(
			[
				'hook'   => Contact_Sync::RETRY_HOOK,
				'group'  => Integrations::get_action_group( 'failing_opts' ),
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			],
			'ARRAY_A'
		);
		$this->assertEmpty( $pending, 'Custom-option syncs must not schedule auto-retries.' );
	}

	public function test_default_options_still_schedule_retry() {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'ActionScheduler not available.' );
		}
		Failing_Sample_Integration::reset();
		Failing_Sample_Integration::$should_fail = true;
		$integration = new Failing_Sample_Integration( 'failing_default', 'Failing Default' );
		Integrations::register( $integration );
		Integrations::enable( 'failing_default' );

		as_unschedule_all_actions( Contact_Sync::RETRY_HOOK );

		$contact = [
			'email'    => 'reader@example.com',
			'metadata' => [ 'NP_Content Access' => 'Yes' ],
		];
		$this->invoke_contact_sync( 'push_to_integrations', [ $contact, 'ctx', null, [] ] );

		$pending = as_get_scheduled_actions(
			[
				'hook'   => Contact_Sync::RETRY_HOOK,
				'group'  => Integrations::get_action_group( 'failing_default' ),
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			],
			'ARRAY_A'
		);
		$this->assertNotEmpty( $pending, 'Default syncs must preserve the existing auto-retry behavior.' );
	}

	public function test_dry_run_with_options_makes_no_upsert() {
		$this->create_custom_access_gate( $this->passing_email_domain_rules() );

		$result = Contact_Sync::sync_contact(
			$this->user_id,
			'ctx',
			true, // dry run.
			[
				'skip_lists' => true,
				'fields'     => $this->content_access_labels,
			]
		);

		$this->assertTrue( $result, 'Dry-run returns true.' );
		$this->assertEmpty( Newspack_Newsletters_Contacts::$upsert_calls, 'Dry-run must not push to the ESP.' );
	}

	public function test_backfill_shape_is_email_plus_three_content_access_fields() {
		$this->create_custom_access_gate( $this->passing_email_domain_rules() );
		Newspack_Newsletters_Subscription::$contact_data = [
			'reader@example.com' => [ 'lists' => [ '123' => [ 'status' => 'subscribed' ] ] ],
		];
		$esp     = Integrations::get_integration( 'esp' );
		$options = [
			'skip_lists' => true,
			'fields'     => $this->content_access_labels,
		];

		$contact  = Metadata::get_contact_with_metadata( $this->user_id, $options['fields'] );
		$prepared = $this->invoke_contact_sync( 'prepare_contact_for_integration', [ $esp, $contact, $options ] );
		$esp->push_contact_data( $prepared, 'Content Access backfill (NPPD-1883)', null, $options );

		$this->assertCount( 1, Newspack_Newsletters_Contacts::$upsert_calls );
		$call = Newspack_Newsletters_Contacts::$upsert_calls[0];

		$this->assertSame( '123', $call['master_list_id'], 'Mailchimp has no list-less push: the existing member of the configured audience is updated.' );
		$this->assertSame( 'reader@example.com', $call['contact']['email'] );
		$this->assertArrayNotHasKey( 'name', $call['contact'], 'Reader name must not be rewritten.' );
		$this->assertEqualsCanonicalizing(
			[ 'NP_Content Access', 'NP_Content Access Source', 'NP_Content Access Group' ],
			array_keys( array_diff_key( $call['contact']['metadata'], array_flip( Metadata::SYNC_CONTROL_KEYS ) ) ),
			'Only the three prefixed Content Access fields are pushed.'
		);
	}

	/**
	 * Push the seeded reader through push_to_integrations() as an update-only push.
	 *
	 * @param array $extra_options Options merged over `existing_only => true`.
	 * @return true|\WP_Error
	 */
	private function push_existing_only( array $extra_options = [] ) {
		$contact = [
			'email'    => 'reader@example.com',
			'metadata' => [ 'NP_Content Access' => 'Yes' ],
		];
		return $this->invoke_contact_sync(
			'push_to_integrations',
			[ $contact, 'ctx', null, array_merge( [ 'existing_only' => true ], $extra_options ) ]
		);
	}

	/**
	 * A provider payload for a current member of the configured audience,
	 * which is what the ESP counts as an existing contact.
	 *
	 * @return array
	 */
	private function audience_member() {
		return [ 'lists' => [ '123' => [ 'status' => 'subscribed' ] ] ];
	}

	/**
	 * Count `newspack_sync_contact_failed` firings during a callback.
	 *
	 * @param callable $callback The work to observe.
	 * @return array The callback's result, then the number of firings.
	 */
	private function count_failed_syncs( callable $callback ) {
		$failed   = 0;
		$listener = function () use ( &$failed ) {
			$failed++;
		};
		add_action( 'newspack_sync_contact_failed', $listener );
		$result = $callback();
		remove_action( 'newspack_sync_contact_failed', $listener );
		return [ $result, $failed ];
	}

	/**
	 * The point of an update-only push: a reader the ESP does not have is left
	 * alone, and the outcome is a skip — not a failure the alerting would count.
	 */
	public function test_existing_only_skips_a_reader_the_esp_does_not_have() {
		// No staged contact data: the subscription mock reports the contact as not found.
		list( $result, $failed ) = $this->count_failed_syncs( fn() => $this->push_existing_only() );

		$this->assertEmpty( Newspack_Newsletters_Contacts::$upsert_calls, 'An update-only push must not upsert a contact the ESP does not have.' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( Integration::CONTACT_NOT_FOUND_ERROR_CODE, $result->get_error_code(), 'A skipped reader reports the canonical not-found code so the CLI tallies it as skipped.' );
		$this->assertSame( 0, $failed, 'A deliberate skip is not a sync failure.' );
	}

	/**
	 * The data-event queue keeps only the contact and pushes it later as a
	 * plain upsert, so an update-only sync made inside an event must not be
	 * queued, or the shutdown push would create the contact.
	 */
	public function test_existing_only_inside_a_data_event_is_not_queued() {
		$current_event = new \ReflectionProperty( Data_Events::class, 'current_event' );
		$current_event->setAccessible( true );
		$queued_syncs = new \ReflectionProperty( Contact_Sync::class, 'queued_syncs' );
		$queued_syncs->setAccessible( true );
		$contact = [
			'email'    => 'reader@example.com',
			'metadata' => [ 'NP_Content Access' => 'Yes' ],
		];

		$current_event->setValue( null, 'reader_logged_in' );
		try {
			$result = Contact_Sync::sync( $contact, 'ctx', null, [ 'existing_only' => true ] );
			$queued = $queued_syncs->getValue();
		} finally {
			$current_event->setValue( null, null );
			$queued_syncs->setValue( null, [] );
		}

		$this->assertInstanceOf( \WP_Error::class, $result, 'The update-only check ran now, inside the event.' );
		$this->assertSame( Integration::CONTACT_NOT_FOUND_ERROR_CODE, $result->get_error_code() );
		$this->assertArrayNotHasKey( 'reader@example.com', $queued, 'Nothing is left for the shutdown push to create.' );
	}

	public function test_existing_only_updates_a_reader_the_esp_has() {
		Newspack_Newsletters_Subscription::$contact_data['reader@example.com'] = $this->audience_member();

		$result = $this->push_existing_only();

		$this->assertTrue( $result );
		$this->assertCount( 1, Newspack_Newsletters_Contacts::$upsert_calls, 'An existing contact is updated as usual.' );
	}

	/**
	 * A read the ESP could not complete is not "no contact": the push is
	 * withheld (the conservative side), but the reader is a failure the
	 * operator can see and re-run — and never a retry, since the retry path
	 * rebuilds the full contact and would create it.
	 */
	public function test_existing_only_read_failure_is_a_failed_push_without_retry() {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'ActionScheduler not available.' );
		}
		as_unschedule_all_actions( Contact_Sync::RETRY_HOOK );
		Newspack_Newsletters_Subscription::$contact_data['reader@example.com'] = new \WP_Error( 'newspack_newsletters_mailchimp_search_members', 'Error reaching to search-members endpoint' );

		list( $result, $failed ) = $this->count_failed_syncs( fn() => $this->push_existing_only() );

		$this->assertEmpty( Newspack_Newsletters_Contacts::$upsert_calls, 'A contact whose existence could not be confirmed is not pushed.' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'newspack_esp_sync_failed', $result->get_error_code(), 'A failed read is a failed push, not a skip.' );
		$this->assertSame( 1, $failed, 'A failed read reaches the failure alerting like any failed push.' );
		$pending = as_get_scheduled_actions(
			[
				'hook'   => Contact_Sync::RETRY_HOOK,
				'group'  => Integrations::get_action_group( 'esp' ),
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			],
			'ARRAY_A'
		);
		$this->assertEmpty( $pending, 'The retry path rebuilds the full contact and would create it.' );
	}

	/**
	 * The ESP skips a reader it does not have while a peer that can check and
	 * holds the contact pushes; the reader was updated somewhere, so the sync
	 * succeeds.
	 */
	public function test_existing_only_reports_success_when_another_integration_pushed() {
		Failing_Sample_Integration::reset();
		Integrations::register( new Failing_Sample_Integration( 'existing_only_peer', 'Existing Only Peer' ) );
		Integrations::enable( 'existing_only_peer' );
		// No staged ESP contact: the ESP skips; the peer pushes.

		$result = $this->push_existing_only();

		Integrations::disable( 'existing_only_peer' );
		$this->assertTrue( $result );
		$this->assertEmpty( Newspack_Newsletters_Contacts::$upsert_calls, 'The ESP still skipped its missing contact.' );
		$this->assertSame( 1, Failing_Sample_Integration::$push_count, 'A peer that can check and reports the contact pushes as usual.' );
	}

	/**
	 * An update-only push promises "update, never create". An integration that
	 * cannot say whether it holds the contact must not push; failing closed here
	 * is what keeps a programmatic caller from creating the contacts the CLI
	 * pre-flight refuses to.
	 */
	public function test_existing_only_fails_closed_for_an_integration_without_a_lookup() {
		require_once dirname( __DIR__ ) . '/integrations/class-lookupless-sample-integration.php';
		Lookupless_Sample_Integration::reset();
		Integrations::register( new Lookupless_Sample_Integration( 'existing_only_lookupless', 'Existing Only Lookupless' ) );
		Integrations::enable( 'existing_only_lookupless' );
		Newspack_Newsletters_Subscription::$contact_data['reader@example.com'] = $this->audience_member();

		list( $result, $failed ) = $this->count_failed_syncs( fn() => $this->push_existing_only() );

		Integrations::disable( 'existing_only_lookupless' );
		$this->assertSame( 0, Lookupless_Sample_Integration::$push_count, 'An integration that cannot check must not push on an update-only run.' );
		$this->assertCount( 1, Newspack_Newsletters_Contacts::$upsert_calls, 'The ESP, which can check, still updates its existing contact.' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'newspack_esp_sync_failed', $result->get_error_code() );
		$this->assertStringContainsString( 'existing_only_lookupless', $result->get_error_message() );
		$this->assertSame( 0, $failed, 'A refused push is not a provider failure to alert on.' );
	}

	/**
	 * Only `true` lets the push through. An override that returns a
	 * find-by-email helper's value as is (`null` for a miss, an id for a hit)
	 * must not get the upsert that would create the contact.
	 *
	 * @dataProvider non_boolean_lookup_answer_provider
	 *
	 * @param mixed $answer What the integration's contact_exists() returns.
	 */
	public function test_existing_only_withholds_the_push_on_a_non_boolean_lookup_answer( $answer ) {
		Failing_Sample_Integration::reset();
		Failing_Sample_Integration::$contact_exists = $answer;
		Integrations::register( new Failing_Sample_Integration( 'existing_only_peer', 'Existing Only Peer' ) );
		Integrations::enable( 'existing_only_peer' );

		$result = $this->push_existing_only();

		Integrations::disable( 'existing_only_peer' );
		$this->assertSame( 0, Failing_Sample_Integration::$push_count, 'A non-boolean answer must not let the push through.' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'existing_only_peer', $result->get_error_message() );
	}

	/**
	 * Non-boolean contact_exists() answers.
	 *
	 * @return array
	 */
	public function non_boolean_lookup_answer_provider() {
		return [
			'null for a miss' => [ null ],
			'an id for a hit' => [ '42' ],
		];
	}

	public function test_dry_run_existing_only_fails_closed_for_an_integration_without_a_lookup() {
		require_once dirname( __DIR__ ) . '/integrations/class-lookupless-sample-integration.php';
		Lookupless_Sample_Integration::reset();
		Integrations::register( new Lookupless_Sample_Integration( 'existing_only_lookupless', 'Existing Only Lookupless' ) );
		Integrations::enable( 'existing_only_lookupless' );
		$this->create_custom_access_gate( $this->passing_email_domain_rules() );

		$result = Contact_Sync::sync_contact(
			$this->user_id,
			'ctx',
			true, // dry run.
			[
				'existing_only' => true,
				'fields'        => $this->content_access_labels,
			]
		);

		Integrations::disable( 'existing_only_lookupless' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'newspack_esp_sync_failed', $result->get_error_code(), 'The preview reports the refusal the run would.' );
		$this->assertSame( 0, Lookupless_Sample_Integration::$push_count );
	}

	/**
	 * Previewing the skip means performing the same existence read the run
	 * would, and reporting the same outcome so the dry-run summary tallies it.
	 */
	public function test_dry_run_existing_only_previews_the_skip_without_a_push() {
		$this->create_custom_access_gate( $this->passing_email_domain_rules() );
		// No staged contact data: the ESP reports the reader as missing.

		$result = Contact_Sync::sync_contact(
			$this->user_id,
			'ctx',
			true, // dry run.
			[
				'existing_only' => true,
				'fields'        => $this->content_access_labels,
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( Integration::CONTACT_NOT_FOUND_ERROR_CODE, $result->get_error_code() );
		$this->assertEmpty( Newspack_Newsletters_Contacts::$upsert_calls, 'A dry run never pushes.' );
	}

	public function test_dry_run_existing_only_previews_an_update_as_a_sync() {
		$this->create_custom_access_gate( $this->passing_email_domain_rules() );
		Newspack_Newsletters_Subscription::$contact_data['reader@example.com'] = $this->audience_member();

		$result = Contact_Sync::sync_contact(
			$this->user_id,
			'ctx',
			true, // dry run.
			[
				'existing_only' => true,
				'fields'        => $this->content_access_labels,
			]
		);

		$this->assertTrue( $result );
		$this->assertEmpty( Newspack_Newsletters_Contacts::$upsert_calls, 'A dry run never pushes.' );
	}

	/**
	 * The backfill the CLI runs on Mailchimp with --skip-lists: an update-only
	 * push that writes the fields to the reader's existing member and sends no
	 * status, so an unsubscribed member is not asked to confirm a subscription.
	 */
	public function test_skip_lists_backfill_on_mailchimp_updates_an_unsubscribed_member_in_place() {
		$this->create_custom_access_gate( $this->passing_email_domain_rules() );
		Newspack_Newsletters_Subscription::$contact_data['reader@example.com'] = [ 'lists' => [ '123' => [ 'status' => 'unsubscribed' ] ] ];

		$result = $this->run_skip_lists_backfill( false );

		$this->assertTrue( $result );
		$this->assertCount( 1, Newspack_Newsletters_Contacts::$upsert_calls );
		$call = Newspack_Newsletters_Contacts::$upsert_calls[0];
		$this->assertSame( '123', $call['master_list_id'] );
		$this->assertArrayHasKey( 'NP_Content Access', $call['contact']['metadata'] );
		$this->assertArrayNotHasKey( 'status', $call['contact']['metadata'] );
		$this->assertSame( 'transactional', $call['contact']['metadata']['status_if_new'] );
		$this->assertNull( $call['existing_contact'] );
	}

	/**
	 * A reader with no member in the synced audience is skipped, live or in a
	 * dry run, and the dry run reads the contact to find that out.
	 *
	 * @dataProvider dry_run_flags
	 *
	 * @param bool $is_dry_run Whether to preview only.
	 */
	public function test_skip_lists_backfill_on_mailchimp_skips_a_reader_without_a_member( bool $is_dry_run ) {
		$this->create_custom_access_gate( $this->passing_email_domain_rules() );

		$result = $this->run_skip_lists_backfill( $is_dry_run );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( Integration::CONTACT_NOT_FOUND_ERROR_CODE, $result->get_error_code(), 'The CLI tallies this code as skipped.' );
		$this->assertEmpty( Newspack_Newsletters_Contacts::$upsert_calls );
	}

	public function dry_run_flags() {
		return [
			'live'    => [ false ],
			'dry run' => [ true ],
		];
	}

	public function test_skip_lists_backfill_dry_run_on_mailchimp_previews_a_member_as_a_sync() {
		$this->create_custom_access_gate( $this->passing_email_domain_rules() );
		Newspack_Newsletters_Subscription::$contact_data['reader@example.com'] = $this->audience_member();

		$result = $this->run_skip_lists_backfill( true );

		$this->assertTrue( $result );
		$this->assertEmpty( Newspack_Newsletters_Contacts::$upsert_calls, 'A dry run never pushes.' );
	}

	/**
	 * Sync the seeded reader with the options
	 * `wp newspack integrations backfill --skip-lists --fields=...` passes
	 * without --create-missing.
	 *
	 * @param bool $is_dry_run Whether to preview only.
	 * @return true|\WP_Error
	 */
	private function run_skip_lists_backfill( bool $is_dry_run ) {
		return Contact_Sync::sync_contact(
			get_user_by( 'email', 'reader@example.com' )->ID,
			'ctx',
			$is_dry_run,
			[
				'skip_lists'    => true,
				'existing_only' => true,
				'fields'        => $this->content_access_labels,
			]
		);
	}
}
