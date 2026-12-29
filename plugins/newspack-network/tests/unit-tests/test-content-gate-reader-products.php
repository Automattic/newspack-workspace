<?php
/**
 * Class TestContentGateReaderProducts
 *
 * @package Newspack_Network
 */

use Newspack_Network\Content_Gate\Access;
use Newspack_Network\Incoming_Events\Reader_Product_Changed;
use Newspack_Network\Incoming_Events\Product_Updated;
use Newspack_Network\Woocommerce\Product_Admin;

/**
 * Access granted by a seat on another site's group subscription or a paid one-time order there.
 */
class TestContentGateReaderProducts extends WP_UnitTestCase {

	const SITE = 'https://other.example.test';

	/**
	 * Reader under test.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * Local subscription product tagged 'premium'.
	 *
	 * @var int
	 */
	private $premium_product;

	/**
	 * Local one-time product tagged 'annual-pass'.
	 *
	 * @var int
	 */
	private $pass_product;

	/**
	 * A reader, two tagged local products, and the other site's synced products.
	 */
	public function set_up() {
		parent::set_up();
		$this->user_id         = self::factory()->user->create();
		$this->premium_product = self::factory()->post->create( [ 'post_type' => 'product' ] );
		$this->pass_product    = self::factory()->post->create( [ 'post_type' => 'product' ] );
		update_post_meta( $this->premium_product, Product_Admin::NETWORK_ID_META_KEY, 'premium' );
		update_post_meta( $this->pass_product, Product_Admin::NETWORK_ID_META_KEY, 'annual-pass' );
		update_option(
			Product_Updated::OPTION_NAME,
			[
				self::SITE => [
					7  => [ 'network_id' => 'premium' ],
					30 => [ 'network_id' => 'annual-pass' ],
					31 => [ 'network_id' => '' ],
				],
			],
			false
		);
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		delete_option( Product_Updated::OPTION_NAME );
		parent::tear_down();
	}

	/**
	 * Store a product record for the reader.
	 *
	 * @param string $key    Record key.
	 * @param array  $record Record.
	 */
	private function record( $key, $record ) {
		$records                       = Reader_Product_Changed::get_user_products( $this->user_id );
		$records[ self::SITE ][ $key ] = $record;
		update_user_meta( $this->user_id, Reader_Product_Changed::USER_PRODUCTS_META_KEY, $records );
	}

	/**
	 * A seat record.
	 *
	 * @param string $status     Status.
	 * @param int    $product_id Product on the other site.
	 */
	private function seat( $status, $product_id = 7 ) {
		$this->record(
			'group:90',
			[
				'type'     => 'group',
				'id'       => 90,
				'status'   => $status,
				'products' => [ $product_id => [ 'id' => $product_id ] ],
			]
		);
	}

	/**
	 * A purchase record.
	 *
	 * @param int    $days_ago   Age in days.
	 * @param string $status     Status.
	 * @param int    $product_id Product on the other site.
	 */
	private function purchase( $days_ago, $status = 'completed', $product_id = 30 ) {
		$this->record(
			'order:86',
			[
				'type'         => 'purchase',
				'id'           => 86,
				'status'       => $status,
				'purchased_at' => time() - $days_ago * DAY_IN_SECONDS,
				'products'     => [ $product_id => [ 'id' => $product_id ] ],
			]
		);
	}

	/**
	 * Whether the subscription rule passes.
	 *
	 * @param bool $strict Strict.
	 * @return bool
	 */
	private function subscription_passes( $strict = false ) {
		return Access::check_network_subscriptions( false, $this->user_id, [ $this->premium_product ], $strict );
	}

	/**
	 * Whether the one-time rule passes.
	 *
	 * @param int    $duration_value Duration.
	 * @param string $duration_unit  Unit.
	 * @return bool
	 */
	private function one_time_passes( $duration_value, $duration_unit ) {
		return Access::check_network_one_time_purchases(
			false,
			$this->user_id,
			[
				'product_ids'    => [ $this->pass_product ],
				'duration_value' => $duration_value,
				'duration_unit'  => $duration_unit,
			]
		);
	}

