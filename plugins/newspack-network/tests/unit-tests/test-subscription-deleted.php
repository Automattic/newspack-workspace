<?php
/**
 * Class TestSubscriptionDeleted
 *
 * @package Newspack_Network
 */

use Newspack_Network\Hub\Database\Subscriptions as Subscriptions_DB;
use Newspack_Network\Hub\Node;
use Newspack_Network\Hub\Nodes;
use Newspack_Network\Hub\Stores\Event_Log_Items\Subscription_Changed as Subscription_Changed_Log_Item;
use Newspack_Network\Incoming_Events\Subscription_Changed;
use Newspack_Network\Woocommerce\Events;

require_once dirname( __DIR__ ) . '/mocks/wcs-functions.php';
require_once dirname( __DIR__ ) . '/mocks/class-newspack-network-test-comp-order.php';

/**
 * A site that trashes or deletes a subscription tells the others, and they drop their
 * copies of it. Restoring it from the trash brings the copies back.
 */
class TestSubscriptionDeleted extends WP_UnitTestCase {

	const SITE_A = 'https://a.example.test';
	const SITE_B = 'https://b.example.test';
	const EMAIL  = 'reader@example.test';

	/**
	 * The reader's account on the receiving site.
	 *
	 * @var int
	 */
	private $reader_id;

	/**
	 * A reader, and the two sites as nodes of this hub.
	 */
	public function set_up() {
		parent::set_up();
		$this->reader_id = self::factory()->user->create( [ 'user_email' => self::EMAIL ] );
		foreach ( [ self::SITE_A, self::SITE_B ] as $site ) {
			$node_id = self::factory()->post->create( [ 'post_type' => Nodes::POST_TYPE_SLUG ] );
			update_post_meta( $node_id, 'node-url', $site );
		}
	}

	/**
	 * Clear the registered stand-ins.
	 */
	public function tear_down() {
		unset( $GLOBALS['newspack_network_test_group'] );
		parent::tear_down();
	}

	/**
	 * An event about subscription 42 arrives at the hub, which a node sent.
	 *
	 * @param string $status_before Status before.
	 * @param string $status_after  Status after.
	 * @param int    $timestamp     When the site sent it.
	 * @param array  $extra         Fields added to the event.
	 * @param string $site          The sending site.
	 */
	private function receive( $status_before, $status_after, $timestamp, $extra = [], $site = self::SITE_A ) {
		$data = [
			'id'            => 42,
			'email'         => self::EMAIL,
			'status_before' => $status_before,
			'status_after'  => $status_after,
			'products'      => [],
		] + $extra;
		( new Subscription_Changed( $site, $data, $timestamp ) )->process_in_hub();
	}

	/**
	 * The status of each copy of subscription 42 the hub holds, by site: what the reader's
	 * record says and what the hub's subscriptions list says.
	 *
	 * @return array
	 */
	private function copies() {
		$records = get_user_meta( $this->reader_id, Subscription_Changed::USER_SUBSCRIPTIONS_META_KEY, true );
		$copies  = [
			'reader' => array_map( fn( $subscriptions ) => $subscriptions[42]['status'], is_array( $records ) ? $records : [] ),
			'list'   => [],
		];
		$posts   = get_posts(
			[
				'post_type'   => Subscriptions_DB::POST_TYPE_SLUG,
				'post_status' => 'any',
				'orderby'     => 'ID',
				'order'       => 'ASC',
			]
		);
		foreach ( $posts as $post ) {
			$site                    = get_post_meta( get_post_meta( $post->ID, 'node_id', true ), 'node-url', true );
			$copies['list'][ $site ] = str_replace( Subscriptions_DB::POST_STATUS_PREFIX, '', $post->post_status );
		}
		return $copies;
	}

	/**
	 * The event is the subscription as it stands, marked as deleted. A trashed one is sent as
	 * cancelled, which is what a site too old to know the mark goes on showing.
	 */
	public function test_deletion_is_sent_as_a_marked_subscription_event() {
		$GLOBALS['newspack_network_test_group']['subscriptions'] = [
			42 => new Newspack_Network_Test_Comp_Order( 42, 'trash' ),
			43 => new Newspack_Network_Test_Comp_Order( 43, 'expired' ),
		];

		$trashed = Events::subscription_deleted( 42 );
		$this->assertNotEmpty( $trashed['deleted_at'] );
		$this->assertSame( [ 'cancelled', 'cancelled' ], [ $trashed['status_before'], $trashed['status_after'] ] );
		$this->assertSame( 'expired', Events::subscription_deleted( 43 )['status_after'] );
		$this->assertNull( Events::subscription_deleted( 99 ) );

		$live = Events::subscription_changed( 43, 'active', 'expired', $GLOBALS['newspack_network_test_group']['subscriptions'][43] );
		$this->assertArrayNotHasKey( 'deleted_at', $live );
	}

