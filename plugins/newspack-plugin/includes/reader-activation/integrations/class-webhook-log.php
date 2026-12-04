<?php
/**
 * Integrations webhook log.
 *
 * @package Newspack
 */

namespace Newspack\Reader_Activation\Integrations;

use Newspack\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Webhook Log Class.
 *
 * The publisher-facing record of every request an integration's webhook
 * endpoint received, whatever its outcome. A row is one request. It says what
 * was done and which field keys changed, and never holds the request body or
 * a field value.
 *
 * The endpoints are public, so a rejected request collapses into the latest
 * matching rejected row of the last hour instead of adding one: requests that
 * fail authentication cannot grow the table.
 *
 * Writing here must never break a request. Every write is checked, and a
 * database failure is reported once per request instead of reaching the
 * caller.
 */
final class Webhook_Log {
	const TABLE_NAME           = 'newspack_integrations_webhook_log';
	const TABLE_VERSION        = '1.0';
	const TABLE_VERSION_OPTION = '_newspack_integrations_webhook_log_version';
	const CREATION_RETRY_AFTER = 'newspack_integrations_webhook_log_creation_retry_after';
	const CLEANUP_HOOK         = 'newspack_integrations_webhook_log_cleanup';

	const STATUS_SUCCESS  = 'success';
	const STATUS_QUEUED   = 'queued';
	const STATUS_IGNORED  = 'ignored';
	const STATUS_REJECTED = 'rejected';
	const STATUS_FAILED   = 'failed';

	/**
	 * Every status a row can have.
	 */
	const STATUSES = [ self::STATUS_SUCCESS, self::STATUS_QUEUED, self::STATUS_IGNORED, self::STATUS_REJECTED, self::STATUS_FAILED ];

	/**
	 * How long a rejected row keeps absorbing identical rejections.
	 */
	const REJECTED_COLLAPSE_WINDOW = HOUR_IN_SECONDS;

	/**
	 * Longest error message kept, in characters.
	 */
	const ERROR_MESSAGE_LENGTH = 1000;

