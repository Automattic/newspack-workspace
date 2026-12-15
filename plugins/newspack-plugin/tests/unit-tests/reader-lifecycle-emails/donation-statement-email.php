<?php
/**
 * Tests the "Yearly donation statement" email.
 *
 * @package Newspack\Tests
 */

use Newspack\Donation_Statement_Email;
use Newspack\My_Account_Invoices;

require_once __DIR__ . '/../../mocks/newsletters-mocks.php';
require_once __DIR__ . '/../../mocks/wc-mocks.php';

/**
 * Tests who gets a statement email, the once-a-year marker, batching and the yearly schedule.
 *
 * @group donation-statement-email
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Newspack_Test_Donation_Statement_Email extends WP_UnitTestCase {
	use Lifecycle_Email_Test_Helpers;

	/**
	 * Donation product.
	 *
	 * @var int
	 */
	private $donation_product;

	/**
	 * Product that isn't a donation.
	 *
	 * @var int
	 */
	private $other_product;

	/**
	 * Publish the email and create the products.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $orders_database, $products_database;
		$subscriptions_database = [];
		$orders_database        = [];
		$products_database      = [];
		reset_phpmailer_instance();
		as_unschedule_all_actions( Donation_Statement_Email::BATCH_HOOK );
		as_unschedule_all_actions( Donation_Statement_Email::RUN_HOOK );
		delete_option( Donation_Statement_Email::SCHEDULED_OPTION );
		$this->donation_product = $this->create_product( true );
		$this->other_product    = $this->create_product( false );
		$this->register_email_config( [ Donation_Statement_Email::class, 'add_email_config' ] );
		$this->create_email_post( Donation_Statement_Email::EMAIL_TYPE, 'Your *STATEMENT_YEAR* donation statement', '<p>*DONATION_TOTAL*|*STATEMENT_URL*</p>' );
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		$this->tear_down_lifecycle_emails();
		as_unschedule_all_actions( Donation_Statement_Email::BATCH_HOOK );
		as_unschedule_all_actions( Donation_Statement_Email::RUN_HOOK );
		remove_all_filters( 'newspack_donation_statement_email_batch_size' );
		remove_all_filters( 'newspack_donation_statement_email_batch_delay' );
		remove_all_filters( 'wp_mail' );
		delete_option( My_Account_Invoices::STATEMENTS_OPTION );
		parent::tear_down();
	}

	/**
	 * A reader.
	 *
	 * @param string $email Email address.
	 * @return int User ID.
	 */
	private function create_reader( string $email ): int {
		return self::factory()->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => $email,
			]
		);
	}

	/**
	 * A paid order.
	 *
	 * @param int    $user_id    Reader.
	 * @param int    $product_id Product.
	 * @param float  $total      Total.
	 * @param string $date       Payment date.
	 * @return WC_Order
	 */
	private function create_paid_order( int $user_id, int $product_id, float $total, string $date ): WC_Order {
		return new WC_Order(
			[
				'customer_id'  => $user_id,
				'status'       => 'completed',
				'total'        => $total,
				'currency'     => 'USD',
				'date_paid'    => $date,
				'date_created' => $date,
				'items'        => [ new WC_Order_Item_Product( [ 'product_id' => $product_id ] ) ],
			]
		);
	}

	/**
	 * A donor gets one email with the year's total and a link to that year's statement.
	 */
	public function test_donor_gets_one_statement_email() {
		$reader = $this->create_reader( 'donor@example.test' );
		$this->create_paid_order( $reader, $this->donation_product, 100, '2025-03-01 12:00:00' );
		$this->create_paid_order( $reader, $this->donation_product, 25, '2025-11-01 12:00:00' );
		$this->create_paid_order( $reader, $this->donation_product, 50, '2024-06-01 12:00:00' );

		$this->assertTrue( Donation_Statement_Email::send_to_reader( $reader, 2025 ) );
		$sent = $this->last_sent();
		$this->assertSame( 'donor@example.test', $sent->to[0][0] );
		$this->assertSame( 'Your 2025 donation statement', $sent->subject );
		$this->assertStringContainsString( '125.00', $sent->body );
		$this->assertStringContainsString( esc_url( Donation_Statement_Email::get_statement_url( 2025 ) ), $sent->body );
		$this->assertStringContainsString( My_Account_Invoices::PERIOD_PARAM . '=2025', Donation_Statement_Email::get_statement_url( 2025 ) );
		$this->assertSame( 2025, (int) get_user_meta( $reader, Donation_Statement_Email::SENT_META, true ) );

		$this->assertFalse( Donation_Statement_Email::send_to_reader( $reader, 2025 ), 'Once per reader per year.' );
		$this->assertSame( 1, $this->sent_count() );
	}

	/**
	 * Last year's marker doesn't stop this year's email.
	 */
	public function test_previous_years_marker_allows_this_year() {
		$reader = $this->create_reader( 'returning@example.test' );
		update_user_meta( $reader, Donation_Statement_Email::SENT_META, 2024 );
		$this->create_paid_order( $reader, $this->donation_product, 10, '2025-03-01 12:00:00' );
		$this->assertTrue( Donation_Statement_Email::send_to_reader( $reader, 2025 ) );
	}

	/**
	 * Readers with no donations that year get nothing.
	 */
	public function test_readers_without_donations_that_year_are_skipped() {
		$buyer = $this->create_reader( 'buyer@example.test' );
		$this->create_paid_order( $buyer, $this->other_product, 40, '2025-03-01 12:00:00' );
		$lapsed = $this->create_reader( 'lapsed@example.test' );
		$this->create_paid_order( $lapsed, $this->donation_product, 40, '2024-03-01 12:00:00' );

		$this->assertFalse( Donation_Statement_Email::send_to_reader( $buyer, 2025 ) );
		$this->assertFalse( Donation_Statement_Email::send_to_reader( $lapsed, 2025 ) );
		$this->assertSame( 0, $this->sent_count() );
		$this->assertEmpty( get_user_meta( $buyer, Donation_Statement_Email::SENT_META, true ) );
	}

	/**
	 * The batch after a given one, as queued.
	 *
	 * @param int $year Year.
	 * @return array|null Arguments of the queued batch.
	 */
	private function queued_batch( int $year ): ?array {
		$actions = as_get_scheduled_actions(
			[
				'hook'   => Donation_Statement_Email::BATCH_HOOK,
				'status' => 'pending',
			]
		);
		foreach ( $actions as $action ) {
			$args = $action->get_args();
			if ( (int) ( $args[0] ?? 0 ) === $year ) {
				return $args;
			}
		}
		return null;
	}

	/**
	 * Run the batch that's queued, as Action Scheduler would.
	 *
	 * @param int $year Year.
	 * @return int|null Emails sent, or null when nothing was queued.
	 */
	private function run_queued_batch( int $year ): ?int {
		$args = $this->queued_batch( $year );
		if ( null === $args ) {
			return null;
		}
		as_unschedule_all_actions( Donation_Statement_Email::BATCH_HOOK );
		return Donation_Statement_Email::process_batch( ...$args );
	}

	/**
	 * Batches walk the year's orders by ID, send each donor once, then walk the orders
	 * with no payment date, and stop.
	 */
	public function test_batches_send_each_donor_once() {
		add_filter(
			'newspack_donation_statement_email_batch_size',
			function () {
				return 2;
			}
		);
		$first  = $this->create_reader( 'first@example.test' );
		$second = $this->create_reader( 'second@example.test' );
		$buyer  = $this->create_reader( 'buyer@example.test' );
		$this->create_paid_order( $first, $this->donation_product, 10, '2025-02-01 12:00:00' );
		$last_of_first_batch = $this->create_paid_order( $first, $this->donation_product, 10, '2025-03-01 12:00:00' );
		$this->create_paid_order( $second, $this->donation_product, 10, '2025-04-01 12:00:00' );
		$this->create_paid_order( $buyer, $this->other_product, 10, '2025-05-01 12:00:00' );

		$sent = Donation_Statement_Email::process_batch( 2025 );
		$this->assertSame( [ 2025, $last_of_first_batch->get_id(), Donation_Statement_Email::BY_DATE_PAID ], $this->queued_batch( 2025 ), 'The next batch picks up after the last order read.' );

		$batches = 1;
		while ( null !== $this->queued_batch( 2025 ) && $batches < 10 ) {
			$sent += $this->run_queued_batch( 2025 );
			++$batches;
		}
		$this->assertSame( 2, $sent );
		$this->assertSame( 2, $this->sent_count() );
		$this->assertSame( 6, $batches, 'Three batches for each pass: two full ones and an empty one.' );
	}

	/**
	 * Each batch is queued a filterable delay after the one before.
	 */
	public function test_next_batch_is_delayed() {
		$reader = $this->create_reader( 'donor@example.test' );
		$this->create_paid_order( $reader, $this->donation_product, 10, '2025-02-01 12:00:00' );

		$before = time();
		Donation_Statement_Email::process_batch( 2025 );
		$next = as_next_scheduled_action( Donation_Statement_Email::BATCH_HOOK, [ 2025, 0, Donation_Statement_Email::BY_DATE_CREATED ], Donation_Statement_Email::ACTION_GROUP );
		$this->assertGreaterThanOrEqual( $before + MINUTE_IN_SECONDS, $next );
		$this->assertLessThanOrEqual( time() + MINUTE_IN_SECONDS, $next );

		as_unschedule_all_actions( Donation_Statement_Email::BATCH_HOOK );
		add_filter(
			'newspack_donation_statement_email_batch_delay',
			function () {
				return 300;
			}
		);
		$before = time();
		Donation_Statement_Email::process_batch( 2025 );
		$this->assertGreaterThanOrEqual( $before + 300, as_next_scheduled_action( Donation_Statement_Email::BATCH_HOOK, [ 2025, 0, Donation_Statement_Email::BY_DATE_CREATED ], Donation_Statement_Email::ACTION_GROUP ) );
	}

	/**
	 * An order paid in the year counts by its payment date, and an order with no payment
	 * date by the date it was placed, as on the statement.
	 */
	public function test_orders_count_by_payment_date() {
		$paid_late = $this->create_reader( 'late@example.test' );
		$order     = $this->create_paid_order( $paid_late, $this->donation_product, 10, '2025-06-01 12:00:00' );
		$order->data['date_created'] = '2024-11-01 12:00:00';
		$undated = $this->create_reader( 'undated@example.test' );
		$order   = $this->create_paid_order( $undated, $this->donation_product, 10, '2025-06-01 12:00:00' );
		$order->data['date_paid'] = null;
		$next_year = $this->create_reader( 'next@example.test' );
		$order     = $this->create_paid_order( $next_year, $this->donation_product, 10, '2026-01-05 12:00:00' );
		$order->data['date_created'] = '2025-12-30 12:00:00';

		$sent = Donation_Statement_Email::process_batch( 2025 );
		$this->assertSame( [ 2025, 0, Donation_Statement_Email::BY_DATE_CREATED ], $this->queued_batch( 2025 ) );
		$sent += $this->run_queued_batch( 2025 );
		$this->assertNull( $this->queued_batch( 2025 ), 'The run ends after the second pass.' );

		$this->assertSame( 2, $sent );
		$this->assertSame( 2025, (int) get_user_meta( $paid_late, Donation_Statement_Email::SENT_META, true ) );
		$this->assertSame( 2025, (int) get_user_meta( $undated, Donation_Statement_Email::SENT_META, true ) );
		$this->assertEmpty( get_user_meta( $next_year, Donation_Statement_Email::SENT_META, true ) );
	}

	/**
	 * A reader whose email throws doesn't stop the batch or the run: the next batch is
	 * already queued, the other readers get theirs, and the failed reader can get
	 * theirs on a rerun.
	 */
	public function test_a_failing_send_does_not_stop_the_run() {
		add_filter(
			'newspack_donation_statement_email_batch_size',
			function () {
				return 2;
			}
		);
		add_filter(
			'wp_mail',
			function ( $atts ) {
				if ( 'broken@example.test' === $atts['to'] ) {
					throw new RuntimeException( 'Mail server down' );
				}
				return $atts;
			}
		);
		$broken = $this->create_reader( 'broken@example.test' );
		$fine   = $this->create_reader( 'fine@example.test' );
		$this->create_paid_order( $broken, $this->donation_product, 10, '2025-02-01 12:00:00' );
		$last = $this->create_paid_order( $fine, $this->donation_product, 10, '2025-03-01 12:00:00' );

		$this->assertSame( 1, Donation_Statement_Email::process_batch( 2025 ) );
		$this->assertSame( 'fine@example.test', $this->last_sent()->to[0][0] );
		$this->assertEmpty( get_user_meta( $broken, Donation_Statement_Email::SENT_META, true ), 'The failed reader can get theirs on a rerun.' );
		$this->assertSame( [ 2025, $last->get_id(), Donation_Statement_Email::BY_DATE_PAID ], $this->queued_batch( 2025 ) );
	}

	/**
	 * Turning the email off stops a run.
	 */
	public function test_email_off_sends_nothing() {
		foreach ( $this->lifecycle_email_posts as $post_id ) {
			wp_update_post(
				[
					'ID'          => $post_id,
					'post_status' => 'draft',
				]
			);
		}
		$reader = $this->create_reader( 'donor@example.test' );
		$this->create_paid_order( $reader, $this->donation_product, 10, '2025-02-01 12:00:00' );
		$this->assertFalse( Donation_Statement_Email::run( 2025 ) );
		$this->assertSame( 0, Donation_Statement_Email::process_batch( 2025 ) );
		$this->assertSame( 0, $this->sent_count() );
	}

	/**
	 * Turning donation statements off stops the email while the email itself stays on,
	 * mid-run included: a gated batch sends nothing and queues no follow-up, so a stopped
	 * run ends. It does not resume when statements come back on; a later run starts fresh.
	 */
	public function test_statements_off_sends_nothing_and_ends_the_run() {
		$reader = $this->create_reader( 'donor@example.test' );
		$this->create_paid_order( $reader, $this->donation_product, 10, '2025-02-01 12:00:00' );
		My_Account_Invoices::update_settings( [ 'statements' => false ] );

		$this->assertTrue( \Newspack\Emails::can_send_email( Donation_Statement_Email::EMAIL_TYPE ) );
		$this->assertFalse( Donation_Statement_Email::run( 2025 ) );
		$this->assertFalse( as_next_scheduled_action( Donation_Statement_Email::BATCH_HOOK, [ 2025, 0, Donation_Statement_Email::BY_DATE_PAID ], Donation_Statement_Email::ACTION_GROUP ) );
		$this->assertSame( 0, Donation_Statement_Email::process_batch( 2025 ) );
		$this->assertSame(
			[],
			as_get_scheduled_actions(
				[
					'hook'   => Donation_Statement_Email::BATCH_HOOK,
					'group'  => Donation_Statement_Email::ACTION_GROUP,
					'status' => \ActionScheduler_Store::STATUS_PENDING,
				],
				'ids'
			)
		);
		$this->assertFalse( Donation_Statement_Email::send_to_reader( $reader, 2025 ) );
		$this->assertSame( 0, $this->sent_count() );
		$this->assertEmpty( get_user_meta( $reader, Donation_Statement_Email::SENT_META, true ) );

		My_Account_Invoices::update_settings( [ 'statements' => true ] );
		$this->assertSame( 1, Donation_Statement_Email::process_batch( 2025 ) );
		$this->assertSame( 1, $this->sent_count() );
	}

	/**
	 * A run queues the first batch for last year.
	 */
	public function test_run_queues_last_year() {
		$this->assertTrue( Donation_Statement_Email::run() );
		$last_year = (int) wp_date( 'Y' ) - 1;
		$this->assertNotFalse( as_next_scheduled_action( Donation_Statement_Email::BATCH_HOOK, [ $last_year, 0, Donation_Statement_Email::BY_DATE_PAID ], Donation_Statement_Email::ACTION_GROUP ) );
	}

	/**
	 * Starting a run while one is queued doesn't queue a second.
	 */
	public function test_run_is_queued_once() {
		$this->assertTrue( Donation_Statement_Email::run( 2025 ) );
		Donation_Statement_Email::run( 2025 );
		$pending = as_get_scheduled_actions(
			[
				'hook'   => Donation_Statement_Email::BATCH_HOOK,
				'status' => 'pending',
			],
			'ids'
		);
		$this->assertCount( 1, $pending );
	}

	/**
	 * The yearly run lands on January 15 in the site's timezone, and is scheduled once.
	 */
	public function test_yearly_schedule() {
		update_option( 'timezone_string', 'America/New_York' );
		$timezone = wp_timezone();
		$march    = ( new DateTimeImmutable( '2026-03-01 00:00:00', $timezone ) )->getTimestamp();
		$early    = ( new DateTimeImmutable( '2026-01-10 00:00:00', $timezone ) )->getTimestamp();
		$this->assertSame( ( new DateTimeImmutable( '2027-01-15 09:00:00', $timezone ) )->getTimestamp(), Donation_Statement_Email::get_next_run_time( $march ) );
		$this->assertSame( ( new DateTimeImmutable( '2026-01-15 09:00:00', $timezone ) )->getTimestamp(), Donation_Statement_Email::get_next_run_time( $early ) );

		$scheduled = Donation_Statement_Email::maybe_schedule();
		$this->assertSame( Donation_Statement_Email::get_next_run_time( time() ), $scheduled );
		$this->assertSame( $scheduled, as_next_scheduled_action( Donation_Statement_Email::RUN_HOOK, [], Donation_Statement_Email::ACTION_GROUP ) );
		$this->assertArrayHasKey( Donation_Statement_Email::SCHEDULED_OPTION, wp_load_alloptions(), 'Read on every request, so autoloaded.' );
		delete_option( Donation_Statement_Email::SCHEDULED_OPTION );
		$this->assertSame( $scheduled, Donation_Statement_Email::maybe_schedule(), 'An existing run is kept, not doubled.' );
		$pending = as_get_scheduled_actions(
			[
				'hook'   => Donation_Statement_Email::RUN_HOOK,
				'status' => 'pending',
			],
			'ids'
		);
		$this->assertCount( 1, $pending );
	}

	/**
	 * While the yearly run is in progress nothing is recorded as scheduled, so a later request tries again.
	 */
	public function test_schedule_skipped_while_run_in_progress() {
		$id = as_schedule_single_action( time() - 60, Donation_Statement_Email::RUN_HOOK, [], Donation_Statement_Email::ACTION_GROUP );
		ActionScheduler::store()->log_execution( $id );
		$this->assertTrue( as_next_scheduled_action( Donation_Statement_Email::RUN_HOOK, [], Donation_Statement_Email::ACTION_GROUP ) );

		$this->assertSame( 0, Donation_Statement_Email::maybe_schedule() );
		$this->assertFalse( get_option( Donation_Statement_Email::SCHEDULED_OPTION ) );
	}

	/**
	 * A run Action Scheduler refuses to queue is not recorded as scheduled.
	 */
	public function test_schedule_not_recorded_when_queuing_fails() {
		$refuse = function () {
			return 0;
		};
		add_filter( 'pre_as_schedule_single_action', $refuse );
		$result = Donation_Statement_Email::maybe_schedule();
		remove_filter( 'pre_as_schedule_single_action', $refuse );

		$this->assertSame( 0, $result );
		$this->assertFalse( get_option( Donation_Statement_Email::SCHEDULED_OPTION ) );
	}

	/**
	 * The scheduled actions have names in the Action Scheduler list.
	 */
	public function test_hook_labels() {
		$labels = Donation_Statement_Email::register_hook_labels( [] );
		$this->assertNotEmpty( $labels[ Donation_Statement_Email::RUN_HOOK ] ?? '' );
		$this->assertNotEmpty( $labels[ Donation_Statement_Email::BATCH_HOOK ] ?? '' );
	}

	/**
	 * The editor notice and the Emails list say the email is not sent only while donation statements are off.
	 */
	public function test_editor_notice_and_list_say_statements_are_off_only_when_off() {
		$field  = fn( $key ) => Donation_Statement_Email::add_email_config( [] )[ Donation_Statement_Email::EMAIL_TYPE ][ $key ] ?? '';
		$marker = 'Donation Statements is off';

		$this->assertStringNotContainsString( $marker, $field( 'editor_notice' ) );
		$this->assertStringNotContainsString( $marker, $field( 'trigger_description' ) );
		My_Account_Invoices::update_settings( [ 'statements' => false ] );
		$this->assertStringContainsString( $marker, $field( 'editor_notice' ) );
		$this->assertStringContainsString( $marker, $field( 'trigger_description' ) );
	}
}
