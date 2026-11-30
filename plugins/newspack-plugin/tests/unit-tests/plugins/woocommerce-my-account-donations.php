<?php
/**
 * Tests for the My Account Donations page, and for keeping donations out of the
 * Subscriptions and Orders pages.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account_Donations;
use Newspack\My_Account_UI_V1;
use Newspack\WooCommerce_Products;

require_once __DIR__ . '/../../mocks/wc-mocks.php';

/**
 * Test the Donations tab and the lists on the Subscriptions, Donations and Orders tabs.
 *
 * @group My_Account_Donations
 */
class Newspack_Test_My_Account_Donations extends WP_UnitTestCase {

	/**
	 * Monthly donation product ID.
	 */
	const DONATION_MONTHLY = 9101;

	/**
	 * One-time donation product ID.
	 */
	const DONATION_ONCE = 9102;

	/**
	 * Non-donation subscription product ID.
	 */
	const DIGITAL = 9103;

	/**
	 * Plain product ID.
	 */
	const TOTE = 9104;

	/**
	 * The menu WooCommerce builds before Newspack's filters run, in Newspack's order.
	 */
	const MENU = [
		'edit-account'    => 'Account settings',
		'subscriptions'   => 'Subscriptions',
		'orders'          => 'Orders',
		'payment-methods' => 'Payment information',
		'customer-logout' => 'Log out',
	];

	/**
	 * Next mock subscription ID.
	 *
	 * @var int
	 */
	private $next_subscription_id = 9500;

	/**
	 * Set up products and the Donations endpoint.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $orders_database, $products_database;
		$subscriptions_database = [];
		$orders_database        = [];
		$products_database      = [];
		foreach ( [ self::DONATION_MONTHLY, self::DONATION_ONCE, self::DIGITAL, self::TOTE ] as $product_id ) {
			wc_create_mock_product(
				[
					'id'   => $product_id,
					'name' => 'Product ' . $product_id,
				]
			);
		}
		update_post_meta( self::DONATION_MONTHLY, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		update_post_meta( self::DONATION_ONCE, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		add_filter( 'woocommerce_get_query_vars', [ My_Account_Donations::class, 'add_query_var' ] );
		My_Account_Donations::reset_cache();
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		remove_filter( 'woocommerce_get_query_vars', [ My_Account_Donations::class, 'add_query_var' ] );
		My_Account_Donations::stop_excluding_donation_subscriptions();
		My_Account_Donations::reset_cache();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Create an order.
	 *
	 * @param int   $user_id    Customer.
	 * @param int   $product_id Product.
	 * @param array $meta       Order meta.
	 * @return WC_Order
	 */
	private function make_order( int $user_id, int $product_id, array $meta = [] ): WC_Order {
		return new WC_Order(
			[
				'customer_id' => $user_id,
				'status'      => 'completed',
				'total'       => 10,
				'items'       => [ new WC_Order_Item_Product( [ 'product_id' => $product_id ] ) ],
				'meta'        => $meta,
			]
		);
	}

	/**
	 * Create a subscription with a parent order and a renewal order.
	 *
	 * @param int $user_id    Customer.
	 * @param int $product_id Product.
	 * @return WC_Subscription
	 */
	private function make_subscription( int $user_id, int $product_id ): WC_Subscription {
		$subscription_id = $this->next_subscription_id++;
		$parent          = $this->make_order( $user_id, $product_id );
		$renewal         = $this->make_order( $user_id, $product_id, [ '_subscription_renewal' => $subscription_id ] );
		return wcs_create_subscription(
			[
				'id'               => $subscription_id,
				'customer_id'      => $user_id,
				'status'           => 'active',
				'parent_id'        => $parent->get_id(),
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'items'            => [ new WC_Order_Item_Product( [ 'product_id' => $product_id ] ) ],
				'related_orders'   => [
					'parent'  => [ $parent ],
					'renewal' => [ $renewal ],
				],
			]
		);
	}

