<?php
/**
 * Tests the Readers CSV exporter.
 *
 * @package Newspack\Tests
 */

use Newspack\CSV_Batch_Exporter;
use Newspack\CSV_Exports;
use Newspack\Group_Subscription;
use Newspack\Group_Subscription_Settings;
use Newspack\Print_Products;
use Newspack\Readers_CSV_Exporter;
use Newspack\Subscribers_Index;
use Newspack\Subscribers_Wizard;
use Newspack\Subscriptions_CSV_Exporter;

require_once dirname( __DIR__, 2 ) . '/mocks/wc-mocks.php';
require_once dirname( __DIR__, 2 ) . '/mocks/wcs-gifting-mock.php';
require_once __DIR__ . '/traits/trait-readers-export-fixtures.php';

/**
 * The Readers export lists the readers the Readers screen lists, one row per
 * reader per subscription, in the per-member row shape.
 *
 * @group csv-export
 */
class Newspack_Test_Readers_CSV_Exporter extends WP_UnitTestCase {

	use Readers_Export_Fixtures;

	/**
	 * Load the exporter classes, which sit on WooCommerce's batch exporter.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		CSV_Exports::load_exporter_dependencies();
	}

	/**
	 * Reset the mock stores and the caches the filters read.
	 */
	public function set_up() {
		parent::set_up();
		global $wcs_mock_subscription_search_results, $wcs_mock_hpos_enabled, $wcs_mock_orders_with_meta_query_args, $products_database, $orders_database;
		// The filters read the mock subscriptions through the mirrored HPOS tables.
		$wcs_mock_hpos_enabled                = true;
		$wcs_mock_subscription_search_results = [];
		$wcs_mock_orders_with_meta_query_args = null;
		$products_database                    = [];
		$orders_database                      = [];
		unset( $GLOBALS['wcs_mock_orders_with_meta_query_result'] );
		WCS_Customer_Store::$mock_user_subscription_ids = [];
		Group_Subscription::reset_cache();
		Group_Subscription_Settings::clear_group_subscription_ids_cache();
		Subscribers_Index::reset();
	}

	/**
	 * Remove the export files and reset the mock stores.
	 */
	public function tear_down() {
		global $wcs_mock_hpos_enabled, $subscriptions_database, $products_database, $orders_database;
		newspack_test_remove_export_files();
		$wcs_mock_hpos_enabled   = false;
		$subscriptions_database  = [];
		$products_database       = [];
		$orders_database         = [];
		WCS_Gifting::$recipients = [];
		Group_Subscription_Settings::clear_group_subscription_ids_cache();
		Print_Products::reset_cache();
		parent::tear_down();
	}

	/**
	 * Run one export step with a new exporter, as each AJAX request does.
	 *
	 * @param string $filename       The run's filename.
	 * @param array  $list_params    The Readers screen's params.
	 * @param int    $step           Step number.
	 * @param int    $limit          Readers per step.
	 * @param string $exporter_class The exporter class, or a subclass with a smaller chunk size.
	 * @param array  $config         The export options.
	 * @return Readers_CSV_Exporter The exporter, after the step.
	 */
	private function run_step( string $filename, array $list_params, int $step, int $limit, string $exporter_class = Readers_CSV_Exporter::class, array $config = [] ): Readers_CSV_Exporter {
		$exporter = new $exporter_class();
		$exporter->set_filename( $filename );
		$exporter->set_list_params( $list_params );
		$exporter->set_export_config( $config );
		$exporter->set_limit( $limit );
		$exporter->set_page( $step );
		$exporter->generate_file();
		return $exporter;
	}

	/**
	 * Run steps from a given one until the run is over, as the AJAX handler does.
	 *
	 * @param string $filename    The run's filename.
	 * @param array  $list_params The Readers screen's params.
	 * @param int    $step        First step to run.
	 * @param int    $limit       Readers per step.
	 * @param array  $config      The export options.
	 * @return array{0:Readers_CSV_Exporter,1:int} The last step's exporter, and how many steps ran.
	 */
	private function run_to_end( string $filename, array $list_params, int $step, int $limit, array $config = [] ): array {
		$steps = 0;
		do {
			$exporter = $this->run_step( $filename, $list_params, $step++, $limit, Readers_CSV_Exporter::class, $config );
			++$steps;
		} while ( $exporter->get_percent_complete() < 100 && ! $exporter->ended_short() && $steps < 100 );
		return [ $exporter, $steps ];
	}

