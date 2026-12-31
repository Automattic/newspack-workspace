<?php
/**
 * Class TestGroupSeats
 *
 * @package Newspack_Network
 */

use Newspack\Data_Events;
use Newspack\Group_Subscription;
use Newspack_Network\Site_Role;
use Newspack_Network\Woocommerce_Subscriptions\Group_Seats;

require_once dirname( __DIR__ ) . '/mocks/class-group-subscription.php';
require_once dirname( __DIR__ ) . '/mocks/class-group-subscription-settings.php';
require_once dirname( __DIR__ ) . '/mocks/wcs-functions.php';
require_once dirname( __DIR__ ) . '/mocks/class-wcs-gifting.php';
require_once dirname( __DIR__ ) . '/mocks/action-scheduler.php';
require_once __DIR__ . '/content-distribution/mock-data-events.php';

/**
 * How a site reports changes to the seats on its group subscriptions.
 */
class TestGroupSeats extends WP_UnitTestCase {

	/**
	 * (user, subscription) pairs reported.
	 *
	 * @var array
	 */
	private $reported = [];

	/**
	 * Start from an empty queue and record reports.
	 */
	public function set_up() {
		parent::set_up();
		Group_Seats::dispatch_queued();
		$this->reported                          = [];
		$GLOBALS['newspack_network_test_group'] = [];
		add_action(
			Group_Seats::HOOK,
			function ( $user_id, $subscription_id ) {
				$this->reported[] = [ $user_id, $subscription_id ];
			},
			10,
			2
		);
	}

	/**
	 * A stand-in group subscription.
	 *
	 * @param string $status Status.
	 * @param int    $id     ID.
	 * @return object
	 */
	private function subscription( $status, $id = 90 ) {
		return new class( $status, $id ) {
			/**
			 * Constructor.
			 *
			 * @param string $status Status.
			 * @param int    $id     ID.
			 */
			public function __construct( public $status, public $id ) {}

			/**
			 * ID.
			 *
			 * @return int
			 */
			public function get_id() {
				return $this->id;
			}

			/**
			 * The owner, set by tests that need one.
			 *
			 * @var int
			 */
			public $owner_id = 0;

			/**
			 * Owner.
			 *
			 * @return int
			 */
			public function get_customer_id() {
				return $this->owner_id;
			}

			/**
			 * Meta: an owner here has always given up their seat.
			 *
			 * @param string $key Meta key.
			 * @return int|string
			 */
			public function get_meta( $key ) {
				return Group_Subscription::SEATLESS_OWNER_META_KEY === $key ? $this->owner_id : '';
			}

			/**
			 * The rest of what a subscription event reads, left empty.
			 *
			 * @param string $name Method name.
			 * @param array  $args Arguments.
			 * @return null
			 */
			public function __call( $name, $args ) {
				return null;
			}

			/**
			 * Status.
			 *
			 * @return string
			 */
			public function get_status() {
				return $this->status;
			}

			/**
			 * No line items; products come from Events::get_subscription_products().
			 *
			 * @return array
			 */
			public function get_items() {
				return [];
			}
		};
	}

	/**
	 * Joining, leaving, and being removed along with every membership at once each
	 * report the seat once, at the end of the request.
	 */
	public function test_queue_sends_one_event_per_seat() {
		$member = self::factory()->user->create();
		add_user_meta( $member, Group_Seats::MEMBER_META_KEY, 123 );
		add_user_meta( $member, Group_Seats::MEMBER_META_KEY, 456 );
		delete_user_meta( $member, Group_Seats::MEMBER_META_KEY, 123 );
		add_user_meta( $member, Group_Seats::MEMBER_META_KEY, 123 );
		add_user_meta( $member, 'unrelated', 789 );

		$this->assertSame( [], $this->reported );
		Group_Seats::dispatch_queued();
		$this->assertEqualsCanonicalizing( [ [ $member, 123 ], [ $member, 456 ] ], $this->reported );

		$this->reported = [];
		delete_user_meta( $member, Group_Seats::MEMBER_META_KEY );
		Group_Seats::dispatch_queued();
		$this->assertEqualsCanonicalizing( [ [ $member, 123 ], [ $member, 456 ] ], $this->reported );
	}

