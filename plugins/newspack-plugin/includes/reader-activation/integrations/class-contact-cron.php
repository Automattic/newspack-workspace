<?php
/**
 * Contact Cron orchestration class
 *
 * Handles recurring pull and push of contact data via WP-Cron.
 *
 * @package Newspack
 */

namespace Newspack\Reader_Activation\Integrations;

use Newspack\Reader_Activation\Contact_Sync;
use Newspack\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Contact Cron Class.
 *
 * Manages recurring contact data synchronization: queues users for
 * pull (from integrations) and push (to integrations), processes
 * them in batch via WP-Cron.
 */
class Contact_Cron {
	/**
	 * Cron interval in seconds (5 minutes).
	 *
	 * @var int
	 */
	const CRON_INTERVAL = 300;

	/**
	 * User meta key for last enqueue timestamp.
	 *
	 * @var string
	 */
	const LAST_ENQUEUE_META = 'newspack_contact_cron_last_enqueue';

	/**
	 * WP-Cron hook for batch processing.
	 *
	 * @var string
	 */
	const CRON_HOOK = 'newspack_contact_cron_batch';

	/**
	 * User meta key to stage a user for pull.
	 *
	 * @var string
	 */
	const PULL_PENDING_META = 'newspack_contact_cron_pull_pending';

	/**
	 * User meta key to stage a user for push.
	 *
	 * @var string
	 */
	const PUSH_PENDING_META = 'newspack_contact_cron_push_pending';

	/**
	 * WP-Cron schedule name.
	 *
	 * @var string
	 */
	const CRON_SCHEDULE = 'newspack_contact_cron_interval';

	/**
	 * How many staged readers one run of the pull batch takes. A reader is
	 * staged by a visit or by anything else that asks for a pull, so a burst
	 * can be far larger than a run can finish: the rest wait for later runs.
	 * Filter: `newspack_contact_cron_pull_batch_size`.
	 *
	 * @var int
	 */
	const PULL_BATCH_SIZE = 100;

	/**
	 * How long the oldest staged reader may wait, in seconds, before the pull
	 * queue is reported as not draining.
	 * Filter: `newspack_contact_cron_pull_backlog_alert_age`.
	 *
	 * @var int
	 */
	const PULL_BACKLOG_ALERT_AGE = HOUR_IN_SECONDS;

	/**
	 * Transient held while a pull batch runs, so two runs never work the same
	 * readers.
	 *
	 * @var string
	 */
	const PULL_LOCK = 'newspack_contact_cron_pull_lock';

	/**
	 * Transient set once the backlog was reported, so it is reported at most
	 * once an hour.
	 *
	 * @var string
	 */
	const PULL_BACKLOG_ALERTED = 'newspack_contact_cron_pull_backlog_alerted';

	/**
	 * Logger header for Contact Cron messages.
	 *
	 * @var string
	 */
	const LOGGER_HEADER = 'NEWSPACK-CONTACT-CRON';

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_filter( 'cron_schedules', [ __CLASS__, 'add_cron_schedule' ] ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected
		add_action( 'init', [ __CLASS__, 'maybe_enqueue_contact' ], 20 );
		add_action( 'init', [ __CLASS__, 'schedule_cron' ] );
		add_action( self::CRON_HOOK, [ __CLASS__, 'handle_batch' ] );
	}

	/**
	 * Register custom cron schedule.
	 *
	 * @param array $schedules Existing cron schedules.
	 * @return array Modified schedules.
	 */
	public static function add_cron_schedule( $schedules ) {
		$schedules[ self::CRON_SCHEDULE ] = [
			'interval' => self::CRON_INTERVAL,
			'display'  => __( 'Newspack Contact Cron Interval', 'newspack-plugin' ),
		];
		return $schedules;
	}

	/**
	 * Enqueue contact data for pull and push for the current logged-in user.
	 *
	 * If the last pull is stale (> 24 h), the pull runs synchronously.
	 */
	public static function maybe_enqueue_contact() {
		if ( ! is_user_logged_in() ) {
			return;
		}

		$user_id      = get_current_user_id();
		$last_enqueue = (int) get_user_meta( $user_id, self::LAST_ENQUEUE_META, true );

		if ( ( time() - $last_enqueue ) < self::CRON_INTERVAL ) {
			return;
		}
		update_user_meta( $user_id, self::LAST_ENQUEUE_META, time() );

		self::enqueue_for_push( $user_id );

		if ( Contact_Pull::is_stale( $last_enqueue ) ) {
			$result = Contact_Pull::pull_sync();
			if ( is_wp_error( $result ) ) {
				self::enqueue_for_pull( $user_id );
			}
		} else {
			self::enqueue_for_pull( $user_id );
		}
	}

