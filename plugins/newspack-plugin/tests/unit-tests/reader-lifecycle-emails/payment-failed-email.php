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
		WCS_Retry_Manager::$mock_retry_counts = [];
		reset_phpmailer_instance();
		$this->register_email_config( [ Payment_Failed_Email::class, 'add_email_config' ] );
		$this->create_email_post( Payment_Failed_Email::EMAIL_TYPE, "Your payment didn't go through", '<p>*RECURRING_TYPE*|*AMOUNT*|*PAYMENT_URL*|*BILLING_FIRST_NAME*</p><p>*FAILED_MESSAGE*</p><p>*FAILED_NEXT_STEP*</p><p>*FOOTER_NOTE*</p>' );
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		$this->tear_down_lifecycle_emails();
		delete_option( 'woocommerce_subscriptions_enable_retry' );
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
	 * Fail an attempt at paying a renewal order the way WooCommerce Subscriptions does
	 * with its retry system on: apply the next retry rule, if any, then report the failure.
	 *
	 * @param WC_Subscription $subscription Subscription.
	 * @param WC_Order        $order        The renewal order.
	 * @param array|null      $rule         Raw retry rule to apply, or null when none applies.
	 * @return bool Whether the email was sent.
	 */
	private function fail_attempt( WC_Subscription $subscription, WC_Order $order, ?array $rule ): bool {
		update_option( 'woocommerce_subscriptions_enable_retry', 'yes' );
		if ( $rule ) {
			Payment_Failed_Email::record_retry_rule( new WCS_Retry_Rule( $rule ), $order );
			WCS_Retry_Manager::$mock_retry_counts[ $order->get_id() ] = ( WCS_Retry_Manager::$mock_retry_counts[ $order->get_id() ] ?? 0 ) + 1;
			if ( $rule['retry_after_interval'] > 0 ) {
				$subscription->data['times']['payment_retry'] = time() + $rule['retry_after_interval'];
			}
		}
		return Payment_Failed_Email::handle_payment_failed( $subscription, $order );
	}

	/**
	 * A raw retry rule.
	 *
	 * @param int  $interval       Seconds until the next attempt.
	 * @param bool $emails_reader  Whether WooCommerce Subscriptions emails the reader for it.
	 * @return array
	 */
	private function retry_rule( int $interval, bool $emails_reader ): array {
		return [
			'retry_after_interval'            => $interval,
			'email_template_customer'         => $emails_reader ? 'WCS_Email_Customer_Payment_Retry' : '',
			'email_template_admin'            => 'WCS_Email_Payment_Retry',
			'status_to_apply_to_order'        => 'pending',
			'status_to_apply_to_subscription' => 'on-hold',
		];
	}

	/**
	 * The first failure of a renewal order sends one email, worded for a donation, linking to the payment in the modal checkout.
	 */
	public function test_first_failure_sends_once() {
		$subscription = $this->create_subscription( [], true );
		$order        = $this->create_failed_renewal( $subscription );

		$this->assertTrue( Payment_Failed_Email::handle_payment_failed( $subscription, $order ) );
		$this->assertSame( 1, $this->sent_count() );
		$sent = $this->last_sent();
		$this->assertSame( 'reader@example.test', $sent->to[0][0] );
		$this->assertSame( "Your payment didn\u{2019}t go through", $sent->subject );
		$this->assertStringContainsString( 'donation|', $sent->body );
		$this->assertStringContainsString( '12.00', $sent->body );
		$this->assertStringContainsString( esc_url( home_url( '/?np_pay_order=' . $order->get_id() . '&np_order_key=wc_order_' . $order->get_id() ) ), $sent->body );
		$this->assertStringContainsString( '|Sam</p>', $sent->body );
		$this->assertStringContainsString( 'for your donation to ' . get_bloginfo( 'name' ) . '. This often happens', $sent->body );
		$this->assertStringContainsString( '<p>To keep your donation going, update your payment details.</p>', $sent->body );
		$this->assertStringContainsString( 'You received this email about your donation to <a href=', $sent->body );
		$this->assertSame( 0, $order->get_meta( Payment_Failed_Email::SENT_META ) );

		$this->assertFalse( Payment_Failed_Email::handle_payment_failed( $subscription, $order ), 'A retry of the same order sends nothing more.' );
		$this->assertSame( 1, $this->sent_count() );
	}

	/**
	 * The site link in the footer of the email built from the default template keeps
	 * the footer's text color, rather than the primary color every other link gets.
	 */
	public function test_footer_site_link_keeps_the_footer_text_color() {
		$template = include dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-revenue-emails/payment-failed.php';
		update_post_meta( $this->lifecycle_email_posts[0], \Newspack_Newsletters::EMAIL_HTML_META, $template['email_html'] );
		$subscription = $this->create_subscription( [], true );

		$this->assertTrue( Payment_Failed_Email::handle_payment_failed( $subscription, $this->create_failed_renewal( $subscription ) ) );
		$site_url = esc_url( get_bloginfo( 'wpurl' ) );
		$this->assertSame( 1, preg_match( '#<a [^>]*>' . preg_quote( $site_url, '#' ) . '</a>#', quoted_printable_decode( $this->last_sent()->body ), $link ) );
		$this->assertStringContainsString( 'style="color:' . \Newspack\newspack_get_theme_colors()['primary_text_color'] . ' !important"', $link[0] );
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
	 * Set the saved email's content to a button with the given label.
	 *
	 * @param string $label Button label.
	 */
	private function set_button_label( string $label ) {
		wp_update_post(
			[
				'ID'           => $this->lifecycle_email_posts[0],
				'post_content' => '<p><a href="*PAYMENT_URL*">' . $label . '</a></p>',
			]
		);
		update_post_meta( $this->lifecycle_email_posts[0], \Newspack_Newsletters::EMAIL_HTML_META, '<a href="*PAYMENT_URL*">' . $label . '</a>' );
	}

	/**
	 * The button says "Pay now" when it pays the order, and "Update payment method"
	 * when it links to the subscription, including when WooCommerce Subscriptions
	 * would refuse the payment of an order still awaiting it.
	 */
	public function test_button_label_follows_where_it_links() {
		$subscription = $this->create_subscription();
		$order        = $this->create_failed_renewal( $subscription );
		$this->set_button_label( 'Update payment method' );
		Payment_Failed_Email::handle_payment_failed( $subscription, $order );
		$this->assertStringContainsString( '>Pay now</a>', $this->last_sent()->body );
		$this->assertStringNotContainsString( 'Update payment method', $this->last_sent()->body );

		$subscription = $this->create_subscription();
		$order        = $this->create_failed_renewal( $subscription );
		$order->data['status'] = 'processing';
		Payment_Failed_Email::handle_payment_failed( $subscription, $order );
		$this->assertStringContainsString( '>Update payment method</a>', $this->last_sent()->body );
		$this->assertStringNotContainsString( 'Pay now', $this->last_sent()->body );

		$subscription = $this->create_subscription();
		$order        = $this->create_failed_renewal( $subscription );
		$no_pay       = function ( $actions ) {
			unset( $actions['pay'] );
			return $actions;
		};
		add_filter( 'woocommerce_my_account_my_orders_actions', $no_pay );
		$this->assertTrue( $order->needs_payment() );
		$this->assertSame( $subscription->get_view_order_url(), Payment_Failed_Email::get_payment_url( $subscription, $order ) );
		Payment_Failed_Email::handle_payment_failed( $subscription, $order );
		remove_filter( 'woocommerce_my_account_my_orders_actions', $no_pay );
		$this->assertStringContainsString( '>Update payment method</a>', $this->last_sent()->body );
		$this->assertStringNotContainsString( 'Pay now', $this->last_sent()->body );
	}

	/**
	 * A button the publisher reworded keeps their wording.
	 */
	public function test_customised_button_label_is_kept() {
		$subscription = $this->create_subscription();
		$order        = $this->create_failed_renewal( $subscription );
		$this->set_button_label( 'Fix my card' );
		Payment_Failed_Email::handle_payment_failed( $subscription, $order );
		$this->assertStringContainsString( '>Fix my card</a>', $this->last_sent()->body );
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

	/**
	 * With retries on, the email goes out on the first failure and on each later
	 * attempt WooCommerce Subscriptions would have emailed the reader about, saying
	 * when the next attempt is.
	 */
	public function test_sends_on_later_retries() {
		$subscription = $this->create_subscription();
		$order        = $this->create_failed_renewal( $subscription );
		$ladder       = [
			[ DAY_IN_SECONDS / 2, false, 1 ],
			[ DAY_IN_SECONDS / 2, true, 2 ],
			[ DAY_IN_SECONDS, false, 2 ],
			[ DAY_IN_SECONDS * 2, true, 3 ],
			[ DAY_IN_SECONDS * 3, true, 4 ],
		];
		foreach ( $ladder as $attempt => [ $interval, $emails_reader, $expected_count ] ) {
			$this->fail_attempt( $subscription, $order, $this->retry_rule( $interval, $emails_reader ) );
			$this->assertSame( $expected_count, $this->sent_count(), "Attempt $attempt." );
		}
		$this->assertSame( 4, $order->get_meta( Payment_Failed_Email::SENT_META ) );
		$next_try = Newspack\Reader_Lifecycle_Emails::format_date( time() + DAY_IN_SECONDS * 3 );
		$this->assertStringContainsString( "<p>We'll try again on $next_try. To keep your subscription going, update your payment details.</p>", $this->last_sent()->body );
	}

	/**
	 * A failure reported twice for the same attempt sends one email.
	 */
	public function test_same_attempt_sends_once() {
		$subscription = $this->create_subscription();
		$order        = $this->create_failed_renewal( $subscription );
		WCS_Retry_Manager::$mock_retry_counts[ $order->get_id() ] = 1;
		$rule = new WCS_Retry_Rule( $this->retry_rule( DAY_IN_SECONDS, true ) );

		update_option( 'woocommerce_subscriptions_enable_retry', 'yes' );
		Payment_Failed_Email::record_retry_rule( $rule, $order );
		$this->assertTrue( Payment_Failed_Email::handle_payment_failed( $subscription, $order ) );
		Payment_Failed_Email::record_retry_rule( $rule, $order );
		$this->assertFalse( Payment_Failed_Email::handle_payment_failed( $subscription, $order ) );
		$this->assertSame( 1, $this->sent_count() );
	}

	/**
	 * When no retry rule is left, the renewal invoice WooCommerce Subscriptions sends
	 * for the failure is replaced by this email; with no invoice due, a later failure
	 * sends nothing.
	 */
	public function test_failure_after_the_last_retry_replaces_the_invoice() {
		update_option( 'woocommerce_subscriptions_enable_retry', 'yes' );
		$subscription = $this->create_subscription();
		$order        = $this->create_failed_renewal( $subscription );
		WCS_Retry_Manager::$mock_retry_counts[ $order->get_id() ] = 5;
		$this->assertFalse( $this->fail_attempt( $subscription, $order, null ), 'No invoice due, no email.' );

		$this->assertFalse( Payment_Failed_Email::maybe_disable_renewal_invoice( true, $order ) );
		$this->assertTrue( $this->fail_attempt( $subscription, $order, null ) );
		$this->assertSame( 1, $this->sent_count() );
		$this->assertStringNotContainsString( 'try again', $this->last_sent()->body );
	}

	/**
	 * The "We'll try again" line shows only when another attempt is scheduled.
	 */
	public function test_next_try_line_only_with_a_scheduled_retry() {
		$subscription = $this->create_subscription();
		Payment_Failed_Email::handle_payment_failed( $subscription, $this->create_failed_renewal( $subscription ) );
		$this->assertStringContainsString( '<p>To keep your subscription going, update your payment details.</p>', $this->last_sent()->body, 'Retries off.' );

		$order = $this->create_failed_renewal( $subscription );
		WCS_Retry_Manager::$mock_retry_counts[ $order->get_id() ] = 1;
		$this->fail_attempt( $subscription, $order, $this->retry_rule( 0, true ) );
		$this->assertSame( 2, $this->sent_count() );
		$this->assertStringNotContainsString( 'try again', $this->last_sent()->body, 'A rule that schedules no attempt.' );

		$order = $this->create_failed_renewal( $subscription );
		$this->fail_attempt( $subscription, $order, $this->retry_rule( DAY_IN_SECONDS / 2, false ) );
		$this->assertSame( 3, $this->sent_count() );
		$next_try = Newspack\Reader_Lifecycle_Emails::format_date( time() + DAY_IN_SECONDS / 2 );
		$this->assertStringContainsString( "We'll try again on $next_try.", $this->last_sent()->body );
	}

	/**
	 * WooCommerce Subscriptions' "Failed order retry" email is held back for renewals
	 * this email covers, only while this email is on.
	 */
	public function test_payment_retry_email_held_back_only_while_on() {
		$order = $this->create_failed_renewal( $this->create_subscription() );
		$this->assertFalse( Payment_Failed_Email::maybe_disable_payment_retry_email( true, $order ) );
		$this->assertTrue( Payment_Failed_Email::maybe_disable_payment_retry_email( true, null ), 'Kept outside an order, such as on the email settings list.' );

		$manual = $this->create_failed_renewal( $this->create_subscription( [ 'requires_manual_renewal' => true ] ) );
		$this->assertTrue( Payment_Failed_Email::maybe_disable_payment_retry_email( true, $manual ), 'Manual renewals keep it.' );

		foreach ( $this->lifecycle_email_posts as $post_id ) {
			wp_update_post(
				[
					'ID'          => $post_id,
					'post_status' => 'draft',
				]
			);
		}
		$this->assertTrue( Payment_Failed_Email::maybe_disable_payment_retry_email( true, $order ), 'With this email off, it goes out.' );
	}

	/**
	 * A retry rule that sends a different customer email leaves the reader to
	 * WooCommerce Subscriptions' email, so this one stays out.
	 */
	public function test_rule_with_another_customer_template_is_left_to_woocommerce() {
		$subscription = $this->create_subscription();
		$order        = $this->create_failed_renewal( $subscription );
		WCS_Retry_Manager::$mock_retry_counts[ $order->get_id() ] = 1;
		$rule = $this->retry_rule( DAY_IN_SECONDS, true );
		$rule['email_template_customer'] = 'Custom_Retry_Email';

		$this->assertFalse( $this->fail_attempt( $subscription, $order, $rule ) );
		$this->assertSame( 0, $this->sent_count() );
	}

	/**
	 * The "Failed order retry" and invoice emails are kept where this email has no
	 * address to send to.
	 */
	public function test_woocommerce_emails_kept_without_a_recipient() {
		$subscription = $this->create_subscription(
			[
				'billing_email' => '',
				'customer_id'   => 0,
			]
		);
		$order        = $this->create_failed_renewal( $subscription );
		$this->assertTrue( Payment_Failed_Email::maybe_disable_payment_retry_email( true, $order ) );
		$this->assertTrue( Payment_Failed_Email::maybe_disable_renewal_invoice( true, $order ) );
	}

	/**
	 * An older renewal order going to failed keeps the renewal invoice.
	 */
	public function test_invoice_kept_for_an_older_renewal_order() {
		$subscription = $this->create_subscription();
		$older        = $this->create_failed_renewal( $subscription );
		$latest       = $this->create_failed_renewal( $subscription );
		$this->assertTrue( Payment_Failed_Email::maybe_disable_renewal_invoice( true, $older ) );
		$this->assertFalse( Payment_Failed_Email::maybe_disable_renewal_invoice( true, $latest ) );
	}

	/**
	 * A held invoice is forgotten when the invoice filter later runs for an order
	 * that no longer qualifies, so a later failure doesn't count it.
	 */
	public function test_held_invoice_is_forgotten_when_the_filter_returns_early() {
		update_option( 'woocommerce_subscriptions_enable_retry', 'yes' );
		$subscription = $this->create_subscription();
		$order        = $this->create_failed_renewal( $subscription );
		WCS_Retry_Manager::$mock_retry_counts[ $order->get_id() ] = 5;

		$this->assertFalse( Payment_Failed_Email::maybe_disable_renewal_invoice( true, $order ) );
		$order->data['status'] = 'pending';
		$this->assertTrue( Payment_Failed_Email::maybe_disable_renewal_invoice( true, $order ) );
		$order->data['status'] = 'failed';
		$this->assertFalse( $this->fail_attempt( $subscription, $order, null ) );
		$this->assertSame( 0, $this->sent_count() );
	}

	/**
	 * The "Failed order retry" row says this email replaces it, only while this email is on.
	 */
	public function test_retry_email_row_says_it_is_replaced_while_on() {
		$configs = [
			'customer_payment_retry'         => [
				'trigger_description' => 'Sent when a renewal payment fails, before the retry attempt.',
				'description'         => 'Sent when a renewal payment fails, before the retry attempt.',
			],
			Payment_Failed_Email::EMAIL_TYPE => [],
		];
		$on      = Payment_Failed_Email::describe_replaced_retry_email( $configs );
		$this->assertSame( 'Sent when a renewal payment fails, before the retry attempt. Replaced by the "Payment failed" email while that email is on.', $on['customer_payment_retry']['trigger_description'] );
		$this->assertSame( $on['customer_payment_retry']['trigger_description'], $on['customer_payment_retry']['description'] );

		foreach ( $this->lifecycle_email_posts as $post_id ) {
			wp_update_post(
				[
					'ID'          => $post_id,
					'post_status' => 'draft',
				]
			);
		}
		$this->assertSame( $configs, Payment_Failed_Email::describe_replaced_retry_email( $configs ) );
	}
}
