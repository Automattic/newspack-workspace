<?php
/**
 * Tests for the My Account state of a card that expires before the next payment.
 *
 * @package Newspack\Tests
 */

use Newspack\Card_Expiry_Warning;
use Newspack\Complimentary_Access;
use Newspack\Group_Subscription;
use Newspack\My_Account_Subscriptions;
use Newspack\My_Account_UI_V1;
use Newspack\WooCommerce_Products;

/**
 * A card that runs out before the next renewal flags the subscription and offers a way to update it.
 *
 * @group my-account-card-expiry
 */
class Newspack_Test_My_Account_Card_Expiry extends WP_UnitTestCase {

	/**
	 * Reader who owns the fixtures.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * Load the WooCommerce and payment token mocks.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__ ) . '/mocks/wc-mocks.php';
		require_once dirname( __DIR__ ) . '/mocks/payment-tokens-mocks.php';
		require_once dirname( __DIR__ ) . '/mocks/wc-my-account.php';
		require_once dirname( __DIR__ ) . '/mocks/wcs-gifting-mock.php';
	}

	/**
	 * Start each test with an empty token store and a signed-in reader.
	 */
	public function set_up() {
		parent::set_up();
		WC_Payment_Tokens::$tokens = [];
		WCS_Gifting::$recipients   = [];
		Group_Subscription::reset_cache();
		$this->user_id = self::factory()->user->create();
		wp_set_current_user( $this->user_id );
	}

	/**
	 * Clean up the stores the fixtures write to.
	 */
	public function tear_down() {
		WC_Payment_Tokens::$tokens = [];
		WCS_Gifting::$recipients   = [];
		global $products_database;
		$products_database = [];
		remove_all_filters( 'wcs_view_subscription_actions' );
		remove_all_filters( 'newspack_test_wc_account_url' );
		parent::tear_down();
	}

	/**
	 * Save a Stripe card for the reader.
	 *
	 * @param string $month Expiry month.
	 * @param string $year  Expiry year.
	 * @param string $token Gateway token.
	 * @param string $gateway Gateway ID.
	 * @return WC_Payment_Token_CC
	 */
	private function save_card( string $month, string $year, string $token = 'pm_card', string $gateway = 'stripe' ): WC_Payment_Token_CC {
		$card = new WC_Payment_Token_CC();
		$card->set_token( $token );
		$card->set_gateway_id( $gateway );
		$card->set_card_type( 'visa' );
		$card->set_last4( '4242' );
		$card->set_expiry_month( $month );
		$card->set_expiry_year( $year );
		$card->set_user_id( $this->user_id );
		$card->save();
		return $card;
	}

	/**
	 * An active, automatically renewing subscription that stores its card's token
	 * the way the Stripe gateway does.
	 *
	 * @param int   $next_payment Next payment timestamp.
	 * @param array $data         Fixture data to merge in.
	 * @return WC_Subscription
	 */
	private function make_subscription( int $next_payment, array $data = [] ): WC_Subscription {
		$data = array_replace_recursive(
			[
				'id'                      => 7001,
				'status'                  => 'active',
				'customer_id'             => $this->user_id,
				'payment_method'          => 'stripe',
				'requires_manual_renewal' => false,
				'meta'                    => [
					'_stripe_customer_id' => 'cus_reader',
					'_stripe_source_id'   => 'pm_card',
				],
				'dates'                   => [ 'next_payment' => gmdate( 'Y-m-d H:i:s', $next_payment ) ],
				'times'                   => [ 'next_payment' => $next_payment ],
			],
			$data
		);
		return new class( $data ) extends WC_Subscription {
			/**
			 * How many times the Stripe source has been read, which is once per renewal card lookup.
			 *
			 * @var int
			 */
			public $source_reads = 0;

			/**
			 * Count reads of the Stripe source.
			 *
			 * @param string $field_name Meta key.
			 * @return mixed
			 */
			public function get_meta( $field_name ) {
				if ( '_stripe_source_id' === $field_name ) {
					++$this->source_reads;
				}
				return parent::get_meta( $field_name );
			}

			/**
			 * Meta as WC_Meta_Data-shaped objects, like the real subscription.
			 *
			 * @return object[]
			 */
			public function get_meta_data() {
				$meta = [];
				foreach ( $this->meta as $key => $value ) {
					$meta[] = (object) [
						'key'   => $key,
						'value' => $value,
					];
				}
				return $meta;
			}
		};
	}

	/**
	 * The first day of the month after next, so a card ending this month or next is out of date by then.
	 *
	 * @return int
	 */
	private function renewal_in_two_months(): int {
		return gmmktime( 12, 0, 0, (int) gmdate( 'n' ) + 2, 1, (int) gmdate( 'Y' ) );
	}

