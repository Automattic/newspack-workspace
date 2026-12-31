<?php
/**
 * Tests for GA4 custom dimension provisioning.
 *
 * @package Newspack\Tests
 */

use Newspack\Donations;
use Newspack\GA4_Custom_Dimensions;
use Newspack\Google_OAuth_GA4_Client;

require_once __DIR__ . '/../mocks/newspack-popups-ab-tests-mock.php';

/**
 * GA4 custom dimensions provisioning.
 *
 * Mocks the GA4 Admin API at the HTTP layer (via `pre_http_request`) so the
 * provisioner's branching – auth-route selection, idempotency, the
 * property-switch summary merge – is exercised without a real Google project.
 *
 * @group ga4-dimensions
 */
class Newspack_Test_GA4_Custom_Dimensions extends WP_UnitTestCase {

	const SK_SETTINGS_OPTION = 'googlesitekit_analytics-4_settings';

	/**
	 * Mirrors the production group, so a change to it must be made here too.
	 */
	const WOOCOMMERCE_DIMENSIONS = [
		'is_subscriber',
		'product_id',
		'product_type',
		'recurrence',
	];

	/**
	 * Mirrors the production group, so a change to it must be made here too.
	 */
	const DONATION_DIMENSIONS = [
		'is_donor',
		'donation_frequency',
		'donation_amount',
	];

	/**
	 * Mirrors the production group, so a change to it must be made here too.
	 */
	const ACCESS_CONTROL_DIMENSIONS = [
		'gate_post_id',
		'gate_has_donation_block',
		'gate_has_registration_block',
		'gate_has_checkout_button',
		'gate_has_registration_link',
		'gate_has_signin_link',
	];

	/**
	 * Mirrors the production group, so a change to it must be made here too.
	 */
	const AB_TESTING_DIMENSIONS = [
		'ab_test_id',
		'ab_variant',
	];

	/**
	 * Recorded HTTP requests, each `[ 'url' => string, 'method' => string, 'body' => string|null ]`.
	 *
	 * @var array
	 */
	private $http_log = [];

	/**
	 * URL-substring => response array (as returned to `pre_http_request`) or `callable( $url, $args )`.
	 *
	 * @var array
	 */
	private $http_routes = [];

	/**
	 * Administrator user id used as the Site Kit module owner.
	 *
	 * @var int
	 */
	private $owner_id;

	/**
	 * Set up fixtures.
	 */
	public function set_up() {
		parent::set_up();

		$this->owner_id    = $this->factory()->user->create( [ 'role' => 'administrator' ] );
		$this->http_log    = [];
		$this->http_routes = [];
		add_filter( 'pre_http_request', [ $this, 'mock_http' ], 10, 3 );

		delete_option( GA4_Custom_Dimensions::PROVISIONED_OPTION );
		delete_option( self::SK_SETTINGS_OPTION );
		delete_transient( GA4_Custom_Dimensions::SCHEMA_TRANSIENT );
		wp_clear_scheduled_hook( GA4_Custom_Dimensions::PROVISION_ACTION );

		// The OAuth proxy constants persist across tests; define them once. The
		// API-key option is what governs whether OAuth counts as configured.
		if ( ! defined( 'NEWSPACK_MANAGER_API_KEY_OPTION_NAME' ) ) {
			define( 'NEWSPACK_MANAGER_API_KEY_OPTION_NAME', 'newspack_manager_api_key' );
		}
		if ( ! defined( 'NEWSPACK_GOOGLE_OAUTH_PROXY' ) ) {
			define( 'NEWSPACK_GOOGLE_OAUTH_PROXY', 'https://oauth.example.test' );
		}
		delete_option( NEWSPACK_MANAGER_API_KEY_OPTION_NAME );
		delete_option( '_newspack_google_oauth' );
	}

	/**
	 * Tear down fixtures.
	 */
	public function tear_down() {
		remove_filter( 'pre_http_request', [ $this, 'mock_http' ], 10 );
		parent::tear_down();
	}

	/**
	 * `pre_http_request` handler: records the request and returns the first
	 * registered route whose substring matches the URL, or a 404 otherwise so a
	 * missing mock is obvious.
	 *
	 * @param mixed  $pre  Short-circuit value.
	 * @param array  $args Request args.
	 * @param string $url  Request URL.
	 * @return array|WP_Error
	 */
	public function mock_http( $pre, $args, $url ) {
		$method           = isset( $args['method'] ) ? strtoupper( $args['method'] ) : 'GET';
		$this->http_log[] = [
			'url'    => $url,
			'method' => $method,
			'body'   => isset( $args['body'] ) ? $args['body'] : null,
		];
		foreach ( $this->http_routes as $needle => $response ) {
			if ( false !== strpos( $url, $needle ) ) {
				return is_callable( $response ) ? call_user_func( $response, $url, $args ) : $response;
			}
		}
		return $this->json_response( 404, [ 'error' => [ 'message' => "Unmocked request to $url" ] ] );
	}

	/**
	 * Build an HTTP response array for `pre_http_request`.
	 *
	 * @param int   $code HTTP status code.
	 * @param array $body Response body, JSON-encoded.
	 * @return array
	 */
	private function json_response( $code, array $body ) {
		return [
			'response' => [
				'code'    => $code,
				'message' => '',
			],
			'body'     => wp_json_encode( $body ),
			'headers'  => [],
			'cookies'  => [],
		];
	}

	/**
	 * Count recorded requests whose URL contains $needle, optionally filtered by method.
	 *
	 * @param string      $needle URL substring.
	 * @param string|null $method HTTP method, or null for any.
	 * @return int
	 */
	private function count_requests( $needle, $method = null ) {
		$count = 0;
		foreach ( $this->http_log as $request ) {
			if ( false === strpos( $request['url'], $needle ) ) {
				continue;
			}
			if ( null !== $method && strtoupper( $method ) !== $request['method'] ) {
				continue;
			}
			++$count;
		}
		return $count;
	}

	/**
	 * Make Newspack's Google OAuth count as configured, with a stored token
	 * whose scope set may or may not include `analytics.edit`.
	 *
	 * @param bool $with_edit_scope Whether the token carries `analytics.edit`.
	 */
	private function configure_newspack_oauth( $with_edit_scope = true ) {
		update_option( NEWSPACK_MANAGER_API_KEY_OPTION_NAME, 'test-key' );
		update_option(
			'_newspack_google_oauth',
			[
				'access_token'  => 'fake-access-token',
				'expires_at'    => time() + HOUR_IN_SECONDS,
				'refresh_token' => 'fake-refresh-token',
			]
		);
		$scopes = 'https://www.googleapis.com/auth/userinfo.email https://www.googleapis.com/auth/analytics';
		if ( $with_edit_scope ) {
			$scopes .= ' https://www.googleapis.com/auth/analytics.edit';
		}
		$this->http_routes['oauth2/v1/tokeninfo'] = $this->json_response(
			200,
			[
				'scope' => $scopes,
				'email' => 'owner@example.test',
			]
		);
	}

	/**
	 * Record a connected GA4 property (and module owner) in Site Kit's settings.
	 *
	 * @param string $property_id GA4 property ID.
	 */
	private function connect_property( $property_id ) {
		update_option(
			self::SK_SETTINGS_OPTION,
			[
				'propertyID' => $property_id,
				'ownerID'    => $this->owner_id,
			]
		);
	}