	/**
	 * An active or pending-cancel seat grants access; an ended one doesn't.
	 */
	public function test_seat_status_decides_access() {
		$this->seat( 'active' );
		$this->assertTrue( $this->subscription_passes() );
		$this->seat( 'pending-cancel' );
		$this->assertTrue( $this->subscription_passes() );
		$this->seat( 'cancelled' );
		$this->assertFalse( $this->subscription_passes() );
	}

	/**
	 * A seat for a product with another Network ID grants nothing.
	 */
	public function test_seat_with_other_network_id_denies_access() {
		$this->seat( 'active', 31 );
		$this->assertFalse( $this->subscription_passes() );
	}

	/**
	 * A strict check counts only subscriptions the reader owns, so access attribution
	 * can label a seat as group access.
	 */
	public function test_strict_check_ignores_seats() {
		$this->seat( 'active' );
		$this->assertFalse( $this->subscription_passes( true ) );
	}

	/**
	 * The registration's argument count is what carries `$strict` to the callback.
	 */
	public function test_strict_check_ignores_seats_through_the_filter() {
		$this->seat( 'active' );
		$this->assertFalse( apply_filters( 'newspack_access_rules_has_active_subscription', false, $this->user_id, [ $this->premium_product ], true ) );
		$this->assertTrue( apply_filters( 'newspack_access_rules_has_active_subscription', false, $this->user_id, [ $this->premium_product ], false ) );
	}

	/**
	 * A paid order grants access within the rule's duration, counted from the purchase.
	 */
	public function test_purchase_within_duration_grants_access() {
		$this->purchase( 10 );
		$this->assertTrue( $this->one_time_passes( 30, 'days' ) );
		$this->assertFalse( $this->one_time_passes( 5, 'days' ) );
	}

	/**
	 * Month durations and lifetime access behave as the local rule does.
	 */
	public function test_purchase_month_and_forever_durations() {
		$this->purchase( 300 );
		$this->assertTrue( $this->one_time_passes( 12, 'months' ) );
		$this->assertFalse( $this->one_time_passes( 6, 'months' ) );
		$this->assertTrue( $this->one_time_passes( 0, 'forever' ) );
	}

	/**
	 * Month passes near a month's end, as local dates in the site timezone.
	 *
	 * @return array[] Timezone, purchase date, months, end date.
	 */
	public function data_month_pass_ends() {
		return [
			'bought just after a shorter month'       => [ 'UTC', '2027-03-02 12:00', 1, '2027-04-02 12:00' ],
			'January 31 ends with February'           => [ 'UTC', '2027-01-31 12:00', 1, '2027-03-01 00:00' ],
			'February 29 ends with a 28-day February' => [ 'UTC', '2028-02-29 12:00', 12, '2029-03-01 00:00' ],
			'already the next month in UTC'           => [ 'America/New_York', '2027-02-28 22:00', 1, '2027-03-28 22:00' ],
		];
	}