	/**
	 * A card is good through the last second of its expiry month, and two-digit years read as 20YY.
	 */
	public function test_card_is_good_through_the_end_of_its_expiry_month() {
		$card = $this->save_card( '02', '2028' );
		$this->assertSame( gmmktime( 23, 59, 59, 2, 29, 2028 ), Card_Expiry_Warning::get_card_expiry_timestamp( $card ) );

		$card->set_expiry_month( '12' );
		$card->set_expiry_year( '27' );
		$this->assertSame( gmmktime( 23, 59, 59, 12, 31, 2027 ), Card_Expiry_Warning::get_card_expiry_timestamp( $card ) );

		$card->set_expiry_year( '75' );
		$this->assertSame( gmmktime( 23, 59, 59, 12, 31, 2075 ), Card_Expiry_Warning::get_card_expiry_timestamp( $card ) );

		$card->set_expiry_month( '13' );
		$this->assertSame( 0, Card_Expiry_Warning::get_card_expiry_timestamp( $card ) );

		$card->set_expiry_month( '01' );
		$card->set_expiry_year( 'abc' );
		$this->assertSame( 0, Card_Expiry_Warning::get_card_expiry_timestamp( $card ) );
	}

	/**
	 * A card has expired once its expiry month is over, and not during it.
	 */
	public function test_card_is_expired_only_after_its_month() {
		$card = $this->save_card( gmdate( 'm' ), gmdate( 'Y' ) );
		$this->assertFalse( Card_Expiry_Warning::is_card_expired( $card ) );

		$last_month = gmmktime( 0, 0, 0, (int) gmdate( 'n' ) - 1, 1, (int) gmdate( 'Y' ) );
		$card->set_expiry_month( gmdate( 'm', $last_month ) );
		$card->set_expiry_year( gmdate( 'Y', $last_month ) );
		$this->assertTrue( Card_Expiry_Warning::is_card_expired( $card ) );

		$card->set_expiry_year( 'abc' );
		$this->assertFalse( Card_Expiry_Warning::is_card_expired( $card ), 'An unreadable date.' );
	}

	/**
	 * Without the card's last four digits, the page notice says the same short message as the list card.
	 */
	public function test_page_notice_without_card_digits_uses_the_short_message() {
		$card = $this->save_card( '01', (string) ( (int) gmdate( 'Y' ) - 1 ) );
		$card->set_last4( '' );
		$subscription = $this->make_subscription( $this->renewal_in_two_months() );

		ob_start();
		My_Account_Subscriptions::render_card_expiry_notice( $subscription, [] );
		$html = ob_get_clean();

		$this->assertStringContainsString( My_Account_Subscriptions::get_card_expiry_short_message( $subscription, $card ), $html );
		$this->assertStringContainsString( 'Your card has expired.', $html );
	}

	/**
	 * A card ending before the next payment is returned; one still good on that day is not.
	 */
	public function test_card_expiring_before_renewal() {
		$card         = $this->save_card( gmdate( 'm' ), gmdate( 'Y' ) );
		$subscription = $this->make_subscription( $this->renewal_in_two_months() );
		$this->assertSame( $card, Card_Expiry_Warning::get_card_expiring_before_renewal( $subscription ) );

		$card->set_expiry_month( gmdate( 'm', $this->renewal_in_two_months() ) );
		$card->set_expiry_year( gmdate( 'Y', $this->renewal_in_two_months() ) );
		$this->assertNull( Card_Expiry_Warning::get_card_expiring_before_renewal( $subscription ), 'A card good through the renewal month is fine.' );

		$card->set_expiry_month( '01' );
		$card->set_expiry_year( (string) ( (int) gmdate( 'Y' ) - 1 ) );
		$this->assertSame( $card, Card_Expiry_Warning::get_card_expiring_before_renewal( $subscription ), 'A card that has already expired counts.' );
	}

