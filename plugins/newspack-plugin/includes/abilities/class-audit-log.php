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
 * outcome.
 *
 * The table is also the idempotency ledger for money abilities: a unique index
 * on (ability, idempotency_key) means a key can be claimed by one call only.
 *
 * Undo is not built. A reversal would be a new call whose row points at the
 * row it reverses through `reverses_log_id`, using the `changes` kept here.
 */
final class Audit_Log {
	const TABLE_NAME           = 'newspack_reader_ability_log';
	const TABLE_VERSION        = '1.0';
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
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'maybe_create_table' ] );
		add_action( 'init', [ __CLASS__, 'schedule_cleanup' ] );
		add_action( self::CLEANUP_HOOK, [ __CLASS__, 'cleanup' ], 10, 0 );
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
		global $wpdb;
		$updated = Schema::quietly(
			fn() => $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				self::get_table_name(),
				self::encode( $fields ),
				[
					'id'      => $id,
					'outcome' => self::OUTCOME_STARTED,
				]
			)
		);
		return 1 === $updated;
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
		Schema::quietly(
			fn() => $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare( 'DELETE FROM %i WHERE tier = %s AND created_at < %s LIMIT 5000', self::get_table_name(), Registry::TIER_READ, $cutoff )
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
		return $row;
	}
}
Audit_Log::init();
