<?php
/**
 * Sends last year's donors a link to their printable donation statement each January.
 *
 * @package Newspack
 */

namespace Newspack;

use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Each January, walks the previous year's paid orders in batches with Action
 * Scheduler and sends each donor one email linking to that year's statement in My
 * Account. A marker on the reader records the last year they were sent, so a rerun
 * or an overlapping batch never sends a second copy. Readers whose paid orders that
 * year hold no donation are skipped.
 *
 * Like the statement, the run goes by when an order was paid, or when it was placed
 * if it has no payment date: a first pass walks the orders paid that year, a second
 * the orders placed that year with no payment date. Each batch picks up after the
 * last order ID of the one before, so orders that change status during the run
 * don't shift the batches.
 */
final class Donation_Statement_Email {
	const EMAIL_TYPE       = 'reader-revenue-donation-statement';
	const RUN_HOOK         = 'newspack_donation_statement_email_run';
	const BATCH_HOOK       = 'newspack_donation_statement_email_batch';
	const ACTION_GROUP     = 'newspack';
	const SENT_META        = 'np_donation_statement_email_year';
	const SCHEDULED_OPTION = 'newspack_donation_statement_email_next_run';
	const AFTER_QUERY_VAR  = 'newspack_donation_statement_after';
	const BY_DATE_PAID     = 'date_paid';
	const BY_DATE_CREATED  = 'date_created';

	/**
	 * Hook the email and its schedule.
	 */
	public static function init(): void {
		add_filter( 'newspack_email_configs', [ __CLASS__, 'add_email_config' ], 11 );
		add_action( 'action_scheduler_init', [ __CLASS__, 'maybe_schedule' ] );
		add_action( self::RUN_HOOK, [ __CLASS__, 'run' ] );
		add_action( self::BATCH_HOOK, [ __CLASS__, 'process_batch' ], 10, 3 );
		add_filter( 'newspack_action_scheduler_hook_labels', [ __CLASS__, 'register_hook_labels' ] );
	}

	/**
	 * Name the scheduled actions in the Action Scheduler list.
	 *
	 * @param array $labels Hook slug => label pairs.
	 * @return array
	 */
	public static function register_hook_labels( $labels ) {
		$labels[ self::RUN_HOOK ]   = __( 'Yearly Donation Statements', 'newspack-plugin' );
		$labels[ self::BATCH_HOOK ] = __( 'Yearly Donation Statements Batch', 'newspack-plugin' );
		return $labels;
	}

	/**
	 * Whether statements are available to link to.
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		return Reader_Activation::is_enabled() && My_Account_Invoices::is_available();
	}

	/**
	 * Whether statements go out: they are available, and the publisher offers them.
	 * Independent of the email's own on/off switch, which Emails::can_send_email() checks.
	 *
	 * @return bool
	 */
	public static function is_offered(): bool {
		return self::is_available() && My_Account_Invoices::offers_statements();
	}