	/**
	 * Whether the card lasts until the next payment is decided on the payment date the reader sees, in the site's timezone.
	 */
	public function test_card_expiring_before_renewal_uses_the_site_timezone() {
		$card_month = (int) gmdate( 'n' ) + 1;
		$card_year  = (int) gmdate( 'Y' );
		$card       = $this->save_card( gmdate( 'm', gmmktime( 0, 0, 0, $card_month, 1, $card_year ) ), gmdate( 'Y', gmmktime( 0, 0, 0, $card_month, 1, $card_year ) ) );

		update_option( 'timezone_string', 'America/Los_Angeles' );
		$early_on_the_first_in_utc = gmmktime( 3, 0, 0, $card_month + 1, 1, $card_year );
		$this->assertNull(
			Card_Expiry_Warning::get_card_expiring_before_renewal( $this->make_subscription( $early_on_the_first_in_utc ) ),
			'The payment falls on the last day of the card\'s month for the reader.'
		);

		update_option( 'timezone_string', 'Asia/Tokyo' );
		$late_on_the_last_day_in_utc = gmmktime( 0, 0, 0, $card_month + 1, 1, $card_year ) - 4 * HOUR_IN_SECONDS;
		$this->assertSame(
			$card,
			Card_Expiry_Warning::get_card_expiring_before_renewal( $this->make_subscription( $late_on_the_last_day_in_utc ) ),
			'The payment falls on the first day of the next month for the reader.'
		);
	}

	/**
	 * A card that expired but has been charged since was renewed by the card network, so it isn't flagged.
	 */
	public function test_expired_card_charged_since_is_not_flagged() {
		$card    = $this->save_card( '01', (string) ( (int) gmdate( 'Y' ) - 1 ) );
		$expires = Card_Expiry_Warning::get_card_expiry_timestamp( $card );
		$next    = $this->renewal_in_two_months();

		$paid_since = $this->make_subscription( $next, [ 'times' => [ 'last_order_date_paid' => $expires + DAY_IN_SECONDS ] ] );
		$this->assertNull( Card_Expiry_Warning::get_card_expiring_before_renewal( $paid_since ) );

		$paid_before = $this->make_subscription( $next, [ 'times' => [ 'last_order_date_paid' => $expires - DAY_IN_SECONDS ] ] );
		$this->assertSame( $card, Card_Expiry_Warning::get_card_expiring_before_renewal( $paid_before ), 'No payment since the card expired.' );
	}

	/**
	 * Only an active, automatically renewing subscription with a payment due is flagged.
	 */
	public function test_only_active_auto_renewing_subscriptions_are_flagged() {
		$this->save_card( gmdate( 'm' ), gmdate( 'Y' ) );
		$next = $this->renewal_in_two_months();

		$this->assertNull( Card_Expiry_Warning::get_card_expiring_before_renewal( $this->make_subscription( $next, [ 'status' => 'on-hold' ] ) ) );
		$this->assertNull( Card_Expiry_Warning::get_card_expiring_before_renewal( $this->make_subscription( $next, [ 'status' => 'pending-cancel' ] ) ) );
		$this->assertNull( Card_Expiry_Warning::get_card_expiring_before_renewal( $this->make_subscription( $next, [ 'requires_manual_renewal' => true ] ) ) );
		$this->assertNull(
			Card_Expiry_Warning::get_card_expiring_before_renewal(
				$this->make_subscription(
					$next,
					[
						'dates' => [ 'next_payment' => 0 ],
						'times' => [ 'next_payment' => 0 ],
					]
				)
			)
		);
	}

	/**
	 * The card has to be the subscription's own: same gateway, token stored on the subscription.
	 */
	public function test_only_the_subscription_card_counts() {
		$this->save_card( gmdate( 'm' ), gmdate( 'Y' ), 'pm_other' );
		$this->save_card( gmdate( 'm' ), gmdate( 'Y' ), 'pm_card', 'other_gateway' );
		$this->assertNull( Card_Expiry_Warning::get_card_expiring_before_renewal( $this->make_subscription( $this->renewal_in_two_months() ) ) );
	}

	/**
	 * When the subscription's meta holds several saved cards' tokens, the Stripe source is the one it renews with.
	 */
	public function test_renewal_card_is_the_stripe_source_first() {
		$this->save_card( gmdate( 'm' ), gmdate( 'Y' ), 'pm_legacy' );
		$card               = $this->save_card( gmdate( 'm' ), gmdate( 'Y' ) );
		$subscription       = $this->make_subscription( $this->renewal_in_two_months() );
		$subscription->meta = [
			'_legacy_source_id' => 'pm_legacy',
			'_stripe_source_id' => 'pm_card',
		];
		$this->assertSame( $card, Card_Expiry_Warning::get_renewal_card( $subscription ) );
	}

