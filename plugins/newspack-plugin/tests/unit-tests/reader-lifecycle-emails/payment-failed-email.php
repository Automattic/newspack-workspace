<?php
/**
 * Tests the "Payment failed" email.
 *
 * @package Newspack\Tests
 */

use Newspack\Payment_Failed_Email;

require_once __DIR__ . '/../../mocks/newsletters-mocks.php';
require_once __DIR__ . '/../../mocks/wc-mocks.php';

/**
 * Tests when a failed renewal payment sends the email, and the renewal invoice it replaces.
 *
 * @group payment-failed-email
 */
class Newspack_Test_Payment_Failed_Email extends WP_UnitTestCase {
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
		$this->register_email_config( [ Payment_Failed_Email::class, 'add_email_config' ] );
		$this->create_email_post( Payment_Failed_Email::EMAIL_TYPE, "Your payment didn't go through", '<p>*RECURRING_TYPE*|*AMOUNT*|*PAYMENT_URL*|*BILLING_FIRST_NAME*</p><p>*FAILED_MESSAGE*</p><p>*FAILED_NEXT_STEP*</p><p>*FOOTER_NOTE*</p>' );
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		$this->tear_down_lifecycle_emails();
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * A failed renewal order for a subscription.
	 *
	 * @param WC_Subscription $subscription Subscription.
	 * @return WC_Order
	 */
	private function create_failed_renewal( WC_Subscription $subscription ): WC_Order {
		$order = new WC_Order(
			[
				'status'      => 'failed',
				'customer_id' => $subscription->get_customer_id(),
				'total'       => 12,
				'currency'    => 'USD',
			]
		);
		$order->update_meta_data( '_subscription_renewal', $subscription->get_id() );
		return $order;
	}

	/**
	 * The first failure of a renewal order sends one email, worded for a donation, linking to the payment page.
	 */
	public function test_first_failure_sends_once() {
		$subscription = $this->create_subscription( [], true );
		$order        = $this->create_failed_renewal( $subscription );

		$this->assertTrue( Payment_Failed_Email::handle_payment_failed( $subscription, $order ) );
		$this->assertSame( 1, $this->sent_count() );
		$sent = $this->last_sent();
		$this->assertSame( 'reader@example.com', $sent->to[0][0] );
		$this->assertSame( "Your payment didn\u{2019}t go through", $sent->subject );
		$this->assertStringContainsString( 'donation|', $sent->body );
		$this->assertStringContainsString( '12.00', $sent->body );
		$this->assertStringContainsString( esc_url( $order->get_checkout_payment_url() ), $sent->body );
		$this->assertStringContainsString( '|Sam</p>', $sent->body );
		$this->assertStringContainsString( 'for your donation to ' . get_bloginfo( 'name' ) . '. This often happens', $sent->body );
		$this->assertStringContainsString( '<p>To keep your donation going, update your payment details.</p>', $sent->body );
		$this->assertStringContainsString( 'You received this email about your donation to <a href=', $sent->body );
		$this->assertNotEmpty( $order->get_meta( Payment_Failed_Email::SENT_META ) );

		$this->assertFalse( Payment_Failed_Email::handle_payment_failed( $subscription, $order ), 'A retry of the same order sends nothing more.' );
		$this->assertSame( 1, $this->sent_count() );
	}

	/**
	 * A later renewal that fails gets its own email.
	 */
	public function test_next_renewal_failure_sends_again() {
		$subscription = $this->create_subscription();
		Payment_Failed_Email::handle_payment_failed( $subscription, $this->create_failed_renewal( $subscription ) );
		Payment_Failed_Email::handle_payment_failed( $subscription, $this->create_failed_renewal( $subscription ) );
		$this->assertSame( 2, $this->sent_count() );
		$this->assertStringContainsString( 'subscription|', $this->last_sent()->body );
		$this->assertStringContainsString( 'for your subscription to ', $this->last_sent()->body );
		$this->assertStringContainsString( '<p>To keep your subscription going, update your payment details.</p>', $this->last_sent()->body );
	}

	/**
	 * A renewal order that no longer awaits payment links to the subscription.
	 */
	public function test_paid_order_links_to_the_subscription() {
		$subscription = $this->create_subscription();
		$order        = $this->create_failed_renewal( $subscription );
		$order->data['status'] = 'processing';
		$this->assertSame( $subscription->get_view_order_url(), Payment_Failed_Email::get_payment_url( $subscription, $order ) );
	}

	/**
	 * Manual renewals get no email: they're paid by hand from an invoice.
	 */
	public function test_manual_renewal_is_skipped() {
		$subscription = $this->create_subscription( [ 'requires_manual_renewal' => true ] );
		$this->assertFalse( Payment_Failed_Email::handle_payment_failed( $subscription, $this->create_failed_renewal( $subscription ) ) );
		$this->assertSame( 0, $this->sent_count() );
	}