	/**
	 * Whether a write failure was already reported during this request.
	 *
	 * @var bool
	 */
	private static $write_failure_reported = false;

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'maybe_create_table' ] );
		add_action( 'init', [ __CLASS__, 'schedule_cleanup' ] );
		// Zero accepted args: a bare do_action() passes an empty string, which
		// must not land in cleanup()'s batch size.
		add_action( self::CLEANUP_HOOK, [ __CLASS__, 'cleanup' ], 10, 0 );
		add_filter( 'wp_privacy_personal_data_erasers', [ __CLASS__, 'register_eraser' ] );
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
	 * Create or update the table when the stored schema version differs.
	 *
	 * The version is recorded only once the table exists with nothing left to
	 * change, so a failed creation or change is retried, hourly rather than on
	 * every request. See Push_Log::maybe_create_table().
	 */
	public static function maybe_create_table() {
		if ( self::TABLE_VERSION === get_option( self::TABLE_VERSION_OPTION ) ) {
			return;
		}
		if ( get_transient( self::CREATION_RETRY_AFTER ) ) {
			return;
		}

		global $wpdb;
		$table_name      = self::get_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		// The dbDelta parser needs two spaces after PRIMARY KEY and no spaces
		// inside index column lists, or it re-adds the indexes on every run.
		// Every key stays under MyISAM's 1,000-byte limit, where the table
		// would otherwise not be created: rejected_latest leaves status out,
		// and reader_email indexes the address alone.
		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			integration_id varchar(64) NOT NULL,
			endpoint varchar(64) NOT NULL DEFAULT '',
			method varchar(10) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL,
			http_status smallint(5) unsigned NOT NULL DEFAULT 0,
			action varchar(20) NOT NULL DEFAULT '',
			email varchar(191) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			reader_created tinyint(1) unsigned NOT NULL DEFAULT 0,
			readers_count int(10) unsigned NOT NULL DEFAULT 0,
			readers_unknown int(10) unsigned NOT NULL DEFAULT 0,
			fields text DEFAULT NULL,
			error_code varchar(100) NOT NULL DEFAULT '',
			error_message text DEFAULT NULL,
			repeat_count int(10) unsigned NOT NULL DEFAULT 0,
			duration_ms int(10) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY integration_updated (integration_id,updated_at),
			KEY integration_status (integration_id,status,updated_at),
			KEY rejected_latest (integration_id,endpoint,error_code,updated_at),
			KEY reader_email (email),
			KEY user_id (user_id)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$changes = dbDelta( $sql );

		// dbDelta does not report a statement that failed, so when it changed
		// something, ask it what is still left before recording the version.
		if ( self::table_exists() && ( empty( $changes ) || empty( dbDelta( $sql, false ) ) ) ) {
			update_option( self::TABLE_VERSION_OPTION, self::TABLE_VERSION );
		} else {
			set_transient( self::CREATION_RETRY_AFTER, 1, HOUR_IN_SECONDS );
		}
	}

	/**
	 * Whether the table is there.
	 *
	 * @return bool
	 */
	private static function table_exists(): bool {
		global $wpdb;
		$table_name = self::get_table_name();
		$found      = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// Some hosts store table names lowercased.
		return strtolower( (string) $found ) === strtolower( $table_name );
	}

	/**
	 * Record one request.
	 *
	 * @param array $args {
	 *     The request and its outcome.
	 *
	 *     @type string   $integration_id  The integration the endpoint belongs to. Required.
	 *     @type string   $endpoint        The endpoint slug.
	 *     @type string   $method          The HTTP method of the request.
	 *     @type string   $status          One of the STATUS_* constants. Required.
	 *     @type int      $http_status     The status code answered.
	 *     @type string   $action          What was done: 'store', 'pull', 'queue_pull' or ''.
	 *     @type string   $email           The reader's email, for a request about one reader.
	 *     @type int      $user_id         The reader's account, for a request about one reader.
	 *     @type bool     $reader_created  Whether the request created the reader.
	 *     @type int      $readers_count   Readers staged by a batch.
	 *     @type int      $readers_unknown Entries of a batch that matched no reader.
	 *     @type string[] $fields          Keys of the fields whose stored value changed. Keys only.
	 *     @type string   $error_code      A code for a rejection, a failure, a skip or a warning.
	 *     @type string   $error_message   Its message. Must carry no reader data.
	 *     @type int      $duration_ms     How long the request took.
	 * }
	 *
	 * @return int The row ID, or 0 when nothing was written.
	 */
	public static function record( array $args ): int {
		return (int) self::quietly( fn() => self::write( $args ) );
	}

	/**
	 * Run statements that can carry a reader's address without the database
	 * layer's own error output: a failed statement is copied whole into the
	 * PHP error log. report_write_failure() is the signal instead.
	 *
	 * @param callable $statements The statements to run.
	 *
	 * @return mixed What the callable returns.
	 */
	private static function quietly( callable $statements ) {
		global $wpdb;
		$errors_were_suppressed = $wpdb->suppress_errors( true );
		try {
			return $statements();
		} finally {
			$wpdb->suppress_errors( $errors_were_suppressed );
		}
	}

	/**
	 * Write the row for record().
	 *
	 * @param array $args The request, as record() documents it.
	 *
	 * @return int The row ID, or 0 when nothing was written.
	 */
	private static function write( array $args ): int {
		global $wpdb;

		$integration_id = (string) ( $args['integration_id'] ?? '' );
		$status         = (string) ( $args['status'] ?? '' );
		if ( '' === $integration_id || ! in_array( $status, self::STATUSES, true ) ) {
			return 0;
		}

		$now  = current_time( 'mysql', true );
		$data = [
			'integration_id'  => mb_substr( $integration_id, 0, 64 ),
			'endpoint'        => mb_substr( (string) ( $args['endpoint'] ?? '' ), 0, 64 ),
			'method'          => mb_substr( strtoupper( (string) ( $args['method'] ?? '' ) ), 0, 10 ),
			'status'          => $status,
			'http_status'     => max( 0, (int) ( $args['http_status'] ?? 0 ) ),
			'action'          => mb_substr( (string) ( $args['action'] ?? '' ), 0, 20 ),
			'email'           => self::normalize_email( (string) ( $args['email'] ?? '' ) ),
			'user_id'         => max( 0, (int) ( $args['user_id'] ?? 0 ) ),
			'reader_created'  => empty( $args['reader_created'] ) ? 0 : 1,
			'readers_count'   => max( 0, (int) ( $args['readers_count'] ?? 0 ) ),
			'readers_unknown' => max( 0, (int) ( $args['readers_unknown'] ?? 0 ) ),
			'fields'          => wp_json_encode( self::field_keys( $args['fields'] ?? [] ) ),
			'error_code'      => mb_substr( (string) ( $args['error_code'] ?? '' ), 0, 100 ),
			'error_message'   => mb_substr( (string) ( $args['error_message'] ?? '' ), 0, self::ERROR_MESSAGE_LENGTH ),
			'duration_ms'     => max( 0, (int) ( $args['duration_ms'] ?? 0 ) ),
			'created_at'      => $now,
			'updated_at'      => $now,
		];

		if ( self::STATUS_REJECTED === $status ) {
			$collapsed_into = self::collapse_rejected( $data );
			if ( $collapsed_into ) {
				return $collapsed_into;
			}
		}

		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			self::get_table_name(),
			$data,
			[ '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s' ]
		);
		if ( false === $inserted ) {
			self::report_write_failure();
			return 0;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * The field keys to store, from what a caller passed.
	 *
	 * A list of keys is kept as given. An associative array is taken to be
	 * key => value pairs, and only its keys are kept: the values are reader
	 * data, which this table never holds.
	 *
	 * @param mixed $fields What the caller passed as `fields`.
	 *
	 * @return string[]
	 */
	private static function field_keys( $fields ): array {
		if ( ! is_array( $fields ) ) {
			return [];
		}
		if ( ! array_is_list( $fields ) ) {
			$fields = array_keys( $fields );
		}
		return array_values( array_map( 'strval', array_filter( $fields, 'is_scalar' ) ) );
	}

	/**
	 * Shorten an email to the column's length, because the database rejects a
	 * longer value and the whole row with it. Lookups shorten the same way.
	 *
	 * @param string $email An email address.
	 *
	 * @return string
	 */
	private static function normalize_email( string $email ): string {
		return mb_substr( $email, 0, 191 );
	}

	/**
	 * Fold a rejected request into the latest rejected row for the same
	 * integration, endpoint, error and response, when that row was updated
	 * within the collapse window.
	 *
	 * The match is against the latest row of that combination, not the
	 * integration's latest row, so legitimate traffic or a second endpoint in
	 * between does not start a new row.
	 *
	 * @param array $data The row data built by write().
	 *
	 * @return int The row collapsed into, or 0 when a new row is needed.
	 */
	private static function collapse_rejected( array $data ): int {
		global $wpdb;
		$table_name = self::get_table_name();

		$latest_id = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'SELECT id FROM %i WHERE integration_id = %s AND endpoint = %s AND status = %s AND error_code = %s AND updated_at >= %s AND http_status = %d ORDER BY updated_at DESC, id DESC LIMIT 1',
				$table_name,
				$data['integration_id'],
				$data['endpoint'],
				self::STATUS_REJECTED,
				$data['error_code'],
				gmdate( 'Y-m-d H:i:s', time() - self::REJECTED_COLLAPSE_WINDOW ),
				$data['http_status']
			)
		);
		if ( ! $latest_id ) {
			return 0;
		}

		$updated = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'UPDATE %i SET repeat_count = repeat_count + 1, updated_at = %s, duration_ms = %d WHERE id = %d',
				$table_name,
				$data['updated_at'],
				$data['duration_ms'],
				$latest_id
			)
		);
		if ( false === $updated ) {
			self::report_write_failure();
			return 0;
		}

		// Nothing changed means the row was pruned between the two statements:
		// let the caller insert rather than return an ID that is gone.
		return 0 === (int) $updated ? 0 : $latest_id;
	}

	/**
	 * A page of an integration's rows, latest update first.
	 *
	 * @param array $args {
	 *     Query arguments.
	 *
	 *     @type string $integration_id The integration. Required.
	 *     @type string $search         A full email, which also matches the rows of the account
	 *                                  it belongs to, or the start of an address.
	 *     @type string $status         One of the STATUS_* constants.
	 *     @type string $endpoint       An endpoint slug.
	 *     @type int    $per_page       1 to 100. Default 25.
	 *     @type int    $page           Default 1.
	 *     @type string $orderby        'updated_at', the only order offered.
	 *     @type string $order          'ASC' or 'DESC' on the last update. Default 'DESC'.
	 * }
	 *
	 * @return array{items:array[],total:int}|\WP_Error The rows, or an error when the table could not be read.
	 */
	public static function query( array $args ): array|\WP_Error {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			[
				'integration_id' => '',
				'search'         => '',
				'status'         => '',
				'endpoint'       => '',
				'per_page'       => 25,
				'page'           => 1,
				'order'          => 'DESC',
			]
		);

		$table_name = self::get_table_name();
		$where      = [ 'integration_id = %s' ];
		$values     = [ $table_name, (string) $args['integration_id'] ];

		if ( in_array( $args['status'], self::STATUSES, true ) ) {
			$where[]  = 'status = %s';
			$values[] = $args['status'];
		}
		if ( '' !== (string) $args['endpoint'] ) {
			$where[]  = 'endpoint = %s';
			$values[] = (string) $args['endpoint'];
		}

		$search = trim( (string) $args['search'] );
		if ( '' !== $search && is_email( $search ) ) {
			// The users table is asked about the same address, so its statement
			// stays out of the error log like the ones against this table.
			$reader = self::quietly( fn() => get_user_by( 'email', $search ) );
			if ( $reader ) {
				$where[]  = '( email = %s OR user_id = %d )';
				$values[] = self::normalize_email( $search );
				$values[] = (int) $reader->ID;
			} else {
				$where[]  = 'email = %s';
				$values[] = self::normalize_email( $search );
			}
		} elseif ( '' !== $search ) {
			// Start of the address only: a match in the middle cannot use the
			// email index.
			$where[]  = 'email LIKE %s';
			$values[] = $wpdb->esc_like( self::normalize_email( $search ) ) . '%';
		}

		$where_sql = implode( ' AND ', $where );
		$order     = 'ASC' === strtoupper( (string) $args['order'] ) ? 'ASC' : 'DESC';
		$per_page  = min( 100, max( 1, (int) $args['per_page'] ) );
		$offset    = ( max( 1, (int) $args['page'] ) - 1 ) * $per_page;

		// $order is an allowlisted literal and $where_sql holds only
		// placeholders; every value is bound below.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$list_sql = "SELECT * FROM %i WHERE {$where_sql} ORDER BY updated_at {$order}, id {$order} LIMIT %d OFFSET %d";
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count_sql = "SELECT COUNT(*) FROM %i WHERE {$where_sql}";

		return self::quietly(
			function () use ( $wpdb, $list_sql, $count_sql, $values, $per_page, $offset ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$rows = $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $values, [ $per_page, $offset ] ) ), ARRAY_A );
				// $wpdb clears the error at the start of each statement, so each
				// read is asked about itself rather than about the pair.
				$read_failed = '' !== $wpdb->last_error;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$total       = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $values ) );
				$read_failed = $read_failed || '' !== $wpdb->last_error;

				if ( $read_failed ) {
					return self::read_failure();
				}

				return [
					'items' => array_map( [ __CLASS__, 'format_row' ], is_array( $rows ) ? $rows : [] ),
					'total' => $total,
				];
			}
		);
	}

	/**
	 * One row.
	 *
	 * @param int    $id             The row ID.
	 * @param string $integration_id The integration the caller is reading. A row of
	 *                               another integration reads as missing.
	 *
	 * @return array|\WP_Error|null The row, null when there is none, or an error when the table could not be read.
	 */
	public static function get( int $id, string $integration_id ): array|\WP_Error|null {
		global $wpdb;

		return self::quietly(
			function () use ( $wpdb, $id, $integration_id ) {
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d AND integration_id = %s', self::get_table_name(), $id, $integration_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				if ( '' !== $wpdb->last_error ) {
					return self::read_failure();
				}

				return is_array( $row ) ? self::format_row( $row ) : null;
			}
		);
	}

	/**
	 * What a read returns when the table did not answer.
	 *
	 * Reads run with the database layer's error output off, so without this a
	 * broken or missing table would read as an empty log. The message carries
	 * neither the statement nor the database's own text: either can quote a
	 * reader's address.
	 *
	 * @return \WP_Error
	 */
	private static function read_failure(): \WP_Error {
		return new \WP_Error( 'newspack_webhook_log_read_failed', __( 'Could not read the webhook log.', 'newspack-plugin' ) );
	}

	/**
	 * Give a row's numbers their types and decode its field keys; the
	 * database returns strings.
	 *
	 * @param array $row A table row.
	 *
	 * @return array
	 */
	private static function format_row( array $row ): array {
		foreach ( [ 'id', 'http_status', 'user_id', 'reader_created', 'readers_count', 'readers_unknown', 'repeat_count', 'duration_ms' ] as $column ) {
			$row[ $column ] = (int) $row[ $column ];
		}
		$fields               = json_decode( (string) $row['fields'], true );
		$row['fields']        = is_array( $fields ) ? array_values( array_map( 'strval', $fields ) ) : [];
		$row['error_message'] = (string) $row['error_message'];

		return $row;
	}

	/**
	 * Report a failed write, once per request.
	 *
	 * See Push_Log::report_write_failure() for why the database's own message
	 * is trimmed and why the recorded table version is forgotten when the
	 * table is gone.
	 */
	private static function report_write_failure() {
		if ( self::$write_failure_reported ) {
			return;
		}
		self::$write_failure_reported = true;

		global $wpdb;
		$db_error = preg_replace( "/'.*'/s", "'…'", $wpdb->last_error );

		if ( ! self::table_exists() ) {
			delete_option( self::TABLE_VERSION_OPTION );
		}

		Logger::newspack_log(
			'newspack_integrations_webhook_log_write_failed',
			'Could not write to the integrations webhook log.',
			[
				'db_error'   => $db_error,
				'user_email' => '',
			],
			'error'
		);
	}

	/**
	 * Schedule the hourly cleanup, unless the site disabled it.
	 */
	public static function schedule_cleanup() {
		register_deactivation_hook( NEWSPACK_PLUGIN_FILE, [ __CLASS__, 'unschedule_cleanup' ] );

		if ( defined( 'NEWSPACK_CRON_DISABLE' ) && is_array( NEWSPACK_CRON_DISABLE ) && in_array( self::CLEANUP_HOOK, NEWSPACK_CRON_DISABLE, true ) ) { // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing -- Documented in plugins/newspack-plugin/includes/oauth/class-oauth-transients.php.
			self::unschedule_cleanup();
		} elseif ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time(), 'hourly', self::CLEANUP_HOOK );
		}
	}

	/**
	 * Unschedule the cleanup.
	 */
	public static function unschedule_cleanup() {
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
	}

	/**
	 * How many days rows are kept, by status.
	 *
	 * @return array{success:int,queued:int,ignored:int,rejected:int,failed:int}
	 */
	public static function get_retention_days(): array {
		$defaults = [
			self::STATUS_SUCCESS  => 30,
			self::STATUS_QUEUED   => 30,
			self::STATUS_IGNORED  => 30,
			self::STATUS_REJECTED => 90,
			self::STATUS_FAILED   => 90,
		];

		/**
		 * Filters how many days webhook log rows are kept.
		 *
		 * @param array $retention_days {
		 *     Days since a row's last update, by status.
		 *
		 *     @type int $success  Default 30.
		 *     @type int $queued   Default 30.
		 *     @type int $ignored  Default 30.
		 *     @type int $rejected Default 90.
		 *     @type int $failed   Default 90.
		 * }
		 */
		$retention_days = wp_parse_args( (array) apply_filters( 'newspack_integrations_webhook_log_retention_days', $defaults ), $defaults );

		$days = [];
		foreach ( array_keys( $defaults ) as $status ) {
			$days[ $status ] = max( 1, (int) $retention_days[ $status ] );
		}
		return $days;
	}

	/**
	 * Delete rows past their retention window.
	 *
	 * Deletes run one integration and status at a time, the shape the
	 * integration_status index serves, in bounded batches. Only a batch that
	 * deletes rows counts against the cap, which is per run; rows left behind
	 * go in a later run.
	 *
	 * @param int $batch_size  Rows per delete.
	 * @param int $max_batches Deleting batches per run.
	 */
	public static function cleanup( $batch_size = 1000, $max_batches = 5 ) {
		global $wpdb;
		// A batch size of 0 deletes nothing while still looking like a full
		// batch, which would loop forever.
		$batch_size  = max( 1, (int) $batch_size );
		$max_batches = max( 1, (int) $max_batches );
		$table_name  = self::get_table_name();

		$cutoffs = [];
		foreach ( self::get_retention_days() as $status => $days ) {
			$cutoffs[ $status ] = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		}

		$integration_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT integration_id FROM %i', $table_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$batches         = 0;

		foreach ( $integration_ids as $integration_id ) {
			foreach ( $cutoffs as $status => $cutoff ) {
				do {
					if ( $batches >= $max_batches ) {
						return;
					}
					$deleted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
						$wpdb->prepare(
							'DELETE FROM %i WHERE integration_id = %s AND status = %s AND updated_at < %s LIMIT %d',
							$table_name,
							$integration_id,
							$status,
							$cutoff,
							$batch_size
						)
					);
					if ( false === $deleted ) {
						self::report_write_failure();
						return;
					}
					if ( $deleted > 0 ) {
						++$batches;
					}
				} while ( $deleted >= $batch_size );
			}
		}
	}

	/**
	 * Register the webhook log's personal-data eraser.
	 *
	 * @param array $erasers Registered erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['newspack-integrations-webhook-log'] = [
			'eraser_friendly_name' => __( 'Newspack integrations webhook log', 'newspack-plugin' ),
			'callback'             => [ __CLASS__, 'erase_personal_data' ],
		];
		return $erasers;
	}

	/**
	 * Erase a reader's rows.
	 *
	 * Rows hold the reader's email. Matching on the account as well reaches
	 * rows written under an earlier address. A reader has few rows, so one
	 * delete covers them and there is one page.
	 *
	 * @param string $email_address The reader's email.
	 * @param int    $page          The eraser page. Unused.
	 *
	 * @return array The eraser response.
	 */
	public static function erase_personal_data( $email_address, $page = 1 ) {
		$reader       = get_user_by( 'email', $email_address );
		$stored_email = self::normalize_email( (string) $email_address );
		$removed      = self::quietly( fn() => self::delete_reader_rows( $stored_email, $reader ? (int) $reader->ID : 0 ) );

		// A delete that failed leaves the rows in place. Reporting the erasure
		// as done would tell the admin the data is gone while it is still here.
		if ( false === $removed ) {
			self::report_write_failure();
			return [
				'items_removed'  => false,
				'items_retained' => true,
				'messages'       => [ __( 'The integrations webhook log could not be erased. Please try again.', 'newspack-plugin' ) ],
				'done'           => true,
			];
		}

		return [
			'items_removed'  => (int) $removed > 0,
			'items_retained' => false,
			'messages'       => [],
			'done'           => true,
		];
	}

	/**
	 * Delete the rows under an address, and under every account those rows
	 * name. Batch and rejected rows name no reader (an empty address, account
	 * 0) and are never matched.
	 *
	 * @param string $stored_email The reader's email, as the table stores it.
	 * @param int    $account_id   The WP user the address resolves to, 0 when none does.
	 *
	 * @return int|false Rows deleted, false when the database refused.
	 */
	private static function delete_reader_rows( string $stored_email, int $account_id ) {
		global $wpdb;
		$table_name = self::get_table_name();
		if ( '' === $stored_email ) {
			return 0;
		}

		$account_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT user_id FROM %i WHERE email = %s AND user_id > 0', $table_name, $stored_email ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( '' !== $wpdb->last_error ) {
			return false;
		}
		if ( $account_id > 0 ) {
			$account_ids[] = $account_id;
		}
		$account_ids = array_unique( array_map( 'intval', $account_ids ) );

		if ( ! $account_ids ) {
			return $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE email = %s', $table_name, $stored_email ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		$account_placeholders = implode( ', ', array_fill( 0, count( $account_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $account_placeholders carries only %d, one per account; the IDs are bound below.
		$delete_sql = "DELETE FROM %i WHERE email = %s OR user_id IN ( {$account_placeholders} )";
		return $wpdb->query( $wpdb->prepare( $delete_sql, array_merge( [ $table_name, $stored_email ], $account_ids ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	}
}
