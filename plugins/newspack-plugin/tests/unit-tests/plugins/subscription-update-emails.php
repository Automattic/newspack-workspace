<?php
/**
 * Tests the "Payment method updated" and "Donation updated" reader emails.
 *
 * @package Newspack\Tests
 */

use Newspack\Donations;
use Newspack\Emails;
use Newspack\Subscription_Update_Emails;
use Newspack\WooCommerce_Products;

require_once __DIR__ . '/../../mocks/wc-mocks.php';

/**
 * Tests for Subscription_Update_Emails.
 *
 * @group subscription_update_emails
 */
class Newspack_Test_Subscription_Update_Emails extends WP_UnitTestCase {
	/**
	 * Reader who owns the subscriptions.
	 *
	 * @var int
	 */
	private $reader_id;

	/**
	 * Reset mocks, request state and mail before each test.
	 */
	public function set_up() {
		parent::set_up();
		global $orders_database, $products_database, $subscriptions_database;
		$orders_database        = [];
		$products_database      = [];
		$subscriptions_database = [];
		\WC_Payment_Tokens::$tokens = [];
		foreach ( [ 'payment_method_updates', 'switched_subscriptions', 'replaced_switch_emails', 'pay_shortcode_changes', 'pay_shortcode_successes' ] as $property ) {
			$reflection = new ReflectionProperty( Subscription_Update_Emails::class, $property );
			$reflection->setAccessible( true );
			$reflection->setValue( null, [] );
		}
		reset_phpmailer_instance();
		Donations::reset_flagged_donation_product_ids_cache();
		add_filter( 'newspack_email_configs', [ Subscription_Update_Emails::class, 'add_email_configs' ] );
		Emails::reset_email_configs_cache();

		$this->reader_id = self::factory()->user->create( [ 'user_email' => 'reader@example.test' ] );
		wp_set_current_user( $this->reader_id );
	}

