<?php
/**
 * Tests for the Subscribers wizard's Support and Donation classifier.
 *
 * @package Newspack\Tests
 */

use Newspack\Donations;
use Newspack\Subscribers_Support;
use Newspack\WooCommerce_Products;

/**
 * Subscribers_Support.
 *
 * @group WooCommerce_Subscriptions_Integration
 * @group subscribers-wizard
 */
class Test_Subscribers_Support extends WP_UnitTestCase {

	/**
	 * Include the WC mocks before the class boots.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__, 3 ) . '/mocks/wc-mocks.php';
	}

	/**
	 * Leave no mock state to other classes.
	 */
	public function tear_down() {
		$GLOBALS['wcs_mock_hpos_enabled']  = false;
		$GLOBALS['subscriptions_database'] = [];
		$GLOBALS['orders_database']        = [];
		parent::tear_down();
	}

	/**
	 * A row as Subscribers_Index::subscription_facts() returns it.
	 *
	 * @param string $status   Raw status.
	 * @param string $ended    When it ended, or '' for no date.
	 * @param bool   $donation Whether it's a donation.
	 * @param bool   $unpaid   Whether its parent order was never paid.
	 * @param int    $id       Subscription ID.
	 * @param int    $user_id  Reader.
	 *
	 * @return array
	 */
	private static function sub( string $status, string $ended = '', bool $donation = false, bool $unpaid = false, int $id = 1, int $user_id = 7 ): array {
		return compact( 'user_id', 'id', 'status', 'donation', 'unpaid' ) + [ 'ended' => (int) strtotime( $ended ) ];
	}

	/**
	 * Cases for test_classify(), where gift 900 is given on the date named.
	 *
	 * @return array[]
	 */
	public static function classify_cases(): array {
		return [
			'active plan'                        => [ [ self::sub( 'active' ) ], '', 'active', null, true ],
			'on-hold plan'                       => [ [ self::sub( 'on-hold' ) ], '', 'active', null, true ],
			'plan pending cancellation'          => [ [ self::sub( 'pending-cancel', '2027-01-01' ) ], '', 'active', null, true ],
			'live plan, unpaid'                  => [ [ self::sub( 'on-hold', unpaid: true ) ], '', 'active', null, true ],
			'pending plan'                       => [ [ self::sub( 'pending', unpaid: true ) ], '', 'never', null, true ],
			'pending donation'                   => [ [ self::sub( 'pending', donation: true ) ], '', 'never', null, false ],
			'switched plan'                      => [ [ self::sub( 'switched', '2026-02-01' ) ], '', 'never', null, false ],
			'cancelled plan, unpaid'             => [ [ self::sub( 'cancelled', '2026-02-01', unpaid: true ) ], '', 'never', null, false ],
			'expired donation, unpaid'           => [ [ self::sub( 'expired', '2026-02-01', donation: true, unpaid: true ) ], '', 'never', null, false ],
			'cancelled plan'                     => [ [ self::sub( 'cancelled', '2026-02-01' ) ], '', 'cancelled', null, true ],
			'expired plan'                       => [ [ self::sub( 'expired', '2026-02-01' ) ], '', 'lapsed', null, true ],
			'ended plan with no date'            => [ [ self::sub( 'expired' ) ], '', 'lapsed', null, true ],
			'live beats a later ending'          => [ [ self::sub( 'active' ), self::sub( 'cancelled', '2026-11-01' ) ], '', 'active', null, true ],
			'cancelled, then expired'            => [ [ self::sub( 'cancelled', '2026-02-01' ), self::sub( 'expired', '2026-10-01' ) ], '', 'lapsed', null, true ],
			'expired, then cancelled'            => [ [ self::sub( 'cancelled', '2026-10-01' ), self::sub( 'expired', '2026-02-01' ) ], '', 'cancelled', null, true ],
			'cancelled as another expired'       => [ [ self::sub( 'cancelled', '2026-02-01' ), self::sub( 'expired', '2026-02-01' ) ], '', 'cancelled', null, true ],
			'expired as another was cancelled'   => [ [ self::sub( 'expired', '2026-02-01' ), self::sub( 'cancelled', '2026-02-01' ) ], '', 'cancelled', null, true ],
			'gift 12 months ago'                 => [ [], '2025-11-30 12:00:00', 'active', [ '2025-11-30 12:00:00', 900, 'one-time', false ], false ],
			'gift a second earlier'              => [ [], '2025-11-30 11:59:59', 'lapsed', [ '2025-11-30 11:59:59', 900, 'one-time', false ], false ],
			'gift past a filtered window'        => [ [], '2026-05-30', 'lapsed', [ '2026-05-30', 900, 'one-time', false ], false, 6 ],
			'gift in the shortest window'        => [ [], '2026-11-01', 'active', [ '2026-11-01', 900, 'one-time', false ], false, 0 ],
			'gift that outlasted a plan'         => [ [ self::sub( 'cancelled', '2025-12-30' ) ], '2025-10-30', 'lapsed', [ '2025-10-30', 900, 'one-time', false ], true ],
			'plan that outlasted a gift'         => [ [ self::sub( 'cancelled', '2026-11-01' ) ], '2025-10-30', 'cancelled', [ '2025-10-30', 900, 'one-time', false ], true ],
			'active donation'                    => [ [ self::sub( 'active', donation: true ) ], '', 'active', [ '', 1, 'recurring', false ], false ],
			'active beats on hold'               => [ [ self::sub( 'active', donation: true ), self::sub( 'on-hold', donation: true, id: 2 ) ], '', 'active', [ '', 1, 'recurring', false ], false ],
			'higher ID of two active'            => [ [ self::sub( 'active', donation: true, id: 3 ), self::sub( 'active', donation: true, id: 2 ) ], '', 'active', [ '', 3, 'recurring', false ], false ],
			'on hold beats a gift in the window' => [ [ self::sub( 'on-hold', donation: true ) ], '2026-11-01', 'active', [ '', 1, 'recurring', true ], false ],
			'gift in the window beats an ending' => [ [ self::sub( 'cancelled', '2026-11-15', donation: true ) ], '2026-11-01', 'active', [ '2026-11-01', 900, 'one-time', false ], false ],
			'ending beats an older gift'         => [ [ self::sub( 'cancelled', '2025-01-01', donation: true ) ], '2025-11-01', 'lapsed', [ '2025-01-01', 1, 'former', false ], false ],
			'later of two endings'               => [ [ self::sub( 'expired', '2026-03-01', donation: true ), self::sub( 'cancelled', '2026-02-01', donation: true, id: 2 ) ], '', 'lapsed', [ '2026-03-01', 1, 'former', false ], false ],
			'lost plan beside a live donation'   => [ [ self::sub( 'cancelled', '2026-11-01' ), self::sub( 'active', donation: true, id: 2 ) ], '', 'active', [ '', 2, 'recurring', false ], true ],
		];
	}