	/**
	 * Mock the GA4 Admin API `customDimensions` endpoint for a property: GET
	 * lists $existing_param_names as EVENT-scoped and $user_scoped_names as
	 * USER-scoped; POST records and accepts the create unless $create_status is
	 * a non-2xx code.
	 *
	 * @param string $property_id          GA4 property ID.
	 * @param array  $existing_param_names  Parameter names already present.
	 * @param int    $create_status         HTTP status to return from create POSTs.
	 * @param string $create_error_message  Error message returned with a non-2xx $create_status.
	 * @param array  $user_scoped_names     Parameter names present as USER-scoped dimensions.
	 */
	private function mock_admin_api( $property_id, array $existing_param_names, $create_status = 200, $create_error_message = 'Request had insufficient authentication scopes.', array $user_scoped_names = [] ) {
		$existing = [];
		$by_scope = [
			'EVENT' => $existing_param_names,
			'USER'  => $user_scoped_names,
		];
		foreach ( $by_scope as $scope => $names ) {
			foreach ( $names as $name ) {
				$existing[] = [
					'name'          => "properties/$property_id/customDimensions/$name",
					'parameterName' => $name,
					'displayName'   => ucfirst( $name ),
					'scope'         => $scope,
				];
			}
		}
		$this->http_routes[ "properties/$property_id/customDimensions" ] = function ( $url, $args ) use ( $existing, $create_status, $create_error_message ) {
			$method = isset( $args['method'] ) ? strtoupper( $args['method'] ) : 'GET';
			if ( 'POST' === $method ) {
				if ( $create_status < 200 || $create_status >= 300 ) {
					return $this->json_response( $create_status, [ 'error' => [ 'message' => $create_error_message ] ] );
				}
				$payload = json_decode( $args['body'], true );
				return $this->json_response(
					200,
					[
						'name'          => 'properties/x/customDimensions/y',
						'parameterName' => $payload['parameterName'],
						'scope'         => 'EVENT',
					]
				);
			}
			return $this->json_response( 200, [ 'customDimensions' => $existing ] );
		};
	}

	/**
	 * The provisioned dimension list must fit within GA4's event-scoped cap.
	 */
	public function test_dimension_list_fits_event_scoped_cap() {
		$dimensions = GA4_Custom_Dimensions::get_dimensions();
		$this->assertLessThanOrEqual( 50, count( $dimensions ), 'Provisioned dimension count must not exceed GA4\'s 50 event-scoped cap.' );
		foreach ( $dimensions as $parameter_name => $display_name ) {
			$this->assertNotEmpty( $parameter_name, 'Each dimension must have a non-empty parameter name.' );
			$this->assertNotEmpty( $display_name, 'Each dimension must have a non-empty display name.' );
		}
	}

	/**
	 * Every name must fit the Admin API before it reaches a property: a bad one
	 * fails the create with a 4xx that the provisioner records as permanent, and
	 * only the monthly recheck retries it. Every group is switched on so the
	 * gated entries are checked too, `access_source` included: Audience
	 * Management is on in tests.
	 */
	public function test_dimension_names_fit_the_admin_api_rules() {
		foreach ( [ 'access_control', 'woocommerce', 'donations', 'ab_testing' ] as $group ) {
			add_filter( "newspack_ga4_dimensions_{$group}_enabled", '__return_true' );
		}
		$dimensions = GA4_Custom_Dimensions::get_dimensions();
		$gated = array_merge( self::ACCESS_CONTROL_DIMENSIONS, self::WOOCOMMERCE_DIMENSIONS, self::DONATION_DIMENSIONS, self::AB_TESTING_DIMENSIONS );
		$this->assertSame( [], array_diff( $gated, array_keys( $dimensions ) ), 'Precondition: every gated group is in the list.' );
		foreach ( $dimensions as $parameter_name => $display_name ) {
			$this->assertMatchesRegularExpression( '/^[A-Za-z][A-Za-z0-9_]{0,39}$/D', $parameter_name, "Parameter name '{$parameter_name}' must be letters, digits and underscores, start with a letter, and run 40 characters at most." );
			$this->assertMatchesRegularExpression( '/^[A-Za-z][A-Za-z0-9_ ]{0,81}$/D', $display_name, "Display name '{$display_name}' must be letters, digits, spaces and underscores, start with a letter, and run 82 characters at most." );
		}
	}

	/**
	 * The matched-segment dimension must be provisioned, so segment reach is
	 * reportable in GA4 without a publisher hand-creating the dimension.
	 *
	 * The parameter holds a single segment ID per event, not a list: a list
	 * would need a regex filter per segment to keep one ID from matching inside
	 * another, and its distinct values would be segment combinations, which
	 * pass GA4's high-cardinality threshold and collapse into `(other)`.
	 */
	public function test_provisions_matched_segment_dimension() {
		$dimensions = GA4_Custom_Dimensions::get_dimensions();
		$this->assertArrayHasKey( 'segment_id', $dimensions, 'The matched-segment dimension must be provisioned.' );
		$this->assertSame( 'Matched Segment', $dimensions['segment_id'] );
	}

	/**
	 * A site that sells nothing must not spend slots on commerce parameters.
	 */
	public function test_woocommerce_dimensions_are_omitted_without_woocommerce() {
		add_filter( 'newspack_ga4_dimensions_woocommerce_enabled', '__return_false' );
		$dimensions = GA4_Custom_Dimensions::get_dimensions();
		foreach ( self::WOOCOMMERCE_DIMENSIONS as $parameter_name ) {
			$this->assertArrayNotHasKey( $parameter_name, $dimensions, "'$parameter_name' must not be provisioned without WooCommerce." );
		}
	}

	/**
	 * The same dimensions are provisioned once the site does sell something.
	 */
	public function test_woocommerce_dimensions_are_provisioned_with_woocommerce() {
		add_filter( 'newspack_ga4_dimensions_woocommerce_enabled', '__return_true' );
		$dimensions = GA4_Custom_Dimensions::get_dimensions();
		foreach ( self::WOOCOMMERCE_DIMENSIONS as $parameter_name ) {
			$this->assertArrayHasKey( $parameter_name, $dimensions, "'$parameter_name' must be provisioned on a WooCommerce site." );
		}
	}

	/**
	 * A site that takes no donations must not spend slots on donation parameters.
	 */
	public function test_donation_dimensions_are_omitted_without_donations() {
		add_filter( 'newspack_ga4_dimensions_donations_enabled', '__return_false' );
		$dimensions = GA4_Custom_Dimensions::get_dimensions();
		foreach ( self::DONATION_DIMENSIONS as $parameter_name ) {
			$this->assertArrayNotHasKey( $parameter_name, $dimensions, "'$parameter_name' must not be provisioned without donations." );
		}
	}

	/**
	 * The same dimensions are provisioned once the site does take donations.
	 */
	public function test_donation_dimensions_are_provisioned_with_donations() {
		add_filter( 'newspack_ga4_dimensions_donations_enabled', '__return_true' );
		$dimensions = GA4_Custom_Dimensions::get_dimensions();
		foreach ( self::DONATION_DIMENSIONS as $parameter_name ) {
			$this->assertArrayHasKey( $parameter_name, $dimensions, "'$parameter_name' must be provisioned on a donation site." );
		}
	}

	/**
	 * The donation parameters are not WooCommerce's to gate: a publisher on RevEngine
	 * emits them from the Donate block and Reader Data with none installed. No
	 * filters here, so this runs the automatic detection.
	 */
	public function test_donation_dimensions_survive_on_a_non_woocommerce_platform() {
		$this->assertFalse( class_exists( 'WooCommerce' ), 'This test is only meaningful with WooCommerce absent.' );

		update_option( Donations::NEWSPACK_READER_REVENUE_PLATFORM, 'nrh' );
		$dimensions = GA4_Custom_Dimensions::get_dimensions();

		foreach ( self::DONATION_DIMENSIONS as $parameter_name ) {
			$this->assertArrayHasKey( $parameter_name, $dimensions, "'$parameter_name' must be provisioned for a non-WooCommerce donation platform." );
		}
		foreach ( self::WOOCOMMERCE_DIMENSIONS as $parameter_name ) {
			$this->assertArrayNotHasKey( $parameter_name, $dimensions, "'$parameter_name' has no emitter without WooCommerce and must not be provisioned." );
		}
	}

