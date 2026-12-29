<?php
/**
 * Tests the CSV export request handlers (AJAX step + file download).
 *
 * @package Newspack\Tests
 */

use Newspack\Capabilities;
use Newspack\CSV_Exports;
use Newspack\Readers_CSV_Exporter;

require_once dirname( __DIR__, 2 ) . '/mocks/wc-mocks.php';

/**
 * These two handlers carry the whole authorization story for a PII export, so
 * they are exercised directly rather than through their helpers: nonce
 * verification, the per-type capability re-check on download, the filename ↔
 * type binding, and the expired-file response.
 *
 * @group csv-export
 */
class Newspack_Test_CSV_Export_Handlers extends WP_UnitTestCase {

	/**
	 * Message passed to the last intercepted wp_die().
	 *
	 * @var string
	 */
	private $die_message = '';

	/**
	 * HTTP status passed to the last intercepted wp_die().
	 *
	 * @var int
	 */
	private $die_status = 0;

	/**
	 * Reset the WCS mock fixtures the exporter pages over, and intercept
	 * wp_die() so the handlers' bail-out paths are assertable.
	 */
	public function set_up() {
		parent::set_up();
		// Other suites populate these globals and don't clear them, so the
		// result set an export sees here would otherwise depend on file order.
		global $subscriptions_database, $wcs_mock_hpos_enabled;
		$subscriptions_database = [];
		$wcs_mock_hpos_enabled  = false;
		unset( $GLOBALS['wcs_mock_orders_with_meta_query_result'] );
		add_filter( 'wp_die_handler', [ $this, 'get_die_handler' ] );
		add_filter( 'wp_die_ajax_handler', [ $this, 'get_die_handler' ] );
	}

	/**
	 * Clean up the request superglobals, filters and staged export files.
	 */
	public function tear_down() {
		remove_filter( 'wp_die_handler', [ $this, 'get_die_handler' ] );
		remove_filter( 'wp_die_ajax_handler', [ $this, 'get_die_handler' ] );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_all_filters( 'woocommerce_newspack_subscriptions_export_batch_limit' );
		newspack_test_remove_export_files();
		$_GET     = [];
		$_POST    = [];
		$_REQUEST = [];
		parent::tear_down();
	}

	/**
	 * Filter callback returning the recording die handler.
	 *
	 * @return callable
	 */
	public function get_die_handler() {
		return [ $this, 'record_die' ];
	}

	/**
	 * Record a wp_die() call and abort the handler under test.
	 *
	 * @param string|WP_Error $message Die message.
	 * @param string          $title   Die title.
	 * @param array|int       $args    Die args, or a bare status code.
	 * @throws WPDieException Always, to unwind the handler as wp_die() would.
	 */
	public function record_die( $message, $title = '', $args = [] ) {
		$this->die_message = is_scalar( $message ) ? (string) $message : '';
		$response          = is_array( $args ) ? ( $args['response'] ?? 0 ) : $args;
		$this->die_status  = is_numeric( $response ) ? (int) $response : 0;
		throw new WPDieException( $this->die_message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}

	/**
	 * Assert that a callback bails out via wp_die() with a given status and message.
	 *
	 * @param int      $status   Expected HTTP status.
	 * @param string   $needle   Expected substring of the die message.
	 * @param callable $callback The handler invocation.
	 */
	private function assert_dies_with( $status, $needle, callable $callback ) {
		$this->die_message = '';
		$this->die_status  = 0;
		try {
			$callback();
		} catch ( WPDieException $e ) {
			$this->assertSame( $status, $this->die_status, "Died with: {$this->die_message}" );
			$this->assertStringContainsString( $needle, $this->die_message );
			return;
		}
		$this->fail( 'The handler was expected to bail out via wp_die().' );
	}

	/**
	 * Run an AJAX handler and return the decoded JSON response.
	 *
	 * @param callable $handler The handler.
	 * @return array|null
	 */
	private function run_ajax( callable $handler ) {
		add_filter( 'wp_doing_ajax', '__return_true' );
		ob_start();
		try {
			$handler();
		} catch ( WPDieException $e ) {
			// wp_send_json_*() ends with wp_die(); the payload is already echoed.
			unset( $e );
		}
		return json_decode( ob_get_clean(), true );
	}

	/**
	 * Run ajax_export() and return the decoded JSON response.
	 *
	 * @return array|null
	 */
	private function run_ajax_export() {
		return $this->run_ajax( [ CSV_Exports::class, 'ajax_export' ] );
	}

	/**
	 * Send the stop request as admin-ajax.php does, and return the decoded JSON response.
	 *
	 * @return array|null
	 */
	private function run_ajax_stop_export() {
		return $this->run_ajax( fn() => do_action( 'wp_ajax_' . CSV_Exports::STOP_AJAX_ACTION ) );
	}

	/**
	 * Run ajax_refresh_meta_keys() and return the decoded JSON response.
	 *
	 * @return array|null
	 */
	private function run_ajax_refresh_meta_keys() {
		return $this->run_ajax( [ CSV_Exports::class, 'ajax_refresh_meta_keys' ] );
	}

	/**
	 * Log in as an administrator who can run the subscriptions export.
	 *
	 * @return int User ID.
	 */
	private function login_as_export_capable_admin() {
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $user_id );
		// manage_woocommerce is granted by WooCommerce, which isn't loaded here.
		wp_get_current_user()->add_cap( 'manage_woocommerce' );
		return $user_id;
	}

