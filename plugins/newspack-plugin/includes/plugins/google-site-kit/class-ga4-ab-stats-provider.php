<?php
/**
 * A/B test counts from GA4, through Site Kit.
 *
 * Newspack Campaigns asks one stats provider for raw per-variant counts and
 * computes rates and confidence itself. This provider answers from the GA4
 * Data API, using the events Newspack already sends and the custom
 * dimensions it registers, so a site needs nothing beyond a Site Kit
 * Analytics connection while those dimensions are in place. A test is
 * counted by its Test ID when that dimension was on the property before the
 * test started, and by its prompts otherwise, with a note that the first and
 * last day may include readers from outside the test.
 *
 * @package Newspack
 */

namespace Newspack;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The GA4 stats provider for Campaigns A/B tests.
 *
 * Requests and responses are plain arrays in the Data API's JSON shape. Only
 * the client `GA4_Client` hands in touches Google's classes, which keeps the
 * request builders testable without Site Kit installed and lets a test hand
 * in canned responses.
 */
final class GA4_AB_Stats_Provider implements \Newspack_Popups_AB_Stats_Provider {

	const SLUG                  = 'ga4-site-kit';
	const ROW_LIMIT             = 100;
	const LOGGER_HEADER         = 'NEWSPACK-GA4-AB-STATS';

	/**
	 * Site Kit's Analytics settings option, which holds the property ID and
	 * the module's owner. Read here rather than through
	 * `GA4_Client::get_property_id()`, which returns false when unset, because
	 * this class reports a missing property as an empty string and also reads
	 * the owner.
	 */
	const SITE_KIT_SETTINGS_OPTION = 'googlesitekit_analytics-4_settings';

	const METRIC_READERS = 'totalUsers';
	const METRIC_EVENTS  = 'eventCount';

	/**
	 * The dimensions the requests use. All are GA4 custom dimensions that
	 * `GA4_Custom_Dimensions` registers when the feature that sends them is
	 * on; the parameter names are the ones the tracking code sends. A report
	 * on a dimension the property lacks fails with the API's own message.
	 */
	const DIM_PROMPT      = 'customEvent:newspack_popup_id';
	const PARAM_TEST      = 'ab_test_id';
	const DIM_TEST        = 'customEvent:' . self::PARAM_TEST;
	const DIM_LOGGED_IN   = 'customEvent:logged_in';
	const DIM_ACTION      = 'customEvent:action';
	const DIM_ACTION_TYPE = 'customEvent:action_type';
	const DIM_RECURRENCE  = 'customEvent:recurrence';

	/**
	 * The billing periods a recurring checkout reports as `recurrence`; one-off
	 * purchases report `once`. The subscription goal matches on these rather than
	 * `product_type`, which reads `product` for a variable subscription and
	 * `membership` for one tied to a membership plan. They are listed rather than
	 * excluding `once` so an event with no recurrence value is not counted.
	 */
	const RECURRING_PERIODS = [ 'day', 'week', 'month', 'year' ];

	/**
	 * `logged_in` is sent as the strings `yes` and `no`, see
	 * `GoogleSiteKit::get_custom_event_parameters()`.
	 */
	const LOGGED_IN_VALUE = 'yes';

	const EVENT_PROMPT     = 'np_prompt_interaction';
	const EVENT_REGISTERED = 'np_reader_registered';
	const EVENT_NEWSLETTER = 'np_newsletter_subscribed';
	const EVENT_CHECKOUT   = 'np_modal_checkout_interaction';

	/**
	 * Runs one report: `( string $property_id, array $request )` returning the
	 * response as an array, or a WP_Error. Null means reports go through the
	 * router's client.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $runner;

	/**
	 * Hands a callback an authenticated GA4 client, with the signature of
	 * `GA4_Client::with_client()`.
	 *
	 * @var \Closure
	 */
	private \Closure $router;

