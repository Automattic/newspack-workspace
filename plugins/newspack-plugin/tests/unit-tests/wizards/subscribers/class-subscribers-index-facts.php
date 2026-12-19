<?php
/**
 * Tests for the Subscribers index's subscription and gift facts.
 *
 * @package Newspack\Tests
 */

use Newspack\Donations;
use Newspack\Group_Subscription;
use Newspack\Group_Subscription_Settings;
use Newspack\Subscribers_Index;
use Newspack\WooCommerce_Products;

/**
 * Subscribers_Index::subscription_facts(), one_time_facts() and the holder_ids() filters that go with them.
 *
 * @group WooCommerce_Subscriptions_Integration
 * @group subscribers-wizard
 */
class Test_Subscribers_Index_Facts extends WP_UnitTestCase {

	/**
	 * The reader most fixtures belong to.
	 *
	 * @var int
	 */
	private $reader;

	/**
	 * A product flagged as a donation.
	 *
	 * @var int
	 */
	private $donation;

	/**
	 * Include the WC mocks before the class boots.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__, 3 ) . '/mocks/wc-mocks.php';
		require_once dirname( __DIR__, 3 ) . '/mocks/wcs-gifting-mock.php';
	}

	/**
	 * Reset the mock stores and create a reader and a donation product.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $orders_database, $wcs_mock_hpos_enabled;
		$wcs_mock_hpos_enabled    = true;
		$subscriptions_database   = [];
		$orders_database          = [];
		\WCS_Gifting::$recipients = [];
		Group_Subscription_Settings::clear_group_subscription_ids_cache();
		$this->reader   = self::factory()->user->create();
		$this->donation = self::factory()->post->create( [ 'post_type' => 'product' ] );
		update_post_meta( $this->donation, WooCommerce_Products::DONATION_FLAG_META_KEY, wc_bool_to_string( true ) );
	}

	/**
	 * Leave no mock state to other classes.
	 */
	public function tear_down() {
		global $subscriptions_database, $orders_database, $wcs_mock_hpos_enabled;
		$wcs_mock_hpos_enabled    = false;
		$subscriptions_database   = [];
		$orders_database          = [];
		\WCS_Gifting::$recipients = [];
		Group_Subscription_Settings::clear_group_subscription_ids_cache();
		parent::tear_down();
	}

	/**
	 * Create a subscription, the reader's and active unless told otherwise.
	 *
	 * @param array $data       Subscription data.
	 * @param int   $product_id The product it's for.
	 *
	 * @return int Subscription ID, above the mock orders' own numbering.
	 */
	private function subscribe( array $data = [], int $product_id = 1 ): int {
		return wcs_create_subscription(
			$data + [
				'id'             => 1000 + count( $GLOBALS['subscriptions_database'] ),
				'customer_id'    => $this->reader,
				'status'         => 'active',
				'billing_period' => 'month',
				'date_modified'  => '2026-01-01 00:00:00',
				'items'          => [ new WC_Order_Item_Product( [ 'product_id' => $product_id ] ) ],
			]
		)->get_id();
	}

	/**
	 * Create an order, a completed donation by the reader unless told otherwise.
	 *
	 * @param array $data Order data.
	 *
	 * @return int Order ID.
	 */
	private function give( array $data = [] ): int {
		return wc_create_order(
			$data + [
				'customer_id'  => $this->reader,
				'status'       => 'completed',
				'date_created' => '2026-01-01 00:00:00',
				'items'        => [ new WC_Order_Item_Product( [ 'product_id' => $this->donation ] ) ],
			]
		)->get_id();
	}

	/**
	 * Read facts for some readers, checking that the read for everyone agrees.
	 *
	 * @param string $method   Subscribers_Index method.
	 * @param int[]  $user_ids Every reader with facts.
	 *
	 * @return array[] Rows, by user ID.
	 */
	private function facts( string $method, array $user_ids ): array {
		$rows = Subscribers_Index::$method( $user_ids );
		$this->assertEqualsCanonicalizing( $rows, Subscribers_Index::$method( null ) );
		sort( $rows );
		return $rows;
	}

	/**
	 * A row carries the raw status and the end date, else the cancelled date, else the updated one.
	 *
	 * @testWith ["cancelled", "2026-03-04 05:06:07", "2026-02-03 04:05:06", "2026-03-04 05:06:07"]
	 *           ["expired", "2026-03-04 05:06:07", "0", "2026-03-04 05:06:07"]
	 *           ["cancelled", "0", "2026-02-03 04:05:06", "2026-02-03 04:05:06"]
	 *           ["cancelled", "0", "0", "2026-01-01 00:00:00"]
	 *
	 * @param string $status    Raw status.
	 * @param string $end       End date.
	 * @param string $cancelled Cancelled date.
	 * @param string $ended     Expected GMT date.
	 */
	public function test_reads_status_and_end( string $status, string $end, string $cancelled, string $ended ) {
		$dates = compact( 'end', 'cancelled' );
		$row   = [
			'user_id'  => $this->reader,
			'id'       => $this->subscribe( compact( 'status', 'dates' ) ),
			'status'   => $status,
			'donation' => false,
			'unpaid'   => false,
			'ended'    => strtotime( "$ended UTC" ),
		];
		$this->assertSame( [ $row ], $this->facts( 'subscription_facts', [ $this->reader ] ) );
	}