	/**
	 * Deleting a member's account still reports the seat, and keeps the email the cancelled seat event needs.
	 */
	public function test_deleted_member_email_is_kept_for_the_cancelled_seat_event() {
		require_once ABSPATH . 'wp-admin/includes/user.php';

		$member = self::factory()->user->create( [ 'user_email' => 'deleted-member@example.test' ] );
		add_user_meta( $member, Group_Seats::MEMBER_META_KEY, 123 );
		Group_Seats::dispatch_queued();
		$this->reported = [];

		wp_delete_user( $member );

		$this->assertFalse( get_userdata( $member ) );
		$this->assertSame( 'deleted-member@example.test', Group_Seats::get_queued_email( $member ) );
		$this->assertNull( Group_Seats::get_queued_email( $member + 1000 ) );
		Group_Seats::dispatch_queued();
		$this->assertSame( [ [ $member, 123 ] ], $this->reported );
		$this->assertNull( Group_Seats::get_queued_email( $member ) );
	}

	/**
	 * Turning a group on or off reports every member's seat; other settings don't.
	 */
	public function test_group_toggle_reports_every_seat() {
		$first  = self::factory()->user->create();
		$second = self::factory()->user->create();
		add_user_meta( $first, Group_Seats::MEMBER_META_KEY, 123 );
		add_user_meta( $second, Group_Seats::MEMBER_META_KEY, 123 );
		Group_Seats::dispatch_queued();
		$this->reported = [];

		do_action( 'newspack_group_subscription_settings_updated', 123, [ 'limit' ] );
		Group_Seats::dispatch_queued();
		$this->assertSame( [], $this->reported );

		do_action( 'newspack_group_subscription_settings_updated', 123, [ 'enabled' ] );
		Group_Seats::dispatch_queued();
		$this->assertEqualsCanonicalizing( [ [ $first, 123 ], [ $second, 123 ] ], $this->reported );
	}

	/**
	 * A status change on the group's subscription reports every seat on it: that is
	 * the route a lapsed, cancelled or deleted group takes to revoke its members.
	 */
	public function test_subscription_status_change_reports_every_seat() {
		$first  = self::factory()->user->create();
		$second = self::factory()->user->create();
		add_user_meta( $first, Group_Seats::MEMBER_META_KEY, 123 );
		add_user_meta( $second, Group_Seats::MEMBER_META_KEY, 123 );
		Group_Seats::dispatch_queued();
		$this->reported = [];

		do_action( 'woocommerce_subscription_status_changed', 123, 'active', 'cancelled', null );
		Group_Seats::dispatch_queued();

		$this->assertEqualsCanonicalizing( [ [ $first, 123 ], [ $second, 123 ] ], $this->reported );
	}

	/**
	 * A role change reports the member's seats, since eligibility follows roles.
	 */
	public function test_role_change_reports_the_members_seats() {
		$member = self::factory()->user->create();
		add_user_meta( $member, Group_Seats::MEMBER_META_KEY, 123 );
		add_user_meta( $member, Group_Seats::MEMBER_META_KEY, 456 );
		Group_Seats::dispatch_queued();
		$this->reported = [];

		get_userdata( $member )->set_role( 'editor' );
		Group_Seats::dispatch_queued();

		$this->assertEqualsCanonicalizing( [ [ $member, 123 ], [ $member, 456 ] ], $this->reported );
	}

	/**
	 * The payload names the member, carries the subscription's status while the seat
	 * is active, and reports the seat as cancelled once it isn't.
	 */
	public function test_payload_reports_seat_state() {
		$active = Group_Seats::build_event_data( 'member@example.test', 5, $this->subscription( 'pending-cancel' ), true );
		$this->assertSame( 'member@example.test', $active['email'] );
		$this->assertSame( 5, $active['user_id'] );
		$this->assertSame( 90, $active['id'] );
		$this->assertSame( 'pending-cancel', $active['status_after'] );
		$this->assertSame( [], $active['products'] );

		$gone = Group_Seats::build_event_data( 'member@example.test', 5, $this->subscription( 'active' ), false );
		$this->assertSame( 'cancelled', $gone['status_after'] );
	}

