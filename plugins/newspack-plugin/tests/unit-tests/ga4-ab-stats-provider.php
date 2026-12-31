<?php
/**
 * Tests for the GA4 A/B stats provider.
 *
 * @package Newspack\Tests
 */

use Newspack\GA4_AB_Stats_Provider;
use Newspack\GoogleSiteKit;

require_once __DIR__ . '/../mocks/newspack-popups-ab-stats-provider-mock.php';
require_once dirname( __DIR__, 2 ) . '/includes/plugins/google-site-kit/class-ga4-ab-stats-provider.php';

/**
 * GA4 A/B stats provider: request builders, response parsing, and the
 * per-variant totals, with the report runner injected.
 *
 * @group ga4-ab-stats
 */
class Newspack_Test_GA4_AB_Stats_Provider extends WP_UnitTestCase {

	const START = '2026-10-01';
	const END   = '2026-10-28';

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'googlesitekit_analytics-4_settings', [ 'propertyID' => '123456' ] );
	}

	/**
	 * A Data API response, as the runner hands it back.
	 *
	 * @param array $rows        `[ [ dimension values..., metric value ], ... ]`.
	 * @param bool  $thresholded Whether GA4 withheld rows.
	 * @return array
	 */
	private function response( array $rows, $thresholded = false ) {
		return [
			'rows'     => array_map(
				function ( $row ) {
					$metric = array_pop( $row );
					return [
						'dimensionValues' => array_map( fn( $v ) => [ 'value' => (string) $v ], $row ),
						'metricValues'    => [ [ 'value' => (string) $metric ] ],
					];
				},
				$rows
			),
			'metadata' => [ 'subjectToThresholding' => $thresholded ],
		];
	}

	/**
	 * A two-arm test as the dashboard passes it.
	 */
	private function fixture_test() {
		return [
			'test_id'  => 't',
			'goal'     => 'link_click',
			'variants' => [
				'a' => [
					'id'     => 12,
					'title'  => 'A',
					'status' => 'publish',
				],
				'b' => [
					'id'     => 13,
					'title'  => 'B',
					'status' => 'publish',
				],
			],
		];
	}

	/**
	 * Every filter clause in a request, flattened to `[ field, matchType|in, value(s) ]`.
	 *
	 * @param array $request Request.
	 * @return array
	 */
	private function clauses( array $request ) {
		$out = [];
		foreach ( $request['dimensionFilter']['andGroup']['expressions'] as $expression ) {
			$filter = $expression['filter'];
			if ( isset( $filter['stringFilter'] ) ) {
				$out[] = [ $filter['fieldName'], $filter['stringFilter']['matchType'], $filter['stringFilter']['value'] ];
			} else {
				$out[] = [ $filter['fieldName'], 'in', $filter['inListFilter']['values'] ];
			}
		}
		return $out;
	}

	/**
	 * The readers request counts distinct users who saw one of the prompts.
	 */
	public function test_readers_request_filters_seen_events_for_the_prompts() {
		$request = GA4_AB_Stats_Provider::build_readers_request( 't', [ 12, 13 ], self::START, self::END, 'totalUsers', false );
		$this->assertSame( [ [ 'name' => 'customEvent:newspack_popup_id' ] ], $request['dimensions'] );
		$this->assertSame( [ [ 'name' => 'totalUsers' ] ], $request['metrics'] );
		$this->assertSame(
			[
				[
					'startDate' => self::START,
					'endDate'   => self::END,
				],
			],
			$request['dateRanges']
		);
		$this->assertSame( 100, $request['limit'] );
		$this->assertSame(
			[
				[ 'eventName', 'EXACT', 'np_prompt_interaction' ],
				[ 'customEvent:action', 'EXACT', 'seen' ],
				[ 'customEvent:newspack_popup_id', 'in', [ '12', '13' ] ],
				[ 'customEvent:ab_test_id', 'EXACT', 't' ],
			],
			$this->clauses( $request )
		);

		$split = GA4_AB_Stats_Provider::build_readers_request( 't', [ 12 ], self::START, self::END, 'eventCount', true );
		$this->assertSame( [ [ 'name' => 'customEvent:newspack_popup_id' ], [ 'name' => 'customEvent:logged_in' ] ], $split['dimensions'] );
		$this->assertSame( [ [ 'name' => 'eventCount' ] ], $split['metrics'] );
	}

	/**
	 * One conversion request per goal, two for form submissions, none without a goal.
	 */
	public function test_conversion_requests_per_goal() {
		$build = fn( $goal ) => GA4_AB_Stats_Provider::build_conversion_requests( $goal, 't', [ 12 ], self::START, self::END, 'totalUsers' );

		$this->assertCount( 0, $build( '' ) );
		$this->assertCount( 1, $build( 'link_click' ) );
		$this->assertCount( 2, $build( 'form_submission' ) );
		$this->assertCount( 1, $build( 'donation' ) );
		$this->assertCount( 1, $build( 'subscription' ) );

		$this->assertSame(
			[
				[ 'eventName', 'EXACT', 'np_prompt_interaction' ],
				[ 'customEvent:action', 'EXACT', 'clicked' ],
				[ 'customEvent:newspack_popup_id', 'in', [ '12' ] ],
				[ 'customEvent:ab_test_id', 'EXACT', 't' ],
			],
			$this->clauses( $build( 'link_click' )[0] )
		);
		$forms = $build( 'form_submission' );
		$this->assertSame( [ 'eventName', 'in', [ 'np_reader_registered', 'np_newsletter_subscribed' ] ], $this->clauses( $forms[0] )[0] );
		$this->assertSame(
			[
				[ 'eventName', 'EXACT', 'np_modal_checkout_interaction' ],
				[ 'customEvent:action', 'EXACT', 'form_submission_success' ],
				[ 'customEvent:newspack_popup_id', 'in', [ '12' ] ],
				[ 'customEvent:ab_test_id', 'EXACT', 't' ],
			],
			$this->clauses( $forms[1] )
		);
		$this->assertContains( [ 'customEvent:action_type', 'EXACT', 'donation' ], $this->clauses( $build( 'donation' )[0] ) );
		$subscription = $this->clauses( $build( 'subscription' )[0] );
		$this->assertContains( [ 'customEvent:action_type', 'EXACT', 'checkout_button' ], $subscription );
		$this->assertContains( [ 'customEvent:recurrence', 'in', [ 'day', 'week', 'month', 'year' ] ], $subscription );
		$this->assertNotContains( 'customEvent:product_type', array_column( $subscription, 0 ) );
		foreach ( $build( 'form_submission' ) as $request ) {
			$this->assertSame( [ [ 'name' => 'customEvent:newspack_popup_id' ] ], $request['dimensions'] );
		}
		foreach ( [ 'link_click', 'form_submission', 'donation', 'subscription' ] as $goal ) {
			foreach ( $build( $goal ) as $request ) {
				$this->assertContains( [ 'customEvent:ab_test_id', 'EXACT', 't' ], $this->clauses( $request ), $goal );
			}
		}
	}

	/**
	 * The window gains a day on each side, and a test ending yesterday or later ends it at GA4's `today`.
	 */
	public function test_window_is_widened_a_day_each_side() {
		$this->assertSame( [ '2026-09-30', '2026-10-29' ], GA4_AB_Stats_Provider::widen_window( self::START, self::END ) );
		$this->assertSame( [ '2024-12-31', '2026-01-01' ], GA4_AB_Stats_Provider::widen_window( '2025-01-01', '2025-12-31' ) );

		$today        = gmdate( 'Y-m-d' );
		$yesterday    = gmdate( 'Y-m-d', strtotime( '-1 day' ) );
		$two_days_ago = gmdate( 'Y-m-d', strtotime( '-2 days' ) );
		$this->assertSame( 'today', GA4_AB_Stats_Provider::widen_window( self::START, $today )[1] );
		$this->assertSame( 'today', GA4_AB_Stats_Provider::widen_window( self::START, $yesterday )[1] );
		$this->assertSame( $yesterday, GA4_AB_Stats_Provider::widen_window( self::START, $two_days_ago )[1] );
	}

	/**
	 * With the logged-in split, every row counts and the `yes` rows also count as logged in.
	 */
	public function test_parse_rows_sums_the_logged_in_split() {
		$parsed = GA4_AB_Stats_Provider::parse_rows( $this->response( [ [ 12, 'yes', 40 ], [ 12, 'no', 60 ], [ 13, 'no', 7 ] ] ), true );
		$this->assertSame(
			[
				'12' => [
					'count'     => 100,
					'logged_in' => 40,
				],
				'13' => [
					'count'     => 7,
					'logged_in' => 0,
				],
			],
			$parsed
		);
		$this->assertSame(
			[
				'12' => [
					'count'     => 100,
					'logged_in' => 0,
				],
			],
			GA4_AB_Stats_Provider::parse_rows( $this->response( [ [ 12, 100 ] ] ) )
		);
		$this->assertSame( [], GA4_AB_Stats_Provider::parse_rows( [] ) );
		$this->assertFalse( GA4_AB_Stats_Provider::is_thresholded( $this->response( [] ) ) );
		$this->assertTrue( GA4_AB_Stats_Provider::is_thresholded( $this->response( [], true ) ) );
	}

	/**
	 * Counts land on the variant whose prompt produced them, and a variant with no rows reads zero.
	 */
	public function test_get_counts_maps_prompts_to_variants_and_zero_fills() {
		$responses = [
			$this->response( [ [ 12, 100 ] ] ),
			$this->response( [ [ 12, 'yes', 40 ], [ 12, 'no', 60 ] ] ),
			$this->response( [ [ 12, 5 ] ] ),
		];
		$seen      = [];
		$provider  = new GA4_AB_Stats_Provider(
			function ( $property_id, $request ) use ( &$responses, &$seen ) {
				$seen[] = [ $property_id, $request['metrics'][0]['name'] ];
				return array_shift( $responses );
			}
		);
		$this->assertSame( 'ga4-site-kit', $provider->get_slug() );
		$this->assertTrue( $provider->is_available() );

		$counts = $provider->get_counts( $this->fixture_test(), 'link_click', self::START, self::END );
		$this->assertSame( 'readers', $counts['unit'] );
		$this->assertSame(
			[
				'a' => [
					'readers'           => 100,
					'conversions'       => 5,
					'logged_in_readers' => 40,
				],
				'b' => [
					'readers'           => 0,
					'conversions'       => 0,
					'logged_in_readers' => 0,
				],
			],
			$counts['variants']
		);
		$this->assertIsString( $counts['note'] );
		$this->assertSame( [ '123456', 'totalUsers' ], $seen[0] );
	}

	/**
	 * A form-submission test needs two conversion reports, so four reports in all when nothing is withheld.
	 */
	public function test_form_submission_runs_four_reports_when_nothing_is_withheld() {
		$calls    = 0;
		$provider = new GA4_AB_Stats_Provider(
			function () use ( &$calls ) {
				++$calls;
				return $this->response( [] );
			}
		);
		$counts   = $provider->get_counts( $this->fixture_test(), 'form_submission', self::START, self::END );
		$this->assertSame( 4, $calls );
		$this->assertSame( [], $counts['variants'] );
	}

	/**
	 * Every report get_counts runs matches the test's own ID over the widened window.
	 */
	public function test_every_report_matches_the_test_id_over_the_widened_window() {
		$requests = [];
		$provider = new GA4_AB_Stats_Provider(
			function ( $property_id, $request ) use ( &$requests ) {
				$requests[] = $request;
				return $this->response( [] );
			}
		);
		$provider->get_counts( $this->fixture_test(), 'form_submission', self::START, self::END );
		$this->assertCount( 4, $requests );
		foreach ( $requests as $request ) {
			$this->assertContains( [ 'customEvent:ab_test_id', 'EXACT', 't' ], $this->clauses( $request ) );
			$this->assertSame(
				[
					[
						'startDate' => '2026-09-30',
						'endDate'   => '2026-10-29',
					],
				],
				$request['dateRanges']
			);
		}
	}

	/**
	 * A test without an ID runs no reports, since they would count traffic from outside it.
	 */
	public function test_a_test_without_an_id_runs_no_reports() {
		$calls    = 0;
		$provider = new GA4_AB_Stats_Provider(
			function () use ( &$calls ) {
				++$calls;
				return $this->response( [ [ 12, 100 ] ] );
			}
		);
		$test = $this->fixture_test();
		unset( $test['test_id'] );
		$counts = $provider->get_counts( $test, 'link_click', self::START, self::END );
		$this->assertSame( 0, $calls );
		$this->assertSame( [], $counts['variants'] );
	}

	/**
	 * With no row for any of the test's prompts in any report, the result has no
	 * variants, so the dashboard never freezes zeros that only mean no data yet.
	 */
	public function test_no_matching_rows_leaves_variants_empty() {
		$provider = new GA4_AB_Stats_Provider( fn() => $this->response( [ [ 99, 50 ] ] ) );
		$counts   = $provider->get_counts( $this->fixture_test(), 'link_click', self::START, self::END );
		$this->assertSame( 'readers', $counts['unit'] );
		$this->assertSame( [], $counts['variants'] );

		$test = $this->fixture_test();
		unset( $test['variants']['a']['id'], $test['variants']['b']['id'] );
		$this->assertSame( [], $provider->get_counts( $test, 'link_click', self::START, self::END )['variants'] );
	}

	/**
	 * A row seen only in the event-count pass still counts as data.
	 */
	public function test_rows_seen_after_an_event_count_fallback_are_kept() {
		$calls    = 0;
		$provider = new GA4_AB_Stats_Provider(
			function () use ( &$calls ) {
				return 1 === ++$calls ? $this->response( [], true ) : $this->response( [ [ 13, 2 ] ] );
			}
		);
		$counts   = $provider->get_counts( $this->fixture_test(), 'link_click', self::START, self::END );
		$this->assertSame( 'events', $counts['unit'] );
		$this->assertSame( 2, $counts['variants']['b']['readers'] );
		$this->assertSame( 0, $counts['variants']['a']['readers'] );
	}

	/**
	 * A runner error comes back as the WP_Error the dashboard shows.
	 */
	public function test_runner_error_is_returned_as_wp_error() {
		$provider = new GA4_AB_Stats_Provider( fn() => new WP_Error( 'ga4', 'Quota exceeded.' ) );
		$result   = $provider->get_counts( $this->fixture_test(), 'link_click', self::START, self::END );
		$this->assertWPError( $result );
		$this->assertSame( 'Quota exceeded.', $result->get_error_message() );
	}

	/**
	 * Without Site Kit there is no runner, and the provider says so without calling out.
	 */
	public function test_unavailable_without_site_kit() {
		if ( defined( 'GOOGLESITEKIT_PLUGIN_MAIN_FILE' ) ) {
			$this->markTestSkipped( 'Only meaningful with Site Kit absent.' );
		}
		$provider  = new GA4_AB_Stats_Provider();
		$available = $provider->is_available();
		$this->assertWPError( $available );
		$this->assertSame( 'Site Kit is not active.', $available->get_error_message() );
		$this->assertWPError( $provider->get_counts( $this->fixture_test(), 'link_click', self::START, self::END ) );
	}

	/**
	 * When GA4 withholds reader rows, every report is rerun as event counts, the split included.
	 */
	public function test_thresholded_readers_fall_back_to_event_counts() {
		$responses = [
			$this->response( [ [ 12, 3 ] ], true ),
			$this->response( [ [ 12, 250 ], [ 13, 240 ] ] ),
			$this->response( [ [ 12, 'yes', 100 ], [ 12, 'no', 150 ], [ 13, 'no', 240 ] ] ),
			$this->response( [ [ 12, 10 ], [ 13, 12 ] ] ),
		];
		$metrics   = [];
		$provider  = new GA4_AB_Stats_Provider(
			function ( $property_id, $request ) use ( &$responses, &$metrics ) {
				$metrics[] = $request['metrics'][0]['name'];
				return array_shift( $responses );
			}
		);
		$counts    = $provider->get_counts( $this->fixture_test(), 'link_click', self::START, self::END );
		$this->assertSame( [ 'totalUsers', 'eventCount', 'eventCount', 'eventCount' ], $metrics );
		$this->assertSame( 'events', $counts['unit'] );
		$this->assertSame( 250, $counts['variants']['a']['readers'] );
		$this->assertSame( 240, $counts['variants']['b']['readers'] );
		$this->assertSame( 12, $counts['variants']['b']['conversions'] );
		$this->assertSame( 100, $counts['variants']['a']['logged_in_readers'] );
		$this->assertSame( 0, $counts['variants']['b']['logged_in_readers'] );
	}

	/**
	 * A withheld conversions report also switches the whole test to event counts, so a
	 * small arm never reads as zero conversions against a counted one.
	 */
	public function test_thresholded_conversions_rerun_everything_as_events() {
		$responses = [
			$this->response( [ [ 12, 100 ], [ 13, 90 ] ] ),
			$this->response( [ [ 12, 'yes', 40 ], [ 13, 'yes', 30 ] ] ),
			$this->response( [ [ 12, 5 ] ], true ),
			$this->response( [ [ 12, 300 ], [ 13, 280 ] ] ),
			$this->response( [ [ 12, 'yes', 120 ] ] ),
			$this->response( [ [ 12, 9 ], [ 13, 7 ] ] ),
		];
		$metrics   = [];
		$provider  = new GA4_AB_Stats_Provider(
			function ( $property_id, $request ) use ( &$responses, &$metrics ) {
				$metrics[] = $request['metrics'][0]['name'];
				return array_shift( $responses );
			}
		);
		$counts    = $provider->get_counts( $this->fixture_test(), 'link_click', self::START, self::END );
		$this->assertSame( [ 'totalUsers', 'totalUsers', 'totalUsers', 'eventCount', 'eventCount', 'eventCount' ], $metrics );
		$this->assertSame( 'events', $counts['unit'] );
		$this->assertSame( 280, $counts['variants']['b']['readers'] );
		$this->assertSame( 7, $counts['variants']['b']['conversions'] );
		$this->assertSame( 120, $counts['variants']['a']['logged_in_readers'] );
	}

	/**
	 * The widest case: a form-submission test whose last conversion report is withheld runs
	 * its four reports, then all four again as event counts.
	 */
	public function test_form_submission_with_a_late_withheld_report_is_eight_reports() {
		$calls    = 0;
		$provider = new GA4_AB_Stats_Provider(
			function () use ( &$calls ) {
				++$calls;
				return $this->response( [], 4 === $calls );
			}
		);
		$counts   = $provider->get_counts( $this->fixture_test(), 'form_submission', self::START, self::END );
		$this->assertSame( 8, $calls );
		$this->assertSame( 'events', $counts['unit'] );
	}

	/**
	 * GA4 flags a report as subject to thresholding even when nothing was removed from it,
	 * so a flagged event-count pass keeps its rows and the note says they may be short.
	 */
	public function test_flagged_event_counts_keep_their_rows_and_say_so() {
		$responses = [
			$this->response( [ [ 12, 3 ] ], true ),
			$this->response( [ [ 12, 250 ], [ 13, 240 ] ], true ),
			$this->response( [ [ 12, 'yes', 100 ], [ 13, 'no', 240 ] ], true ),
			$this->response( [ [ 12, 10 ], [ 13, 12 ] ], true ),
		];
		$calls     = 0;
		$provider  = new GA4_AB_Stats_Provider(
			function () use ( &$responses, &$calls ) {
				++$calls;
				return array_shift( $responses );
			}
		);
		$counts    = $provider->get_counts( $this->fixture_test(), 'link_click', self::START, self::END );
		$this->assertSame( 4, $calls );
		$this->assertSame( 'events', $counts['unit'] );
		$this->assertSame( 250, $counts['variants']['a']['readers'] );
		$this->assertSame( 240, $counts['variants']['b']['readers'] );
		$this->assertSame( 100, $counts['variants']['a']['logged_in_readers'] );
		$this->assertSame( 12, $counts['variants']['b']['conversions'] );
		$this->assertStringContainsString( 'may have left out', $counts['note'] );
	}

	/**
	 * An unflagged pass carries only the daily-update note.
	 */
	public function test_unflagged_counts_carry_the_plain_note() {
		$provider = new GA4_AB_Stats_Provider( fn() => $this->response( [ [ 12, 3 ] ] ) );
		$counts   = $provider->get_counts( $this->fixture_test(), 'link_click', self::START, self::END );
		$this->assertSame( 'Google Analytics updates these counts once a day.', $counts['note'] );
	}

	/**
	 * A GA4 client whose run_report() answers from a callback.
	 *
	 * @param callable $answer Called with `( $property_id, $request )`.
	 * @return object
	 */
	private function client( callable $answer ) {
		return new class( $answer ) {
			/**
			 * Answer callback.
			 *
			 * @var callable
			 */
			private $answer;

			/**
			 * Constructor.
			 *
			 * @param callable $answer Answer callback.
			 */
			public function __construct( callable $answer ) {
				$this->answer = $answer;
			}

			/**
			 * Run one report.
			 *
			 * @param string $property_id Property ID.
			 * @param array  $request     Request.
			 * @return array
			 */
			public function run_report( $property_id, $request ) {
				return ( $this->answer )( $property_id, $request );
			}
		};
	}

	/**
	 * Without an injected runner, every report goes through one router call that asks for a read with the owner's token.
	 */
	public function test_reports_run_through_one_owner_first_read_call() {
		$calls    = [];
		$reports  = 0;
		$client   = $this->client(
			function () use ( &$reports ) {
				++$reports;
				return $this->response( [ [ 12, 7 ] ] );
			}
		);
		$provider = new GA4_AB_Stats_Provider(
			null,
			function ( $callback, $args ) use ( &$calls, $client ) {
				$calls[] = $args;
				return $callback( $client, 'sitekit' );
			}
		);
		$counts   = $provider->get_counts( $this->fixture_test(), 'link_click', self::START, self::END );
		$this->assertSame(
			[
				[
					'require_edit_scope' => false,
					'prefer_owner'       => true,
				],
			],
			$calls
		);
		$this->assertSame( 3, $reports );
		$this->assertSame( 7, $counts['variants']['a']['readers'] );
	}

	/**
	 * When the first route fails partway, the router's retry recounts everything, so no count mixes two accounts.
	 */
	public function test_a_retried_route_recounts_every_report() {
		$reports  = 0;
		$failing  = $this->client(
			function () use ( &$reports ) {
				if ( 2 === ++$reports ) {
					throw new \Exception( 'Quota exceeded.' );
				}
				return $this->response( [ [ 12, 999 ] ] );
			}
		);
		$working  = $this->client( fn() => $this->response( [ [ 12, 4 ] ] ) );
		$provider = new GA4_AB_Stats_Provider(
			null,
			function ( $callback ) use ( $failing, $working ) {
				$result = $callback( $failing, 'newspack' );
				return is_wp_error( $result ) ? $callback( $working, 'sitekit' ) : $result;
			}
		);
		$counts   = $provider->get_counts( $this->fixture_test(), 'link_click', self::START, self::END );
		$this->assertSame( 4, $counts['variants']['a']['readers'] );
		$this->assertSame( 4, $counts['variants']['a']['conversions'] );
	}

	/**
	 * A router that never produced a client asks the publisher to connect, not to read the router's route list.
	 */
	public function test_no_client_asks_to_connect() {
		$provider = new GA4_AB_Stats_Provider( null, fn() => new WP_Error( 'newspack_ga4_client', 'No user context available to authenticate GA4 API calls.' ) );
		$result   = $provider->get_counts( $this->fixture_test(), 'link_click', self::START, self::END );
		$this->assertWPError( $result );
		$this->assertSame( 'Connect Google Analytics through Site Kit.', $result->get_error_message() );
	}

	/**
	 * A failed report shows Google's own sentence, not the router's English route list or the raw body.
	 */
	public function test_a_failed_report_shows_googles_sentence() {
		$body     = "{\n  \"error\": {\n    \"code\": 403,\n    \"message\": \"User does not have sufficient permissions for this property.\"\n  }\n}";
		$client   = $this->client(
			function () use ( $body ) {
				throw new \Exception( $body ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		);
		$provider = new GA4_AB_Stats_Provider(
			null,
			function ( $callback ) use ( $client ) {
				$callback( $client, 'sitekit' );
				return new WP_Error( 'newspack_ga4_client', 'Could not reach the GA4 API. Tried: Newspack OAuth – not configured; Site Kit – raw.' );
			}
		);
		$result   = $provider->get_counts( $this->fixture_test(), 'link_click', self::START, self::END );
		$this->assertWPError( $result );
		$this->assertSame( 'User does not have sufficient permissions for this property.', $result->get_error_message() );
	}

	/**
	 * A Data API error body is reduced to its message; a plain exception keeps its first line.
	 */
	public function test_api_error_body_is_reduced_to_its_message() {
		$body = "{\n  \"error\": {\n    \"code\": 400,\n    \"message\": \"Field customEvent:product_type is not a valid dimension.\",\n    \"status\": \"INVALID_ARGUMENT\"\n  }\n}";
		$this->assertSame( 'Field customEvent:product_type is not a valid dimension.', GA4_AB_Stats_Provider::reason_from( new \Exception( $body ) ) );
		$this->assertSame( 'Token has been expired or revoked.', GA4_AB_Stats_Provider::reason_from( new \RuntimeException( "Token has been expired or revoked.\nTrace: here" ) ) );
		$this->assertSame( '', GA4_AB_Stats_Provider::reason_from( new \Exception( '{"error":{"code":500}}' ) ) );
		$this->assertSame( '', GA4_AB_Stats_Provider::reason_from( new \Exception( '' ) ) );
	}

	/**
	 * Newspack's own Google connection escapes the sentence and prefixes it with
	 * the status; the page gets the sentence alone, and nothing for a bare status.
	 */
	public function test_newspack_connection_error_is_reduced_to_its_sentence() {
		$escaped = esc_html( "Analytics API error (403): User doesn't have permission for property \"123\"." );
		$this->assertSame( 'User doesn\'t have permission for property "123".', GA4_AB_Stats_Provider::reason_from( new \RuntimeException( $escaped ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		$this->assertSame( '', GA4_AB_Stats_Provider::reason_from( new \RuntimeException( 'Analytics API error (500): HTTP 500' ) ) );
	}

	/**
	 * The Site Kit integration registers the provider on the Campaigns filter and defers to one already there.
	 */
	public function test_filter_supplies_the_provider() {
		$this->assertNotFalse( has_filter( 'newspack_popups_ab_stats_provider', [ GoogleSiteKit::class, 'supply_ab_stats_provider' ] ) );
		$this->assertInstanceOf( GA4_AB_Stats_Provider::class, GoogleSiteKit::supply_ab_stats_provider( null ) );
		$existing = new GA4_AB_Stats_Provider( fn() => [] );
		$this->assertSame( $existing, GoogleSiteKit::supply_ab_stats_provider( $existing ) );
	}

	/**
	 * Without a GA4 property in Site Kit's settings there is nothing to query.
	 */
	public function test_missing_property_is_an_error() {
		delete_option( 'googlesitekit_analytics-4_settings' );
		$provider = new GA4_AB_Stats_Provider( fn() => $this->response( [] ) );
		$this->assertWPError( $provider->get_counts( $this->fixture_test(), '', self::START, self::END ) );
	}
}
