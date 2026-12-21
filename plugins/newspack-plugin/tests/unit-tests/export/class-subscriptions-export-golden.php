<?php
/**
 * Pins the Subscriptions CSV export output to golden files.
 *
 * @package Newspack\Tests
 */

use Newspack\Print_Products;
use Newspack\Subscriptions_CSV_Exporter;

require_once dirname( __DIR__, 2 ) . '/mocks/wc-mocks.php';
require_once dirname( __DIR__, 2 ) . '/mocks/wcs-gifting-mock.php';
require_once dirname( __DIR__, 3 ) . '/includes/export/class-subscriptions-csv-exporter.php';
require_once __DIR__ . '/traits/trait-readers-export-fixtures.php';

/**
 * Exports the fixture subscriptions and compares the CSV with the files in
 * tests/fixtures/csv-export. Any change to the export's output fails here.
 *
 * To rewrite the files after an intended change, set NEWSPACK_REGENERATE_GOLDEN=1
 * where PHPUnit runs, then review the diff. `n test-php` doesn't pass it into
 * the container, so call the container's test script directly. Use the
 * container that mounts the checkout being changed, since the files are
 * written there: newspack_dev for the main checkout, or newspack_env_<name>
 * (dashes in the name become underscores) for an isolated env's worktree.
 *
 *     docker exec -e NEWSPACK_REGENERATE_GOLDEN=1 newspack_dev \
 *         /var/scripts/test-php.sh newspack-plugin --group csv-export
 *
 * @group csv-export
 */
class Newspack_Test_Subscriptions_Export_Golden extends WP_UnitTestCase {

	use Readers_Export_Fixtures;

	/**
	 * Clear the mock stores the fixtures write to.
	 */
	public function set_up() {
		parent::set_up();
		global $wcs_mock_subscription_search_results, $wcs_mock_hpos_enabled, $wcs_mock_orders_with_meta_query_args;
		$wcs_mock_subscription_search_results = [];
		$wcs_mock_hpos_enabled                = false;
		$wcs_mock_orders_with_meta_query_args = null;
		unset( $GLOBALS['wcs_mock_orders_with_meta_query_result'] );
		WCS_Customer_Store::$mock_user_subscription_ids = [];
	}

	/**
	 * Remove the export files and gifts the test staged.
	 */
	public function tear_down() {
		newspack_test_remove_export_files();
		WCS_Gifting::$recipients = [];
		Print_Products::reset_cache();
		parent::tear_down();
	}

	/**
	 * The default export, one row per subscription, stays the same.
	 */
	public function test_default_export_matches_golden() {
		$fixtures = $this->seed_export_fixtures();
		$exporter = new Subscriptions_CSV_Exporter();
		$exporter->set_filename( 'newspack-subscriptions-export-golden.csv' );

		$this->assert_matches_golden( $exporter, 'subscriptions-default.csv', $fixtures['users'] );
	}

	/**
	 * The per-member export, one row per reader with access, stays the same.
	 */
	public function test_per_member_export_matches_golden() {
		$fixtures = $this->seed_export_fixtures();
		$exporter = new Subscriptions_CSV_Exporter();
		$exporter->set_filename( 'newspack-subscriptions-export-golden-per-member.csv' );
		$exporter->set_export_config( [ 'per_member' => true ] );

		$this->assert_matches_golden( $exporter, 'subscriptions-per-member.csv', $fixtures['users'] );
	}

	/**
	 * A site with no print product gets no Print column, in either file, even
	 * outside an export run. The two golden files above pin the run path (they
	 * name a run, so the exporter reads its pinned print set); this exporter
	 * names none, so it reads the live set.
	 */
	public function test_no_print_column_without_print_products() {
		$this->seed_export_fixtures();
		foreach ( [ [], [ 'per_member' => true ] ] as $config ) {
			$exporter = new Subscriptions_CSV_Exporter();
			$exporter->set_export_config( $config );
			$this->assertArrayNotHasKey( 'print', $exporter->get_column_names() );
		}
	}

