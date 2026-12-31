<?php
/**
 * Class TestSubscriptionChangedAccount
 *
 * @package Newspack_Network
 */

use Newspack_Network\Incoming_Events\Subscription_Changed;
use Newspack_Network\Utils\Users;

/**
 * How a site records a subscription from another site when it has no account for the reader yet.
 */
class TestSubscriptionChangedAccount extends WP_UnitTestCase {

	/**
	 * A subscription event from another site.
	 *
	 * @param string $email  Subscriber email.
	 * @param string $status Status after the change.
	 * @param array  $extra  Fields added to the event.
	 * @return Subscription_Changed
	 */
	private function subscription( $email, $status = 'active', $extra = [] ) {
		return new Subscription_Changed(
			'https://a.example.test',
			[
				'email'         => $email,
				'user_id'       => 3,
				'id'            => 42,
				'status_before' => 'pending',
				'status_after'  => $status,
				'products'      => [
					7 => [
						'id'   => 7,
						'name' => 'Premium',
						'slug' => 'premium',
					],
				],
			] + $extra,
			time()
		);
	}

	/**
	 * The event creates the reader's account here, as a membership event does, and records the subscription on it.
	 */
	public function test_event_for_unknown_email_creates_the_account() {
		$this->subscription( 'newcomer@example.test' )->process_in_node();

		$user = get_user_by( 'email', 'newcomer@example.test' );
		$this->assertInstanceOf( WP_User::class, $user );
		$this->assertContains( NEWSPACK_NETWORK_READER_ROLE, $user->roles );
		$this->assertSame( 'https://a.example.test', get_user_meta( $user->ID, Users::USER_META_REMOTE_SITE, true ) );
		$this->assertSame( 'active', get_user_meta( $user->ID, Subscription_Changed::USER_SUBSCRIPTIONS_META_KEY, true )['https://a.example.test'][42]['status'] );
	}

	/**
	 * An existing account is used as is.
	 */
	public function test_event_for_known_email_uses_the_existing_account() {
		$user_id = self::factory()->user->create(
			[
				'user_email' => 'regular@example.test',
				'role'       => 'subscriber',
			]
		);
		$before  = count_users()['total_users'];

		$this->subscription( 'regular@example.test' )->process_in_node();

		$this->assertSame( $before, count_users()['total_users'] );
		$this->assertContains( 'subscriber', get_userdata( $user_id )->roles );
		$this->assertSame( 'active', get_user_meta( $user_id, Subscription_Changed::USER_SUBSCRIPTIONS_META_KEY, true )['https://a.example.test'][42]['status'] );
	}

	/**
	 * A subscription that grants nothing creates no account: deleting a reader cancels
	 * their subscriptions, and that cancellation must not bring them back elsewhere.
	 */
	public function test_event_that_grants_nothing_creates_no_account() {
		$this->subscription( 'gone@example.test', 'cancelled' )->process_in_node();

		$this->assertFalse( get_user_by( 'email', 'gone@example.test' ) );
	}

	/**
	 * Whether the subscription is a gift is recorded with it. A first event from an
	 * older node doesn't say, and records no gift.
	 */
	public function test_event_records_whether_the_subscription_is_a_gift() {
		$buyer_id = self::factory()->user->create( [ 'user_email' => 'buyer@example.test' ] );
		$owner_id = self::factory()->user->create( [ 'user_email' => 'owner@example.test' ] );

		$this->subscription( 'buyer@example.test', 'active', [ 'is_gift' => true ] )->process_in_node();
		$this->subscription( 'owner@example.test' )->process_in_node();

		$this->assertTrue( get_user_meta( $buyer_id, Subscription_Changed::USER_SUBSCRIPTIONS_META_KEY, true )['https://a.example.test'][42]['is_gift'] ?? null );
		$this->assertFalse( get_user_meta( $owner_id, Subscription_Changed::USER_SUBSCRIPTIONS_META_KEY, true )['https://a.example.test'][42]['is_gift'] ?? null );
	}

	/**
	 * An event that leaves the gift flag out says nothing about it, so the recorded
	 * flag stays. An event that sends it replaces it.
	 */
	public function test_event_without_the_gift_flag_keeps_the_recorded_one() {
		$buyer_id = self::factory()->user->create( [ 'user_email' => 'buyer@example.test' ] );
		$is_gift  = fn() => get_user_meta( $buyer_id, Subscription_Changed::USER_SUBSCRIPTIONS_META_KEY, true )['https://a.example.test'][42]['is_gift'];

		$this->subscription( 'buyer@example.test', 'active', [ 'is_gift' => true ] )->process_in_node();
		$this->subscription( 'buyer@example.test' )->process_in_node();
		$this->assertTrue( $is_gift() );

		$this->subscription( 'buyer@example.test', 'active', [ 'is_gift' => false ] )->process_in_node();
		$this->assertFalse( $is_gift() );
	}

	/**
	 * Whether a group's owner holds no seat is recorded like the gift flag: an event that
	 * leaves it out says nothing about it, and an event that sends it replaces it.
	 */
	public function test_event_records_whether_the_owner_holds_no_seat() {
		$owner_id    = self::factory()->user->create( [ 'user_email' => 'group-owner@example.com' ] );
		$is_seatless = fn() => get_user_meta( $owner_id, Subscription_Changed::USER_SUBSCRIPTIONS_META_KEY, true )['https://a.example.test'][42]['is_owner_seatless'];

		$this->subscription( 'group-owner@example.com', 'active', [ 'is_owner_seatless' => true ] )->process_in_node();
		$this->subscription( 'group-owner@example.com' )->process_in_node();
		$this->assertTrue( $is_seatless() );

		$this->subscription( 'group-owner@example.com', 'active', [ 'is_owner_seatless' => false ] )->process_in_node();
		$this->assertFalse( $is_seatless() );
	}

	/**
	 * The subscription's dates and price are recorded with it, so other sites can show them.
	 */
	public function test_event_records_the_subscription_billing() {
		$user_id = self::factory()->user->create( [ 'user_email' => 'billed@example.test' ] );
		$event   = new Subscription_Changed(
			'https://a.example.test',
			[
				'email'             => 'billed@example.test',
				'id'                => 42,
				'status_after'      => 'active',
				'products'          => [],
				'start_date'        => '2026-03-14 12:00:00',
				'next_payment_date' => '2026-11-14 12:00:00',
				'last_payment_date' => '2026-10-14 12:00:00',
				'last_paid_date'    => '2026-10-14 12:00:00',
				'end_date'          => 0,
				'total'             => '12.00',
				'currency'          => 'GBP',
				'billing_period'    => 'month',
				'billing_interval'  => 1,
			],
			time()
		);

		$event->process_in_node();

		$this->assertSame(
			[
				'start_date'        => '2026-03-14 12:00:00',
				'next_payment_date' => '2026-11-14 12:00:00',
				'last_payment_date' => '2026-10-14 12:00:00',
				'last_paid_date'    => '2026-10-14 12:00:00',
				'end_date'          => 0,
				'total'             => '12.00',
				'currency'          => 'GBP',
				'billing_period'    => 'month',
				'billing_interval'  => 1,
			],
			get_user_meta( $user_id, Subscription_Changed::USER_SUBSCRIPTIONS_META_KEY, true )['https://a.example.test'][42]['billing']
		);
	}
}