	/**
	 * Stage a user for pull.
	 *
	 * A reader who is already staged keeps their place: the batch takes the
	 * oldest first, so moving them to the back on every new request would let
	 * an active reader wait forever behind a backlog.
	 *
	 * @param int $user_id WordPress user ID.
	 */
	public static function enqueue_for_pull( $user_id ) {
		add_user_meta( $user_id, self::PULL_PENDING_META, time(), true );
	}

	/**
	 * Stage a user for push.
	 *
	 * @param int $user_id WordPress user ID.
	 */
	public static function enqueue_for_push( $user_id ) {
		update_user_meta( $user_id, self::PUSH_PENDING_META, time() );
	}

	/**
	 * Get user IDs staged for a given meta key.
	 *
	 * Queries wp_usermeta directly to avoid the JOIN overhead of WP_User_Query.
	 *
	 * @param string $meta_key The user meta key.
	 * @param int    $limit    Optional. Take only this many, longest staged first. 0 takes all.
	 * @return int[] User IDs.
	 */
	private static function get_pending_users( $meta_key, $limit = 0 ) {
		global $wpdb;
		if ( $limit > 0 ) {
			// Grouped because concurrent requests can stage one reader twice.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$user_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s GROUP BY user_id ORDER BY MIN(CAST(meta_value AS UNSIGNED)) ASC, user_id ASC LIMIT %d",
					$meta_key,
					$limit
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$user_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s",
					$meta_key
				)
			);
		}
		return array_map( 'intval', $user_ids );
	}

	/**
	 * Ensure the recurring cron event is scheduled.
	 *
	 * Respects NEWSPACK_CRON_DISABLE to allow selective disabling.
	 */
	public static function schedule_cron() {
		register_deactivation_hook( NEWSPACK_PLUGIN_FILE, [ __CLASS__, 'deactivate_cron' ] );

		if ( defined( 'NEWSPACK_CRON_DISABLE' ) && is_array( NEWSPACK_CRON_DISABLE ) && in_array( self::CRON_HOOK, NEWSPACK_CRON_DISABLE, true ) ) { // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing -- Documented in plugins/newspack-plugin/includes/oauth/class-oauth-transients.php.
			self::deactivate_cron();
		} elseif ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time(), self::CRON_SCHEDULE, self::CRON_HOOK );
		}
	}

	/**
	 * Deactivate the cron event.
	 */
	public static function deactivate_cron() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Handle the recurring cron event.
	 *
	 * Processes both pull and push queues.
	 */
	public static function handle_batch() {
		self::handle_batch_pull();
		self::handle_batch_push();
	}

	/**
	 * Process the pull queue.
	 *
	 * Takes the readers staged longest, up to the batch size, pulls each one
	 * and removes the flag per-user. A run that finds another still at work
	 * leaves the queue alone.
	 */
	private static function handle_batch_pull() {
		if ( get_transient( self::PULL_LOCK ) ) {
			Logger::log( 'Batch pull skipped: another run holds the lock.', self::LOGGER_HEADER );
			return;
		}
		// Outlives the interval so the next run cannot start under a slow one,
		// and expires on its own if this process dies before releasing it.
		set_transient( self::PULL_LOCK, time(), 2 * self::CRON_INTERVAL );

		try {
			self::run_batch_pull();
			self::maybe_report_pull_backlog();
		} finally {
			delete_transient( self::PULL_LOCK );
		}
	}

	/**
	 * Pull one batch of staged readers.
	 */
	private static function run_batch_pull() {
		/**
		 * Filters how many staged readers one run of the pull batch takes.
		 *
		 * @param int $batch_size Number of readers.
		 */
		$batch_size = max( 1, (int) apply_filters( 'newspack_contact_cron_pull_batch_size', self::PULL_BATCH_SIZE ) );
		$queue      = self::get_pending_users( self::PULL_PENDING_META, $batch_size );
		if ( empty( $queue ) ) {
			return;
		}

		Logger::log( 'Batch pull started for ' . count( $queue ) . ' user(s).', self::LOGGER_HEADER );

		$pending_retries = Contact_Pull::get_pending_retry_integration_ids();

		foreach ( $queue as $user_id ) {
			delete_user_meta( $user_id, self::PULL_PENDING_META );
			// A pending retry fetches its own integration and no other. The
			// rest are pulled now: skipping the reader would lose whatever
			// another integration staged them for.
			$retrying = array_map( 'strval', $pending_retries[ $user_id ] ?? [] );
			if ( ! empty( $retrying ) ) {
				Logger::log( 'Batch pull for user ' . $user_id . ' leaves out integrations with pending pull retries: ' . implode( ', ', $retrying ) . '.', self::LOGGER_HEADER );
			}
			$result = Contact_Pull::pull_all( $user_id, $retrying );
			if ( is_wp_error( $result ) ) {
				Logger::error( 'Batch pull failed for user ' . $user_id . ': ' . $result->get_error_message(), self::LOGGER_HEADER );
			}
		}

		Logger::log( 'Batch pull completed.', self::LOGGER_HEADER );
	}

	/**
	 * Report a pull queue that is not draining.
	 *
	 * Goes by how long the oldest staged reader has waited, not by how many
	 * are staged: a long queue that empties is fine, a short one that does not
	 * means readers' data is going stale. Reported at most once an hour, and
	 * without naming a reader.
	 */
	private static function maybe_report_pull_backlog() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$backlog = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS staged, MIN(CAST(meta_value AS UNSIGNED)) AS oldest FROM {$wpdb->usermeta} WHERE meta_key = %s",
				self::PULL_PENDING_META
			)
		);
		$staged = $backlog ? (int) $backlog->staged : 0;
		if ( 0 === $staged ) {
			return;
		}

		/**
		 * Filters how long, in seconds, the oldest staged reader may wait
		 * before the pull queue is reported as not draining.
		 *
		 * @param int $age Seconds.
		 */
		$alert_age   = (int) apply_filters( 'newspack_contact_cron_pull_backlog_alert_age', self::PULL_BACKLOG_ALERT_AGE );
		$oldest_wait = time() - (int) $backlog->oldest;
		if ( $oldest_wait <= $alert_age || get_transient( self::PULL_BACKLOG_ALERTED ) ) {
			return;
		}
		set_transient( self::PULL_BACKLOG_ALERTED, time(), HOUR_IN_SECONDS );

		Logger::newspack_log(
			'newspack_contact_cron_pull_backlog',
			sprintf( 'The integrations pull queue is not draining: %d reader(s) staged, the oldest for %d minute(s).', $staged, (int) floor( $oldest_wait / MINUTE_IN_SECONDS ) ),
			[
				'file'        => 'newspack_contact_cron',
				// An empty email keeps the log from naming whoever's request ran the cron.
				'user_email'  => '',
				'staged'      => $staged,
				'oldest_wait' => $oldest_wait,
			],
			'error'
		);
	}

	/**
	 * Process the push queue.
	 *
	 * Queries users staged for push, processes each one,
	 * and removes the flag per-user after processing.
	 */
	private static function handle_batch_push() {
		$queue = self::get_pending_users( self::PUSH_PENDING_META );
		if ( empty( $queue ) ) {
			return;
		}

		Logger::log( 'Batch push started for ' . count( $queue ) . ' user(s).', self::LOGGER_HEADER );

		$pending_retries = Contact_Sync::get_pending_retry_user_ids();

		foreach ( $queue as $user_id ) {
			delete_user_meta( $user_id, self::PUSH_PENDING_META );
			if ( isset( $pending_retries[ $user_id ] ) ) {
				Logger::log( 'Batch push skipping user ' . $user_id . ': pending sync retries.', self::LOGGER_HEADER );
				continue;
			}
			$result = Contact_Sync::sync_contact( $user_id, 'Recurring sync routine' );
			if ( is_wp_error( $result ) ) {
				Logger::error( 'Batch push failed for user ' . $user_id . ': ' . $result->get_error_message(), self::LOGGER_HEADER );
			}
		}

		Logger::log( 'Batch push completed.', self::LOGGER_HEADER );
	}
}
