<?php
/**
 * Newspack batched CSV exporter for the Readers screen.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-subscription-rows-exporter.php';

/**
 * Exports the readers the Audience > Readers screen lists, one row per reader
 * per subscription, in the per-member row shape of the subscriptions export.
 *
 * The screen's filters decide which readers are listed (Subscribers_Filters::
 * resolve()), and the filters that describe a subscription decide which of a
 * reader's subscriptions become rows (Subscribers_Filters::subscription_matches()).
 * A listed reader left with no matching subscription gets one blank row only
 * while no filter asks for a kind of subscription; otherwise they get none. A
 * plan filter that includes "never subscribed" doesn't ask, so unless another
 * filter does, every such reader gets a blank row, even one listed through a
 * named plan they hold only on another network site.
 *
 * The dialog's "Print subscriptions only" asks for a kind too: it keeps each
 * print subscription's holder row, the owner's or the gift recipient's, and
 * drops a group's members, whose copies go to the holder.
 *
 * Paging is over readers, not rows. Step 1 resolves every matching reader ID
 * (under "Print subscriptions only", only the holders of print subscriptions),
 * in the screen's order, a chunk at a time, and writes the list to a file
 * beside the CSV (see get_reader_ids_file_path()); each step then takes its
 * slice of that list.
 *
 * Step 1's chunks page by offset, so readers who register or are deleted
 * while it runs shift the later chunks. A chunk drops readers the one before
 * it returned, so a signup can't list a reader twice. A deletion shifts the
 * other way, and can still skip one reader at a chunk boundary.
 *
 * Known limit, shared with the screen: subscriptions managed on other network
 * sites come from an index capped at Subscribers_Wizard::FILTER_INCLUDE_CAP
 * readers, whatever cap the filters run at (see Subscribers_Filters::
 * network_subscription_index()). The export keeps that cap so it lists the
 * readers the screen lists. Rows only ever come from this site's
 * subscriptions, so network data only shapes which readers are listed.
 *
 * This class must only be loaded after WooCommerce's WC_CSV_Batch_Exporter
 * abstract (see CSV_Exports::load_exporter_dependencies()).
 */
class Readers_CSV_Exporter extends Subscription_Rows_Exporter {

	/**
	 * Digits each reader ID is padded to in the reader-ID file. Enough for any
	 * user ID, so every line is the same length (see read_reader_ids()).
	 */
	const READER_ID_DIGITS = 20;

	/**
	 * Most reader IDs one user query fetches while step 1 resolves the list
	 * (see resolve_reader_ids()). Read through `static::`, so a subclass can
	 * lower it.
	 */
	const READER_ID_CHUNK = 10000;

	/**
	 * Most readers a filter can resolve to and still be passed to step 1's
	 * user query as its `include` set, as the screen passes it (see
	 * resolve_reader_ids()). Read through `static::`, so a subclass can lower it.
	 */
	const READER_ID_INCLUDE_LIMIT = Subscribers_Wizard::FILTER_INCLUDE_CAP;

	/**
	 * Type of export, used in WC filter names.
	 *
	 * @var string
	 */
	protected $export_type = 'newspack_readers';

	/**
	 * Readers per step. Each reader costs a few queries of its own (their
	 * subscriptions, their groups), so a step takes fewer of them than the
	 * subscriptions export takes subscriptions. WooCommerce's
	 * `woocommerce_newspack_readers_export_batch_limit` filter adjusts it.
	 *
	 * @var int
	 */
	protected $limit = 25;

	/**
	 * How many readers this step took, written or skipped.
	 *
	 * @var int
	 */
	private int $page_reader_count = 0;

	/**
	 * Whether step 1 failed to write the reader-ID file.
	 *
	 * @var bool
	 */
	private bool $reader_ids_unwritable = false;

	/**
	 * Whether a later step found the reader-ID file gone.
	 *
	 * @var bool
	 */
	private bool $reader_ids_lost = false;