	/**
	 * The platform option defaults to `wc`, so never choosing one and never
	 * installing WooCommerce is not a donation site.
	 */
	public function test_donation_dimensions_are_omitted_on_the_default_platform_without_woocommerce() {
		$this->assertFalse( class_exists( 'WooCommerce' ), 'This test is only meaningful with WooCommerce absent.' );

		delete_option( Donations::NEWSPACK_READER_REVENUE_PLATFORM );
		$this->assertFalse( GA4_Custom_Dimensions::is_donations_enabled(), 'The default platform slug alone is not a donation site.' );
	}

	/**
	 * The gate parameters need a rendered gate, which needs access control.
	 */
	public function test_gate_dimensions_are_omitted_without_access_control() {
		add_filter( 'newspack_ga4_dimensions_access_control_enabled', '__return_false' );
		$dimensions = GA4_Custom_Dimensions::get_dimensions();
		foreach ( self::ACCESS_CONTROL_DIMENSIONS as $parameter_name ) {
			$this->assertArrayNotHasKey( $parameter_name, $dimensions, "'$parameter_name' must not be provisioned without access control." );
		}
	}

	/**
	 * The lists above are spelled out rather than derived, so a change to the
	 * code fails a test instead of silently following it. Compared here.
	 */
	public function test_gated_groups_match_the_production_constants() {
		$this->assertSame( self::ACCESS_CONTROL_DIMENSIONS, GA4_Custom_Dimensions::ACCESS_CONTROL_DIMENSIONS, 'The access-control group changed; update the test list deliberately.' );
		$this->assertSame( self::WOOCOMMERCE_DIMENSIONS, GA4_Custom_Dimensions::WOOCOMMERCE_DIMENSIONS, 'The WooCommerce group changed; update the test list deliberately.' );
		$this->assertSame( self::DONATION_DIMENSIONS, GA4_Custom_Dimensions::DONATION_DIMENSIONS, 'The donation group changed; update the test list deliberately.' );
		$this->assertSame( self::AB_TESTING_DIMENSIONS, GA4_Custom_Dimensions::AB_TESTING_DIMENSIONS, 'The A/B testing group changed; update the test list deliberately.' );
	}

	/**
	 * With Audience Management off, Access Control enforces nothing, so
	 * `access_source` is never sent, even where the gate group is provisioned.
	 */
	public function test_access_source_is_not_provisioned_while_gating_is_inactive() {
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		$this->assertFalse( Newspack\Content_Gate::is_gating_active(), 'Precondition: gating is inactive.' );

		add_filter( 'newspack_ga4_dimensions_access_control_enabled', '__return_true' );
		$dimensions = GA4_Custom_Dimensions::get_dimensions();

		$this->assertArrayHasKey( 'gate_post_id', $dimensions, 'The gate parameters still follow the access-control predicate.' );
		$this->assertArrayNotHasKey( 'access_source', $dimensions, "'access_source' must follow its own emitter, not the gate group." );
	}

	/**
	 * The predicates themselves, not the filter plumbing. This environment loads
	 * no WooCommerce and no Campaigns plugin.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_predicates_are_false_on_a_site_running_neither_feature() {
		$this->assertFalse( GA4_Custom_Dimensions::is_woocommerce_enabled(), 'No WooCommerce means no checkout parameters.' );
		$this->assertFalse( GA4_Custom_Dimensions::is_donations_enabled(), 'No WooCommerce and the default platform means no donation parameters.' );
		$this->assertFalse( GA4_Custom_Dimensions::is_ab_testing_enabled(), 'No Campaigns plugin means no A/B testing parameters.' );
	}

	/**
	 * The automatic detection, not the filter over it: a detector stuck at false
	 * would leave the suite green while every WooCommerce site lost its checkout
	 * dimensions. Isolated because an alias cannot be undone.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_woocommerce_predicate_follows_the_woocommerce_class() {
		$this->assertFalse( GA4_Custom_Dimensions::is_woocommerce_enabled(), 'Process isolation failed: WooCommerce leaked in, so this was never tested.' );

		class_alias( self::class, 'WooCommerce' );

		$this->assertTrue( GA4_Custom_Dimensions::is_woocommerce_enabled(), 'A loaded WooCommerce switches the checkout dimensions on, with no filter.' );
		$this->assertTrue( GA4_Custom_Dimensions::is_donations_enabled(), 'A loaded WooCommerce is also a donation platform.' );
		$this->assertArrayHasKey( 'product_id', GA4_Custom_Dimensions::get_dimensions(), 'The checkout dimensions follow the automatic detection.' );
	}

	/**
	 * A site that runs no A/B tests must not spend two slots on test parameters:
	 * Campaigns is active almost everywhere, and the flag is off almost everywhere.
	 * Guards the gate, not the entries: it passes with the group removed outright,
	 * and fails only when the entries stay while the gate goes.
	 */
	public function test_ab_testing_dimensions_are_omitted_without_ab_testing() {
		add_filter( 'newspack_ga4_dimensions_ab_testing_enabled', '__return_false' );
		$dimensions = GA4_Custom_Dimensions::get_dimensions();
		foreach ( self::AB_TESTING_DIMENSIONS as $parameter_name ) {
			$this->assertArrayNotHasKey( $parameter_name, $dimensions, "'$parameter_name' must not be provisioned without A/B testing." );
		}
	}

	/**
	 * Once a site turns A/B testing on, both parameters are provisioned, so a
	 * test's events are queryable by test and variant from its first event.
	 */
	public function test_ab_testing_dimensions_are_provisioned_with_ab_testing() {
		add_filter( 'newspack_ga4_dimensions_ab_testing_enabled', '__return_true' );
		$dimensions = GA4_Custom_Dimensions::get_dimensions();
		$this->assertSame( 'AB Test ID', $dimensions['ab_test_id'] ?? null, "'ab_test_id' must be provisioned on a site running A/B tests." );
		$this->assertSame( 'AB Variant', $dimensions['ab_variant'] ?? null, "'ab_variant' must be provisioned on a site running A/B tests." );
	}

	/**
	 * The pair sits last in priority, after every other group and after
	 * `access_source`: at the property's dimension cap it is the first to lose
	 * a slot, as the group fewest sites turn on.
	 */
	public function test_ab_testing_dimensions_come_last_even_on_a_gated_site() {
		add_filter( 'newspack_ga4_dimensions_ab_testing_enabled', '__return_true' );

		$keys = array_keys( GA4_Custom_Dimensions::get_dimensions() );

		$this->assertContains( 'access_source', $keys, 'Precondition: gating is active, so access_source is in the list.' );
		$this->assertSame( self::AB_TESTING_DIMENSIONS, array_slice( $keys, -2 ), 'The A/B pair must be the last two dimensions, after access_source.' );
	}