	/**
	 * An admin failing an order by hand in wp-admin sends nothing.
	 */
	public function test_admin_action_is_skipped() {
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_userdata( $admin )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $admin );
		set_current_screen( 'edit-shop_order' );

		$subscription = $this->create_subscription();
		$order        = $this->create_failed_renewal( $subscription );
		$this->assertFalse( Payment_Failed_Email::handle_payment_failed( $subscription, $order ) );
		$this->assertSame( 0, $this->sent_count() );
		$this->assertEmpty( $order->get_meta( Payment_Failed_Email::SENT_META ) );
	}

	/**
	 * A Stripe renewal waiting for the reader to confirm the payment with their bank
	 * gets Stripe's email, not this one, and keeps WooCommerce Subscriptions' invoice.
	 */
	public function test_payment_awaiting_authentication_is_skipped() {
		add_action( 'wc_gateway_stripe_process_payment_authentication_required', [ Payment_Failed_Email::class, 'mark_authentication_required' ] );
		$subscription = $this->create_subscription();
		$order        = $this->create_failed_renewal( $subscription );
		do_action( 'wc_gateway_stripe_process_payment_authentication_required', $order, null );
		remove_action( 'wc_gateway_stripe_process_payment_authentication_required', [ Payment_Failed_Email::class, 'mark_authentication_required' ] );

		$this->assertFalse( Payment_Failed_Email::handle_payment_failed( $subscription, $order ) );
		$this->assertSame( 0, $this->sent_count() );
		$this->assertTrue( Payment_Failed_Email::maybe_disable_renewal_invoice( true, $order ) );
	}

	/**
	 * A renewal an admin charges from the Subscribers wizard sends nothing when it fails.
	 */
	public function test_admin_charge_outside_wp_admin_is_skipped() {
		$subscription = $this->create_subscription();
		$order        = $this->create_failed_renewal( $subscription );
		$sent         = Newspack\Reader_Lifecycle_Emails::run_as_admin_action(
			function () use ( $subscription, $order ) {
				return Payment_Failed_Email::handle_payment_failed( $subscription, $order );
			}
		);
		$this->assertFalse( $sent );
		$this->assertSame( 0, $this->sent_count() );
	}

	/**
	 * A failure while the email is off sends nothing and leaves no marker.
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
		$subscription = $this->create_subscription();
		$order        = $this->create_failed_renewal( $subscription );
		$this->assertFalse( Payment_Failed_Email::handle_payment_failed( $subscription, $order ) );
		$this->assertSame( 0, $this->sent_count() );
		$this->assertEmpty( $order->get_meta( Payment_Failed_Email::SENT_META ) );
	}

	/**
	 * The renewal invoice is held back for the first failure of an automatic renewal,
	 * and goes out for later failures of the same order.
	 */
	public function test_renewal_invoice_is_replaced() {
		$subscription = $this->create_subscription();
		$order        = $this->create_failed_renewal( $subscription );
		$this->assertFalse( Payment_Failed_Email::maybe_disable_renewal_invoice( true, $order ), 'Held back before this email goes out.' );

		Payment_Failed_Email::handle_payment_failed( $subscription, $order );
		$this->assertTrue( Payment_Failed_Email::maybe_disable_renewal_invoice( true, $order ), 'A later invoice for the same order goes out.' );
	}

	/**
	 * Before the email has been saved for the first time it counts as on, as it is by
	 * default, so the invoice is held back for the first failure.
	 */
	public function test_renewal_invoice_is_replaced_before_the_email_is_saved() {
		foreach ( $this->lifecycle_email_posts as $post_id ) {
			wp_delete_post( $post_id, true );
		}
		$order = $this->create_failed_renewal( $this->create_subscription() );
		$this->assertFalse( Payment_Failed_Email::maybe_disable_renewal_invoice( true, $order ) );
	}

	/**
	 * The renewal invoice still goes out where this email doesn't.
	 */
	public function test_renewal_invoice_kept_where_this_email_does_not_send() {
		$manual       = $this->create_subscription( [ 'requires_manual_renewal' => true ] );
		$manual_order = $this->create_failed_renewal( $manual );
		$this->assertTrue( Payment_Failed_Email::maybe_disable_renewal_invoice( true, $manual_order ), 'Manual renewals keep their invoice.' );

		$pending = $this->create_failed_renewal( $this->create_subscription() );
		$pending->data['status'] = 'pending';
		$this->assertTrue( Payment_Failed_Email::maybe_disable_renewal_invoice( true, $pending ), 'An invoice for an order that has not failed is kept.' );

		foreach ( $this->lifecycle_email_posts as $post_id ) {
			wp_update_post(
				[
					'ID'          => $post_id,
					'post_status' => 'draft',
				]
			);
		}
		$failed = $this->create_failed_renewal( $this->create_subscription() );
		$this->assertTrue( Payment_Failed_Email::maybe_disable_renewal_invoice( true, $failed ), 'With this email off, the invoice is kept.' );
	}
}
