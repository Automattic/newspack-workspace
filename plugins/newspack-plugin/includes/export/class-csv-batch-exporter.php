<?php
/**
 * Newspack base class for batched CSV exporters.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Shared surface for Newspack CSV exporters: captured list params and temp
 * files staged in a hardened uploads subdirectory.
 *
 * This class must only be loaded after WooCommerce's WC_CSV_Batch_Exporter
 * abstract (see CSV_Exports::load_exporter_dependencies()).
 */
abstract class CSV_Batch_Exporter extends \WC_CSV_Batch_Exporter {

	/**
	 * Captured admin list query params (parsed query string).
	 *
	 * @var array
	 */
	protected $list_params = [];

	/**
	 * Export options chosen in the export modal.
	 *
	 * @var array
	 */
	protected $export_config = [];

	/**
	 * Set the captured list-table query params driving this export.
	 *
	 * @param array $params Parsed query-string params from the admin list.
	 */
	public function set_list_params( array $params ): void {
		$this->list_params = $params;
	}

	/**
	 * Set the export options chosen in the export modal (already sanitized by
	 * CSV_Exports::sanitize_export_config()).
	 *
	 * @param array $config Export config.
	 */
	public function set_export_config( array $config ): void {
		$this->export_config = $config;
		if ( ! empty( $config['delimiter'] ) ) {
			$this->delimiter = $config['delimiter'];
		}
		// The parent constructor fixes the column set before the config
		// arrives, so recompute it: the config decides whether optional
		// columns are part of this export.
		$this->set_column_names( $this->get_default_column_names() );
	}

	/**
	 * Get the export config.
	 *
	 * @return array
	 */
	public function get_export_config(): array {
		return $this->export_config;
	}

	/**
	 * Render a date column using the format chosen for this export.
	 *
	 * Every date column goes through here, so a publisher's chosen format
	 * applies uniformly. An unparseable value is passed through untouched
	 * rather than silently becoming an epoch date.
	 *
	 * @param string $date Date in MySQL format, or ''.
	 * @return string
	 */
	public function format_export_date( string $date ): string {
		$format = $this->export_config['date_format'] ?? '';
		if ( '' === $date || '' === $format || CSV_Exports::DEFAULT_DATE_FORMAT === $format ) {
			return $date;
		}
		$timestamp = strtotime( $date );
		if ( false === $timestamp ) {
			return $date;
		}
		return gmdate( $format, $timestamp );
	}

	/**
	 * Transient key holding this run's pinned total row count. The export
	 * filename is unique per run, so a later run always recounts.
	 *
	 * @return string
	 */
	private function get_pinned_total_transient(): string {
		return 'newspack_export_total_' . md5( $this->get_filename() );
	}

	/**
	 * Set the run's total row count, pinned to what the first page counted.
	 *
	 * Paging is by offset over a live query, so the total is recounted on
	 * every page. That is fine while the result set only grows (new rows are
	 * ID-ascending and land past the moving window), but a set that *shrinks*
	 * mid-run — a hard delete, or more commonly a status change dropping a row
	 * out of a status-filtered view when a renewal/expiration action fires —
	 * shrinks the total too, and the run's cumulative exported count can pass
	 * it. The export would then report 100% and hand the publisher a truncated
	 * CSV presented as complete.
	 *
	 * Pinning the total to page 1 keeps the run paging until a page comes back
	 * empty, which is what both surfaces flag as a possibly-incomplete
	 * snapshot (see ended_short()). Rows that slid back into an already-
	 * consumed offset are still missed — closing that would mean snapshotting
	 * the entire ID set and replaying it as post__in on every page, which does
	 * not scale on the large sites where the race is likeliest.
	 *
	 * The pin lives for a day — the same window the export files themselves
	 * get from CSV_Exports::cleanup_stale_files() — and every page slides that
	 * window forward, so a run measured in hours (a six-figure export is
	 * thousands of AJAX steps at 50 rows each, and a CLI run is no faster)
	 * keeps its pin instead of quietly reverting to the live recount the pin
	 * exists to avoid. Both surfaces delete it once the run is over.
	 *
	 * @param int $live_total Total rows the current page's query reported.
	 */
	protected function pin_total_rows( int $live_total ): void {
		$transient = $this->get_pinned_total_transient();
		if ( 1 === $this->get_page() ) {
			\set_transient( $transient, $live_total, DAY_IN_SECONDS );
			$this->total_rows = $live_total;
			return;
		}
		$pinned = \get_transient( $transient );
		if ( false === $pinned ) {
			// Expired, or evicted by a persistent object cache: the run has
			// lost its pin and falls back to the live count for what remains.
			$this->total_rows = $live_total;
			return;
		}
		\set_transient( $transient, (int) $pinned, DAY_IN_SECONDS );
		$this->total_rows = (int) $pinned;
	}