	/**
	 * The automatic detection reads the Campaigns plugin's own flag, so a site
	 * that enables A/B testing gets the dimensions with no filter. Isolated
	 * because an alias cannot be undone.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_ab_testing_predicate_follows_the_campaigns_flag() {
		$this->assertFalse( GA4_Custom_Dimensions::is_ab_testing_enabled(), 'Process isolation failed: Campaigns leaked in, so this was never tested.' );

		class_alias( Newspack_Test_GA4_Campaigns_AB_Tests_Stub::class, 'Newspack_Popups_AB_Tests' );

		$this->assertFalse( GA4_Custom_Dimensions::is_ab_testing_enabled(), 'Campaigns being present is not enough: the flag has to be on.' );

		Newspack_Test_GA4_Campaigns_AB_Tests_Stub::$enabled = true;

		$this->assertTrue( GA4_Custom_Dimensions::is_ab_testing_enabled(), 'The Campaigns flag switches the A/B dimensions on, with no filter.' );
		$this->assertArrayHasKey( 'ab_test_id', GA4_Custom_Dimensions::get_dimensions(), 'The A/B dimensions follow the automatic detection.' );
	}

	/**
	 * And are provisioned once it does. `access_source` is checked separately.
	 */
	public function test_gate_dimensions_are_provisioned_with_access_control() {
		add_filter( 'newspack_ga4_dimensions_access_control_enabled', '__return_true' );
		$dimensions = GA4_Custom_Dimensions::get_dimensions();
		foreach ( self::ACCESS_CONTROL_DIMENSIONS as $parameter_name ) {
			$this->assertArrayHasKey( $parameter_name, $dimensions, "'$parameter_name' must be provisioned on an access-control site." );
		}
	}

	/**
	 * `price` has no emitter on any site: the modal checkout sends `amount`.
	 */
	public function test_unemitted_price_dimension_is_never_provisioned() {
		add_filter( 'newspack_ga4_dimensions_woocommerce_enabled', '__return_true' );
		add_filter( 'newspack_ga4_dimensions_donations_enabled', '__return_true' );
		add_filter( 'newspack_ga4_dimensions_access_control_enabled', '__return_true' );
		$this->assertArrayNotHasKey( 'price', GA4_Custom_Dimensions::get_dimensions(), "'price' has no emitter and must not be provisioned." );
	}

	/**
	 * Gating must not touch parameters any site can populate.
	 */
	public function test_feature_independent_dimensions_survive_both_features_off() {
		add_filter( 'newspack_ga4_dimensions_woocommerce_enabled', '__return_false' );
		add_filter( 'newspack_ga4_dimensions_donations_enabled', '__return_false' );
		add_filter( 'newspack_ga4_dimensions_access_control_enabled', '__return_false' );
		$dimensions = GA4_Custom_Dimensions::get_dimensions();
		$expected   = [
			'is_reader',
			'action_type',
			'action',
			'logged_in',
			'is_newsletter_subscriber',
			'newspack_popup_id',
			'contextual_prompt_post_id',
			'contextual_prompt_placement',
			'button_text',
			'prompt_placement',
			'prompt_frequency',
			'prompt_title',
			'registration_method',
			'lists',
			'categories',
			'author',
			'segment_id',
		];
		foreach ( $expected as $parameter_name ) {
			$this->assertArrayHasKey( $parameter_name, $dimensions, "'$parameter_name' is feature-independent and must always be provisioned." );
		}
	}

	/**
	 * Enabling a feature must provision its parameters without waiting for the
	 * monthly recheck; GA4 never back-fills.
	 */
	public function test_enabling_a_feature_schedules_provisioning_for_its_dimensions() {
		$this->connect_property( 'PROP-FEATURE' );

		// Provisioned while the site ran neither feature.
		add_filter( 'newspack_ga4_dimensions_woocommerce_enabled', '__return_false' );
		add_filter( 'newspack_ga4_dimensions_donations_enabled', '__return_false' );
		add_filter( 'newspack_ga4_dimensions_access_control_enabled', '__return_false' );
		update_option(
			GA4_Custom_Dimensions::PROVISIONED_OPTION,
			[
				'property_id' => 'PROP-FEATURE',
				'dimensions'  => array_keys( GA4_Custom_Dimensions::get_dimensions() ),
				'schema'      => GA4_Custom_Dimensions::schema_fingerprint(),
				'created'     => [],
			]
		);
		// Connecting the property queues its own run; this is about the recheck.
		wp_clear_scheduled_hook( GA4_Custom_Dimensions::PROVISION_ACTION );
		GA4_Custom_Dimensions::maybe_schedule_recheck();
		$this->assertFalse( wp_next_scheduled( GA4_Custom_Dimensions::PROVISION_ACTION ), 'A site whose features are unchanged is not rescheduled.' );

		// The publisher switches WooCommerce on.
		remove_filter( 'newspack_ga4_dimensions_woocommerce_enabled', '__return_false' );
		add_filter( 'newspack_ga4_dimensions_woocommerce_enabled', '__return_true' );
		delete_transient( GA4_Custom_Dimensions::SCHEMA_TRANSIENT );
		GA4_Custom_Dimensions::maybe_schedule_recheck();
		$this->assertNotFalse( wp_next_scheduled( GA4_Custom_Dimensions::PROVISION_ACTION ), 'Enabling WooCommerce schedules provisioning for its dimensions.' );
	}

	/**
	 * Connecting / changing the GA4 property schedules background provisioning,
	 * and the scheduler de-duplicates redundant requests.
	 */
	public function test_schedule_provisioning_is_deduplicated() {
		// A newly connected property schedules provisioning.
		GA4_Custom_Dimensions::on_sitekit_settings_added( self::SK_SETTINGS_OPTION, [ 'propertyID' => 'P1' ] );
		$scheduled = wp_next_scheduled( GA4_Custom_Dimensions::PROVISION_ACTION );
		$this->assertNotFalse( $scheduled, 'Connecting a property schedules provisioning.' );

		// A second add for the same property does not queue a second event.
		GA4_Custom_Dimensions::on_sitekit_settings_added( self::SK_SETTINGS_OPTION, [ 'propertyID' => 'P1' ] );
		$this->assertSame( $scheduled, wp_next_scheduled( GA4_Custom_Dimensions::PROVISION_ACTION ), 'A second add does not queue a duplicate event.' );

		// A property already recorded as provisioned, with nothing pending, is not rescheduled.
		wp_clear_scheduled_hook( GA4_Custom_Dimensions::PROVISION_ACTION );
		update_option(
			GA4_Custom_Dimensions::PROVISIONED_OPTION,
			[
				'property_id' => 'P1',
				'schema'      => GA4_Custom_Dimensions::schema_fingerprint(),
				'created'     => [],
			]
		);
		GA4_Custom_Dimensions::on_sitekit_settings_updated( [ 'propertyID' => 'P0' ], [ 'propertyID' => 'P1' ] );
		$this->assertFalse( wp_next_scheduled( GA4_Custom_Dimensions::PROVISION_ACTION ), 'An already-provisioned property is not rescheduled.' );

		// A property provisioned against an older dimension list is rescheduled: GA4
		// does not backfill a dimension created later.
		update_option(
			GA4_Custom_Dimensions::PROVISIONED_OPTION,
			[
				'property_id' => 'P1',
				'schema'      => 'an-older-dimension-list',
				'created'     => [],
			]
		);
		GA4_Custom_Dimensions::on_sitekit_settings_updated( [ 'propertyID' => 'P0' ], [ 'propertyID' => 'P1' ] );
		$this->assertNotFalse( wp_next_scheduled( GA4_Custom_Dimensions::PROVISION_ACTION ), 'A changed dimension list reschedules provisioning.' );

		// A genuine property change schedules provisioning.
		wp_clear_scheduled_hook( GA4_Custom_Dimensions::PROVISION_ACTION );
		GA4_Custom_Dimensions::on_sitekit_settings_updated( [ 'propertyID' => 'P1' ], [ 'propertyID' => 'P2' ] );
		$this->assertNotFalse( wp_next_scheduled( GA4_Custom_Dimensions::PROVISION_ACTION ), 'Changing the property schedules provisioning.' );

		// An update that does not change the property ID is a no-op.
		wp_clear_scheduled_hook( GA4_Custom_Dimensions::PROVISION_ACTION );
		GA4_Custom_Dimensions::on_sitekit_settings_updated( [ 'propertyID' => 'P2' ], [ 'propertyID' => 'P2' ] );
		$this->assertFalse( wp_next_scheduled( GA4_Custom_Dimensions::PROVISION_ACTION ), 'An unchanged property does not schedule provisioning.' );

		// A non-array option value is tolerated without scheduling or warnings.
		GA4_Custom_Dimensions::on_sitekit_settings_added( self::SK_SETTINGS_OPTION, 'not-an-array' );
		$this->assertFalse( wp_next_scheduled( GA4_Custom_Dimensions::PROVISION_ACTION ), 'A non-array settings value does not schedule provisioning.' );
	}

