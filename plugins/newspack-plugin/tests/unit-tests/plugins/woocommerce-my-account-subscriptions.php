<?php
/**
 * Tests for the My Account Subscriptions page and the notices on a subscription's page and card.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account_Donations;
use Newspack\My_Account_Subscriptions;
use Newspack\My_Account_UI_V1;
use Newspack\WooCommerce_Products;

require_once __DIR__ . '/../../mocks/wc-mocks.php';
require_once __DIR__ . '/../../mocks/wc-my-account.php';
require_once __DIR__ . '/../../mocks/wcs-gifting-mock.php';

/**
 * Test the Subscriptions page lists and the cancellation notice.
 *
 * @group My_Account_Subscriptions
 */
class Newspack_Test_My_Account_Subscriptions extends WP_UnitTestCase {

	/**
	 * Monthly donation product ID.
	 */
	const DONATION_MONTHLY = 9201;

	/**
	 * Subscription product ID.
	 */
	const DIGITAL = 9202;

	/**
	 * Next mock subscription ID.
	 *
	 * @var int
	 */
	private $next_subscription_id = 9600;

	/**
	 * Set up products.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $orders_database, $products_database;
		$subscriptions_database = [];
		$orders_database        = [];
		$products_database      = [];
		foreach ( [ self::DONATION_MONTHLY, self::DIGITAL ] as $product_id ) {
			wc_create_mock_product(
				[
					'id'   => $product_id,
					'name' => 'Product ' . $product_id,
				]
			);
		}
		update_post_meta( self::DONATION_MONTHLY, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		update_option( 'date_format', 'F j, Y' );
		WCS_Gifting::$recipients = [];
		My_Account_Donations::reset_cache();
		My_Account_Subscriptions::reset_cache();
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		WCS_Gifting::$recipients = [];
		remove_filter( 'wcs_get_users_subscriptions', [ $this, 'list_gifts_for_recipient' ], 10 );
		My_Account_Donations::reset_cache();
		My_Account_Subscriptions::reset_cache();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * A reader, signed in.
	 *
	 * @return int User ID.
	 */
	private function sign_in_reader(): int {
		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $user_id );
		return $user_id;
	}

	/**
	 * Assert a notice takes the severity of the subscription's status badge.
	 *
	 * @param WC_Subscription $subscription Subscription.
	 * @param string          $notice       Notice markup.
	 */
	private function assert_notice_matches_badge( WC_Subscription $subscription, string $notice ): void {
		$modifier = My_Account_UI_V1::get_subscription_status_modifier( $subscription );
		if ( $modifier ) {
			$this->assertStringContainsString( 'newspack-ui__notice--' . $modifier, $notice );
		} else {
			$this->assertStringNotContainsString( 'newspack-ui__notice--', $notice );
		}
	}

	/**
	 * Create a subscription.
	 *
	 * @param int    $user_id    Customer.
	 * @param int    $product_id Product.
	 * @param string $status     Status.
	 * @param array  $times      Subscription times by type.
	 * @param array  $extra      More subscription data, such as related orders.
	 * @return WC_Subscription
	 */
	private function make_subscription( int $user_id, int $product_id, string $status, array $times = [], array $extra = [] ): WC_Subscription {
		return wcs_create_subscription(
			$extra + [
				'id'                      => $this->next_subscription_id++,
				'customer_id'             => $user_id,
				'status'                  => $status,
				'total'                   => 12,
				'billing_period'          => 'month',
				'billing_interval'        => 1,
				'requires_manual_renewal' => true,
				'times'                   => $times,
				'items'                   => [
					new WC_Order_Item_Product(
						[
							'product_id' => $product_id,
							'name'       => 'Digital Subscription',
						]
					),
				],
			]
		);
	}

	/**
	 * Subscriptions in progress are current, ended ones are previous with the most
	 * recently ended first, and recurring donations are left out of both.
	 */
	public function test_lists_current_and_previous_subscriptions_without_donations() {
		$user_id        = $this->sign_in_reader();
		$active         = $this->make_subscription( $user_id, self::DIGITAL, 'active' );
		$on_hold        = $this->make_subscription( $user_id, self::DIGITAL, 'on-hold' );
		$pending_cancel = $this->make_subscription( $user_id, self::DIGITAL, 'pending-cancel', [ 'end' => time() + DAY_IN_SECONDS ] );
		$expired        = $this->make_subscription( $user_id, self::DIGITAL, 'expired', [ 'end' => strtotime( '2026-02-01 10:00:00 UTC' ) ] );
		$cancelled      = $this->make_subscription( $user_id, self::DIGITAL, 'cancelled', [ 'cancelled' => strtotime( '2026-05-01 10:00:00 UTC' ) ] );
		$this->make_subscription( $user_id, self::DONATION_MONTHLY, 'active' );
		$this->make_subscription( $user_id, self::DONATION_MONTHLY, 'cancelled' );

		$listed = My_Account_Subscriptions::get_listed_subscriptions( $user_id );

		$this->assertSame( [ $active, $on_hold, $pending_cancel ], $listed['current'] );
		$this->assertSame( [ $cancelled, $expired ], $listed['previous'] );
	}

	/**
	 * The page shows current subscriptions as cards with their next payment, and
	 * previous ones in a table with the day they ended.
	 */
	public function test_renders_cards_then_previous_subscriptions() {
		$user_id = $this->sign_in_reader();
		$this->make_subscription( $user_id, self::DIGITAL, 'active', [ 'next_payment' => strtotime( '2027-01-15 10:00:00 UTC' ) ] );
		$this->make_subscription( $user_id, self::DIGITAL, 'expired', [ 'end' => strtotime( '2026-02-01 10:00:00 UTC' ) ] );
		$this->make_subscription( $user_id, self::DONATION_MONTHLY, 'active' );

		ob_start();
		wc_get_template( 'myaccount/my-subscriptions.php', [ 'current_page' => 1 ] );
		$output = ob_get_clean();

		$this->assertSame( 1, substr_count( $output, 'newspack-my-account__subscription-card"' ) );
		$this->assertStringContainsString( '<h2>Current subscriptions</h2>', $output );
		$this->assertStringContainsString( 'Next payment: January 15, 2027', $output );
		$this->assertStringContainsString( 'Manage subscription', $output );
		$this->assertStringContainsString( '<h2>Previous subscriptions</h2>', $output );
		$this->assertStringContainsString( 'February 1, 2026', $output );
		$this->assertStringNotContainsString( 'have any active subscriptions', $output );
	}

	/**
	 * A canceled subscription that is still active shows the day it ends on its card.
	 */
	public function test_pending_cancel_card_shows_end_date() {
		$user_id = $this->sign_in_reader();
		$this->make_subscription( $user_id, self::DIGITAL, 'pending-cancel', [ 'end' => strtotime( '2030-03-16 10:00:00 UTC' ) ] );

		ob_start();
		wc_get_template( 'myaccount/my-subscriptions.php', [ 'current_page' => 1 ] );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Ends: March 16, 2030', $output );
		$this->assertStringNotContainsString( 'Next payment:', $output );
	}

	/**
	 * List each gift under its recipient, as Gifting does.
	 *
	 * @param array $subscriptions Subscriptions keyed by ID.
	 * @param int   $user_id       User ID.
	 * @return array
	 */
	public function list_gifts_for_recipient( $subscriptions, $user_id ): array {
		foreach ( WCS_Gifting::$recipients as $subscription_id => $recipient_id ) {
			if ( (int) $recipient_id === (int) $user_id ) {
				$subscriptions[ $subscription_id ] = wcs_get_subscription( $subscription_id );
			}
		}
		return $subscriptions;
	}

	/**
	 * Render the Subscriptions page as a reader.
	 *
	 * @param int $user_id Reader.
	 * @return string
	 */
	private function render_page_as( int $user_id ): string {
		wp_set_current_user( $user_id );
		My_Account_Donations::reset_cache();
		ob_start();
		wc_get_template( 'myaccount/my-subscriptions.php', [ 'current_page' => 1 ] );
		return ob_get_clean();
	}

	/**
	 * A gift recipient sees the gifted subscription without the buyer's price, which the
	 * buyer still sees on their own card. Neither sees a payment method on the card.
	 */
	public function test_gift_recipient_does_not_see_buyer_billing() {
		$buyer     = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$recipient = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$gift      = wcs_create_subscription(
			[
				'id'                   => $this->next_subscription_id++,
				'customer_id'          => $buyer,
				'status'               => 'active',
				'total'                => 45,
				'billing_period'       => 'month',
				'billing_interval'     => 1,
				'payment_method_title' => 'Visa ending in 4242',
				'times'                => [ 'next_payment' => strtotime( '2030-01-15 10:00:00 UTC' ) ],
				'items'                => [
					new WC_Order_Item_Product(
						[
							'product_id' => self::DIGITAL,
							'name'       => 'Digital Subscription',
						]
					),
				],
			]
		);
		WCS_Gifting::$recipients[ $gift->get_id() ] = $recipient;
		add_filter( 'wcs_get_users_subscriptions', [ $this, 'list_gifts_for_recipient' ], 10, 2 );

		$recipient_page = $this->render_page_as( $recipient );
		$buyer_page     = $this->render_page_as( $buyer );

		$this->assertStringContainsString( 'Digital Subscription', $recipient_page );
		$this->assertStringNotContainsString( '$45.00', $recipient_page );
		$this->assertStringNotContainsString( 'Visa ending in 4242', $recipient_page );
		$this->assertStringNotContainsString( 'Next payment:', $recipient_page );
		$this->assertStringContainsString( '$45.00', $buyer_page );
		$this->assertStringNotContainsString( 'Visa ending in 4242', $buyer_page );
		$this->assertStringContainsString( 'Next payment: January 15, 2030', $buyer_page );
	}

	/**
	 * Buttons other plugins add through `woocommerce_my_subscriptions_actions` show on
	 * cards and in the previous subscriptions table.
	 */
	public function test_subscription_actions_hook_fires_on_cards_and_rows() {
		$user_id = $this->sign_in_reader();
		$this->make_subscription( $user_id, self::DIGITAL, 'active' );
		$this->make_subscription( $user_id, self::DIGITAL, 'expired', [ 'end' => strtotime( '2026-02-01 10:00:00 UTC' ) ] );
		$button = function ( $subscription ) {
			printf( '<a class="button partner-action" href="#">Partner %d</a>', (int) $subscription->get_id() );
		};
		add_action( 'woocommerce_my_subscriptions_actions', $button );

		ob_start();
		wc_get_template( 'myaccount/my-subscriptions.php', [ 'current_page' => 1 ] );
		$output = ob_get_clean();
		remove_action( 'woocommerce_my_subscriptions_actions', $button );

		$this->assertSame( 2, substr_count( $output, 'partner-action' ) );
		$this->assertStringContainsString( 'newspack-my-account__subscription-card__actions', $output );
		$this->assertStringContainsString( 'woocommerce-orders-table__cell-order-actions', $output );
	}

	/**
	 * A previous subscription with neither an end nor a canceled date leaves the Ended
	 * cell empty, though it still sorts by when it last took a payment.
	 */
	public function test_ended_cell_is_empty_without_an_end_date() {
		$user_id = $this->sign_in_reader();
		$this->make_subscription( $user_id, self::DIGITAL, 'expired', [ 'start' => strtotime( '2026-02-03 10:00:00 UTC' ) ] );

		ob_start();
		wc_get_template( 'myaccount/my-subscriptions.php', [ 'current_page' => 1 ] );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'woocommerce-orders-table__cell-order-date newspack-my-account__cell--empty', $output );
		$this->assertStringNotContainsString( 'February 3, 2026', $output );
	}

	/**
	 * Previous subscriptions paginate, and current ones stay on the first page.
	 */
	public function test_previous_subscriptions_paginate() {
		$user_id  = $this->sign_in_reader();
		$per_page = get_option( 'posts_per_page' );
		update_option( 'posts_per_page', 1 );
		$this->make_subscription( $user_id, self::DIGITAL, 'active' );
		$this->make_subscription( $user_id, self::DIGITAL, 'expired', [ 'end' => strtotime( '2026-02-01 10:00:00 UTC' ) ] );
		$this->make_subscription( $user_id, self::DIGITAL, 'expired', [ 'end' => strtotime( '2026-01-01 10:00:00 UTC' ) ] );

		$first  = My_Account_Subscriptions::get_page( $user_id, 1 );
		$second = My_Account_Subscriptions::get_page( $user_id, '2' );
		update_option( 'posts_per_page', $per_page );

		$this->assertCount( 1, $first['current'] );
		$this->assertCount( 1, $first['previous'] );
		$this->assertSame( 2, $first['max_num_pages'] );
		$this->assertSame( [], $second['current'] );
		$this->assertSame( strtotime( '2026-01-01 10:00:00 UTC' ), My_Account_Subscriptions::get_end_timestamp( $second['previous'][0] ) );
	}

	/**
	 * The notice shows only on a canceled subscription or donation that is still
	 * active until a future end date.
	 */
	public function test_cancellation_notice_condition() {
		$user_id = $this->sign_in_reader();
		$future  = time() + 5 * DAY_IN_SECONDS;

		$this->assertTrue( My_Account_Subscriptions::shows_cancellation_notice( $this->make_subscription( $user_id, self::DIGITAL, 'pending-cancel', [ 'end' => $future ] ) ) );
		$this->assertTrue( My_Account_Subscriptions::shows_cancellation_notice( $this->make_subscription( $user_id, self::DONATION_MONTHLY, 'pending-cancel', [ 'end' => $future ] ) ) );
		$this->assertFalse( My_Account_Subscriptions::shows_cancellation_notice( $this->make_subscription( $user_id, self::DIGITAL, 'pending-cancel', [ 'end' => time() - DAY_IN_SECONDS ] ) ) );
		$this->assertFalse( My_Account_Subscriptions::shows_cancellation_notice( $this->make_subscription( $user_id, self::DIGITAL, 'active', [ 'end' => $future ] ) ) );
		$this->assertFalse( My_Account_Subscriptions::shows_cancellation_notice( $this->make_subscription( $user_id, self::DIGITAL, 'cancelled', [ 'end' => $future ] ) ) );
	}

	/**
	 * A canceled monthly donation names when it ends and that no more payments are
	 * taken, and offers Keep donation; its card names the end date.
	 */
	public function test_pending_cancel_donation_notice_and_card() {
		$user_id    = $this->sign_in_reader();
		$end        = strtotime( '2030-12-27 10:00:00 UTC' );
		$donation   = $this->make_subscription( $user_id, self::DONATION_MONTHLY, 'pending-cancel', [ 'end' => $end ] );
		$reactivate = [
			'reactivate' => [
				'url'  => 'https://example.test/?change_subscription_to=active',
				'name' => 'Reactivate',
			],
		];

		ob_start();
		My_Account_Subscriptions::render_cancellation_notice( $donation, $reactivate );
		$notice = ob_get_clean();
		ob_start();
		My_Account_Donations::render_endpoint( 1 );
		$page = ob_get_clean();

		$this->assert_notice_matches_badge( $donation, $notice );
		$this->assertStringNotContainsString( 'newspack-ui__notice--warning', $notice );
		$this->assertStringContainsString( 'Your monthly donation ends on December 27, 2030. We won&#039;t take any more payments.', $notice );
		$this->assertStringContainsString( 'href="https://example.test/?change_subscription_to=active"', $notice );
		$this->assertStringContainsString( '>Keep donation</a>', $notice );
		$this->assertStringNotContainsString( 'This subscription is canceled', $notice );
		$this->assertStringContainsString( 'Ends: December 27, 2030', $page );
	}

	/**
	 * Render a subscription's header with the reader's actions.
	 *
	 * @param WC_Subscription $subscription Subscription.
	 * @param array           $actions      Actions, keyed by action.
	 * @return string
	 */
	private function render_header( WC_Subscription $subscription, array $actions ): string {
		// The tiers modal registry is static, so a switch link printed here would leave a modal behind for other tests.
		$cache_switch_link = [ Newspack\Subscriptions_Tiers::class, 'cache_switch_subscription_link_data' ];
		$priority          = has_filter( 'woocommerce_subscriptions_switch_link_text', $cache_switch_link );
		if ( false !== $priority ) {
			remove_filter( 'woocommerce_subscriptions_switch_link_text', $cache_switch_link, $priority );
		}
		ob_start();
		load_template(
			dirname( __DIR__, 3 ) . '/includes/plugins/woocommerce/my-account/templates/v1/subscription-header.php',
			false,
			[
				'actions'      => $actions,
				'subscription' => $subscription,
			]
		);
		$html = ob_get_clean();
		if ( false !== $priority ) {
			add_filter( 'woocommerce_subscriptions_switch_link_text', $cache_switch_link, $priority, 4 );
		}
		return $html;
	}

	/**
	 * A canceled donation's header offers no edit, which would also restart it, and
	 * leaves out the actions wrapper once Keep donation moves into the notice; an active
	 * donation keeps its edit control.
	 */
	public function test_pending_cancel_donation_header_has_no_edit_and_no_empty_actions() {
		$user_id    = $this->sign_in_reader();
		$reactivate = [
			'reactivate' => [
				'url'  => 'https://example.test/?change_subscription_to=active',
				'name' => 'Reactivate',
			],
		];
		$canceled   = $this->make_subscription( $user_id, self::DONATION_MONTHLY, 'pending-cancel', [ 'end' => strtotime( '2030-12-27 10:00:00 UTC' ) ] );
		$active     = $this->make_subscription( $user_id, self::DONATION_MONTHLY, 'active' );

		$canceled_header = $this->render_header( $canceled, $reactivate );
		$active_header   = $this->render_header( $active, [] );

		$this->assertStringNotContainsString( 'wcs-switch-link', $canceled_header );
		$this->assertStringNotContainsString( 'newspack-my-account__subscription--actions', $canceled_header );
		$this->assertStringContainsString( '>Keep donation</a>', $canceled_header );
		$this->assertStringContainsString( 'wcs-switch-link', $active_header );
		$this->assertStringContainsString( 'newspack-my-account__subscription--actions', $active_header );
	}

	/**
	 * An on-hold subscription whose renewal payment failed.
	 *
	 * @param int    $user_id        Customer.
	 * @param int    $product_id     Product.
	 * @param string $renewal_status Status of the renewal order.
	 * @return WC_Subscription
	 */
	private function make_failed_renewal_subscription( int $user_id, int $product_id, string $renewal_status = 'failed' ): WC_Subscription {
		$renewal = new WC_Order(
			[
				'status'       => $renewal_status,
				'total'        => 250,
				'currency'     => 'USD',
				'date_created' => '2026-12-07 15:00:00',
			]
		);
		return $this->make_subscription( $user_id, $product_id, 'on-hold', [], [ 'related_orders' => [ 'renewal' => [ $renewal ] ] ] );
	}

	/**
	 * The failed payment carries the renewal order's amount, date and pay URL, for the
	 * reader who pays for the subscription only.
	 */
	public function test_failed_payment_data() {
		$user_id      = $this->sign_in_reader();
		$subscription = $this->make_failed_renewal_subscription( $user_id, self::DIGITAL );
		$renewal      = $subscription->get_last_order( 'all', [ 'renewal' ] );

		$payment = My_Account_Subscriptions::get_failed_payment( $subscription, $user_id );

		$this->assertSame( $renewal->get_id(), $payment['order_id'] );
		$this->assertSame( '$250.00', $payment['amount'] );
		$this->assertSame( strtotime( '2026-12-07 15:00:00 UTC' ), $payment['date'] );
		$this->assertSame( $renewal->get_checkout_payment_url(), $payment['pay_url'] );
		$this->assertTrue( $payment['attempted'] );
		$this->assertNull( My_Account_Subscriptions::get_failed_payment( $subscription, $this->factory->user->create() ) );
		$this->assertNull( My_Account_Subscriptions::get_failed_payment( $this->make_failed_renewal_subscription( $user_id, self::DIGITAL, 'completed' ), $user_id ) );
		$this->assertNull( My_Account_Subscriptions::get_failed_payment( $this->make_subscription( $user_id, self::DIGITAL, 'active' ), $user_id ) );
	}

	/**
	 * A reader who already holds another active subscription of the product isn't
	 * asked to pay for the one on hold.
	 */
	public function test_no_failed_payment_with_replacement_access() {
		$user_id      = $this->sign_in_reader();
		$subscription = $this->make_failed_renewal_subscription( $user_id, self::DIGITAL );
		$this->assertNotNull( My_Account_Subscriptions::get_failed_payment( $subscription, $user_id ) );

		$this->make_subscription( $user_id, self::DIGITAL, 'active' );
		My_Account_Donations::reset_cache();

		$this->assertNull( My_Account_Subscriptions::get_failed_payment( $subscription, $user_id ) );
		ob_start();
		My_Account_Subscriptions::render_payment_failed_notice( $subscription, [] );
		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * The failed-payment notice names the amount, the date and what paying restores,
	 * with a button to pay. It takes the same severity as the "Payment failed" badge.
	 */
	public function test_payment_failed_notice() {
		$user_id      = $this->sign_in_reader();
		$subscription = $this->make_failed_renewal_subscription( $user_id, self::DIGITAL );
		$pay_url      = esc_url( $subscription->get_last_order( 'all', [ 'renewal' ] )->get_checkout_payment_url() );

		ob_start();
		My_Account_Subscriptions::render_payment_failed_notice( $subscription, [] );
		$notice = ob_get_clean();
		ob_start();
		My_Account_Subscriptions::render_payment_failed_notice( $this->make_failed_renewal_subscription( $user_id, self::DONATION_MONTHLY ), [] );
		$donation = ob_get_clean();

		$this->assert_notice_matches_badge( $subscription, $notice );
		$this->assertStringContainsString( 'We couldn&#039;t take your $250.00 payment on December 7, 2026. Pay it to restart your subscription.', $notice );
		$this->assertStringContainsString( 'href="' . $pay_url . '"', $notice );
		$this->assertStringContainsString( 'data-action="subscription_renewal"', $notice );
		$this->assertStringContainsString( '>Pay $250.00</a>', $notice );
		$this->assertSame( 1, substr_count( $notice, '<a ' ) );
		$this->assertStringContainsString( 'We couldn&#039;t take your $250.00 donation on December 7, 2026. Pay it to restart your monthly donation.', $donation );
		$this->assertStringContainsString( 'data-action="donation_renewal"', $donation );
	}

	/**
	 * A renewal that falls due without a charge being tried, as with a manual renewal,
	 * says the payment was due rather than that it couldn't be taken.
	 */
	public function test_payment_due_notice_without_a_declined_charge() {
		$user_id      = $this->sign_in_reader();
		$subscription = $this->make_failed_renewal_subscription( $user_id, self::DIGITAL, 'pending' );
		$donation     = $this->make_failed_renewal_subscription( $user_id, self::DONATION_MONTHLY, 'pending' );

		ob_start();
		My_Account_Subscriptions::render_payment_failed_notice( $subscription, [] );
		$notice = ob_get_clean();
		ob_start();
		My_Account_Subscriptions::render_payment_failed_notice( $donation, [] );
		$donation_notice = ob_get_clean();

		$this->assertFalse( My_Account_Subscriptions::get_failed_payment( $subscription, $user_id )['attempted'] );
		$this->assertSame( 'Payment due', My_Account_UI_V1::get_subscription_status_label( $subscription ) );
		$this->assertStringContainsString( 'Your $250.00 payment was due on December 7, 2026. Pay it to restart your subscription.', $notice );
		$this->assertStringNotContainsString( 'couldn&#039;t take', $notice );
		$this->assertStringContainsString( '>Pay $250.00</a>', $notice );
		$this->assertStringContainsString( 'Your $250.00 donation was due on December 7, 2026. Pay it to restart your monthly donation.', $donation_notice );

		$retried = $subscription->get_last_order( 'all', [ 'renewal' ] );
		WCS_Retry_Manager::$mock_retry_counts[ $retried->get_id() ] = 1;
		$retries   = 'no';
		$set_retry = function () use ( &$retries ) {
			return $retries;
		};
		add_filter( 'option_woocommerce_subscriptions_enable_retry', $set_retry, PHP_INT_MAX );
		add_filter( 'default_option_woocommerce_subscriptions_enable_retry', $set_retry, PHP_INT_MAX );
		$retries_off = My_Account_Subscriptions::get_failed_payment( $subscription, $user_id );
		$retries     = 'yes';
		$retries_on  = My_Account_Subscriptions::get_failed_payment( $subscription, $user_id );
		remove_filter( 'option_woocommerce_subscriptions_enable_retry', $set_retry, PHP_INT_MAX );
		remove_filter( 'default_option_woocommerce_subscriptions_enable_retry', $set_retry, PHP_INT_MAX );
		WCS_Retry_Manager::$mock_retry_counts = [];
		$this->assertFalse( $retries_off['attempted'], 'With retries off, the retry store is not read.' );
		$this->assertTrue( $retries_on['attempted'], 'A pending renewal with a scheduled retry had its charge declined.' );
	}

	/**
	 * A failed donation's card carries the notice, and its Pay button names the card
	 * for screen reader users.
	 */
	public function test_failed_donation_card_names_its_pay_button() {
		$user_id = $this->sign_in_reader();
		$this->make_failed_renewal_subscription( $user_id, self::DONATION_MONTHLY );

		ob_start();
		My_Account_Donations::render_endpoint( 1 );
		$page = ob_get_clean();

		$this->assertStringContainsString( 'newspack-my-account__subscription-card__notice', $page );
		$this->assertStringContainsString( '>Pay $250.00 <span class="screen-reader-text">$12.00</span></a>', $page );
	}

	/**
	 * The billing history drops its Pay now link for the order the notice offers to pay.
	 */
	public function test_billing_history_leaves_payment_to_the_notice() {
		$user_id      = $this->sign_in_reader();
		$subscription = $this->make_failed_renewal_subscription( $user_id, self::DIGITAL );
		$renewal      = $subscription->get_last_order( 'all', [ 'renewal' ] );
		$other        = new WC_Order(
			[
				'status' => 'pending',
				'total'  => 5,
			]
		);

		$subscription_orders = [ $renewal->get_id(), $other->get_id() ];
		$page                = 1;
		$max_num_pages       = 1;

		ob_start();
		include dirname( __DIR__, 3 ) . '/includes/plugins/woocommerce/my-account/templates/v1/related-orders.php';
		$table = ob_get_clean();

		$this->assertSame( 1, substr_count( $table, '>Pay now</a>' ) );
		$this->assertStringContainsString( 'for order #' . $other->get_order_number(), $table );
		$this->assertStringNotContainsString( 'for order #' . $renewal->get_order_number() . '"', $table );
	}

	/**
	 * An expired subscription whose newest order is an unpaid renewal ended because the
	 * payment didn't go through; one that ended any other way did not.
	 */
	public function test_ended_after_failed_payment() {
		$user_id = $this->sign_in_reader();
		$make    = function ( string $status, array $orders ) use ( $user_id ) {
			return $this->make_subscription( $user_id, self::DIGITAL, $status, [ 'end' => strtotime( '2026-12-07 10:00:00 UTC' ) ], [ 'related_orders' => $orders ] );
		};
		$order   = fn( string $status ) => new WC_Order(
			[
				'status' => $status,
				'total'  => 250,
			]
		);

		$after_failure  = [
			'parent'  => [ $order( 'completed' ) ],
			'renewal' => [ $order( 'failed' ) ],
		];
		$paid_after_it  = [
			'renewal' => [ $order( 'failed' ) ],
			'switch'  => [ $order( 'completed' ) ],
		];
		$unpaid_invoice = [ 'renewal' => [ $order( 'pending' ) ] ];

		$this->assertTrue( My_Account_Subscriptions::ended_after_failed_payment( $make( 'expired', $after_failure ) ) );
		$this->assertTrue( My_Account_Subscriptions::ended_after_failed_payment( $make( 'expired', $unpaid_invoice ) ) );
		$this->assertFalse( My_Account_Subscriptions::ended_after_failed_payment( $make( 'expired', [ 'parent' => [ $order( 'completed' ) ] ] ) ), 'Expired at its end date.' );
		$this->assertFalse( My_Account_Subscriptions::ended_after_failed_payment( $make( 'expired', [ 'renewal' => [ $order( 'completed' ) ] ] ) ), 'Last renewal paid.' );
		$this->assertFalse( My_Account_Subscriptions::ended_after_failed_payment( $make( 'expired', $paid_after_it ) ), 'Paid after the failure.' );
		$this->assertFalse( My_Account_Subscriptions::ended_after_failed_payment( $make( 'cancelled', $after_failure ) ), 'Canceled by the reader or the publisher.' );
		$this->assertFalse( My_Account_Subscriptions::ended_after_failed_payment( $make( 'on-hold', $after_failure ) ), 'Not ended yet.' );
	}

	/**
	 * The ended notice names the cause and the date, and offers to subscribe again. It
	 * takes the severity of the "Expired" badge.
	 */
	public function test_ended_notice() {
		$user_id      = $this->sign_in_reader();
		$failed       = new WC_Order(
			[
				'status' => 'failed',
				'total'  => 250,
			]
		);
		$subscription = $this->make_subscription( $user_id, self::DIGITAL, 'expired', [ 'end' => strtotime( '2026-12-07 10:00:00 UTC' ) ], [ 'related_orders' => [ 'renewal' => [ $failed ] ] ] );
		$resubscribe  = [
			'resubscribe' => [
				'url'  => 'https://example.test/?resubscribe=1',
				'name' => 'Resubscribe',
			],
		];

		ob_start();
		My_Account_Subscriptions::render_ended_notice( $subscription, $resubscribe );
		$notice = ob_get_clean();

		$this->assert_notice_matches_badge( $subscription, $notice );
		$this->assertStringContainsString( 'This subscription ended on December 7, 2026 because the payment didn&#039;t go through.', $notice );
		$this->assertStringContainsString( 'href="https://example.test/?resubscribe=1"', $notice );
		$this->assertStringContainsString( '>Subscribe again</a>', $notice );
	}

	/**
	 * A donor whose only recurring donation ended after a failed payment sees it as a
	 * card with Restart donation, not the empty state.
	 */
	public function test_donations_page_leads_with_donation_ended_after_failed_payment() {
		$user_id     = $this->sign_in_reader();
		$failed      = new WC_Order(
			[
				'status' => 'failed',
				'total'  => 12,
			]
		);
		$this->make_subscription( $user_id, self::DONATION_MONTHLY, 'expired', [ 'end' => strtotime( '2026-12-07 10:00:00 UTC' ) ], [ 'related_orders' => [ 'renewal' => [ $failed ] ] ] );
		$resubscribe = function ( $actions ) {
			$actions['resubscribe'] = [
				'url'  => 'https://example.test/?resubscribe=1',
				'name' => 'Resubscribe',
			];
			return $actions;
		};
		add_filter( 'wcs_view_subscription_actions', $resubscribe );

		ob_start();
		My_Account_Donations::render_endpoint( 1 );
		$page = ob_get_clean();
		remove_filter( 'wcs_view_subscription_actions', $resubscribe );

		$this->assertSame( 1, substr_count( $page, 'newspack-my-account__subscription-card"' ) );
		$this->assertStringContainsString( 'This donation ended on December 7, 2026 because the payment didn&#039;t go through.', $page );
		$this->assertStringContainsString( '>Restart donation <span class="screen-reader-text">$12.00</span></a>', $page );
		$this->assertStringContainsString( 'View donation', $page );
		$this->assertStringNotContainsString( '<table', $page );
		$this->assertStringNotContainsString( 'reached the end of your donations', $page );
	}

	/**
	 * A reader who already holds another active subscription of the product is told why
	 * the old one ended, but isn't offered to subscribe again or led to it.
	 */
	public function test_no_subscribe_again_with_replacement_access() {
		$user_id     = $this->sign_in_reader();
		$failed      = new WC_Order(
			[
				'status' => 'failed',
				'total'  => 250,
			]
		);
		$ended       = $this->make_subscription( $user_id, self::DIGITAL, 'expired', [ 'end' => strtotime( '2026-12-07 10:00:00 UTC' ) ], [ 'related_orders' => [ 'renewal' => [ $failed ] ] ] );
		$resubscribe = [
			'resubscribe' => [
				'url'  => 'https://example.test/?resubscribe=1',
				'name' => 'Resubscribe',
			],
		];
		$offer       = fn( $actions ) => $actions + $resubscribe;
		add_filter( 'wcs_view_subscription_actions', $offer );
		$this->assertSame( $ended, My_Account_Subscriptions::get_lead_ended_subscription( [ $ended ], $user_id ) );

		$this->make_subscription( $user_id, self::DIGITAL, 'active' );
		My_Account_Donations::reset_cache();
		ob_start();
		My_Account_Subscriptions::render_ended_notice( $ended, $resubscribe );
		$notice = ob_get_clean();
		$lead   = My_Account_Subscriptions::get_lead_ended_subscription( [ $ended ], $user_id );
		remove_filter( 'wcs_view_subscription_actions', $offer );

		$this->assertStringContainsString( 'This subscription ended on December 7, 2026 because the payment didn&#039;t go through.', $notice );
		$this->assertStringNotContainsString( 'Subscribe again', $notice );
		$this->assertNull( $lead );
	}

	/**
	 * When replacement access hides Subscribe again from the ended notice, the header's
	 * menu keeps resubscribe so the reader can still choose it; otherwise the notice
	 * carries it and the menu leaves it out.
	 */
	public function test_header_keeps_resubscribe_when_the_notice_has_no_button() {
		$user_id     = $this->sign_in_reader();
		$failed      = new WC_Order(
			[
				'status' => 'failed',
				'total'  => 250,
			]
		);
		$ended       = $this->make_subscription( $user_id, self::DIGITAL, 'expired', [ 'end' => strtotime( '2026-12-07 10:00:00 UTC' ) ], [ 'related_orders' => [ 'renewal' => [ $failed ] ] ] );
		$resubscribe = [
			'resubscribe' => [
				'url'  => 'https://example.test/?resubscribe=1',
				'name' => 'Resubscribe',
			],
		];

		$alone = $this->render_header( $ended, $resubscribe );
		$this->make_subscription( $user_id, self::DIGITAL, 'active' );
		My_Account_Donations::reset_cache();
		$replaced = $this->render_header( $ended, $resubscribe );

		$this->assertStringContainsString( '>Subscribe again</a>', $alone );
		$this->assertStringNotContainsString( '>Resubscribe</a>', $alone );
		$this->assertStringNotContainsString( '>Subscribe again</a>', $replaced );
		$this->assertStringContainsString( '>Resubscribe</a>', $replaced );
	}

	/**
	 * Only the reader who paid is told the subscription ended over a failed payment;
	 * a gift recipient sees no notice.
	 */
	public function test_ended_notice_only_for_the_paying_reader() {
		$buyer        = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$recipient    = $this->sign_in_reader();
		$failed       = new WC_Order(
			[
				'status' => 'failed',
				'total'  => 250,
			]
		);
		$subscription = $this->make_subscription( $buyer, self::DIGITAL, 'expired', [ 'end' => strtotime( '2026-12-07 10:00:00 UTC' ) ], [ 'related_orders' => [ 'renewal' => [ $failed ] ] ] );
		WCS_Gifting::$recipients[ $subscription->get_id() ] = $recipient;
		$resubscribe = [
			'resubscribe' => [
				'url'  => 'https://example.test/?resubscribe=1',
				'name' => 'Resubscribe',
			],
		];

		ob_start();
		My_Account_Subscriptions::render_ended_notice( $subscription, $resubscribe );
		$recipient_notice = ob_get_clean();

		$this->assertFalse( My_Account_Subscriptions::shows_ended_notice( $subscription, $recipient ) );
		$this->assertSame( '', $recipient_notice );
		$this->assertSame( '', My_Account_Subscriptions::get_card_notice( $subscription, $recipient ) );
		$this->assertTrue( My_Account_Subscriptions::shows_ended_notice( $subscription, $buyer ) );
	}

	/**
	 * With no current subscription, the page leads with the one that ended after a
	 * failed payment, as a card with Subscribe again, and leaves it out of the table.
	 */
	public function test_list_leads_with_subscription_ended_after_failed_payment() {
		$user_id     = $this->sign_in_reader();
		$failed      = new WC_Order(
			[
				'status' => 'failed',
				'total'  => 250,
			]
		);
		$ended       = $this->make_subscription( $user_id, self::DIGITAL, 'expired', [ 'end' => strtotime( '2026-12-07 10:00:00 UTC' ) ], [ 'related_orders' => [ 'renewal' => [ $failed ] ] ] );
		$older       = $this->make_subscription( $user_id, self::DIGITAL, 'expired', [ 'end' => strtotime( '2026-05-11 10:00:00 UTC' ) ] );
		$resubscribe = function ( $actions, $subscription ) use ( $ended ) {
			if ( $subscription->get_id() === $ended->get_id() ) {
				$actions['resubscribe'] = [
					'url'  => 'https://example.test/?resubscribe=1',
					'name' => 'Resubscribe',
				];
			}
			return $actions;
		};
		add_filter( 'wcs_view_subscription_actions', $resubscribe, 10, 2 );

		ob_start();
		wc_get_template( 'myaccount/my-subscriptions.php', [ 'current_page' => 1 ] );
		$output = ob_get_clean();
		remove_filter( 'wcs_view_subscription_actions', $resubscribe, 10 );

		$this->assertSame( 1, substr_count( $output, 'newspack-my-account__subscription-card"' ) );
		$this->assertStringContainsString( 'This subscription ended on December 7, 2026 because the payment didn&#039;t go through.', $output );
		$this->assertStringContainsString( '>Subscribe again <span class="screen-reader-text">Digital Subscription</span></a>', $output );
		$this->assertStringContainsString( 'woocommerce-orders-table__row--status-expired', $output );
		$this->assertSame( 1, substr_count( $output, 'woocommerce-orders-table__row ' ) );
		$this->assertStringContainsString( 'May 11, 2026', $output );
		$this->assertStringNotContainsString( 'have any active subscriptions', $output );
	}

	/**
	 * A reader whose only subscription ended after a failed payment sees its card, not
	 * the empty state.
	 */
	public function test_lead_card_alone_replaces_the_empty_state() {
		$user_id     = $this->sign_in_reader();
		$failed      = new WC_Order(
			[
				'status' => 'failed',
				'total'  => 250,
			]
		);
		$this->make_subscription( $user_id, self::DIGITAL, 'expired', [ 'end' => strtotime( '2026-12-07 10:00:00 UTC' ) ], [ 'related_orders' => [ 'renewal' => [ $failed ] ] ] );
		$resubscribe = function ( $actions ) {
			$actions['resubscribe'] = [
				'url'  => 'https://example.test/?resubscribe=1',
				'name' => 'Resubscribe',
			];
			return $actions;
		};
		add_filter( 'wcs_view_subscription_actions', $resubscribe );

		ob_start();
		wc_get_template( 'myaccount/my-subscriptions.php', [ 'current_page' => 1 ] );
		$output = ob_get_clean();
		remove_filter( 'wcs_view_subscription_actions', $resubscribe );

		$this->assertSame( 1, substr_count( $output, 'newspack-my-account__subscription-card"' ) );
		$this->assertStringContainsString( '>Subscribe again <span class="screen-reader-text">Digital Subscription</span></a>', $output );
		$this->assertStringNotContainsString( '<table', $output );
		$this->assertStringNotContainsString( 'have any active subscriptions', $output );
	}

	/**
	 * The notice names the end date, and offers the reactivate action only when the
	 * reader has it.
	 */
	public function test_cancellation_notice_offers_reactivate_action() {
		$user_id      = $this->sign_in_reader();
		$end          = strtotime( '2030-03-16 10:00:00 UTC' );
		$subscription = $this->make_subscription( $user_id, self::DIGITAL, 'pending-cancel', [ 'end' => $end ] );
		$reactivate   = [
			'reactivate' => [
				'url'  => 'https://example.test/?change_subscription_to=active',
				'name' => 'Keep subscription',
			],
		];

		ob_start();
		My_Account_Subscriptions::render_cancellation_notice( $subscription, $reactivate );
		$with_action = ob_get_clean();
		ob_start();
		My_Account_Subscriptions::render_cancellation_notice( $subscription, [] );
		$without_action = ob_get_clean();

		$this->assert_notice_matches_badge( $subscription, $with_action );
		$this->assertStringContainsString( 'This subscription is canceled. It stays active until March 16, 2030.', $with_action );
		$this->assertStringContainsString( 'href="https://example.test/?change_subscription_to=active"', $with_action );
		$this->assertStringContainsString( 'Keep subscription', $with_action );
		$this->assertStringContainsString( 'It stays active until March 16, 2030.', $without_action );
		$this->assertStringNotContainsString( '<a ', $without_action );
	}

	/**
	 * A donation's page is titled by how often it renews, not by its product name; any
	 * other subscription keeps its product name.
	 */
	public function test_donation_header_title_is_its_frequency() {
		$user_id  = $this->sign_in_reader();
		$monthly  = $this->make_subscription( $user_id, self::DONATION_MONTHLY, 'active' );
		$yearly   = $this->make_subscription( $user_id, self::DONATION_MONTHLY, 'active', [], [ 'billing_period' => 'year' ] );
		$digital  = $this->make_subscription( $user_id, self::DIGITAL, 'active' );

		$monthly_header = $this->render_header( $monthly, [] );
		$yearly_header  = $this->render_header( $yearly, [] );
		$digital_header = $this->render_header( $digital, [] );

		$this->assertMatchesRegularExpression( '#<h1[^>]*>\s*Monthly donation\s*</h1>#', $monthly_header );
		$this->assertMatchesRegularExpression( '#<h1[^>]*>\s*Yearly donation\s*</h1>#', $yearly_header );
		$this->assertStringNotContainsString( 'Product ' . self::DONATION_MONTHLY, $monthly_header );
		$this->assertMatchesRegularExpression( '#<h1[^>]*>\s*Product ' . self::DIGITAL . '\s*</h1>#', $digital_header );
		$this->assertSame( 'Monthly donation', My_Account_Subscriptions::get_name( $monthly ) );
		$this->assertSame( 'Digital Subscription', My_Account_Subscriptions::get_name( $digital ) );
	}

	/**
	 * The header menu shows "Manage" and names what it manages for screen readers, with the
	 * visible word first so a spoken "Manage" still finds it.
	 */
	public function test_header_menu_shows_manage_and_names_its_object() {
		$user_id = $this->sign_in_reader();
		$cancel  = [
			'cancel' => [
				'url'  => 'https://example.test/?change_subscription_to=cancelled',
				'name' => 'Cancel',
			],
		];
		$donation = $this->make_subscription( $user_id, self::DONATION_MONTHLY, 'active' );
		$digital  = $this->make_subscription( $user_id, self::DIGITAL, 'active' );

		$donation_header = $this->render_header( $donation, $cancel );
		$digital_header  = $this->render_header( $digital, $cancel );

		$this->assertMatchesRegularExpression( '#__dropdown__toggle" aria-expanded="false" aria-label="Manage donation">\s*Manage\s*<svg#', $donation_header );
		$this->assertMatchesRegularExpression( '#__dropdown__toggle" aria-expanded="false" aria-label="Manage subscription">\s*Manage\s*<svg#', $digital_header );
	}

	/**
	 * A manual-renewal donation says the reader gives each time; other subscriptions say they pay each renewal.
	 */
	public function test_manual_renewal_wording_follows_donation_or_subscription() {
		$user_id  = $this->sign_in_reader();
		$donation = $this->make_subscription( $user_id, self::DONATION_MONTHLY, 'active' );
		$digital  = $this->make_subscription( $user_id, self::DIGITAL, 'active' );

		$this->assertSame( 'We email you when each donation is due', My_Account_Subscriptions::get_payment_method_label( $donation, $user_id ) );
		$this->assertSame( 'We email you when each payment is due', My_Account_Subscriptions::get_payment_method_label( $digital, $user_id ) );
	}

	/**
	 * Every status in the Previous subscriptions table is an icon and its label, never a badge.
	 */
	public function test_tables_show_statuses_as_icon_and_text() {
		$user_id = $this->sign_in_reader();
		$this->make_subscription( $user_id, self::DIGITAL, 'expired', [ 'end' => strtotime( '2026-02-01 10:00:00 UTC' ) ] );

		ob_start();
		wc_get_template( 'myaccount/my-subscriptions.php', [ 'current_page' => 1 ] );
		$previous = ob_get_clean();

		$this->assertSame( 1, preg_match( '/<table\b.*?<\/table>/s', $previous, $table ) );
		$this->assertStringContainsString( 'class="newspack-ui__status', $table[0] );
		$this->assertStringNotContainsString( 'newspack-ui__badge', $table[0] );
	}

	/**
	 * The Related subscriptions table WooCommerce Subscriptions prints under order details is unhooked, so it shows on neither the order nor the thank-you page.
	 */
	public function test_related_subscriptions_callback_is_unhooked() {
		$callback = 'WC_Subscriptions_Order::add_subscriptions_to_view_order_templates';
		add_action( 'woocommerce_order_details_after_order_table', $callback, 10, 1 );
		$this->assertNotFalse( has_action( 'woocommerce_order_details_after_order_table', $callback ) );

		My_Account_UI_V1::remove_related_subscriptions();

		$this->assertFalse( has_action( 'woocommerce_order_details_after_order_table', $callback ) );
	}
}