	/**
	 * Remove the config filter.
	 */
	public function tear_down() {
		remove_filter( 'newspack_email_configs', [ Subscription_Update_Emails::class, 'add_email_configs' ] );
		Emails::reset_email_configs_cache();
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Stage a subscription with one line item and a saved Visa card.
	 *
	 * @param bool $is_donation Whether the product is a donation product.
	 * @return WC_Subscription
	 */
	private function stage_subscription( bool $is_donation ) {
		global $products_database;
		$product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
		if ( $is_donation ) {
			update_post_meta( $product_id, WooCommerce_Products::DONATION_FLAG_META_KEY, wc_bool_to_string( true ) );
		}
		$products_database[ $product_id ] = new WC_Product(
			[
				'id'   => $product_id,
				'name' => $is_donation ? 'Donate: Monthly' : 'Digital access',
				'type' => 'subscription',
			]
		);
		$token = new WC_Payment_Token_CC( 'visa', '4242', 'pm_test_4242', $this->reader_id, 'stripe' );
		\WC_Payment_Tokens::$tokens[ $token->get_id() ] = $token;

		return wcs_create_subscription(
			[
				'customer_id'        => $this->reader_id,
				'status'             => 'active',
				'billing_email'      => 'reader@example.test',
				'billing_first_name' => 'Riley',
				'billing_last_name'  => 'Reader',
				'payment_method'     => 'stripe',
				'total'              => 20,
				'times'              => [ 'next_payment' => strtotime( '2027-03-03 12:00:00' ) ],
				'meta'               => [ '_stripe_source_id' => 'pm_test_4242' ],
				'items'              => [
					1 => new WC_Order_Item_Product(
						[
							'product_id' => $product_id,
							'name'       => $is_donation ? 'Donate: Monthly' : 'Digital access',
						]
					),
				],
			]
		);
	}

	/**
	 * Save a second card for the reader.
	 *
	 * @return int Token ID.
	 */
	private function save_mastercard() {
		$token = new WC_Payment_Token_CC( 'mastercard', '5555', 'pm_test_5555', $this->reader_id, 'stripe' );
		return $token->save();
	}

	/**
	 * Stage a completed switch order for a subscription.
	 *
	 * @param WC_Subscription $subscription Switched subscription.
	 * @param float           $total        Amount charged for the switch.
	 * @return WC_Order
	 */
	private function stage_switch_order( $subscription, $total = 0 ) {
		return new WC_Order(
			[
				'status'      => 'completed',
				'customer_id' => $this->reader_id,
				'total'       => $total,
				'meta'        => [ '_subscription_switch_data' => [ $subscription->get_id() => [ 'switches' => [] ] ] ],
			]
		);
	}

	/**
	 * Sent emails.
	 *
	 * @return array
	 */
	private function get_sent() {
		return array_map(
			function ( $email ) {
				$email['body'] = quoted_printable_decode( $email['body'] );
				return $email;
			},
			tests_retrieve_phpmailer_instance()->mock_sent
		);
	}

	/**
	 * A reader changing the card on their subscription gets one email that
	 * names the new card, the next payment and the way back to My Account.
	 */
	public function test_reader_card_change_sends_one_filled_email() {
		$subscription = $this->stage_subscription( false );

		Subscription_Update_Emails::queue_payment_method_update( $subscription );
		self::assertTrue( Subscription_Update_Emails::send_queued_payment_method_updates() );
		self::assertFalse( Subscription_Update_Emails::send_queued_payment_method_updates(), 'The change is confirmed once.' );

		$sent = $this->get_sent();
		self::assertCount( 1, $sent );
		self::assertSame( 'Payment method updated', $sent[0]['subject'] );
		self::assertSame( 'reader@example.test', $sent[0]['to'][0][0] );
		$body = $sent[0]['body'];
		self::assertStringContainsString( 'Your subscription to', $body );
		self::assertStringContainsString( 'Visa ending in 4242', $body );
		self::assertStringContainsString( 'Your next payment is on March 3, 2027.', $body );
		self::assertStringContainsString( 'Manage subscription', $body );
		self::assertStringContainsString( 'https://example.test/my-account/view-order/' . $subscription->get_id(), $body );
		self::assertDoesNotMatchRegularExpression( '/\*[A-Z_]+\*/', $body, 'Every placeholder is filled.' );
	}

	/**
	 * The email reads the subscription again when the request ends, so it
	 * names the card the gateway saved after the change.
	 */
	public function test_email_names_the_card_saved_after_the_change() {
		global $subscriptions_database;
		$subscription = $this->stage_subscription( false );
		$this->save_mastercard();

		Subscription_Update_Emails::queue_payment_method_update( $subscription );
		$saved                                  = clone $subscription;
		$saved->meta['_stripe_source_id']       = 'pm_test_5555';
		$subscriptions_database[ $saved->get_id() ] = $saved;
		Subscription_Update_Emails::send_queued_payment_method_updates();

		self::assertStringContainsString( 'MasterCard ending in 5555', $this->get_sent()[0]['body'] );
	}

	/**
	 * Switching back to an older saved card leaves the replaced card in the
	 * subscription's attached tokens. The email names the card the gateway
	 * charges now.
	 */
	public function test_email_names_the_current_card_over_a_stale_token() {
		$subscription                           = $this->stage_subscription( false );
		$subscription->data['payment_tokens'] = [ $this->save_mastercard() ];

		Subscription_Update_Emails::queue_payment_method_update( $subscription );
		Subscription_Update_Emails::send_queued_payment_method_updates();

		$body = $this->get_sent()[0]['body'];
		self::assertStringContainsString( 'Visa ending in 4242', $body );
		self::assertStringNotContainsString( 'MasterCard', $body );
	}

	/**
	 * Without a gateway reference that matches a saved card, the email names
	 * the newest attached token.
	 */
	public function test_email_names_the_newest_attached_token() {
		$subscription                           = $this->stage_subscription( false );
		$subscription->meta['_stripe_source_id'] = '';
		$subscription->data['payment_tokens']   = [ 0, $this->save_mastercard() ];

		Subscription_Update_Emails::queue_payment_method_update( $subscription );
		Subscription_Update_Emails::send_queued_payment_method_updates();

		self::assertStringContainsString( 'MasterCard ending in 5555', $this->get_sent()[0]['body'] );
	}

	/**
	 * Using the new card for every subscription updates them all in one
	 * request, which is still one change and one email.
	 */
	public function test_updating_all_subscriptions_sends_one_email() {
		Subscription_Update_Emails::queue_payment_method_update( $this->stage_subscription( false ) );
		Subscription_Update_Emails::queue_payment_method_update( $this->stage_subscription( true ) );
		Subscription_Update_Emails::send_queued_payment_method_updates();

		self::assertCount( 1, $this->get_sent() );
	}

	/**
	 * Using the new card for every subscription confirms the first one with a
	 * payment scheduled, so the email can say when the card is next charged.
	 */
	public function test_updating_all_subscriptions_confirms_one_with_a_next_payment() {
		$on_hold                  = $this->stage_subscription( true );
		$on_hold->data['times']   = [];
		$on_hold->data['status']  = 'on-hold';
		Subscription_Update_Emails::queue_payment_method_update( $on_hold );
		Subscription_Update_Emails::queue_payment_method_update( $this->stage_subscription( false ) );
		Subscription_Update_Emails::send_queued_payment_method_updates();

		$sent = $this->get_sent();
		self::assertCount( 1, $sent );
		self::assertStringContainsString( 'Your subscription to', $sent[0]['body'] );
		self::assertStringContainsString( 'Your next payment is on March 3, 2027.', $sent[0]['body'] );
	}

	/**
	 * With no subscription scheduled for a payment, the first one is confirmed.
	 */
	public function test_updating_all_subscriptions_without_next_payments_confirms_the_first() {
		$donation                = $this->stage_subscription( true );
		$donation->data['times'] = [];
		$subscription                = $this->stage_subscription( false );
		$subscription->data['times'] = [];
		Subscription_Update_Emails::queue_payment_method_update( $donation );
		Subscription_Update_Emails::queue_payment_method_update( $subscription );
		Subscription_Update_Emails::send_queued_payment_method_updates();

		$sent = $this->get_sent();
		self::assertCount( 1, $sent );
		self::assertStringContainsString( 'Your donation to', $sent[0]['body'] );
		self::assertStringNotContainsString( 'Your next', $sent[0]['body'] );
	}

	/**
	 * A donation's payment method email speaks of the donation.
	 */
	public function test_donation_card_change_uses_donation_wording() {
		Subscription_Update_Emails::queue_payment_method_update( $this->stage_subscription( true ) );
		Subscription_Update_Emails::send_queued_payment_method_updates();

		$body = $this->get_sent()[0]['body'];
		self::assertStringContainsString( 'Your donation to', $body );
		self::assertStringContainsString( 'Your next donation is on March 3, 2027.', $body );
		self::assertStringContainsString( 'Manage donation', $body );
	}

	/**
	 * On the change payment method form, WooCommerce Subscriptions updates the
	 * payment method before the gateway validates or charges the card. The
	 * change is confirmed only once the gateway reports success.
	 */
	public function test_change_form_confirms_only_after_gateway_success() {
		$subscription = $this->stage_subscription( false );

		Subscription_Update_Emails::start_pay_shortcode_change( $subscription );
		Subscription_Update_Emails::queue_payment_method_update( $subscription );
		$result = Subscription_Update_Emails::record_pay_shortcode_result( [ 'result' => 'success' ], $subscription );

		self::assertSame( [ 'result' => 'success' ], $result, 'The payment result passes through unchanged.' );
		self::assertTrue( Subscription_Update_Emails::send_queued_payment_method_updates() );
		self::assertCount( 1, $this->get_sent() );
	}

	/**
	 * A card the gateway declines on the change payment method form sends nothing.
	 */
	public function test_change_form_declined_card_sends_nothing() {
		$subscription = $this->stage_subscription( false );

		Subscription_Update_Emails::start_pay_shortcode_change( $subscription );
		Subscription_Update_Emails::queue_payment_method_update( $subscription );
		Subscription_Update_Emails::record_pay_shortcode_result( [ 'result' => 'failure' ], $subscription );

		self::assertFalse( Subscription_Update_Emails::send_queued_payment_method_updates() );
		self::assertEmpty( $this->get_sent() );
	}

	/**
	 * A change payment method form that stops before the gateway reports a
	 * result, on invalid card fields or a gateway exception, sends nothing.
	 */
	public function test_change_form_without_a_result_sends_nothing() {
		$subscription = $this->stage_subscription( false );

		Subscription_Update_Emails::start_pay_shortcode_change( $subscription );
		Subscription_Update_Emails::queue_payment_method_update( $subscription );

		self::assertFalse( Subscription_Update_Emails::send_queued_payment_method_updates() );
		self::assertEmpty( $this->get_sent() );
	}

	/**
	 * Changes the reader didn't make themselves.
	 *
	 * @return array
	 */
	public function data_changes_not_made_by_the_reader() {
		return [
			'an admin editing the subscription' => [
				static function ( $subscription ) {
					wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
					Subscription_Update_Emails::queue_payment_method_update( $subscription );
				},
			],
			'the owner in wp-admin'             => [
				static function ( $subscription ) {
					set_current_screen( 'edit-shop_subscription' );
					Subscription_Update_Emails::queue_payment_method_update( $subscription );
				},
			],
			'a renewal run by cron'             => [
				static function ( $subscription ) {
					add_filter( 'wp_doing_cron', '__return_true' );
					Subscription_Update_Emails::queue_payment_method_update( $subscription );
				},
			],
			'the card swap of a failed renewal' => [
				static function ( $subscription ) {
					Subscription_Update_Emails::queue_payment_method_update( $subscription );
					Subscription_Update_Emails::unqueue_payment_method_update( $subscription );
				},
			],
		];
	}

	/**
	 * Changes the reader didn't make themselves send nothing.
	 *
	 * @dataProvider data_changes_not_made_by_the_reader
	 *
	 * @param callable $change Makes the change.
	 */
	public function test_changes_not_made_by_the_reader_send_nothing( $change ) {
		$change( $this->stage_subscription( false ) );

		self::assertFalse( Subscription_Update_Emails::send_queued_payment_method_updates() );
		self::assertEmpty( $this->get_sent() );
	}

	/**
	 * A completed donation switch sends "Donation updated" in place of
	 * WooCommerce Subscriptions' own switch email, and no payment method email.
	 */
	public function test_donation_switch_sends_donation_updated_instead_of_switch_email() {
		$subscription = $this->stage_subscription( true );
		$order        = $this->stage_switch_order( $subscription );

		Subscription_Update_Emails::queue_payment_method_update( $subscription );
		Subscription_Update_Emails::handle_switch_completed( $order );
		Subscription_Update_Emails::send_queued_payment_method_updates();

		$sent = $this->get_sent();
		self::assertCount( 1, $sent );
		self::assertSame( 'Donation updated', $sent[0]['subject'] );
		self::assertStringContainsString( 'Your donation to', $sent[0]['body'] );
		self::assertStringContainsString( '$20.00', $sent[0]['body'] );
		self::assertStringContainsString( 'Your next donation is on March 3, 2027.', $sent[0]['body'] );
		self::assertStringNotContainsString( 'You paid', $sent[0]['body'], 'A switch with nothing to pay mentions no charge.' );
		self::assertDoesNotMatchRegularExpression( '/\*[A-Z_]+\*/', $sent[0]['body'] );
		self::assertFalse( Subscription_Update_Emails::maybe_disable_switch_email( true, $order ) );
		self::assertSame( [ 'Sent the "Donation updated" email in place of "Subscription switch complete".' ], $order->data['order_notes'] );
	}

	/**
	 * A switch that charges a prorated amount says what was paid, since the
	 * "Donation updated" email replaces the switch receipt.
	 */
	public function test_charged_donation_switch_states_the_amount_paid() {
		$order = $this->stage_switch_order( $this->stage_subscription( true ), 5 );

		Subscription_Update_Emails::handle_switch_completed( $order );

		$body = $this->get_sent()[0]['body'];
		self::assertMatchesRegularExpression( '/You paid (\$|&#0?36;)5\.00 today for this change\./', $body );
		self::assertDoesNotMatchRegularExpression( '/\*[A-Z_]+\*/', $body );
	}

	/**
	 * A subscription switch keeps WooCommerce Subscriptions' own email.
	 */
	public function test_subscription_switch_keeps_switch_email() {
		$order = $this->stage_switch_order( $this->stage_subscription( false ) );

		Subscription_Update_Emails::handle_switch_completed( $order );

		self::assertEmpty( $this->get_sent() );
		self::assertTrue( Subscription_Update_Emails::maybe_disable_switch_email( true, $order ) );
	}

	/**
	 * A publisher who turns "Donation updated" off keeps WooCommerce
	 * Subscriptions' switch email, so the reader still hears back.
	 */
	public function test_disabled_donation_email_keeps_switch_email() {
		$subscription = $this->stage_subscription( true );
		$order        = $this->stage_switch_order( $subscription );
		$config       = Emails::get_email_config_by_type( Subscription_Update_Emails::DONATION_UPDATED );
		wp_update_post(
			[
				'ID'          => $config['post_id'],
				'post_status' => 'draft',
			]
		);
		Emails::reset_email_configs_cache();

		Subscription_Update_Emails::handle_switch_completed( $order );

		self::assertEmpty( $this->get_sent() );
		self::assertTrue( Subscription_Update_Emails::maybe_disable_switch_email( true, $order ) );
	}

	/**
	 * A failing send doesn't stop the rest of the switch, and leaves
	 * WooCommerce Subscriptions' switch email in place.
	 */
	public function test_failed_donation_email_keeps_switch_email() {
		$order = $this->stage_switch_order( $this->stage_subscription( true ) );
		$throw = function () {
			throw new RuntimeException( 'Mail transport unavailable.' );
		};
		add_filter( 'wp_mail', $throw );

		Subscription_Update_Emails::handle_switch_completed( $order );
		remove_filter( 'wp_mail', $throw );

		self::assertTrue( Subscription_Update_Emails::maybe_disable_switch_email( true, $order ) );
	}

	/**
	 * A switch order that also changes a subscription keeps WooCommerce
	 * Subscriptions' switch email, which covers that subscription.
	 */
	public function test_mixed_switch_keeps_switch_email() {
		$donation     = $this->stage_subscription( true );
		$subscription = $this->stage_subscription( false );
		$order        = new WC_Order(
			[
				'status'      => 'completed',
				'customer_id' => $this->reader_id,
				'meta'        => [
					'_subscription_switch_data' => [
						$donation->get_id()     => [ 'switches' => [] ],
						$subscription->get_id() => [ 'switches' => [] ],
					],
				],
			]
		);

		Subscription_Update_Emails::handle_switch_completed( $order );

		self::assertCount( 1, $this->get_sent(), 'The donation still gets its email.' );
		self::assertTrue( Subscription_Update_Emails::maybe_disable_switch_email( true, $order ) );
	}
}