	/**
	 * Constructor.
	 *
	 * @param callable|null $runner Report runner; tests inject one.
	 * @param callable|null $router Client router; tests inject one. Defaults to `GA4_Client::with_client()`.
	 */
	public function __construct( ?callable $runner = null, ?callable $router = null ) {
		$this->runner = $runner ? \Closure::fromCallable( $runner ) : null;
		$this->router = $router ? \Closure::fromCallable( $router ) : GA4_Client::with_client( ... );
	}

	/**
	 * Provider slug, as the dashboard reports it.
	 *
	 * @return string
	 */
	public function get_slug(): string {
		return self::SLUG;
	}

	/**
	 * Whether Site Kit can run reports on this site, without calling out.
	 *
	 * @return true|WP_Error
	 */
	public function is_available(): bool|WP_Error {
		if ( null !== $this->runner ) {
			return true;
		}
		if ( ! defined( 'GOOGLESITEKIT_PLUGIN_MAIN_FILE' ) ) {
			return new WP_Error( 'newspack_ga4_ab_stats', __( 'Site Kit is not active.', 'newspack' ) );
		}
		if ( ! self::get_property_id() || ! $this->has_credentials() ) {
			return new WP_Error( 'newspack_ga4_ab_stats', __( 'Connect Google Analytics through Site Kit.', 'newspack' ) );
		}
		return true;
	}

	/**
	 * Per-variant readers and conversions for one test and window.
	 *
	 * Readers are distinct users who saw one of the test's prompts. The
	 * logged-in share comes from a second readers report split on the
	 * `logged_in` dimension. Conversions are distinct users who completed the
	 * goal's event on one of the prompts; a goal that maps to two events sums
	 * two reports, so a reader who completed both is counted twice.
	 *
	 * GA4 withholds rows from a user-count report when they could identify
	 * someone, which on a small site can empty a whole report, and a
	 * conversions report is the smallest. When any report comes back flagged
	 * as subject to thresholding, the whole set is rerun counting events
	 * instead and the result says so in `unit`; the split runs in both modes,
	 * so the logged-in share is never a placeholder. At most eight reports
	 * per test. The flag means rows may have been removed, not that they
	 * were, so a flagged event-count pass keeps what came back and the note
	 * says it may be short; an error here would hide complete counts on a
	 * property that flags every report.
	 *
	 * Every report also matches the Test ID, which a prompt's events carry
	 * only while its test runs. That keeps out a prompt's traffic from before
	 * the test began and the kept version's traffic after it ended, which a
	 * window of whole days can't. The window is in UTC dates and GA4 reads it
	 * in the property's timezone, so it is widened by a day on each side, and
	 * the Test ID does the trimming.
	 *
	 * GA4 matches a custom dimension only on events sent after the dimension
	 * exists, and a property already at its limit of custom dimensions never
	 * gets the Test ID. Matching on it then would drop part of the test's run
	 * without saying so, or fail every report. So unless the provisioning
	 * record shows the dimension on this property before the test started, the
	 * reports match the test's prompts over the unwidened window, as they did
	 * before reports matched the Test ID, and the note says the edge days may
	 * include readers from outside the test. A report GA4 rejects for naming the Test
	 * ID gets the same treatment, once.
	 *
	 * @param array  $test  Test, with `variants` keyed by letter, each carrying a prompt `id`, and `started_at`.
	 * @param string $goal  Conversion goal.
	 * @param string $start Window start, Y-m-d.
	 * @param string $end   Window end, Y-m-d.
	 * @return array|WP_Error
	 */
	public function get_counts( array $test, string $goal, string $start, string $end ): array|WP_Error {
		$property_id = self::get_property_id();
		if ( ! $property_id ) {
			return new WP_Error( 'newspack_ga4_ab_stats', __( 'Connect Google Analytics through Site Kit.', 'newspack' ) );
		}

		$letters  = [];
		$variants = [];
		foreach ( $test['variants'] ?? [] as $letter => $variant ) {
			$variants[ $letter ] = [
				'readers'           => 0,
				'conversions'       => 0,
				'logged_in_readers' => 0,
			];
			if ( ! empty( $variant['id'] ) ) {
				$letters[ (string) $variant['id'] ] = $letter;
			}
		}
		// `variants` stays empty until GA4 returns a row for one of the test's
		// prompts. The dashboard freezes an ended test's first non-empty
		// result, and zeros that only mean no data has arrived yet must not
		// become the final count.
		$result = [
			'unit'     => 'readers',
			'note'     => __( 'Google Analytics updates these counts once a day.', 'newspack' ),
			'variants' => [],
		];
		// Every test the dashboard lists has an ID. A test without one has no
		// record of its own run to count from.
		$test_id = (string) ( $test['test_id'] ?? '' );
		if ( empty( $letters ) || '' === $test_id ) {
			return $result;
		}

		$by_test = self::test_id_covers( $test, $property_id );
		$counted = $by_test
			? $this->run_counts( $property_id, $test_id, $letters, $variants, $goal, ...self::widen_window( $start, $end ) )
			: null;
		if ( $by_test && is_wp_error( $counted ) && str_contains( $counted->get_error_message(), self::PARAM_TEST ) ) {
			Logger::log( 'GA4 rejected the Test ID dimension; counting by prompt: ' . $counted->get_error_message(), self::LOGGER_HEADER );
			$by_test = false;
		}
		if ( ! $by_test ) {
			$counted = $this->run_counts( $property_id, '', $letters, $variants, $goal, ...self::prompt_window( $start, $end ) );
		}
		if ( is_wp_error( $counted ) ) {
			return $counted;
		}
		$result['unit'] = $counted['unit'];
		if ( $counted['flagged'] ) {
			$result['note'] = __( 'Google Analytics updates these counts once a day, and may have left out some low-traffic counts for this test.', 'newspack' );
		}
		if ( ! $by_test ) {
			$result['note'] .= ' ' . __( 'The first and last day may include readers who saw these prompts outside the test.', 'newspack' );
		}
		if ( $counted['seen'] ) {
			$result['variants'] = $counted['variants'];
		}
		return $result;
	}

