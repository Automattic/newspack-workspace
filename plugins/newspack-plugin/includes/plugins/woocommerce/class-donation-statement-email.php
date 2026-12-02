<?php
/**
 * Sends last year's donors a link to their printable donation statement each January.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Each January, walks the previous year's paid orders in batches with Action
 * Scheduler and sends each donor one email linking to that year's statement in My
 * Account. A marker on the reader records the last year they were sent, so a rerun
 * or an overlapping batch never sends a second copy. Readers whose paid orders that
 * year hold no donation are skipped.
 */
final class Donation_Statement_Email {
	const EMAIL_TYPE       = 'reader-revenue-donation-statement';
	const RUN_HOOK         = 'newspack_donation_statement_email_run';
	const BATCH_HOOK       = 'newspack_donation_statement_email_batch';
	const ACTION_GROUP     = 'newspack';
	const SENT_META        = 'np_donation_statement_email_year';
	const SCHEDULED_OPTION = 'newspack_donation_statement_email_next_run';

	/**
	 * Hook the email and its schedule.
	 */
	public static function init(): void {
		add_filter( 'newspack_email_configs', [ __CLASS__, 'add_email_config' ], 11 );
		add_action( 'action_scheduler_init', [ __CLASS__, 'maybe_schedule' ] );
		add_action( self::RUN_HOOK, [ __CLASS__, 'run' ] );
		add_action( self::BATCH_HOOK, [ __CLASS__, 'process_batch' ], 10, 2 );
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
	 * Register the email.
	 *
	 * @param array $configs Email configs.
	 * @return array
	 */
	public static function add_email_config( $configs ) {
		if ( ! self::is_available() ) {
			return $configs;
		}
		$configs[ self::EMAIL_TYPE ] = [
			'name'                   => self::EMAIL_TYPE,
			'category'               => 'reader-revenue',
			'chip'                   => 'reader-revenue',
			'recipient'              => 'reader',
			'recommended'            => true,
			'label'                  => __( 'Yearly donation statement', 'newspack-plugin' ),
			'description'            => __( "Email sent each January with a link to the reader's donation statement for the year before.", 'newspack-plugin' ),
			'trigger_description'    => __( 'Sent each January to readers who donated the year before.', 'newspack-plugin' ),
			'template'               => dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-revenue-emails/donation-statement.php',
			'editor_notice'          => __( 'This email is sent each January to every reader who donated the year before, with a link to their statement.', 'newspack-plugin' ),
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
	 * Schedule the next yearly run, unless one is already scheduled. The option saves
	 * an Action Scheduler lookup on every request.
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
		if ( ! is_int( $next ) ) {
			$next = self::get_next_run_time( time() );
			as_schedule_single_action( $next, self::RUN_HOOK, [], self::ACTION_GROUP );
		}
		update_option( self::SCHEDULED_OPTION, $next, false );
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
		if ( ! self::is_available() || ! Emails::can_send_email( self::EMAIL_TYPE ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			return false;
		}
		as_enqueue_async_action( self::BATCH_HOOK, [ $year, 1 ], self::ACTION_GROUP );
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
	 * Queue the next page of the year's paid orders, then send statements to the
	 * readers behind this one. The next page is queued first so a reader whose email
	 * fails, or a batch that dies part way, doesn't stop the run; the marker on each
	 * reader keeps a rerun from sending twice.
	 *
	 * @param int $year Year the statements cover.
	 * @param int $page Page of orders, from 1.
	 * @return int How many emails were sent.
	 */
	public static function process_batch( $year, $page = 1 ): int {
		$year = (int) $year;
		$page = max( 1, (int) $page );
		if ( ! $year || ! self::is_available() || ! Emails::can_send_email( self::EMAIL_TYPE, false ) ) {
			return 0;
		}

		$timezone = wp_timezone();
		$start    = ( new \DateTimeImmutable( $year . '-01-01 00:00:00', $timezone ) )->getTimestamp() - MONTH_IN_SECONDS;
		$end      = ( new \DateTimeImmutable( ( $year + 1 ) . '-01-01 00:00:00', $timezone ) )->getTimestamp() - 1;
		$size     = self::get_batch_size();
		$orders   = (array) wc_get_orders(
			[
				'type'         => 'shop_order',
				'status'       => array_map(
					function ( $status ) {
						return 'wc-' . $status;
					},
					My_Account_Invoices::get_paid_statuses()
				),
				'date_created' => $start . '...' . $end,
				'orderby'      => 'ID',
				'order'        => 'ASC',
				'limit'        => $size,
				'page'         => $page,
			]
		);

		if ( count( $orders ) >= $size && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::BATCH_HOOK, [ $year, $page + 1 ], self::ACTION_GROUP );
		}

		$sent    = 0;
		$readers = [];
		foreach ( $orders as $order ) {
			$user_id = $order instanceof \WC_Order ? (int) $order->get_customer_id() : 0;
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
	 * The URL of a reader's statement for a year.
	 *
	 * @param int $year Year.
	 * @return string
	 */
	public static function get_statement_url( int $year ): string {
		return add_query_arg(
			My_Account_Invoices::PERIOD_PARAM,
			$year,
			wc_get_endpoint_url( My_Account_Invoices::STATEMENT_ENDPOINT, '', wc_get_page_permalink( 'myaccount' ) )
		);
	}

	/**
	 * Send a reader their statement email for a year, once.
	 *
	 * @param int $user_id Reader.
	 * @param int $year    Year the statement covers.
	 * @return bool Whether the email was sent.
	 */
	public static function send_to_reader( int $user_id, int $year ): bool {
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
