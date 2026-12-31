<?php
/**
 * How often each institution's IP ranges open a page.
 *
 * @package Newspack
 */

namespace Newspack;

use Newspack\Content_Gate\IP_Access_Rule;

defined( 'ABSPATH' ) || exit;

/**
 * Counts the pageviews each institution's IP ranges open, per day, for the
 * Usage column on the Institutions list and a monthly CSV.
 *
 * A pageview counts when the page is open to the visitor and would be restricted
 * without the institution's IP ranges. A view that another rule opens, such as a
 * subscriber reading on campus, does not count. A view on a metered gate does: the
 * IP ranges let the visitor in before the meter is asked. Blocks restricted on an
 * open page are left out. Page caching hides none of the counted views, because
 * Institution::user_matches_institution() reads the IP only on requests that skip
 * the page cache.
 *
 * Only the institution, the day and the number are stored. Nothing about the
 * visitor is kept, their IP address included.
 *
 * Counting runs on shutdown, after the page's output, and adds to a counter in the
 * object cache. A background event moves the counters into the table, so a busy
 * site does not write to the database on each view. Counts still in the object
 * cache are lost if it is flushed.
 */
final class Institution_Usage {

	const TABLE_NAME           = 'newspack_institution_pageviews';
	const TABLE_VERSION        = '1.0';
	const TABLE_VERSION_OPTION = '_newspack_institution_pageviews_version';
	const CREATION_RETRY_AFTER = 'newspack_institution_pageviews_creation_retry_after';

	/**
	 * Option: [ 'started_at' => timestamp, 'updated_at' => timestamp ].
	 */
	const STATE_OPTION = 'newspack_institution_usage';

	/**
	 * Object cache group of the counters and the flush lock.
	 */
	const CACHE_GROUP = 'newspack_institution_usage';

	/**
	 * Single event that moves the counters into the table.
	 */
	const FLUSH_HOOK = 'newspack_institution_usage_flush';

	/**
	 * Seconds between a pageview and the flush that stores it.
	 */
	const FLUSH_DELAY = 5 * MINUTE_IN_SECONDS;

	/**
	 * Days a counter waits in the object cache to be stored, its own day included.
	 */
	const COUNTER_DAYS = 3;

	/**
	 * Full months a daily count is kept, besides the current month.
	 */
	const MONTHS_KEPT = 13;

	/**
	 * Days the Usage column covers, today included.
	 */
	const RECENT_DAYS = 30;

	/**
	 * The admin-post action, and nonce action, of the CSV download.
	 */
	const DOWNLOAD_ACTION = 'newspack_institution_usage_csv';