	/**
	 * Whether the Test ID dimension covers a test's whole run: the provisioning
	 * record shows it on this property no later than the test started.
	 *
	 * @param array  $test        Test, with `started_at` in ISO 8601.
	 * @param string $property_id GA4 property ID.
	 * @return bool
	 */
	private static function test_id_covers( array $test, string $property_id ): bool {
		$started_at = strtotime( (string) ( $test['started_at'] ?? '' ) );
		if ( ! $started_at ) {
			return false;
		}
		$first_seen = GA4_Custom_Dimensions::get_first_seen( self::PARAM_TEST, $property_id );
		return null !== $first_seen && $first_seen <= $started_at;
	}

	/**
	 * Every counting pass a test needs: readers first, then events instead when
	 * GA4 withholds rows.
	 *
	 * @param string $property_id GA4 property ID.
	 * @param string $test_id     Test ID to match, or empty to match the prompts alone.
	 * @param array  $letters     Prompt ID => variant letter.
	 * @param array  $variants    Zero-filled counts per letter.
	 * @param string $goal        Conversion goal.
	 * @param string $start       Window start, Y-m-d.
	 * @param string $end         Window end, Y-m-d, or `today`.
	 * @return array|WP_Error `variants`, `flagged` and `seen` as `count()` returns them, plus `unit`.
	 */
	private function run_counts( string $property_id, string $test_id, array $letters, array $variants, string $goal, string $start, string $end ): array|WP_Error {
		return $this->with_reports(
			function ( callable $run ) use ( $property_id, $test_id, $letters, $variants, $goal, $start, $end ) {
				$counted = $this->count( $run, $property_id, $test_id, $letters, $variants, $goal, $start, $end, self::METRIC_READERS, true );
				$unit    = 'readers';
				if ( null === $counted ) {
					$unit    = 'events';
					$counted = $this->count( $run, $property_id, $test_id, $letters, $variants, $goal, $start, $end, self::METRIC_EVENTS, false );
				}
				if ( is_wp_error( $counted ) ) {
					return $counted;
				}
				$counted['unit'] = $unit;
				return $counted;
			}
		);
	}

