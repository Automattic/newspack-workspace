<?php
/**
 * Tests the Subscriptions_Tiers "current tier" detection.
 *
 * @package Newspack\Tests
 */

use Newspack\Group_Subscription;
use Newspack\Group_Subscription_Invite;
use Newspack\Group_Subscription_Settings;
use Newspack\Subscriptions_Tiers;

require_once __DIR__ . '/../../../mocks/wc-mocks.php';

/**
 * Test Subscriptions_Tiers::get_current_tier().
 *
 * @group WooCommerce_Subscriptions_Integration
 */
class Newspack_Test_Subscriptions_Tiers extends WP_UnitTestCase {
	/**
	 * Reset the mock databases before each test.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $products_database;
		$subscriptions_database = [];
		$products_database      = [];
		wc_mocks_reset_order_items();
		wc_mocks_reset_notices();
		wp_set_current_user( 0 );
		unset(
			$_REQUEST['switch-subscription'],
			$_REQUEST['item'],
			$_REQUEST['price'],
			$_REQUEST['quantity']
		);
		// Group subscriptions are part of the content-gates feature, and the seats
		// field the picker renders is only offered when it is on.
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
	}

	/**
	 * Reset the current user and request state after each test.
	 */
	public function tear_down() {
		wp_set_current_user( 0 );
		unset(
			$_REQUEST['switch-subscription'],
			$_REQUEST['item'],
			$_REQUEST['price'],
			$_REQUEST['quantity']
		);
		parent::tear_down();
	}

	/**
	 * Build two subscription tier products under a single monthly frequency.
	 *
	 * @return \WC_Product[] [ $basic, $premium ] tier products (ids 101, 102).
	 */
	private function make_tier_products() {
		$basic   = wc_create_mock_product(
			[
				'id'   => 101,
				'type' => 'subscription',
				'name' => 'Basic',
			]
		);
		$premium = wc_create_mock_product(
			[
				'id'   => 102,
				'type' => 'subscription',
				'name' => 'Premium',
			]
		);
		return [ $basic, $premium ];
	}