	/**
	 * A reader, signed in.
	 *
	 * @return int User ID.
	 */
	private function sign_in_reader(): int {
		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $user_id );
		return $user_id;
	}

	/**
	 * The menu a reader sees.
	 *
	 * @return string[] Menu item keys.
	 */
	private function menu_keys(): array {
		return array_keys( My_Account_UI_V1::my_account_menu_items( self::MENU ) );
	}

	/**
	 * A reader whose only purchase is a recurring donation sees Donations, not
	 * Subscriptions or Orders.
	 */
	public function test_recurring_donor_sees_donations_only() {
		$user_id = $this->sign_in_reader();
		$this->make_subscription( $user_id, self::DONATION_MONTHLY );

		$this->assertSame( [ 'edit-account', 'donations', 'payment-methods' ], $this->menu_keys() );
	}

	/**
	 * A reader whose only purchase is a one-off donation sees Donations, not Orders.
	 */
	public function test_one_off_donor_sees_donations_only() {
		$user_id = $this->sign_in_reader();
		$this->make_order( $user_id, self::DONATION_ONCE );

		$this->assertSame( [ 'edit-account', 'donations', 'payment-methods' ], $this->menu_keys() );
	}

	/**
	 * A subscriber sees Subscriptions, named for their one subscription, and no Orders:
	 * its payments are in the subscription's billing history.
	 */
	public function test_subscriber_sees_subscriptions_only() {
		$user_id = $this->sign_in_reader();
		$this->make_subscription( $user_id, self::DIGITAL );

		$items = My_Account_UI_V1::my_account_menu_items( self::MENU );
		$this->assertSame( [ 'edit-account', 'subscriptions', 'payment-methods' ], array_keys( $items ) );
		$this->assertSame( 'Subscription', $items['subscriptions'] );
	}

	/**
	 * A reader with a subscription, donations and a plain order sees Subscriptions,
	 * then Donations, then Orders.
	 */
	public function test_reader_with_everything_sees_donations_after_subscriptions() {
		$user_id = $this->sign_in_reader();
		$this->make_subscription( $user_id, self::DIGITAL );
		$this->make_subscription( $user_id, self::DONATION_MONTHLY );
		$this->make_order( $user_id, self::DONATION_ONCE );
		$this->make_order( $user_id, self::TOTE );

		$this->assertSame( [ 'edit-account', 'subscriptions', 'donations', 'orders', 'payment-methods' ], $this->menu_keys() );
	}

	/**
	 * A reader with only a plain product order sees Orders, and neither Subscriptions nor Donations.
	 */
	public function test_shopper_sees_orders_only() {
		$user_id = $this->sign_in_reader();
		$this->make_order( $user_id, self::TOTE );

		$this->assertSame( [ 'edit-account', 'orders', 'payment-methods' ], $this->menu_keys() );
	}

	/**
	 * Without the Donations endpoint registered, the menu never links to it.
	 */
	public function test_no_donations_item_without_endpoint() {
		remove_filter( 'woocommerce_get_query_vars', [ My_Account_Donations::class, 'add_query_var' ] );
		$user_id = $this->sign_in_reader();
		$this->make_order( $user_id, self::DONATION_ONCE );

		$this->assertNotContains( 'donations', $this->menu_keys() );
	}

	/**
	 * The Subscriptions page lists no recurring donations, and only while it renders.
	 */
	public function test_subscriptions_page_excludes_donations() {
		$user_id    = $this->sign_in_reader();
		$digital    = $this->make_subscription( $user_id, self::DIGITAL );
		$donation   = $this->make_subscription( $user_id, self::DONATION_MONTHLY );
		$all_before = array_keys( wcs_get_users_subscriptions( $user_id ) );

		My_Account_Donations::start_excluding_donation_subscriptions();
		$listed = array_keys( wcs_get_users_subscriptions( $user_id ) );
		My_Account_Donations::stop_excluding_donation_subscriptions();

		$this->assertSame( [ $digital->get_id() ], $listed );
		$this->assertEqualsCanonicalizing( [ $digital->get_id(), $donation->get_id() ], $all_before );
		$this->assertEqualsCanonicalizing( [ $digital->get_id(), $donation->get_id() ], array_keys( wcs_get_users_subscriptions( $user_id ) ) );
	}

	/**
	 * Splitting subscriptions while the Subscriptions page renders still finds donations.
	 */
	public function test_split_ignores_subscriptions_page_filter() {
		$user_id  = $this->sign_in_reader();
		$donation = $this->make_subscription( $user_id, self::DONATION_MONTHLY );

		My_Account_Donations::start_excluding_donation_subscriptions();
		$split = My_Account_Donations::get_user_subscriptions( $user_id );
		My_Account_Donations::stop_excluding_donation_subscriptions();

		$this->assertSame( [ $donation->get_id() ], array_keys( $split['donations'] ) );
	}

	/**
	 * The Orders page leaves out donations and subscription payments.
	 */
	public function test_orders_page_excludes_donations_and_subscription_payments() {
		$user_id  = $this->sign_in_reader();
		$digital  = $this->make_subscription( $user_id, self::DIGITAL );
		$donation = $this->make_subscription( $user_id, self::DONATION_MONTHLY );
		$one_off  = $this->make_order( $user_id, self::DONATION_ONCE );
		$tote     = $this->make_order( $user_id, self::TOTE );

		$args = My_Account_Donations::filter_orders_query(
			[
				'customer' => $user_id,
				'page'     => 1,
				'paginate' => true,
			]
		);

		$expected_excluded = array_merge(
			$digital->get_related_orders( 'ids', 'any' ),
			$donation->get_related_orders( 'ids', 'any' ),
			[ $one_off->get_id() ]
		);
		$this->assertEqualsCanonicalizing( $expected_excluded, $args['exclude'] );
		$this->assertNotContains( $tote->get_id(), $args['exclude'] );
		$this->assertSame( [ $tote->get_id() ], wc_get_orders( array_merge( $args, [ 'return' => 'ids' ] ) ) );
	}

	/**
	 * A renewal order whose subscription is gone still stays off the Orders page.
	 */
	public function test_orders_page_excludes_orphaned_renewal() {
		$teams_renewal_shim = $GLOBALS['teams_mock_is_renewal'] ?? null;
		unset( $GLOBALS['teams_mock_is_renewal'] );
		$user_id = $this->sign_in_reader();
		$renewal = $this->make_order( $user_id, self::TOTE, [ '_subscription_renewal' => 123456 ] );

		$excluded_ids = My_Account_Donations::get_user_orders( $user_id )['excluded_ids'];
		$has_listed   = My_Account_Donations::user_has_listed_orders( $user_id );
		if ( null !== $teams_renewal_shim ) {
			$GLOBALS['teams_mock_is_renewal'] = $teams_renewal_shim;
		}

		$this->assertContains( $renewal->get_id(), $excluded_ids );
		$this->assertFalse( $has_listed );
	}

	/**
	 * The Donations page lists recurring donations and one-off donations, and not the
	 * first payment of a recurring donation, which is in its billing history.
	 */
	public function test_donations_page_lists_recurring_and_one_off_donations() {
		$user_id  = $this->sign_in_reader();
		$donation = $this->make_subscription( $user_id, self::DONATION_MONTHLY );
		$this->make_subscription( $user_id, self::DIGITAL );
		$one_off = $this->make_order( $user_id, self::DONATION_ONCE );
		$this->make_order( $user_id, self::TOTE );

		$this->assertSame( [ $donation->get_id() ], array_keys( My_Account_Donations::get_user_subscriptions( $user_id )['donations'] ) );
		$this->assertSame(
			[ $one_off->get_id() ],
			array_map(
				function( $order ) {
					return $order->get_id();
				},
				My_Account_Donations::get_user_orders( $user_id )['donations']
			)
		);
	}

	/**
	 * The single-subscription redirect counts only subscriptions other than donations.
	 */
	public function test_single_subscription_redirect_ignores_donations() {
		$user_id = $this->sign_in_reader();
		$this->make_subscription( $user_id, self::DONATION_MONTHLY );
		$this->assertFalse( My_Account_Donations::redirect_to_single_subscription( true ) );
		$this->assertNull( My_Account_Donations::get_single_subscription( $user_id ) );

		My_Account_Donations::reset_cache();
		$digital = $this->make_subscription( $user_id, self::DIGITAL );
		$this->assertTrue( My_Account_Donations::redirect_to_single_subscription( true ) );
		$this->assertSame( $digital->get_id(), My_Account_Donations::get_single_subscription( $user_id )->get_id() );
		$this->assertFalse( My_Account_Donations::redirect_to_single_subscription( false ) );
	}

	/**
	 * Each subscription and order belongs to the section that lists it.
	 */
	public function test_sections() {
		$user_id  = $this->sign_in_reader();
		$digital  = $this->make_subscription( $user_id, self::DIGITAL );
		$donation = $this->make_subscription( $user_id, self::DONATION_MONTHLY );
		$one_off  = $this->make_order( $user_id, self::DONATION_ONCE );
		$tote     = $this->make_order( $user_id, self::TOTE );

		$donation_renewal = $donation->get_related_orders( 'all', 'renewal' );
		$digital_renewal  = $digital->get_related_orders( 'all', 'renewal' );

		$this->assertSame( 'subscriptions', My_Account_Donations::get_section( $digital ) );
		$this->assertSame( 'donations', My_Account_Donations::get_section( $donation ) );
		$this->assertSame( 'donations', My_Account_Donations::get_section( $one_off ) );
		$this->assertSame( 'orders', My_Account_Donations::get_section( $tote ) );
		$this->assertSame( 'donations', My_Account_Donations::get_section( reset( $donation_renewal ) ) );
		$this->assertSame( 'subscriptions', My_Account_Donations::get_section( reset( $digital_renewal ) ) );
	}

	/**
	 * A recurring donation is named by how often it renews.
	 */
	public function test_frequency_label() {
		$user_id  = $this->sign_in_reader();
		$donation = $this->make_subscription( $user_id, self::DONATION_MONTHLY );
		$this->assertSame( 'Monthly donation', My_Account_Donations::get_frequency_label( $donation ) );
		$donation->data['billing_period'] = 'year';
		$this->assertSame( 'Annual donation', My_Account_Donations::get_frequency_label( $donation ) );
		$donation->data['billing_interval'] = 3;
		$this->assertSame( 'Recurring donation', My_Account_Donations::get_frequency_label( $donation ) );
	}
}
