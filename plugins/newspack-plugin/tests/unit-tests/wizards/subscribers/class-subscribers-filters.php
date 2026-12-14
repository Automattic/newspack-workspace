<?php
/**
 * Tests for Subscribers_Filters, the Readers filter rules.
 *
 * @package Newspack\Tests
 */

use Newspack\Group_Subscription;
use Newspack\Group_Subscription_Settings;
use Newspack\Subscribers_Filters;
use Newspack\Subscribers_Index;

/**
 * The filters resolve the same way at any cap.
 *
 * @group WooCommerce_Subscriptions_Integration
 * @group subscribers-wizard
 */
class Test_Subscribers_Filters extends WP_UnitTestCase {

	/**
	 * Include the WC mocks before the class boots.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__, 3 ) . '/mocks/wc-mocks.php';
		require_once dirname( __DIR__, 3 ) . '/mocks/wcs-gifting-mock.php';
	}

	/**
	 * Reset the mock stores and the caches the filters read.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $products_database, $orders_database, $wcs_mock_hpos_enabled;
		// The holder queries read the mock subscriptions through the mirrored HPOS tables.
		$wcs_mock_hpos_enabled    = true;
		$subscriptions_database   = [];
		$products_database        = [];
		$orders_database          = [];
		\WCS_Gifting::$recipients = [];
		Group_Subscription::reset_cache();
		Group_Subscription_Settings::clear_group_subscription_ids_cache();
		Subscribers_Index::reset();
	}

	/**
	 * Reset the mock stores.
	 */
	public function tear_down() {
		global $subscriptions_database, $products_database, $orders_database, $wcs_mock_hpos_enabled;
		$wcs_mock_hpos_enabled  = false;
		$subscriptions_database = [];
		$products_database      = [];
		$orders_database        = [];
		Group_Subscription_Settings::clear_group_subscription_ids_cache();
		parent::tear_down();
	}

	/**
	 * Create readers who each hold one active subscription.
	 *
	 * @param int $count How many.
	 *
	 * @return int[] Their user IDs.
	 */
	private function create_active_holders( int $count ): array {
		$ids = [];
		for ( $i = 0; $i < $count; $i++ ) {
			$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
			wcs_create_subscription(
				[
					'customer_id'      => $user_id,
					'status'           => 'active',
					'billing_period'   => 'month',
					'billing_interval' => 1,
				]
			);
			$ids[] = $user_id;
		}
		return $ids;
	}

	/**
	 * The include set stops at the cap the filters were built with.
	 */
	public function test_resolve_caps_include_at_the_given_cap() {
		$holders = $this->create_active_holders( 3 );

		[ $include ] = ( new Subscribers_Filters( 2 ) )->resolve( [ 'status' => [ 'active' ] ] );

		$this->assertCount( 2, $include );
		$this->assertEmpty( array_diff( $include, $holders ) );
	}

	/**
	 * Without a cap, the include set holds every matching reader.
	 */
	public function test_resolve_uncapped_returns_every_holder() {
		$holders = $this->create_active_holders( 3 );

		[ $include ] = ( new Subscribers_Filters( PHP_INT_MAX ) )->resolve( [ 'status' => [ 'active' ] ] );

		$this->assertCount( 3, $include );
		$this->assertEqualsCanonicalizing( $holders, $include );
	}

	/**
	 * With no filter applied, nothing restricts the list.
	 */
	public function test_resolve_without_filters_returns_null_include() {
		$this->create_active_holders( 1 );

		[ $include, $exclude ] = ( new Subscribers_Filters( PHP_INT_MAX ) )->resolve( [] );

		$this->assertNull( $include );
		$this->assertSame( [], $exclude );
	}

	/**
	 * Sorting by name asks for the shown-name sort, and only then.
	 */
	public function test_reader_query_args_name_sort_sets_shown_name_flag() {
		$args = Subscribers_Filters::reader_query_args(
			[
				'orderby' => 'name',
				'order'   => 'asc',
			]
		);

		$this->assertTrue( $args['newspack_order_by_shown_name'] );
		$this->assertSame( 'display_name', $args['orderby'] );
		$this->assertSame( 'ASC', $args['order'] );
		$this->assertArrayNotHasKey( 'newspack_order_by_shown_name', Subscribers_Filters::reader_query_args( [ 'orderby' => 'registered' ] ) );
	}
}