	/**
	 * Pageviews over the last RECENT_DAYS by institution, read once per request.
	 *
	 * @var array<int,int>|null
	 */
	private static $recent = null;

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		// After core flushes the output buffers, at priority 1.
		\add_action( 'shutdown', [ __CLASS__, 'count_pageview' ], 100 );
		\add_action( self::FLUSH_HOOK, [ __CLASS__, 'flush' ] );
		// Keeps the "last updated" time recent, and old counts pruned, on a quiet site.
		\add_action( Institution_Readers::DAILY_HOOK, [ __CLASS__, 'flush' ] );
		\register_deactivation_hook( NEWSPACK_PLUGIN_FILE, [ __CLASS__, 'unschedule' ] );
		\add_action( 'before_delete_post', [ __CLASS__, 'forget_deleted' ] );
		\add_action( 'rest_api_init', [ __CLASS__, 'register_rest_field' ] );
		\add_action( 'admin_post_' . self::DOWNLOAD_ACTION, [ __CLASS__, 'download_csv' ] );
	}

	/**
	 * Clear the scheduled flush.
	 */
	public static function unschedule(): void {
		\wp_clear_scheduled_hook( self::FLUSH_HOOK );
	}

	/**
	 * Count this request for each institution whose IP ranges opened the page.
	 */
	public static function count_pageview(): void {
		try {
			if ( ! self::is_pageview() ) {
				return;
			}
			foreach ( self::get_opening_institutions() as $institution_id ) {
				self::add( $institution_id );
			}
		} catch ( \Throwable $e ) {
			Logger::error( 'Institution pageview not counted: ' . $e->getMessage() );
		}
	}

	/**
	 * Whether this request showed a visitor a page that a gate can cover.
	 *
	 * @return bool
	 */
	private static function is_pageview(): bool {
		// An IP range opens a page only for a visitor who carries the cookie or is signed in.
		if ( ! IP_Access_Rule::is_cookie_set() && ! \is_user_logged_in() ) {
			return false;
		}
		return 'GET' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared, not used.
			&& \did_action( 'template_redirect' )
			// False outside a web request.
			&& in_array( http_response_code(), [ 200, false ], true )
			&& ( \is_singular() || \is_post_type_archive() )
			&& ! \is_feed()
			&& ! \is_embed()
			&& ! \is_customize_preview()
			// WordPress shows a password form in place of the post.
			&& ! ( \is_singular() && \post_password_required( \get_queried_object_id() ) );
	}

	/**
	 * The institutions whose IP ranges, each on its own, open the page being
	 * viewed. None when the page is open without them.
	 *
	 * @return int[] Institution post IDs.
	 */
	private static function get_opening_institutions(): array {
		$visitor_ip = IP_Access_Rule::get_visitor_ip();
		$matching   = array_keys(
			array_filter(
				Institution::get_cached_institutions(),
				fn( $rules ) => ! empty( $rules['ip_range'] ) && IP_Access_Rule::ip_matches_ranges( $visitor_ip, $rules['ip_range'] )
			)
		);
		if ( ! $matching || ! self::is_restricted_with_ip_ranges_of( null ) ) {
			return [];
		}
		return array_values( array_filter( $matching, fn( $id ) => ! self::is_restricted_with_ip_ranges_of( $id ) ) );
	}

	/**
	 * Whether the page being viewed would be restricted for the visitor if only
	 * one institution had its IP ranges.
	 *
	 * @param int|null $institution_id The institution that keeps its IP ranges. Null for none.
	 *
	 * @return bool
	 */
	private static function is_restricted_with_ip_ranges_of( ?int $institution_id ): bool {
		$institutions = Institution::get_cached_institutions();
		foreach ( $institutions as $id => $rules ) {
			if ( $id !== $institution_id ) {
				$institutions[ $id ]['ip_range'] = '';
			}
		}
		$override = fn() => $institutions;
		\add_filter( 'pre_transient_' . Institution::TRANSIENT_KEY, $override );
		try {
			return Content_Restriction_Control::with_gate_resolution_isolated(
				fn() => \is_singular()
					? Content_Gate::is_restricted_without_metering( \get_queried_object_id() )
					: null !== Content_Restriction_Control::get_archive_gate()
			);
		} finally {
			\remove_filter( 'pre_transient_' . Institution::TRANSIENT_KEY, $override );
		}
	}

	/**
	 * Add one pageview to an institution's count for today.
	 *
	 * @param int $institution_id Institution post ID.
	 */
	private static function add( int $institution_id ): void {
		$day = \wp_date( 'Y-m-d' );
		if ( ! \wp_using_ext_object_cache() ) {
			// No counter outlives the request, so the table is the only place to count.
			self::store( $institution_id, $day, 1 );
			return;
		}
		$key = self::get_counter_key( $institution_id, $day );
		// Adding only succeeds for a counter that is not there yet.
		\wp_cache_add( $key, 0, self::CACHE_GROUP, self::COUNTER_DAYS * DAY_IN_SECONDS ); // phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined -- Days.
		\wp_cache_incr( $key, 1, self::CACHE_GROUP );
		if ( ! \wp_next_scheduled( self::FLUSH_HOOK ) ) {
			\wp_schedule_single_event( time() + self::FLUSH_DELAY, self::FLUSH_HOOK );
		}
	}

	/**
	 * The object cache key of an institution's count for a day.
	 *
	 * @param int    $institution_id Institution post ID.
	 * @param string $day            The day, as Y-m-d.
	 *
	 * @return string
	 */
	private static function get_counter_key( int $institution_id, string $day ): string {
		return $institution_id . ':' . $day;
	}

	/**
	 * Move the counters from the object cache into the table, and drop the
	 * counts that are past their time.
	 */
	public static function flush(): void {
		// Two flushes at once would both store the same counter.
		if ( ! \wp_cache_add( 'lock', 1, self::CACHE_GROUP, MINUTE_IN_SECONDS ) ) {
			return;
		}
		try {
			$is_stored = true;
			for ( $days_ago = 0; $days_ago < self::COUNTER_DAYS; $days_ago++ ) {
				$day = self::get_day( "-$days_ago days" );
				foreach ( array_keys( Institution::get_cached_institutions() ) as $institution_id ) {
					$key   = self::get_counter_key( (int) $institution_id, $day );
					$count = (int) \wp_cache_get( $key, self::CACHE_GROUP, true );
					if ( $count < 1 ) {
						continue;
					}
					if ( self::store( (int) $institution_id, $day, $count ) ) {
						// Taken off rather than deleted, to keep the views counted since it was read.
						\wp_cache_decr( $key, $count, self::CACHE_GROUP );
					} else {
						$is_stored = false;
					}
				}
			}
			if ( $is_stored ) {
				\update_option( self::STATE_OPTION, [ 'updated_at' => time() ] + self::get_state(), false );
			}
			self::prune();
		} finally {
			\wp_cache_delete( 'lock', self::CACHE_GROUP );
		}
	}

	/**
	 * Drop the counts older than MONTHS_KEPT.
	 */
	private static function prune(): void {
		global $wpdb;
		if ( self::has_table() ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s', self::get_table_name(), self::get_first_day_kept() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * The first day of the oldest month kept. Months are counted from the first of
	 * the month, because 13 months before 31 March is not a date.
	 *
	 * @return string The day, as Y-m-d.
	 */
	private static function get_first_day_kept(): string {
		return self::get_day( 'first day of -' . self::MONTHS_KEPT . ' months' );
	}

	/**
	 * A day relative to today, in the site's timezone.
	 *
	 * @param string $offset A relative date, such as `-30 days`.
	 *
	 * @return string The day, as Y-m-d.
	 */
	private static function get_day( string $offset ): string {
		return \current_datetime()->modify( $offset )->format( 'Y-m-d' );
	}

	/**
	 * Add pageviews to an institution's stored count for a day.
	 *
	 * @param int    $institution_id Institution post ID.
	 * @param string $day            The day, as Y-m-d.
	 * @param int    $pageviews      How many to add.
	 *
	 * @return bool Whether they were stored.
	 */
	private static function store( int $institution_id, string $day, int $pageviews ): bool {
		global $wpdb;
		// This can run on a reader's page, where a database error must not print.
		$errors_were_suppressed = $wpdb->suppress_errors( true );
		try {
			self::maybe_create_table();
			if ( ! self::has_table() ) {
				return false;
			}
			$is_stored = false !== $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					'INSERT INTO %i ( institution_id, day, pageviews ) VALUES ( %d, %s, %d ) ON DUPLICATE KEY UPDATE pageviews = pageviews + VALUES( pageviews )',
					self::get_table_name(),
					$institution_id,
					$day,
					$pageviews
				)
			);
			if ( ! $is_stored ) {
				Logger::error( 'Institution pageviews not stored: ' . $wpdb->last_error );
				// A table lost after its version was recorded, as in a partial restore,
				// is created again by the next count only if the version is forgotten.
				if ( ! self::table_exists() ) {
					\delete_option( self::TABLE_VERSION_OPTION );
				}
			}
			self::$recent = null;
			return $is_stored;
		} finally {
			$wpdb->suppress_errors( $errors_were_suppressed );
		}
	}

	/**
	 * Get the table name.
	 *
	 * @return string
	 */
	public static function get_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_NAME;
	}

	/**
	 * Whether the table is ready. A site that never counted a pageview has none.
	 *
	 * @return bool
	 */
	private static function has_table(): bool {
		return self::TABLE_VERSION === \get_option( self::TABLE_VERSION_OPTION );
	}

	/**
	 * Create or update the table when the stored schema version differs. Called
	 * when there is a count to store, so a site without IP ranges gets no table.
	 *
	 * As in Integrations\Push_Log, the version is recorded only once the table
	 * exists with nothing left to change, and a host that refuses the table is
	 * asked again hourly.
	 */
	public static function maybe_create_table(): void {
		if ( self::has_table() || \get_transient( self::CREATION_RETRY_AFTER ) ) {
			return;
		}

		global $wpdb;
		$table_name      = self::get_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		// The dbDelta parser needs two spaces after PRIMARY KEY and no spaces
		// inside index column lists, or it re-adds the indexes on every run.
		$sql = "CREATE TABLE {$table_name} (
			institution_id bigint(20) unsigned NOT NULL,
			day date NOT NULL,
			pageviews bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (institution_id,day),
			KEY day (day)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$changes = \dbDelta( $sql );

		// dbDelta does not report a statement that failed.
		if ( self::table_exists() && ( empty( $changes ) || empty( \dbDelta( $sql, false ) ) ) ) {
			\update_option( self::TABLE_VERSION_OPTION, self::TABLE_VERSION );
		} else {
			\set_transient( self::CREATION_RETRY_AFTER, 1, HOUR_IN_SECONDS );
		}
	}

	/**
	 * Whether the table exists in the database.
	 *
	 * @return bool
	 */
	private static function table_exists(): bool {
		global $wpdb;
		$table_name = self::get_table_name();
		$found      = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// Some hosts store table names lowercased.
		return strtolower( (string) $found ) === strtolower( $table_name );
	}

	/**
	 * When counting started and when the counts were last stored. The first read
	 * on a site records the start.
	 *
	 * @return array{started_at:int,updated_at:int}
	 */
	private static function get_state(): array {
		$state = \get_option( self::STATE_OPTION );
		if ( ! is_array( $state ) ) {
			$state = [
				'started_at' => time(),
				'updated_at' => time(),
			];
			\update_option( self::STATE_OPTION, $state, false );
		}
		return $state;
	}

	/**
	 * Drop the counts of a deleted institution.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function forget_deleted( $post_id ): void {
		global $wpdb;
		if ( Institution::POST_TYPE === \get_post_type( $post_id ) && self::has_table() ) {
			$wpdb->delete( self::get_table_name(), [ 'institution_id' => (int) $post_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::$recent = null;
		}
	}

	/**
	 * Pageviews over the last RECENT_DAYS, by institution.
	 *
	 * @return array<int,int> Keyed by institution post ID. An institution with no stored count of any age is left out.
	 */
	private static function get_recent(): array {
		global $wpdb;
		if ( null === self::$recent ) {
			self::$recent = [];
			if ( self::has_table() ) {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT institution_id, SUM( IF( day > %s, pageviews, 0 ) ) AS pageviews FROM %i GROUP BY institution_id', self::get_day( '-' . self::RECENT_DAYS . ' days' ), self::get_table_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				self::$recent = array_map( 'intval', array_column( (array) $rows, 'pageviews', 'institution_id' ) );
			}
		}
		return self::$recent;
	}

	/**
	 * What the Institutions list shows for an institution's usage.
	 *
	 * @param int $institution_id Institution post ID.
	 *
	 * @return array{pageviews:int,updated_at:int,started_at:int}|null Null for an institution with no IP
	 *                                                                 ranges and no stored count, which
	 *                                                                 is also left out of the CSV.
	 */
	public static function get_summary( int $institution_id ): ?array {
		$pageviews = self::get_recent()[ $institution_id ] ?? null;
		if ( null === $pageviews && ! self::has_ip_ranges( $institution_id ) ) {
			return null;
		}
		$state = self::get_state();
		return [
			'pageviews'  => (int) $pageviews,
			// Without a persistent object cache, views are stored as they happen.
			'updated_at' => \wp_using_ext_object_cache() ? $state['updated_at'] : time(),
			'started_at' => $state['started_at'],
		];
	}

	/**
	 * Whether an institution has IP ranges.
	 *
	 * @param int $institution_id Institution post ID.
	 *
	 * @return bool
	 */
	private static function has_ip_ranges( int $institution_id ): bool {
		return '' !== trim( (string) \get_post_meta( $institution_id, Institution::META_PREFIX . 'ip_range', true ) );
	}

	/**
	 * Add the usage summary to an institution's REST response.
	 */
	public static function register_rest_field(): void {
		\register_rest_field(
			Institution::POST_TYPE,
			'ip_usage',
			[
				'get_callback' => fn( $post ) => \current_user_can( Capabilities::MANAGE_ACCESS_CONTROL ) ? self::get_summary( (int) $post['id'] ) : null,
				'schema'       => [
					'description' => __( 'The pageviews the IP ranges of the institution opened in the last 30 days.', 'newspack-plugin' ),
					'type'        => [ 'object', 'null' ],
					'context'     => [ 'edit' ],
					'readonly'    => true,
					'properties'  => [
						'pageviews'  => [ 'type' => 'integer' ],
						'updated_at' => [ 'type' => 'integer' ],
						'started_at' => [ 'type' => 'integer' ],
					],
				],
			]
		);
	}

	/**
	 * The URL that downloads the monthly CSV.
	 *
	 * @return string
	 */
	public static function get_download_url(): string {
		return \add_query_arg(
			[
				'action'   => self::DOWNLOAD_ACTION,
				'_wpnonce' => \wp_create_nonce( self::DOWNLOAD_ACTION ),
			],
			\admin_url( 'admin-post.php' )
		);
	}

	/**
	 * The rows of the monthly CSV: a header, then one row for each institution
	 * that has IP ranges or stored pageviews, by name.
	 *
	 * The months run up to the current one, from the month counting started. A
	 * stored count can be older than the recorded start, which is set by the first
	 * flush.
	 *
	 * @return array<array<string|int>>
	 */
	public static function get_csv_rows(): array {
		global $wpdb;
		$first_month = \wp_date( 'Y-m', self::get_state()['started_at'] );
		$counts      = [];
		if ( self::has_table() ) {
			$results = $wpdb->get_results( $wpdb->prepare( "SELECT institution_id, DATE_FORMAT( day, '%%Y-%%m' ) AS month, SUM( pageviews ) AS pageviews FROM %i WHERE day >= %s GROUP BY institution_id, month", self::get_table_name(), self::get_first_day_kept() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			foreach ( (array) $results as $result ) {
				$counts[ (int) $result->institution_id ][ $result->month ] = (int) $result->pageviews;
				$first_month = min( $first_month, $result->month );
			}
		}

		$this_month = \current_datetime()->modify( 'first day of this month' );
		$months     = [];
		for ( $months_ago = self::MONTHS_KEPT; $months_ago >= 0; $months_ago-- ) {
			$month = $this_month->modify( "-$months_ago months" )->format( 'Y-m' );
			if ( $month >= $first_month ) {
				$months[] = $month;
			}
		}

		$rows         = [ array_merge( [ __( 'Institution ID', 'newspack-plugin' ), __( 'Institution', 'newspack-plugin' ) ], $months ) ];
		$institutions = Institution::get_options();
		\update_postmeta_cache( array_column( $institutions, 'value' ) );
		foreach ( $institutions as $option ) {
			$institution_id = (int) $option['value'];
			if ( ! isset( $counts[ $institution_id ] ) && ! self::has_ip_ranges( $institution_id ) ) {
				continue;
			}
			$row = [ $institution_id, self::escape_cell( Institution::get_decoded_name( $institution_id ) ) ];
			foreach ( $months as $month ) {
				$row[] = $counts[ $institution_id ][ $month ] ?? 0;
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * Keep a spreadsheet from running a cell as a formula.
	 *
	 * @param string $value The cell's text.
	 *
	 * @return string
	 */
	private static function escape_cell( string $value ): string {
		return preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
	}

	/**
	 * Send the monthly CSV.
	 */
	public static function download_csv(): void {
		if ( ! \current_user_can( Capabilities::MANAGE_ACCESS_CONTROL ) ) {
			\wp_die( \esc_html__( 'You are not allowed to download this file.', 'newspack-plugin' ), '', [ 'response' => 403 ] );
		}
		\check_admin_referer( self::DOWNLOAD_ACTION );

		\nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="institution-pageviews-' . \wp_date( 'Y-m-d' ) . '.csv"' );
		$output = fopen( 'php://output', 'w' ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		// The byte order mark is what makes Excel read the file as UTF-8.
		fwrite( $output, "\xEF\xBB\xBF" ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		foreach ( self::get_csv_rows() as $row ) {
			fputcsv( $output, $row, ',', '"', '' ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fputcsv
		}
		exit;
	}
}
Institution_Usage::init();