	/**
	 * A dimension added to Newspack's list after a site was provisioned
	 * schedules an immediate run on the next recheck instead of waiting for
	 * the monthly recheck: GA4 dimensions are not retroactive, so events sent
	 * before the dimension exists never become queryable.
	 */
	public function test_new_dimension_schedules_provisioning_on_provisioned_sites() {
		$this->connect_property( 'PROP-GROW' );

		// A summary written before the dimension list was recorded counts as
		// grown, so pre-existing provisioned sites converge on first recheck.
		update_option(
			GA4_Custom_Dimensions::PROVISIONED_OPTION,
			[
				'property_id' => 'PROP-GROW',
				'created'     => [],
			]
		);
		GA4_Custom_Dimensions::maybe_schedule_recheck();
		$this->assertNotFalse( wp_next_scheduled( GA4_Custom_Dimensions::PROVISION_ACTION ), 'A summary without a recorded dimension list schedules provisioning.' );

		// An up-to-date recorded list does not reschedule.
		wp_clear_scheduled_hook( GA4_Custom_Dimensions::PROVISION_ACTION );
		update_option(
			GA4_Custom_Dimensions::PROVISIONED_OPTION,
			[
				'property_id' => 'PROP-GROW',
				'dimensions'  => array_keys( GA4_Custom_Dimensions::get_dimensions() ),
				'created'     => [],
			]
		);
		GA4_Custom_Dimensions::maybe_schedule_recheck();
		$this->assertFalse( wp_next_scheduled( GA4_Custom_Dimensions::PROVISION_ACTION ), 'An up-to-date dimension list does not reschedule.' );

		// A recorded list missing a current dimension reschedules.
		$known = array_keys( GA4_Custom_Dimensions::get_dimensions() );
		array_pop( $known );
		update_option(
			GA4_Custom_Dimensions::PROVISIONED_OPTION,
			[
				'property_id' => 'PROP-GROW',
				'dimensions'  => $known,
				'created'     => [],
			]
		);
		GA4_Custom_Dimensions::maybe_schedule_recheck();
		$this->assertNotFalse( wp_next_scheduled( GA4_Custom_Dimensions::PROVISION_ACTION ), 'A grown dimension list schedules provisioning.' );

		// A never-provisioned site is left to the property-connection path.
		wp_clear_scheduled_hook( GA4_Custom_Dimensions::PROVISION_ACTION );
		delete_option( GA4_Custom_Dimensions::PROVISIONED_OPTION );
		GA4_Custom_Dimensions::maybe_schedule_recheck();
		$this->assertFalse( wp_next_scheduled( GA4_Custom_Dimensions::PROVISION_ACTION ), 'A never-provisioned site is not scheduled by the recheck path.' );
	}

	/**
	 * The provisioning summary records the dimension list the run knew about,
	 * which is what makes a later addition detectable.
	 */
	public function test_provision_records_the_dimension_list_in_the_summary() {
		$this->connect_property( 'PROP-LIST' );
		$this->configure_newspack_oauth( true );
		$this->mock_admin_api( 'PROP-LIST', [] );

		$summary = GA4_Custom_Dimensions::provision();
		$this->assertIsArray( $summary );
		$this->assertSame( array_keys( GA4_Custom_Dimensions::get_dimensions() ), $summary['dimensions'] );
	}

	/**
	 * With Newspack OAuth configured and its token carrying `analytics.edit`,
	 * that route is used in preference to Site Kit.
	 */
	public function test_uses_newspack_oauth_when_edit_scope_present() {
		$this->connect_property( 'PROP-A' );
		$this->configure_newspack_oauth( true );
		$this->mock_admin_api( 'PROP-A', [] );

		$status = GA4_Custom_Dimensions::status();
		$this->assertIsArray( $status );
		$this->assertSame( 'newspack', $status['auth_source'] );
		$this->assertCount( count( GA4_Custom_Dimensions::get_dimensions() ), $status['newspack_missing'] );
	}

	/**
	 * If the Newspack OAuth token predates the `analytics.edit` scope, that
	 * route is skipped before any Admin API call, and the failure message says
	 * why.
	 */
	public function test_skips_newspack_oauth_without_edit_scope() {
		$this->connect_property( 'PROP-B' );
		$this->configure_newspack_oauth( false );

		$result = GA4_Custom_Dimensions::status();
		$this->assertWPError( $result );
		$this->assertStringContainsString( 'analytics.edit', $result->get_error_message() );
		$this->assertSame( 0, $this->count_requests( 'analyticsadmin.googleapis.com' ), 'The Admin API is not called when the token lacks the edit scope.' );
	}

	/**
	 * When the Newspack OAuth path errors, the call falls back to Site Kit; if
	 * that is unavailable too the WP_Error names both routes and surfaces the
	 * underlying API error (so a 403 is self-explanatory).
	 */
	public function test_falls_back_and_reports_when_newspack_path_fails() {
		$this->connect_property( 'PROP-C' );
		$this->configure_newspack_oauth( true );
		$this->http_routes['properties/PROP-C/customDimensions'] = $this->json_response( 403, [ 'error' => [ 'message' => 'Request had insufficient authentication scopes.' ] ] );

		$result = GA4_Custom_Dimensions::status();
		$this->assertWPError( $result );
		$this->assertStringContainsString( '403', $result->get_error_message() );
		$this->assertStringContainsString( 'Site Kit', $result->get_error_message() );
	}

	/**
	 * With neither Newspack OAuth nor Site Kit available, the call fails with a
	 * WP_Error that names both routes.
	 */
	public function test_errors_when_no_auth_route_available() {
		$this->connect_property( 'PROP-D' );

		$result = GA4_Custom_Dimensions::status();
		$this->assertWPError( $result );
		$this->assertStringContainsString( 'Newspack OAuth', $result->get_error_message() );
		$this->assertStringContainsString( 'Site Kit', $result->get_error_message() );
	}

	/**
	 * A run against a property that already has every dimension creates nothing.
	 */
	public function test_provision_is_idempotent() {
		$this->connect_property( 'PROP-IDEM' );
		$this->configure_newspack_oauth( true );
		$this->mock_admin_api( 'PROP-IDEM', array_keys( GA4_Custom_Dimensions::get_dimensions() ) );

		$summary = GA4_Custom_Dimensions::provision();
		$this->assertIsArray( $summary );
		$this->assertSame( 'newspack', $summary['auth_source'] );
		$this->assertSame( GA4_Custom_Dimensions::schema_fingerprint(), $summary['schema'], 'The run records the dimension list it provisioned.' );
		$this->assertSame( [], $summary['created'], 'Nothing is created when every dimension already exists.' );
		$this->assertCount( count( GA4_Custom_Dimensions::get_dimensions() ), $summary['skipped_exists'] );
		$this->assertSame( 0, $this->count_requests( 'properties/PROP-IDEM/customDimensions', 'POST' ), 'No create requests are made.' );
		$this->assertGreaterThanOrEqual( 1, $this->count_requests( 'properties/PROP-IDEM/customDimensions', 'GET' ), 'Existing dimensions are listed first.' );
	}

