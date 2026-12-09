<?php
/**
 * Tests the "Ending soon reminder" email.
 *
 * @package Newspack\Tests
 */

use Newspack\Access_Ending_Email;

require_once __DIR__ . '/../../mocks/newsletters-mocks.php';
require_once __DIR__ . '/../../mocks/wc-mocks.php';

/**
 * Tests scheduling, unscheduling and sending the reminder, and the expiration reminder it replaces.
 *
 * @group access-ending-email
 */
class Newspack_Test_Access_Ending_Email extends WP_UnitTestCase {
	use Lifecycle_Email_Test_Helpers;

	/**
	 * Publish the email.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $orders_database, $products_database;
		$subscriptions_database = [];
		$orders_database        = [];
		$products_database      = [];
		reset_phpmailer_instance();
		as_unschedule_all_actions( Access_Ending_Email::ACTION_HOOK );
		as_unschedule_all_actions( Access_Ending_Email::BACKFILL_HOOK );
		delete_option( Access_Ending_Email::BACKFILL_OPTION );
		$this->register_email_config( [ Access_Ending_Email::class, 'add_email_config' ] );
		$this->create_email_post( Access_Ending_Email::EMAIL_TYPE, '*ENDING_TITLE*', '<p>*ENDING_MESSAGE*|*BUTTON_TEXT*|*SUBSCRIPTION_URL*</p><p>*FOOTER_NOTE*</p>' );
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		$this->tear_down_lifecycle_emails();
		as_unschedule_all_actions( Access_Ending_Email::ACTION_HOOK );
		as_unschedule_all_actions( Access_Ending_Email::BACKFILL_HOOK );
		remove_all_filters( 'newspack_access_ending_email_days' );
		parent::tear_down();
	}

	/**
	 * A canceled subscription that runs until a given time.
	 *
	 * @param int  $end      End time.
	 * @param bool $donation Whether it's a recurring donation.
	 * @return WC_Subscription
	 */
	private function create_canceled( int $end, bool $donation = false ): WC_Subscription {
		return $this->create_subscription(
			[
				'status' => 'pending-cancel',
				'times'  => [ 'end' => $end ],
			],
			$donation
		);
	}

	/**
	 * When the reminder for a subscription is scheduled, or false.
	 *
	 * @param WC_Subscription $subscription Subscription.
	 * @return int|false
	 */
	private function scheduled_time( WC_Subscription $subscription ) {
		$time = as_next_scheduled_action( Access_Ending_Email::ACTION_HOOK, [ $subscription->get_id() ], Access_Ending_Email::ACTION_GROUP );
		return is_int( $time ) ? $time : false;
	}

	/**
	 * Canceling schedules the reminder seven days before the end date.
	 */
	public function test_cancellation_schedules_a_week_before_the_end() {
		$end          = time() + 30 * DAY_IN_SECONDS;
		$subscription = $this->create_canceled( $end );
		Access_Ending_Email::handle_status_updated( $subscription, 'pending-cancel', 'active' );
		$this->assertSame( $end - 7 * DAY_IN_SECONDS, $this->scheduled_time( $subscription ) );
	}

	/**
	 * The lead time is filterable.
	 */
	public function test_lead_time_is_filterable() {
		add_filter(
			'newspack_access_ending_email_days',
			function () {
				return 3;
			}
		);
		$end          = time() + 30 * DAY_IN_SECONDS;
		$subscription = $this->create_canceled( $end );
		Access_Ending_Email::handle_status_updated( $subscription, 'pending-cancel', 'active' );
		$this->assertSame( $end - 3 * DAY_IN_SECONDS, $this->scheduled_time( $subscription ) );
	}

	/**
	 * A subscription that ends sooner than the lead time gets no reminder.
	 */
	public function test_no_reminder_when_the_end_is_too_close() {
		$subscription = $this->create_canceled( time() + 2 * DAY_IN_SECONDS );
		Access_Ending_Email::handle_status_updated( $subscription, 'pending-cancel', 'active' );
		$this->assertFalse( $this->scheduled_time( $subscription ) );
	}

