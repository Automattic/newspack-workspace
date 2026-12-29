<?php
/**
 * Class TestGroupSeatBackfiller
 *
 * @package Newspack_Network
 */

use Newspack_Network\Backfillers\Group_Seat_Changed;
use Newspack_Network\Woocommerce_Subscriptions\Group_Seats;

require_once dirname( __DIR__ ) . '/mocks/class-group-subscription.php';
require_once dirname( __DIR__ ) . '/mocks/class-group-subscription-settings.php';
require_once dirname( __DIR__ ) . '/mocks/wcs-functions.php';
require_once dirname( __DIR__ ) . '/mocks/class-wcs-gifting.php';

/**
 * What the seat backfill sends for seats whose group is gone.
 */
class TestGroupSeatBackfiller extends WP_UnitTestCase {

	/**
	 * Start with no stand-in subscriptions.
	 */
	public function set_up() {
		parent::set_up();
		$GLOBALS['newspack_network_test_group'] = [];
	}

	/**
	 * The events a verbose, live backfill builds.
	 *
	 * @return \Newspack_Network\Incoming_Events\Group_Seat_Changed[]
	 */
	private function events() {
		return iterator_to_array( ( new Group_Seat_Changed( null, null, true, true ) )->get_events(), false );
	}

	/**
	 * A seat on a subscription that no longer loads is still found, through the member's
	 * meta, and sent as cancelled with the join time as its stamp: that is the revocation a
	 * lost "owner deleted" event leaves behind.
	 */
	public function test_seat_on_a_deleted_group_is_sent_as_cancelled() {
		$member = self::factory()->user->create( [ 'user_email' => 'member@example.test' ] );
		add_user_meta( $member, Group_Seats::MEMBER_META_KEY, 90 );
		update_user_meta( $member, '_newspack_group_subscription_joined_90', 1700000000 );

		$events = $this->events();

		$this->assertCount( 1, $events );
		$this->assertSame( 90, $events[0]->get_id() );
		$this->assertSame( 'cancelled', $events[0]->get_status_after() );
		$this->assertSame( 'member@example.test', $events[0]->get_email() );
		$this->assertSame( 1700000000, $events[0]->get_timestamp() );
	}

	/**
	 * A member who joined before join times were recorded, on a group that is gone, is
	 * stamped with their registration date rather than skipped.
	 */
	public function test_seat_with_no_join_time_on_a_deleted_group_uses_the_registration_date() {
		$member = self::factory()->user->create( [ 'user_registered' => '2024-01-02 03:04:05' ] );
		add_user_meta( $member, Group_Seats::MEMBER_META_KEY, 90 );

		$events = $this->events();

		$this->assertCount( 1, $events );
		$this->assertSame( 'cancelled', $events[0]->get_status_after() );
		$this->assertSame( strtotime( '2024-01-02 03:04:05' ), $events[0]->get_timestamp() );
	}

	/**
	 * A zero registration date, as an imported user table can carry, parses to a time
	 * before 1901 that the event log would clamp and mis-date; the seat is skipped instead.
	 */
	public function test_seat_with_no_usable_date_is_skipped() {
		$member = self::factory()->user->create( [ 'user_registered' => '0000-00-00 00:00:00' ] );
		add_user_meta( $member, Group_Seats::MEMBER_META_KEY, 90 );

		$this->assertSame( [], $this->events() );
	}

	/**
	 * A gifted subscription is listed, and its recipient's seat sent as active and
	 * stamped with the subscription's creation date.
	 */
	public function test_gift_recipients_seat_is_sent() {
		$recipient    = self::factory()->user->create( [ 'user_email' => 'recipient@example.test' ] );
		$subscription = $this->getMockBuilder( stdClass::class )->addMethods( [ 'get_id', 'get_status', 'get_items', 'get_date_created' ] )->getMock();
		$subscription->method( 'get_id' )->willReturn( 95 );
		$subscription->method( 'get_status' )->willReturn( 'active' );
		$subscription->method( 'get_items' )->willReturn( [] );
		$subscription->method( 'get_date_created' )->willReturn( new DateTime( '@1700000000' ) );
		$GLOBALS['newspack_network_test_group']['subscriptions'][95] = $subscription;
		$GLOBALS['newspack_network_test_group']['recipients'][95]    = $recipient;
		$GLOBALS['newspack_network_test_group']['order_query_ids']   = [ 95 ];

		$events = $this->events();

		$this->assertSame( '_recipient_user', $GLOBALS['newspack_network_test_group']['order_queries'][0]['meta_query'][0]['key'] ?? null );
		$this->assertCount( 1, $events );
		$this->assertSame( 'recipient@example.test', $events[0]->get_email() );
		$this->assertSame( 'active', $events[0]->get_status_after() );
		$this->assertSame( 1700000000, $events[0]->get_timestamp() );
	}

	/**
	 * Gifted subscriptions are listed a page at a time, and each is sent once, one that
	 * is also a group with a member included.
	 */
	public function test_gifts_are_listed_in_pages() {
		$recipient = self::factory()->user->create();
		$gift_ids  = range( 1001, 1001 + Group_Seat_Changed::GIFTS_PER_PAGE );
		add_user_meta( $recipient, Group_Seats::MEMBER_META_KEY, 1001 );
		foreach ( $gift_ids as $gift_id ) {
			$subscription = $this->getMockBuilder( stdClass::class )->addMethods( [ 'get_id', 'get_status', 'get_items', 'get_date_created' ] )->getMock();
			$subscription->method( 'get_id' )->willReturn( $gift_id );
			$subscription->method( 'get_status' )->willReturn( 'active' );
			$subscription->method( 'get_items' )->willReturn( [] );
			$subscription->method( 'get_date_created' )->willReturn( new DateTime( '@1700000000' ) );
			$GLOBALS['newspack_network_test_group']['subscriptions'][ $gift_id ] = $subscription;
			$GLOBALS['newspack_network_test_group']['recipients'][ $gift_id ]    = $recipient;
		}
		$GLOBALS['newspack_network_test_group']['order_query_ids'] = $gift_ids;

		$events = $this->events();

		$this->assertSame( $gift_ids, array_map( fn( $event ) => $event->get_id(), $events ) );
		$this->assertSame( [ 0, Group_Seat_Changed::GIFTS_PER_PAGE ], array_column( $GLOBALS['newspack_network_test_group']['order_queries'], 'offset' ) );
	}
}