	/**
	 * A run against a different property than the previous run does not carry
	 * the previous run's created list into the new summary.
	 */
	public function test_provision_does_not_merge_across_a_property_switch() {
		$this->connect_property( 'PROP-NEW' );
		$this->configure_newspack_oauth( true );
		// 'categories' already exists on the new property, so this run skips it.
		$this->mock_admin_api( 'PROP-NEW', [ 'categories' ] );
		// The previous run targeted a different property and created 'categories' there.
		update_option(
			GA4_Custom_Dimensions::PROVISIONED_OPTION,
			[
				'property_id'    => 'PROP-OLD',
				'auth_source'    => 'newspack',
				'timestamp'      => time(),
				'created'        => [ 'categories', 'is_reader' ],
				'skipped_exists' => [],
				'errors'         => [],
			]
		);

		$summary = GA4_Custom_Dimensions::provision();
		$expected_created = count( GA4_Custom_Dimensions::get_dimensions() ) - 1;
		$this->assertSame( 'PROP-NEW', $summary['property_id'] );
		$this->assertContains( 'categories', $summary['skipped_exists'], "'categories' already exists on the new property." );
		$this->assertNotContains( 'categories', $summary['created'], "The previous property's created list is not carried over." );
		$this->assertCount( $expected_created, $summary['created'] );
		$this->assertSame( $summary, get_option( GA4_Custom_Dimensions::PROVISIONED_OPTION ), 'The summary is persisted.' );
	}

	/**
	 * A run against the same property as the previous run carries that run's
	 * created list forward, even for a dimension that this run skipped.
	 */
	public function test_provision_merges_created_list_for_same_property() {
		$this->connect_property( 'PROP-SAME' );
		$this->configure_newspack_oauth( true );
		// 'author' already exists, so this run skips it – but the previous run created it.
		$this->mock_admin_api( 'PROP-SAME', [ 'author' ] );
		update_option(
			GA4_Custom_Dimensions::PROVISIONED_OPTION,
			[
				'property_id'    => 'PROP-SAME',
				'auth_source'    => 'newspack',
				'timestamp'      => time(),
				'created'        => [ 'author' ],
				'skipped_exists' => [],
				'errors'         => [],
			]
		);

		$summary = GA4_Custom_Dimensions::provision();
		$this->assertContains( 'author', $summary['skipped_exists'], "'author' already exists on the property." );
		$this->assertContains( 'author', $summary['created'], "The previous run's created list is carried forward for the same property." );
		$this->assertCount( count( GA4_Custom_Dimensions::get_dimensions() ), $summary['created'] );
	}

	/**
	 * Each A/B dimension keeps the time it was first found on a property: a
	 * later run on the same property leaves it alone, and a record from before
	 * the times were kept counts from its own run.
	 */
	public function test_provision_keeps_first_seen_times_for_ab_dimensions() {
		add_filter( 'newspack_ga4_dimensions_ab_testing_enabled', '__return_true' );
		$this->connect_property( 'PROP-SEEN' );
		$this->configure_newspack_oauth( true );
		$this->mock_admin_api( 'PROP-SEEN', [ 'ab_test_id' ] );
		$earlier = time() - WEEK_IN_SECONDS;
		update_option(
			GA4_Custom_Dimensions::PROVISIONED_OPTION,
			[
				'property_id'    => 'PROP-SEEN',
				'timestamp'      => $earlier,
				'created'        => [ 'ab_test_id', 'author' ],
				'skipped_exists' => [],
				'errors'         => [],
			]
		);

		$summary = GA4_Custom_Dimensions::provision();
		$this->assertSame( [ 'ab_test_id', 'ab_variant' ], array_keys( $summary['first_seen'] ), 'Only the A/B pair is kept.' );
		$this->assertSame( $earlier, GA4_Custom_Dimensions::get_first_seen( 'ab_test_id', 'PROP-SEEN' ), 'A record without first-seen times stands in with its run time.' );
		$this->assertSame( $summary['timestamp'], GA4_Custom_Dimensions::get_first_seen( 'ab_variant', 'PROP-SEEN' ), 'A dimension this run created is first seen now.' );
		$this->assertNull( GA4_Custom_Dimensions::get_first_seen( 'ab_test_id', 'PROP-OTHER' ), 'The record says nothing about another property.' );

		// Backdate both, so a later run that overwrote either would show.
		$summary['first_seen'] = [
			'ab_test_id' => $earlier,
			'ab_variant' => $earlier + 1,
		];
		update_option( GA4_Custom_Dimensions::PROVISIONED_OPTION, $summary );
		$this->mock_admin_api( 'PROP-SEEN', array_keys( GA4_Custom_Dimensions::get_dimensions() ) );
		$again = GA4_Custom_Dimensions::provision();
		$this->assertSame( $summary['first_seen'], $again['first_seen'], 'A later run that finds both keeps their times.' );
	}

	/**
	 * A dimension a run has to create again was missing until then, so its
	 * first-seen time starts over; one the run could not create loses its time.
	 */
	public function test_provision_restarts_first_seen_for_a_recreated_dimension() {
		add_filter( 'newspack_ga4_dimensions_ab_testing_enabled', '__return_true' );
		$this->connect_property( 'PROP-GONE' );
		$this->configure_newspack_oauth( true );
		$earlier = time() - WEEK_IN_SECONDS;
		$record  = [
			'property_id'    => 'PROP-GONE',
			'timestamp'      => $earlier,
			'created'        => [ 'ab_test_id', 'ab_variant' ],
			'skipped_exists' => [],
			'errors'         => [],
			'first_seen'     => [
				'ab_test_id' => $earlier,
				'ab_variant' => $earlier,
			],
		];
		update_option( GA4_Custom_Dimensions::PROVISIONED_OPTION, $record );
		$this->mock_admin_api( 'PROP-GONE', [] );

		$summary = GA4_Custom_Dimensions::provision();
		$this->assertContains( 'ab_test_id', $summary['created'] );
		$this->assertSame( $summary['timestamp'], GA4_Custom_Dimensions::get_first_seen( 'ab_test_id', 'PROP-GONE' ) );

		update_option( GA4_Custom_Dimensions::PROVISIONED_OPTION, $record );
		$this->mock_admin_api( 'PROP-GONE', [], 400, 'The maximum number of custom dimensions has been exceeded.' );
		$failed = GA4_Custom_Dimensions::provision();
		$this->assertSame( [], $failed['first_seen'], 'The key stays, empty, so no stand-in time comes back.' );
		$this->assertNull( GA4_Custom_Dimensions::get_first_seen( 'ab_test_id', 'PROP-GONE' ) );
	}

	/**
	 * A run that cannot create the Test ID dimension, on a record from before
	 * first-seen times were kept, leaves no stand-in time behind.
	 */
	public function test_provision_failing_on_an_old_record_leaves_no_first_seen_time() {
		add_filter( 'newspack_ga4_dimensions_ab_testing_enabled', '__return_true' );
		$this->connect_property( 'PROP-OLD' );
		$this->configure_newspack_oauth( true );
		update_option(
			GA4_Custom_Dimensions::PROVISIONED_OPTION,
			[
				'property_id'    => 'PROP-OLD',
				'timestamp'      => time() - WEEK_IN_SECONDS,
				'created'        => [ 'ab_test_id' ],
				'skipped_exists' => [],
				'errors'         => [],
			]
		);
		$this->mock_admin_api( 'PROP-OLD', [], 400, 'The maximum number of custom dimensions has been exceeded.' );

		GA4_Custom_Dimensions::provision();
		$this->assertNull( GA4_Custom_Dimensions::get_first_seen( 'ab_test_id', 'PROP-OLD' ) );
	}