	/**
	 * Drop this run's pinned total. Called by both surfaces once the run is
	 * over, so a finished export doesn't leave a transient sitting for a day.
	 */
	public function clear_pinned_total(): void {
		\delete_transient( $this->get_pinned_total_transient() );
	}

	/**
	 * Whether the page just generated wrote no rows at all, meaning the offset
	 * walked past the end of a result set that shrank mid-run.
	 *
	 * The parent's get_total_exported() assumes every prior page was full, so
	 * comparing it against the pages already consumed isolates exactly "this
	 * page contributed nothing".
	 *
	 * @return bool
	 */
	public function page_was_empty(): bool {
		return $this->get_total_exported() <= ( $this->get_page() - 1 ) * $this->get_limit();
	}

	/**
	 * Whether the data file should hold rows by now, so an empty one means it
	 * could not be written.
	 *
	 * @return bool
	 */
	public function expects_written_rows(): bool {
		return $this->get_total_exported() > 0;
	}

	/**
	 * Whether the run ended short of the rows it set out to export, and so
	 * produced a CSV that may be missing rows that still exist.
	 *
	 * Reaching an empty page past the first one always means that: a complete
	 * run ends on a *non-empty* page, with the exported count meeting the
	 * pinned total (a short final page included). The page guard keeps a
	 * legitimately empty result set — where page 1 is empty and
	 * get_percent_complete() reports 100 against a zero total — from being
	 * flagged.
	 *
	 * This, rather than a percentage below 100, is what both surfaces gate
	 * their incomplete-export warnings on. The parent's get_total_exported()
	 * assumes every prior page was full, so after a partial page the count
	 * catches back up on the terminal empty page and the percentage reads
	 * exactly 100 over a short file — silence on precisely the sub-page
	 * shrinkage that is the likelier case.
	 *
	 * @return bool
	 */
	public function ended_short(): bool {
		return $this->get_page() > 1 && $this->page_was_empty();
	}

	/**
	 * The billing/shipping address columns shared by the exporters
	 * (subscriptions read them from the subscription, users from user meta).
	 *
	 * @return array Column id => translated label.
	 */
	public static function get_address_column_labels(): array {
		return [
			'billing_first_name'  => __( 'Billing First Name', 'newspack-plugin' ),
			'billing_last_name'   => __( 'Billing Last Name', 'newspack-plugin' ),
			'billing_company'     => __( 'Billing Company', 'newspack-plugin' ),
			'billing_address_1'   => __( 'Billing Address 1', 'newspack-plugin' ),
			'billing_address_2'   => __( 'Billing Address 2', 'newspack-plugin' ),
			'billing_city'        => __( 'Billing City', 'newspack-plugin' ),
			'billing_state'       => __( 'Billing State', 'newspack-plugin' ),
			'billing_postcode'    => __( 'Billing Postcode', 'newspack-plugin' ),
			'billing_country'     => __( 'Billing Country', 'newspack-plugin' ),
			'billing_email'       => __( 'Billing Email', 'newspack-plugin' ),
			'billing_phone'       => __( 'Billing Phone', 'newspack-plugin' ),
			'shipping_first_name' => __( 'Shipping First Name', 'newspack-plugin' ),
			'shipping_last_name'  => __( 'Shipping Last Name', 'newspack-plugin' ),
			'shipping_company'    => __( 'Shipping Company', 'newspack-plugin' ),
			'shipping_address_1'  => __( 'Shipping Address 1', 'newspack-plugin' ),
			'shipping_address_2'  => __( 'Shipping Address 2', 'newspack-plugin' ),
			'shipping_city'       => __( 'Shipping City', 'newspack-plugin' ),
			'shipping_state'      => __( 'Shipping State', 'newspack-plugin' ),
			'shipping_postcode'   => __( 'Shipping Postcode', 'newspack-plugin' ),
			'shipping_country'    => __( 'Shipping Country', 'newspack-plugin' ),
		];
	}