	/**
	 * A month pass bought on another site ends when newspack-plugin's rule would end it:
	 * at the same local date N months later, or with the last day of that month.
	 *
	 * @dataProvider data_month_pass_ends
	 *
	 * @param string $timezone  Site timezone.
	 * @param string $purchased Local purchase date.
	 * @param int    $months    Months of access.
	 * @param string $ends      Local date access ends.
	 */
	public function test_month_pass_lasts_until_the_same_date_or_the_end_of_the_month( $timezone, $purchased, $months, $ends ) {
		update_option( 'timezone_string', $timezone );
		$purchased  = ( new DateTimeImmutable( $purchased, wp_timezone() ) )->getTimestamp();
		$ends       = ( new DateTimeImmutable( $ends, wp_timezone() ) )->getTimestamp();
		// The public check always measures from the current time, so fixed dates need the private method.
		$get_cutoff = new ReflectionMethod( Access::class, 'get_one_time_purchase_cutoff' );
		$get_cutoff->setAccessible( true );
		$rule = [
			'duration_value' => $months,
			'duration_unit'  => 'months',
		];

		for ( $now = $purchased; $now < $ends; $now += HOUR_IN_SECONDS ) {
			$this->assertLessThan( $purchased, $get_cutoff->invoke( null, $rule, $now ), 'Access must hold at ' . wp_date( 'c', $now ) );
		}
		$this->assertLessThan( $purchased, $get_cutoff->invoke( null, $rule, $ends - 1 ) );
		$this->assertGreaterThanOrEqual( $purchased, $get_cutoff->invoke( null, $rule, $ends ) );
	}

	/**
	 * A paid order with no recorded date can't be placed in time, so it fails closed for
	 * finite rules; a lifetime rule has no time to check and still passes.
	 */
	public function test_purchase_without_a_date_denies_finite_rules() {
		$this->record(
			'order:86',
			[
				'type'         => 'purchase',
				'id'           => 86,
				'status'       => 'completed',
				'purchased_at' => 0,
				'products'     => [ 30 => [ 'id' => 30 ] ],
			]
		);
		$this->assertFalse( $this->one_time_passes( 30, 'days' ) );
		$this->assertFalse( $this->one_time_passes( 12, 'months' ) );
		$this->assertTrue( $this->one_time_passes( 0, 'forever' ) );
	}

	/**
	 * A misconfigured duration fails closed.
	 */
	public function test_purchase_with_misconfigured_duration_denies_access() {
		$this->purchase( 1 );
		$this->assertFalse( $this->one_time_passes( 0, 'days' ) );
		$this->assertFalse( $this->one_time_passes( 5, 'years' ) );
	}

	/**
	 * An order that is no longer paid (refunded, cancelled, pending) grants nothing.
	 */
	public function test_unpaid_order_grant_denies_access() {
		foreach ( [ 'refunded', 'cancelled', 'pending', 'trash' ] as $status ) {
			$this->purchase( 1, $status );
			$this->assertFalse( $this->one_time_passes( 30, 'days' ), $status );
		}
	}

	/**
	 * A purchase whose product has no synced Network ID grants nothing.
	 */
	public function test_purchase_grant_without_synced_network_id_denies_access() {
		$this->purchase( 1, 'completed', 31 );
		$this->assertFalse( $this->one_time_passes( 30, 'days' ) );
	}

	/**
	 * A purchase never satisfies a subscription rule, and a seat never satisfies a one-time rule.
	 */
	public function test_grant_types_are_not_interchangeable() {
		$this->purchase( 1, 'completed', 7 );
		$this->assertFalse( $this->subscription_passes() );
		$this->seat( 'active', 30 );
		$this->assertFalse( $this->one_time_passes( 30, 'days' ) );
	}

	/**
	 * A local result that already passed is left alone.
	 */
	public function test_local_result_passes_through() {
		$this->assertTrue( Access::check_network_one_time_purchases( true, $this->user_id, [ 'product_ids' => [ $this->pass_product ] ] ) );
	}

	/**
	 * The one-time filter is hooked with every argument newspack-plugin passes it.
	 */
	public function test_one_time_filter_passes_a_stored_purchase() {
		$this->purchase( 5 );
		$rule = [
			'product_ids'    => [ $this->pass_product ],
			'duration_value' => 30,
			'duration_unit'  => 'days',
		];

		$this->assertTrue( apply_filters( 'newspack_access_rules_has_one_time_purchase', false, $this->user_id, $rule ) );
		$this->assertFalse( apply_filters( 'newspack_access_rules_has_one_time_purchase', false, $this->user_id, array_merge( $rule, [ 'duration_value' => 1 ] ) ) );
	}
}