	/**
	 * A run that stops at a fatal error before reaching the A/B pair keeps the
	 * times of the ones GA4 listed.
	 */
	public function test_provision_stopped_early_keeps_listed_first_seen_times() {
		add_filter( 'newspack_ga4_dimensions_ab_testing_enabled', '__return_true' );
		$this->connect_property( 'PROP-CAP' );
		$this->configure_newspack_oauth( true );
		$earlier = time() - WEEK_IN_SECONDS;
		update_option(
			GA4_Custom_Dimensions::PROVISIONED_OPTION,
			[
				'property_id'    => 'PROP-CAP',
				'timestamp'      => $earlier,
				'created'        => [ 'ab_test_id', 'ab_variant' ],
				'skipped_exists' => [],
				'errors'         => [],
				'first_seen'     => [
					'ab_test_id' => $earlier,
					'ab_variant' => $earlier,
				],
			]
		);
		$this->mock_admin_api( 'PROP-CAP', [ 'ab_test_id', 'ab_variant' ], 400, 'The maximum number of custom dimensions has been exceeded.' );

		$summary = GA4_Custom_Dimensions::provision();
		$this->assertNotContains( 'ab_test_id', $summary['skipped_exists'], 'The run stopped before the A/B pair.' );
		$this->assertSame(
			[
				'ab_test_id' => $earlier,
				'ab_variant' => $earlier,
			],
			$summary['first_seen']
		);
	}

	/**
	 * A user-scoped dimension with the Test ID's name is not the one reports
	 * query, so it records no first-seen time.
	 */
	public function test_provision_user_scoped_test_id_records_no_first_seen_time() {
		add_filter( 'newspack_ga4_dimensions_ab_testing_enabled', '__return_true' );
		$this->connect_property( 'PROP-USER' );
		$this->configure_newspack_oauth( true );
		delete_option( GA4_Custom_Dimensions::PROVISIONED_OPTION );
		$this->mock_admin_api( 'PROP-USER', [], 200, '', [ 'ab_test_id' ] );

		GA4_Custom_Dimensions::provision();
		$this->assertNull( GA4_Custom_Dimensions::get_first_seen( 'ab_test_id', 'PROP-USER' ) );
	}

	/**
	 * A dimension GA4 already lists, with no earlier time, is first seen now.
	 */
	public function test_provision_listed_dimension_without_a_time_is_first_seen_now() {
		add_filter( 'newspack_ga4_dimensions_ab_testing_enabled', '__return_true' );
		$this->connect_property( 'PROP-NEW' );
		$this->configure_newspack_oauth( true );
		delete_option( GA4_Custom_Dimensions::PROVISIONED_OPTION );
		$this->mock_admin_api( 'PROP-NEW', [ 'ab_test_id' ] );

		$summary = GA4_Custom_Dimensions::provision();
		$this->assertSame( $summary['timestamp'], GA4_Custom_Dimensions::get_first_seen( 'ab_test_id', 'PROP-NEW' ) );
	}

	/**
	 * Once a record has kept first-seen times, a later run keeps the key even
	 * when it is empty and the run looked for no A/B dimension, so no stand-in
	 * time comes back.
	 */
	public function test_provision_without_ab_testing_keeps_an_empty_first_seen_key() {
		add_filter( 'newspack_ga4_dimensions_ab_testing_enabled', '__return_false' );
		$this->connect_property( 'PROP-EMPTY' );
		$this->configure_newspack_oauth( true );
		update_option(
			GA4_Custom_Dimensions::PROVISIONED_OPTION,
			[
				'property_id'    => 'PROP-EMPTY',
				'timestamp'      => time() - WEEK_IN_SECONDS,
				'created'        => [ 'ab_test_id' ],
				'skipped_exists' => [],
				'errors'         => [],
				'first_seen'     => [],
			]
		);
		$this->mock_admin_api( 'PROP-EMPTY', [] );

		GA4_Custom_Dimensions::provision();
		$this->assertNull( GA4_Custom_Dimensions::get_first_seen( 'ab_test_id', 'PROP-EMPTY' ) );
	}

	/**
	 * A run on a site that has turned A/B testing off keeps the times it had.
	 */
	public function test_provision_without_ab_testing_keeps_existing_first_seen_times() {
		add_filter( 'newspack_ga4_dimensions_ab_testing_enabled', '__return_false' );
		$this->connect_property( 'PROP-OFF' );
		$this->configure_newspack_oauth( true );
		$this->mock_admin_api( 'PROP-OFF', [] );
		$earlier = time() - WEEK_IN_SECONDS;
		update_option(
			GA4_Custom_Dimensions::PROVISIONED_OPTION,
			[
				'property_id'    => 'PROP-OFF',
				'timestamp'      => $earlier,
				'created'        => [ 'ab_test_id' ],
				'skipped_exists' => [],
				'errors'         => [],
				'first_seen'     => [ 'ab_test_id' => $earlier ],
			]
		);

		GA4_Custom_Dimensions::provision();
		$this->assertSame( $earlier, GA4_Custom_Dimensions::get_first_seen( 'ab_test_id', 'PROP-OFF' ) );
	}

	/**
	 * Without A/B testing the provisioning record gains no first-seen times.
	 */
	public function test_provision_without_ab_testing_records_no_first_seen_times() {
		add_filter( 'newspack_ga4_dimensions_ab_testing_enabled', '__return_false' );
		$this->connect_property( 'PROP-NOAB' );
		$this->configure_newspack_oauth( true );
		$this->mock_admin_api( 'PROP-NOAB', [] );

		$summary = GA4_Custom_Dimensions::provision();
		$this->assertArrayNotHasKey( 'first_seen', $summary );
	}

	/**
	 * A run with transient create failures (5xx) must not record the schema
	 * fingerprint, so the daily-throttled recheck path reschedules provisioning
	 * instead of treating the property as current.
	 */
	public function test_transient_failure_is_rescheduled_by_recheck() {
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			$this->markTestSkipped( 'ActionScheduler not available.' );
		}

		$this->connect_property( 'PROP-PARTIAL' );
		$this->configure_newspack_oauth( true );
		// Every create fails with a server error.
		$this->mock_admin_api( 'PROP-PARTIAL', [], 500, 'Internal error encountered.' );

		$summary = GA4_Custom_Dimensions::provision();
		$this->assertIsArray( $summary );
		$this->assertNotEmpty( $summary['errors'], 'The run recorded create failures.' );
		$this->assertNull( $summary['schema'], 'A transiently failed run does not record the schema fingerprint.' );