	/**
	 * An active subscription for a tier product is detected as the current tier.
	 */
	public function test_detects_active_subscription_as_current_tier() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );

		[ $basic, $premium ] = $this->make_tier_products();
		$tiers               = [ 'month_1' => [ $basic, $premium ] ];

		wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'active',
				'products'    => [ 102 ],
			]
		);

		[ $frequency, $product, $subscription ] = Subscriptions_Tiers::get_current_tier( $tiers );

		$this->assertSame( 'month_1', $frequency );
		$this->assertSame( $premium, $product );
		$this->assertNotNull( $subscription );
	}

	/**
	 * A pending-cancel subscription must still be detected as the current tier.
	 *
	 * Regression test for NPPM-2952: the "current tier" detection used a
	 * stricter status filter ('active' only) than the switch-eligibility check
	 * ('active' or 'pending-cancel'). For a pending-cancel subscriber the modal
	 * therefore rendered no "Current" tier, disabling the front-end guard and
	 * allowing a switch to the subscription the reader already owned.
	 */
	public function test_detects_pending_cancel_subscription_as_current_tier() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );

		[ $basic, $premium ] = $this->make_tier_products();
		$tiers               = [ 'month_1' => [ $basic, $premium ] ];

		wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'pending-cancel',
				'products'    => [ 102 ],
			]
		);

		[ $frequency, $product, $subscription ] = Subscriptions_Tiers::get_current_tier( $tiers );

		// The frequency is what drives the "Current" badge and front-end guard, so
		// its absence is exactly the silent failure this regression test pins.
		$this->assertSame( 'month_1', $frequency );
		$this->assertSame( $premium, $product, 'A pending-cancel subscription should be recognized as the current tier.' );
		$this->assertNotNull( $subscription );
	}

	/**
	 * A subscription the user can see but does not own (e.g. injected into
	 * `wcs_get_users_subscriptions` for a group-subscription member) is not their
	 * current tier — matching the ownership test the switch backstop applies.
	 */
	public function test_ignores_subscription_owned_by_another_user() {
		$owner_id  = self::factory()->user->create();
		$member_id = self::factory()->user->create();
		wp_set_current_user( $member_id );

		[ $basic, $premium ] = $this->make_tier_products();
		$tiers               = [ 'month_1' => [ $basic, $premium ] ];

		$owner_subscription = wcs_create_subscription(
			[
				'customer_id' => $owner_id,
				'status'      => 'active',
				'products'    => [ 102 ],
			]
		);

		// Simulate Group_Subscription_MyAccount::inject_member_group_subscriptions().
		$inject = function ( $subscriptions ) use ( $owner_subscription ) {
			$subscriptions[ $owner_subscription->get_id() ] = $owner_subscription;
			return $subscriptions;
		};
		add_filter( 'wcs_get_users_subscriptions', $inject );

		[ $frequency, $product, $subscription ] = Subscriptions_Tiers::get_current_tier( $tiers );

		remove_filter( 'wcs_get_users_subscriptions', $inject );

		$this->assertNull( $frequency );
		$this->assertNull( $product );
		$this->assertNull( $subscription );
	}

	/**
	 * Subscription statuses, as [ status, whether it counts as owning the product ].
	 *
	 * @return array[]
	 */
	public function data_owned_statuses() {
		return [
			'active'         => [ 'active', true ],
			'pending-cancel' => [ 'pending-cancel', true ],
			'expired'        => [ 'expired', false ],
			'cancelled'      => [ 'cancelled', false ],
		];
	}

	/**
	 * A switch is offered for the statuses get_current_tier() flags as "Current". When
	 * the two diverged, a reader could switch to the tier they already had (NPPM-2952).
	 *
	 * @dataProvider data_owned_statuses
	 *
	 * @param string $status   The subscription's status.
	 * @param bool   $is_owned Whether it counts as owned.
	 */
	public function test_owned_subscription_matches_the_current_tier_statuses( $status, $is_owned ) {
		$user_id       = self::factory()->user->create();
		[ , $premium ] = $this->make_tier_products();
		wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => $status,
				'products'    => [ 102 ],
			]
		);

		$this->assertSame( $is_owned, null !== Subscriptions_Tiers::get_owned_subscription( $premium, $user_id ) );
	}

	/**
	 * A fully cancelled subscription is not the current tier.
	 */
	public function test_ignores_inactive_subscription() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );

		[ $basic, $premium ] = $this->make_tier_products();
		$tiers               = [ 'month_1' => [ $basic, $premium ] ];

		wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'cancelled',
				'products'    => [ 102 ],
			]
		);

		[ $frequency, $product, $subscription ] = Subscriptions_Tiers::get_current_tier( $tiers );

		$this->assertNull( $product );
		$this->assertNull( $subscription );
		$this->assertNull( $frequency );
	}

	/**
	 * A logged-out visitor owns no tier.
	 */
	public function test_returns_nulls_for_logged_out_visitor() {
		[ $basic, $premium ] = $this->make_tier_products();
		$tiers               = [ 'month_1' => [ $basic, $premium ] ];

		[ $frequency, $product, $subscription ] = Subscriptions_Tiers::get_current_tier( $tiers );

		$this->assertNull( $product );
		$this->assertNull( $subscription );
		$this->assertNull( $frequency );
	}

	/**
	 * Create a mock subscription holding a single product line item, and register the
	 * switched-to product so wc_get_product() can resolve its name-your-price flag and
	 * billing interval.
	 *
	 * @param int        $user_id      Owner user ID.
	 * @param string     $status       Subscription status.
	 * @param int        $product_id   Product ID held by the subscription.
	 * @param float|null $amount       Recurring line total, for name-your-price checks.
	 * @param array      $product_meta Meta for the registered product (e.g. `_nyp`, `_subscription_period_interval`).
	 * @param int        $variation_id Variation ID held by the line item, if any.
	 * @param int        $quantity     Line item quantity.
	 *
	 * @return \WC_Subscription
	 */
	private function make_subscription( $user_id, $status, $product_id, $amount = null, $product_meta = [], $variation_id = 0, $quantity = 1 ) {
		$canonical_id = $variation_id ? $variation_id : $product_id;
		wc_create_mock_product(
			[
				'id'   => $canonical_id,
				'type' => 'subscription',
				'name' => 'Tier ' . $canonical_id,
				'meta' => $product_meta,
			]
		);
		$item = new WC_Order_Item_Product(
			[
				'id'           => 555,
				'product_id'   => $product_id,
				'variation_id' => $variation_id,
				// No discount on the fixture: pre-discount subtotal equals total.
				'subtotal'     => $amount ?? 0,
				'total'        => $amount ?? 0,
				'quantity'     => $quantity,
			]
		);
		return wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => $status,
				'products'    => [ $canonical_id ],
				'items'       => [ $item ],
			]
		);
	}

	/**
	 * Stand in for an active Name Your Price plugin. Only call from a test run in a
	 * separate process, since the class can't be undefined.
	 */
	private function activate_name_your_price() {
		require_once __DIR__ . '/../../../mocks/wc-name-your-price-mock.php';
	}

	/**
	 * The pure decision helper: a different product is never a "same" switch.
	 */
	public function test_is_same_subscription_switch_different_product() {
		$this->assertFalse( Subscriptions_Tiers::is_same_subscription_switch( 101, null, 102, null ) );
	}

	/**
	 * The pure decision helper: re-selecting a fixed-price tier is a no-op.
	 */
	public function test_is_same_subscription_switch_same_fixed_product() {
		$this->assertTrue( Subscriptions_Tiers::is_same_subscription_switch( 101, null, 101, null ) );
	}

	/**
	 * The pure decision helper: name-your-price with an unchanged amount is a no-op.
	 */
	public function test_is_same_subscription_switch_nyp_same_amount() {
		$this->assertTrue( Subscriptions_Tiers::is_same_subscription_switch( 101, 10.00, 101, 10.00 ) );
	}

	/**
	 * The pure decision helper: name-your-price with a changed amount is a real switch.
	 */
	public function test_is_same_subscription_switch_nyp_changed_amount() {
		$this->assertFalse( Subscriptions_Tiers::is_same_subscription_switch( 101, 10.00, 101, 15.00 ) );
	}

	/**
	 * The pure decision helper fails open when the current amount is unknown.
	 */
	public function test_is_same_subscription_switch_nyp_unknown_current_amount() {
		$this->assertFalse( Subscriptions_Tiers::is_same_subscription_switch( 101, null, 101, 15.00 ) );
	}

	/**
	 * A normal add-to-cart (no switch params) passes validation through untouched.
	 */
	public function test_prevent_switch_is_noop_without_switch_params() {
		$this->assertTrue( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 102 ) );
	}

	/**
	 * Regression backstop for NPPM-2952: switching to the same fixed-price tier
	 * is blocked even when the front-end guard is bypassed.
	 */
	public function test_prevent_switch_blocks_same_fixed_product() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$subscription                = $this->make_subscription( $user_id, 'pending-cancel', 102 );
		$_REQUEST['switch-subscription'] = (string) $subscription->get_id();

		$this->assertFalse( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 102 ) );
	}

	/**
	 * Switching to a different tier is allowed.
	 */
	public function test_prevent_switch_allows_different_product() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$subscription                = $this->make_subscription( $user_id, 'active', 102 );
		$_REQUEST['switch-subscription'] = (string) $subscription->get_id();

		$this->assertTrue( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 101 ) );
	}

	/**
	 * A name-your-price amount change on the same product is allowed.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_prevent_switch_allows_nyp_amount_change() {
		$this->activate_name_your_price();
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$subscription                = $this->make_subscription( $user_id, 'active', 102, 10.00, [ '_nyp' => 'yes' ] );
		$_REQUEST['switch-subscription'] = (string) $subscription->get_id();
		$_REQUEST['price']               = '15';

		$this->assertTrue( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 102 ) );
	}

	/**
	 * A name-your-price "switch" to the same product and amount is blocked.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_prevent_switch_blocks_nyp_same_amount() {
		$this->activate_name_your_price();
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$subscription                = $this->make_subscription( $user_id, 'active', 102, 10.00, [ '_nyp' => 'yes' ] );
		$_REQUEST['switch-subscription'] = (string) $subscription->get_id();
		$_REQUEST['price']               = '10';

		$this->assertFalse( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 102 ) );
	}

	/**
	 * A subscription belonging to another user is left for WCS to authorize.
	 */
	public function test_prevent_switch_ignores_other_users_subscription() {
		$owner_id        = self::factory()->user->create();
		$other_id        = self::factory()->user->create();
		$subscription    = $this->make_subscription( $owner_id, 'active', 102 );
		wp_set_current_user( $other_id );
		$_REQUEST['switch-subscription'] = (string) $subscription->get_id();

		$this->assertTrue( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 102 ) );
	}

	/**
	 * A spurious `price` on a fixed-price tier can't slip a same-tier switch past the
	 * backstop — the amount is only considered for name-your-price tiers.
	 */
	public function test_prevent_switch_blocks_fixed_product_with_spurious_price() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$subscription                    = $this->make_subscription( $user_id, 'active', 102, 50.00 );
		$_REQUEST['switch-subscription'] = (string) $subscription->get_id();
		$_REQUEST['price']               = '999'; // Ignored: product 102 is not name-your-price.

		$this->assertFalse( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 102 ) );
	}

	/**
	 * The variation branch: a switch onto the variation the reader already holds is
	 * blocked (matched via the line item's variation ID).
	 */
	public function test_prevent_switch_blocks_same_variation() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		// Line item holds variation 202 of product 102.
		$subscription                    = $this->make_subscription( $user_id, 'active', 102, null, [], 202 );
		$_REQUEST['switch-subscription'] = (string) $subscription->get_id();

		$this->assertFalse( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 102, 1, 202 ) );
	}

	/**
	 * Switching to a different variation of a held product is a real switch and allowed
	 * (pins the intended no-op behaviour for WCS-native variation switches).
	 */
	public function test_prevent_switch_allows_different_variation() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$subscription                    = $this->make_subscription( $user_id, 'active', 102, null, [], 202 );
		$_REQUEST['switch-subscription'] = (string) $subscription->get_id();

		// Variation 203 is not the one held → allowed.
		$this->assertTrue( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 102, 1, 203 ) );
	}

	/**
	 * Name-your-price billed every N>1 periods: the amount is compared per period, so an
	 * unchanged per-period amount is blocked even though it differs from the full-cycle
	 * line total.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_prevent_switch_blocks_nyp_same_amount_multi_interval() {
		$this->activate_name_your_price();
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		// $20 billed every 2 months → $10 per period.
		$subscription                    = $this->make_subscription(
			$user_id,
			'active',
			102,
			20.00,
			[
				'_nyp'                          => 'yes',
				'_subscription_period_interval' => 2,
			] 
		);
		$_REQUEST['switch-subscription'] = (string) $subscription->get_id();
		$_REQUEST['price']               = '10'; // Unchanged per-period amount.

		$this->assertFalse( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 102 ) );
	}

	/**
	 * The same multi-interval name-your-price subscription allows a genuine per-period
	 * change.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_prevent_switch_allows_nyp_changed_amount_multi_interval() {
		$this->activate_name_your_price();
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$subscription                    = $this->make_subscription(
			$user_id,
			'active',
			102,
			20.00,
			[
				'_nyp'                          => 'yes',
				'_subscription_period_interval' => 2,
			] 
		);
		$_REQUEST['switch-subscription'] = (string) $subscription->get_id();
		$_REQUEST['price']               = '12'; // Changed per-period amount.

		$this->assertTrue( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 102 ) );
	}

	/**
	 * With multiple tier products in one subscription, the submitted `item` targets the
	 * specific line item being switched, so switching one tier to another the reader
	 * also holds is treated as a real switch rather than over-blocked.
	 */
	public function test_prevent_switch_uses_item_to_target_line_item() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		wc_create_mock_product(
			[
				'id'   => 102,
				'type' => 'subscription',
				'name' => 'Basic',
			] 
		);
		wc_create_mock_product(
			[
				'id'   => 103,
				'type' => 'subscription',
				'name' => 'Premium',
			] 
		);
		$item_a       = new WC_Order_Item_Product(
			[
				'id'         => 555,
				'product_id' => 102,
				'total'      => 10,
			] 
		);
		$item_b       = new WC_Order_Item_Product(
			[
				'id'         => 556,
				'product_id' => 103,
				'total'      => 20,
			] 
		);
		$subscription = wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'active',
				'products'    => [ 102, 103 ],
				'items'       => [ $item_a, $item_b ],
			]
		);
		$_REQUEST['switch-subscription'] = (string) $subscription->get_id();
		$_REQUEST['item']                = '555'; // Switch the "102" line item...

		// ...to product 103. 103 is also held (via item 556), but targeting the 102 line
		// item makes this a genuine switch → allowed.
		$this->assertTrue( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 103 ) );
	}

	/**
	 * The submitted `item` still blocks a no-op switch onto the very product that line
	 * item already holds.
	 */
	public function test_prevent_switch_item_blocks_same_line_item() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		wc_create_mock_product(
			[
				'id'   => 102,
				'type' => 'subscription',
				'name' => 'Basic',
			] 
		);
		$item         = new WC_Order_Item_Product(
			[
				'id'         => 555,
				'product_id' => 102,
				'total'      => 10,
			] 
		);
		$subscription = wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'active',
				'products'    => [ 102 ],
				'items'       => [ $item ],
			]
		);
		$_REQUEST['switch-subscription'] = (string) $subscription->get_id();
		$_REQUEST['item']                = '555';

		$this->assertFalse( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 102 ) );
	}

	/**
	 * An `item` naming a line item from an unrelated order can't bypass the
	 * backstop: order item IDs are globally unique and the default
	 * `WC_Abstract_Order::get_item()` resolves them without an order scope, so an
	 * unscoped lookup would return the foreign item, mismatch the product and let
	 * the same-tier switch through. The lookup must be scoped to the switched
	 * subscription's own items.
	 */
	public function test_prevent_switch_ignores_foreign_item_id() {
		$user_id  = self::factory()->user->create();
		$other_id = self::factory()->user->create();
		wp_set_current_user( $user_id );

		// The reader's own subscription holds tier product 102 via line item 555.
		$subscription = $this->make_subscription( $user_id, 'active', 102 );

		// A different user's order holds product 45 via line item 999.
		wc_create_mock_product(
			[
				'id'   => 45,
				'type' => 'subscription',
				'name' => 'Unrelated',
			]
		);
		$foreign_item = new WC_Order_Item_Product(
			[
				'id'         => 999,
				'product_id' => 45,
				'total'      => 5,
			]
		);
		wcs_create_subscription(
			[
				'customer_id' => $other_id,
				'status'      => 'active',
				'products'    => [ 45 ],
				'items'       => [ $foreign_item ],
			]
		);

		$_REQUEST['switch-subscription'] = (string) $subscription->get_id();
		$_REQUEST['item']                = '999'; // Crafted: item 999 belongs to another order.

		// The foreign item must not resolve; the fallback scan finds the reader's own
		// line item for product 102 and the same-tier switch stays blocked.
		$this->assertFalse( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 102 ) );
	}

	/**
	 * A deliberate quantity change on the same plan is a legitimate switch in
	 * WCS's native flow (product, variation and quantity must all match to be
	 * "identical"), so the backstop steps aside for it. WCS's switch form
	 * submits the quantity, which is what marks the change as deliberate.
	 */
	public function test_prevent_switch_allows_quantity_change() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$subscription                    = $this->make_subscription( $user_id, 'active', 102, null, [], 0, 1 );
		$_REQUEST['switch-subscription'] = (string) $subscription->get_id();
		$_REQUEST['quantity']            = '3';

		// Seat change from 1 to 3 on the same product: a real switch, allowed.
		$this->assertTrue( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 102, 3 ) );
	}

	/**
	 * Without a submitted quantity there is no deliberate seat change: the modal
	 * submits the line item's own quantity on every switch, so a request that
	 * omits it never came from the modal, and a multi-seat line item must not make
	 * the guard bail on the quantity check and skip the same-product comparison.
	 */
	public function test_prevent_switch_blocks_multi_seat_line_item_without_submitted_quantity() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		// The reader's line item holds 3 seats; the modal-style request adds 1.
		$subscription                    = $this->make_subscription( $user_id, 'active', 102, null, [], 0, 3 );
		$_REQUEST['switch-subscription'] = (string) $subscription->get_id();

		$this->assertFalse( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 102 ) );
	}

	/**
	 * Name-your-price with quantity > 1: the line total is normalized per unit
	 * before comparing, so an unchanged per-unit amount is blocked and a changed
	 * one is allowed.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_prevent_switch_nyp_compares_per_unit_amount() {
		$this->activate_name_your_price();
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		// 2 seats at $10/unit → $20 line total, monthly.
		$subscription                    = $this->make_subscription( $user_id, 'active', 102, 20.00, [ '_nyp' => 'yes' ], 0, 2 );
		$_REQUEST['switch-subscription'] = (string) $subscription->get_id();

		$_REQUEST['price'] = '10'; // Unchanged per-unit amount.
		$this->assertFalse( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 102, 2 ) );

		$_REQUEST['price'] = '12'; // Changed per-unit amount.
		$this->assertTrue( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 102, 2 ) );
	}

	/**
	 * The name-your-price comparison uses the pre-discount subtotal: a coupon on
	 * the existing subscription discounts the line total, which must not make an
	 * unchanged amount re-submission look like a genuine change.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_prevent_switch_nyp_compares_pre_discount_amount() {
		$this->activate_name_your_price();
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		wc_create_mock_product(
			[
				'id'   => 102,
				'type' => 'subscription',
				'name' => 'Tier 102',
				'meta' => [ '_nyp' => 'yes' ],
			]
		);
		// Reader chose $10/month; a 20% coupon discounts the line total to $8.
		$item         = new WC_Order_Item_Product(
			[
				'id'         => 555,
				'product_id' => 102,
				'subtotal'   => 10.00,
				'total'      => 8.00,
			]
		);
		$subscription = wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'active',
				'products'    => [ 102 ],
				'items'       => [ $item ],
			]
		);
		$_REQUEST['switch-subscription'] = (string) $subscription->get_id();

		$_REQUEST['price'] = '10'; // The amount the reader actually chose: unchanged → blocked.
		$this->assertFalse( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 102 ) );

		$_REQUEST['price'] = '12'; // A genuine change is still allowed.
		$this->assertTrue( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 102 ) );
	}

	/**
	 * Blocking queues the reader-facing error notice.
	 */
	public function test_prevent_switch_records_error_notice() {
		global $wc_mock_notices;
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$subscription                    = $this->make_subscription( $user_id, 'active', 102 );
		$_REQUEST['switch-subscription'] = (string) $subscription->get_id();

		$this->assertFalse( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 102 ) );

		$this->assertCount( 1, $wc_mock_notices );
		$this->assertSame( 'error', $wc_mock_notices[0]['type'] );
		$this->assertStringContainsString( 'already subscribed', $wc_mock_notices[0]['notice'] );
	}

	/**
	 * The pure decision helper compares amounts in minor units: a one-cent change
	 * is a real change (binary float noise made abs( 10.01 - 10.00 ) fall under a
	 * 0.01 epsilon), while a re-submission of the same value in another textual
	 * form is not.
	 */
	public function test_is_same_subscription_switch_one_cent_change() {
		$this->assertFalse( Subscriptions_Tiers::is_same_subscription_switch( 101, 10.00, 101, 10.01 ) );
		$this->assertTrue( Subscriptions_Tiers::is_same_subscription_switch( 101, 10.00, 101, (float) '10.00' ) );
	}

	/**
	 * The cart-item-data twin of the guard throws to abort the add — the
	 * mechanism `WC_Cart::add_to_cart()` documents for plugins, and the only one
	 * that runs on direct `add_to_cart()` calls such as the modal checkout's.
	 */
	public function test_cart_item_data_guard_throws_when_blocked() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$subscription                    = $this->make_subscription( $user_id, 'active', 102 );
		$_REQUEST['switch-subscription'] = (string) $subscription->get_id();

		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'already subscribed' );
		Subscriptions_Tiers::prevent_switch_to_same_subscription_cart_item_data( [], 102 );
	}

	/**
	 * The cart-item-data guard passes the data through untouched for a genuine
	 * switch.
	 */
	public function test_cart_item_data_guard_passes_data_through() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$subscription                    = $this->make_subscription( $user_id, 'active', 102 );
		$_REQUEST['switch-subscription'] = (string) $subscription->get_id();

		$cart_item_data = [ 'referer' => 'https://example.test/' ];
		$this->assertSame( $cart_item_data, Subscriptions_Tiers::prevent_switch_to_same_subscription_cart_item_data( $cart_item_data, 101 ) );
	}

	/**
	 * The guard is registered on both add-to-cart filters. The validation filter
	 * is applied by WooCommerce's request handlers but not by
	 * `WC_Cart::add_to_cart()` itself, which the modal checkout calls directly —
	 * the cart-item-data filter is what actually runs on that path, before WCS
	 * consumes the switch params at priority 10.
	 */
	public function test_guard_hook_registrations() {
		$this->assertSame(
			10,
			has_filter( 'woocommerce_add_to_cart_validation', [ Subscriptions_Tiers::class, 'prevent_switch_to_same_subscription' ] )
		);
		$this->assertSame(
			9,
			has_filter( 'woocommerce_add_cart_item_data', [ Subscriptions_Tiers::class, 'prevent_switch_to_same_subscription_cart_item_data' ] )
		);
	}

	/**
	 * The picker prints a variation as "Plan (Annual)". WooCommerce's "Any
	 * <attribute>" variation stores that attribute with an empty value, and
	 * nothing should be printed for it: "Plan ()" reads as a broken name, and
	 * a reader picking between it and "Plan (Annual)" cannot tell what they
	 * are choosing.
	 *
	 * @dataProvider variation_attribute_titles
	 *
	 * @param array  $variation_attributes What the variation stores per attribute.
	 * @param string $expected_title       The printed title.
	 */
	public function test_variation_title_prints_only_the_attributes_that_have_a_value( $variation_attributes, $expected_title ) {
		$variation = wc_create_mock_product(
			[
				'id'                   => 103,
				'type'                 => 'subscription_variation',
				'name'                 => 'Membership Plan',
				'parent_id'            => 100,
				'variation_attributes' => $variation_attributes,
			]
		);

		$get_product_title_method = new ReflectionMethod( Subscriptions_Tiers::class, 'get_product_title' );
		$get_product_title_method->setAccessible( true );

		$this->assertSame( $expected_title, $get_product_title_method->invoke( null, $variation, true ) );
	}

	/**
	 * Attribute maps as a variation stores them, and the title each prints.
	 *
	 * @return array[]
	 */
	public function variation_attribute_titles() {
		return [
			'a populated attribute'           => [ [ 'attribute_billing-period' => 'Annual' ], 'Membership Plan (Annual)' ],
			'an "Any" attribute'              => [ [ 'attribute_billing-period' => '' ], 'Membership Plan' ],
			'an "Any" beside a populated one' => [
				[
					'attribute_billing-period' => '',
					'attribute_tier'           => 'Premium',
				],
				'Membership Plan (Premium)',
			],
		];
	}

	/**
	 * Build a monthly subscription tier product registered in the mock products
	 * database.
	 *
	 * @param int   $id   Product ID.
	 * @param array $meta Extra product meta, merged over the billing period meta.
	 *
	 * @return \WC_Product
	 */
	private function make_tier_product( $id, $meta = [] ) {
		return wc_create_mock_product(
			[
				'id'    => $id,
				'type'  => 'subscription',
				'name'  => 'Tier ' . $id,
				'price' => 10,
				'meta'  => array_merge(
					[
						'_subscription_period'          => 'month',
						'_subscription_period_interval' => 1,
					],
					$meta
				),
			]
		);
	}

	/**
	 * Product meta that turns a product into a per-seat group subscription.
	 *
	 * @param int $min Minimum seats.
	 * @param int $max Maximum seats (0 = unlimited).
	 *
	 * @return array Meta keyed by the group subscription meta keys.
	 */
	private function per_seat_meta( $min, $max ) {
		$prefix = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;
		return [
			$prefix . 'enabled'      => 'yes',
			$prefix . 'pricing_mode' => Group_Subscription_Settings::PRICING_MODE_PER_SEAT,
			$prefix . 'min_seats'    => $min,
			$prefix . 'max_seats'    => $max,
		];
	}

	/**
	 * Build the switch data the modal is rendered with: an owned subscription
	 * holding the given products, and the line item being switched.
	 *
	 * @param int   $user_id     Owner user ID.
	 * @param array $product_ids Product IDs the subscription holds.
	 * @param int   $switched_id Product ID of the line item being switched.
	 * @param int   $quantity    Seats on the switched line item.
	 *
	 * @return array Switch data: `item_id`, `item` and `subscription`.
	 */
	private function make_switch_data( $user_id, $product_ids, $switched_id, $quantity ) {
		$items    = [];
		$switched = null;
		foreach ( array_values( $product_ids ) as $index => $product_id ) {
			$item = new WC_Order_Item_Product(
				[
					'id'           => 554 + $index,
					'product_id'   => $product_id,
					'variation_id' => 0,
					'subtotal'     => 10,
					'total'        => 10,
					'quantity'     => $product_id === $switched_id ? $quantity : 1,
				]
			);
			$items[] = $item;
			if ( $product_id === $switched_id ) {
				$switched = $item;
			}
		}
		$subscription = wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'active',
				'products'    => $product_ids,
				'items'       => $items,
			]
		);
		return [
			'item_id'      => $switched->get_id(),
			'item'         => $switched,
			'subscription' => $subscription,
		];
	}

	/**
	 * Seat the given number of members and pending invitations on a group, so the
	 * occupancy the seats field floors at is a real one.
	 *
	 * @param \WC_Subscription $subscription The group subscription.
	 * @param int              $members      Members to add, besides the owner.
	 * @param int              $invites      Invitations still waiting to be accepted.
	 */
	private function add_group_members( $subscription, $members, $invites = 0 ) {
		for ( $i = 0; $i < $members; $i++ ) {
			add_user_meta( self::factory()->user->create(), Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $subscription->get_id() );
		}
		$pending = [];
		for ( $i = 0; $i < $invites; $i++ ) {
			$pending[ 'pending-' . $i ] = [
				'email'      => 'pending-' . $i . '@example.com',
				'expiration' => time() + HOUR_IN_SECONDS,
			];
		}
		$subscription->update_meta_data( Group_Subscription_Invite::META, $pending );
		Group_Subscription::reset_cache();
	}

	/**
	 * Render the tiers form and return its markup.
	 *
	 * @param \WC_Product $product     Product the form is rendered for.
	 * @param array|null  $switch_data Switch data, or null for a plain purchase.
	 *
	 * @return string The rendered form markup.
	 */
	private function render_tier_form( $product, $switch_data = null ) {
		ob_start();
		Subscriptions_Tiers::render_form( $product, null, null, $switch_data );
		return ob_get_clean();
	}

	/**
	 * Every switch carries the seats the reader already pays for. The modal
	 * checkout adds the chosen product at a quantity of one, so without this a
	 * tier change on a four-seat line item would rewrite it to a single seat.
	 */
	public function test_switch_form_carries_current_quantity_as_hidden_input() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$product     = $this->make_tier_product( 301 );
		$switch_data = $this->make_switch_data( $user_id, [ 301 ], 301, 4 );

		$html = $this->render_tier_form( $product, $switch_data );

		$this->assertStringContainsString( '<input type="hidden" name="quantity" value="4">', $html );
	}

	/**
	 * A reader whose plan was retired by setting it to Private still gets a usable
	 * switch modal. The private plan is (rightly) left out of the tiers offered as
	 * targets, so it can't be found there to pick the billing period from; the
	 * period comes from the line item being switched instead. Without that, no
	 * period tab was selected and the modal opened as an empty box (NPPM-3406).
	 */
	public function test_switch_form_opens_on_the_period_of_a_private_current_plan() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );

		$year_meta = [
			'_subscription_period'          => 'year',
			'_subscription_period_interval' => 1,
		];
		wc_create_mock_product(
			[
				'id'   => 311,
				'type' => 'subscription',
				'name' => 'Monthly',
				'meta' => [
					'_subscription_period'          => 'month',
					'_subscription_period_interval' => 1,
				],
			]
		);
		// Two monthly tiers, so the form renders period tabs rather than a flat list.
		wc_create_mock_product(
			[
				'id'   => 314,
				'type' => 'subscription',
				'name' => 'Monthly Plus',
				'meta' => [
					'_subscription_period'          => 'month',
					'_subscription_period_interval' => 1,
				],
			]
		);
		wc_create_mock_product(
			[
				'id'   => 312,
				'type' => 'subscription',
				'name' => 'Annual',
				'meta' => $year_meta,
			]
		);
		$switch_data = $this->make_switch_data( $user_id, [ 313 ], 313, 1 );
		wc_create_mock_product(
			[
				'id'     => 313,
				'type'   => 'subscription',
				'name'   => 'Retired Annual',
				'status' => 'private',
				'meta'   => $year_meta,
			]
		);
		$grouped = wc_create_mock_product(
			[
				'id'       => 310,
				'type'     => 'grouped',
				'name'     => 'Upgrade',
				'children' => [ 311, 314, 312, 313 ],
			]
		);

		$html = $this->render_tier_form( $grouped, $switch_data );

		// The retired plan is not offered as a target.
		$this->assertStringNotContainsString( 'Retired Annual', $html );
		// The modal opens on the reader's own billing period, not the first one.
		$this->assertMatchesRegularExpression( '/<button[^>]*class="[^"]*selected[^"]*"[^>]*>\s*Yearly\s*</', $html );
		$this->assertDoesNotMatchRegularExpression( '/<button[^>]*class="[^"]*selected[^"]*"[^>]*>\s*Monthly\s*</', $html );
		// And a product on that period is preselected, so submitting is meaningful.
		$this->assertMatchesRegularExpression( '/<input[^>]*type="radio"[^>]*value="312"[^>]*checked/', $html );
	}

	/**
	 * When no public plan shares the retired plan's billing period, the modal
	 * still opens on a period rather than on none: the first one offered, with
	 * its first plan preselected.
	 */
	public function test_switch_form_falls_back_to_the_first_period_when_none_matches_a_private_plan() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );

		$month_meta = [
			'_subscription_period'          => 'month',
			'_subscription_period_interval' => 1,
		];
		wc_create_mock_product(
			[
				'id'   => 321,
				'type' => 'subscription',
				'name' => 'Monthly',
				'meta' => $month_meta,
			]
		);
		wc_create_mock_product(
			[
				'id'   => 322,
				'type' => 'subscription',
				'name' => 'Monthly Plus',
				'meta' => $month_meta,
			]
		);
		$switch_data = $this->make_switch_data( $user_id, [ 323 ], 323, 1 );
		wc_create_mock_product(
			[
				'id'     => 323,
				'type'   => 'subscription',
				'name'   => 'Retired Annual',
				'status' => 'private',
				'meta'   => [
					'_subscription_period'          => 'year',
					'_subscription_period_interval' => 1,
				],
			]
		);
		$grouped = wc_create_mock_product(
			[
				'id'       => 320,
				'type'     => 'grouped',
				'name'     => 'Upgrade',
				'children' => [ 321, 322, 323 ],
			]
		);

		$html = $this->render_tier_form( $grouped, $switch_data );

		$this->assertStringNotContainsString( 'Retired Annual', $html );
		$this->assertStringNotContainsString( 'Yearly', $html );
		$this->assertMatchesRegularExpression( '/<input[^>]*type="radio"[^>]*value="321"[^>]*checked/', $html );
		$this->assertDoesNotMatchRegularExpression( '/<input[^>]*type="radio"[^>]*value="322"[^>]*checked/', $html );
	}

	/**
	 * A purchase that isn't a switch and isn't per seat has no quantity to carry,
	 * so no quantity is submitted at all and the checkout keeps its default of one.
	 */
	public function test_form_without_switch_has_no_quantity_input() {
		$product = $this->make_tier_product( 302 );

		$html = $this->render_tier_form( $product );

		$this->assertStringNotContainsString( 'name="quantity"', $html );
	}

	/**
	 * A per-seat product gets a seats field, defaulting to the product's minimum
	 * and visible from the start because the tier that sells seats is the one
	 * selected.
	 */
	public function test_per_seat_form_renders_seats_input() {
		$product = $this->make_tier_product( 303, $this->per_seat_meta( 2, 0 ) );

		$html = $this->render_tier_form( $product );

		// Defaults to the minimum. Asserted as one attribute cluster so the values
		// are pinned to the seats input rather than to anything else on the form.
		$this->assertStringContainsString( 'name="quantity" id="newspack-group-seats-product-303" step="1" min="2" value="2"', $html );
		$this->assertStringContainsString( '<label for="newspack-group-seats-product-303">', $html );
		$this->assertStringContainsString( '<p class="newspack__subscription-tiers__seats" data-seats-floor="0">', $html );
		// An unlimited product has no ceiling to enforce in the browser: the cluster
		// above runs straight from min to value, with no max attribute between them.
		$this->assertStringContainsString( 'data-seats-max=""', $html );
		$this->assertStringNotContainsString( 'disabled', $html );
	}

	/**
	 * The switch modal's seats field opens on the seats the reader already pays for,
	 * bounded by what the plan can still be sold at. Two rules narrow those bounds
	 * beyond the product's own: a group can never shrink below the people already in
	 * it, and a group that bought more seats than the plan now sells keeps them --
	 * the maximum bounds what may be bought, not what has been.
	 *
	 * @dataProvider switch_seats_field_provider
	 *
	 * @param int    $product_id Product ID for the fixture.
	 * @param int    $min        The plan's minimum seats.
	 * @param int    $max        The plan's maximum seats.
	 * @param int    $quantity   Seats on the line item being switched.
	 * @param int    $members    Members besides the owner.
	 * @param int    $invites    Invitations still holding a seat.
	 * @param string $expected The attribute cluster the field should render.
	 */
	public function test_switch_seats_field_bounds( $product_id, $min, $max, $quantity, $members, $invites, $expected ) {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$product     = $this->make_tier_product( $product_id, $this->per_seat_meta( $min, $max ) );
		$switch_data = $this->make_switch_data( $user_id, [ $product_id ], $product_id, $quantity );
		if ( $members || $invites ) {
			$this->add_group_members( $switch_data['subscription'], $members, $invites );
		}

		$html = $this->render_tier_form( $product, $switch_data );

		$this->assertStringContainsString( $expected, $html );
		// Whatever the bounds, the reader's real seat count is what "unchanged" means.
		$this->assertStringContainsString( 'data-original-value="' . $quantity . '"', $html );
		// The seats field submits the quantity, so no hidden input duplicates it.
		$this->assertStringNotContainsString( 'type="hidden" name="quantity"', $html );
	}

	/**
	 * Plan bounds and group occupancy, and the field each combination should render.
	 *
	 * @return array<string,array{0:int,1:int,2:int,3:int,4:int,5:int,6:string}>
	 */
	public function switch_seats_field_provider() {
		return [
			'opens on the seats already paid for' => [ 304, 2, 10, 5, 0, 0, 'step="1" min="2" max="10" value="5"' ],
			'floors at the seats in use'          => [ 341, 2, 10, 6, 4, 1, 'step="1" min="6" max="10" value="6"' ],
			'keeps seats above a lowered maximum' => [ 342, 2, 5, 8, 0, 0, 'step="1" min="2" max="8" value="8"' ],
		];
	}

	/**
	 * The current plan's radio advertises the same widened ceiling as the seats
	 * field. When a group holds more seats than the plan now sells, the field's
	 * maximum is raised to what it holds so those seats are kept; the client clamp
	 * reads the radio rather than the field, so the radio has to carry that same
	 * raised ceiling or a group that outgrew a lowered maximum is pulled back down
	 * to it on load -- silently reducing the seats it pays for.
	 */
	public function test_switch_current_tier_radio_matches_the_widened_ceiling() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$product     = $this->make_tier_product( 343, $this->per_seat_meta( 2, 5 ) );
		$switch_data = $this->make_switch_data( $user_id, [ 343 ], 343, 8 );

		$html = $this->render_tier_form( $product, $switch_data );

		// The field is widened to the eight seats held; the radio must agree, not
		// carry the plan's raw maximum of five.
		$this->assertStringContainsString( 'value="343" data-per-seat="1" data-seats-min="2" data-seats-max="8" checked', $html );
	}

	/**
	 * A one-seat subscription switching period or tier keeps its one seat: every
	 * tier's minimum gives way to the seats the line already pays for, so the reader
	 * is never forced up to a tier's two-seat minimum just to change plan.
	 */
	public function test_switch_keeps_a_one_seat_line_below_a_tier_minimum() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$this->make_tier_product( 350, $this->per_seat_meta( 1, 0 ) );
		$this->make_tier_product( 351, $this->per_seat_meta( 2, 0 ) );
		$grouped     = wc_create_mock_product(
			[
				'id'       => 352,
				'type'     => 'grouped',
				'name'     => 'Tiers',
				'children' => [ 350, 351 ],
			]
		);
		$switch_data = $this->make_switch_data( $user_id, [ 350, 351 ], 350, 1 );

		$html = $this->render_tier_form( $grouped, $switch_data );

		$this->assertStringContainsString( 'value="351" data-per-seat="1" data-seats-min="1"', $html );
		$this->assertStringContainsString( 'id="newspack-group-seats-item-' . $switch_data['item_id'] . '" step="1" min="1" value="1"', $html );
	}

	/**
	 * A group of three switching toward a tier that sells from five sees that tier's
	 * minimum, as it always has: only a one-seat subscription keeps its seat below it.
	 */
	public function test_switch_holds_a_group_to_a_higher_tier_minimum() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$this->make_tier_product( 353, $this->per_seat_meta( 2, 0 ) );
		$this->make_tier_product( 354, $this->per_seat_meta( 5, 0 ) );
		$grouped     = wc_create_mock_product(
			[
				'id'       => 355,
				'type'     => 'grouped',
				'name'     => 'Tiers',
				'children' => [ 353, 354 ],
			]
		);
		$switch_data = $this->make_switch_data( $user_id, [ 353, 354 ], 353, 3 );

		$html = $this->render_tier_form( $grouped, $switch_data );

		$this->assertStringContainsString( 'value="354" data-per-seat="1" data-seats-min="5"', $html );
		$this->assertStringContainsString( 'id="newspack-group-seats-item-' . $switch_data['item_id'] . '" step="1" min="2" value="3"', $html );
	}

	/**
	 * Each tier publishes its own seat bounds on its radio, so the single seats
	 * field can follow whichever tier is checked. A flat tier publishes none,
	 * which is what tells the field to hide and stop submitting.
	 */
	public function test_tier_cards_carry_their_own_seat_bounds() {
		$this->make_tier_product( 307, $this->per_seat_meta( 2, 10 ) );
		$this->make_tier_product( 308, $this->per_seat_meta( 5, 0 ) );
		$this->make_tier_product( 309 );
		$grouped = wc_create_mock_product(
			[
				'id'       => 310,
				'type'     => 'grouped',
				'name'     => 'Tiers',
				'children' => [ 307, 308, 309 ],
			]
		);

		$html = $this->render_tier_form( $grouped );

		$this->assertStringContainsString( 'value="307" data-per-seat="1" data-seats-min="2" data-seats-max="10" checked', $html );
		// No ceiling: the max attribute is present but empty, so the JS reads it as unlimited.
		$this->assertStringContainsString( 'value="308" data-per-seat="1" data-seats-min="5" data-seats-max=""', $html );
		// The flat tier publishes no bounds at all.
		$this->assertStringContainsString( 'value="309" >', $html );
	}

	/**
	 * With a flat tier selected the seats field is rendered but hidden and
	 * disabled: a disabled input submits nothing, so the flat tier is bought once
	 * rather than once per seat. Choosing the per-seat tier brings the field back
	 * without a round trip.
	 */
	public function test_seats_field_is_hidden_when_the_selected_tier_is_flat() {
		$this->make_tier_product( 311 ); // Flat, and first — so it starts out selected.
		$this->make_tier_product( 312, $this->per_seat_meta( 3, 0 ) );
		$grouped = wc_create_mock_product(
			[
				'id'       => 313,
				'type'     => 'grouped',
				'name'     => 'Tiers',
				'children' => [ 311, 312 ],
			]
		);

		$html = $this->render_tier_form( $grouped );

		$this->assertStringContainsString( '<p class="newspack__subscription-tiers__seats" data-seats-floor="0" hidden>', $html );
		$this->assertStringContainsString( 'data-original-value="" disabled>', $html );
	}

	/**
	 * The seat count comes from the line item being switched, not from whichever
	 * tier wears the "Current" badge: a reader holding two tiers in one
	 * subscription is badged on the first one found. Visibility still follows the
	 * selected tier, so a flat badge leaves the field hidden until the reader
	 * picks the per-seat tier.
	 */
	public function test_seats_field_follows_the_switched_line_item() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$this->make_tier_product( 305 ); // Flat: matched as the "current" tier first.
		$this->make_tier_product( 306, $this->per_seat_meta( 2, 0 ) );
		$grouped = wc_create_mock_product(
			[
				'id'       => 300,
				'type'     => 'grouped',
				'name'     => 'Tiers',
				'children' => [ 305, 306 ],
			]
		);
		$switch_data = $this->make_switch_data( $user_id, [ 305, 306 ], 306, 3 );

		$html = $this->render_tier_form( $grouped, $switch_data );

		$this->assertStringContainsString( 'id="newspack-group-seats-item-' . $switch_data['item_id'] . '" step="1" min="2" value="3"', $html );
		$this->assertStringContainsString( 'data-original-value="3" disabled>', $html );
		// Hidden because the badged tier is the flat one; the floor is asserted by the
		// test that owns it.
		$this->assertMatchesRegularExpression( '/<p class="newspack__subscription-tiers__seats" data-seats-floor="\d+" hidden>/', $html );
	}

	/**
	 * A reader with two group subscriptions gets two switch modals in the same
	 * footer, each with its own seats field. The ids are keyed to the line item
	 * being switched so the two never collide: duplicate ids would point both
	 * labels at the first field, and clicking the second modal's label would
	 * focus the first modal's input.
	 */
	public function test_two_switch_modals_have_distinct_seats_input_ids() {
		global $wcs_grouped_parents;
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$this->make_tier_product( 330, $this->per_seat_meta( 2, 10 ) );
		wc_create_mock_product(
			[
				'id'       => 331,
				'type'     => 'grouped',
				'name'     => 'Tiers',
				'children' => [ 330 ],
			]
		);
		$wcs_grouped_parents = [ 330 => [ 331 ] ];

		$first = $this->make_switch_data( $user_id, [ 330 ], 330, 4 );
		// Two products so the switched line item gets the second mock item ID, which
		// is what two real subscriptions would have.
		$second = $this->make_switch_data( $user_id, [ 331, 330 ], 330, 6 );
		$this->assertNotSame( $first['item_id'], $second['item_id'], 'Fixture must give the two line items different IDs.' );

		Subscriptions_Tiers::register_switch_modal( $first['item_id'], $first['item'], $first['subscription'] );
		Subscriptions_Tiers::register_switch_modal( $second['item_id'], $second['item'], $second['subscription'] );

		ob_start();
		Subscriptions_Tiers::print_switch_subscription_link_modal();
		$html = ob_get_clean();

		$wcs_grouped_parents = [];

		// The footer prints a modal bound to each subscription, carrying the switch
		// params its form re-submits.
		$this->assertStringContainsString( 'data-subscription-id="' . $first['subscription']->get_id() . '"', $html );
		$this->assertStringContainsString( '<input type="hidden" name="item" value="' . $first['item_id'] . '">', $html );

		$first_id  = 'newspack-group-seats-item-' . $first['item_id'];
		$second_id = 'newspack-group-seats-item-' . $second['item_id'];
		$this->assertSame( 1, substr_count( $html, 'id="' . $first_id . '"' ) );
		$this->assertSame( 1, substr_count( $html, 'id="' . $second_id . '"' ) );
		$this->assertStringContainsString( '<label for="' . $first_id . '">', $html );
		$this->assertStringContainsString( '<label for="' . $second_id . '">', $html );
	}

	/**
	 * The modal checkout buys one of a product unless something vouches for another,
	 * so a tier change on a multi-seat line item would rewrite it down to one. The
	 * quantity the switch carries over is vouched for; a larger one is not, because
	 * carrying a number over is not a request to buy more of anything and the
	 * request it arrives in needs no nonce.
	 */
	public function test_switch_quantity_is_vouched_for_only_when_it_matches_the_line_item() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$this->make_tier_product( 340, $this->per_seat_meta( 2, 0 ) );
		$switch_data = $this->make_switch_data( $user_id, [ 340 ], 340, 4 );

		$_REQUEST['switch-subscription'] = $switch_data['subscription']->get_id();
		$_REQUEST['item']                = $switch_data['item_id'];

		$this->assertSame( 4, Subscriptions_Tiers::vouch_switch_quantity( null, 340, 4 ) );
		$this->assertNull( Subscriptions_Tiers::vouch_switch_quantity( null, 340, 9 ), 'Raising the count is a seat change, not a carry-over.' );

		// Somebody else's subscription tells a crafted request nothing about itself.
		wp_set_current_user( self::factory()->user->create() );
		$this->assertNull( Subscriptions_Tiers::vouch_switch_quantity( null, 340, 4 ) );

		unset( $_REQUEST['switch-subscription'], $_REQUEST['item'] );
	}

	/**
	 * A request that is not a switch carries no line item to match against, so
	 * nothing is vouched for and the modal checkout's default of one stands.
	 */
	public function test_no_switch_vouches_for_no_quantity() {
		wp_set_current_user( self::factory()->user->create() );
		unset( $_REQUEST['switch-subscription'], $_REQUEST['item'] );

		$this->assertNull( Subscriptions_Tiers::vouch_switch_quantity( null, 340, 4 ) );
	}

	/**
	 * Build a grouped product offering one fixed-price tier (701) and one Name
	 * Your Price tier (702) in the same billing period.
	 *
	 * @param array $nyp_meta Extra meta for the Name Your Price tier, such as a suggested or minimum price.
	 *
	 * @return \WC_Product The grouped product (id 700).
	 */
	private function make_group_with_nyp_tier( $nyp_meta = [] ) {
		$this->make_tier_product( 701 );
		$this->make_tier_product( 702, array_merge( [ '_nyp' => 'yes' ], $nyp_meta ) );
		return wc_create_mock_product(
			[
				'id'       => 700,
				'type'     => 'grouped',
				'children' => [ 701, 702 ],
			]
		);
	}

	/**
	 * A new purchase leaves out a Name Your Price tier with no suggested or
	 * minimum price, which has nothing to charge.
	 *
	 * @dataProvider unpriced_nyp_meta
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @param array $nyp_meta Meta that leaves the tier without a price.
	 */
	public function test_purchase_form_leaves_out_unpriced_nyp_tier( $nyp_meta ) {
		$this->activate_name_your_price();
		$html = $this->render_tier_form( $this->make_group_with_nyp_tier( $nyp_meta ) );

		$this->assertStringContainsString( 'value="701"', $html );
		$this->assertStringNotContainsString( 'value="702"', $html );
	}

	/**
	 * Meta that leaves a Name Your Price tier without a price.
	 *
	 * @return array
	 */
	public function unpriced_nyp_meta() {
		return [
			'no prices'            => [ [] ],
			'0.00 suggested price' => [ [ '_suggested_price' => '0.00' ] ],
			'0.00 minimum price'   => [ [ '_min_price' => '0.00' ] ],
		];
	}

	/**
	 * A Name Your Price tier with a suggested or a minimum price is still offered.
	 *
	 * @dataProvider priced_nyp_meta
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @param array $nyp_meta Meta that gives the tier a price.
	 */
	public function test_purchase_form_keeps_priced_nyp_tier( $nyp_meta ) {
		$this->activate_name_your_price();
		$html = $this->render_tier_form( $this->make_group_with_nyp_tier( $nyp_meta ) );

		$this->assertStringContainsString( 'value="701"', $html );
		$this->assertStringContainsString( 'value="702"', $html );
	}

	/**
	 * Meta that gives a Name Your Price tier a price.
	 *
	 * @return array
	 */
	public function priced_nyp_meta() {
		return [
			'suggested price'                     => [ [ '_suggested_price' => '5' ] ],
			'minimum price'                       => [ [ '_min_price' => '3' ] ],
			'suggested price with a 0.00 minimum' => [
				[
					'_suggested_price' => '5',
					'_min_price'       => '0.00',
				],
			],
		];
	}

	/**
	 * The switch modal keeps every tier: the reader names an amount there, and the
	 * modal starts from what they already pay.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_switch_form_keeps_unpriced_nyp_tier() {
		$this->activate_name_your_price();
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$product     = $this->make_group_with_nyp_tier();
		$switch_data = $this->make_switch_data( $user_id, [ 701 ], 701, 1 );

		$html = $this->render_tier_form( $product, $switch_data );

		$this->assertStringContainsString( 'value="702"', $html );
	}

	/**
	 * A product whose only tiers are unpriced Name Your Price ones has nothing to
	 * sell, which is what lets the Checkout Button hide itself.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_purchasable_tiers_are_empty_when_every_tier_is_unpriced_nyp() {
		$this->activate_name_your_price();
		$this->make_tier_product( 711, [ '_nyp' => 'yes' ] );
		$product = wc_create_mock_product(
			[
				'id'       => 710,
				'type'     => 'grouped',
				'children' => [ 711 ],
			]
		);

		$this->assertNotEmpty( Subscriptions_Tiers::get_tiers_by_frequency( $product ) );
		$this->assertSame( [], Subscriptions_Tiers::get_purchasable_tiers( $product ) );
		$this->assertSame( '', $this->render_tier_form( $product ) );
	}

	/**
	 * Without the Name Your Price plugin, a flagged tier with no suggested or minimum price
	 * sells at its regular price, so it's still offered.
	 */
	public function test_flagged_tier_with_a_price_is_offered_without_the_plugin() {
		$html = $this->render_tier_form( $this->make_group_with_nyp_tier() );

		$this->assertStringContainsString( 'value="702"', $html );
	}

	/**
	 * Without the Name Your Price plugin, a flagged product's amount can't be applied, so
	 * a "switch" to the same product with a new amount is blocked as the same subscription.
	 */
	public function test_prevent_switch_blocks_nyp_amount_change_without_the_plugin() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$subscription                    = $this->make_subscription( $user_id, 'active', 102, 10.00, [ '_nyp' => 'yes' ] );
		$_REQUEST['switch-subscription'] = (string) $subscription->get_id();
		$_REQUEST['price']               = '15';

		$this->assertFalse( Subscriptions_Tiers::prevent_switch_to_same_subscription( true, 102 ) );
	}

	/**
	 * Render the tiers form for a product whose only tier is flagged name-your-price.
	 *
	 * @return string The form markup.
	 */
	private function render_single_nyp_tier_form() {
		$product = $this->make_tier_product(
			301,
			[
				'_nyp'             => 'yes',
				'_suggested_price' => '10',
			]
		);
		return $this->render_tier_form( $product );
	}

	/**
	 * Without the Name Your Price plugin, the form doesn't ask for an amount it can't
	 * charge: it offers the tier at its regular price.
	 */
	public function test_form_asks_for_no_amount_without_the_plugin() {
		$html = $this->render_single_nyp_tier_form();

		$this->assertStringNotContainsString( 'name="price"', $html );
		$this->assertStringNotContainsString( 'newspack__subscription-tiers__form nyp', $html );
		$this->assertStringContainsString( 'name="product_id" value="301"', $html );
	}

	/**
	 * With the plugin active, the same tier asks for an amount.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_form_asks_for_an_amount_with_the_plugin() {
		$this->activate_name_your_price();

		$html = $this->render_single_nyp_tier_form();

		$this->assertStringContainsString( 'name="price"', $html );
		$this->assertStringContainsString( 'newspack__subscription-tiers__form nyp', $html );
	}
}