	/**
	 * A reader gets one Support value, at most one donation, and whether they ever had a plan.
	 *
	 * @dataProvider classify_cases
	 *
	 * @param array[]    $subscriptions Subscription rows.
	 * @param string     $gift          Gift date, or '' for no gift.
	 * @param string     $support       Expected Support value.
	 * @param array|null $donation      Expected donation: date, ID, kind and whether it's on hold.
	 * @param bool       $plan_ever     Expected planEver.
	 * @param int|null   $months        Filtered gift window, or null for the default.
	 */
	public function test_classify( array $subscriptions, string $gift, string $support, ?array $donation, bool $plan_ever, ?int $months = null ) {
		if ( $donation ) {
			$donation[0] = (int) strtotime( $donation[0] );
			$donation    = array_combine( [ 'date', 'id', 'kind', 'onHold' ], $donation );
		}
		$gift = [
			'user_id'  => 7,
			'order_id' => 900,
			'date'     => (int) strtotime( $gift ),
		];
		add_filter( 'newspack_subscribers_gift_window_months', fn( $default ) => $months ?? $default );
		$readers = Subscribers_Support::classify( $subscriptions, $gift['date'] ? [ $gift ] : [], strtotime( '2026-11-30 12:00:00' ) );
		$this->assertSame( [ $support, $donation, $plan_ever ], array_values( $readers[7] ?? [ 'never', null, false ] ) );
	}

	/**
	 * Wanted values make a set to include, or one to leave out when they cover readers with no facts.
	 *
	 * @testWith [["active"], [0, 3], []]
	 *           [["active", "lapsed"], [0, 1, 3], []]
	 *           [["cancelled"], [], []]
	 *           [["never"], null, [0, 1, 3]]
	 *           [["never", "lapsed"], null, [0, 3]]
	 *
	 * @param string[]   $wanted  Wanted values.
	 * @param int[]|null $include Expected readers to include, or null for no limit.
	 * @param int[]      $exclude Expected readers to leave out.
	 */
	public function test_user_set( array $wanted, ?array $include, array $exclude ) {
		$this->assertSame( compact( 'include', 'exclude' ), Subscribers_Support::user_set( [ 'active', 'lapsed', 'never', 'active' ], $wanted ) );
	}

	/**
	 * The readers' subscriptions, gifts and network subscriptions are classified together, as of today.
	 */
	public function test_for_users() {
		[ $giver, $donor, $elsewhere ] = self::factory()->user->create_many( 3 );
		$product                       = self::factory()->post->create( [ 'post_type' => 'product' ] );
		$items                         = [ new WC_Order_Item_Product( [ 'product_id' => $product ] ) ];
		update_post_meta( $product, WooCommerce_Products::DONATION_FLAG_META_KEY, wc_bool_to_string( true ) );

		$GLOBALS['wcs_mock_hpos_enabled']  = true;
		$GLOBALS['subscriptions_database'] = [];
		$GLOBALS['orders_database']        = [];
		wc_create_order(
			[
				'customer_id'  => $giver,
				'status'       => 'completed',
				'date_created' => gmdate( 'Y-m-d H:i:s', strtotime( '-13 months' ) ),
				'items'        => $items,
			]
		);
		wcs_create_subscription(
			[
				'id'             => 1000,
				'customer_id'    => $donor,
				'status'         => 'active',
				'billing_period' => 'month',
				'items'          => $items,
			]
		);
		$read  = fn( ?array $user_ids ) => array_map(
			fn( $reader ) => [ $reader['support'], $reader['donation']['kind'] ?? null, $reader['planEver'] ],
			Subscribers_Support::for_users( $user_ids, [ self::sub( 'active', user_id: $elsewhere ) ] )
		);
		$gave  = [ 'lapsed', 'one-time', false ];
		$gives = [ 'active', 'recurring', false ];
		$plan  = [ 'active', null, true ];

		$this->assertTrue( Subscribers_Support::tracks_donations() );
		$this->assertEquals( array_combine( [ $giver, $donor, $elsewhere ], [ $gave, $gives, $plan ] ), $read( null ) );
		$this->assertEquals( [ $elsewhere => $plan ], $read( [ $elsewhere ] ) );

		// With another donation platform, a donation subscription is a plan and gifts don't count.
		update_option( Donations::NEWSPACK_READER_REVENUE_PLATFORM, 'nrh' );
		$this->assertFalse( Subscribers_Support::tracks_donations() );
		$this->assertEquals( array_combine( [ $donor, $elsewhere ], [ $plan, $plan ] ), $read( null ) );
	}
}