	/**
	 * Get (and create on first use) the exports directory under uploads.
	 *
	 * The directory ships an empty index.html and a deny-all .htaccess; on
	 * servers where .htaccess does not apply (nginx), the random filename
	 * suffix keeps in-progress files unguessable.
	 *
	 * @return string Directory path, no trailing slash.
	 */
	public static function get_exports_dir(): string {
		$upload_dir = \wp_upload_dir();
		$dir        = \trailingslashit( $upload_dir['basedir'] ) . CSV_Exports::EXPORTS_DIR;
		if ( ! is_dir( $dir ) ) {
			if ( ! \wp_mkdir_p( $dir ) ) {
				// Downstream file writes will fail and surface their own errors.
				return $dir;
			}
			// Direct file ops are fine here: the dir is under uploads.
			// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents
			file_put_contents( \trailingslashit( $dir ) . 'index.html', '' );
			file_put_contents( \trailingslashit( $dir ) . '.htaccess', 'deny from all' );
			// phpcs:enable
		}
		return $dir;
	}

	/**
	 * Stage temp files in the hardened exports subdirectory instead of the
	 * uploads root (the headers-row temp file derives from this path too).
	 *
	 * @return string
	 */
	protected function get_file_path(): string {
		return \trailingslashit( self::get_exports_dir() ) . $this->get_filename();
	}

	/**
	 * Public accessor for the export file path (the parent's is protected).
	 *
	 * @return string
	 */
	public function get_export_file_path(): string {
		return $this->get_file_path();
	}

	/**
	 * Public accessor for the headers-row temp file path (the parent's is
	 * protected).
	 *
	 * @return string
	 */
	public function get_headers_row_file_path_public(): string {
		return $this->get_headers_row_file_path();
	}