	/**
	 * One counting pass in one metric: readers, the logged-in split, then the
	 * goal's conversion reports.
	 *
	 * @param callable $run         Runs one report, as the runner does.
	 * @param string   $property_id GA4 property ID.
	 * @param string   $test_id     Test ID to match, or empty to match the prompts alone.
	 * @param array    $letters     Prompt ID => variant letter.
	 * @param array    $variants    Zero-filled counts per letter.
	 * @param string   $goal        Conversion goal.
	 * @param string   $start       Window start, Y-m-d.
	 * @param string   $end         Window end, Y-m-d, or `today`.
	 * @param string   $metric      METRIC_READERS or METRIC_EVENTS.
	 * @param bool     $stop        Stop at the first report flagged as thresholded and return null.
	 * @return array|WP_Error|null `variants` (counts per letter), `flagged` (any report was subject to thresholding) and `seen` (any report returned a row for one of the prompts).
	 */
	private function count( callable $run, string $property_id, string $test_id, array $letters, array $variants, string $goal, string $start, string $end, string $metric, bool $stop ): array|WP_Error|null {
		$flagged    = false;
		$seen       = false;
		$prompt_ids = array_keys( $letters );
		$requests   = [
			'readers'           => [ self::build_readers_request( $test_id, $prompt_ids, $start, $end, $metric, false ) ],
			'logged_in_readers' => [ self::build_readers_request( $test_id, $prompt_ids, $start, $end, $metric, true ) ],
			'conversions'       => self::build_conversion_requests( $goal, $test_id, $prompt_ids, $start, $end, $metric ),
		];
		foreach ( $requests as $field => $set ) {
			foreach ( $set as $request ) {
				$response = $run( $property_id, $request );
				$response = is_wp_error( $response ) || is_array( $response ) ? $response : [];
				if ( is_wp_error( $response ) ) {
					return $response;
				}
				if ( self::is_thresholded( $response ) ) {
					if ( $stop ) {
						return null;
					}
					$flagged = true;
				}
				$split = 'logged_in_readers' === $field;
				foreach ( self::parse_rows( $response, $split ) as $prompt_id => $row ) {
					if ( isset( $letters[ $prompt_id ] ) ) {
						$seen = true;
						$variants[ $letters[ $prompt_id ] ][ $field ] += $split ? $row['logged_in'] : $row['count'];
					}
				}
			}
		}
		return [
			'variants' => $variants,
			'flagged'  => $flagged,
			'seen'     => $seen,
		];
	}

	/**
	 * The readers report: distinct users who saw one of the prompts while the
	 * test ran, per prompt.
	 *
	 * @param string $test_id         Test ID to match, or empty to match the prompts alone.
	 * @param array  $prompt_ids      Prompt post IDs.
	 * @param string $start           Window start, Y-m-d.
	 * @param string $end             Window end, Y-m-d, or `today`.
	 * @param string $metric          METRIC_READERS or METRIC_EVENTS.
	 * @param bool   $split_logged_in Add the `logged_in` dimension.
	 * @return array
	 */
	public static function build_readers_request( string $test_id, array $prompt_ids, string $start, string $end, string $metric, bool $split_logged_in ): array {
		$dimensions = [ self::DIM_PROMPT ];
		if ( $split_logged_in ) {
			$dimensions[] = self::DIM_LOGGED_IN;
		}
		$filters = [
			self::exact( 'eventName', self::EVENT_PROMPT ),
			self::exact( self::DIM_ACTION, 'seen' ),
			self::in_list( self::DIM_PROMPT, $prompt_ids ),
		];
		if ( '' !== $test_id ) {
			$filters[] = self::exact( self::DIM_TEST, $test_id );
		}
		return self::build_request( $dimensions, $metric, $start, $end, $filters );
	}