	/**
	 * Keeping the subscription drops the reminder.
	 */
	public function test_reactivation_unschedules() {
		$subscription = $this->create_canceled( time() + 30 * DAY_IN_SECONDS );
		Access_Ending_Email::handle_status_updated( $subscription, 'pending-cancel', 'active' );
		$subscription->data['status'] = 'active';
		Access_Ending_Email::handle_status_updated( $subscription, 'active', 'pending-cancel' );
		$this->assertFalse( $this->scheduled_time( $subscription ) );
	}

	/**
	 * Moving the end date moves the reminder.
	 */
	public function test_end_date_change_reschedules() {
		$subscription = $this->create_canceled( time() + 30 * DAY_IN_SECONDS );
		Access_Ending_Email::handle_status_updated( $subscription, 'pending-cancel', 'active' );
		$new_end                             = time() + 60 * DAY_IN_SECONDS;
		$subscription->data['times']['end'] = $new_end;
		Access_Ending_Email::handle_date_updated( $subscription, 'end' );
		$this->assertSame( $new_end - 7 * DAY_IN_SECONDS, $this->scheduled_time( $subscription ) );

		Access_Ending_Email::handle_date_updated( $subscription, 'next_payment' );
		$this->assertSame( $new_end - 7 * DAY_IN_SECONDS, $this->scheduled_time( $subscription ), 'Other dates leave it alone.' );
	}

	/**
	 * The reminder goes out once, worded for a subscription.
	 */
	public function test_sends_once_for_a_subscription() {
		$end          = time() + 7 * DAY_IN_SECONDS;
		$subscription = $this->create_canceled( $end );
		$this->assertTrue( Access_Ending_Email::send( $subscription->get_id() ) );
		$sent = $this->last_sent();
		$this->assertSame( 'Your subscription ends on ' . wp_date( get_option( 'date_format' ), $end ), $sent->subject );
		$this->assertStringContainsString( 'You canceled your subscription to ' . get_bloginfo( 'name' ) . ". You'll keep your access until then.|Keep subscription|", $sent->body );
		$this->assertStringContainsString( 'You received this email about your subscription to <a href=', $sent->body );
		$this->assertStringContainsString( esc_url( $subscription->get_view_order_url() ), $sent->body );

		$this->assertFalse( Access_Ending_Email::send( $subscription->get_id() ) );
		$this->assertSame( 1, $this->sent_count() );
	}

	/**
	 * A recurring donation gets donation wording.
	 */
	public function test_donation_wording() {
		$subscription = $this->create_canceled( time() + 7 * DAY_IN_SECONDS, true );
		Access_Ending_Email::send( $subscription->get_id() );
		$this->assertStringStartsWith( 'Your donation ends on', $this->last_sent()->subject );
		$this->assertStringContainsString( 'You canceled your donation to ' . get_bloginfo( 'name' ) . ". We won't take any more payments.|Keep donation|", $this->last_sent()->body );
		$this->assertStringContainsString( 'You received this email about your donation to <a href=', $this->last_sent()->body );
	}

	/**
	 * A subscription kept before the reminder fires gets nothing.
	 */
	public function test_kept_subscription_is_skipped() {
		$subscription = $this->create_canceled( time() + 7 * DAY_IN_SECONDS );
		$subscription->data['status'] = 'active';
		$this->assertFalse( Access_Ending_Email::send( $subscription->get_id() ) );
		$this->assertSame( 0, $this->sent_count() );
	}

	/**
	 * Canceling again after keeping a subscription gets a new reminder.
	 */
	public function test_cancel_again_gets_a_new_reminder() {
		$subscription = $this->create_canceled( time() + 7 * DAY_IN_SECONDS );
		Access_Ending_Email::send( $subscription->get_id() );
		$subscription->data['status'] = 'active';
		Access_Ending_Email::handle_status_updated( $subscription, 'active', 'pending-cancel' );
		$subscription->data['status'] = 'pending-cancel';
		$this->assertTrue( Access_Ending_Email::send( $subscription->get_id() ) );
		$this->assertSame( 2, $this->sent_count() );
	}