	/**
	 * Register the email.
	 *
	 * @param array $configs Email configs.
	 * @return array
	 */
	public static function add_email_config( $configs ) {
		if ( ! self::is_available() ) {
			return $configs;
		}
		$statements_off = ! My_Account_Invoices::offers_statements();
		$paused_notice  = $statements_off
			/* translators: "Audience > Configuration > My Account" is the wp-admin menu path to the My Account settings. */
			? ' ' . __( 'It isn’t sent while Donation Statements is off in Audience > Configuration > My Account.', 'newspack-plugin' )
			: '';
		$paused_trigger = $statements_off ? ' ' . __( 'Not sent while Donation Statements is off.', 'newspack-plugin' ) : '';
		$configs[ self::EMAIL_TYPE ] = [
			'name'                   => self::EMAIL_TYPE,
			'category'               => 'reader-revenue',
			'chip'                   => 'reader-revenue',
			'recipient'              => 'reader',
			'recommended'            => true,
			'label'                  => __( 'Yearly donation statement', 'newspack-plugin' ),
			'description'            => __( "Email sent each January with a link to the reader's donation statement for the year before.", 'newspack-plugin' ),
			'trigger_description'    => __( 'Sent each January to readers who donated the year before.', 'newspack-plugin' ) . $paused_trigger,
			'template'               => dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-revenue-emails/donation-statement.php',
			'editor_notice'          => __( 'This email is sent each January to every reader who donated the year before, with a link to their statement.', 'newspack-plugin' ) . $paused_notice,
			'from_email'             => Reader_Revenue_Emails::get_from_email(),
			'available_placeholders' => Reader_Lifecycle_Emails::with_common_placeholders(
				[
					[
						'label'    => __( 'the year the statement covers', 'newspack-plugin' ),
						'template' => '*STATEMENT_YEAR*',
					],
					[
						'label'    => __( 'the total the reader donated that year', 'newspack-plugin' ),
						'template' => '*DONATION_TOTAL*',
					],
					[
						'label'    => __( "link to the reader's statement", 'newspack-plugin' ),
						'template' => '*STATEMENT_URL*',
					],
				]
			),
		];
		return $configs;
	}

	/**
	 * When the next yearly run happens: January 15 at 9am in the site's timezone.
	 *
	 * @param int $now Unix timestamp to count from.
	 * @return int Unix timestamp.
	 */
	public static function get_next_run_time( int $now ): int {
		$timezone = wp_timezone();
		$year     = (int) wp_date( 'Y', $now, $timezone );
		$run_time = ( new \DateTimeImmutable( $year . '-01-15 09:00:00', $timezone ) )->getTimestamp();
		if ( $run_time <= $now ) {
			$run_time = ( new \DateTimeImmutable( ( $year + 1 ) . '-01-15 09:00:00', $timezone ) )->getTimestamp();
		}
		return $run_time;
	}

	/**
	 * Schedule the next yearly run, unless one is already scheduled. The option, loaded
	 * with the other autoloaded options, saves an Action Scheduler lookup on every
	 * request.
	 *
	 * @return int The scheduled run time, or 0 when nothing is scheduled.
	 */
	public static function maybe_schedule(): int {
		if ( ! self::is_available() || ! function_exists( 'as_schedule_single_action' ) ) {
			return 0;
		}
		$scheduled = (int) get_option( self::SCHEDULED_OPTION, 0 );
		if ( $scheduled > time() ) {
			return $scheduled;
		}
		$next = as_next_scheduled_action( self::RUN_HOOK, [], self::ACTION_GROUP );
		if ( true === $next ) {
			return 0;
		}
		if ( ! is_int( $next ) ) {
			$next = self::get_next_run_time( time() );
			if ( ! as_schedule_single_action( $next, self::RUN_HOOK, [], self::ACTION_GROUP, true ) ) {
				return 0;
			}
		}
		update_option( self::SCHEDULED_OPTION, $next, true );
		return $next;
	}

