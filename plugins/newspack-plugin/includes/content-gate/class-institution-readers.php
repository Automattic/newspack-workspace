<?php
/**
 * The readers each institution covers.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a stored record of which readers each institution covers through its
 * email domain and reader data rules, and the count the Institutions list shows.
 *
 * A reader is covered when the access check would let them in:
 * Institution::user_matches_reader_rules() decides, so a count never disagrees
 * with a gate about a reader. That check runs in PHP for one reader at a time,
 * so it cannot answer "how many" or "which readers" for a list. This class asks
 * it in the background and stores the answer:
 *
 * - One USER_META_KEY row for each institution that covers a reader. The Readers
 *   list filters and labels readers by these rows.
 * - The count and the time it was taken, in post meta on the institution.
 *
 * The record is refreshed once a day and when an institution is saved, so it
 * trails a change to a reader, such as a verified email address, by up to a day.
 * IP rules are left out: they match a visit, not a reader.
 *
 * A refresh checks only the readers who could match: those with an email
 * address on one of the domains, those who hold a value for the reader data
 * rule, and those the record already covers. It works through them within a
 * time budget and picks up where it stopped on the next run, so a large
 * institution never holds a request.
 */
final class Institution_Readers {

	/**
	 * User meta key, after the site's table prefix. One row for each institution
	 * that covers the reader, holding the institution's post ID.
	 */
	const USER_META_KEY = 'np_institution_covered_by';

	/**
	 * Post meta: the number of readers the institution covers, as of COUNTED_AT_META.
	 */
	const COUNT_META = 'np_institution_reader_count';

	/**
	 * Post meta: when the count was taken, as a Unix timestamp.
	 */
	const COUNTED_AT_META = 'np_institution_readers_counted_at';

	/**
	 * Post meta on an institution waiting for a refresh:
	 * [ 'cursor' => last user ID checked, 'rules' => hash of the rules that scan reads, 'token' => unique to each time it was queued ].
	 */
	const QUEUE_META = 'np_institution_readers_refresh';

	/**
	 * Daily event that queues every institution.
	 */
	const DAILY_HOOK = 'newspack_institution_readers_daily';

	/**
	 * Single event that works through the queue.
	 */
	const RUN_HOOK = 'newspack_institution_readers_run';

	/**
	 * Transient that keeps two runs from working through the queue at once.
	 */
	const LOCK_TRANSIENT = 'newspack_institution_readers_lock';

	/**
	 * Readers a refresh loads at a time.
	 */
	const BATCH_SIZE = 500;

	/**
	 * Seconds a background run works before it hands over to the next one.
	 */
	const RUN_SECONDS = 20;

	/**
	 * Seconds a save spends on the refresh before leaving the rest to the
	 * background. Enough for an institution of a few thousand readers.
	 */
	const SAVE_SECONDS = 2;