	/**
	 * A seat is active while the group is on, the member still holds the meta and is
	 * eligible, and the subscription can be loaded; otherwise it is reported cancelled.
	 */
	public function test_event_data_reports_seat_state() {
		$member = self::factory()->user->create( [ 'user_email' => 'member@example.test' ] );
		add_user_meta( $member, Group_Seats::MEMBER_META_KEY, 90 );
		$GLOBALS['newspack_network_test_group']['subscriptions'][90] = $this->subscription( 'active' );

		$this->assertSame( 'active', Group_Seats::get_event_data( $member, 90 )['status_after'] );
		$this->assertSame( 'member@example.test', Group_Seats::get_event_data( $member, 90 )['email'] );

		$GLOBALS['newspack_network_test_group']['settings'][90] = [ 'enabled' => false ];
		$this->assertSame( 'cancelled', Group_Seats::get_event_data( $member, 90 )['status_after'] );

		$GLOBALS['newspack_network_test_group']['settings'][90] = [ 'enabled' => true ];
		$GLOBALS['newspack_network_test_group']['eligible'][ $member ] = false;
		$this->assertSame( 'cancelled', Group_Seats::get_event_data( $member, 90 )['status_after'] );

		unset( $GLOBALS['newspack_network_test_group']['eligible'] );
		delete_user_meta( $member, Group_Seats::MEMBER_META_KEY, 90 );
		$this->assertSame( 'cancelled', Group_Seats::get_event_data( $member, 90 )['status_after'] );
	}

	/**
	 * Deleting an owner cancels and force-deletes their subscription in one request, so
	 * by the time the queued seats are reported there is no subscription to load. The
	 * seat is still reported, as cancelled, so other sites revoke it.
	 */
	public function test_event_data_reports_a_cancelled_seat_when_the_subscription_is_gone() {
		$member = self::factory()->user->create( [ 'user_email' => 'member@example.test' ] );
		add_user_meta( $member, Group_Seats::MEMBER_META_KEY, 90 );

		$data = Group_Seats::get_event_data( $member, 90 );

		$this->assertSame( 'cancelled', $data['status_after'] );
		$this->assertSame( 90, $data['id'] );
		$this->assertSame( 'member@example.test', $data['email'] );
		$this->assertSame( [], $data['products'] );
	}

	/**
	 * Report what's queued, and the status each reported seat carries.
	 *
	 * @return array User ID => status.
	 */
	private function reported_statuses() {
		Group_Seats::dispatch_queued();
		$statuses = [];
		foreach ( $this->reported as list( $user_id, $subscription_id ) ) {
			$statuses[ $user_id ] = Group_Seats::get_event_data( $user_id, $subscription_id )['status_after'];
		}
		return $statuses;
	}

	/**
	 * A gift's status change reports its recipient's seat, carrying the gift's status
	 * even though the subscription isn't an enabled group.
	 */
	public function test_gift_status_change_reports_the_recipients_seat() {
		$recipient = self::factory()->user->create();
		$GLOBALS['newspack_network_test_group']['subscriptions'][90] = $this->subscription( 'pending-cancel' );
		$GLOBALS['newspack_network_test_group']['settings'][90]      = [ 'enabled' => false ];
		$GLOBALS['newspack_network_test_group']['recipients'][90]    = $recipient;

		do_action( 'woocommerce_subscription_status_changed', 90, 'active', 'pending-cancel', null );

		$this->assertSame( [ $recipient => 'pending-cancel' ], $this->reported_statuses() );
	}

	/**
	 * Of the readers newspack-plugin reports for a gift, the current recipient's seat
	 * is active and the other's (a moved gift's old recipient, or a cleared gift's
	 * previous recipient and buyer) is cancelled.
	 *
	 * @dataProvider recipient_change_data
	 *
	 * @param string|null $meta Recipient meta after the change; null when it's the second reader.
	 */
	public function test_readers_changed_reports_each_readers_seat( $meta ) {
		$first  = self::factory()->user->create();
		$second = self::factory()->user->create();
		$GLOBALS['newspack_network_test_group']['subscriptions'][90] = $this->subscription( 'active' );
		$GLOBALS['newspack_network_test_group']['recipients'][90]    = $meta ?? $second;

		do_action( 'newspack_subscription_readers_changed', [ $first, $second ], $this->subscription( 'active' ) );

		$this->assertSame(
			[
				$first  => 'cancelled',
				$second => null === $meta ? 'active' : 'cancelled',
			],
			$this->reported_statuses()
		);
	}

	/**
	 * Data provider for test_readers_changed_reports_each_readers_seat.
	 *
	 * @return array
	 */
	public function recipient_change_data() {
		return [
			'moved to the second reader' => [ null ],
			'cleared to empty'           => [ '' ],
			'cleared to zero'            => [ '0' ],
		];
	}

	/**
	 * Reports go out as the site that handles the request, so a change made while
	 * switched to another site of a multisite is not reported as this one's.
	 */
	public function test_a_seat_on_another_site_is_not_reported() {
		$user_id = self::factory()->user->create();
		$site_id = $GLOBALS['blog_id'];

		$GLOBALS['blog_id'] = $site_id + 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		Group_Seats::queue( $user_id, 10 );
		$GLOBALS['blog_id'] = $site_id; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		Group_Seats::queue( $user_id, 11 );
		Group_Seats::dispatch_queued();

		$this->assertSame( [ [ $user_id, 11 ] ], $this->reported );
	}