	/**
	 * The conversion reports for a goal: distinct users who completed the
	 * goal's event on one of the prompts while the test ran, per prompt.
	 *
	 * A form submission completes as one of three events depending on the
	 * form, so it takes two reports: the registration and newsletter events
	 * share a report, and the checkout form has its own.
	 *
	 * @param string $goal       Conversion goal.
	 * @param string $test_id    Test ID to match, or empty to match the prompts alone.
	 * @param array  $prompt_ids Prompt post IDs.
	 * @param string $start      Window start, Y-m-d.
	 * @param string $end        Window end, Y-m-d, or `today`.
	 * @param string $metric     METRIC_READERS or METRIC_EVENTS.
	 * @return array[] Zero or more requests.
	 */
	public static function build_conversion_requests( string $goal, string $test_id, array $prompt_ids, string $start, string $end, string $metric ): array {
		$checkout_success = [
			self::exact( 'eventName', self::EVENT_CHECKOUT ),
			self::exact( self::DIM_ACTION, 'form_submission_success' ),
		];
		switch ( $goal ) {
			case 'link_click':
				$clauses = [
					[
						self::exact( 'eventName', self::EVENT_PROMPT ),
						self::exact( self::DIM_ACTION, 'clicked' ),
					],
				];
				break;
			case 'form_submission':
				$clauses = [
					[ self::in_list( 'eventName', [ self::EVENT_REGISTERED, self::EVENT_NEWSLETTER ] ) ],
					$checkout_success,
				];
				break;
			case 'donation':
				$clauses = [ array_merge( $checkout_success, [ self::exact( self::DIM_ACTION_TYPE, 'donation' ) ] ) ];
				break;
			case 'subscription':
				$clauses = [
					array_merge(
						$checkout_success,
						[
							self::exact( self::DIM_ACTION_TYPE, 'checkout_button' ),
							self::in_list( self::DIM_RECURRENCE, self::RECURRING_PERIODS ),
						]
					),
				];
				break;
			default:
				return [];
		}
		$requests = [];
		foreach ( $clauses as $filters ) {
			$filters[] = self::in_list( self::DIM_PROMPT, $prompt_ids );
			if ( '' !== $test_id ) {
				$filters[] = self::exact( self::DIM_TEST, $test_id );
			}
			$requests[] = self::build_request( [ self::DIM_PROMPT ], $metric, $start, $end, $filters );
		}
		return $requests;
	}

	/**
	 * Per-prompt totals from a report response.
	 *
	 * @param array $response        The report response as an array.
	 * @param bool  $split_logged_in Whether the rows carry the `logged_in` dimension second.
	 * @return array `[ '<prompt_id>' => [ 'count' => int, 'logged_in' => int ] ]`.
	 */
	public static function parse_rows( array $response, bool $split_logged_in = false ): array {
		$parsed = [];
		foreach ( $response['rows'] ?? [] as $row ) {
			$dimensions = $row['dimensionValues'] ?? [];
			$prompt_id  = (string) ( $dimensions[0]['value'] ?? '' );
			if ( '' === $prompt_id ) {
				continue;
			}
			$count = (int) ( $row['metricValues'][0]['value'] ?? 0 );
			if ( ! isset( $parsed[ $prompt_id ] ) ) {
				$parsed[ $prompt_id ] = [
					'count'     => 0,
					'logged_in' => 0,
				];
			}
			$parsed[ $prompt_id ]['count'] += $count;
			if ( $split_logged_in && self::LOGGED_IN_VALUE === ( $dimensions[1]['value'] ?? '' ) ) {
				$parsed[ $prompt_id ]['logged_in'] += $count;
			}
		}
		return $parsed;
	}

	/**
	 * Whether GA4 withheld rows from a response to protect small user counts.
	 *
	 * @param array $response The report response as an array.
	 * @return bool
	 */
	public static function is_thresholded( array $response ): bool {
		return ! empty( $response['metadata']['subjectToThresholding'] );
	}

	/**
	 * The connected GA4 property ID from Site Kit's settings, or an empty string.
	 *
	 * @return string
	 */
	public static function get_property_id(): string {
		$settings = get_option( self::SITE_KIT_SETTINGS_OPTION, [] );
		return is_array( $settings ) && ! empty( $settings['propertyID'] ) ? (string) $settings['propertyID'] : '';
	}