	/**
	 * Supply what the Readers export needs and the test env lacks: the
	 * WooCommerce class and the content gates feature.
	 *
	 * Neither can be undone in this process, so only tests that run in a
	 * separate process call this.
	 */
	private function stub_readers_export_requirements() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			eval( 'class WooCommerce {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test-only stub, isolated to a separate process.
		}
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
	}

	/**
	 * Seed an AJAX export step request.
	 *
	 * @param int    $step     Step number.
	 * @param string $filename Filename to echo back, if any.
	 * @param string $type     Export type.
	 */
	private function seed_ajax_request( $step, $filename = '', $type = 'subscriptions' ) {
		$_POST = [
			'export'   => $type,
			'security' => wp_create_nonce( CSV_Exports::AJAX_NONCE_ACTION ),
			'step'     => $step,
		];
		if ( '' !== $filename ) {
			$_POST['filename'] = $filename;
		}
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Seed a download request.
	 *
	 * @param string $type     Export type.
	 * @param string $filename Filename to request.
	 * @param string $nonce    Nonce to send.
	 */
	private function seed_download_request( $type, $filename, $nonce ) {
		$_GET = [
			'action'   => CSV_Exports::DOWNLOAD_ACTION,
			'nonce'    => $nonce,
			'export'   => $type,
			'filename' => $filename,
		];
	}

	/**
	 * A download link with a bad nonce is refused before anything else happens.
	 */
	public function test_download_rejects_invalid_nonce() {
		$this->login_as_export_capable_admin();
		$this->seed_download_request( 'subscriptions', CSV_Exports::generate_export_filename( 'subscriptions' ), 'not-a-nonce' );

		$this->assert_dies_with( 403, 'Invalid download link', [ CSV_Exports::class, 'download_export_file' ] );
	}

	/**
	 * The download re-checks the capability rather than trusting the nonce: a
	 * link forwarded to (or a session downgraded to) a user without export
	 * rights must not serve the file.
	 */
	public function test_download_rejects_user_without_capability() {
		$this->login_as_export_capable_admin();
		$nonce = wp_create_nonce( CSV_Exports::DOWNLOAD_NONCE_ACTION );
		$this->seed_download_request( 'subscriptions', CSV_Exports::generate_export_filename( 'subscriptions' ), $nonce );

		// Same session, capability revoked (e.g. role changed mid-export).
		wp_get_current_user()->remove_cap( 'manage_woocommerce' );
		wp_get_current_user()->remove_role( 'administrator' );

		$this->assert_dies_with( 403, 'permission', [ CSV_Exports::class, 'download_export_file' ] );
	}

	/**
	 * Capability checks are per-type, so a filename minted for one export type
	 * must not be downloadable through another type's code path.
	 */
	public function test_download_rejects_cross_type_filename() {
		$this->login_as_export_capable_admin();
		$this->seed_download_request(
			'subscriptions',
			CSV_Exports::generate_export_filename( 'users' ),
			wp_create_nonce( CSV_Exports::DOWNLOAD_NONCE_ACTION )
		);

		$this->assert_dies_with( 403, 'Invalid download link', [ CSV_Exports::class, 'download_export_file' ] );
	}

	/**
	 * A served export is deleted on send, so replaying the link must report an
	 * expired download rather than quietly streaming a headers-only CSV.
	 */
	public function test_download_reports_expired_file() {
		$this->login_as_export_capable_admin();
		$this->seed_download_request(
			'subscriptions',
			CSV_Exports::generate_export_filename( 'subscriptions' ),
			wp_create_nonce( CSV_Exports::DOWNLOAD_NONCE_ACTION )
		);

		$this->assert_dies_with( 410, 'expired', [ CSV_Exports::class, 'download_export_file' ] );
	}

	/**
	 * The users export requires WooCommerce to be active (its CSV carries WC
	 * billing PII), so an administrator with every capability is still refused
	 * while WooCommerce is absent.
	 */
	public function test_download_users_export_requires_woocommerce() {
		if ( class_exists( 'WooCommerce' ) ) {
			// Another suite (tests/unit-tests/my-account.php) eval()s a
			// WooCommerce shim, which can't be undone for the rest of the
			// process. Skip rather than depend on file ordering.
			$this->markTestSkipped( 'A WooCommerce class shim is already defined in this process.' );
		}
		$this->login_as_export_capable_admin();
		$this->seed_download_request(
			'users',
			CSV_Exports::generate_export_filename( 'users' ),
			wp_create_nonce( CSV_Exports::DOWNLOAD_NONCE_ACTION )
		);

		$this->assert_dies_with( 403, 'permission', [ CSV_Exports::class, 'download_export_file' ] );
	}

	/**
	 * A request with no valid nonce never reaches the exporter.
	 */
	public function test_ajax_export_rejects_invalid_nonce() {
		$this->login_as_export_capable_admin();
		$_POST    = [
			'export'   => 'subscriptions',
			'security' => 'not-a-nonce',
		];
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$this->run_ajax_export();
		$this->assertSame( 403, $this->die_status, 'check_ajax_referer() must refuse the request.' );
	}

	/**
	 * A valid nonce is not enough: the export capability is checked per type.
	 */
	public function test_ajax_export_rejects_user_without_capability() {
		$subscriber = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $subscriber );
		$_POST    = [
			'export'   => 'subscriptions',
			'security' => wp_create_nonce( CSV_Exports::AJAX_NONCE_ACTION ),
		];
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$response = $this->run_ajax_export();

		$this->assertFalse( $response['success'] );
		$this->assertStringContainsString( 'permission', $response['data']['message'] );
	}

	/**
	 * Refreshing hands back every user meta key the site stores, so it is
	 * gated exactly as the users export it feeds is.
	 */
	public function test_refresh_meta_keys_is_refused_to_a_user_who_cannot_export_users() {
		$subscriber = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $subscriber );
		$_POST    = [ 'security' => wp_create_nonce( CSV_Exports::AJAX_NONCE_ACTION ) ];
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$response = $this->run_ajax_refresh_meta_keys();

		$this->assertFalse( $response['success'] );
		$this->assertStringContainsString( 'permission', $response['data']['message'] );
	}

	/**
	 * The users export requires WooCommerce, and refreshing its key list
	 * carries that requirement rather than reading the table without it.
	 */
	public function test_refresh_meta_keys_requires_woocommerce() {
		if ( class_exists( 'WooCommerce' ) ) {
			// Another suite (tests/unit-tests/my-account.php) eval()s a
			// WooCommerce shim, which can't be undone for the rest of the
			// process. Skip rather than depend on file ordering.
			$this->markTestSkipped( 'A WooCommerce class shim is already defined in this process.' );
		}
		$this->login_as_export_capable_admin();
		$_POST    = [ 'security' => wp_create_nonce( CSV_Exports::AJAX_NONCE_ACTION ) ];
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$response = $this->run_ajax_refresh_meta_keys();

		$this->assertFalse( $response['success'] );
		$this->assertStringContainsString( 'permission', $response['data']['message'] );
	}

	/**
	 * The filename is minted by the server on step 1 and only echoed back by
	 * later steps. A step-2 request carrying another type's filename must not
	 * adopt it — the run restarts under a filename of its own type instead.
	 */
	public function test_ajax_export_does_not_adopt_a_cross_type_filename() {
		$this->login_as_export_capable_admin();
		$this->seed_ajax_request( 2, CSV_Exports::generate_export_filename( 'users' ) );

		$response = $this->run_ajax_export();

		$this->assertTrue( $response['success'] );
		// No subscriptions exist, so the run completes on its first step and
		// hands back a download link naming the file it actually wrote.
		$this->assertSame( 'done', $response['data']['step'] );
		wp_parse_str( (string) wp_parse_url( $response['data']['url'], PHP_URL_QUERY ), $query );
		$download_filename = $query['filename'] ?? '';
		$this->assertStringStartsWith( 'newspack-subscriptions-export-', $download_filename );
	}

	/**
	 * A single already-exported row leaving the set mid-run is the likeliest
	 * shrinkage and the one the percentage hides: the WC counter assumes every
	 * prior page was full, so the terminal empty page puts it back at exactly
	 * 100 over a file that is a row short. The publisher must still be told the
	 * snapshot may be incomplete, and the run's pinned total must not outlive
	 * the run.
	 */
	public function test_ajax_export_flags_a_run_that_ended_short() {
		global $subscriptions_database;
		$this->login_as_export_capable_admin();
		// Only the fields the mock has no default for: this test is about
		// paging, not row contents (the exporter suite covers those).
		for ( $i = 1; $i <= 4; $i++ ) {
			wcs_create_subscription(
				[
					'id'               => $i,
					'status'           => 'active',
					'total'            => '25.00',
					'billing_period'   => 'month',
					'billing_interval' => 1,
					'customer_id'      => 0,
				]
			);
		}
		// Two rows per step, so the run spans several AJAX steps (the handler
		// never calls set_limit(); WC's batch-limit filter is the seam).
		add_filter( 'woocommerce_newspack_subscriptions_export_batch_limit', fn() => 2 );

		$this->seed_ajax_request( 1 );
		$step_one = $this->run_ajax_export();
		$this->assertSame( 2, $step_one['data']['step'] );
		$this->assertSame( 50, $step_one['data']['percentage'] );
		$filename = $step_one['data']['filename'];

		// One of the two exported rows leaves the filtered set, so the last two
		// rows now sit at offsets the run has already walked past.
		unset( $subscriptions_database[1] );

		$this->seed_ajax_request( 2, $filename );
		$step_two = $this->run_ajax_export();
		$this->assertSame( 3, $step_two['data']['step'], 'The pinned total must keep the run paging.' );

		$this->seed_ajax_request( 3, $filename );
		$step_three = $this->run_ajax_export();

		$this->assertSame( 'done', $step_three['data']['step'] );
		$this->assertNotEmpty(
			$step_three['data']['notice'],
			'A run ending on an empty page wrote fewer rows than it counted, whatever the percentage says.'
		);
		$this->assertFalse(
			get_transient( 'newspack_export_total_' . md5( $filename ) ),
			'The finished run must not leave its pinned total behind.'
		);

		// WooCommerce writes the headers row only on the page that reports
		// 100%, which a short run never reaches — and the download refuses a
		// file whose header row is missing. Without one written here, the
		// partial CSV this notice warns about could not be downloaded at all.
		$exporter = CSV_Exports::get_exporter( 'subscriptions' );
		$exporter->set_filename( $filename );
		$this->assertFileExists( $exporter->get_headers_row_file_path_public() );
	}

	/**
	 * The Readers export carries the store's billing data and the Readers
	 * screen's, so it needs both capabilities: store access alone, or Access
	 * Control alone, is refused.
	 *
	 * Separate process because its requirements can't be undone (see
	 * stub_readers_export_requirements()).
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_readers_export_requires_both_capabilities() {
		$this->stub_readers_export_requirements();

		// Store staff whose role withholds Access Control.
		$store_staff = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $store_staff );
		wp_get_current_user()->add_cap( 'manage_woocommerce' );
		wp_get_current_user()->add_cap( Capabilities::MANAGE_ACCESS_CONTROL, false );
		$this->seed_ajax_request( 1, '', 'readers' );
		$store_only = $this->run_ajax_export();
		$this->assertFalse( $store_only['success'] );
		$this->assertStringContainsString( 'permission', $store_only['data']['message'] );

		// An administrator holds Access Control through manage_options, but not the store's data.
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin );
		$this->assertTrue( current_user_can( Capabilities::MANAGE_ACCESS_CONTROL ) );
		$this->seed_ajax_request( 1, '', 'readers' );
		$access_control_only = $this->run_ajax_export();
		$this->assertFalse( $access_control_only['success'] );
		$this->assertStringContainsString( 'permission', $access_control_only['data']['message'] );

		wp_get_current_user()->add_cap( 'manage_woocommerce' );
		$this->seed_ajax_request( 1, '', 'readers' );
		$both = $this->run_ajax_export();
		$this->assertTrue( $both['success'] );
		$this->assertSame( 'done', $both['data']['step'] );
	}

	/**
	 * The Readers export holds the screen's filters to the screen's route rules,
	 * so a value or a list the screen refuses is refused here too, rather than
	 * exporting an empty file or running an unbounded plan lookup.
	 *
	 * Separate process because its requirements can't be undone (see
	 * stub_readers_export_requirements()).
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_readers_export_refuses_filters_the_screen_refuses() {
		$this->stub_readers_export_requirements();
		$this->login_as_export_capable_admin();
		$step_one_with = function ( array $list_params ) {
			$this->seed_ajax_request( 1, '', 'readers' );
			$_POST['list_args'] = http_build_query( $list_params );
			$_REQUEST           = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return $this->run_ajax_export();
		};

		$unknown_support = $step_one_with( [ 'support' => [ 'no-such-support' ] ] );
		$this->assertFalse( $unknown_support['success'], 'An unknown support value is refused.' );
		$this->assertStringContainsString( 'support', $unknown_support['data']['message'] );

		$too_many_plans = $step_one_with( [ 'plan' => array_map( fn( $n ) => 'Plan ' . $n, range( 1, 101 ) ) ] );
		$this->assertFalse( $too_many_plans['success'], 'More plans than the screen accepts are refused.' );
		$this->assertStringContainsString( 'plan', $too_many_plans['data']['message'] );

		$within_rules = $step_one_with(
			[
				'plan'    => array_map( fn( $n ) => 'Plan ' . $n, range( 1, 100 ) ),
				'support' => [ 'active' ],
			]
		);
		$this->assertTrue( $within_rules['success'], 'Filters within the rules still export.' );
	}

	/**
	 * The export reads the filters in the shape the screen's route gives them,
	 * so a list sent as one string filters by each value in it rather than by
	 * one value that holds the commas.
	 *
	 * Separate process because the Readers export's requirements can't be
	 * undone (see stub_readers_export_requirements()).
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_readers_export_filters_take_the_route_shape() {
		$this->stub_readers_export_requirements();
		$this->login_as_export_capable_admin();
		self::factory()->user->create( [ 'user_email' => 'never-subscribed@example.test' ] );

		// "never" lists the reader, who has never held a subscription, only once
		// the string is split; whole, it matches no reader, so the export lists no one.
		$this->seed_ajax_request( 1, '', 'readers' );
		$_POST['list_args'] = 'support=never,active';
		$_REQUEST           = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$response           = $this->run_ajax_export();
		$this->assertTrue( $response['success'] );
		$this->assertSame( 'done', $response['data']['step'] );

		wp_parse_str( (string) wp_parse_url( $response['data']['url'], PHP_URL_QUERY ), $download );
		$exporter = new Readers_CSV_Exporter();
		$exporter->set_filename( $download['filename'] );
		$this->assertStringContainsString( 'never-subscribed@example.test', file_get_contents( $exporter->get_export_file_path() ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
	}

	/**
	 * A Readers filename is bound to the Readers export, both ways: neither the
	 * step nor the download adopts another type's file.
	 *
	 * Separate process because the Readers export's requirements can't be
	 * undone (see stub_readers_export_requirements()).
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_readers_filename_cannot_cross_types() {
		$this->stub_readers_export_requirements();
		$this->login_as_export_capable_admin();

		$this->seed_ajax_request( 2, CSV_Exports::generate_export_filename( 'users' ), 'readers' );
		$response = $this->run_ajax_export();
		$this->assertTrue( $response['success'] );
		$this->assertSame( 'done', $response['data']['step'] );
		wp_parse_str( (string) wp_parse_url( $response['data']['url'], PHP_URL_QUERY ), $query );
		$this->assertStringStartsWith( 'newspack-readers-export-', $query['filename'] ?? '' );

		$nonce = wp_create_nonce( CSV_Exports::DOWNLOAD_NONCE_ACTION );
		$this->seed_download_request( 'readers', CSV_Exports::generate_export_filename( 'subscriptions' ), $nonce );
		$this->assert_dies_with( 403, 'Invalid download link', [ CSV_Exports::class, 'download_export_file' ] );

		$this->seed_download_request( 'subscriptions', CSV_Exports::generate_export_filename( 'readers' ), $nonce );
		$this->assert_dies_with( 403, 'Invalid download link', [ CSV_Exports::class, 'download_export_file' ] );
	}

	/**
	 * Stopping a Readers export partway deletes the CSV and the reader-ID file
	 * it wrote, and leaves a run someone else has in progress alone. A request
	 * the export itself would refuse deletes nothing.
	 *
	 * Separate process because the Readers export's requirements can't be
	 * undone (see stub_readers_export_requirements()).
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_stopping_a_readers_export_deletes_its_files() {
		$this->stub_readers_export_requirements();
		$this->login_as_export_capable_admin();
		self::factory()->user->create_many( 2 );
		add_filter( 'woocommerce_newspack_readers_export_batch_limit', fn() => 1 );

		$start_run   = function () {
			$this->seed_ajax_request( 1, '', 'readers' );
			$step_one = $this->run_ajax_export();
			$this->assertSame( 2, $step_one['data']['step'], 'The run is still in progress.' );
			return $step_one['data']['filename'];
		};
		$files_of    = fn( $filename ) => array_map( 'basename', glob( \Newspack\CSV_Batch_Exporter::get_exports_dir() . '/' . $filename . '*' ) );
		$stopped_run = $start_run();
		$other_run   = $start_run();
		$run_files   = [ $stopped_run, $stopped_run . '.ids' ];
		$this->assertSame( $run_files, $files_of( $stopped_run ) );

		$this->seed_ajax_request( 2, $stopped_run, 'subscriptions' );
		$this->assertFalse( $this->run_ajax_stop_export()['success'], 'A file of another export type is refused.' );

		$this->seed_ajax_request( 2, $stopped_run, 'readers' );
		$_REQUEST['security'] = 'not-a-nonce';
		$this->run_ajax_stop_export();
		$this->assertSame( 403, $this->die_status, 'A bad nonce is refused.' );

		wp_get_current_user()->add_cap( 'manage_woocommerce', false );
		$this->seed_ajax_request( 2, $stopped_run, 'readers' );
		$refused = $this->run_ajax_stop_export();
		$this->assertStringContainsString( 'permission', $refused['data']['message'] );
		$this->assertSame( $run_files, $files_of( $stopped_run ), 'Refused requests delete nothing.' );

		wp_get_current_user()->add_cap( 'manage_woocommerce' );
		$this->seed_ajax_request( 2, $stopped_run, 'readers' );
		$this->assertTrue( $this->run_ajax_stop_export()['success'] );
		$this->assertSame( [], $files_of( $stopped_run ) );
		$this->assertCount( 2, $files_of( $other_run ) );

		// A run that finishes in its first step, while it is being stopped, names its files too.
		add_filter( 'woocommerce_newspack_readers_export_batch_limit', fn() => 100, 20 );
		$this->seed_ajax_request( 1, '', 'readers' );
		$finished = $this->run_ajax_export()['data'];
		$this->assertSame( 'done', $finished['step'] );
		$this->assertCount( 2, $files_of( $finished['filename'] ), 'The CSV and its headers row await the download.' );
		$this->seed_ajax_request( 2, $finished['filename'], 'readers' );
		$this->assertTrue( $this->run_ajax_stop_export()['success'] );
		$this->assertSame( [], $files_of( $finished['filename'] ) );
	}

	/**
	 * An abandoned Readers export leaves its reader-ID file behind; the daily
	 * sweep removes it once it is a day old, like the CSV beside it.
	 */
	public function test_cleanup_removes_stale_reader_id_sidecar() {
		CSV_Exports::load_exporter_dependencies();
		// The exporter names the file, so a name the sweep misses fails here.
		$reader_ids_file = function () {
			$exporter = new Readers_CSV_Exporter();
			$exporter->set_filename( CSV_Exports::generate_export_filename( 'readers' ) );
			return $exporter->get_reader_ids_file_path();
		};
		$stale           = $reader_ids_file();
		$fresh           = $reader_ids_file();
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_touch
		file_put_contents( $stale, "1\n" );
		touch( $stale, time() - 2 * DAY_IN_SECONDS );
		file_put_contents( $fresh, "1\n" );
		// phpcs:enable

		CSV_Exports::cleanup_stale_files();

		clearstatcache();
		$this->assertFileDoesNotExist( $stale );
		$this->assertFileExists( $fresh, 'A run still in progress keeps its file.' );
	}
}
