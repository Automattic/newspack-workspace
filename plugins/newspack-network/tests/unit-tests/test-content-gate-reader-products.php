<?php
/**
 * Class TestContentGateReaderProducts
 *
 * @package Newspack_Network
 */

use Newspack_Network\Content_Gate\Access;
use Newspack_Network\Incoming_Events\Reader_Product_Changed;
use Newspack_Network\Incoming_Events\Product_Updated;
use Newspack_Network\Incoming_Events\Subscription_Changed;
use Newspack_Network\Woocommerce\Product_Admin;

/**
 * Access granted by a seat on another site's group subscription or a paid one-time order there.
 */
class TestContentGateReaderProducts extends WP_UnitTestCase {

	const SITE = 'https://other.example.test';

	const EVERY_KIND = [
		'purchase'     => true,
		'subscription' => true,
		'seat'         => true,
	];

	const NO_KIND = [
		'purchase'     => false,
		'subscription' => false,
		'seat'         => false,
	];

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

	/**
	 * A local product with one variation.
	 *
	 * @param string $network_id           The product's Network ID.
	 * @param string $variation_network_id The variation's own Network ID.
	 * @return int[] Product ID and variation ID.
	 */
	private function product_with_variation( $network_id, $variation_network_id ) {
		$product_id   = self::factory()->post->create( [ 'post_type' => 'product' ] );
		$variation_id = self::factory()->post->create(
			[
				'post_type'   => 'product_variation',
				'post_parent' => $product_id,
			]
		);
		update_post_meta( $product_id, Product_Admin::NETWORK_ID_META_KEY, $network_id );
		update_post_meta( $variation_id, Product_Admin::NETWORK_ID_META_KEY, $variation_network_id );
		return [ $product_id, $variation_id ];
	}

	/**
	 * Sync the other site's product 40, linked as 'pass', with variation 41 linked as
	 * 'pass-week' and variation 42 without an ID of its own.
	 *
	 * @param string $second_id Own Network ID for variation 42.
	 */
	private function sync_product_with_variations( $second_id = '' ) {
		update_option(
			Product_Updated::OPTION_NAME,
			[
				self::SITE => [
					40 => [
						'name'          => 'Pass',
						'network_id'    => 'pass',
						'variation_ids' => [ 41, 42 ],
					],
					41 => [
						'network_id'           => 'pass',
						'parent_id'            => 40,
						'variation_network_id' => 'pass-week',
					],
					42 => [
						'network_id'           => 'pass',
						'parent_id'            => 40,
						'variation_network_id' => $second_id,
					],
				],
			],
			false
		);
	}

	/**
	 * Which kinds of holding on the other site satisfy a rule naming one local product.
	 *
	 * An order's record lists the parent product beside the variation, as its event does.
	 *
	 * @param int $rule_product_id Product or variation the rule names.
	 * @param int $bought_id       Variation of product 40 held on the other site.
	 * @return bool[] Keyed by kind.
	 */
	private function rule_results( $rule_product_id, $bought_id ) {
		$this->seat( 'active', $bought_id );
		$this->record(
			'order:86',
			[
				'type'         => 'purchase',
				'id'           => 86,
				'status'       => 'completed',
				'purchased_at' => time() - DAY_IN_SECONDS,
				'products'     => [
					$bought_id => [ 'id' => $bought_id ],
					40         => [ 'id' => 40 ],
				],
			]
		);
		update_user_meta(
			$this->user_id,
			Subscription_Changed::USER_SUBSCRIPTIONS_META_KEY,
			[
				self::SITE => [
					70 => [
						'id'       => 70,
						'status'   => 'active',
						'products' => [ $bought_id => [ 'id' => $bought_id ] ],
					],
				],
			]
		);
		$rule = [
			'product_ids'   => [ $rule_product_id ],
			'duration_unit' => 'forever',
		];
		return [
			'purchase'     => Access::check_network_one_time_purchases( false, $this->user_id, $rule ),
			'subscription' => Access::check_network_subscriptions( false, $this->user_id, [ $rule_product_id ], true ),
			'seat'         => in_array( 'group', array_column( Access::get_network_subscription_matches( $this->user_id, [ $rule_product_id ] ), 'type' ), true ),
		];
	}

