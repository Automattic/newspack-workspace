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
use Newspack\Subscribers_Wizard;

require_once dirname( __DIR__, 2 ) . '/export/traits/trait-readers-export-fixtures.php';

/**
 * Only the cap differs between callers; the rules don't.
 *
 * @group WooCommerce_Subscriptions_Integration
 * @group subscribers-wizard
 */
class Test_Subscribers_Filters extends WP_UnitTestCase {

	use Readers_Export_Fixtures;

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
		global $wcs_mock_subscription_search_results, $wcs_mock_orders_with_meta_query_args;
		$wcs_mock_subscription_search_results = [];
		$wcs_mock_orders_with_meta_query_args = null;
		unset( $GLOBALS['wcs_mock_orders_with_meta_query_result'] );
		\WCS_Customer_Store::$mock_user_subscription_ids = [];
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
	 * Caps the filters can be built with, and how many of three holders each lets through.
	 *
	 * @return array[]
	 */
	public function data_include_caps(): array {
		return [
			'below the holder count' => [ 2, 2 ],
			'PHP_INT_MAX as the cap' => [ PHP_INT_MAX, 3 ],
		];
	}

	/**
	 * The include set stops at the cap the filters were built with.
	 *
	 * @dataProvider data_include_caps
	 *
	 * @param int $cap      The cap the filters are built with.
	 * @param int $expected How many of the three holders the include set holds.
	 */
	public function test_resolve_caps_include_at_the_given_cap( int $cap, int $expected ) {
		$holders = $this->create_active_holders( 3 );

		[ $include ] = ( new Subscribers_Filters( $cap ) )->resolve( [ 'status' => [ 'active' ] ] );

		$this->assertCount( $expected, $include );
		$this->assertEmpty( array_diff( $include, $holders ) );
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

	/**
	 * The reader's subscription IDs, in the order returned.
	 *
	 * @param int $user_id User ID.
	 * @return array<int,string> Subscription ID => access_through.
	 */
	private function held_by( int $user_id ): array {
		$held = [];
		foreach ( ( new Subscribers_Filters( PHP_INT_MAX ) )->reader_subscriptions( $user_id ) as $row ) {
			$held[ $row['subscription']->get_id() ] = $row['access_through'];
		}
		return $held;
	}

	/**
	 * A gift belongs to its recipient, not its buyer.
	 */
	public function test_reader_subscriptions_gift_belongs_to_recipient() {
		$f = $this->seed_export_fixtures();

		$this->assertSame( [ 206 => 'gift recipient' ], $this->held_by( $f['users']['grace'] ) );
		$this->assertSame( [], $this->held_by( $f['users']['frank'] ) );
	}

	/**
	 * A group's members and its owner each get the subscription, with the group's name.
	 */
	public function test_reader_subscriptions_group_member_and_owner() {
		$f = $this->seed_export_fixtures();

		$this->assertSame( [ 207 => 'group member' ], $this->held_by( $f['users']['ivan'] ) );
		$this->assertSame( [ 207 => 'owner' ], $this->held_by( $f['users']['heidi'] ) );
		$rows = ( new Subscribers_Filters( PHP_INT_MAX ) )->reader_subscriptions( $f['users']['ivan'] );
		$this->assertSame( 'Newsroom Team', $rows[0]['group_name'] );
		$owner_rows = ( new Subscribers_Filters( PHP_INT_MAX ) )->reader_subscriptions( $f['users']['heidi'] );
		$this->assertSame( 'Newsroom Team', $owner_rows[0]['group_name'] );
	}

	/**
	 * An abandoned checkout is left out.
	 */
	public function test_reader_subscriptions_skip_ended_unpaid() {
		$f = $this->seed_export_fixtures();

		$this->assertSame( [ 201 ], array_keys( $this->held_by( $f['users']['alice'] ) ) );
	}

	/**
	 * A manager who is not the owner or a member gets nothing, as in the per-member export.
	 */
	public function test_reader_subscriptions_manager_only_gets_nothing() {
		$f = $this->seed_export_fixtures();
		add_user_meta( $f['users']['leo'], Group_Subscription::GROUP_SUBSCRIPTION_MANAGER_USER_META_KEY, $f['subscriptions']['heidi_group'] );

		$this->assertSame( [], $this->held_by( $f['users']['leo'] ) );
	}

	/**
	 * A gift whose recipient has no account stays with the buyer.
	 */
	public function test_reader_subscriptions_gift_without_recipient_account_keeps_owner() {
		$f = $this->seed_export_fixtures();
		\WCS_Gifting::$recipients[ $f['subscriptions']['gift_to_grace'] ] = 999999;

		$this->assertSame( [ 206 => 'owner' ], $this->held_by( $f['users']['frank'] ) );
	}

	/**
	 * A group whose owner's account is gone still lists its members.
	 */
	public function test_reader_subscriptions_deleted_owner_group_still_lists_members() {
		$f = $this->seed_export_fixtures();
		wcs_get_subscription( $f['subscriptions']['heidi_group'] )->set_customer_id( 999999 );

		$this->assertSame( [ 207 => 'group member' ], $this->held_by( $f['users']['ivan'] ) );
		$this->assertSame( [ 207 => 'group member' ], $this->held_by( $f['users']['judy'] ) );
	}

	/**
	 * An owner who is also in the member meta gets the subscription once, as owner.
	 */
	public function test_reader_subscriptions_owner_who_is_also_member_gets_owner_once() {
		$f = $this->seed_export_fixtures();
		add_user_meta( $f['users']['heidi'], Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $f['subscriptions']['heidi_group'] );

		$rows = ( new Subscribers_Filters( PHP_INT_MAX ) )->reader_subscriptions( $f['users']['heidi'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'owner', $rows[0]['access_through'] );
	}

	/**
	 * Whether a fixture subscription passes the filters.
	 *
	 * @param int   $id     Subscription ID.
	 * @param array $params Filters.
	 * @return bool
	 */
	private function passes( int $id, array $params ): bool {
		return ( new Subscribers_Filters( PHP_INT_MAX ) )->subscription_matches( wcs_get_subscription( $id ), $params );
	}

	/**
	 * Publish product posts with the fixtures' IDs and names, which the plan filter looks up by title.
	 * The WooCommerce mock keeps products in memory, so they are not posts until this runs.
	 */
	private function publish_fixture_products(): void {
		foreach ( [
			11 => 'Digital Monthly',
			12 => 'Print Weekly',
			13 => 'Team Plan',
			14 => 'Monthly Giving',
		] as $id => $title ) {
			wp_insert_post(
				[
					'import_id'   => $id,
					'post_type'   => 'product',
					'post_title'  => $title,
					'post_status' => 'publish',
				]
			);
		}
	}

	/**
	 * Status filters use the dashboard's words.
	 */
	public function test_matches_status_uses_dashboard_words() {
		$this->seed_export_fixtures();

		$this->assertTrue( $this->passes( 202, [ 'status' => [ 'active' ] ] ) );
		$this->assertTrue( $this->passes( 205, [ 'status' => [ 'cancelled' ] ] ) );
		$this->assertFalse( $this->passes( 205, [ 'status' => [ 'active' ] ] ) );
	}

	/**
	 * Every filter must pass.
	 */
	public function test_matches_requires_every_filter() {
		$this->seed_export_fixtures();
		$this->publish_fixture_products();

		$this->assertFalse(
			$this->passes(
				203,
				[
					'status' => [ 'on-hold' ],
					'plan'   => [ 'Print Weekly' ],
				] 
			) 
		);
		$this->assertTrue(
			$this->passes(
				203,
				[
					'status' => [ 'on-hold' ],
					'plan'   => [ 'Digital Monthly' ],
				] 
			) 
		);
	}

	/**
	 * The never-subscribed choice keeps donations.
	 */
	public function test_matches_never_subscribed_keeps_donations() {
		$this->seed_export_fixtures();

		$this->assertTrue( $this->passes( 209, [ 'plan' => [ Subscribers_Wizard::NEVER_SUBSCRIBED ] ] ) );
		$this->assertFalse( $this->passes( 201, [ 'plan' => [ Subscribers_Wizard::NEVER_SUBSCRIBED ] ] ) );
	}

	/**
	 * A named plan drops donations.
	 */
	public function test_matches_plan_drops_donations() {
		$this->seed_export_fixtures();
		$this->publish_fixture_products();

		$this->assertFalse( $this->passes( 209, [ 'plan' => [ 'Digital Monthly' ] ] ) );
	}

	/**
	 * Group plans match by the product name, and exclusion drops them.
	 */
	public function test_matches_group_plan_and_plan_exclude() {
		$this->seed_export_fixtures();
		$this->publish_fixture_products();

		$this->assertTrue( $this->passes( 207, [ 'plan' => [ 'Team Plan' ] ] ) );
		$this->assertFalse( $this->passes( 207, [ 'plan_exclude' => [ 'Team Plan' ] ] ) );
		$this->assertTrue( $this->passes( 201, [ 'plan_exclude' => [ 'Team Plan' ] ] ) );
	}

	/**
	 * A subscription on a variation matches its parent's name and its own, as
	 * the screen's plan filter does: it matches a line item whose product or
	 * variation carries the name.
	 */
	public function test_matches_variation_by_parent_or_own_name() {
		$users        = $this->seed_export_fixtures()['users'];
		$subscription = $this->seed_export_variation_fixture( $users['leo'] );

		$this->assertTrue( $this->passes( $subscription, [ 'plan' => [ 'Digital Plus' ] ] ), 'The parent name matches.' );
		$this->assertTrue( $this->passes( $subscription, [ 'plan' => [ 'Digital Plus - Monthly' ] ] ), 'The variation name matches.' );
		$this->assertFalse( $this->passes( $subscription, [ 'plan' => [ 'Digital Plus - Annual' ] ] ), "A sibling variation's name does not." );
		$this->assertFalse( $this->passes( $subscription, [ 'plan_exclude' => [ 'Digital Plus' ] ] ), 'Excluding the parent excludes it.' );
	}

	/**
	 * Complimentary and managed-on filters.
	 */
	public function test_matches_access_and_managed_on() {
		$this->seed_export_fixtures();

		$this->assertTrue( $this->passes( 208, [ 'access' => [ 'complimentary' ] ] ) );
		$this->assertFalse( $this->passes( 201, [ 'access' => [ 'complimentary' ] ] ) );
		$this->assertTrue( $this->passes( 201, [ 'managed_on' => [ Subscribers_Wizard::MANAGED_ON_THIS_SITE ] ] ) );
		$this->assertFalse( $this->passes( 201, [ 'managed_on' => [ 'Some Node' ] ] ) );
	}

	/**
	 * The screen's Managed on set holds plans only, so a donation fails it.
	 */
	public function test_matches_managed_on_drops_donations() {
		$this->seed_export_fixtures();

		$this->assertFalse( $this->passes( 209, [ 'managed_on' => [ Subscribers_Wizard::MANAGED_ON_THIS_SITE ] ] ) );
		$this->assertTrue( $this->passes( 201, [ 'managed_on' => [ Subscribers_Wizard::MANAGED_ON_THIS_SITE ] ] ) );
	}

	/**
	 * A lone string works, and keys that don't apply to a subscription are ignored.
	 */
	public function test_matches_accepts_scalar_params_and_ignores_unknown_keys() {
		$this->seed_export_fixtures();

		$this->assertTrue(
			$this->passes(
				201,
				[
					'status'  => 'active',
					'bogus'   => [ 'x' ],
					'search'  => 'zed',
					'orderby' => 'name',
				] 
			) 
		);
	}

	/**
	 * Which params count as inclusion filters.
	 */
	public function test_has_inclusion_filter() {
		$never = Subscribers_Wizard::NEVER_SUBSCRIBED;

		$this->assertFalse( Subscribers_Filters::has_inclusion_filter( [] ) );
		$this->assertFalse( Subscribers_Filters::has_inclusion_filter( [ 'search' => 'a' ] ) );
		$this->assertFalse( Subscribers_Filters::has_inclusion_filter( [ 'plan' => [ $never ] ] ) );
		$this->assertFalse( Subscribers_Filters::has_inclusion_filter( [ 'plan_exclude' => [ 'Digital Monthly' ] ] ) );
		$this->assertTrue( Subscribers_Filters::has_inclusion_filter( [ 'status' => [ 'active' ] ] ) );
		$this->assertTrue( Subscribers_Filters::has_inclusion_filter( [ 'plan' => [ 'Digital Monthly' ] ] ) );
		$this->assertFalse( Subscribers_Filters::has_inclusion_filter( [ 'plan' => [ $never, 'Digital Monthly' ] ] ), 'Beside "never subscribed", a named plan doesn\'t narrow: readers who never held a plan are listed too.' );
		$this->assertTrue( Subscribers_Filters::has_inclusion_filter( [ 'access' => [ 'complimentary' ] ] ) );
		$this->assertTrue( Subscribers_Filters::has_inclusion_filter( [ 'managed_on' => [ Subscribers_Wizard::MANAGED_ON_THIS_SITE ] ] ) );
	}

	/**
	 * The export's "Print only" option asks for a kind of subscription, as a
	 * plan does, so it counts as an inclusion filter on its own.
	 */
	public function test_print_only_is_an_inclusion_filter() {
		$this->assertTrue( Subscribers_Filters::has_inclusion_filter( [], [ 'print_only' => true ] ) );
		$this->assertFalse( Subscribers_Filters::has_inclusion_filter( [], [ 'print_only' => false ] ) );
		$this->assertFalse( Subscribers_Filters::has_inclusion_filter( [ 'search' => 'a' ], [ 'delimiter' => ',' ] ) );
	}
}
