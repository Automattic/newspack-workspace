<?php
/**
 * Tests the CSV_Exports controller helpers and the shared exporter base.
 *
 * @package Newspack\Tests
 */

use Newspack\CSV_Exports;
use Newspack\Print_Products;
use Newspack\CSV_Batch_Exporter;
use Newspack\Users_CSV_Exporter;
use Newspack\User_Meta_Columns;

require_once dirname( __DIR__, 2 ) . '/mocks/wc-mocks.php';
require_once dirname( __DIR__, 3 ) . '/includes/export/class-users-csv-exporter.php';

/**
 * Test the export-filename contract (the security property binding a
 * filename to its capability-checked type), the streamed save_to(), the
 * stale-file cleanup sweep, and the export-options boundary the dialog and
 * the CLI both post through.
 *
 * @group csv-export
 */
class Newspack_Test_CSV_Exports extends WP_UnitTestCase {

	/**
	 * The meta-key list is cached in a transient that outlives the per-test
	 * transaction rollback.
	 */
	public function set_up() {
		parent::set_up();
		User_Meta_Columns::flush_available_keys();
		global $products_database;
		$products_database = [];
		Print_Products::reset_cache();
	}

	/**
	 * Forget the products, the print lookups and the dialogs a test rendered.
	 */
	public function tear_down() {
		global $products_database;
		$products_database = [];
		Print_Products::reset_cache();
		// The rendered-dialog list lasts a request; clear it as a new request would.
		( new ReflectionProperty( CSV_Exports::class, 'rendered_types' ) )->setValue( null, [] );
		parent::tear_down();
	}

	/**
	 * Generated filenames carry the type prefix (binding them to their
	 * export type) and an unguessable random suffix.
	 */
	public function test_generate_export_filename() {
		$first  = CSV_Exports::generate_export_filename( 'subscriptions' );
		$second = CSV_Exports::generate_export_filename( 'subscriptions' );

		$this->assertStringStartsWith( 'newspack-subscriptions-export-', $first );
		$this->assertStringEndsWith( '.csv', $first );
		$this->assertNotSame( $first, $second, 'The random suffix must differ between runs.' );
		$this->assertTrue( CSV_Exports::validate_export_filename( $first, 'subscriptions' ) );
	}

	/**
	 * A filename generated for one export type must not validate for
	 * another: capability checks are per-type, so accepting a cross-type
	 * filename would let a subscriptions-capable user download a users
	 * export through the subscriptions code path.
	 */
	public function test_validate_export_filename_binds_type() {
		$users_filename = CSV_Exports::generate_export_filename( 'users' );
		$this->assertTrue( CSV_Exports::validate_export_filename( $users_filename, 'users' ) );
		$this->assertFalse( CSV_Exports::validate_export_filename( $users_filename, 'subscriptions' ) );
		$this->assertFalse( CSV_Exports::validate_export_filename( 'evil.csv', 'users' ) );
	}