	/**
	 * Run the scheduled actions, those they schedule included, and return their hooks.
	 *
	 * @return string[]
	 */
	private function run_scheduled() {
		$hooks = [];
		while ( ! empty( $GLOBALS['newspack_network_test_group']['scheduled'] ) ) {
			list( $hook, $args ) = array_shift( $GLOBALS['newspack_network_test_group']['scheduled'] );
			do_action_ref_array( $hook, $args );
			$hooks[] = $hook;
		}
		return $hooks;
	}

	/**
	 * Saving a product's group setting reports nothing in that request; it schedules one
	 * background action, and only on a site that belongs to a network.
	 */
	public function test_product_toggle_is_left_to_the_background() {
		do_action( 'newspack_group_subscription_product_toggled', 7 );
		$this->assertArrayNotHasKey( 'scheduled', $GLOBALS['newspack_network_test_group'] );

		update_option( Site_Role::OPTION_NAME, Site_Role::NODE_ROLE );
		do_action( 'newspack_group_subscription_product_toggled', 7 );

		$this->assertSame( [ [ Group_Seats::PRODUCT_GROUPS_HOOK, [ 7, 0 ] ] ], $GLOBALS['newspack_network_test_group']['scheduled'] );
	}

	/**
	 * The background work reports the active groups that follow the product: their seats,
	 * and the owner who gave theirs up. A group with its own setting, and one whose status
	 * gives no access, are left alone.
	 */
	public function test_product_toggle_reports_only_active_groups_that_follow_the_product() {
		$statuses = [
			90 => 'active',
			91 => 'active',
			92 => 'on-hold',
		];
		$members  = [];
		foreach ( $statuses as $id => $status ) {
			$subscription           = $this->subscription( $status, $id );
			$subscription->owner_id = self::factory()->user->create();
			$members[ $id ]         = self::factory()->user->create();
			$GLOBALS['newspack_network_test_group']['subscriptions'][ $id ] = $subscription;
			add_user_meta( $members[ $id ], Group_Seats::MEMBER_META_KEY, $id );
		}
		$GLOBALS['newspack_network_test_group']['follows'] = [
			90 => 7,
			92 => 7,
		];
		Group_Seats::dispatch_queued();
		$this->reported          = [];
		Data_Events::$dispatched = [];

		Group_Seats::schedule_product_group_seats( 7 );
		$this->run_scheduled();

		$this->assertSame( [ [ $members[90], 90 ] ], $this->reported );
		$this->assertSame( [ 90 ], array_column( Data_Events::$dispatched['newspack_node_subscription_changed'], 'id' ) );
	}

	/**
	 * A worker that read the product or the subscription before another request changed
	 * them reads them again. Written straight to the database, as another request's
	 * change looks to this one.
	 */
	public function test_group_report_does_not_use_what_the_worker_read_earlier() {
		global $wpdb;
		$product_id      = self::factory()->post->create();
		$subscription_id = self::factory()->post->create();
		foreach ( [ $product_id, $subscription_id ] as $id ) {
			get_post( $id );
			$wpdb->update( $wpdb->posts, [ 'post_title' => 'Changed' ], [ 'ID' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		Group_Seats::report_product_group_seats( $product_id, $subscription_id );

		$this->assertSame( 'Changed', get_post( $product_id )->post_title );
		$this->assertSame( 'Changed', get_post( $subscription_id )->post_title );
	}

	/**
	 * A run looks at a limited number of groups, and the next one continues where it stopped.
	 */
	public function test_product_toggle_covers_many_groups_over_several_runs() {
		$ids = range( 101, 101 + Group_Seats::GROUPS_PER_RUN );
		foreach ( $ids as $id ) {
			$GLOBALS['newspack_network_test_group']['subscriptions'][ $id ] = $this->subscription( 'active', $id );
			$GLOBALS['newspack_network_test_group']['follows'][ $id ]       = 7;
		}

		Group_Seats::schedule_product_group_seats( 7 );
		$hooks = array_count_values( $this->run_scheduled() );

		$this->assertSame( 1, $hooks[ Group_Seats::PRODUCT_GROUPS_HOOK ] );
		$this->assertSame( count( $ids ), $hooks[ Group_Seats::PRODUCT_GROUP_SEATS_HOOK ] );
	}
}