	/**
	 * The Readers filter rules, built on first use.
	 *
	 * @var Subscribers_Filters|null
	 */
	private ?Subscribers_Filters $filters = null;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->filename = 'newspack-readers-export.csv';
		parent::__construct();
	}

	/**
	 * Every row describes one reader.
	 *
	 * @return bool
	 */
	protected function uses_member_rows(): bool {
		return true;
	}

	/**
	 * The file holding this run's reader IDs, beside the CSV.
	 *
	 * A file rather than a transient, because a large site's list can be
	 * bigger than a persistent object cache keeps in one entry. The name
	 * extends the CSV's, so it shares its random suffix and the daily sweep
	 * of abandoned files (CSV_Exports::cleanup_stale_files()) removes it too.
	 *
	 * @return string
	 */
	public function get_reader_ids_file_path(): string {
		return $this->get_export_file_path() . '.ids';
	}

	/**
	 * The IDs of the readers the screen lists for this run's params, in the
	 * screen's order, with no cap, one chunk at a time.
	 *
	 * Each user query fetches READER_ID_CHUNK IDs, and the caller writes each
	 * chunk out before the next is fetched, so a large site's list is never in
	 * memory whole. One unpaged query would be: the database layer keeps every
	 * row as an object, about 100 MB per 200,000 readers, which runs a 256 MB
	 * request out of memory well before a million. For the same reason the
	 * queries stay out of the object cache.
	 *
	 * A filter that resolves to no more readers than the screen's cap
	 * (READER_ID_INCLUDE_LIMIT) passes its set to the user query as `include`,
	 * as the screen does, so the query reads only those readers. A larger set,
	 * and the exclude set, are applied here in PHP instead: uncapped, they can
	 * hold every reader on a large site, and an `IN()` or `NOT IN()` clause
	 * that size is slow to build and can pass the database's packet limit.
	 *
	 * "Print subscriptions only" narrows the set to the holders of print
	 * subscriptions, so the run's length follows how many there are. Holders in
	 * any status are kept: prepare_data_to_export() decides which rows they get.
	 *
	 * A chunk drops the readers the previous chunk returned. Offset paging
	 * shifts when a reader registers mid-run, which would otherwise return the
	 * last reader of one chunk again at the start of the next. Only the
	 * previous chunk is kept, not every ID so far, so memory stays at one
	 * chunk; a shift of a whole chunk or more could still repeat a reader.
	 *
	 * @return \Generator<int,int[]> Lists of reader IDs, in export order.
	 */
	protected function resolve_reader_ids(): \Generator {
		// The index memoizes per request, as the screen's endpoints reset it.
		Subscribers_Index::reset();
		[ $include, $exclude ] = $this->filters()->resolve( $this->list_params );
		if ( $this->is_print_only() ) {
			$holders = Subscribers_Index::holder_ids( [ 'product_ids' => $this->get_run_print_product_ids() ], PHP_INT_MAX );
			$include = null === $include ? array_diff( $holders, $exclude ) : array_intersect( $include, $holders );
		}
		if ( [] === $include ) {
			return;
		}

		$query_args   = Subscribers_Filters::reader_query_args( $this->list_params ) + [
			'fields'        => 'ID',
			'number'        => static::READER_ID_CHUNK,
			'count_total'   => false,
			'cache_results' => false,
		];
		$sort_by_name = ! empty( $query_args['newspack_order_by_shown_name'] );
		// Chunks page by offset, which needs a total order, or a reader can land
		// in two chunks or in none. The screen sorts on one column, so readers
		// who registered in the same second come back in no set order; the ID
		// settles it, in the same direction. The name sort already breaks ties
		// by ID (Subscribers_Filters::order_by_shown_name()).
		if ( ! $sort_by_name ) {
			$query_args['orderby'] = [
				$query_args['orderby'] => $query_args['order'],
				'ID'                   => $query_args['order'],
			];
		}

		// The exclude set is already out of the include set.
		$included = null;
		$excluded = [];
		if ( null !== $include && count( $include ) <= static::READER_ID_INCLUDE_LIMIT ) {
			$query_args['include'] = $include;
		} else {
			$included = null === $include ? null : array_flip( $include );
			$excluded = array_flip( $exclude );
		}
		$order_by_shown_name = [ Subscribers_Filters::class, 'order_by_shown_name' ];
		$previous            = [];
		$page                = 0;
		do {
			++$page;
			// Hooked around each chunk's one query, as the screen does around its one.
			if ( $sort_by_name ) {
				\add_action( 'pre_user_query', $order_by_shown_name );
			}
			$user_ids = array_map( 'intval', ( new \WP_User_Query( [ 'paged' => $page ] + $query_args ) )->get_results() );
			\remove_action( 'pre_user_query', $order_by_shown_name );
			$fetched = count( $user_ids );

			yield array_values(
				array_filter(
					$user_ids,
					fn( $user_id ) => ! isset( $previous[ $user_id ] ) && ( null === $included || isset( $included[ $user_id ] ) ) && ! isset( $excluded[ $user_id ] )
				)
			);
			$previous = array_flip( $user_ids );
		} while ( $fetched >= static::READER_ID_CHUNK );
	}

	/**
	 * Prepare one step: a slice of readers, and their rows.
	 *
	 * The readers are fixed at step 1, so a reader who registers or starts
	 * matching mid-run is left for the next run, and the total the progress is
	 * measured against stays put.
	 */
	public function prepare_data_to_export(): void {
		$this->row_data          = [];
		$this->page_reader_count = 0;
		$this->total_rows        = 0;

		if ( 1 === $this->get_page() ) {
			$page = $this->write_reader_ids( $this->resolve_reader_ids() );
			if ( null === $page ) {
				// No list, no run: write nothing and let expects_written_rows()
				// report the file as unwritable.
				$this->reader_ids_unwritable = true;
				return;
			}
			[ $total, $slice ] = $page;
		} else {
			$page = $this->read_reader_ids( ( $this->get_page() - 1 ) * $this->get_limit(), $this->get_limit() );
			if ( null === $page ) {
				// Without the list the run can't go on; ended_short() says so.
				$this->reader_ids_lost = true;
				return;
			}
			[ $total, $slice ] = $page;
		}
		$this->total_rows        = $total;
		$this->page_reader_count = count( $slice );

		$this->prime_users( $slice );
		$filters       = $this->filters();
		$print_only = $this->is_print_only();
		// "Print subscriptions only" asks for a kind of subscription too, though
		// it's an export option rather than one of the screen's filters.
		$has_inclusion = Subscribers_Filters::has_inclusion_filter( $this->list_params ) || $print_only;
		$holdings      = [];
		foreach ( $slice as $user_id ) {
			// Deleted since step 1.
			if ( ! \get_user_by( 'id', $user_id ) ) {
				continue;
			}
			$holdings[ $user_id ] = array_values(
				array_filter(
					$filters->reader_subscriptions( $user_id ),
					fn( $held ) => $filters->subscription_matches( $held['subscription'], $this->list_params )
						&& ( ! $print_only || ( 'group member' !== $held['access_through'] && $this->is_run_print_subscription( $held['subscription'] ) ) )
				)
			);
		}
		// The subscription columns name each subscription's customer.
		$this->prime_users( array_map( fn( $held ) => (int) $held['subscription']->get_customer_id(), array_merge( [], ...array_values( $holdings ) ) ) );

		// A group's members can share a step, so build each subscription's columns once.
		$subscription_rows = [];
		foreach ( $holdings as $user_id => $held_subscriptions ) {
			foreach ( $held_subscriptions as $held ) {
				$subscription = $held['subscription'];
				$subscription_rows[ $subscription->get_id() ] ??= $this->get_row_data( $subscription );
				$this->row_data[] = $this->build_member_row( $subscription, $subscription_rows[ $subscription->get_id() ], $user_id, $held['access_through'], $held['group_name'] );
			}
			if ( empty( $held_subscriptions ) && ! $has_inclusion ) {
				$this->row_data[] = $this->get_blank_row( $user_id );
			}
		}
	}

	/**
	 * The row of a reader with no subscription: their own columns, and every
	 * other column empty, extension columns included.
	 *
	 * @param int $user_id The reader's user ID.
	 * @return array Row keyed by column ID.
	 */
	private function get_blank_row( int $user_id ): array {
		return array_merge(
			array_fill_keys( array_keys( $this->get_column_names() ), '' ),
			$this->get_member_columns( $user_id, '', '', null )
		);
	}

	/**
	 * Write the run's reader IDs as they are resolved, one per line,
	 * zero-padded to one length, and keep step 1's slice.
	 *
	 * Each chunk is written before the next is fetched, so only one chunk is
	 * in memory at a time. A failed write at any chunk removes the partial
	 * file and fails the whole list.
	 *
	 * @param iterable $chunks Lists of reader IDs (int[]), in export order.
	 * @return array{0:int,1:int[]}|null The reader count and step 1's slice, or null when the file could not be written.
	 */
	private function write_reader_ids( iterable $chunks ): ?array {
		$path = $this->get_reader_ids_file_path();
		// Direct file ops are fine here: the path is under uploads.
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink
		$handle = fopen( $path, 'w' );
		if ( ! $handle ) {
			return null;
		}
		$total = 0;
		$slice = [];
		$limit = $this->get_limit();
		foreach ( $chunks as $reader_ids ) {
			$lines = '';
			foreach ( $reader_ids as $reader_id ) {
				$lines .= str_pad( (string) $reader_id, self::READER_ID_DIGITS, '0', STR_PAD_LEFT ) . "\n";
			}
			if ( strlen( $lines ) !== fwrite( $handle, $lines ) ) {
				fclose( $handle );
				unlink( $path );
				return null;
			}
			$total += count( $reader_ids );
			if ( count( $slice ) < $limit ) {
				$slice = array_merge( $slice, array_slice( $reader_ids, 0, $limit - count( $slice ) ) );
			}
		}
		fclose( $handle );
		// phpcs:enable
		return [ $total, $slice ];
	}

	/**
	 * Read one step's slice of the run's reader IDs, and how many there are.
	 *
	 * Every line is the same length, so the step seeks straight to its slice
	 * and the count comes from the file's size: a later step on a large site
	 * reads 25 lines, not the whole list.
	 *
	 * The read also refreshes the file's modified time, so a run that lasts
	 * longer than a day keeps its list through the daily sweep, as the CSV
	 * does by growing.
	 *
	 * @param int $offset Readers to skip.
	 * @param int $limit  Readers to read.
	 * @return array{0:int,1:int[]}|null The reader count and the slice, or null when the file is gone, damaged or can't be read.
	 */
	private function read_reader_ids( int $offset, int $limit ): ?array {
		$path = $this->get_reader_ids_file_path();
		if ( ! is_file( $path ) ) {
			return null;
		}
		// Direct file ops are fine here: the path is under uploads.
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_touch
		$handle = fopen( $path, 'r' );
		if ( ! $handle ) {
			return null;
		}
		$line_length = self::READER_ID_DIGITS + 1;
		$stat        = fstat( $handle );
		$size        = $stat ? (int) $stat['size'] : -1;
		if ( $size < 0 || 0 !== $size % $line_length ) {
			fclose( $handle );
			return null;
		}
		$total = intdiv( $size, $line_length );
		$slice = [];
		if ( $offset < $total && $limit > 0 ) {
			// A slice that can't be read whole fails the step, so its readers
			// aren't skipped without the notice.
			$length = min( $limit, $total - $offset ) * $line_length;
			$bytes  = 0 === fseek( $handle, $offset * $line_length ) ? fread( $handle, $length ) : false;
			if ( false === $bytes || strlen( $bytes ) !== $length ) {
				fclose( $handle );
				return null;
			}
			$slice = array_map( 'intval', array_filter( explode( "\n", $bytes ), 'strlen' ) );
		}
		fclose( $handle );
		touch( $path );
		// phpcs:enable
		return [ $total, $slice ];
	}

	/**
	 * The Readers filter rules, uncapped, built once per exporter (each AJAX
	 * step builds its own exporter).
	 *
	 * @return Subscribers_Filters
	 */
	private function filters(): Subscribers_Filters {
		return $this->filters ??= new Subscribers_Filters( PHP_INT_MAX );
	}

	/**
	 * Progress through the run, in readers.
	 *
	 * The total is the reader count, and a reader can write several rows or
	 * none, so counting rows, as the parent does, would end the run early or
	 * never.
	 *
	 * @return int
	 */
	public function get_total_exported() {
		return ( ( $this->get_page() - 1 ) * $this->get_limit() ) + $this->page_reader_count;
	}

	/**
	 * Whether the data file should hold rows by now.
	 *
	 * Progress counts readers, and a step's readers can all filter down to no
	 * rows, so only the rows this step wrote say the file should have content.
	 * A reader-ID file that could not be written says so too: the file was not
	 * writable, and the AJAX handler reports that.
	 *
	 * @return bool
	 */
	public function expects_written_rows(): bool {
		return $this->reader_ids_unwritable || $this->exported_row_count > 0;
	}

	/**
	 * Whether the run ended short of the readers it set out to export.
	 *
	 * The readers are fixed at step 1, so a reader who stops matching mid-run
	 * can't cut the run short as a shrinking query can. Only losing the
	 * reader-ID file between steps does.
	 *
	 * @return bool
	 */
	public function ended_short(): bool {
		return $this->reader_ids_lost;
	}

	/**
	 * End the run: drop the pinned total, and the reader-ID file with it, so
	 * the IDs don't sit on disk until the daily sweep. The CSV stays for its
	 * download.
	 */
	public function clear_pinned_total(): void {
		parent::clear_pinned_total();
		$path = $this->get_reader_ids_file_path();
		if ( is_file( $path ) ) {
			// Direct file ops are fine here: the path is under uploads.
			unlink( $path ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink
		}
	}
}