		GA4_Custom_Dimensions::maybe_schedule_recheck();
		$this->assertNotFalse( wp_next_scheduled( GA4_Custom_Dimensions::PROVISION_ACTION ), 'A transiently failed run is rescheduled by the recheck.' );
	}

	/**
	 * A 403 auth failure aborts the create loop after one POST (a broken
	 * connection costs one API call per attempt) but leaves the schema
	 * unrecorded, so the daily recheck keeps probing and a repaired Google
	 * connection self-heals within a day.
	 */
	public function test_auth_failure_aborts_and_is_rescheduled_by_recheck() {
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			$this->markTestSkipped( 'ActionScheduler not available.' );
		}

		$this->connect_property( 'PROP-PERM' );
		$this->configure_newspack_oauth( true );
		$this->mock_admin_api( 'PROP-PERM', [], 403 );

		$summary = GA4_Custom_Dimensions::provision();
		$this->assertIsArray( $summary );
		$this->assertCount( 1, $summary['errors'], 'The loop stops at the first auth failure.' );
		$this->assertSame( 1, $this->count_requests( 'properties/PROP-PERM/customDimensions', 'POST' ), 'No further creates are attempted.' );
		$this->assertNull( $summary['schema'], 'An auth-failed run does not record the schema fingerprint.' );

		wp_clear_scheduled_hook( GA4_Custom_Dimensions::PROVISION_ACTION );
		delete_transient( GA4_Custom_Dimensions::SCHEMA_TRANSIENT );
		GA4_Custom_Dimensions::maybe_schedule_recheck();
		$this->assertNotFalse( wp_next_scheduled( GA4_Custom_Dimensions::PROVISION_ACTION ), 'An auth-failed run is rescheduled by the recheck.' );
	}

	/**
	 * A quota-exhausted create proves the remaining creates would fail the same
	 * way, so the loop aborts after the first failed POST. The dimension cap is
	 * permanent: the fingerprint is recorded and the daily recheck stops
	 * retrying – the monthly recheck remains the self-heal path.
	 */
	public function test_quota_error_aborts_the_create_loop() {
		$this->connect_property( 'PROP-QUOTA' );
		$this->configure_newspack_oauth( true );
		$this->mock_admin_api( 'PROP-QUOTA', [], 429, 'Quota exhausted for CustomDimensions on the property.' );

		$summary = GA4_Custom_Dimensions::provision();
		$this->assertCount( 1, $summary['errors'], 'The loop stops at the first quota failure.' );
		$this->assertSame( 1, $this->count_requests( 'properties/PROP-QUOTA/customDimensions', 'POST' ), 'No further creates are attempted.' );
		$this->assertSame( GA4_Custom_Dimensions::schema_fingerprint(), $summary['schema'], 'Quota exhaustion is permanent; daily retries stop.' );

		wp_clear_scheduled_hook( GA4_Custom_Dimensions::PROVISION_ACTION );
		delete_transient( GA4_Custom_Dimensions::SCHEMA_TRANSIENT );
		GA4_Custom_Dimensions::maybe_schedule_recheck();
		$this->assertFalse( wp_next_scheduled( GA4_Custom_Dimensions::PROVISION_ACTION ), 'A capped property is not retried daily.' );
	}

	/**
	 * A 429 whose quota wording names a rate window is a transient burst, not
	 * the dimension cap: the loop aborts (every remaining create sits inside
	 * the same window) but the schema stays unrecorded, so the daily recheck
	 * reschedules provisioning.
	 */
	public function test_rate_limited_run_is_rescheduled_by_recheck() {
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			$this->markTestSkipped( 'ActionScheduler not available.' );
		}

		$this->connect_property( 'PROP-RATE' );
		$this->configure_newspack_oauth( true );
		$this->mock_admin_api( 'PROP-RATE', [], 429, "Quota exceeded for quota metric 'Requests' and limit 'Requests per minute' of service 'analyticsadmin.googleapis.com'." );

		$summary = GA4_Custom_Dimensions::provision();
		$this->assertCount( 1, $summary['errors'], 'The loop stops at the first rate-limited create.' );
		$this->assertSame( 1, $this->count_requests( 'properties/PROP-RATE/customDimensions', 'POST' ), 'No further creates are attempted inside the window.' );
		$this->assertNull( $summary['schema'], 'A rate-limited run does not record the schema fingerprint.' );

		GA4_Custom_Dimensions::maybe_schedule_recheck();
		$this->assertNotFalse( wp_next_scheduled( GA4_Custom_Dimensions::PROVISION_ACTION ), 'A rate-limited run is rescheduled by the recheck.' );
	}

	/**
	 * A clean run records the schema fingerprint, so the recheck path does not
	 * reschedule provisioning.
	 */
	public function test_clean_run_is_not_rescheduled_by_recheck() {
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			$this->markTestSkipped( 'ActionScheduler not available.' );
		}

		$this->connect_property( 'PROP-OK' );
		$this->configure_newspack_oauth( true );
		$this->mock_admin_api( 'PROP-OK', [] );

		$summary = GA4_Custom_Dimensions::provision();
		$this->assertIsArray( $summary );
		$this->assertSame( [], $summary['errors'] );
		$this->assertSame( GA4_Custom_Dimensions::schema_fingerprint(), $summary['schema'] );

		wp_clear_scheduled_hook( GA4_Custom_Dimensions::PROVISION_ACTION );
		delete_transient( GA4_Custom_Dimensions::SCHEMA_TRANSIENT );
		GA4_Custom_Dimensions::maybe_schedule_recheck();
		$this->assertFalse( wp_next_scheduled( GA4_Custom_Dimensions::PROVISION_ACTION ), 'A clean run is not rescheduled by the recheck.' );
	}

	/**
	 * `Google_OAuth_GA4_Client::build()` returns null when Newspack OAuth is
	 * not configured.
	 */
	public function test_ga4_client_build_returns_null_when_unconfigured() {
		$this->assertNull( Google_OAuth_GA4_Client::build() );
	}

	/**
	 * The client follows pagination when listing custom dimensions.
	 */
	public function test_ga4_client_lists_custom_dimensions_with_pagination() {
		wp_set_current_user( $this->owner_id );
		$this->configure_newspack_oauth( true );

		$page = 0;
		$this->http_routes['properties/PAGED/customDimensions'] = function ( $url, $args ) use ( &$page ) {
			++$page;
			if ( 1 === $page ) {
				return $this->json_response(
					200,
					[
						'customDimensions' => [
							[
								'name'          => 'properties/PAGED/customDimensions/a',
								'parameterName' => 'a',
								'displayName'   => 'A',
								'scope'         => 'EVENT',
							],
						],
						'nextPageToken'    => 'PAGE2',
					]
				);
			}
			return $this->json_response(
				200,
				[
					'customDimensions' => [
						[
							'name'          => 'properties/PAGED/customDimensions/b',
							'parameterName' => 'b',
							'displayName'   => 'B',
							'scope'         => 'EVENT',
						],
					],
				]
			);
		};

		$client = Google_OAuth_GA4_Client::build();
		$this->assertInstanceOf( Google_OAuth_GA4_Client::class, $client );
		$dimensions = $client->list_custom_dimensions( 'PAGED' );
		$this->assertSame( [ 'a', 'b' ], wp_list_pluck( $dimensions, 'parameterName' ) );
		$this->assertSame( 1, $this->count_requests( 'pageToken=PAGE2', 'GET' ), 'The second page is fetched with the page token.' );
	}

	/**
	 * The client posts an EVENT-scoped dimension with the given parameter and
	 * display names.
	 */
	public function test_ga4_client_creates_event_scoped_dimension() {
		wp_set_current_user( $this->owner_id );
		$this->configure_newspack_oauth( true );

		$captured = null;
		$this->http_routes['properties/PROP/customDimensions'] = function ( $url, $args ) use ( &$captured ) {
			$captured = json_decode( $args['body'], true );
			return $this->json_response(
				200,
				[
					'name'          => 'properties/PROP/customDimensions/z',
					'parameterName' => $captured['parameterName'],
					'scope'         => 'EVENT',
				]
			);
		};

		$client = Google_OAuth_GA4_Client::build();
		$client->create_custom_dimension( 'PROP', 'my_param', 'My Param' );
		$this->assertSame(
			[
				'parameterName' => 'my_param',
				'displayName'   => 'My Param',
				'scope'         => 'EVENT',
			],
			$captured
		);
		$this->assertSame( 1, $this->count_requests( 'properties/PROP/customDimensions', 'POST' ) );
	}

	/**
	 * The client throws on a non-2xx Admin API response, including the status
	 * code and the API's error message.
	 */
	public function test_ga4_client_throws_on_api_error() {
		wp_set_current_user( $this->owner_id );
		$this->configure_newspack_oauth( true );
		$this->http_routes['properties/PROP/customDimensions'] = $this->json_response( 403, [ 'error' => [ 'message' => 'Insufficient Permission' ] ] );

		$client = Google_OAuth_GA4_Client::build();
		try {
			$client->list_custom_dimensions( 'PROP' );
			$this->fail( 'Expected a RuntimeException for a 403 response.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( '403', $e->getMessage() );
			$this->assertStringContainsString( 'Insufficient Permission', $e->getMessage() );
		}
	}
}
