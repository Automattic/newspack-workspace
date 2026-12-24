<?php
/**
 * Audit record of every reader ability call.
 *
 * @package Newspack
 */

namespace Newspack\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * One row per call: who or what acted, when, against which reader, and what
 * changed. Rows are append-only apart from a `started` row moving to its final
 * outcome, and a crashed call's row moving to what the call turned out to have
 * done.
 *
 * The table is also the idempotency ledger for money abilities: a unique index
 * on (ability, idempotency_key) means a key can be claimed by one call only.
 *
 * While a money call runs, `changes` holds how far it got: an empty list, or
 * what Money_Call noted. Null there means the call left no trail.
 *
 * Undo is not built. A reversal would be a new call whose row points at the
 * row it reverses through `reverses_log_id`, using the `changes` kept here.
 */
final class Audit_Log {
	const TABLE_NAME           = 'newspack_reader_ability_log';
	const TABLE_VERSION        = '1.1';
	const TABLE_VERSION_OPTION = '_newspack_reader_ability_log_version';
	const CLEANUP_HOOK         = 'newspack_reader_ability_log_cleanup';

	const OUTCOME_STARTED  = 'started';
	const OUTCOME_OK       = 'ok';
	const OUTCOME_ERROR    = 'error';
	const OUTCOME_REFUSED  = 'refused';
	const OUTCOME_REPLAYED = 'replayed';

	/**
	 * Days a read row is kept. Writes and money rows are kept.
	 */
	const READ_RETENTION_DAYS = 90;

	/**
	 * Rows one prune statement deletes, so a large backlog never holds a long
	 * lock.
	 */
	const PRUNE_BATCH = 5000;