	/**
	 * Without a token in its meta, the subscription renews with the last saved card stored on it, as WooPayments stores it,
	 * as long as that card is the customer's own, for the subscription's gateway.
	 */
	public function test_renewal_card_falls_back_to_the_last_token_stored_on_the_subscription() {
		$older        = $this->save_card( gmdate( 'm' ), gmdate( 'Y' ), 'wcpay_old', 'woocommerce_payments' );
		$card         = $this->save_card( gmdate( 'm' ), gmdate( 'Y' ), 'wcpay_card', 'woocommerce_payments' );
		$subscription = $this->make_subscription(
			$this->renewal_in_two_months(),
			[
				'payment_method' => 'woocommerce_payments',
				'payment_tokens' => [ $older->get_id(), $card->get_id() ],
			]
		);
		$subscription->meta = [];
		$this->assertSame( $card, Card_Expiry_Warning::get_renewal_card( $subscription ) );

		$card->set_user_id( self::factory()->user->create() );
		$this->assertNull( Card_Expiry_Warning::get_renewal_card( $subscription ), 'Another reader\'s card.' );

		$card->set_user_id( $this->user_id );
		$card->set_gateway_id( 'stripe' );
		$this->assertNull( Card_Expiry_Warning::get_renewal_card( $subscription ), 'A card for another gateway.' );
	}

	/**
	 * Saved cards are read from the store, not through the customer tokens filter, where Stripe syncs and can remove them.
	 */
	public function test_renewal_card_skips_the_customer_tokens_filter() {
		$card = $this->save_card( gmdate( 'm' ), gmdate( 'Y' ) );
		add_filter( 'woocommerce_get_customer_payment_tokens', '__return_empty_array' );
		$this->assertSame( $card, Card_Expiry_Warning::get_renewal_card( $this->make_subscription( $this->renewal_in_two_months() ) ) );
	}

	/**
	 * The status stays as the subscription's own while its card is expiring or expired.
	 */
	public function test_status_stays_active_with_an_expiring_or_expired_card() {
		$card         = $this->save_card( gmdate( 'm' ), gmdate( 'Y' ) );
		$subscription = $this->make_subscription( $this->renewal_in_two_months() );
		$this->assertSame( 'Active', My_Account_UI_V1::get_subscription_status_label( $subscription ) );
		$this->assertSame( 'success', My_Account_UI_V1::get_subscription_status_modifier( $subscription ) );

		ob_start();
		My_Account_UI_V1::render_subscription_status( $subscription );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'newspack-ui__badge--success', $html );
		$this->assertStringContainsString( 'Active', $html );
		$this->assertStringNotContainsString( 'newspack-ui__badge--warning', $html );