	/**
	 * A rule naming the product admits holders of any of its variations, whether or not
	 * a variation has a Network ID of its own.
	 */
	public function test_rule_naming_the_product_admits_every_variation() {
		$this->sync_product_with_variations();
		[ $product_id ] = $this->product_with_variation( 'pass', 'pass-week' );

		foreach ( [ 41, 42 ] as $bought_id ) {
			$this->assertSame( self::EVERY_KIND, $this->rule_results( $product_id, $bought_id ), "Variation $bought_id" );
		}
	}

	/**
	 * A product that isn't linked is sold on this site only, so nothing held elsewhere
	 * satisfies a rule naming its variation, even one that shares a Network ID.
	 */
	public function test_rule_on_an_unlinked_product_ignores_other_sites() {
		$this->sync_product_with_variations();
		[ , $variation_id ] = $this->product_with_variation( '', 'pass-week' );

		$this->assertSame( self::NO_KIND, $this->rule_results( $variation_id, 41 ) );
	}

	/**
	 * Once both sites have given their variations Network IDs, a rule naming a variation
	 * admits holders of that variation only.
	 */
	public function test_rule_naming_a_variation_admits_only_that_variation() {
		$this->sync_product_with_variations( 'pass-month' );
		[ , $variation_id ] = $this->product_with_variation( 'pass', 'pass-week' );

		$this->assertSame( self::EVERY_KIND, $this->rule_results( $variation_id, 41 ) );
		$this->assertSame( self::NO_KIND, $this->rule_results( $variation_id, 42 ) );
	}

	/**
	 * While either side has no ID of its own, the rule goes by the product's, so readers
	 * keep access while a publisher works through the sites.
	 */
	public function test_variation_without_an_id_on_either_side_matches_by_product() {
		$this->sync_product_with_variations();
		[ , $identified ]   = $this->product_with_variation( 'pass', 'pass-week' );
		[ , $unidentified ] = $this->product_with_variation( 'pass', '' );

		$this->assertSame( self::EVERY_KIND, $this->rule_results( $identified, 42 ), 'The other site has no ID.' );
		$this->assertSame( self::EVERY_KIND, $this->rule_results( $unidentified, 41 ), 'This site has no ID.' );
	}

	/**
	 * An order can hold a variation and an unrelated product. The variation's ID answers for
	 * its own product only.
	 */
	public function test_identified_variation_leaves_other_products_in_the_order_alone() {
		$this->sync_product_with_variations( 'pass-month' );
		$products                     = get_option( Product_Updated::OPTION_NAME );
		$products[ self::SITE ][50] = [ 'network_id' => 'archive' ];
		update_option( Product_Updated::OPTION_NAME, $products, false );
		[ , $archive_variation ] = $this->product_with_variation( 'archive', 'archive-week' );
		[ , $month_variation ]   = $this->product_with_variation( 'pass', 'pass-month' );
		$this->record(
			'order:87',
			[
				'type'         => 'purchase',
				'id'           => 87,
				'status'       => 'completed',
				'purchased_at' => time() - DAY_IN_SECONDS,
				'products'     => [
					41 => [ 'id' => 41 ],
					40 => [ 'id' => 40 ],
					50 => [ 'id' => 50 ],
				],
			]
		);
		$passes = fn( $id ) => Access::check_network_one_time_purchases(
			false,
			$this->user_id,
			[
				'product_ids'   => [ $id ],
				'duration_unit' => 'forever',
			]
		);

		$this->assertTrue( $passes( $archive_variation ) );
		$this->assertFalse( $passes( $month_variation ) );
	}

	/**
	 * The gate editor's notice for a rule naming one product.
	 *
	 * @param int $product_id Product or variation.
	 * @return string|null
	 */
	private function notice( $product_id ) {
		$options = apply_filters( 'newspack_access_rule_options', [ [ 'value' => $product_id ] ], 'one_time_purchase' );
		return $options[0]['notice'] ?? null;
	}