	/**
	 * Rows per page of a personal data export.
	 */
	const EXPORT_PAGE = 500;

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'maybe_create_table' ] );
		add_action( 'init', [ __CLASS__, 'schedule_cleanup' ] );
		add_action( self::CLEANUP_HOOK, [ __CLASS__, 'cleanup' ], 10, 0 );
		add_filter( 'wp_privacy_personal_data_exporters', [ __CLASS__, 'register_exporter' ] );
		add_filter( 'wp_privacy_personal_data_erasers', [ __CLASS__, 'register_eraser' ] );
		// A deleted account can no longer be found by email, so erase as it goes.
		add_action( 'deleted_user', [ __CLASS__, 'erase_user' ] );
	}

	/**
	 * The table name.
	 */
	public static function get_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_NAME;
	}

	/**
	 * Create or update the table.
	 */
	public static function maybe_create_table() {
		// The dbDelta parser needs two spaces after PRIMARY KEY and no spaces
		// inside index column lists, or it re-adds the indexes on every run.
		Schema::maybe_install(
			self::get_table_name(),
			'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			ability varchar(100) NOT NULL,
			tier varchar(20) NOT NULL,
			actor_type varchar(20) NOT NULL,
			actor_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			agent varchar(100) DEFAULT NULL,
			on_behalf_of bigint(20) unsigned DEFAULT NULL,
			reader_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			object_type varchar(20) DEFAULT NULL,
			object_id bigint(20) unsigned DEFAULT NULL,
			outcome varchar(20) NOT NULL,
			error_code varchar(100) DEFAULT NULL,
			input longtext DEFAULT NULL,
			output longtext DEFAULT NULL,
			changes longtext DEFAULT NULL,
			approval_id char(36) DEFAULT NULL,
			idempotency_key varchar(191) DEFAULT NULL,
			input_hash char(64) DEFAULT NULL,
			reverses_log_id bigint(20) unsigned DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY idempotency (ability,idempotency_key),
			KEY reader (reader_user_id,created_at),
			KEY actor (actor_user_id,created_at),
			KEY tier_created (tier,created_at)',
			self::TABLE_VERSION,
			self::TABLE_VERSION_OPTION
		);
	}

	/**
	 * Write a row.
	 *
	 * @param array $row Column values; `created_at` defaults to now (UTC).
	 * @return int|false The row ID, or false when the row could not be written,
	 *                   including when the idempotency key is already taken.
	 */
	public static function insert( array $row ) {
		global $wpdb;
		$row = array_merge( [ 'created_at' => current_time( 'mysql', true ) ], self::encode( $row ) );
		$ok  = Schema::quietly( fn() => $wpdb->insert( self::get_table_name(), $row ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return $ok ? (int) $wpdb->insert_id : false;
	}

	/**
	 * Move a `started` row to its final outcome.
	 *
	 * @param int   $id     Row ID.
	 * @param array $fields Columns to set: outcome, error_code, output, changes.
	 */
	public static function finish( int $id, array $fields ): bool {
		return self::update(
			$fields,
			[
				'id'      => $id,
				'outcome' => self::OUTCOME_STARTED,
			]
		);
	}

	/**
	 * Correct the row of a call that crashed to what the call turned out to
	 * have done. A row that has moved on since it was read is left alone.
	 *
	 * @param array $row    The row, as read.
	 * @param array $fields Columns to set.
	 */
	public static function settle( array $row, array $fields ): bool {
		return self::update( $fields, array_intersect_key( $row, array_flip( [ 'id', 'outcome', 'changes' ] ) ) );
	}

	/**
	 * Update one row.
	 *
	 * @param array $fields Columns to set.
	 * @param array $where  Columns the row must match.
	 */
	private static function update( array $fields, array $where ): bool {
		global $wpdb;
		$updated = Schema::quietly(
			fn() => $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				self::get_table_name(),
				self::encode( $fields ),
				$where
			)
		);
		return 1 === $updated;
	}

	/**
	 * Note on a `started` row what the call is about to do.
	 *
	 * @param int   $id       Row ID.
	 * @param array $progress What to note, in place of any earlier note.
	 * @return bool False when it wasn't written, including when the row already
	 *              has its final outcome.
	 */
	public static function note_progress( int $id, array $progress ): bool {
		return self::finish( $id, [ 'changes' => $progress ] );
	}

	/**
	 * The row a money call claimed with this key, if any.
	 *
	 * @param string $ability Ability name.
	 * @param string $key     Idempotency key.
	 * @return array|null
	 */
	public static function find_by_key( string $ability, string $key ): ?array {
		global $wpdb;
		$row = Schema::quietly(
			fn() => $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare( 'SELECT * FROM %i WHERE ability = %s AND idempotency_key = %s', self::get_table_name(), $ability, $key ),
				ARRAY_A
			)
		);
		return $row ? $row : null;
	}

	/**
	 * Rows, newest first.
	 *
	 * @param array $where Column => value equality filters (ability, outcome, reader_user_id, actor_user_id).
	 * @param int   $limit Maximum rows.
	 * @return array[]
	 */
	public static function get_rows( array $where = [], int $limit = 50 ): array {
		global $wpdb;
		$allowed = [ 'ability', 'outcome', 'reader_user_id', 'actor_user_id', 'actor_type', 'approval_id' ];
		$clauses = [ '1=1' ];
		$values  = [ self::get_table_name() ];
		foreach ( array_intersect_key( $where, array_flip( $allowed ) ) as $column => $value ) {
			$clauses[] = '%i = %s';
			$values[]  = $column;
			$values[]  = (string) $value;
		}
		$values[] = max( 1, $limit );
		$sql      = 'SELECT * FROM %i WHERE ' . implode( ' AND ', $clauses ) . ' ORDER BY id DESC LIMIT %d';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		return (array) Schema::quietly( fn() => $wpdb->get_results( $wpdb->prepare( $sql, $values ), ARRAY_A ) );
	}

	/**
	 * Schedule the daily prune of old read rows.
	 */
	public static function schedule_cleanup() {
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time(), 'daily', self::CLEANUP_HOOK );
		}
	}

	/**
	 * Delete read rows past their retention. Rows of calls that changed
	 * something are never pruned.
	 */
	public static function cleanup() {
		global $wpdb;
		/**
		 * Filters how many days a read ability's audit row is kept.
		 *
		 * @param int $days Days.
		 */
		$days   = (int) apply_filters( 'newspack_reader_ability_read_retention_days', self::READ_RETENTION_DAYS );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS );
		do {
			$deleted = (int) Schema::quietly(
				fn() => $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->prepare( 'DELETE FROM %i WHERE tier = %s AND created_at < %s LIMIT %d', self::get_table_name(), Registry::TIER_READ, $cutoff, self::PRUNE_BATCH )
				)
			);
		} while ( self::PRUNE_BATCH === $deleted );
	}

	/**
	 * Register the personal data exporter.
	 *
	 * @param array $exporters Exporters.
	 */
	public static function register_exporter( array $exporters ): array {
		$exporters['newspack-reader-ability-log'] = [
			'exporter_friendly_name' => __( 'Newspack reader actions', 'newspack-plugin' ),
			'callback'               => [ __CLASS__, 'export' ],
		];
		return $exporters;
	}

	/**
	 * Register the personal data eraser.
	 *
	 * @param array $erasers Erasers.
	 */
	public static function register_eraser( array $erasers ): array {
		$erasers['newspack-reader-ability-log'] = [
			'eraser_friendly_name' => __( 'Newspack reader actions', 'newspack-plugin' ),
			'callback'             => [ __CLASS__, 'erase' ],
		];
		return $erasers;
	}

	/**
	 * Export the actions taken on a reader's account.
	 *
	 * @param string $email Reader email.
	 * @param int    $page  Page, from 1.
	 */
	public static function export( string $email, int $page = 1 ): array {
		global $wpdb;
		$user = get_user_by( 'email', $email );
		$rows = $user ? (array) Schema::quietly(
			fn() => $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare( 'SELECT id, created_at, ability, outcome FROM %i WHERE reader_user_id = %d ORDER BY id LIMIT %d OFFSET %d', self::get_table_name(), $user->ID, self::EXPORT_PAGE, ( max( 1, $page ) - 1 ) * self::EXPORT_PAGE ),
				ARRAY_A
			)
		) : [];
		$items = array_map(
			fn( $row ) => [
				'group_id'    => 'newspack-reader-actions',
				'group_label' => __( 'Actions on your account', 'newspack-plugin' ),
				'item_id'     => 'newspack-reader-action-' . $row['id'],
				'data'        => [
					[
						'name'  => __( 'Date', 'newspack-plugin' ),
						'value' => $row['created_at'],
					],
					[
						'name'  => __( 'Action', 'newspack-plugin' ),
						'value' => self::ability_label( $row['ability'] ),
					],
					[
						'name'  => __( 'Outcome', 'newspack-plugin' ),
						'value' => $row['outcome'],
					],
				],
			],
			$rows
		);
		return [
			'data' => $items,
			'done' => count( $rows ) < self::EXPORT_PAGE,
		];
	}

	/**
	 * An ability's label for a reader to read, or its name when it is gone.
	 *
	 * @param string $name Ability name.
	 */
	private static function ability_label( string $name ): string {
		$ability = function_exists( 'wp_has_ability' ) && wp_has_ability( $name ) ? wp_get_ability( $name ) : null;
		return $ability ? $ability->get_label() : $name;
	}

	/**
	 * Erase a reader's data from the records. The rows stay, so the record of
	 * who acted, on what and when survives; what they carried about the reader,
	 * and their link to the reader, go.
	 *
	 * @param string $email Reader email.
	 */
	public static function erase( string $email ): array {
		$user     = get_user_by( 'email', $email );
		$retained = ( $user ? self::erase_user( $user->ID ) : 0 ) + self::erase_unlinked_email( $email );
		return [
			'items_removed'  => $retained > 0,
			'items_retained' => $retained > 0,
			'messages'       => $retained > 0 ? [ __( 'Records of actions on this account were kept, without the reader data they held.', 'newspack-plugin' ) ] : [],
			'done'           => true,
		];
	}

	/**
	 * Erase one reader's data from the audit and approval records.
	 *
	 * @param int $user_id Reader.
	 * @return int Audit rows and approval records the reader was detached from.
	 */
	public static function erase_user( int $user_id ): int {
		global $wpdb;
		$approvals = Approvals::redact_reader( $user_id );
		return $approvals + (int) Schema::quietly(
			fn() => $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare( 'UPDATE %i SET input = NULL, output = NULL, changes = NULL, reader_user_id = 0 WHERE reader_user_id = %d', self::get_table_name(), $user_id )
			)
		);
	}

	/**
	 * Clear the input of rows that hold an email but name no reader, such as a
	 * password reset asked for an address with no account.
	 *
	 * @param string $email Email.
	 * @return int Rows cleared.
	 */
	private static function erase_unlinked_email( string $email ): int {
		global $wpdb;
		$needle = '%' . $wpdb->esc_like( (string) wp_json_encode( $email ) ) . '%';
		return (int) Schema::quietly(
			fn() => $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare( 'UPDATE %i SET input = NULL, output = NULL, changes = NULL WHERE reader_user_id = 0 AND input LIKE %s', self::get_table_name(), $needle )
			)
		);
	}

	/**
	 * JSON-encode the structured columns.
	 *
	 * @param array $row Column values.
	 */
	private static function encode( array $row ): array {
		foreach ( [ 'input', 'output', 'changes' ] as $column ) {
			if ( array_key_exists( $column, $row ) && null !== $row[ $column ] ) {
				$row[ $column ] = wp_json_encode( $row[ $column ] );
			}
		}
		// A value longer than its column fails the whole write, and an
		// unwritten row stops the call. Error codes and agent names come from
		// code and clients outside this class, so they are cut to fit.
		foreach ( [
			'error_code' => 100,
			'agent'      => 100,
		] as $column => $length ) {
			if ( isset( $row[ $column ] ) && is_string( $row[ $column ] ) ) {
				$row[ $column ] = mb_substr( $row[ $column ], 0, $length );
			}
		}
		return $row;
	}
}
Audit_Log::init();