	/**
	 * The most users a site may have for a save to refresh within the request.
	 * Finding the first readers to check reads the whole users table when few
	 * match, which a save on a larger site should not wait for.
	 */
	const SAVE_MAX_USERS = 100000;

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		\add_action( 'init', [ __CLASS__, 'schedule' ] );
		\register_deactivation_hook( NEWSPACK_PLUGIN_FILE, [ __CLASS__, 'unschedule' ] );
		\add_action( 'rest_api_init', [ __CLASS__, 'register_rest_field' ] );
		\add_action( self::DAILY_HOOK, [ __CLASS__, 'queue_all' ] );
		\add_action( self::RUN_HOOK, [ __CLASS__, 'run' ] );
		\add_action( 'save_post_' . Institution::POST_TYPE, [ __CLASS__, 'queue' ] );
		// A REST save stores the rules after `save_post`, so the refresh that
		// follows the save starts here.
		\add_action( 'rest_after_insert_' . Institution::POST_TYPE, [ __CLASS__, 'refresh_after_save' ] );
		\add_action( 'before_delete_post', [ __CLASS__, 'forget_deleted' ] );
	}

	/**
	 * Schedule the daily refresh.
	 */
	public static function schedule(): void {
		if ( ! \wp_next_scheduled( self::DAILY_HOOK ) ) {
			\wp_schedule_event( time(), 'daily', self::DAILY_HOOK );
		}
	}

	/**
	 * Clear the scheduled refreshes.
	 */
	public static function unschedule(): void {
		\wp_clear_scheduled_hook( self::DAILY_HOOK );
		\wp_clear_scheduled_hook( self::RUN_HOOK );
	}

	/**
	 * The user meta key of the record. User meta is shared by the sites of a
	 * network and institution IDs are not, so the key carries the site's prefix.
	 *
	 * @return string
	 */
	public static function get_user_meta_key(): string {
		global $wpdb;
		return $wpdb->get_blog_prefix() . self::USER_META_KEY;
	}

	/**
	 * The institution's email domain and reader data rules, read from the post
	 * rather than Institution's cache, which can be minutes behind a save.
	 *
	 * @param int $institution_id Institution post ID.
	 *
	 * @return array{email_domain:string,reader_data:string}|null Null when the post is not a published institution.
	 */
	private static function get_reader_rules( int $institution_id ): ?array {
		$post = \get_post( $institution_id );
		if ( ! $post || Institution::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			return null;
		}
		return [
			'email_domain' => trim( (string) \get_post_meta( $institution_id, Institution::META_PREFIX . 'email_domain', true ) ),
			'reader_data'  => trim( (string) \get_post_meta( $institution_id, Institution::META_PREFIX . 'reader_data', true ) ),
		];
	}

	/**
	 * Whether an institution has a rule that can cover readers. One with IP rules
	 * only, or no rules, has no reader count.
	 *
	 * @param int $institution_id Institution post ID.
	 *
	 * @return bool
	 */
	public static function counts_readers( int $institution_id ): bool {
		return (bool) array_filter( self::get_reader_rules( $institution_id ) ?? [], 'strlen' );
	}

	/**
	 * An institution's place in the queue, read past this request's cache: a run
	 * in another process may have written it, or the rules, since this one last
	 * looked.
	 *
	 * @param int $institution_id Institution post ID.
	 *
	 * @return array{cursor:int,rules:string,token:string}|null Null when the institution is not queued.
	 */
	private static function get_queue_entry( int $institution_id ): ?array {
		\wp_cache_delete( $institution_id, 'post_meta' );
		$entry = \get_post_meta( $institution_id, self::QUEUE_META, true );
		return is_array( $entry ) ? $entry : null;
	}

	/**
	 * The institutions waiting for a refresh.
	 *
	 * @return int[] Institution post IDs.
	 */
	private static function get_queued_ids(): array {
		return \get_posts(
			[
				'post_type'      => Institution::POST_TYPE,
				'post_status'    => array_keys( \get_post_stati() ),
				'meta_key'       => self::QUEUE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Institution CPT; config-scale.
				'fields'         => 'ids',
				'posts_per_page' => -1, // phpcs:ignore WordPressVIPMinimum.Performance.NoPaging -- Institution CPT; config-scale.
				'orderby'        => 'ID',
				'order'          => 'ASC',
			]
		);
	}

	/**
	 * Whether an institution is waiting for a refresh.
	 *
	 * @param int $institution_id Institution post ID.
	 *
	 * @return bool
	 */
	public static function is_queued( int $institution_id ): bool {
		return is_array( \get_post_meta( $institution_id, self::QUEUE_META, true ) );
	}

	/**
	 * Queue an institution for a refresh from its first reader, and schedule a run.
	 *
	 * @param int $institution_id Institution post ID.
	 */
	public static function queue( $institution_id ): void {
		\update_post_meta(
			(int) $institution_id,
			self::QUEUE_META,
			[
				'cursor' => 0,
				'rules'  => '',
				// Tells a refresh under way that the institution was queued again.
				'token'  => \wp_generate_uuid4(),
			]
		);
		self::schedule_run();
	}

	/**
	 * Queue every published institution, and drop what the record still holds
	 * for an institution that is gone or no longer published.
	 */
	public static function queue_all(): void {
		global $wpdb;
		foreach ( array_keys( Institution::rebuild_cache() ) as $institution_id ) {
			if ( ! self::is_queued( (int) $institution_id ) ) {
				self::queue( (int) $institution_id );
			}
		}
		$recorded = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_value FROM $wpdb->usermeta WHERE meta_key = %s", self::get_user_meta_key() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__usermeta -- A distinct list no meta API offers; read once a day.
		foreach ( array_map( 'intval', $recorded ) as $institution_id ) {
			if ( null === self::get_reader_rules( $institution_id ) ) {
				self::forget( $institution_id );
			}
		}
		// Also restarts a queue left without a run, such as after the plugin was switched off.
		self::schedule_run();
	}

	/**
	 * Schedule a run of the queue, unless one is already due.
	 *
	 * @param int $delay Seconds from now.
	 */
	private static function schedule_run( int $delay = 0 ): void {
		if ( ! \wp_next_scheduled( self::RUN_HOOK ) ) {
			\wp_schedule_single_event( time() + $delay, self::RUN_HOOK );
		}
	}

	/**
	 * Refresh a just-saved institution within the save, as far as SAVE_SECONDS
	 * allows, so a small institution's count is right when the list reloads.
	 *
	 * @param \WP_Post $post The saved institution.
	 */
	public static function refresh_after_save( $post ): void {
		// Queued again here: a background run may have finished the entry `save_post`
		// queued before the rules were stored.
		self::queue( (int) $post->ID );
		if ( \get_user_count() <= self::SAVE_MAX_USERS ) {
			self::run( self::SAVE_SECONDS, (int) $post->ID );
		}
	}

	/**
	 * Work through the queue for a limited time. Whatever is left is picked up
	 * by the next run.
	 *
	 * @param int|float|string $seconds        How long to work. The run event passes none, for RUN_SECONDS.
	 * @param int|null         $institution_id Refresh this institution only.
	 */
	public static function run( $seconds = self::RUN_SECONDS, $institution_id = null ): void {
		$seconds = is_numeric( $seconds ) && $seconds > 0 ? (float) $seconds : self::RUN_SECONDS;
		// Scheduled before the work, so a run that dies still has a successor.
		self::schedule_run( MINUTE_IN_SECONDS );
		if ( \get_transient( self::LOCK_TRANSIENT ) ) {
			return;
		}
		\set_transient( self::LOCK_TRANSIENT, 1, (int) ceil( $seconds ) + MINUTE_IN_SECONDS );

		$deadline = microtime( true ) + $seconds;
		try {
			$ids = null === $institution_id ? self::get_queued_ids() : [ (int) $institution_id ];
			foreach ( $ids as $id ) {
				if ( ! self::refresh( (int) $id, $deadline ) ) {
					break;
				}
			}
		} finally {
			\delete_transient( self::LOCK_TRANSIENT );
		}

		if ( ! self::get_queued_ids() ) {
			\wp_clear_scheduled_hook( self::RUN_HOOK );
		}
	}

	/**
	 * Refresh one queued institution until it is done or the deadline passes.
	 *
	 * Each batch re-reads the institution's queue entry and rules. A save during
	 * the scan gives the entry a new token, and the scan then starts over from
	 * the first reader, so a count is never built from two sets of rules and a
	 * save is never left without a refresh.
	 *
	 * @param int   $institution_id Institution post ID.
	 * @param float $deadline       When to stop, as a microtime( true ) value.
	 *
	 * @return bool Whether the institution's refresh finished.
	 */
	private static function refresh( int $institution_id, float $deadline ): bool {
		do {
			$entry = self::get_queue_entry( $institution_id );
			if ( null === $entry ) {
				return true;
			}
			$rules = self::get_reader_rules( $institution_id );
			if ( null === $rules || ! array_filter( $rules, 'strlen' ) ) {
				self::forget( $institution_id );
				return true;
			}
			$rules_hash = md5( (string) \wp_json_encode( $rules ) );
			$cursor     = $rules_hash === ( $entry['rules'] ?? '' ) ? (int) ( $entry['cursor'] ?? 0 ) : 0;

			/**
			 * Filters how many readers a refresh of an institution's reader record
			 * loads at a time.
			 *
			 * @param int $batch_size The number of readers.
			 */
			$batch_size = max( 1, (int) \apply_filters( 'newspack_institution_readers_batch_size', self::BATCH_SIZE ) );
			$user_ids   = self::get_candidates( $institution_id, $rules, $cursor, $batch_size );
			\cache_users( $user_ids );
			$checked = 0;
			foreach ( $user_ids as $user_id ) {
				self::record( $institution_id, $user_id, Institution::user_matches_reader_rules( $user_id, $rules ) );
				$cursor = $user_id;
				++$checked;
				// Checking one reader can mean order lookups, so the clock is read after each.
				if ( microtime( true ) >= $deadline ) {
					break;
				}
			}
			$is_done = count( $user_ids ) === $checked && $checked < $batch_size;
			// A background run checks thousands of users, and each one stays in the
			// request's object cache otherwise.
			if ( \wp_doing_cron() && \wp_cache_supports( 'flush_runtime' ) ) {
				\wp_cache_flush_runtime();
			}

			if ( ! self::is_current( $institution_id, $entry ) ) {
				continue;
			}
			if ( ! $is_done ) {
				$next = [
					'cursor' => $cursor,
					'rules'  => $rules_hash,
				] + $entry;
				// Replaces the entry this batch read and no other, so a save in between keeps its own.
				\update_post_meta( $institution_id, self::QUEUE_META, $next, $entry );
				continue;
			}
			$count = self::count_recorded( $institution_id );
			// Counting takes a moment on a large site: a save in the meantime keeps its place in the queue.
			if ( self::is_current( $institution_id, $entry ) ) {
				\update_post_meta( $institution_id, self::COUNT_META, $count );
				\update_post_meta( $institution_id, self::COUNTED_AT_META, time() );
				\delete_post_meta( $institution_id, self::QUEUE_META, $entry );
				return true;
			}
		} while ( microtime( true ) < $deadline );

		return false;
	}

	/**
	 * Whether a queue entry a refresh is working from is still the institution's:
	 * false once the institution was queued again, or dropped from the queue.
	 *
	 * @param int   $institution_id Institution post ID.
	 * @param array $entry          The entry the refresh read.
	 *
	 * @return bool
	 */
	private static function is_current( int $institution_id, array $entry ): bool {
		$current = self::get_queue_entry( $institution_id );
		return null !== $current && ( $current['token'] ?? '' ) === ( $entry['token'] ?? '' );
	}

	/**
	 * The next users a refresh has to check, by ascending ID: those who could
	 * match a rule, and those the record already covers, who may no longer match.
	 *
	 * Only a guess at who matches. The access check decides, so this may return
	 * users who do not match but must not miss a reader who does.
	 *
	 * @param int   $institution_id Institution post ID.
	 * @param array $rules          The institution's email domain and reader data rules.
	 * @param int   $after          Return users with an ID above this one.
	 * @param int   $limit          The most users to return.
	 *
	 * @return int[]
	 */
	private static function get_candidates( int $institution_id, array $rules, int $after, int $limit ): array {
		global $wpdb;

		$conditions = [
			$wpdb->prepare( "EXISTS ( SELECT 1 FROM $wpdb->usermeta AS covered WHERE covered.user_id = u.ID AND covered.meta_key = %s AND covered.meta_value = %s )", self::get_user_meta_key(), (string) $institution_id ), // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__usermeta -- A set-based read no meta API offers.
		];
		foreach ( array_filter( array_map( 'trim', explode( ',', str_replace( PHP_EOL, ',', strtolower( $rules['email_domain'] ) ) ) ), 'strlen' ) as $domain ) {
			$conditions[] = $wpdb->prepare( 'u.user_email LIKE %s', '%@' . $wpdb->esc_like( $domain ) );
		}
		$reader_data_condition = self::get_reader_data_condition( $rules['reader_data'] );
		if ( $reader_data_condition ) {
			$conditions[] = $reader_data_condition;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users -- Each condition is prepared above; a set-based read WP_User_Query cannot express, run in the background.
		$user_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT u.ID FROM $wpdb->users AS u WHERE u.ID > %d AND ( " . implode( ' OR ', $conditions ) . ' ) ORDER BY u.ID ASC LIMIT %d',
				$after,
				$limit
			)
		);
		// phpcs:enable
		return array_map( 'intval', $user_ids );
	}

	/**
	 * The SQL condition for users who could match a reader data rule, with the
	 * users table aliased `u`.
	 *
	 * A reader matches only with a stored value for every key of the rule, so
	 * holding one for the first key is a fair guess. The exception is a key
	 * whose value the server can work out when none is stored: a rule made only
	 * of those could match any user, so every user with a reader role is checked.
	 *
	 * @param string $reader_data The rule, as `key=value` pairs separated by `;`.
	 *
	 * @return string Empty when the rule can match nobody.
	 */
	private static function get_reader_data_condition( string $reader_data ): string {
		global $wpdb;
		$stored_key = null;
		foreach ( array_filter( array_map( 'trim', explode( ';', $reader_data ) ), 'strlen' ) as $item ) {
			$pair = explode( '=', $item, 2 );
			$key  = trim( $pair[0] );
			// The access check refuses a rule holding a malformed pair or a key it does not trust.
			if ( 2 !== count( $pair ) || ! Reader_Data_Trust::is_trusted_key( $key ) ) {
				return '';
			}
			if ( null === $stored_key && ! Reader_Data_Trust::is_derived_key( $key ) ) {
				$stored_key = $key;
			}
		}
		if ( '' === trim( $reader_data ) ) {
			return '';
		}
		if ( null === $stored_key ) {
			return self::get_reader_role_condition();
		}
		return $wpdb->prepare( "EXISTS ( SELECT 1 FROM $wpdb->usermeta AS reader_data WHERE reader_data.user_id = u.ID AND reader_data.meta_key = %s )", Reader_Data::get_meta_key_name( $stored_key ) ); // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__usermeta -- A set-based read no meta API offers.
	}

	/**
	 * The SQL condition for users with one of the roles the Readers list shows,
	 * with the users table aliased `u`.
	 *
	 * @return string
	 */
	private static function get_reader_role_condition(): string {
		global $wpdb;
		$roles = [];
		foreach ( Reader_Activation::get_reader_roles() as $role ) {
			$roles[] = $wpdb->prepare( 'roles.meta_value LIKE %s', '%' . $wpdb->esc_like( '"' . $role . '"' ) . '%' );
		}
		if ( ! $roles ) {
			return '';
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__usermeta -- Each role is prepared above; a set-based read no meta API offers.
		return $wpdb->prepare( "EXISTS ( SELECT 1 FROM $wpdb->usermeta AS roles WHERE roles.user_id = u.ID AND roles.meta_key = %s AND ( " . implode( ' OR ', $roles ) . ' ) )', $wpdb->get_blog_prefix() . 'capabilities' );
	}

	/**
	 * Record whether an institution covers a user.
	 *
	 * @param int  $institution_id Institution post ID.
	 * @param int  $user_id        User ID.
	 * @param bool $is_covered     Whether the institution covers the user.
	 */
	private static function record( int $institution_id, int $user_id, bool $is_covered ): void {
		$is_recorded = in_array( $institution_id, self::get_institution_ids( $user_id ), true );
		if ( $is_covered && ! $is_recorded ) {
			\add_user_meta( $user_id, self::get_user_meta_key(), (string) $institution_id );
		} elseif ( ! $is_covered && $is_recorded ) {
			\delete_user_meta( $user_id, self::get_user_meta_key(), (string) $institution_id );
		}
	}

	/**
	 * The institutions the record says cover a user.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return int[] Institution post IDs.
	 */
	public static function get_institution_ids( int $user_id ): array {
		return array_values( array_unique( array_map( 'intval', (array) \get_user_meta( $user_id, self::get_user_meta_key(), false ) ) ) );
	}

	/**
	 * Which of an institution's rules covers a user the record lists for it, for
	 * a label next to the institution's name.
	 *
	 * @param int $institution_id Institution post ID.
	 * @param int $user_id        User ID.
	 *
	 * @return string|null `email_domain` when the email domain rule admits the user, otherwise
	 *                     `reader_data` when that rule does. Null when neither does: the
	 *                     record can trail the reader by a day.
	 */
	public static function get_covering_rule( int $institution_id, int $user_id ): ?string {
		$rules = self::get_reader_rules( $institution_id );
		if ( ! $rules ) {
			return null;
		}
		if ( '' !== $rules['email_domain'] && Access_Rules::is_email_domain_whitelisted( $user_id, $rules['email_domain'] ) ) {
			return 'email_domain';
		}
		return '' !== $rules['reader_data'] && Access_Rules::has_reader_data( $user_id, $rules['reader_data'] ) ? 'reader_data' : null;
	}

	/**
	 * How many readers the record covers for an institution, counted the way the
	 * Readers list would list them under its Institution filter.
	 *
	 * @param int $institution_id Institution post ID.
	 *
	 * @return int
	 */
	private static function count_recorded( int $institution_id ): int {
		$query = new \WP_User_Query(
			Subscribers_Filters::reader_query_args( [ 'institution' => [ $institution_id ] ] ) + [
				'number'        => 1,
				'fields'        => 'ID',
				'count_total'   => true,
				// Read from the rows just written, not from a cached answer.
				'cache_results' => false,
			]
		);
		return (int) $query->get_total();
	}

	/**
	 * Drop everything recorded for an institution that no longer counts readers.
	 *
	 * @param int $institution_id Institution post ID.
	 */
	private static function forget( int $institution_id ): void {
		\delete_metadata( 'user', 0, self::get_user_meta_key(), (string) $institution_id, true );
		\delete_post_meta( $institution_id, self::COUNT_META );
		\delete_post_meta( $institution_id, self::COUNTED_AT_META );
		\delete_post_meta( $institution_id, self::QUEUE_META );
	}

	/**
	 * Drop the record of a deleted institution.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function forget_deleted( $post_id ): void {
		if ( Institution::POST_TYPE === \get_post_type( $post_id ) ) {
			self::forget( (int) $post_id );
		}
	}

	/**
	 * What the Institutions list shows for an institution's readers.
	 *
	 * @param int $institution_id Institution post ID.
	 *
	 * @return array{count:?int,counted_at:?int,is_refreshing:bool}|null Null for an institution that has no reader count:
	 *                                                                    one with IP rules only, or no rules. `count` is
	 *                                                                    null until the first count is in.
	 */
	public static function get_summary( int $institution_id ): ?array {
		if ( ! self::counts_readers( $institution_id ) ) {
			return null;
		}
		$count      = \get_post_meta( $institution_id, self::COUNT_META, true );
		$counted_at = \get_post_meta( $institution_id, self::COUNTED_AT_META, true );
		return [
			'count'         => '' === $count ? null : (int) $count,
			'counted_at'    => '' === $counted_at ? null : (int) $counted_at,
			'is_refreshing' => self::is_queued( $institution_id ),
		];
	}

	/**
	 * Add the readers summary to an institution's REST response.
	 */
	public static function register_rest_field(): void {
		\register_rest_field(
			Institution::POST_TYPE,
			'readers',
			[
				// Who an institution covers is part of its rules, so it follows their capability.
				'get_callback' => fn( $post ) => \current_user_can( Institution_REST_Controller::RULES_CAPABILITY ) ? self::get_summary( (int) $post['id'] ) : null,
				'schema'       => [
					'description' => __( 'The readers the institution covers through its email domain and reader data rules.', 'newspack-plugin' ),
					'type'        => [ 'object', 'null' ],
					'context'     => [ 'edit' ],
					'readonly'    => true,
					'properties'  => [
						'count'         => [ 'type' => [ 'integer', 'null' ] ],
						'counted_at'    => [ 'type' => [ 'integer', 'null' ] ],
						'is_refreshing' => [ 'type' => 'boolean' ],
					],
				],
			]
		);
	}

	/**
	 * The institutions the Readers list can filter by: the published ones that
	 * count readers, by title.
	 *
	 * @return array<array{id:int,title:string}>
	 */
	public static function get_filter_options(): array {
		$options      = [];
		$institutions = Institution::get_options();
		\update_postmeta_cache( array_column( $institutions, 'value' ) );
		foreach ( $institutions as $option ) {
			if ( self::counts_readers( (int) $option['value'] ) ) {
				$options[] = [
					'id'    => (int) $option['value'],
					'title' => Institution::get_decoded_name( (int) $option['value'] ),
				];
			}
		}
		return $options;
	}

	/**
	 * Narrow a reader query to the readers recorded for any of the institutions
	 * in its `newspack_institutions` var.
	 *
	 * Part of the reader query, not an ID set: an institution can cover more
	 * readers than a set may hold, and the total has to stay right past that.
	 *
	 * @param \WP_User_Query $query The user query.
	 */
	public static function filter_user_query( \WP_User_Query $query ): void {
		$institution_ids = $query->get( 'newspack_institutions' );
		if ( ! is_array( $institution_ids ) || ! $institution_ids ) {
			return;
		}
		global $wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $institution_ids ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users, WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__usermeta -- Names the tables WP_User_Query already reads; one placeholder for each ID.
		$query->query_where .= $wpdb->prepare(
			" AND EXISTS ( SELECT 1 FROM $wpdb->usermeta AS institutions WHERE institutions.user_id = $wpdb->users.ID AND institutions.meta_key = %s AND institutions.meta_value IN ( $placeholders ) )",
			array_merge( [ self::get_user_meta_key() ], array_map( 'strval', $institution_ids ) )
		);
		// phpcs:enable
	}
}
Institution_Readers::init();