	/**
	 * Run a test's counting passes with one GA4 client.
	 *
	 * Every report for a test runs inside one call to the router, so the
	 * reports share a client, and when Newspack's own Google connection fails
	 * partway through, the router retries the whole set through Site Kit
	 * rather than mixing counts from two accounts.
	 *
	 * Reads go to the router with `prefer_owner`, so a user who never
	 * connected Site Kit reads with the Analytics owner's token. The router
	 * lends it to every caller, so whoever the dashboard lets view results
	 * reads the same numbers; the dashboard's stats route checks its own
	 * capability before it reaches this provider.
	 *
	 * The router's error names each route it tried, in English and with
	 * Google's raw response, which belongs in the log. The page gets the
	 * sentence Google gave for the last failed report, or a prompt to connect
	 * when no route produced a client at all.
	 *
	 * @param callable $passes Called with a one-report runner; returns the counted result.
	 * @return array|WP_Error
	 */
	private function with_reports( callable $passes ): array|WP_Error {
		if ( $this->runner ) {
			return $passes( $this->runner );
		}
		$reached = false;
		$reason  = '';
		$result  = ( $this->router )(
			function ( $client ) use ( $passes, &$reached, &$reason ) {
				$reached = true;
				return $passes(
					function ( string $property_id, array $request ) use ( $client, &$reason ) {
						try {
							return $client->run_report( $property_id, $request );
						} catch ( \Throwable $e ) {
							$reason = self::reason_from( $e );
							return new WP_Error( 'newspack_ga4_ab_stats', '' !== $reason ? $reason : __( 'Google Analytics did not answer.', 'newspack' ) );
						}
					}
				);
			},
			[
				'require_edit_scope' => false,
				'prefer_owner'       => true,
			]
		);
		if ( ! is_wp_error( $result ) ) {
			return $result;
		}
		Logger::error( 'GA4 reports failed: ' . $result->get_error_message(), self::LOGGER_HEADER );
		if ( ! $reached ) {
			return new WP_Error( 'newspack_ga4_ab_stats', __( 'Connect Google Analytics through Site Kit.', 'newspack' ) );
		}
		return new WP_Error( 'newspack_ga4_ab_stats', '' !== $reason ? $reason : __( 'Google Analytics did not answer.', 'newspack' ) );
	}