	/**
	 * The gate editor names the sites where a variation is still matched by its product,
	 * until every one has set its IDs. A rule naming the product itself needs none.
	 */
	public function test_editor_notice_names_the_sites_missing_variation_ids() {
		update_option( 'blogname', 'This Site' );
		$this->sync_product_with_variations();
		[ $product_id, $identified ] = $this->product_with_variation( 'pass', 'pass-week' );
		[ , $unidentified ]          = $this->product_with_variation( 'pass', '' );

		$this->assertStringContainsString( 'other.example.test', $this->notice( $identified ) );
		$this->assertStringNotContainsString( 'This Site', $this->notice( $identified ) );
		$this->assertStringContainsString( 'This Site', $this->notice( $unidentified ) );
		$this->assertNull( $this->notice( $product_id ) );

		$this->sync_product_with_variations( 'pass-month' );
		$this->assertNull( $this->notice( $identified ) );
		$this->assertStringNotContainsString( 'other.example.test', $this->notice( $unidentified ) );
	}

	/**
	 * A variation with another ID doesn't count as this one, so the editor says so when a
	 * site has no matching ID.
	 */
	public function test_editor_notice_names_the_sites_without_a_matching_variation() {
		$this->sync_product_with_variations( 'pass-month' );
		[ , $variation_id ] = $this->product_with_variation( 'pass', 'pass-wk' );

		$this->assertStringContainsString( 'No variation of', $this->notice( $variation_id ) );
		$this->assertStringContainsString( 'on: other.example.test', $this->notice( $variation_id ) );

		// A variation there that still has no ID doesn't hide it: the one with another ID is refused already.
		$this->sync_product_with_variations();
		$this->assertSame( self::NO_KIND, $this->rule_results( $variation_id, 41 ) );
		$this->assertStringContainsString( 'missing on: other.example.test', $this->notice( $variation_id ) );
		$this->assertStringContainsString( 'No variation of', $this->notice( $variation_id ) );

		// Neither does another site still missing IDs.
		$this->sync_product_with_variations( 'pass-month' );
		$products                             = get_option( Product_Updated::OPTION_NAME );
		$products['https://third.example.test'] = [
			60 => [
				'name'       => 'Pass',
				'network_id' => 'pass',
			],
		];
		update_option( Product_Updated::OPTION_NAME, $products, false );
		$this->assertStringContainsString( 'missing on: third.example.test', $this->notice( $variation_id ) );
		$this->assertStringContainsString( 'on: other.example.test', $this->notice( $variation_id ) );
	}

	/**
	 * Only variations a publisher can still edit need an ID: not deleted ones, and not a
	 * product sold without variations. A site that hasn't reported any is named.
	 */
	public function test_editor_notice_judges_a_site_by_its_current_variations() {
		[ , $variation_id ] = $this->product_with_variation( 'pass', 'pass-week' );
		$this->sync_product_with_variations();
		$products = get_option( Product_Updated::OPTION_NAME );

		$products[ self::SITE ][40]['variation_ids'] = [ 41 ];
		update_option( Product_Updated::OPTION_NAME, $products, false );
		$this->assertNull( $this->notice( $variation_id ), 'Variation 42 was deleted.' );

		$products[ self::SITE ][40]['variation_ids'] = [];
		update_option( Product_Updated::OPTION_NAME, $products, false );
		$this->assertNull( $this->notice( $variation_id ), 'The product has no variations.' );

		unset( $products[ self::SITE ][40]['variation_ids'] );
		update_option( Product_Updated::OPTION_NAME, $products, false );
		$this->assertStringContainsString( 'missing on: other.example.test', $this->notice( $variation_id ), 'The site has not reported its variations.' );
	}

	/**
	 * A product no other site sells can't be matched there, so its variations need no ID.
	 */
	public function test_editor_notice_is_absent_when_no_other_site_links_the_product() {
		$this->sync_product_with_variations();
		[ , $variation_id ] = $this->product_with_variation( 'only-here', '' );
		$this->assertNull( $this->notice( $variation_id ) );
	}
}
