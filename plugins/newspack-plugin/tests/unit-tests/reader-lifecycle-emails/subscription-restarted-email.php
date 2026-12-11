<?php
/**
 * Tests the "Cancellation undone" email.
 *
 * @package Newspack\Tests
 */

use Newspack\Subscription_Restarted_Email;
use Newspack\WooCommerce_Connection;

require_once __DIR__ . '/../../mocks/newsletters-mocks.php';
require_once __DIR__ . '/../../mocks/wc-mocks.php';

/**
 * Tests that only a reader keeping a canceled subscription sends the email.
 *
 * @group subscription-restarted-email
 */
class Newspack_Test_Subscription_Restarted_Email extends WP_UnitTestCase {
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
		Subscription_Restarted_Email::reset();
		$this->register_email_config( [ Subscription_Restarted_Email::class, 'add_email_config' ] );
		$this->create_email_post( Subscription_Restarted_Email::EMAIL_TYPE, '*RESTARTED_TITLE*', '<p>*RESTARTED_MESSAGE*|*BUTTON_TEXT*|*SUBSCRIPTION_URL*</p><p>*FOOTER_NOTE*</p>' );
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		$this->tear_down_lifecycle_emails();
		Subscription_Restarted_Email::reset();
		parent::tear_down();
	}

	/**
	 * A subscription the reader just kept, as WooCommerce Subscriptions leaves it.
	 *
	 * @param bool $donation Whether it's a recurring donation.
	 * @return WC_Subscription
	 */
	private function create_kept( bool $donation = false ): WC_Subscription {
		return $this->create_subscription(
			[
				'status' => 'active',
				'times'  => [ 'next_payment' => time() + 20 * DAY_IN_SECONDS ],
				'meta'   => [ WooCommerce_Connection::CANCELLATION_EMAIL_SENT_META => 'true' ],
			],
			$donation
		);
	}

	/**
	 * Keeping a canceled subscription sends one email and lets a later cancellation send its own.
	 */
	public function test_keeping_a_canceled_subscription_sends() {
		$subscription = $this->create_kept();
		Subscription_Restarted_Email::remember_restart( $subscription );
		$this->assertTrue( Subscription_Restarted_Email::handle_customer_reactivation( $subscription ) );

		$sent = $this->last_sent();
		$this->assertSame( 'Your subscription will continue', $sent->subject );
		$this->assertStringContainsString( 'Your subscription to ' . get_bloginfo( 'name' ) . ' is no longer set to end. Your next payment is on ' . wp_date( get_option( 'date_format' ), time() + 20 * DAY_IN_SECONDS ) . '.|View subscription|', $sent->body );
		$this->assertStringContainsString( 'You received this email about your subscription to <a href=', $sent->body );
		$this->assertEmpty( $subscription->get_meta( WooCommerce_Connection::CANCELLATION_EMAIL_SENT_META ) );

		$this->assertFalse( Subscription_Restarted_Email::handle_customer_reactivation( $subscription ), 'One email per restart.' );
		$this->assertSame( 1, $this->sent_count() );
	}

	/**
	 * An admin reactivating a canceled subscription sends the reader nothing, and a
	 * later cancellation still gets its own cancellation email.
	 */
	public function test_admin_reactivation_clears_the_cancellation_marker() {
		$subscription = $this->create_kept();
		Subscription_Restarted_Email::remember_restart( $subscription );
		$this->assertEmpty( $subscription->get_meta( WooCommerce_Connection::CANCELLATION_EMAIL_SENT_META ) );
		$this->assertSame( 0, $this->sent_count() );
	}

	/**
	 * A recurring donation gets donation wording.
	 */
	public function test_donation_wording() {
		$subscription = $this->create_kept( true );
		Subscription_Restarted_Email::remember_restart( $subscription );
		Subscription_Restarted_Email::handle_customer_reactivation( $subscription );
		$this->assertSame( 'Your donation will continue', $this->last_sent()->subject );
		$this->assertStringContainsString( 'Your donation to ' . get_bloginfo( 'name' ) . ' is no longer set to end.', $this->last_sent()->body );
		$this->assertStringContainsString( '|View donation|', $this->last_sent()->body );
	}

	/**
	 * A subscription with no next payment, such as one that ends on a fixed date,
	 * leaves the payment sentence out rather than giving another date.
	 */
	public function test_no_next_payment_leaves_the_payment_sentence_out() {
		$subscription = $this->create_subscription(
			[
				'status' => 'active',
				'times'  => [ 'end' => time() + 20 * DAY_IN_SECONDS ],
			]
		);
		Subscription_Restarted_Email::remember_restart( $subscription );
		$this->assertTrue( Subscription_Restarted_Email::handle_customer_reactivation( $subscription ) );
		$body = $this->last_sent()->body;
		$this->assertStringContainsString( 'Your subscription to ' . get_bloginfo( 'name' ) . ' is no longer set to end.|', $body );
		$this->assertStringNotContainsString( 'next payment', $body );
		$this->assertStringNotContainsString( wp_date( get_option( 'date_format' ), time() + 20 * DAY_IN_SECONDS ), $body );
	}

	/**
	 * A reader reactivating from on hold, not from a cancellation, gets nothing.
	 */
	public function test_reactivation_from_on_hold_is_skipped() {
		$subscription = $this->create_kept();
		$this->assertFalse( Subscription_Restarted_Email::handle_customer_reactivation( $subscription ) );
		$this->assertSame( 0, $this->sent_count() );
	}

	/**
	 * A subscription that didn't end up active gets nothing.
	 */
	public function test_not_active_is_skipped() {
		$subscription                 = $this->create_kept();
		$subscription->data['status'] = 'on-hold';
		Subscription_Restarted_Email::remember_restart( $subscription );
		$this->assertFalse( Subscription_Restarted_Email::handle_customer_reactivation( $subscription ) );
		$this->assertSame( 0, $this->sent_count() );
	}
}