	/**
	 * Start sending last year's statements.
	 *
	 * @param int $year Optional. Year to send statements for. Defaults to last year.
	 * @return bool Whether the first batch was queued.
	 */
	public static function run( $year = 0 ): bool {
		delete_option( self::SCHEDULED_OPTION );
		$year = (int) $year ? (int) $year : (int) wp_date( 'Y' ) - 1;
		if ( ! self::is_offered() || ! Emails::can_send_email( self::EMAIL_TYPE ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			return false;
		}
		as_enqueue_async_action( self::BATCH_HOOK, [ $year, 0, self::BY_DATE_PAID ], self::ACTION_GROUP, true );
		return true;
	}

	/**
	 * How many orders a batch reads.
	 *
	 * @return int
	 */
	public static function get_batch_size(): int {
		/**
		 * Filters how many orders each batch of yearly donation statements reads.
		 *
		 * @param int $size Orders per batch. Default 100.
		 */
		return max( 1, (int) apply_filters( 'newspack_donation_statement_email_batch_size', 100 ) );
	}

	/**
	 * How long to wait between batches, so a large run sends its emails over time
	 * rather than all at once.
	 *
	 * @return int Seconds.
	 */
	public static function get_batch_delay(): int {
		/**
		 * Filters how many seconds pass between batches of yearly donation statements.
		 *
		 * @param int $delay Seconds between batches. Default 60.
		 */
		return max( 0, (int) apply_filters( 'newspack_donation_statement_email_batch_delay', MINUTE_IN_SECONDS ) );
	}

	/**
	 * Queue the next batch of the year's paid orders, then send statements to the
	 * readers behind this one. The next batch is queued first so a reader whose email
	 * fails, or a batch that dies part way, doesn't stop the run; the marker on each
	 * reader keeps a rerun from sending twice.
	 *
	 * @param int    $year     Year the statements cover.
	 * @param int    $after_id The last order ID the previous batch read, or 0.
	 * @param string $by       Which pass: orders paid that year, or orders placed
	 *                         that year with no payment date.
	 * @return int How many emails were sent.
	 */
	public static function process_batch( $year, $after_id = 0, $by = self::BY_DATE_PAID ): int {
		$year     = (int) $year;
		$after_id = max( 0, (int) $after_id );
		$by       = self::BY_DATE_CREATED === $by ? self::BY_DATE_CREATED : self::BY_DATE_PAID;
		if ( ! $year || ! self::is_offered() || ! Emails::can_send_email( self::EMAIL_TYPE, false ) ) {
			return 0;
		}

		$size   = self::get_batch_size();
		$orders = self::get_batch_orders( $year, $after_id, $by, $size );
		if ( count( $orders ) >= $size ) {
			self::queue_batch( $year, max( array_map( fn( $order ) => (int) $order->get_id(), $orders ) ), $by );
		} elseif ( self::BY_DATE_PAID === $by ) {
			self::queue_batch( $year, 0, self::BY_DATE_CREATED );
		}

		$sent    = 0;
		$readers = [];
		foreach ( $orders as $order ) {
			if ( self::BY_DATE_CREATED === $by && $order->get_date_paid() ) {
				continue;
			}
			$user_id = (int) $order->get_customer_id();
			if ( ! $user_id || isset( $readers[ $user_id ] ) ) {
				continue;
			}
			$readers[ $user_id ] = true;
			try {
				$sent += (int) self::send_to_reader( $user_id, $year );
			} catch ( \Throwable $e ) {
				Logger::log(
					sprintf( 'Could not send the %1$d donation statement email to user %2$d: %3$s', $year, $user_id, $e->getMessage() ),
					'NEWSPACK-DONATION-STATEMENT',
					'error'
				);
			} finally {
				My_Account_Invoices::reset_request_cache();
			}
		}
		return $sent;
	}

	/**
	 * Queue a batch, a short delay after this one.
	 *
	 * @param int    $year     Year the statements cover.
	 * @param int    $after_id The last order ID the previous batch read, or 0.
	 * @param string $by       Which pass.
	 */
	private static function queue_batch( int $year, int $after_id, string $by ): void {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + self::get_batch_delay(), self::BATCH_HOOK, [ $year, $after_id, $by ], self::ACTION_GROUP );
		}
	}

	/**
	 * One batch of the year's paid orders, by ID, after a given order.
	 *
	 * @param int    $year     Year the statements cover.
	 * @param int    $after_id Only orders with a higher ID.
	 * @param string $by       Date the year is matched against: date_paid or date_created.
	 * @param int    $size     Most orders to return.
	 * @return \WC_Order[]
	 */
	private static function get_batch_orders( int $year, int $after_id, string $by, int $size ): array {
		$timezone = wp_timezone();
		$start    = ( new \DateTimeImmutable( $year . '-01-01 00:00:00', $timezone ) )->getTimestamp();
		$end      = ( new \DateTimeImmutable( ( $year + 1 ) . '-01-01 00:00:00', $timezone ) )->getTimestamp() - 1;

		$after_filter = function ( $where, $query ) {
			global $wpdb;
			$after = $query instanceof \WP_Query ? (int) $query->get( self::AFTER_QUERY_VAR ) : 0;
			if ( $after ) {
				$where .= $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", $after );
			}
			return $where;
		};
		$field_query = [];
		if ( class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$field_query['field_query'] = [
				[
					'field'   => 'id',
					'value'   => $after_id,
					'compare' => '>',
				],
			];
		}
		add_filter( 'posts_where', $after_filter, 10, 2 );
		try {
			$orders = (array) wc_get_orders(
				[
					'type'                => 'shop_order',
					'status'              => array_map(
						function ( $status ) {
							return 'wc-' . $status;
						},
						My_Account_Invoices::get_paid_statuses()
					),
					$by                   => $start . '...' . $end,
					'orderby'             => 'ID',
					'order'               => 'ASC',
					'limit'               => $size,
					self::AFTER_QUERY_VAR => $after_id,
				] + $field_query
			);
		} finally {
			remove_filter( 'posts_where', $after_filter, 10 );
		}
		return array_values(
			array_filter(
				$orders,
				function ( $order ) {
					return $order instanceof \WC_Order;
				}
			)
		);
	}

	/**
	 * The URL of a reader's statement for a year.
	 *
	 * @param int $year Year.
	 * @return string
	 */
	public static function get_statement_url( int $year ): string {
		return My_Account_Invoices::get_statement_url( (string) $year );
	}

	/**
	 * Send a reader their statement email for a year, once.
	 *
	 * @param int $user_id Reader.
	 * @param int $year    Year the statement covers.
	 * @return bool Whether the email was sent.
	 */
	public static function send_to_reader( int $user_id, int $year ): bool {
		if ( ! self::is_offered() ) {
			return false;
		}
		$previous = (int) get_user_meta( $user_id, self::SENT_META, true );
		if ( $previous >= $year ) {
			return false;
		}
		$user = get_userdata( $user_id );
		if ( ! $user || ! $user->user_email ) {
			return false;
		}
		$orders = My_Account_Invoices::get_statement_orders( $user_id, $year );
		if ( empty( $orders ) ) {
			return false;
		}

		update_user_meta( $user_id, self::SENT_META, $year );

		$sent = false;
		try {
			$sent = self::send_statement( $user->user_email, $orders, $year );
		} finally {
			if ( ! $sent ) {
				if ( $previous ) {
					update_user_meta( $user_id, self::SENT_META, $previous );
				} else {
					delete_user_meta( $user_id, self::SENT_META );
				}
			}
		}
		return $sent;
	}

	/**
	 * Send a statement email.
	 *
	 * @param string      $email  Recipient.
	 * @param \WC_Order[] $orders The orders the statement lists.
	 * @param int         $year   Year the statement covers.
	 * @return bool Whether the email was sent.
	 */
	private static function send_statement( string $email, array $orders, int $year ): bool {
		return Reader_Lifecycle_Emails::send(
			self::EMAIL_TYPE,
			$email,
			function () use ( $orders, $year ) {
				return [
					[
						'template' => '*STATEMENT_YEAR*',
						'value'    => (string) $year,
					],
					[
						'template' => '*DONATION_TOTAL*',
						'value'    => wp_sprintf_l( '%l', My_Account_Invoices::format_totals( My_Account_Invoices::get_totals( $orders ) ) ),
					],
					[
						'template' => '*STATEMENT_URL*',
						'value'    => esc_url( self::get_statement_url( $year ) ),
					],
				];
			}
		);
	}
}
Donation_Statement_Email::init();