	/**
	 * Run a whole Readers export and return its rows.
	 *
	 * @param array $list_params The Readers screen's params.
	 * @param int   $limit       Readers per step.
	 * @param array $config      The export options.
	 * @return array[] Rows keyed by column ID, as written to the CSV.
	 */
	private function export_readers( array $list_params, int $limit = 100, array $config = [] ): array {
		[ $exporter ] = $this->run_to_end( CSV_Exports::generate_export_filename( 'readers' ), $list_params, 1, $limit, $config );
		$rows         = $this->read_rows( $exporter );
		// The AJAX handler ends every run this way.
		$exporter->clear_pinned_total();
		return $rows;
	}

	/**
	 * Read an export's data file back into rows.
	 *
	 * @param CSV_Batch_Exporter $exporter The exporter that wrote it.
	 * @return array[] Rows keyed by column ID.
	 */
	private function read_rows( CSV_Batch_Exporter $exporter ): array {
		$columns = array_keys( $exporter->get_column_names() );
		$handle  = fopen( $exporter->get_export_file_path(), 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_read_fopen
		$rows    = [];
		while ( false !== ( $cells = fgetcsv( $handle, 0, ',', '"', '' ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.Found
			$rows[] = array_combine( $columns, $cells );
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $rows;
	}

	/**
	 * One reader's rows.
	 *
	 * @param array[] $rows    Rows keyed by column ID.
	 * @param int     $user_id The reader.
	 * @return array[]
	 */
	private function rows_for( array $rows, int $user_id ): array {
		return array_values( array_filter( $rows, fn( $row ) => (string) $user_id === $row['member_id'] ) );
	}

	/**
	 * The subscription IDs of one reader's rows, '' for a blank row.
	 *
	 * @param array[] $rows    Rows keyed by column ID.
	 * @param int     $user_id The reader.
	 * @return string[]
	 */
	private function subscription_ids( array $rows, int $user_id ): array {
		return array_column( $this->rows_for( $rows, $user_id ), 'subscription_id' );
	}

	/**
	 * The readers the rows list, in order, each once.
	 *
	 * @param array[] $rows Rows keyed by column ID.
	 * @return int[]
	 */
	private function listed_readers( array $rows ): array {
		return array_values( array_unique( array_map( 'intval', array_column( $rows, 'member_id' ) ) ) );
	}

	/**
	 * The reader IDs a run fixed at step 1, from its reader-ID file.
	 *
	 * @param Readers_CSV_Exporter $exporter An exporter that ran step 1.
	 * @return int[]
	 */
	private function sidecar_ids( Readers_CSV_Exporter $exporter ): array {
		return array_map( 'intval', file( $exporter->get_reader_ids_file_path(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) );
	}

	/**
	 * The readers the Readers screen lists for some params, in its order.
	 *
	 * @param array $list_params The Readers screen's params.
	 * @return int[]
	 */
	private function screen_readers( array $list_params ): array {
		$request = new WP_REST_Request( 'GET', '/newspack/v1/wizard/newspack-subscribers/subscribers' );
		foreach ( $list_params + [
			'page'     => 1,
			'per_page' => 100,
		] as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$items = ( new Subscribers_Wizard() )->api_get_subscribers( $request )->get_data()['items'];
		return array_map( 'intval', array_column( $items, 'id' ) );
	}

	/**
	 * Publish product posts with the fixtures' IDs and names, which the plan filter looks up by title.
	 */
	private function publish_fixture_products(): void {
		foreach ( [
			11 => 'Digital Monthly',
			12 => 'Print Weekly',
			13 => 'Team Plan',
			14 => 'Monthly Giving',
		] as $id => $title ) {
			wp_insert_post(
				[
					'import_id'   => $id,
					'post_type'   => 'product',
					'post_title'  => $title,
					'post_status' => 'publish',
				]
			);
		}
	}

	/**
	 * With no filters every reader is listed: one row per subscription they hold,
	 * or one blank row when they hold none.
	 */
	public function test_no_filters_lists_every_reader_with_blank_row() {
		$users = $this->seed_export_fixtures()['users'];

		$rows = $this->export_readers( [] );

		foreach ( $users as $login => $user_id ) {
			$this->assertNotEmpty( $this->rows_for( $rows, $user_id ), "$login is listed." );
		}
		$this->assertSame( [ '' ], $this->subscription_ids( $rows, $users['leo'] ), 'A reader with no subscription gets one blank row.' );
		$this->assertSame( [ '' ], $this->subscription_ids( $rows, $users['frank'] ), 'A gift belongs to its recipient, so its buyer has a blank row.' );
		$this->assertSame( [ '206' ], $this->subscription_ids( $rows, $users['grace'] ) );
		$this->assertSame( [ '201' ], $this->subscription_ids( $rows, $users['alice'] ), 'An abandoned checkout is left out, as on the screen.' );
		$this->assertSame( [ '208' ], $this->subscription_ids( $rows, $users['ken'] ), 'Complimentary subscriptions are listed, as on the screen.' );

		$blank = $this->rows_for( $rows, $users['leo'] )[0];
		$this->assertSame( 'leo', $blank['member_username'] );
		$this->assertSame( 'leo@example.test', $blank['member_email'] );
		$this->assertSame( '', $blank['access_through'] );
		$this->assertSame( '', $blank['customer_id'] );
		$this->assertSame( '', $blank['billing_email'], 'Address columns belong to a subscription, so a blank row leaves them empty.' );
		$this->assertSame( '', $blank['member_since'], 'Member Since dates access through a subscription, so a blank row leaves it empty.' );

		$owned = $this->rows_for( $rows, $users['alice'] )[0];
		$this->assertNotSame( '', $owned['member_since'] );
		$this->assertSame( $owned['start_date'], $owned['member_since'], "An owner's Member Since is their subscription's start." );
	}

	/**
	 * "Print only" keeps each print subscription's holder row. A group's members
	 * get none, and a reader left with no print subscription gets no blank
	 * row either, since the option asks for a kind of subscription.
	 */
	public function test_readers_print_only_drops_members_and_blank_rows() {
		$users = $this->seed_export_fixtures()['users'];
		$this->mark_export_fixture_print( 12, 13 );

		$rows = $this->export_readers( [], 100, [ 'print_only' => true ] );

		foreach ( [ 'ivan', 'judy', 'leo', 'frank', 'alice' ] as $login ) {
			$this->assertSame( [], $this->rows_for( $rows, $users[ $login ] ), "$login has no row." );
		}
		$this->assertSame( [ '206' ], $this->subscription_ids( $rows, $users['grace'] ) );
		$this->assertSame( [ '207' ], $this->subscription_ids( $rows, $users['heidi'] ) );
		$this->assertSame( [ 'Yes' ], array_unique( array_column( $rows, 'print' ) ) );
	}

	/**
	 * List params that narrow the readers in each way a filter can.
	 *
	 * @return array<string,array{0:array}>
	 */
	public function data_print_only_params(): array {
		return [
			'every reader'           => [ [] ],
			'readers left out'       => [ [ 'plan_exclude' => [ 'Digital Monthly' ] ] ],
			'readers picked, sorted' => [
				[
					'status'  => [ 'active' ],
					'orderby' => 'name',
					'order'   => 'asc',
				],
			],
		];
	}

	/**
	 * A "Print only" run steps through the listed readers who hold a print
	 * subscription, and no others. Its rows are the holders' print rows of the
	 * full export, in the same order.
	 *
	 * @dataProvider data_print_only_params
	 *
	 * @param array $list_params The Readers screen's params.
	 */
	public function test_print_only_steps_through_print_holders_only( array $list_params ) {
		$users = $this->seed_export_fixtures()['users'];
		$this->publish_fixture_products();
		// Alice holds a digital plan too, so leaving out its readers leaves out her print row.
		$this->seed_export_subscription( 211, $users['alice'], 'active', [ 12, 'Print Weekly' ] );
		$this->mark_export_fixture_print( 12, 13 );

		$holder_rows = array_values(
			array_filter(
				$this->export_readers( $list_params ),
				fn( $row ) => 'Yes' === $row['print'] && 'group member' !== $row['access_through']
			)
		);
		$this->assertNotEmpty( $holder_rows );

		[ $exporter, $steps ] = $this->run_to_end( CSV_Exports::generate_export_filename( 'readers' ), $list_params, 1, 1, [ 'print_only' => true ] );

		$this->assertSame( $holder_rows, $this->read_rows( $exporter ) );
		$this->assertSame( count( $this->listed_readers( $holder_rows ) ), $steps, 'One reader per step, so one step per print holder.' );
	}

	/**
	 * The Readers export has the per-member export's columns, in the same order.
	 */
	public function test_columns_match_per_member_export() {
		$per_member = new Subscriptions_CSV_Exporter();
		$per_member->set_export_config( [ 'per_member' => true ] );
		$readers = new Readers_CSV_Exporter();
		$this->assertSame( $per_member->get_column_names(), $readers->get_column_names() );

		$readers->set_export_config( [] );
		$this->assertSame( $per_member->get_column_names(), $readers->get_column_names() );
	}

	/**
	 * A reader's row for a subscription is the row the per-member export writes
	 * for the same reader and subscription.
	 */
	public function test_rows_match_per_member_rows() {
		$users = $this->seed_export_fixtures()['users'];

		$readers_rows = $this->export_readers( [] );

		$per_member = new Subscriptions_CSV_Exporter();
		$per_member->set_filename( CSV_Exports::generate_export_filename( 'subscriptions' ) );
		$per_member->set_export_config( [ 'per_member' => true ] );
		$per_member->set_limit( 100 );
		$per_member->set_page( 1 );
		$per_member->generate_file();
		$per_member_rows = $this->read_rows( $per_member );

		$find = fn( array $rows, string $member_id, string $subscription_id ) => array_values(
			array_filter( $rows, fn( $row ) => $member_id === $row['member_id'] && $subscription_id === $row['subscription_id'] )
		);

		$ivan = $find( $readers_rows, (string) $users['ivan'], '207' );
		$this->assertCount( 1, $ivan );
		$this->assertSame( $find( $per_member_rows, (string) $users['ivan'], '207' ), $ivan );

		// The same holds for every row that carries a subscription.
		foreach ( $readers_rows as $row ) {
			if ( '' === $row['subscription_id'] ) {
				continue;
			}
			$this->assertSame(
				$find( $per_member_rows, $row['member_id'], $row['subscription_id'] ),
				[ $row ],
				"Row for reader {$row['member_username']}, subscription {$row['subscription_id']}."
			);
		}
	}

	/**
	 * A status filter keeps only the subscriptions in that status, and leaves out
	 * readers with none.
	 */
	public function test_status_filter_narrows_rows_and_drops_readers() {
		$users = $this->seed_export_fixtures()['users'];

		$rows = $this->export_readers( [ 'status' => [ 'on-hold' ] ] );

		$this->assertSame(
			[ [ (string) $users['carol'], '203' ] ],
			array_map( fn( $row ) => [ $row['member_id'], $row['subscription_id'] ], $rows ),
			'Only the on-hold subscription becomes a row, and no reader gets a blank row.'
		);
	}

	/**
	 * The screen applies each filter to the reader as a whole; the export applies
	 * every filter to each subscription. So a reader listed for an on-hold plan
	 * and a Print Weekly plan, but with no on-hold Print Weekly plan, has no rows.
	 */
	public function test_combined_filters_can_leave_a_listed_reader_without_rows() {
		$users = $this->seed_export_fixtures()['users'];
		$this->publish_fixture_products();
		$this->seed_export_subscription( 211, $users['carol'], 'active', [ 12, 'Print Weekly' ] );
		$params = [
			'status' => [ 'on-hold' ],
			'plan'   => [ 'Print Weekly' ],
		];

		$this->assertContains( $users['carol'], $this->screen_readers( $params ), 'The screen lists carol.' );
		$first = $this->run_step( CSV_Exports::generate_export_filename( 'readers' ), $params, 1, 100 );
		$this->assertContains( $users['carol'], $this->sidecar_ids( $first ), 'So does the export.' );
		$this->assertSame( [], $this->rows_for( $this->read_rows( $first ), $users['carol'] ), 'Yet she has no rows.' );
	}

	/**
	 * Filter sets the screen and the export must agree on.
	 *
	 * Left out on purpose, as the export is allowed to differ there:
	 * combined subscription filters (the screen matches each filter against the
	 * reader as a whole, the export against each subscription, so a reader can
	 * be listed with no rows), and readers listed only through a subscription
	 * another network site manages (rows only come from this site).
	 *
	 * @return array<string,array{0:array}>
	 */
	public function data_single_filters(): array {
		return [
			'no filters'             => [ [] ],
			'status active'          => [ [ 'status' => [ 'active' ] ] ],
			'status cancelled'       => [ [ 'status' => [ 'cancelled' ] ] ],
			'plan, parent name'      => [ [ 'plan' => [ 'Digital Plus' ] ] ],
			'plan, variation name'   => [ [ 'plan' => [ 'Digital Plus - Monthly' ] ] ],
			'plan, group plan'       => [ [ 'plan' => [ 'Team Plan' ] ] ],
			'plan, never subscribed' => [ [ 'plan' => [ Subscribers_Wizard::NEVER_SUBSCRIBED ] ] ],
			'plan, never or named'   => [ [ 'plan' => [ Subscribers_Wizard::NEVER_SUBSCRIBED, 'Digital Monthly' ] ] ],
			'plan_exclude'           => [ [ 'plan_exclude' => [ 'Digital Monthly' ] ] ],
			'complimentary'          => [ [ 'access' => [ 'complimentary' ] ] ],
			'managed on this site'   => [ [ 'managed_on' => [ Subscribers_Wizard::MANAGED_ON_THIS_SITE ] ] ],
			'search'                 => [ [ 'search' => 'an' ] ],
			'name sort'              => [
				[
					'orderby' => 'name',
					'order'   => 'asc',
				],
			],
		];
	}

	/**
	 * For one filter at a time, the export lists the readers the screen lists,
	 * in the screen's order.
	 *
	 * @dataProvider data_single_filters
	 *
	 * @param array $list_params The Readers screen's params.
	 */
	public function test_export_lists_the_readers_the_screen_lists( array $list_params ) {
		global $wpdb;
		$users = $this->seed_export_fixtures()['users'];
		$this->publish_fixture_products();
		$this->seed_export_variation_fixture( $users['leo'] );
		// Distinct registration times, so the default sort has one right answer.
		foreach ( array_values( $users ) as $index => $user_id ) {
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->users, // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users -- Sets registration times, which the user API won't.
				[ 'user_registered' => gmdate( 'Y-m-d H:i:s', strtotime( '2026-01-01 00:00:00 UTC' ) + ( $index * 5 % 13 ) * HOUR_IN_SECONDS ) ],
				[ 'ID' => $user_id ]
			);
		}
		array_map( 'clean_user_cache', array_values( $users ) );

		$screen_readers = $this->screen_readers( $list_params );

		$this->assertNotEmpty( $screen_readers, 'The screen lists someone, so the comparison means something.' );
		$this->assertSame( $screen_readers, $this->listed_readers( $this->export_readers( $list_params, 2 ) ) );
	}

	/**
	 * The "never subscribed" plan choice keeps a donor's donation rows.
	 */
	public function test_never_subscribed_keeps_donation_rows() {
		$users = $this->seed_export_fixtures()['users'];

		$rows = $this->export_readers( [ 'plan' => [ Subscribers_Wizard::NEVER_SUBSCRIBED ] ] );

		$this->assertSame( [ '209' ], $this->subscription_ids( $rows, $users['mia'] ) );
		$this->assertSame( [], $this->rows_for( $rows, $users['alice'] ), 'A reader who held a plan is left out.' );
	}

	/**
	 * "Never subscribed" beside a plan reads as either one: the plan's holders
	 * keep that plan's rows, and "never subscribed" keeps their donation rows
	 * too; readers who never held a plan keep a blank row or their donations.
	 */
	public function test_never_subscribed_beside_a_plan_keeps_either_kind_of_row() {
		$users = $this->seed_export_fixtures()['users'];
		$this->publish_fixture_products();
		$this->seed_export_subscription( 211, $users['alice'], 'active', [ 14, 'Monthly Giving' ] );

		$rows = $this->export_readers( [ 'plan' => [ Subscribers_Wizard::NEVER_SUBSCRIBED, 'Digital Monthly' ] ] );

		$this->assertSame( [ '201', '211' ], $this->subscription_ids( $rows, $users['alice'] ), 'A plan holder keeps the plan row and the donation row.' );
		$this->assertSame( [ '' ], $this->subscription_ids( $rows, $users['leo'] ), 'A reader who never held a plan keeps a blank row.' );
		$this->assertSame( [ '209' ], $this->subscription_ids( $rows, $users['mia'] ), 'A donor who never held a plan keeps the donation row.' );
		$this->assertSame( [], $this->rows_for( $rows, $users['bob'] ), 'A holder of another plan is left out.' );
	}

	/**
	 * The screen's Newsletters filter narrows the export to the same readers, in
	 * every chunk of the run.
	 */
	public function test_newsletter_filter_follows_the_list() {
		$users = $this->seed_export_fixtures()['users'];
		foreach ( [ 'alice', 'bob', 'mia' ] as $reader ) {
			\Newspack\Reader_Data::update_item( $users[ $reader ], 'newsletter_subscribed_lists', wp_json_encode( [ 'morning' ] ) );
		}
		\Newspack\Reader_Data::update_item( $users['leo'], 'newsletter_subscribed_lists', wp_json_encode( [ 'evening' ] ) );
		$on_morning = [ 'newsletter' => [ 'morning' ] ];

		$on_morning_list = [ $users['alice'], $users['bob'], $users['mia'] ];
		$this->assertEqualsCanonicalizing( $on_morning_list, $this->screen_readers( $on_morning ) );
		$this->assertEqualsCanonicalizing( $on_morning_list, $this->listed_readers( $this->export_readers( $on_morning, 2 ) ) );
	}

	/**
	 * Readers come in the screen's order, and the screen's search narrows them.
	 */
	public function test_name_sort_and_search_follow_the_list() {
		$users = $this->seed_export_fixtures()['users'];
		// Names that sort apart from the order the readers were created in.
		wp_update_user(
			[
				'ID'           => $users['alice'],
				'display_name' => 'Zara Reader',
			]
		);
		wp_update_user(
			[
				'ID'           => $users['mia'],
				'display_name' => 'Abe Reader',
			]
		);
		// With no display name the screen shows the email, so erin sorts last, not first.
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->users, // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users -- Clears a display name, which the user API won't.
			[
				'display_name' => '',
				'user_email'   => 'zed@example.test',
			],
			[ 'ID' => $users['erin'] ]
		);
		clean_user_cache( $users['erin'] );
		$by_name = [
			'orderby' => 'name',
			'order'   => 'asc',
		];

		$screen_order = $this->screen_readers( $by_name );
		$this->assertSame( $users['mia'], $screen_order[0], 'The screen sorts by the name it shows.' );
		$this->assertGreaterThan( array_search( $users['alice'], $screen_order, true ), array_search( $users['erin'], $screen_order, true ) );
		$this->assertSame( $screen_order, $this->listed_readers( $this->export_readers( $by_name, 2 ) ) );

		$this->assertSame( [ $users['grace'] ], $this->screen_readers( [ 'search' => 'gr' ] ) );
		$this->assertSame( [ $users['grace'] ], $this->listed_readers( $this->export_readers( [ 'search' => 'gr' ] ) ) );
	}

	/**
	 * Step 1 fetches reader IDs a chunk at a time, so a large site's list is
	 * never in memory whole, and the chunks join up in the screen's order.
	 */
	public function test_ids_fetched_in_chunks_keep_list_order() {
		global $wpdb;
		$users = $this->seed_export_fixtures()['users'];
		// Registration times in an order unlike creation order, so the default sort has one right answer.
		foreach ( array_values( $users ) as $index => $user_id ) {
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->users, // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users -- Sets registration times, which the user API won't.
				[ 'user_registered' => gmdate( 'Y-m-d H:i:s', strtotime( '2026-01-01 00:00:00 UTC' ) + ( $index * 5 % 13 ) * HOUR_IN_SECONDS ) ],
				[ 'ID' => $user_id ]
			);
		}
		// With no display name the screen shows the email, so erin sorts last by name, where display_name alone would put her first.
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->users, // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users -- Clears a display name, which the user API won't.
			[
				'display_name' => '',
				'user_email'   => 'zed@example.test',
			],
			[ 'ID' => $users['erin'] ]
		);
		array_map( 'clean_user_cache', array_values( $users ) );

		$chunked = get_class(
			new class() extends Readers_CSV_Exporter {
				const READER_ID_CHUNK = 2;
			}
		);
		$chunk_queries = [];
		add_action(
			'pre_user_query',
			function ( $query ) use ( &$chunk_queries ) {
				if ( 2 === $query->query_vars['number'] ) {
					$chunk_queries[] = $query->query_vars;
				}
			}
		);

		foreach ( [
			'default sort' => [],
			'name sort'    => [
				'orderby' => 'name',
				'order'   => 'asc',
			],
		] as $sort => $params ) {
			$chunk_queries = [];
			$first         = $this->run_step( CSV_Exports::generate_export_filename( 'readers' ), $params, 1, 100, $chunked );
			$total         = $first->get_mock_total_rows();
			$reader_ids    = $this->sidecar_ids( $first );

			$this->assertCount( intdiv( $total, 2 ) + 1, $chunk_queries, "$sort: two at a time, until a chunk comes back short." );
			$this->assertSame( [ false ], array_values( array_unique( array_column( $chunk_queries, 'cache_results' ) ) ), "$sort: the list stays out of the object cache." );
			$this->assertCount( $total, $reader_ids, "$sort: the file holds one line per reader." );
			$this->assertSame( $this->screen_readers( $params ), $reader_ids, "$sort: the chunks join up in the screen's order." );
			$this->assertSame( $reader_ids, $this->listed_readers( $this->read_rows( $first ) ) );
		}

		// Readers who registered in the same second have no order on the screen, so the export settles it by ID, newest first like the sort.
		foreach ( array_values( $users ) as $user_id ) {
			$wpdb->update( $wpdb->users, [ 'user_registered' => '2026-01-01 00:00:00' ], [ 'ID' => $user_id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users
		}
		$tied = $this->sidecar_ids( $this->run_step( CSV_Exports::generate_export_filename( 'readers' ), [], 1, 100, $chunked ) );
		$this->assertEqualsCanonicalizing( $this->screen_readers( [] ), $tied, 'Every reader once, none lost between chunks.' );
		$by_id_desc = $tied;
		rsort( $by_id_desc );
		$this->assertSame( $by_id_desc, $tied );
	}

	/**
	 * A filter set no bigger than the screen's cap goes to step 1's user query
	 * as `include`, as the screen passes it; a bigger one is applied in PHP.
	 * Either way the same readers are listed.
	 */
	public function test_small_filter_set_is_passed_to_the_query_as_include() {
		$users        = $this->seed_export_fixtures()['users'];
		$params       = [ 'status' => [ 'on-hold' ] ];
		$id_query_args = [];
		add_action(
			'pre_user_query',
			function ( $query ) use ( &$id_query_args ) {
				if ( 'ID' === $query->query_vars['fields'] ) {
					$id_query_args[] = $query->query_vars;
				}
			}
		);

		$small = $this->run_step( CSV_Exports::generate_export_filename( 'readers' ), $params, 1, 100 );
		$this->assertCount( 1, $id_query_args );
		$this->assertSame( [ $users['carol'] ], array_map( 'intval', $id_query_args[0]['include'] ), 'The set goes to the query.' );
		$this->assertSame( [ $users['carol'] ], $this->sidecar_ids( $small ) );

		$over_limit    = get_class(
			new class() extends Readers_CSV_Exporter {
				const READER_ID_INCLUDE_LIMIT = 0;
			}
		);
		$id_query_args = [];
		$large         = $this->run_step( CSV_Exports::generate_export_filename( 'readers' ), $params, 1, 100, $over_limit );
		$this->assertSame( [], $id_query_args[0]['include'], 'Past the limit, the query reads every reader.' );
		$this->assertSame( [ $users['carol'] ], $this->sidecar_ids( $large ), 'And PHP narrows them to the same set.' );
	}

	/**
	 * A reader who registers while step 1 pages through readers shifts the
	 * later chunks by one. The reader that shift would repeat is listed once.
	 */
	public function test_signup_between_chunks_lists_no_reader_twice() {
		$this->seed_export_fixtures();
		$chunked = get_class(
			new class() extends Readers_CSV_Exporter {
				const READER_ID_CHUNK = 2;
			}
		);
		$signed_up = false;
		add_action(
			'pre_user_query',
			function ( $query ) use ( &$signed_up ) {
				// Just before the second chunk's query: the newest reader sorts first.
				if ( ! $signed_up && 'ID' === $query->query_vars['fields'] && 2 === (int) $query->query_vars['paged'] ) {
					$signed_up = true;
					self::factory()->user->create( [ 'user_login' => 'midrun' ] );
				}
			}
		);

		$reader_ids = $this->sidecar_ids( $this->run_step( CSV_Exports::generate_export_filename( 'readers' ), [], 1, 100, $chunked ) );

		$this->assertTrue( $signed_up );
		$this->assertSame( array_values( array_unique( $reader_ids ) ), $reader_ids, 'No reader is listed twice.' );
	}

	/**
	 * The readers are fixed at step 1 and paged from there: a reader who
	 * registers mid-run is not added, and progress counts readers.
	 */
	public function test_ids_resolved_once_and_paged() {
		$users    = $this->seed_export_fixtures()['users'];
		$filename = CSV_Exports::generate_export_filename( 'readers' );
		// A fixed order puts alice on step 1, where her two subscriptions write three rows for two readers.
		$by_name = [
			'orderby' => 'name',
			'order'   => 'asc',
		];
		$this->seed_export_subscription( 211, $users['alice'], 'active', [ 12, 'Print Weekly' ] );

		$first = $this->run_step( $filename, $by_name, 1, 2 );
		$this->assertFileExists( $first->get_reader_ids_file_path() );
		$total = $first->get_mock_total_rows();
		$this->assertGreaterThanOrEqual( count( $users ), $total );
		$this->assertCount( 3, $first->get_prepared_row_data() );
		$this->assertSame( 2, $first->get_total_exported(), 'Progress counts readers, not rows.' );

		$late = self::factory()->user->create( [ 'user_login' => 'late' ] );

		[ $last, $steps ] = $this->run_to_end( $filename, $by_name, 2, 2 );
		$this->assertSame( (int) ceil( $total / 2 ), $steps + 1 );
		$this->assertSame( $total, $last->get_mock_total_rows(), 'Every step counts the readers fixed at step 1.' );
		$this->assertFalse( $last->ended_short() );

		$listed = $this->listed_readers( $this->read_rows( $last ) );
		$this->assertCount( $total, $listed, 'Each reader is listed, with no filter to leave one out.' );
		$this->assertNotContains( $late, $listed );

		$this->assertContains( $late, $this->listed_readers( $this->export_readers( [] ) ), 'A new run lists the new reader.' );
	}

	/**
	 * A reader deleted after step 1 is skipped, and the run still finishes.
	 */
	public function test_reader_deleted_mid_run_is_skipped() {
		$users    = $this->seed_export_fixtures()['users'];
		$filename = CSV_Exports::generate_export_filename( 'readers' );
		// A fixed order, so the deleted reader is on a step that has not run yet.
		$by_name = [
			'orderby' => 'name',
			'order'   => 'asc',
		];

		$first = $this->run_step( $filename, $by_name, 1, 2 );
		$ids   = $this->sidecar_ids( $first );
		// A reader with no orders: deleting one with orders runs the contact sync's WooCommerce lookups, which the mocks can't serve.
		$deleted = $users['leo'];
		$this->assertGreaterThan( 1, array_search( $deleted, $ids, true ), 'The reader is on a later step.' );
		self::delete_user( $deleted );

		[ $last ] = $this->run_to_end( $filename, $by_name, 2, 2 );

		$this->assertSame( 100, $last->get_percent_complete() );
		$this->assertFalse( $last->ended_short() );
		$listed = $this->listed_readers( $this->read_rows( $last ) );
		$this->assertNotContains( $deleted, $listed );
		$this->assertCount( count( $ids ) - 1, $listed );
	}

	/**
	 * A column added by an extension is on every row, and empty on a blank row.
	 */
	public function test_blank_row_carries_extension_columns_empty() {
		$users = $this->seed_export_fixtures()['users'];
		add_filter( 'newspack_subscriptions_export_headers', fn( $columns ) => $columns + [ 'shipping_zone' => 'Shipping Zone' ] );
		add_filter( 'newspack_subscriptions_export_row', fn( $row ) => $row + [ 'shipping_zone' => 'Zone 1' ] );

		$rows = $this->export_readers( [] );

		$this->assertSame( '', $this->rows_for( $rows, $users['leo'] )[0]['shipping_zone'] );
		$this->assertSame( 'Zone 1', $this->rows_for( $rows, $users['alice'] )[0]['shipping_zone'] );

		// The row itself carries the column, so a later filter reading it sees no undefined index.
		$exporter = $this->run_step( CSV_Exports::generate_export_filename( 'readers' ), [ 'search' => 'leo' ], 1, 100 );
		$blank    = $exporter->get_prepared_row_data();
		$this->assertCount( 1, $blank );
		$this->assertArrayHasKey( 'shipping_zone', $blank[0] );
		$this->assertSame( '', $blank[0]['shipping_zone'] );
		$this->assertSame( [], array_diff_key( $exporter->get_column_names(), $blank[0] ), 'A blank row has every column.' );
	}

	/**
	 * Ending the run removes the reader-ID file, and only that file: the CSV
	 * stays for its download.
	 */
	public function test_sidecar_removed_when_run_completes() {
		$this->seed_export_fixtures();

		$exporter = $this->run_step( CSV_Exports::generate_export_filename( 'readers' ), [], 1, 100 );
		$this->assertSame( 100, $exporter->get_percent_complete() );
		$this->assertFileExists( $exporter->get_reader_ids_file_path() );

		$exporter->clear_pinned_total();

		$this->assertFileDoesNotExist( $exporter->get_reader_ids_file_path() );
		$this->assertFileExists( $exporter->get_export_file_path() );
	}

	/**
	 * When the reader-ID file can't be written, the run stops at step 1 with an
	 * empty data file it says should hold rows: the condition on which the AJAX
	 * handler reports that the export file could not be written.
	 */
	public function test_failed_sidecar_write_fails_the_run() {
		$this->seed_export_fixtures();
		$exporter = new Readers_CSV_Exporter();
		$exporter->set_filename( CSV_Exports::generate_export_filename( 'readers' ) );
		$exporter->set_export_config( [] );
		$exporter->set_limit( 100 );
		$exporter->set_page( 1 );
		$sidecar = $exporter->get_reader_ids_file_path();
		// A directory where the file goes makes the write fail, even for root.
		mkdir( $sidecar ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.directory_mkdir

		// The failed write raises a warning, as it would on a real site.
		set_error_handler( fn() => true, E_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		try {
			$exporter->generate_file();
		} finally {
			restore_error_handler();
			rmdir( $sidecar ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.directory_rmdir
		}

		$this->assertSame( [], $exporter->get_prepared_row_data(), 'No rows without a reader list.' );
		$this->assertSame( 100, $exporter->get_percent_complete(), 'The run ends at step 1.' );
		$this->assertFalse( $exporter->ended_short() );
		$this->assertTrue( $exporter->expects_written_rows() );
		clearstatcache();
		$this->assertSame( 0, filesize( $exporter->get_export_file_path() ) );
	}

	/**
	 * A reader-ID file gone between steps ends the run, flagged as short.
	 */
	public function test_lost_sidecar_ends_the_run_short() {
		$this->seed_export_fixtures();
		$filename = CSV_Exports::generate_export_filename( 'readers' );
		$first    = $this->run_step( $filename, [], 1, 2 );
		unlink( $first->get_reader_ids_file_path() ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink

		$second = $this->run_step( $filename, [], 2, 2 );

		$this->assertTrue( $second->ended_short() );
		$this->assertSame( 100, $second->get_percent_complete() );
		$this->assertSame( [], $second->get_prepared_row_data() );
	}

	/**
	 * Each step takes 25 readers, adjustable through WooCommerce's batch-limit filter.
	 */
	public function test_batch_limit_defaults_to_25_and_is_filterable() {
		$this->assertSame( 25, ( new Readers_CSV_Exporter() )->get_limit() );

		add_filter( 'woocommerce_newspack_readers_export_batch_limit', fn() => 7 );
		$this->assertSame( 7, ( new Readers_CSV_Exporter() )->get_limit() );
	}
}
