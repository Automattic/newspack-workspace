<?php
/**
 * Tests the WooCommerce Update Payment Notice status gate (NPPM-2926, Gap B).
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account_Alerts;
use Newspack\My_Account_Donations;
use Newspack\Reader_Activation;
use Newspack\Reader_Activation\Integrations;
use Newspack\WooCommerce_Products;
use Newspack\WooCommerce_Update_Payment_Notice;

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Test file mixes WooCommerce stubs with the test class.

require_once __DIR__ . '/../../mocks/wc-mocks.php';
require_once __DIR__ . '/../integrations/class-sample-integration.php';

if ( ! function_exists( 'is_account_page' ) ) {
	/**
	 * Stub for WooCommerce is_account_page().
	 *
	 * @return bool
	 */
	function is_account_page() {
		return $GLOBALS['newspack_test_is_account_page'] ?? false;
	}
}

if ( ! function_exists( 'wc_get_notices' ) ) {
	/**
	 * Stub for WooCommerce wc_get_notices().
	 *
	 * @return array
	 */
	function wc_get_notices() {
		return $GLOBALS['newspack_test_wc_notices'] ?? [];
	}
}

/**
 * Tests for WooCommerce_Update_Payment_Notice status allowlist logic.
 *
 * Runs in a separate process: the WC Memberships mock defines a global
 * WC_Memberships class + wc_memberships() function, which would otherwise flip
 * Memberships::is_active() true for the whole PHPUnit process and break
 * unrelated suites (PHP defines/classes can't be unset). The mock is loaded in
 * set_up() — which executes inside this class's isolated child process — rather
 * than at file scope or in set_up_before_class() (both run in the shared parent
 * process and would leak the globals into sibling suites). See the same
 * separate-process convention in
 * reader-activation-sync/class-test-content-gate-legacy.php.
 *
 * @group update_payment_notice
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Newspack_Test_WooCommerce_Update_Payment_Notice extends WP_UnitTestCase {
	/**
	 * Reset the mock subscription registry before each test.
	 */
	public function set_up() {
		parent::set_up();
		// Loaded here (isolated child process), not at file scope or in
		// set_up_before_class() (shared parent), so the global WC_Memberships
		// class / wc_memberships() never leak into unrelated suites.
		require_once __DIR__ . '/../../mocks/wc-memberships-mocks.php';
		global $subscriptions_database, $products_database, $orders_database;
		$subscriptions_database = [];
		$products_database      = [];
		$orders_database        = [];
		global $wc_memberships_plans, $wc_memberships_active_memberships, $wc_memberships_plan_subscription_products, $wc_memberships_membership_subscriptions;
		$wc_memberships_plans                      = [];
		$wc_memberships_active_memberships         = [];
		$wc_memberships_plan_subscription_products = [];
		$wc_memberships_membership_subscriptions   = [];
		global $wcs_grouped_parents;
		$wcs_grouped_parents = [];
		global $wc_mock_notices;
		$wc_mock_notices = [];
		My_Account_Donations::reset_cache();
		require_once __DIR__ . '/../../mocks/wcs-gifting-mock.php';
		\WCS_Gifting::$recipients = [];
	}

	/**
	 * Clear the gift stub, whose store is shared across test classes.
	 */
	public function tear_down() {
		\WCS_Gifting::$recipients = [];
		delete_option( Reader_Activation::OPTIONS_PREFIX . My_Account_Alerts::SETTING );
		My_Account_Alerts::reset_cache();
		parent::tear_down();
	}

	/**
	 * Call the private get_notices() via reflection.
	 *
	 * @return string[]
	 */
	private function get_notices() {
		$method = new ReflectionMethod( WooCommerce_Update_Payment_Notice::class, 'get_notices' );
		$method->setAccessible( true );
		return $method->invoke( null );
	}

	/**
	 * Register a logged-in customer and return its ID.
	 *
	 * @return int
	 */
	private function make_current_customer() {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $user_id );
		return $user_id;
	}

	/**
	 * Build a minimal line item exposing the methods the notice path uses.
	 *
	 * @param int $product_id Product ID.
	 * @return object
	 */
	private function make_line_item( $product_id ) {
		return new class( $product_id ) {
			/**
			 * Product ID this line item refers to.
			 *
			 * @var int
			 */
			private $product_id;

			/**
			 * Constructor.
			 *
			 * @param int $product_id Product ID.
			 */
			public function __construct( $product_id ) {
				$this->product_id = $product_id;
			}

			/**
			 * Return the product ID.
			 *
			 * @return int
			 */
			public function get_product_id() {
				return $this->product_id;
			}

			/**
			 * Return the variation ID: none, for a simple product.
			 *
			 * @return int
			 */
			public function get_variation_id() {
				return 0;
			}

			/**
			 * Return the WC_Product object for this line item.
			 *
			 * @return WC_Product|false
			 */
			public function get_product() {
				return wc_get_product( $this->product_id );
			}

			/**
			 * Return the line item's name, as the product is called.
			 *
			 * @return string
			 */
			public function get_name() {
				$product = $this->get_product();
				return $product ? $product->get_name() : '';
			}
		};
	}

	/**
	 * Register a subscription that needs payment, owned by the current customer.
	 *
	 * @param int    $customer_id Customer ID.
	 * @param string $status      Subscription status.
	 * @param int    $product_id  Product ID granted by the subscription.
	 * @return WC_Subscription
	 */
	private function make_needs_payment_subscription( $customer_id, $status, $product_id ) {
		return wcs_create_subscription(
			[
				'customer_id'   => $customer_id,
				'status'        => $status,
				'needs_payment' => true,
				'products'      => [ $product_id ],
				'items'         => [ $this->make_line_item( $product_id ) ],
			]
		);
	}

	/**
	 * Statuses that must NOT produce a notice even when needs_payment() is true.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function non_recoverable_status_provider() {
		return [
			'expired'        => [ 'expired' ],
			'switched'       => [ 'switched' ],
			'active'         => [ 'active' ],
			'pending-cancel' => [ 'pending-cancel' ],
			'cancelled'      => [ 'cancelled' ],
		];
	}

	/**
	 * Non-recoverable statuses must not produce a payment notice even if needs_payment() is true.
	 *
	 * @dataProvider non_recoverable_status_provider
	 *
	 * @param string $status Subscription status.
	 */
	public function test_no_notice_for_non_recoverable_status( $status ) {
		$customer_id = $this->make_current_customer();
		$product     = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro',
			]
		);
		$this->make_needs_payment_subscription( $customer_id, $status, $product->get_id() );

		$this->assertSame( [], $this->get_notices(), "Status '$status' must not produce a payment notice." );
	}

	/**
	 * The documented incident: an expired subscription with a stale unpaid renewal order.
	 */
	public function test_no_notice_for_expired_with_stale_unpaid_order() {
		$customer_id = $this->make_current_customer();
		$product     = wc_create_mock_product(
			[
				'id'   => 54427,
				'name' => 'Newsroom Pro – Monthly',
			]
		);
		// needs_payment() true models the stale unpaid failed-renewal order still attached.
		$this->make_needs_payment_subscription( $customer_id, 'expired', $product->get_id() );

		$this->assertSame( [], $this->get_notices(), 'An expired subscription with a stale unpaid order must not nag.' );
	}

	/**
	 * Recoverable statuses still fire (regression guard).
	 */
	public function test_notice_fires_for_on_hold() {
		$customer_id = $this->make_current_customer();
		$product     = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro',
			]
		);
		$this->make_needs_payment_subscription( $customer_id, 'on-hold', $product->get_id() );

		$notices = $this->get_notices();
		$this->assertCount( 1, $notices, 'An on-hold subscription that needs payment must produce a notice.' );
		$this->assertStringContainsString( 'Newsroom Pro', $notices[0] );
	}

	/**
	 * A group of the same product replaces an unpaid subscription for its owner only while
	 * they hold a seat in it: without one they still have to pay for their own access.
	 */
	public function test_notice_fires_when_the_owner_has_no_seat_in_an_active_group() {
		$customer_id = $this->make_current_customer();
		$product     = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro',
			]
		);
		$this->make_needs_payment_subscription( $customer_id, 'on-hold', $product->get_id() );
		$group = wcs_create_subscription(
			[
				'customer_id' => $customer_id,
				'status'      => 'active',
				'products'    => [ $product->get_id() ],
				'items'       => [ $this->make_line_item( $product->get_id() ) ],
				'meta'        => [ \Newspack\Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled' => 'yes' ],
			]
		);
		$this->assertSame( [], $this->get_notices() );

		\Newspack\Group_Subscription::set_owner_seat( $group, false );
		$this->assertCount( 1, $this->get_notices() );
	}

	/**
	 * A pending subscription that needs payment fires a notice (regression guard).
	 */
	public function test_notice_fires_for_pending() {
		$customer_id = $this->make_current_customer();
		$product     = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro',
			]
		);
		$this->make_needs_payment_subscription( $customer_id, 'pending', $product->get_id() );

		$this->assertCount( 1, $this->get_notices(), 'A pending subscription that needs payment must produce a notice.' );
	}

	/**
	 * A recoverable status that does NOT need payment produces nothing.
	 */
	public function test_no_notice_when_payment_not_needed() {
		$customer_id = $this->make_current_customer();
		$product     = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro',
			]
		);
		wcs_create_subscription(
			[
				'customer_id'   => $customer_id,
				'status'        => 'on-hold',
				'needs_payment' => false,
				'products'      => [ $product->get_id() ],
				'items'         => [ $this->make_line_item( $product->get_id() ) ],
			]
		);

		$this->assertSame( [], $this->get_notices(), 'No notice when the subscription does not need payment.' );
	}

	/**
	 * Pin the recoverable-status allowlist to its reviewed value. This does NOT
	 * auto-detect new WooCommerce Subscriptions statuses — the known set is listed
	 * here, not queried. It fails when the allowlist itself changes, or gains a
	 * status outside the known set, forcing a human to confirm a new status is
	 * genuinely recoverable before it ships. NPPM-2926.
	 */
	public function test_allowlist_is_pinned_against_known_wcs_statuses() {
		$known_wcs_statuses = [ 'pending', 'active', 'on-hold', 'cancelled', 'switched', 'expired', 'pending-cancel' ];

		$reflection = new ReflectionClass( \Newspack\WooCommerce_Update_Payment_Notice::class );
		$allowlist  = $reflection->getConstant( 'NOTICE_RECOVERABLE_STATUSES' );

		$unknown = array_diff( $allowlist, $known_wcs_statuses );
		$this->assertSame( [], array_values( $unknown ), 'Allowlist contains a status not in the known WCS set.' );

		$this->assertEqualSets(
			[ 'on-hold', 'pending' ],
			$allowlist,
			'Allowlist changed. Confirm any new status is genuinely recoverable before updating this guard.'
		);
	}

	/**
	 * Invoke the private Memberships::get_plan_ids_for_product() via reflection.
	 *
	 * @param \WC_Product $product Product.
	 * @return int[]
	 */
	private function get_plan_ids_for_product( $product ) {
		$method = new ReflectionMethod( \Newspack\Memberships::class, 'get_plan_ids_for_product' );
		$method->setAccessible( true );
		return $method->invoke( null, $product );
	}

	/**
	 * A simple product is matched to the plan that grants it.
	 */
	public function test_plan_lookup_matches_simple_product() {
		newspack_register_mock_membership_plan( 700, [ 4242 ] );
		$product = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro',
			]
		);
		$this->assertSame( [ 700 ], $this->get_plan_ids_for_product( $product ) );
	}

	/**
	 * A variation is matched via its parent variable product.
	 */
	public function test_plan_lookup_matches_variation_via_parent() {
		newspack_register_mock_membership_plan( 701, [ 54426 ] );
		$variation = wc_create_mock_product(
			[
				'id'        => 54427,
				'name'      => 'Newsroom Pro – Monthly',
				'parent_id' => 54426,
			]
		);
		$this->assertSame( [ 701 ], $this->get_plan_ids_for_product( $variation ) );
	}

	/**
	 * A simple product (parent_id 0) must never match a plan that grants product 0.
	 */
	public function test_plan_lookup_does_not_query_empty_parent() {
		newspack_register_mock_membership_plan( 702, [ 0 ] );
		$product = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro',
			]
		);
		$this->assertSame( [], $this->get_plan_ids_for_product( $product ) );
	}

	/**
	 * No plan grants the product → empty result.
	 */
	public function test_plan_lookup_empty_when_memberships_have_no_match() {
		newspack_register_mock_membership_plan( 703, [ 9999 ] );
		$product = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro',
			]
		);
		$this->assertSame( [], $this->get_plan_ids_for_product( $product ) );
	}

	/**
	 * Equivalent access is detected via an active membership record.
	 */
	public function test_equivalent_access_via_active_membership() {
		$user_id = self::factory()->user->create();
		newspack_register_mock_membership_plan( 800, [ 4242, 99603 ] );
		global $wc_memberships_active_memberships;
		$wc_memberships_active_memberships[ $user_id ] = [ 800 ];

		$product = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro – Monthly',
			]
		);
		$this->assertTrue( \Newspack\Memberships::user_has_equivalent_active_access( $product, $user_id ) );
	}

	/**
	 * An active membership tied to the *evaluated* subscription is not "other"
	 * access — Layer 3 must skip it so the notice the failing subscription needs
	 * is not falsely suppressed (mirrors Layer 2's active-status self-match
	 * proofing). NPPM-2926.
	 */
	public function test_no_equivalent_access_when_active_membership_is_from_evaluated_subscription() {
		$user_id = self::factory()->user->create();
		newspack_register_mock_membership_plan( 803, [ 4242 ] );
		// The user's only active membership for the plan derives from subscription #555.
		global $wc_memberships_active_memberships, $wc_memberships_membership_subscriptions;
		$wc_memberships_active_memberships[ $user_id ]       = [ 803 ];
		$wc_memberships_membership_subscriptions[ $user_id ] = [ 803 => 555 ];

		$product = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro – Monthly',
			]
		);

		// Excluding #555 (the evaluated subscription) → no equivalent access.
		$this->assertFalse( \Newspack\Memberships::user_has_equivalent_active_access( $product, $user_id, 555 ) );
		// The same membership tied to a *different* subscription still counts.
		$this->assertTrue( \Newspack\Memberships::user_has_equivalent_active_access( $product, $user_id, 999 ) );
	}

	/**
	 * Equivalent access is detected via an active subscription covering the same plan.
	 */
	public function test_equivalent_access_via_active_subscription_for_same_plan() {
		$user_id = self::factory()->user->create();
		// Plan 801 is granted by products 4242 (the offending one's product) and 99603 (the active one's).
		newspack_register_mock_membership_plan( 801, [ 4242, 99603 ] );
		// User holds an ACTIVE subscription on the *other* product (99603), no active membership record.
		wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'active',
				'products'    => [ 99603 ],
			]
		);

		$product = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro – Monthly',
			]
		);
		$this->assertTrue( \Newspack\Memberships::user_has_equivalent_active_access( $product, $user_id ) );
	}

	/**
	 * No equivalent access when the user has neither an active membership nor subscription.
	 */
	public function test_no_equivalent_access_when_neither_membership_nor_subscription() {
		$user_id = self::factory()->user->create();
		newspack_register_mock_membership_plan( 802, [ 4242, 99603 ] );

		$product = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro – Monthly',
			]
		);
		$this->assertFalse( \Newspack\Memberships::user_has_equivalent_active_access( $product, $user_id ) );
	}

	/**
	 * No equivalent access when no membership plans are registered.
	 */
	public function test_no_equivalent_access_when_no_plans_registered() {
		// With no registered plans, get_plan_ids_for_product() returns [] and the
		// helper must return false (fallback to Layer 1 only).
		$user_id = self::factory()->user->create();
		$product = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro',
			]
		);
		$this->assertFalse( \Newspack\Memberships::user_has_equivalent_active_access( $product, $user_id ) );
	}

	/**
	 * An active membership for the same plan suppresses the payment notice.
	 */
	public function test_no_notice_when_equivalent_membership_access_exists() {
		$customer_id = $this->make_current_customer();
		// Two different products granting the same plan; reader holds active membership.
		newspack_register_mock_membership_plan( 900, [ 4242, 99603 ] );
		global $wc_memberships_active_memberships;
		$wc_memberships_active_memberships[ $customer_id ] = [ 900 ];
		wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro – Monthly',
			]
		);
		// The offending, recoverable subscription on product 4242.
		$this->make_needs_payment_subscription( $customer_id, 'on-hold', 4242 );

		$this->assertSame( [], $this->get_notices(), 'Equivalent active membership must suppress the notice.' );
	}

	/**
	 * An active subscription for the same plan suppresses the payment notice.
	 */
	public function test_no_notice_when_equivalent_active_subscription_exists() {
		$customer_id = $this->make_current_customer();
		newspack_register_mock_membership_plan( 901, [ 4242, 99603 ] );
		wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro – Monthly',
			]
		);
		// Active subscription on the *other* product 99603 grants the same plan.
		wcs_create_subscription(
			[
				'customer_id' => $customer_id,
				'status'      => 'active',
				'products'    => [ 99603 ],
			]
		);
		// The offending, recoverable subscription on product 4242.
		$this->make_needs_payment_subscription( $customer_id, 'on-hold', 4242 );

		$this->assertSame( [], $this->get_notices(), 'An active subscription for the same plan must suppress the notice.' );
	}

	/**
	 * Without equivalent access the payment notice still fires (regression guard).
	 */
	public function test_notice_still_fires_without_equivalent_access() {
		$customer_id = $this->make_current_customer();
		// Plan exists but the reader has neither active membership nor an equivalent active sub.
		newspack_register_mock_membership_plan( 902, [ 4242, 99603 ] );
		wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro – Monthly',
			]
		);
		$this->make_needs_payment_subscription( $customer_id, 'on-hold', 4242 );

		$this->assertCount( 1, $this->get_notices(), 'No equivalent access — the notice must still fire.' );
	}

	/**
	 * Another active subscription of the product, as [ who it belongs to, whether the notice shows ].
	 *
	 * @return array[]
	 */
	public function data_other_active_subscriptions() {
		return [
			'the reader\'s own'           => [ 'own', false ],
			'a gift the reader received'  => [ 'received', false ],
			'a gift the reader gave away' => [ 'given', true ],
		];
	}

	/**
	 * Another active subscription of the product hides the notice only when the
	 * reader holds it: a gift they gave away gives them no access.
	 *
	 * @dataProvider data_other_active_subscriptions
	 *
	 * @param string $kind  Whose subscription it is.
	 * @param bool   $shows Whether the notice shows.
	 */
	public function test_other_active_subscription_hides_the_notice_only_when_held( $kind, $shows ) {
		$customer_id = $this->make_current_customer();
		$other_id    = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$product_id  = wc_create_mock_product( [ 'id' => 4242 ] )->get_id();
		$this->make_needs_payment_subscription( $customer_id, 'on-hold', $product_id );
		$active = wcs_create_subscription(
			[
				'customer_id' => 'received' === $kind ? $other_id : $customer_id,
				'status'      => 'active',
				'items'       => [ $this->make_line_item( $product_id ) ],
			]
		);
		if ( 'own' !== $kind ) {
			$recipient_id = 'received' === $kind ? $customer_id : $other_id;
			\WCS_Gifting::$recipients[ $active->get_id() ] = $recipient_id;
			add_filter( 'wcs_get_users_subscriptions', fn( $subs, $user_id ) => (int) $user_id === $recipient_id ? $subs + [ $active->get_id() => $active ] : $subs, 10, 2 );
		}

		$this->assertCount( $shows ? 1 : 0, $this->get_notices() );
	}

	/**
	 * An active subscription to another variation of the product hides the notice.
	 */
	public function test_active_subscription_to_another_variation_hides_the_notice() {
		$customer_id = $this->make_current_customer();
		wc_create_mock_product(
			[
				'id'       => 4300,
				'type'     => 'variable',
				'children' => [ 4301, 4302 ],
			]
		);
		foreach ( [ 4301, 4302 ] as $variation_id ) {
			wc_create_mock_product(
				[
					'id'        => $variation_id,
					'parent_id' => 4300,
				]
			);
		}
		$this->make_needs_payment_subscription( $customer_id, 'on-hold', 4301 );
		$this->assertCount( 1, $this->get_notices(), 'The notice shows while the reader holds no variation.' );

		wcs_create_subscription(
			[
				'customer_id' => $customer_id,
				'status'      => 'active',
				'items'       => [ $this->make_line_item( 4302 ) ],
			]
		);

		$this->assertCount( 0, $this->get_notices() );
	}

	/**
	 * A product belonging to a grouped product is matched to a plan granting the grouped parent.
	 */
	public function test_plan_lookup_matches_grouped_parent() {
		newspack_register_mock_membership_plan( 704, [ 8000 ] );
		global $wcs_grouped_parents;
		$product = wc_create_mock_product(
			[
				'id'   => 8001,
				'name' => 'Grouped child',
			]
		);
		$wcs_grouped_parents[8001] = [ 8000 ];
		$this->assertSame( [ 704 ], $this->get_plan_ids_for_product( $product ) );
	}

	/**
	 * A variation whose parent belongs to a grouped product is matched to a plan
	 * granting that grouped parent. WC_Subscriptions_Product::get_parent_ids()
	 * resolves grouped parents by matching the grouped product's `_children` meta,
	 * which holds top-level product IDs and never variation IDs -- so the grouped
	 * lookup only finds anything when it runs against the resolved parent.
	 */
	public function test_plan_lookup_matches_grouped_parent_of_variation() {
		newspack_register_mock_membership_plan( 705, [ 8100 ] );
		global $wcs_grouped_parents;
		wc_create_mock_product(
			[
				'id'   => 8101,
				'name' => 'Grouped child (variable)',
			]
		);
		$variation = wc_create_mock_product(
			[
				'id'        => 8102,
				'name'      => 'Grouped child – Monthly',
				'parent_id' => 8101,
			]
		);
		// The grouped parent is registered against the top-level product only,
		// as WC Subscriptions does -- the variation resolves to nothing.
		$wcs_grouped_parents[8101] = [ 8100 ];
		$this->assertSame( [ 705 ], $this->get_plan_ids_for_product( $variation ) );
	}

	/**
	 * When a product grants several plans and only some are still active, the
	 * reader must keep seeing the notice: paying is still required to restore
	 * the uncovered plan.
	 */
	public function test_no_equivalent_access_when_only_some_plans_are_covered() {
		$user_id = self::factory()->user->create();
		newspack_register_mock_membership_plan( 810, [ 4242 ] );
		newspack_register_mock_membership_plan( 811, [ 4242 ] );
		// Plan 810 is still active; plan 811 is not covered by either layer.
		global $wc_memberships_active_memberships;
		$wc_memberships_active_memberships[ $user_id ] = [ 810 ];
		$product                                       = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro',
			]
		);
		$this->assertFalse( \Newspack\Memberships::user_has_equivalent_active_access( $product, $user_id ) );
	}

	/**
	 * When every plan a product grants is still covered -- here one by an active
	 * membership and the other by a separate active subscription -- access is
	 * equivalent and the notice is suppressed.
	 */
	public function test_equivalent_access_when_all_plans_are_covered() {
		$user_id = self::factory()->user->create();
		newspack_register_mock_membership_plan( 812, [ 4242 ] );
		newspack_register_mock_membership_plan( 813, [ 4242, 99603 ] );
		global $wc_memberships_active_memberships;
		$wc_memberships_active_memberships[ $user_id ] = [ 812 ];
		wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'active',
				'products'    => [ 99603 ],
			]
		);
		$product = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro',
			]
		);
		$this->assertTrue( \Newspack\Memberships::user_has_equivalent_active_access( $product, $user_id ) );
	}

	/**
	 * A pending-cancel subscription (still has access until period end) counts as equivalent access.
	 */
	public function test_equivalent_access_via_pending_cancel_subscription() {
		$user_id = self::factory()->user->create();
		newspack_register_mock_membership_plan( 803, [ 4242, 99603 ] );
		wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'pending-cancel',
				'products'    => [ 99603 ],
			]
		);
		$product = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro – Monthly',
			]
		);
		$this->assertTrue( \Newspack\Memberships::user_has_equivalent_active_access( $product, $user_id ) );
	}

	/**
	 * Variation-accuracy guard: when a plan grants ONLY the variation (not its
	 * parent), suppression must use the variation-accurate $line_item->get_product()
	 * and not wc_get_product( get_product_id() ) (which returns the parent).
	 */
	public function test_no_notice_for_variation_when_plan_grants_the_variation() {
		$customer_id = $this->make_current_customer();
		// Plan grants ONLY the variation (54427), not its parent (54426).
		newspack_register_mock_membership_plan( 903, [ 54427 ] );
		global $wc_memberships_active_memberships;
		$wc_memberships_active_memberships[ $customer_id ] = [ 903 ];
		wc_create_mock_product(
			[
				'id'   => 54426,
				'name' => 'Newsroom Pro – Monthly (variable)',
			]
		);
		wc_create_mock_product(
			[
				'id'        => 54427,
				'name'      => 'Newsroom Pro – Monthly',
				'parent_id' => 54426,
			]
		);
		// Line item: get_product_id() is the PARENT (54426); get_product() is the VARIATION (54427).
		$line_item = new class() {
			/**
			 * Return the parent product ID (54426), not the variation.
			 *
			 * @return int
			 */
			public function get_product_id() {
				return 54426;
			}
			/**
			 * Return the variation product object (54427).
			 *
			 * @return WC_Product|false
			 */
			public function get_product() {
				return wc_get_product( 54427 );
			}
		};
		wcs_create_subscription(
			[
				'customer_id'   => $customer_id,
				'status'        => 'on-hold',
				'needs_payment' => true,
				'products'      => [ 54426 ],
				'items'         => [ $line_item ],
			]
		);

		$this->assertSame( [], $this->get_notices(), 'A variation-only plan must suppress via the variation-accurate product.' );
	}

	/**
	 * Build a renewal order of a subscription to the given product, billed every month.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $status     Order status.
	 * @return WC_Order
	 */
	private function make_renewal_order( $product_id, $status ) {
		require_once __DIR__ . '/../../mocks/on-hold-duration-mocks.php';
		$subscription = wcs_create_subscription(
			[
				'customer_id'      => $this->make_current_customer(),
				'status'           => 'on-hold',
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'total'            => 15,
				'items'            => [ $this->make_line_item( $product_id ) ],
			]
		);
		$GLOBALS['teams_mock_subscriptions'] = [ $subscription ];
		$order                               = wcs_create_renewal_order( $subscription );
		$order->data['status']               = $status;
		return $order;
	}

	/**
	 * A failed monthly donation renewal says the payment failed and what paying restarts.
	 */
	public function test_order_payment_message_for_a_failed_donation_renewal() {
		$product = wc_create_mock_product( [ 'id' => 4242 ] );
		update_post_meta( $product->get_id(), \Newspack\WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		$order = $this->make_renewal_order( $product->get_id(), 'failed' );

		$this->assertSame(
			"This payment didn't go through. Pay $15.00 to restart your monthly donation.",
			WooCommerce_Update_Payment_Notice::get_order_payment_message( $order, '$15.00' )
		);
	}

	/**
	 * A subscription renewal asks to reactivate the subscription.
	 */
	public function test_order_payment_message_for_a_subscription_renewal() {
		$product = wc_create_mock_product( [ 'id' => 4243 ] );
		$order   = $this->make_renewal_order( $product->get_id(), 'pending' );

		$this->assertSame(
			'Pay $15.00 to reactivate your subscription.',
			WooCommerce_Update_Payment_Notice::get_order_payment_message( $order, '$15.00' )
		);
	}

	/**
	 * A plain order asks to complete the order, after the failed payment when there was one.
	 */
	public function test_order_payment_message_for_a_plain_order() {
		$order = new WC_Order(
			[
				'status' => 'failed',
				'total'  => 20,
			]
		);
		$this->assertSame(
			"This payment didn't go through. Pay $20.00 to complete your order.",
			WooCommerce_Update_Payment_Notice::get_order_payment_message( $order, '$20.00' )
		);

		$order->data['status'] = 'pending';
		$this->assertSame(
			'Pay $20.00 to complete your order.',
			WooCommerce_Update_Payment_Notice::get_order_payment_message( $order, '$20.00' )
		);
	}

	/**
	 * Whether the notice shows on the My Account page for the given endpoint.
	 *
	 * @param string $endpoint Endpoint query var, or an empty string for the dashboard.
	 * @return bool
	 */
	private function is_notice_endpoint( $endpoint ) {
		global $wp;
		$query_vars       = $wp->query_vars;
		$wp->query_vars   = $endpoint ? [ $endpoint => 'view-order' === $endpoint ? '369' : '' ] : [];
		$is_notice_endpoint = WooCommerce_Update_Payment_Notice::is_notice_endpoint();
		$wp->query_vars   = $query_vars;
		return $is_notice_endpoint;
	}

	/**
	 * The notice shows on Account settings, the subscriptions list, a subscription's
	 * page, the Orders list and the Donations page, and nowhere else in My Account,
	 * whoever hosts donations.
	 */
	public function test_notice_endpoint_allowlist() {
		$customer_id = $this->make_current_customer();
		$this->make_needs_payment_subscription( $customer_id, 'on-hold', $this->make_donation_product() );

		foreach ( [ 'edit-account', 'subscriptions', 'view-subscription', 'orders', 'donations' ] as $endpoint ) {
			$this->assertTrue( $this->is_notice_endpoint( $endpoint ), $endpoint );
		}
		foreach ( [ '', 'view-order', 'newsletters', 'payment-methods', 'add-payment-method', 'edit-address', 'group' ] as $endpoint ) {
			$this->assertFalse( $this->is_notice_endpoint( $endpoint ), $endpoint );
		}

		$host = $this->host_donations_on_integration();
		$this->assertTrue( $this->is_notice_endpoint( $host ) );
		$this->assertFalse( $this->is_notice_endpoint( 'donations' ) );
		foreach ( [ 'newsletters', 'payment-methods', 'edit-address', 'view-order' ] as $endpoint ) {
			$this->assertFalse( $this->is_notice_endpoint( $endpoint ), $endpoint );
		}
	}

	/**
	 * A subscription's page shows only that subscription's notice.
	 */
	public function test_subscription_page_shows_only_its_own_notice() {
		$customer_id = $this->make_current_customer();
		$first       = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro',
			]
		);
		$second      = wc_create_mock_product(
			[
				'id'   => 4343,
				'name' => 'Newsroom Plus',
			]
		);
		$this->make_needs_payment_subscription( $customer_id, 'on-hold', $first->get_id() );
		$viewed = $this->make_needs_payment_subscription( $customer_id, 'on-hold', $second->get_id() );

		$this->assertCount( 2, $this->get_notices() );

		set_query_var( 'view-subscription', $viewed->get_id() );
		$notices = $this->get_notices();
		set_query_var( 'view-subscription', '' );

		$this->assertCount( 1, $notices );
		$this->assertStringContainsString( 'Newsroom Plus', $notices[0] );
	}

	/**
	 * Make a donation product.
	 *
	 * @return int The product ID.
	 */
	private function make_donation_product() {
		wc_create_mock_product(
			[
				'id'   => 9101,
				'name' => 'Monthly donation',
			]
		);
		update_post_meta( 9101, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		return 9101;
	}

	/**
	 * Register an active integration whose My Account page hosts donations.
	 *
	 * @return string The page's endpoint slug.
	 */
	private function host_donations_on_integration() {
		$integration                       = new Sample_Integration( 'donations-host', 'Donations host' );
		$integration->my_account_menu_item = [
			'slug'    => 'partner-donations',
			'label'   => 'Donations',
			'section' => 'donations',
		];
		Integrations::register( $integration );
		Integrations::enable( 'donations-host' );
		Integrations::register_my_account_endpoints();
		return 'partner-donations';
	}

	/**
	 * Run the notice hook for a My Account endpoint.
	 *
	 * @param string $endpoint Endpoint query var.
	 * @return array The notices queued.
	 */
	private function queued_notices_on( $endpoint ) {
		global $wp, $wc_mock_notices;
		$wc_mock_notices                          = [];
		$GLOBALS['newspack_test_is_account_page'] = true;
		$query_vars                               = $wp->query_vars;
		$wp->query_vars                           = [ $endpoint => '' ];
		WooCommerce_Update_Payment_Notice::maybe_add_wc_notices();
		$wp->query_vars                           = $query_vars;
		$GLOBALS['newspack_test_is_account_page'] = false;
		return $wc_mock_notices;
	}

	/**
	 * The notice shows on our own Donations page.
	 */
	public function test_notice_shows_on_the_donations_endpoint() {
		$customer_id = $this->make_current_customer();
		$this->make_needs_payment_subscription( $customer_id, 'on-hold', $this->make_donation_product() );

		$queued = $this->queued_notices_on( 'donations' );
		$this->assertCount( 1, $queued );
		$this->assertStringContainsString( 'Your recurring donation of', $queued[0]['notice'] );
		$this->assertStringContainsString( 'has stopped. <br>Please <a', $queued[0]['notice'] );
		$this->assertStringContainsString( 'update your payment method', $queued[0]['notice'] );
	}

	/**
	 * The notice shows on an integration's page that hosts donations, once, the same
	 * as on the Subscriptions page.
	 */
	public function test_notice_shows_once_on_an_integration_hosted_donations_page() {
		$host = $this->host_donations_on_integration();

		$customer_id = $this->make_current_customer();
		$this->make_needs_payment_subscription( $customer_id, 'on-hold', $this->make_donation_product() );

		$on_host          = $this->queued_notices_on( $host );
		$on_subscriptions = $this->queued_notices_on( 'subscriptions' );
		$this->assertCount( 1, $on_host );
		$this->assertSame( $on_subscriptions, $on_host );
	}

	/**
	 * A reader without donations is redirected away from the Donations page, so no
	 * notice is queued for it, even with another subscription on hold.
	 */
	public function test_no_notice_on_the_donations_page_for_a_reader_without_donations() {
		$customer_id = $this->make_current_customer();
		$product     = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro',
			]
		);
		$this->make_needs_payment_subscription( $customer_id, 'on-hold', $product->get_id() );

		$this->assertSame( [], $this->queued_notices_on( 'donations' ) );
		$this->assertCount( 1, $this->queued_notices_on( 'subscriptions' ) );
	}

	/**
	 * An integration-hosted donations page is never redirected away, so a reader with
	 * no donation and a subscription on hold still gets the notice there.
	 */
	public function test_notice_shows_on_an_integration_hosted_page_for_a_reader_without_donations() {
		$host        = $this->host_donations_on_integration();
		$customer_id = $this->make_current_customer();
		$product     = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro',
			]
		);
		$this->make_needs_payment_subscription( $customer_id, 'on-hold', $product->get_id() );

		$this->assertCount( 1, $this->queued_notices_on( $host ) );
	}

	/**
	 * Register a subscription on hold because its renewal payment failed, owned by the customer.
	 *
	 * @param int $customer_id Customer ID.
	 * @param int $product_id  Product ID.
	 * @return WC_Subscription
	 */
	private function make_failed_renewal_subscription( $customer_id, $product_id ) {
		return wcs_create_subscription(
			[
				'customer_id'      => $customer_id,
				'status'           => 'on-hold',
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'needs_payment'    => true,
				'products'         => [ $product_id ],
				'items'            => [ $this->make_line_item( $product_id ) ],
				'related_orders'   => [
					'renewal' => [
						new WC_Order(
							[
								'status'      => 'failed',
								'total'       => 15,
								'customer_id' => $customer_id,
							]
						),
					],
				],
			]
		);
	}

	/**
	 * Run the notice hook for a My Account endpoint with a value.
	 *
	 * @param string $endpoint Endpoint query var.
	 * @param string $value    Its value, such as a page number or subscription ID.
	 * @return array The notices queued.
	 */
	private function queued_notices_at( $endpoint, $value ) {
		global $wp, $wc_mock_notices;
		My_Account_Alerts::reset_cache();
		$wc_mock_notices                          = [];
		$GLOBALS['newspack_test_is_account_page'] = true;
		$query_vars                               = $wp->query_vars;
		$wp->query_vars                           = [ $endpoint => $value ];
		set_query_var( $endpoint, $value );
		WooCommerce_Update_Payment_Notice::maybe_add_wc_notices();
		set_query_var( $endpoint, '' );
		$wp->query_vars                           = $query_vars;
		$GLOBALS['newspack_test_is_account_page'] = false;
		return $wc_mock_notices;
	}

	/**
	 * With Show Alerts off, no My Account page queues the payment notice, for a
	 * subscription or a donation, so none can follow a redirect to the Overview.
	 * The cards and the subscription's own page keep their inline notice.
	 */
	public function test_no_queued_notice_on_my_account_with_alerts_off() {
		Reader_Activation::update_setting( My_Account_Alerts::SETTING, false );
		$customer_id  = $this->make_current_customer();
		$product      = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro',
			]
		);
		$subscription = $this->make_failed_renewal_subscription( $customer_id, $product->get_id() );
		$this->make_failed_renewal_subscription( $customer_id, $this->make_donation_product() );
		$this->make_needs_payment_subscription( $customer_id, 'pending', $product->get_id() );

		$pages = [
			[ 'edit-account', '' ],
			[ 'orders', '' ],
			[ 'subscriptions', '' ],
			[ 'subscriptions', '2' ],
			[ 'donations', '' ],
			[ 'view-subscription', (string) $subscription->get_id() ],
		];
		foreach ( $pages as [ $endpoint, $value ] ) {
			$this->assertSame( [], $this->queued_notices_at( $endpoint, $value ), $endpoint . ' ' . $value );
		}
	}

	/**
	 * With alerts on, a failed renewal's own page and the first page of the Subscriptions
	 * list show the payment inline, so no notice is queued there either.
	 */
	public function test_failed_subscription_notice_stays_off_the_pages_that_show_it_inline() {
		$customer_id  = $this->make_current_customer();
		$product      = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro',
			]
		);
		$subscription = $this->make_failed_renewal_subscription( $customer_id, $product->get_id() );

		$this->assertSame( [], $this->queued_notices_at( 'view-subscription', (string) $subscription->get_id() ) );
		$this->assertSame( [], $this->queued_notices_at( 'subscriptions', '' ) );
		$this->assertSame( [], $this->queued_notices_at( 'subscriptions', '1' ) );
	}

	/**
	 * With alerts on, the alert above each My Account page's title asks for the payment,
	 * so the queued notice never repeats it, and the pages that show it inline keep doing so.
	 */
	public function test_page_alert_replaces_the_queued_notice() {
		$customer_id  = $this->make_current_customer();
		$product      = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro',
			]
		);
		$subscription = $this->make_failed_renewal_subscription( $customer_id, $product->get_id() );

		foreach ( [ [ 'edit-account', '' ], [ 'orders', '' ], [ 'subscriptions', '2' ], [ 'view-subscription', (string) $subscription->get_id() ] ] as [ $endpoint, $value ] ) {
			$this->assertSame( [], $this->queued_notices_at( $endpoint, $value ), $endpoint );
		}

		Reader_Activation::update_setting( My_Account_Alerts::SETTING, false );
		$this->assertSame( [], $this->queued_notices_at( 'edit-account', '' ), 'Show Alerts off silences the queued notice too.' );
	}

	/**
	 * With Audience Management off, WooCommerce's own My Account has no alert or inline
	 * notice, so the queued notice shows on each page that has it, the dashboard included.
	 */
	public function test_notice_is_queued_on_woocommerce_pages_without_audience_management() {
		require_once __DIR__ . '/../../mocks/wcsg-recipient-addresses-mock.php';
		$GLOBALS['newspack_test_wc_endpoint'] = null;
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		$customer_id  = $this->make_current_customer();
		$product      = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro',
			]
		);
		$subscription = $this->make_failed_renewal_subscription( $customer_id, $product->get_id() );

		foreach ( [ [ 'page', '' ], [ 'edit-account', '' ], [ 'orders', '' ], [ 'subscriptions', '' ], [ 'view-subscription', (string) $subscription->get_id() ] ] as [ $endpoint, $value ] ) {
			$notices = $this->queued_notices_at( $endpoint, $value );
			$this->assertCount( 1, $notices, $endpoint );
			$text = $notices[0]['notice'];
			$this->assertStringContainsString( 'Newsroom Pro', $text, $endpoint );
			$this->assertStringStartsWith( '<span>', $text, 'The text and its link stay together.' );
		}

		$GLOBALS['newspack_test_wc_endpoint'] = false;
		$this->assertSame( [], $this->queued_notices_at( 'payment-methods', '' ), 'Only the pages above repeat the notice.' );
		$GLOBALS['newspack_test_wc_endpoint'] = null;

		$this->assertSame( [], My_Account_Alerts::get_alerts(), 'No Newspack alert prints on WooCommerce\'s pages.' );
	}

	/**
	 * Newspack's own notices need no wrapper, so theirs keep the text as it is.
	 */
	public function test_notice_has_no_wrapper_with_audience_management() {
		$customer_id = $this->make_current_customer();
		$product     = wc_create_mock_product(
			[
				'id'   => 4242,
				'name' => 'Newsroom Pro',
			]
		);
		$this->make_needs_payment_subscription( $customer_id, 'pending', $product->get_id() );

		$notices = $this->queued_notices_at( 'edit-account', '' );
		$this->assertCount( 1, $notices );
		$this->assertStringStartsNotWith( '<span>', $notices[0]['notice'] );
	}
}
