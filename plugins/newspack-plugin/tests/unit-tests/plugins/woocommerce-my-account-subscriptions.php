<?php
/**
 * Tests for the My Account Subscriptions page and the notice on a canceled subscription's page.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account_Donations;
use Newspack\My_Account_Subscriptions;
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
	 * Create a subscription.
	 *
	 * @param int    $user_id    Customer.
	 * @param int    $product_id Product.
	 * @param string $status     Status.
	 * @param array  $times      Subscription times by type.
	 * @return WC_Subscription
	 */
	private function make_subscription( int $user_id, int $product_id, string $status, array $times = [] ): WC_Subscription {
		return wcs_create_subscription(
			[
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
		$this->assertStringNotContainsString( 'You have no active subscriptions', $output );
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
	 * A gift recipient sees the gifted subscription without the buyer's price and
	 * payment method, which the buyer still sees on their own card.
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
		$this->assertStringContainsString( 'Visa ending in 4242', $buyer_page );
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
	 * The notice shows only on a canceled subscription that is still active until a
	 * future end date, and never on a recurring donation.
	 */
	public function test_cancellation_notice_condition() {
		$user_id = $this->sign_in_reader();
		$future  = time() + 5 * DAY_IN_SECONDS;

		$this->assertTrue( My_Account_Subscriptions::shows_cancellation_notice( $this->make_subscription( $user_id, self::DIGITAL, 'pending-cancel', [ 'end' => $future ] ) ) );
		$this->assertFalse( My_Account_Subscriptions::shows_cancellation_notice( $this->make_subscription( $user_id, self::DIGITAL, 'pending-cancel', [ 'end' => time() - DAY_IN_SECONDS ] ) ) );
		$this->assertFalse( My_Account_Subscriptions::shows_cancellation_notice( $this->make_subscription( $user_id, self::DIGITAL, 'active', [ 'end' => $future ] ) ) );
		$this->assertFalse( My_Account_Subscriptions::shows_cancellation_notice( $this->make_subscription( $user_id, self::DIGITAL, 'cancelled', [ 'end' => $future ] ) ) );
		$this->assertFalse( My_Account_Subscriptions::shows_cancellation_notice( $this->make_subscription( $user_id, self::DONATION_MONTHLY, 'pending-cancel', [ 'end' => $future ] ) ) );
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

		$this->assertStringContainsString( 'This subscription is canceled. It stays active until March 16, 2030.', $with_action );
		$this->assertStringContainsString( 'href="https://example.test/?change_subscription_to=active"', $with_action );
		$this->assertStringContainsString( 'Keep subscription', $with_action );
		$this->assertStringContainsString( 'It stays active until March 16, 2030.', $without_action );
		$this->assertStringNotContainsString( '<a ', $without_action );
	}
}