	/**
	 * On legacy storage the only notice of a deletion, or of a restore from the subscriptions
	 * screen, is WordPress's own for the post. Other post types are not reported.
	 */
	public function test_subscription_posts_are_reported() {
		$subscription_id = self::factory()->post->create( [ 'post_type' => 'shop_subscription' ] );
		$post_id         = self::factory()->post->create();

		$GLOBALS['newspack_network_test_group']['subscriptions'] = [
			$subscription_id => new Newspack_Network_Test_Comp_Order( $subscription_id, 'expired' ),
			$post_id         => new Newspack_Network_Test_Comp_Order( $post_id, 'expired' ),
		];

		$restored = Events::subscription_post_restored( $subscription_id );
		$this->assertSame( [ 'trash', 'expired' ], [ $restored['status_before'], $restored['status_after'] ] );
		$this->assertArrayNotHasKey( 'deleted_at', $restored );
		$this->assertNotEmpty( $restored['restored_at'] );
		$this->assertNotEmpty( Events::subscription_post_deleted( $subscription_id )['deleted_at'] );

		$this->assertNull( Events::subscription_post_restored( $post_id ) );
		$this->assertNull( Events::subscription_post_deleted( $post_id ) );
	}

	/**
	 * A complimentary access restamp also reaches trashed subscriptions. It must not bring
	 * their copies back.
	 */
	public function test_resending_a_trashed_subscription_marks_it_deleted() {
		$GLOBALS['newspack_network_test_group']['subscriptions'][42] = new Newspack_Network_Test_Comp_Order( 42, 'trash' );

		$this->assertNotEmpty( Events::get_restamp_events( [ 42 ] )[0]['data']['deleted_at'] );
	}

	/**
	 * Deleting a subscription removes that site's copies only. Another site's subscription
	 * with the same ID stays, and a cancellation alone removes nothing.
	 */
	public function test_deletion_removes_only_that_sites_copies() {
		$this->receive( 'pending', 'active', 100 );
		$this->receive( 'pending', 'active', 100, [], self::SITE_B );
		$this->receive( 'active', 'cancelled', 200 );
		$both = [
			self::SITE_A => 'cancelled',
			self::SITE_B => 'active',
		];
		$this->assertSame(
			[
				'reader' => $both,
				'list'   => $both,
			],
			$this->copies()
		);

		$this->receive( 'cancelled', 'cancelled', 200, [ 'deleted_at' => 200 ] );
		$only_b = [ self::SITE_B => 'active' ];
		$this->assertSame(
			[
				'reader' => $only_b,
				'list'   => $only_b,
			],
			$this->copies()
		);
	}

	/**
	 * Trashing cancels first, so two events leave the site in the same second. A retried
	 * cancellation can arrive last, and must not recreate the copies.
	 */
	public function test_cancellation_arriving_after_the_deletion_is_ignored() {
		$this->receive( 'pending', 'active', 100 );
		$this->receive( 'cancelled', 'cancelled', 200, [ 'deleted_at' => 200 ] );
		$this->receive( 'active', 'cancelled', 200 );

		$this->assertSame(
			[
				'reader' => [],
				'list'   => [],
			],
			$this->copies()
		);
	}

	/**
	 * Restoring a subscription brings the copies back, even within the second it was trashed.
	 *
	 * @testWith [200]
	 *           [300]
	 *
	 * @param int $restored_at When it was restored; it is trashed at 200.
	 */
	public function test_restoring_brings_the_copies_back( $restored_at ) {
		$this->receive( 'pending', 'active', 100 );
		$this->receive( 'cancelled', 'cancelled', 200, [ 'deleted_at' => 200 ] );
		$this->assertSame( [], $this->copies()['list'] );
		$this->receive( 'trash', 'cancelled', $restored_at );

		$restored = [ self::SITE_A => 'cancelled' ];
		$this->assertSame(
			[
				'reader' => $restored,
				'list'   => $restored,
			],
			$this->copies()
		);
	}

	/**
	 * A deletion retried until after a later event changes nothing, whether that event is the
	 * restore that undid it or a change made since, if the restore is late too.
	 *
	 * @testWith ["trash", "cancelled"]
	 *           ["cancelled", "pending-cancel"]
	 *
	 * @param string $status_before Status before the later event.
	 * @param string $status_after  Status after it.
	 */
	public function test_deletion_arriving_after_a_later_event_is_ignored( $status_before, $status_after ) {
		$this->receive( $status_before, $status_after, 300 );
		$this->receive( 'cancelled', 'cancelled', 200, [ 'deleted_at' => 200 ] );

		$this->assertSame( [ self::SITE_A => $status_after ], $this->copies()['reader'] );
	}

	/**
	 * A backfill repairs a copy whose restore never arrived. It carries the subscription's
	 * creation date, which is older than the deletion.
	 */
	public function test_backfill_after_a_deletion_brings_the_copies_back() {
		$this->receive( 'cancelled', 'cancelled', 200, [ 'deleted_at' => 200 ] );
		$this->receive( '', 'cancelled', 100 );

		$this->assertSame( [ self::SITE_A => 'cancelled' ], $this->copies()['list'] );
	}

	/**
	 * The event log tells a deletion apart from a resend.
	 */
	public function test_event_log_names_the_deletion() {
		$summary = fn( $data ) => ( new Subscription_Changed_Log_Item(
			[
				'id'          => 1,
				'node'        => new Node( 0 ),
				'action_name' => 'newspack_node_subscription_changed',
				'data'        => wp_json_encode(
					$data + [
						'id'            => 42,
						'status_before' => 'cancelled',
						'status_after'  => 'cancelled',
					]
				),
			]
		) )->get_summary();

		$this->assertStringContainsString( 'Subscription #42 was deleted', $summary( [ 'deleted_at' => 200 ] ) );
		$this->assertStringContainsString( 're-sent', $summary( [] ) );
	}
}