		$card->set_expiry_year( (string) ( (int) gmdate( 'Y' ) - 1 ) );
		$this->assertSame( 'Active', My_Account_UI_V1::get_subscription_status_label( $subscription ) );
		$this->assertSame( 'success', My_Account_UI_V1::get_subscription_status_modifier( $subscription ) );
	}

	/**
	 * A reader who doesn't pay for the subscription can't change its card, so it isn't flagged for them.
	 */
	public function test_not_flagged_when_billing_is_hidden() {
		$this->save_card( gmdate( 'm' ), gmdate( 'Y' ) );
		$subscription = $this->make_subscription( $this->renewal_in_two_months(), [ 'meta' => [ Complimentary_Access::META_KEY => 'yes' ] ] );
		$this->assertNull( My_Account_UI_V1::get_card_to_update( $subscription ) );
	}

	/**
	 * A gift recipient sees the subscription, but the card belongs to the buyer, so neither the notice nor its digits show.
	 */
	public function test_gift_recipient_never_sees_the_buyers_card() {
		$this->save_card( gmdate( 'm' ), gmdate( 'Y' ) );
		$subscription = $this->make_subscription( $this->renewal_in_two_months() );
		$recipient_id = self::factory()->user->create();

		WCS_Gifting::$recipients[ $subscription->get_id() ] = $recipient_id;
		wp_set_current_user( $recipient_id );

		ob_start();
		My_Account_Subscriptions::render_card_expiry_notice( $subscription, [] );
		$html = ob_get_clean();

		$this->assertSame( '', trim( $html ) );
		$this->assertStringNotContainsString( '4242', $html );
	}

	/**
	 * Only the customer who pays for the subscription is asked to update its card.
	 */
	public function test_only_the_customer_is_flagged() {
		$this->save_card( gmdate( 'm' ), gmdate( 'Y' ) );
		$subscription = $this->make_subscription( $this->renewal_in_two_months() );
		$this->assertNotNull( My_Account_UI_V1::get_card_to_update( $subscription ) );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertNull( My_Account_UI_V1::get_card_to_update( $subscription ) );
	}

	/**
	 * The page notice names the card and the payment date, and its link opens the change payment method checkout.
	 */
	public function test_page_notice_names_the_card_and_date_and_opens_the_card_change() {
		$this->save_card( gmdate( 'm' ), gmdate( 'Y' ) );
		$next         = $this->renewal_in_two_months();
		$subscription = $this->make_subscription( $next );

		ob_start();
		My_Account_Subscriptions::render_card_expiry_notice( $subscription, [ 'change_payment_method' => [ 'url' => 'https://example.test/change' ] ] );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Your card ending in 4242 expires before your next payment on ' . wp_date( wc_date_format(), $next ) . '.', $html );
		$this->assertStringContainsString( '<a class="change_payment_method" href="https://example.test/change">Update payment method <span class="screen-reader-text">', $html );
		$this->assertStringNotContainsString( 'newspack-ui__button', $html );
	}

	/**
	 * Without the change payment method action, the link leads to the saved payment methods instead.
	 */
	public function test_page_notice_falls_back_to_payment_methods() {
		$this->save_card( gmdate( 'm' ), gmdate( 'Y' ) );
		add_filter(
			'newspack_test_wc_account_url',
			function ( $url, $endpoint ) {
				return 'https://example.test/my-account/' . $endpoint;
			},
			10,
			2
		);

		ob_start();
		My_Account_Subscriptions::render_card_expiry_notice( $this->make_subscription( $this->renewal_in_two_months() ), [] );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'href="https://example.test/my-account/payment-methods"', $html );
		$this->assertStringNotContainsString( 'change_payment_method', $html );
	}

	/**
	 * A recurring donation keeps donation wording, and an expired card says so.
	 */
	public function test_page_notice_for_an_expired_card_on_a_donation() {
		global $products_database;
		$product_id = self::factory()->post->create();
		update_post_meta( $product_id, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		$products_database[ $product_id ] = new WC_Product( [ 'id' => $product_id ] );

		$this->save_card( '01', (string) ( (int) gmdate( 'Y' ) - 1 ) );
		$next         = $this->renewal_in_two_months();
		$subscription = $this->make_subscription(
			$next,
			[
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'items'            => [ 1 => new WC_Order_Item_Product( [ 'product_id' => $product_id ] ) ],
			]
		);

		ob_start();
		My_Account_Subscriptions::render_card_expiry_notice( $subscription, [] );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Your card ending in 4242 has expired. Update it before your next donation on ' . wp_date( wc_date_format(), $next ) . '.', $html );
	}

	/**
	 * A card in the list looks up the subscription's renewal card once for its notice.
	 */
	public function test_card_in_the_list_looks_up_the_renewal_card_once() {
		$this->save_card( gmdate( 'm' ), gmdate( 'Y' ) );
		$subscription = $this->make_subscription( $this->renewal_in_two_months() );

		ob_start();
		My_Account_Subscriptions::render_card(
			[
				'subscription' => $subscription,
				'title'        => 'Digital Subscription',
				'action_label' => 'Manage subscription',
			]
		);
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Your card expires before your next payment.', $html );
		$this->assertStringContainsString( 'Active', $html );
		$this->assertSame( 1, $subscription->source_reads );
	}

	/**
	 * The card in the list carries the notice beside its Active status, and the notice goes once the card is replaced.
	 */
	public function test_card_notice_goes_once_the_card_is_updated() {
		$this->save_card( gmdate( 'm' ), gmdate( 'Y' ) );
		$this->save_card( '08', (string) ( (int) gmdate( 'Y' ) + 3 ), 'pm_new' );
		add_filter(
			'wcs_view_subscription_actions',
			function ( $actions ) {
				$actions['change_payment_method'] = [ 'url' => 'https://example.test/change' ];
				return $actions;
			}
		);
		$subscription = $this->make_subscription( $this->renewal_in_two_months() );
		$card_args    = [
			'subscription' => $subscription,
			'title'        => 'Digital Subscription',
			'action_label' => 'Manage subscription',
		];

		ob_start();
		My_Account_Subscriptions::render_card( $card_args );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'newspack-my-account__subscription-card__notice', $html );
		$this->assertStringContainsString( 'Your card expires before your next payment.', $html );
		$this->assertStringContainsString( '<a class="change_payment_method" href="https://example.test/change">Update payment method <span class="screen-reader-text">Digital Subscription</span></a>', $html );
		$this->assertStringContainsString( 'Active', $html );
		$this->assertStringNotContainsString( 'newspack-ui__badge--warning', $html );

		$subscription->update_meta_data( '_stripe_source_id', 'pm_new' );

		ob_start();
		My_Account_Subscriptions::render_card( $card_args );
		$html = ob_get_clean();
		$this->assertStringNotContainsString( 'newspack-my-account__subscription-card__notice', $html );
		$this->assertStringContainsString( 'Active', $html );
	}
}