	/**
	 * The header row for the file: the headers-row temp file the run wrote.
	 *
	 * WooCommerce's version builds the header row from this exporter's columns
	 * first, and throws it away when the file exists. At download time that
	 * build is wasted work, and for the subscription exports it looks the
	 * print products up again and pins them for a run that has ended (see
	 * Subscription_Rows_Exporter::get_run_print_product_ids()). So the columns
	 * are built only when the file is missing.
	 *
	 * @return string
	 */
	public function get_headers_row_file() {
		$path = $this->get_headers_row_file_path();
		// Direct file ops are fine here: the path is under uploads.
		$header_row = file_exists( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
		return false !== $header_row ? $header_row : parent::get_headers_row_file();
	}

	/**
	 * Write the headers-row temp file if it is not there already.
	 *
	 * WooCommerce writes it only on the page that reports 100% complete, which
	 * a run cut short by a shrinking result set never reaches — and the
	 * download refuses to serve a file whose header row is missing, because it
	 * holds no export config and could not regenerate a faithful one. Calling
	 * this while the run's exporter is still configured keeps the partial CSV
	 * (and its incomplete-export warning) deliverable.
	 */
	public function ensure_headers_row_file(): void {
		$path = $this->get_headers_row_file_path();
		if ( file_exists( $path ) ) {
			return;
		}
		// Direct file ops are fine here: the path is under uploads.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents
		file_put_contents( $path, chr( 239 ) . chr( 187 ) . chr( 191 ) . $this->export_column_headers() );
	}

	/**
	 * Stream the assembled export (headers row + data) to the browser, delete
	 * the temp files, and exit. Used by the admin download in place of the
	 * parent's export().
	 *
	 * The parent WC_CSV_Batch_Exporter::export() sends get_headers_row_file()
	 * . get_file(), and get_file() reads the entire data file into a single
	 * PHP string — so peak memory is roughly the full file size and a large
	 * PII export (100k+ rows) can exceed memory_limit and fail the download
	 * after the multi-step build already succeeded. Streaming the data file
	 * keeps memory flat regardless of export size (the same reason save_to()
	 * streams for the CLI path).
	 *
	 * @return void
	 */
	public function stream_export(): void {
		$this->send_headers();

		// Discard any active output buffering so fpassthru() streams straight
		// to the client instead of buffering the whole file back into memory.
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		// The headers row is small. get_headers_row_file() would regenerate it
		// if the temp file were missing, but from this exporter's own column
		// set and delimiter — which is why the caller checks the file exists
		// before getting here rather than serving a header row that disagrees
		// with the data below it.
		echo $this->get_headers_row_file(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fpassthru
		$data_file = $this->get_file_path();
		$data      = file_exists( $data_file ) ? fopen( $data_file, 'r' ) : false;
		if ( $data ) {
			fpassthru( $data );
			fclose( $data );
		}
		// phpcs:enable
		$this->delete_temp_files();
		die();
	}

	/**
	 * Save the assembled export (headers row + data) to a path and remove
	 * the temp files. Used by the WP-CLI commands; the admin flow streams
	 * via stream_export() instead.
	 *
	 * Streams the data file instead of concatenating in memory (a large
	 * export would otherwise peak at ~2x file size), and keeps the temp
	 * files when the write fails so a failed --output path doesn't destroy
	 * the completed multi-batch export.
	 *
	 * @param string $path Destination file path.
	 * @return bool Whether the file was written.
	 */
	public function save_to( string $path ): bool {
		$destination_dir = dirname( $path );
		if ( ! is_dir( $destination_dir ) || ! is_writable( $destination_dir ) ) { // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_is_writable
			return false;
		}
		// The destination is admin-chosen (WP-CLI --output); direct file ops are intended here.
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite
		$destination = fopen( $path, 'w' );
		if ( ! $destination ) {
			return false;
		}
		// The headers row is small (get_headers_row_file() also regenerates it
		// when the temp file is missing); the data file is streamed.
		$saved     = false !== fwrite( $destination, $this->get_headers_row_file() );
		$data_file = $this->get_file_path();
		$data      = file_exists( $data_file ) ? fopen( $data_file, 'r' ) : false;
		if ( $data ) {
			$saved = $saved && false !== stream_copy_to_stream( $data, $destination );
			fclose( $data );
		} else {
			// The WC exporter always creates the data temp file (even for a
			// zero-row export), so a missing/unopenable file means the export
			// data is gone (permissions, cleanup race) — fail rather than
			// silently deliver a headers-only CSV.
			$saved = false;
		}
		fclose( $destination );

		if ( $saved ) {
			$this->delete_temp_files();
		}
		// phpcs:enable
		return $saved;
	}

	/**
	 * Abandon the run: delete everything it wrote, finished or not.
	 */
	public function discard_run(): void {
		$this->clear_pinned_total();
		$this->delete_temp_files();
	}

	/**
	 * Delete the run's data file and headers-row temp file.
	 */
	private function delete_temp_files(): void {
		foreach ( [ $this->get_file_path(), $this->get_headers_row_file_path() ] as $temp_file ) {
			if ( file_exists( $temp_file ) ) {
				// Direct file ops are fine here: the path is under uploads.
				unlink( $temp_file ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink
			}
		}
	}
}
