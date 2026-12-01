<?php
/**
 * Table installer for the reader abilities' records.
 *
 * @package Newspack
 */

namespace Newspack\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Creates or updates a custom table when its stored schema version differs.
 *
 * The version is recorded only once the table exists with nothing left to
 * change, so a failed creation is retried instead of leaving every write to
 * fail. Retries are hourly: a host that refuses the table refuses it each time.
 */
final class Schema {
	/**
	 * Install the table if its version option is stale.
	 *
	 * @param string $table_name     Full table name, prefix included.
	 * @param string $columns_sql    The body of CREATE TABLE, without the parentheses or charset.
	 * @param string $version        Schema version.
	 * @param string $version_option Option holding the installed version.
	 */
	public static function maybe_install( string $table_name, string $columns_sql, string $version, string $version_option ): void {
		if ( $version === get_option( $version_option ) ) {
			return;
		}
		$retry_after = $version_option . '_retry_after';
		if ( get_transient( $retry_after ) ) {
			return;
		}

		global $wpdb;
		$sql = "CREATE TABLE {$table_name} (\n{$columns_sql}\n) {$wpdb->get_charset_collate()};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$changes = dbDelta( $sql );

		// dbDelta does not report a failed statement. The table being there
		// confirms a creation, not a change, so after a change ask what is left.
		if ( self::table_exists( $table_name ) && ( empty( $changes ) || empty( dbDelta( $sql, false ) ) ) ) {
			update_option( $version_option, $version );
		} else {
			set_transient( $retry_after, 1, HOUR_IN_SECONDS );
		}
	}

	/**
	 * Whether the table is there.
	 *
	 * @param string $table_name Full table name.
	 */
	private static function table_exists( string $table_name ): bool {
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// Some hosts store table names lowercased.
		return strtolower( (string) $found ) === strtolower( $table_name );
	}

	/**
	 * Run statements without the database layer printing them on failure.
	 *
	 * Rows carry reader data, and a failed statement is otherwise copied whole
	 * into the PHP error log. Callers check the result instead.
	 *
	 * @param callable $statements The statements to run.
	 * @return mixed What the statements return.
	 */
	public static function quietly( callable $statements ) {
		global $wpdb;
		$errors_were_suppressed = $wpdb->suppress_errors( true );
		try {
			return $statements();
		} finally {
			$wpdb->suppress_errors( $errors_were_suppressed );
		}
	}

	/**
	 * JSON with object keys sorted at every depth, so equal data hashes equally.
	 *
	 * @param mixed $data The data.
	 */
	public static function canonical_json( $data ): string {
		return (string) wp_json_encode( self::sort_keys( $data ) );
	}

	/**
	 * Sort associative keys recursively.
	 *
	 * @param mixed $data The data.
	 * @return mixed
	 */
	private static function sort_keys( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		$data = array_map( [ __CLASS__, 'sort_keys' ], $data );
		if ( ! array_is_list( $data ) ) {
			ksort( $data );
		}
		return $data;
	}
}