	/**
	 * Whether a Site Kit token can run a report for the current user, by the
	 * router's owner-first rule. Reads stored state only, so a site that reads
	 * only through Newspack's own Google connection still needs Site Kit
	 * connected here, as it does for the property ID.
	 *
	 * @return bool
	 */
	private function has_credentials(): bool {
		if ( ! GoogleSiteKit::is_active() ) {
			return false;
		}
		try {
			return self::has_token( GA4_Client::choose_site_kit_user( self::owner_id(), self::has_token( ... ) ) );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * The sentence a failed report leaves for the page.
	 *
	 * Site Kit's Google client throws the raw HTTP error body as the exception
	 * message, pretty-printed JSON whose first line is a brace, so the
	 * `error.message` inside it is what a site administrator can act on.
	 * Newspack's own Google connection throws that same sentence HTML-escaped
	 * behind an `Analytics API error (<code>):` prefix, which is dropped; when
	 * it carries only the HTTP status, there is no sentence. Any other
	 * exception keeps its first line.
	 *
	 * @param \Throwable $e The exception.
	 * @return string Empty when the message carries no sentence.
	 */
	public static function reason_from( \Throwable $e ): string {
		$message = trim( $e->getMessage() );
		if ( '' === $message ) {
			return '';
		}
		$decoded = json_decode( $message, true );
		if ( is_array( $decoded ) ) {
			$reason = $decoded['error']['message'] ?? '';
			return is_string( $reason ) ? trim( $reason ) : '';
		}
		$line = html_entity_decode( trim( strtok( $message, "\n" ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( preg_match( '/^Analytics API error \(\d+\):\s*(.*)$/', $line, $matches ) ) {
			$line = preg_match( '/^HTTP \d+$/', $matches[1] ) ? '' : $matches[1];
		}
		return trim( $line );
	}

	/**
	 * The Analytics module's owner, as Site Kit records it.
	 *
	 * @return int Zero when none is recorded.
	 */
	private static function owner_id(): int {
		$settings = get_option( self::SITE_KIT_SETTINGS_OPTION, [] );
		return is_array( $settings ) && ! empty( $settings['ownerID'] ) ? (int) $settings['ownerID'] : 0;
	}

	/**
	 * Whether a user holds a Site Kit token, read from their user options.
	 *
	 * @param int $user_id User ID; zero for the current user.
	 * @return bool
	 */
	private static function has_token( int $user_id ): bool {
		$context = new \Google\Site_Kit\Context( GOOGLESITEKIT_PLUGIN_MAIN_FILE );
		$token   = new \Google\Site_Kit\Core\Authentication\Token( new \Google\Site_Kit\Core\Storage\User_Options( $context, $user_id ) );
		return (bool) $token->has();
	}

	/**
	 * A report request in the Data API's JSON shape.
	 *
	 * @param string[] $dimensions Dimension names.
	 * @param string   $metric     Metric name.
	 * @param string   $start      Window start, Y-m-d.
	 * @param string   $end        Window end, Y-m-d, or `today`.
	 * @param array[]  $filters    Filter expressions, ANDed.
	 * @return array
	 */
	private static function build_request( array $dimensions, string $metric, string $start, string $end, array $filters ): array {
		return [
			'dimensions'      => array_map( fn( $name ) => [ 'name' => $name ], $dimensions ),
			'metrics'         => [ [ 'name' => $metric ] ],
			'dateRanges'      => [
				[
					'startDate' => $start,
					'endDate'   => $end,
				],
			],
			'dimensionFilter' => [ 'andGroup' => [ 'expressions' => $filters ] ],
			'limit'           => self::ROW_LIMIT,
		];
	}

	/**
	 * The window to ask GA4 for: a day either side of the UTC dates, so that it
	 * covers the test's run in any property timezone. A test ending yesterday or
	 * later in UTC ends the window at `today`, which GA4 reads in the property's
	 * timezone, so the end never falls after the property's today, and nothing
	 * is lost: no event is dated later than that.
	 *
	 * @param string $start Window start, Y-m-d, UTC.
	 * @param string $end   Window end, Y-m-d, UTC.
	 * @return string[] `[ start, end ]`, as GA4 accepts them.
	 */
	public static function widen_window( string $start, string $end ): array {
		$start = gmdate( 'Y-m-d', strtotime( $start . ' -1 day' ) );
		$end   = gmdate( 'Y-m-d', strtotime( $end . ' +1 day' ) );
		return [ $start, $end >= gmdate( 'Y-m-d' ) ? 'today' : $end ];
	}

	/**
	 * The window to ask GA4 for when counting by prompt: the UTC dates as they
	 * are, since nothing trims a wider window, with an end of UTC today or
	 * later read as `today`, as `widen_window()` does.
	 *
	 * @param string $start Window start, Y-m-d, UTC.
	 * @param string $end   Window end, Y-m-d, UTC.
	 * @return string[] `[ start, end ]`, as GA4 accepts them.
	 */
	public static function prompt_window( string $start, string $end ): array {
		return [ $start, $end >= gmdate( 'Y-m-d' ) ? 'today' : $end ];
	}

	/**
	 * An exact-match filter expression.
	 *
	 * @param string $field Dimension name.
	 * @param string $value Value.
	 * @return array
	 */
	private static function exact( string $field, string $value ): array {
		return [
			'filter' => [
				'fieldName'    => $field,
				'stringFilter' => [
					'matchType' => 'EXACT',
					'value'     => $value,
				],
			],
		];
	}

	/**
	 * An in-list filter expression. Values are sent as strings, as GA4 stores them.
	 *
	 * @param string $field  Dimension name.
	 * @param array  $values Values.
	 * @return array
	 */
	private static function in_list( string $field, array $values ): array {
		return [
			'filter' => [
				'fieldName'    => $field,
				'inListFilter' => [ 'values' => array_values( array_map( 'strval', $values ) ) ],
			],
		];
	}
}