	/**
	 * Streaming save_to() writes headers + data to the destination and removes the
	 * temp files only on success; a failed destination keeps them so the
	 * completed multi-batch export isn't destroyed.
	 */
	public function test_save_to_streams_and_preserves_temp_files_on_failure() {
		$exporter = new Users_CSV_Exporter();
		$exporter->set_filename( CSV_Exports::generate_export_filename( 'users' ) );
		$temp_file = $exporter->get_export_file_path();
		file_put_contents( $temp_file, "row1,data\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents

		// Failed write (nonexistent directory): temp file survives.
		$this->assertFalse( $exporter->save_to( '/nonexistent-dir-' . wp_rand() . '/out.csv' ) );
		$this->assertFileExists( $temp_file, 'A failed write must not destroy the assembled export.' );

		// Successful write: headers + data land in the destination, temp file removed.
		$destination = trailingslashit( sys_get_temp_dir() ) . 'csv-exports-test-' . wp_rand() . '.csv';
		$this->assertTrue( $exporter->save_to( $destination ) );
		$saved_csv = file_get_contents( $destination ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
		$this->assertStringContainsString( 'User ID', $saved_csv, 'The headers row must be written first.' );
		$this->assertStringContainsString( 'row1,data', $saved_csv );
		$this->assertFileDoesNotExist( $temp_file );
		unlink( $destination ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink
	}

	/**
	 * A missing data temp file means the export data is gone; save_to() must
	 * fail rather than deliver a headers-only CSV reported as success.
	 */
	public function test_save_to_fails_without_data_file() {
		$exporter = new Users_CSV_Exporter();
		$exporter->set_filename( CSV_Exports::generate_export_filename( 'users' ) );
		$destination = trailingslashit( sys_get_temp_dir() ) . 'csv-exports-test-' . wp_rand() . '.csv';

		$this->assertFalse( $exporter->save_to( $destination ) );

		if ( file_exists( $destination ) ) {
			unlink( $destination ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink
		}
	}

	/**
	 * The cleanup sweep removes only export files older than a day.
	 */
	public function test_cleanup_stale_files() {
		$dir           = trailingslashit( CSV_Batch_Exporter::get_exports_dir() );
		$stale         = $dir . 'stale-test.csv';
		$stale_headers = $dir . 'stale-test.csv.headers';
		$fresh         = $dir . 'fresh-test.csv';
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_touch, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink
		file_put_contents( $stale, 'x' );
		touch( $stale, time() - 2 * DAY_IN_SECONDS );
		file_put_contents( $stale_headers, 'x' );
		touch( $stale_headers, time() - 2 * DAY_IN_SECONDS );
		file_put_contents( $fresh, 'x' );

		CSV_Exports::cleanup_stale_files();

		$this->assertFileDoesNotExist( $stale );
		$this->assertFileDoesNotExist( $stale_headers, 'The sweep must also cover the .csv.headers companion files.' );
		$this->assertFileExists( $fresh );
		unlink( $fresh );
		// phpcs:enable
	}

	/**
	 * The export dialog is client-supplied input, so every option it sends is
	 * validated against a known set and dropped when it does not match. This
	 * is the boundary that keeps an arbitrary role, status, delimiter or date
	 * out of the export query and out of gmdate().
	 */
	public function test_sanitize_export_config_rejects_unknown_values() {
		$config = CSV_Exports::sanitize_export_config(
			[
				'date_from'             => '2026-02-30',
				'date_to'               => 'yesterday',
				'delimiter'             => 'tilde',
				'roles'                 => [ 'subscriber', 'not_a_role' ],
				'statuses'              => [ 'active', 'not_a_status' ],
				'meta_keys'             => [ 'never_written' ],
				'per_member'            => '1',
				'include_complimentary' => '1',
				'print_only'            => '1',
			],
			'users'
		);

		$this->assertArrayNotHasKey( 'date_from', $config, 'February 30th is not a date.' );
		$this->assertArrayNotHasKey( 'date_to', $config );
		$this->assertArrayNotHasKey( 'delimiter', $config, 'An unoffered delimiter falls back to the exporter default.' );
		$this->assertSame( [ 'subscriber' ], $config['roles'] );
		$this->assertSame( CSV_Exports::DEFAULT_DATE_FORMAT, $config['date_format'] );
		$this->assertArrayNotHasKey( 'statuses', $config, 'Statuses belong to the subscriptions export only.' );
		$this->assertArrayNotHasKey( 'per_member', $config, 'Per-member rows belong to the subscriptions export only.' );
		$this->assertArrayNotHasKey( 'include_complimentary', $config, 'Complimentary subscriptions belong to the subscriptions export only.' );
		$this->assertArrayNotHasKey( 'print_only', $config, 'Print only belongs to the exports of subscription rows.' );
		$this->assertSame( [], $config['meta_keys'], 'A meta key the site does not store is not exportable.' );

		$subscriptions = CSV_Exports::sanitize_export_config(
			[
				'statuses'              => [ 'active', 'not_a_status' ],
				'per_member'            => '1',
				'include_complimentary' => '1',
				'print_only'            => '1',
			],
			'subscriptions'
		);
		$this->assertSame( [ 'wc-active' ], $subscriptions['statuses'] );
		$this->assertTrue( $subscriptions['per_member'] );
		$this->assertTrue( $subscriptions['include_complimentary'] );
		$this->assertTrue( $subscriptions['print_only'] );
		$this->assertArrayNotHasKey( 'roles', $subscriptions );
	}

	/**
	 * The Readers screen's own filters choose the readers export's rows, so its
	 * config keeps only how the file is written, the delimiter and the date
	 * format, and "Print only", which the screen has no filter for.
	 */
	public function test_sanitize_export_config_readers_keeps_only_file_format_and_print_only() {
		$config = CSV_Exports::sanitize_export_config(
			[
				'selection_submitted'   => '1',
				'date_from'             => '2026-01-01',
				'delimiter'             => 'semicolon',
				'date_format'           => 'd/m/Y',
				'roles'                 => [ 'subscriber' ],
				'statuses'              => [ 'active' ],
				'per_member'            => '1',
				'include_complimentary' => '1',
				'print_only'            => '1',
			],
			'readers'
		);

		$this->assertSame(
			[
				'delimiter'   => ';',
				'date_format' => 'd/m/Y',
				'print_only'  => true,
			],
			$config
		);
	}

	/**
	 * The dialog's list of meta keys stops at MAX_KEYS, so above that it also
	 * offers a field for typing the keys it cannot show. What is typed is a
	 * way to name a key, not a way past the boundary: it is split, trimmed and
	 * then validated exactly like a picked key.
	 */
	public function test_sanitize_export_config_takes_typed_meta_keys() {
		$user_id = self::factory()->user->create();
		update_user_meta( $user_id, 'reader_zip_code', '07079' );
		update_user_meta( $user_id, 'reader_subjects', 'History' );

		$config = CSV_Exports::sanitize_export_config(
			[
				'meta_keys'       => [ 'reader_subjects' ],
				'meta_keys_extra' => " reader_zip_code ,, never_written\n",
			],
			'users'
		);

		$this->assertSame( [ 'reader_subjects', 'reader_zip_code' ], $config['meta_keys'] );
	}

	/**
	 * A range entered back to front is read as the range the admin meant,
	 * rather than exporting nothing.
	 */
	public function test_sanitize_export_config_swaps_a_reversed_date_range() {
		$config = CSV_Exports::sanitize_export_config(
			[
				'date_from' => '2026-06-30',
				'date_to'   => '2026-01-01',
			],
			'users'
		);

		$this->assertSame( '2026-01-01', $config['date_from'] );
		$this->assertSame( '2026-06-30', $config['date_to'] );
	}

	/**
	 * The custom date format is free text, so it is length-capped; an empty
	 * one falls back to the default rather than producing blank dates.
	 */
	public function test_sanitize_export_config_custom_date_format() {
		$custom = CSV_Exports::sanitize_export_config(
			[
				'date_format'        => 'custom',
				'date_format_custom' => str_repeat( 'Y', 100 ),
			],
			'users'
		);
		$this->assertSame( str_repeat( 'Y', CSV_Exports::MAX_CUSTOM_DATE_FORMAT_LENGTH ), $custom['date_format'] );

		$empty = CSV_Exports::sanitize_export_config(
			[
				'date_format'        => 'custom',
				'date_format_custom' => '',
			],
			'users'
		);
		$this->assertSame( CSV_Exports::DEFAULT_DATE_FORMAT, $empty['date_format'] );
	}

	/**
	 * Date columns follow the chosen format, and a value that cannot be parsed
	 * is passed through untouched rather than becoming an epoch date.
	 */
	public function test_format_export_date() {
		$exporter = new Users_CSV_Exporter();

		$this->assertSame( '2026-05-14 09:00:00', $exporter->format_export_date( '2026-05-14 09:00:00' ), 'Without a config the default format is a passthrough.' );

		$exporter->set_export_config( [ 'date_format' => 'd/m/Y' ] );
		$this->assertSame( '14/05/2026', $exporter->format_export_date( '2026-05-14 09:00:00' ) );
		$this->assertSame( '', $exporter->format_export_date( '' ) );
		$this->assertSame( 'not a date', $exporter->format_export_date( 'not a date' ) );
	}

	/**
	 * The WooCommerce exporter constructor pins the column set, but the export
	 * options that decide which optional columns exist only arrive afterwards.
	 * Setting the config therefore has to recompute the columns, or the header
	 * row and the prepared rows disagree about the file's shape.
	 */
	public function test_setting_the_config_recomputes_the_column_set() {
		$user_id = self::factory()->user->create();
		update_user_meta( $user_id, 'reader_zip_code', '07079' );

		$exporter = new Users_CSV_Exporter();
		$this->assertArrayNotHasKey( 'meta_reader_zip_code', $exporter->get_column_names() );

		$exporter->set_export_config( [ 'meta_keys' => [ 'reader_zip_code' ] ] );
		$this->assertArrayHasKey( 'meta_reader_zip_code', $exporter->get_column_names() );
	}

	/**
	 * The delimiter chosen in the dialog reaches the file writer.
	 */
	public function test_export_config_sets_the_delimiter() {
		$exporter = new Users_CSV_Exporter();
		$this->assertSame( ',', $exporter->get_delimiter() );

		$exporter->set_export_config( CSV_Exports::sanitize_export_config( [ 'delimiter' => 'semicolon' ], 'users' ) );
		$this->assertSame( ';', $exporter->get_delimiter() );
	}

	/**
	 * The modal options the PHP dialog and the Readers modal share list exactly
	 * the delimiters and date formats the sanitizer accepts, in the same order.
	 */
	public function test_modal_options_match_constants() {
		$options = CSV_Exports::get_modal_options();

		$this->assertSame( array_keys( CSV_Exports::DELIMITERS ), array_keys( $options['delimiters'] ) );
		$this->assertSame( CSV_Exports::DATE_FORMATS, array_keys( $options['dateFormats'] ) );
		$this->assertSame( 'Comma', $options['delimiters']['comma'] );
		$this->assertSame( gmdate( 'Y-m-d', CSV_Exports::DATE_FORMAT_SAMPLE ) . ' (Y-m-d)', $options['dateFormats']['Y-m-d'] );
		$this->assertSame(
			[
				'hasAny'   => false,
				'unmarked' => [
					'items' => [],
					'total' => 0,
				],
			],
			$options['printProducts']
		);
	}

	/**
	 * Register a mock subscription product that ships.
	 *
	 * @param int    $id   Product ID.
	 * @param string $name Product name.
	 */
	private function create_shipping_product( int $id, string $name ): void {
		wc_create_mock_product(
			[
				'id'      => $id,
				'name'    => $name,
				'type'    => 'subscription',
				'status'  => 'publish',
				'virtual' => false,
			]
		);
	}

	/**
	 * Render the subscriptions list's export button and the dialogs the footer
	 * then prints, as an admin who may export subscriptions.
	 *
	 * @return string The dialogs' HTML.
	 */
	private function render_subscriptions_modal(): string {
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin );
		wp_get_current_user()->add_cap( 'manage_woocommerce' );
		ob_start();
		CSV_Exports::render_subscriptions_button_hpos( 'shop_subscription', 'top' );
		ob_end_clean();
		ob_start();
		CSV_Exports::render_export_modals();
		return ob_get_clean();
	}

	/**
	 * With no product marked print, the subscriptions dialog lists the shipping
	 * products nobody marked, each linked to its editor. Once one is marked the
	 * notice goes, and the "Print only" option stays.
	 */
	public function test_modal_lists_unmarked_products_when_none_marked() {
		$this->create_shipping_product( 12, 'Print Weekly' );

		$modal = $this->render_subscriptions_modal();
		$this->assertStringContainsString( 'name="print_only"', $modal );
		$this->assertStringContainsString( 'Print subscriptions only', $modal );
		$this->assertStringContainsString( 'Print rows come from subscription products marked “Includes print delivery”.', $modal );
		$this->assertStringContainsString( 'No subscription product is marked “Includes print delivery” yet, so “Print subscriptions only” exports an empty file.', $modal );
		$this->assertStringContainsString( 'These subscription products ship but aren’t marked:', $modal );
		$this->assertStringContainsString( 'Print Weekly', $modal );
		$this->assertStringContainsString( 'href="' . esc_url( admin_url( 'post.php?post=12&action=edit' ) ) . '"', $modal );
		// The checkbox names the warning as a description, so a screen reader hears it with the option.
		$this->assertStringContainsString( 'aria-describedby="newspack-csv-export-modal-subscriptions-print-only-desc newspack-csv-export-modal-subscriptions-print-only-warning"', $modal );
		$this->assertStringContainsString( '<p id="newspack-csv-export-modal-subscriptions-print-only-warning">No subscription product is marked', $modal );

		wc_get_product( 12 )->update_meta_data( Print_Products::META_KEY, 'yes' );
		Print_Products::reset_cache();
		$modal = $this->render_subscriptions_modal();
		$this->assertStringContainsString( 'name="print_only"', $modal );
		$this->assertStringContainsString( 'aria-describedby="newspack-csv-export-modal-subscriptions-print-only-desc"', $modal );
		$this->assertStringNotContainsString( 'newspack-csv-export-modal__print-notice', $modal );
	}

	/**
	 * The notice lists ten products, then counts the rest.
	 */
	public function test_modal_counts_unmarked_products_past_ten() {
		for ( $id = 501; $id <= 512; $id++ ) {
			$this->create_shipping_product( $id, 'Weekly ' . $id );
		}

		$modal = $this->render_subscriptions_modal();
		$this->assertStringContainsString( 'Weekly 510', $modal );
		$this->assertStringNotContainsString( 'Weekly 511', $modal );
		$this->assertStringContainsString( 'and 2 more', $modal );
	}
}