	/**
	 * Once a product is print, the per-member export ends its core columns with
	 * Print. It says Yes on the row of each print subscription's holder, the
	 * owner or the gift recipient, and stays blank on a group member's row.
	 */
	public function test_per_member_print_matches_golden() {
		$fixtures = $this->seed_export_fixtures();
		$this->mark_export_fixture_print( 12, 13 );
		$exporter = new Subscriptions_CSV_Exporter();
		$exporter->set_filename( 'newspack-subscriptions-export-golden-per-member-print.csv' );
		$exporter->set_export_config( [ 'per_member' => true ] );

		$this->assert_matches_golden( $exporter, 'subscriptions-per-member-print.csv', $fixtures['users'] );
	}

	/**
	 * Run the export in one page and compare it with a golden file.
	 *
	 * @param Subscriptions_CSV_Exporter $exporter Exporter, configured.
	 * @param string                     $golden   Golden file name.
	 * @param array<string,int>          $users    User ID, keyed by login.
	 */
	private function assert_matches_golden( Subscriptions_CSV_Exporter $exporter, string $golden, array $users ): void {
		$exporter->set_limit( 100 );
		$exporter->set_page( 1 );
		$exporter->generate_file();

		// The batch mock writes rows only, so add the header line the real export starts with.
		$csv    = $this->csv_line( array_values( $exporter->get_column_names() ) );
		$csv   .= file_get_contents( $exporter->get_export_file_path() ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
		$actual = $this->normalize_ids( $csv, array_keys( $exporter->get_column_names() ), $users );

		$path = dirname( __DIR__, 2 ) . '/fixtures/csv-export/' . $golden;
		if ( '1' === getenv( 'NEWSPACK_REGENERATE_GOLDEN' ) ) {
			wp_mkdir_p( dirname( $path ) );
			file_put_contents( $path, $actual ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents
			$this->markTestIncomplete( "Wrote $golden." );
		}

		$this->assertFileExists( $path, "Missing $golden. Set NEWSPACK_REGENERATE_GOLDEN=1 to create it; see the class docblock." );
		$this->assertSame( file_get_contents( $path ), $actual ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
	}

	/**
	 * Replace the user IDs in the ID columns with `{{login}}`.
	 *
	 * User IDs change from run to run. Only the ID columns are touched, because
	 * a bare number elsewhere (a product ID, a quantity) can match a user ID.
	 *
	 * @param string            $csv     CSV text with a header line.
	 * @param string[]          $columns Column IDs, in the CSV's column order.
	 * @param array<string,int> $users   User ID, keyed by login.
	 * @return string CSV text.
	 */
	private function normalize_ids( string $csv, array $columns, array $users ): string {
		$logins_by_id = array_flip( $users );
		$id_columns   = [ 'customer_id', 'member_id' ];
		$lines        = [];
		$header       = null;
		$stream       = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_read_fopen
		fwrite( $stream, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite
		rewind( $stream );
		while ( false !== ( $row = fgetcsv( $stream, 0, ',', '"', '' ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.Found
			if ( null === $header ) {
				$header = $row;
			} else {
				foreach ( $row as $index => $value ) {
					if ( in_array( $columns[ $index ], $id_columns, true ) && isset( $logins_by_id[ (int) $value ] ) ) {
						$row[ $index ] = '{{' . $logins_by_id[ (int) $value ] . '}}';
					}
				}
			}
			$lines[] = $this->csv_line( $row );
		}
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return implode( '', $lines );
	}

	/**
	 * Encode one CSV line, as the export does.
	 *
	 * @param array $row Cell values.
	 * @return string The line, with its line break.
	 */
	private function csv_line( array $row ): string {
		$stream = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_read_fopen
		fputcsv( $stream, $row, ',', '"', "\0" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fputcsv
		rewind( $stream );
		$line = stream_get_contents( $stream );
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $line;
	}
}