	/**
	 * A given subscription belongs to its recipient, or to the customer once the recipient's account is gone.
	 */
	public function test_recipient_holds_a_given_subscription() {
		$recipient = self::factory()->user->create();
		$given     = $this->subscribe();
		$orphaned  = $this->subscribe();

		\WCS_Gifting::$recipients = [
			$given    => $recipient,
			$orphaned => 987654321,
		];
		$this->assertSame( [ $orphaned, $given ], array_column( $this->facts( 'subscription_facts', [ $this->reader, $recipient ] ), 'id' ) );
		$this->assertSame( [ $orphaned ], array_column( Subscribers_Index::subscription_facts( [ $this->reader ] ), 'id' ) );
		$this->assertSame( [ $given ], array_column( Subscribers_Index::subscription_facts( [ $recipient ] ), 'id' ) );
	}

	/**
	 * A group's owner, members and managers have one row each, whatever their other roles in it. The reader it was given to has none.
	 */
	public function test_everyone_in_a_group_has_one_row() {
		[ $member, $manager, $recipient ] = self::factory()->user->create_many( 3 );

		$group = $this->subscribe( [ 'meta' => [ Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled' => 'yes' ] ] );
		\WCS_Gifting::$recipients = [ $group => $recipient ];
		add_user_meta( $this->reader, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $group );
		add_user_meta( $member, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $group );
		add_user_meta( $manager, Group_Subscription::GROUP_SUBSCRIPTION_MANAGER_USER_META_KEY, $group );

		$rows = $this->facts( 'subscription_facts', [ $this->reader, $member, $manager, $recipient ] );
		$this->assertSame( [ $this->reader, $member, $manager ], array_column( $rows, 'user_id' ) );
		$this->assertSame( [ $group ], array_unique( array_column( $rows, 'id' ) ) );
		$this->assertSame( [ $group ], array_column( Subscribers_Index::subscription_facts( [ $member ] ), 'id' ) );
	}

	/**
	 * Unlisted subscriptions are never read.
	 *
	 * @testWith ["trash"]
	 *           ["draft"]
	 *
	 * @param string $status Subscription status.
	 */
	public function test_leaves_out_unlisted_statuses( string $status ) {
		$this->subscribe( compact( 'status' ) );
		$this->assertSame( [], $this->facts( 'subscription_facts', [ $this->reader ] ) );
	}

	/**
	 * A subscription is unpaid when its parent order was never paid, and `paid` leaves it out.
	 *
	 * @testWith ["pending", true]
	 *           ["failed", true]
	 *           ["cancelled", true]
	 *           ["checkout-draft", true]
	 *           ["completed", false]
	 *           ["refunded", false]
	 *           ["", false]
	 *
	 * @param string $status Parent order status, or '' for no parent.
	 * @param bool   $unpaid Whether the subscription is unpaid.
	 */
	public function test_unpaid_parent( string $status, bool $unpaid ) {
		$this->subscribe( [ 'parent_id' => $status ? $this->give( compact( 'status' ) ) : 0 ] );
		$this->assertSame( [ $unpaid ], array_column( $this->facts( 'subscription_facts', [ $this->reader ] ), 'unpaid' ) );
		$this->assertSame( $unpaid ? [] : [ $this->reader ], Subscribers_Index::holder_ids( [ 'paid' => true ], 10 ) );
	}

	/**
	 * A subscription to a donation product is a donation unless it's a group, and `plans_only` leaves it out.
	 */
	public function test_donation_subscription() {
		[ $giver, $owner ] = self::factory()->user->create_many( 2 );
		$this->subscribe(
			[
				'customer_id' => $owner,
				'meta'        => [ Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled' => 'yes' ],
			],
			$this->donation
		);
		$this->subscribe();
		$this->subscribe( [ 'customer_id' => $giver ], $this->donation );
		$this->assertSame( [ false, true, false ], array_column( $this->facts( 'subscription_facts', [ $this->reader, $giver, $owner ] ), 'donation' ) );
		$this->assertSame( [ $this->reader ], Subscribers_Index::holder_ids( [ 'plans_only' => true ], 10 ) );
	}

	/**
	 * Only the latest gift is read; the higher order ID wins a tie.
	 */
	public function test_reads_the_latest_gift() {
		$this->give( [ 'date_created' => '2026-05-06 07:08:09' ] );
		$row = [
			'user_id'  => $this->reader,
			'order_id' => $this->give( [ 'date_created' => '2026-05-06 07:08:09' ] ),
			'date'     => strtotime( '2026-05-06 07:08:09 UTC' ),
		];
		$this->give();
		$this->assertSame( [ $row ], $this->facts( 'one_time_facts', [ $this->reader ] ) );
	}

	/**
	 * A gift is a paid donation order that belongs to a customer and to no subscription.
	 *
	 * @testWith [{"status": "processing"}, 1]
	 *           [{"status": "refunded"}, 0]
	 *           [{"meta": {"_subscription_renewal": 1}}, 0]
	 *           [{"meta": {"_subscription_resubscribe": 1}}, 0]
	 *           [{"meta": {"_subscription_switch": 1}}, 0]
	 *           [{"customer_id": 0}, 0]
	 *           [{"items": []}, 0]
	 *
	 * @param array $data  Order data.
	 * @param int   $gifts How many gifts that makes.
	 */
	public function test_which_orders_are_gifts( array $data, int $gifts ) {
		$this->give( $data );
		$this->assertCount( $gifts, $this->facts( 'one_time_facts', [ $this->reader ] ) );
	}

	/**
	 * A subscription's parent order is no gift.
	 */
	public function test_a_parent_order_is_no_gift() {
		$this->subscribe( [ 'parent_id' => $this->give() ], $this->donation );
		$this->assertSame( [], $this->facts( 'one_time_facts', [ $this->reader ] ) );
	}

	/**
	 * Donations aren't tracked when another platform takes them.
	 */
	public function test_other_donation_platform() {
		$this->subscribe( [], $this->donation );
		$this->give();
		update_option( Donations::NEWSPACK_READER_REVENUE_PLATFORM, 'nrh' );
		$this->assertSame( [ false ], array_column( $this->facts( 'subscription_facts', [ $this->reader ] ), 'donation' ) );
		$this->assertSame( [], $this->facts( 'one_time_facts', [ $this->reader ] ) );
	}

	/**
	 * Reading no readers runs no query.
	 */
	public function test_no_readers_runs_no_query() {
		$queries = get_num_queries();
		$this->assertSame( [], Subscribers_Index::subscription_facts( [] ) );
		$this->assertSame( [], Subscribers_Index::one_time_facts( [] ) );
		$this->assertSame( $queries, get_num_queries() );
	}

	/**
	 * Both reads, and the `paid` filter, work on post storage.
	 */
	public function test_post_storage() {
		global $wpdb, $wcs_mock_hpos_enabled;
		$wcs_mock_hpos_enabled = false;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$seed = function ( string $type, string $status, array $meta = [], int $parent_id = 0 ) use ( $wpdb ): int {
			$id = self::factory()->post->create(
				[
					'post_type'   => $type,
					'post_status' => $status,
					'post_date'   => '2026-04-05 06:07:08',
					'post_parent' => $parent_id,
					'meta_input'  => $meta + [ '_customer_user' => $this->reader ],
				]
			);
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->prefix}woocommerce_order_items ( order_item_type, order_id ) VALUES ( 'line_item', %d )", $id ) );
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->prefix}woocommerce_order_itemmeta ( order_item_id, meta_key, meta_value ) VALUES ( %d, '_product_id', %d )", $wpdb->insert_id, $this->donation ) );
			return $id;
		};

		$recipient = self::factory()->user->create();
		$gift      = $seed( 'shop_order', 'wc-completed' );
		$seed( 'shop_order', 'wc-completed', [ '_subscription_renewal' => 1 ] );
		$paid   = $seed( 'shop_subscription', 'wc-cancelled', [ '_schedule_end' => '2026-06-07 08:09:10' ], $seed( 'shop_order', 'wc-completed' ) );
		$unpaid = $seed( 'shop_subscription', 'wc-expired', [ '_recipient_user' => $recipient ], $seed( 'shop_order', 'wc-failed' ) );
		$wpdb->update( $wpdb->posts, [ 'post_modified_gmt' => '2026-05-06 07:08:09' ], [ 'ID' => $unpaid ] );
		// phpcs:enable

		$this->assertSame(
			[
				[ $this->reader, $paid, 'cancelled', true, false, strtotime( '2026-06-07 08:09:10 UTC' ) ],
				[ $recipient, $unpaid, 'expired', true, true, strtotime( '2026-05-06 07:08:09 UTC' ) ],
			],
			array_map( 'array_values', $this->facts( 'subscription_facts', [ $this->reader, $recipient ] ) )
		);
		$this->assertSame(
			[ [ $this->reader, $gift, strtotime( '2026-04-05 06:07:08 UTC' ) ] ],
			array_map( 'array_values', $this->facts( 'one_time_facts', [ $this->reader ] ) )
		);
		$this->assertSame( [ $recipient ], array_column( Subscribers_Index::subscription_facts( [ $recipient ] ), 'user_id' ) );
		$this->assertSame( [ $this->reader ], Subscribers_Index::holder_ids( [ 'paid' => true ], 10 ) );
	}
}