	/**
	 * The WooCommerce Subscriptions expiration reminder is held back for a canceled
	 * subscription whose reminder is scheduled, never for one that isn't canceled.
	 */
	public function test_expiration_reminder_is_replaced_for_canceled_subscriptions() {
		$canceled = $this->create_canceled( time() + 30 * DAY_IN_SECONDS );
		Access_Ending_Email::handle_status_updated( $canceled, 'pending-cancel', 'active' );
		$active = $this->create_subscription();
		$this->assertFalse( Access_Ending_Email::maybe_disable_expiry_notification( true, $canceled ) );
		$this->assertTrue( Access_Ending_Email::maybe_disable_expiry_notification( true, $active ), 'A fixed-term subscription keeps its reminder.' );

		foreach ( $this->lifecycle_email_posts as $post_id ) {
			wp_update_post(
				[
					'ID'          => $post_id,
					'post_status' => 'draft',
				]
			);
		}
		$this->assertTrue( Access_Ending_Email::maybe_disable_expiry_notification( true, $canceled ), 'With this email off, the reminder is kept.' );
	}

	/**
	 * A canceled subscription with nothing scheduled here keeps its expiration reminder.
	 */
	public function test_expiration_reminder_goes_out_when_nothing_is_scheduled() {
		$canceled = $this->create_canceled( time() + 2 * DAY_IN_SECONDS );
		Access_Ending_Email::handle_status_updated( $canceled, 'pending-cancel', 'active' );
		$this->assertFalse( Access_Ending_Email::is_scheduled( $canceled ) );
		$this->assertTrue( Access_Ending_Email::maybe_disable_expiry_notification( true, $canceled ) );
	}

	/**
	 * Once this email went out for the end date, the expiration reminder is held
	 * back; after the end date moves, it goes out again.
	 */
	public function test_expiration_reminder_is_held_back_after_this_email_went_out() {
		$end      = time() + 7 * DAY_IN_SECONDS;
		$canceled = $this->create_canceled( $end );
		Access_Ending_Email::send( $canceled->get_id() );
		$this->assertFalse( Access_Ending_Email::is_scheduled( $canceled ) );
		$this->assertFalse( Access_Ending_Email::maybe_disable_expiry_notification( true, $canceled ) );

		$canceled->data['times']['end'] = $end + DAY_IN_SECONDS;
		$this->assertTrue( Access_Ending_Email::maybe_disable_expiry_notification( true, $canceled ) );
	}

	/**
	 * The one-time pass schedules the reminder for subscriptions canceled before this
	 * email existed, and is queued once.
	 */
	public function test_backfill_schedules_existing_cancellations() {
		$end      = time() + 30 * DAY_IN_SECONDS;
		$canceled = $this->create_canceled( $end );
		$active   = $this->create_subscription();
		$this->assertFalse( Access_Ending_Email::is_scheduled( $canceled ) );

		$this->assertTrue( Access_Ending_Email::maybe_schedule_backfill() );
		$this->assertTrue( as_has_scheduled_action( Access_Ending_Email::BACKFILL_HOOK, [ 0 ], Access_Ending_Email::ACTION_GROUP ) );
		$this->assertFalse( Access_Ending_Email::maybe_schedule_backfill(), 'Queued once.' );

		$this->assertSame( 1, Access_Ending_Email::backfill( 0 ) );
		$this->assertSame( $end - 7 * DAY_IN_SECONDS, $this->scheduled_time( $canceled ) );
		$this->assertFalse( $this->scheduled_time( $active ) );
		$this->assertFalse( as_has_scheduled_action( Access_Ending_Email::BACKFILL_HOOK, [ Access_Ending_Email::BACKFILL_BATCH ], Access_Ending_Email::ACTION_GROUP ), 'A short batch ends the pass.' );
	}

	/**
	 * The scheduled actions have names in the Action Scheduler list.
	 */
	public function test_hook_labels() {
		$labels = Access_Ending_Email::register_hook_labels( [] );
		$this->assertNotEmpty( $labels[ Access_Ending_Email::ACTION_HOOK ] ?? '' );
		$this->assertNotEmpty( $labels[ Access_Ending_Email::BACKFILL_HOOK ] ?? '' );
	}
}
