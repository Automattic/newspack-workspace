<?php
/**
 * Tests for the My Account Donations page, and for keeping donations out of the
 * Subscriptions and Orders pages.
 *
 * @package Newspack\Tests
 */

use Newspack\Donations;
use Newspack\My_Account_Donations;
use Newspack\My_Account_Invoices;
use Newspack\My_Account_UI_V1;
use Newspack\Reader_Activation;
use Newspack\Reader_Activation\Integrations;
use Newspack\WooCommerce_My_Account;
use Newspack\WooCommerce_Products;

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Test file mixes a WooCommerce stub with the test class.

require_once __DIR__ . '/../../mocks/wc-mocks.php';
require_once __DIR__ . '/../../mocks/wc-my-account.php';
require_once __DIR__ . '/../../mocks/wc-account-menu-items.php';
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
	 * The Integrations state each test starts from, restored after it.
	 *
	 * @var array<string, mixed>
	 */
	private $integrations_state = [];

	/**
	 * Set up products.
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
		My_Account_Donations::reset_cache();
		foreach ( [ 'integrations', 'my_account_endpoints', 'my_account_sections' ] as $property ) {
			$this->integrations_state[ $property ] = $this->integrations_property( $property )->getValue();
		}
		add_filter( 'newspack_test_wc_account_url', [ $this, 'account_endpoint_url' ], 10, 2 );
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		foreach ( $this->integrations_state as $property => $value ) {
			$this->integrations_property( $property )->setValue( null, $value );
		}
		remove_filter( 'newspack_test_wc_account_url', [ $this, 'account_endpoint_url' ], 10 );
		remove_all_filters( 'newspack_test_wc_account_menu_items' );
		remove_all_filters( 'newspack_my_account_subscribe_tiers' );
		delete_option( My_Account_Donations::EVERY_READER_OPTION );
		global $wc_memberships_active_memberships;
		$wc_memberships_active_memberships = [];
		delete_option( 'newspack_memberships_show_on_subscription_tab' );
		My_Account_Donations::stop_excluding_donation_subscriptions();
		My_Account_Donations::reset_cache();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * A private property of Integrations, made accessible.
	 *
	 * @param string $name Property name.
	 * @return ReflectionProperty
	 */
	private function integrations_property( string $name ): ReflectionProperty {
		$property = ( new ReflectionClass( Integrations::class ) )->getProperty( $name );
		$property->setAccessible( true );
		return $property;
	}

	/**
	 * Give each endpoint its own URL in the account URL mock.
	 *
	 * @param string $url      Default URL.
	 * @param string $endpoint Endpoint.
	 * @return string
	 */
	public function account_endpoint_url( $url, $endpoint ) {
		return $url . '/' . $endpoint . '/';
	}

	/**
	 * Register an active integration whose My Account page hosts donations.
	 *
	 * @return string The page's endpoint slug.
	 */
	private function host_donations_on_integration(): string {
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
	 * Create an order dated on a given day, with a paid date unless it failed.
	 *
	 * @param int    $user_id    Customer.
	 * @param string $status     Order status.
	 * @param string $date       Creation date, which is also the paid date unless the order failed.
	 * @param int    $product_id Product.
	 * @param int    $total      Order total.
	 * @return WC_Order
	 */
	private function make_dated_order( int $user_id, string $status, string $date, int $product_id, int $total = 10 ): WC_Order {
		return new WC_Order(
			[
				'customer_id'  => $user_id,
				'status'       => $status,
				'total'        => $total,
				'date_created' => $date,
				'date_paid'    => 'failed' === $status ? '' : $date,
				'items'        => [ new WC_Order_Item_Product( [ 'product_id' => $product_id ] ) ],
			]
		);
	}

	/**
	 * Create a subscription with a parent order and a renewal order.
	 *
	 * @param int   $user_id    Customer.
	 * @param int   $product_id Product.
	 * @param array $times      Subscription times by type.
	 * @return WC_Subscription
	 */
	private function make_subscription( int $user_id, int $product_id, array $times = [] ): WC_Subscription {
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
				'times'            => $times,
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
	 * The menu a reader sees, from the Donations item and the v1 menu filter.
	 *
	 * @return string[] Menu item keys.
	 */
	private function menu_keys(): array {
		return array_keys( My_Account_UI_V1::my_account_menu_items( My_Account_Donations::add_menu_item( self::MENU ) ) );
	}

	/**
	 * The menu from the real filter chain: the Donations item (999), the base menu
	 * filter (1000) and the v1 menu filter (1001).
	 *
	 * @return string[] Menu item keys.
	 */
	private function filtered_menu_keys(): array {
		$callbacks = [
			999  => [ My_Account_Donations::class, 'add_menu_item' ],
			1000 => [ WooCommerce_My_Account::class, 'my_account_menu_items' ],
			1001 => [ My_Account_UI_V1::class, 'my_account_menu_items' ],
		];
		$added     = [];
		foreach ( $callbacks as $priority => $callback ) {
			if ( $priority !== has_filter( 'woocommerce_account_menu_items', $callback ) ) {
				add_filter( 'woocommerce_account_menu_items', $callback, $priority );
				$added[ $priority ] = $callback;
			}
		}
		$items = apply_filters( 'woocommerce_account_menu_items', self::MENU );
		foreach ( $added as $priority => $callback ) {
			remove_filter( 'woocommerce_account_menu_items', $callback, $priority );
		}
		return array_keys( $items );
	}

	/**
	 * Where redirect_hidden_endpoints() sends the reader from a My Account page.
	 *
	 * @param string $request    Request path.
	 * @param array  $query_vars Query vars.
	 * @return string|null Redirect target, or null when there is no redirect.
	 * @throws Exception When the redirect check fails for another reason.
	 */
	private function redirect_target( string $request, array $query_vars = [] ): ?string {
		global $wp;
		$donations_url = wc_get_account_endpoint_url( My_Account_Donations::ENDPOINT );
		$home_url      = function( $url, $path ) use ( $donations_url ) {
			return 'my-account/donations' === $path ? $donations_url : $url;
		};
		$allow_hosts   = function( $hosts ) {
			return array_merge( $hosts, [ 'example.com', 'example.test' ] );
		};
		$target        = null;
		$capture       = function( $location ) use ( &$target ) {
			$target = $location;
			throw new Exception( 'redirect_intercepted' );
		};
		$saved_request    = $wp->request;
		$saved_query_vars = $wp->query_vars;
		$wp->request      = $request;
		$wp->query_vars   = $query_vars;
		$GLOBALS['newspack_test_is_account_page'] = true;
		add_filter( 'home_url', $home_url, 10, 2 );
		add_filter( 'allowed_redirect_hosts', $allow_hosts );
		add_filter( 'wp_redirect', $capture, 1 );
		try {
			My_Account_Donations::redirect_hidden_endpoints();
		} catch ( Exception $e ) {
			if ( 'redirect_intercepted' !== $e->getMessage() ) {
				throw $e;
			}
		} finally {
			remove_filter( 'wp_redirect', $capture, 1 );
			remove_filter( 'allowed_redirect_hosts', $allow_hosts );
			remove_filter( 'home_url', $home_url, 10 );
			unset( $GLOBALS['newspack_test_is_account_page'] );
			$wp->request    = $saved_request;
			$wp->query_vars = $saved_query_vars;
		}
		return $target;
	}

	/**
	 * Give the reader a membership that no subscription granted, and show those
	 * memberships on the Subscriptions page.
	 *
	 * @param int $user_id Reader.
	 */
	private function show_membership_without_subscription( int $user_id ) {
		global $wc_memberships_active_memberships;
		$wc_memberships_active_memberships[ $user_id ] = [ 77 ];
		update_option( 'newspack_memberships_show_on_subscription_tab', true );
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
	 * Without Subscriptions, Donations takes its place: after Account settings and
	 * Newsletters, before the rest.
	 */
	public function test_donations_take_the_place_of_subscriptions() {
		$user_id = $this->sign_in_reader();
		$this->make_order( $user_id, self::DONATION_ONCE );
		$this->make_order( $user_id, self::TOTE );
		$menu = [
			'edit-account' => 'Account settings',
			'newsletters'  => 'Newsletters',
		] + self::MENU;

		$keys = array_keys( My_Account_UI_V1::my_account_menu_items( My_Account_Donations::add_menu_item( $menu ) ) );

		$this->assertSame( [ 'edit-account', 'newsletters', 'donations', 'orders', 'payment-methods' ], $keys );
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
	 * A reader with a subscription, donations and a plain order sees Donations, then
	 * Subscriptions, then Orders.
	 */
	public function test_reader_with_everything_sees_donations_before_subscriptions() {
		$user_id = $this->sign_in_reader();
		$this->make_subscription( $user_id, self::DIGITAL );
		$this->make_subscription( $user_id, self::DONATION_MONTHLY );
		$this->make_order( $user_id, self::DONATION_ONCE );
		$this->make_order( $user_id, self::TOTE );

		$this->assertSame( [ 'edit-account', 'donations', 'subscriptions', 'orders', 'payment-methods' ], $this->menu_keys() );
	}

	/**
	 * A recurring donor keeps Subscriptions while it lists a membership that no
	 * subscription granted.
	 *
	 * Runs in a separate process because the memberships mocks make WooCommerce
	 * Memberships look active to every later test.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_recurring_donor_with_membership_keeps_subscriptions() {
		require_once __DIR__ . '/../../mocks/wc-memberships-mocks.php';
		$user_id = $this->sign_in_reader();
		$this->make_subscription( $user_id, self::DONATION_MONTHLY );
		$this->show_membership_without_subscription( $user_id );

		$this->assertSame( [ 'edit-account', 'donations', 'subscriptions', 'payment-methods' ], $this->menu_keys() );
		$this->assertNull( $this->redirect_target( 'my-account/subscriptions', [ 'subscriptions' => '' ] ) );

		delete_option( 'newspack_memberships_show_on_subscription_tab' );
		$this->assertNotContains( 'subscriptions', $this->menu_keys() );
	}

	/**
	 * Offer plans to subscribe to on the Subscriptions page.
	 */
	private function offer_plans() {
		add_filter( 'newspack_my_account_subscribe_tiers', fn() => [ 'month_1' => [ wc_get_product( self::DIGITAL ) ] ] );
		My_Account_Donations::reset_cache();
	}

	/**
	 * A recurring donor isn't sent from Subscriptions to Donations. While the site has plans
	 * to subscribe to, the page shows for them as for any reader; without plans it has
	 * nothing for them, and sends them to My Account.
	 */
	public function test_subscriptions_page_offers_a_recurring_donor_the_plans() {
		$user_id = $this->sign_in_reader();
		$this->make_subscription( $user_id, self::DONATION_MONTHLY );
		$this->assertSame( wc_get_page_permalink( 'myaccount' ), $this->redirect_target( 'my-account/subscriptions', [ 'subscriptions' => '' ] ) );

		$this->offer_plans();
		$this->assertNull( $this->redirect_target( 'my-account/subscriptions', [ 'subscriptions' => '' ] ) );
		$this->assertSame( [ 'edit-account', 'donations', 'subscriptions', 'payment-methods' ], $this->menu_keys() );
	}

	/**
	 * Every signed-in reader sees Subscriptions while the site has plans to subscribe to,
	 * even with nothing of their own.
	 */
	public function test_reader_with_nothing_sees_subscriptions_when_there_are_plans() {
		$this->sign_in_reader();
		$this->assertNotContains( 'subscriptions', $this->menu_keys() );

		$this->offer_plans();
		$this->assertContains( 'subscriptions', $this->menu_keys() );
		$this->assertTrue( My_Account_Donations::current_user_has_subscriptions_page() );

		wp_set_current_user( 0 );
		$this->assertFalse( My_Account_Donations::current_user_has_subscriptions_page() );
	}

	/**
	 * With Show Donations to Every Reader on, a reader who hasn't donated sees the
	 * Donations page and isn't sent away from it. Off, only donors do.
	 */
	public function test_donations_page_for_every_reader() {
		$user_id = $this->sign_in_reader();
		$this->make_order( $user_id, self::TOTE );
		$this->assertNotContains( 'donations', $this->menu_keys() );
		$this->assertSame( wc_get_page_permalink( 'myaccount' ), $this->redirect_target( 'my-account/donations' ) );

		update_option( My_Account_Donations::EVERY_READER_OPTION, 1 );
		$this->assertTrue( My_Account_Donations::shows_to_every_reader() );
		$this->assertContains( 'donations', $this->menu_keys() );
		$this->assertNull( $this->redirect_target( 'my-account/donations' ) );
	}

	/**
	 * A reader who hasn't donated sees that on the Donations page, with a Donate button to
	 * the site's donation page, or to the checkout when it has none.
	 */
	public function test_empty_donations_page_offers_a_way_to_donate() {
		$this->sign_in_reader();
		update_option( My_Account_Donations::EVERY_READER_OPTION, 1 );
		$page_id = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
			]
		);
		update_option( Donations::DONATION_PAGE_ID_OPTION, $page_id );

		ob_start();
		My_Account_Donations::render_endpoint( '' );
		$page = ob_get_clean();

		$this->assertStringContainsString( 'You haven’t made a donation yet.', $page );
		$this->assertStringContainsString( 'href="' . esc_url( get_permalink( $page_id ) ) . '"', $page );
		$this->assertStringNotContainsString( 'newspack-my-account__donate', $page );
		$this->assertStringNotContainsString( 'reached the end', $page );

		wp_update_post(
			[
				'ID'          => $page_id,
				'post_status' => 'draft',
			]
		);
		$link = My_Account_Donations::get_donate_link();
		$this->assertTrue( null === $link || $link['checkout'], 'An unpublished donation page isn\'t linked.' );
		delete_option( Donations::DONATION_PAGE_ID_OPTION );
	}

	/**
	 * The setting saves through the billing settings.
	 */
	public function test_every_reader_setting_round_trips() {
		$this->assertFalse( My_Account_Invoices::get_settings()['donations_for_everyone'] );
		$this->assertTrue( My_Account_Invoices::update_settings( [ 'donations_for_everyone' => true ] )['donations_for_everyone'] );
		$this->assertSame( 1, (int) get_option( My_Account_Donations::EVERY_READER_OPTION ) );
		$this->assertFalse( My_Account_Invoices::update_settings( [ 'donations_for_everyone' => false ] )['donations_for_everyone'] );
	}

	/**
	 * The Donations page sends a reader who has made no donation to My Account, and
	 * keeps a donor.
	 */
	public function test_donations_page_redirects_reader_without_donations() {
		$user_id = $this->sign_in_reader();
		$this->make_order( $user_id, self::TOTE );

		$this->assertSame( wc_get_page_permalink( 'myaccount' ), $this->redirect_target( 'my-account/donations' ) );

		My_Account_Donations::reset_cache();
		$this->make_order( $user_id, self::DONATION_ONCE );
		$this->assertNull( $this->redirect_target( 'my-account/donations' ) );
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
	 * The v1 menu filter places Donations but never adds it on its own.
	 */
	public function test_v1_menu_does_not_add_donations_item() {
		$user_id = $this->sign_in_reader();
		$this->make_order( $user_id, self::DONATION_ONCE );

		$this->assertNotContains( 'donations', array_keys( My_Account_UI_V1::my_account_menu_items( self::MENU ) ) );
	}

	/**
	 * Through the real filter chain, a verified donor sees Donations, while an
	 * unverified reader and a site that disables the page do not.
	 */
	public function test_donations_item_follows_base_menu_gates() {
		$user_id = $this->sign_in_reader();
		$this->make_subscription( $user_id, self::DONATION_MONTHLY );
		$this->assertContains( 'donations', $this->filtered_menu_keys() );

		$disable = function( $pages ) {
			return array_merge( $pages, [ My_Account_Donations::ENDPOINT ] );
		};
		add_filter( 'newspack_my_account_disabled_pages', $disable );
		$disabled_keys = $this->filtered_menu_keys();
		remove_filter( 'newspack_my_account_disabled_pages', $disable );
		$this->assertNotContains( 'donations', $disabled_keys );

		update_user_meta( $user_id, Reader_Activation::READER, true );
		update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, false );
		$this->assertFalse( WooCommerce_My_Account::is_user_verified() );
		$this->assertSame( [ 'edit-account' ], $this->filtered_menu_keys() );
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
	 * The Orders page leaves out donations and subscription payments, and only the
	 * reader's own.
	 */
	public function test_orders_page_excludes_donations_and_subscription_payments() {
		$user_id         = $this->sign_in_reader();
		$digital         = $this->make_subscription( $user_id, self::DIGITAL );
		$donation        = $this->make_subscription( $user_id, self::DONATION_MONTHLY );
		$one_off         = $this->make_order( $user_id, self::DONATION_ONCE );
		$tote            = $this->make_order( $user_id, self::TOTE );
		$other_id        = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$other_recurring = $this->make_subscription( $other_id, self::DONATION_MONTHLY );
		$other_one_off   = $this->make_order( $other_id, self::DONATION_ONCE );
		$other_order_ids = array_merge( $other_recurring->get_related_orders( 'ids', 'any' ), [ $other_one_off->get_id() ] );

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
		$this->assertSame( [], array_intersect( $other_order_ids, $args['exclude'] ) );
		$this->assertSame( [ $tote->get_id() ], wc_get_orders( array_merge( $args, [ 'return' => 'ids' ] ) )->orders );

		$subscriptions = My_Account_Donations::get_user_subscriptions( $user_id );
		$this->assertSame( [ $donation->get_id() ], array_keys( $subscriptions['donations'] ) );
		$this->assertArrayNotHasKey( $other_recurring->get_id(), $subscriptions['subscriptions'] );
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
	 * The reader's orders come from one query that returns the orders themselves, so
	 * WooCommerce primes their caches in a batch, and the split is kept for the request.
	 */
	public function test_orders_query_returns_order_objects() {
		global $wc_mocks_get_orders_calls, $wc_mocks_get_orders_last_args;
		$user_id  = $this->sign_in_reader();
		$donation = $this->make_subscription( $user_id, self::DONATION_MONTHLY );
		$one_off  = $this->make_order( $user_id, self::DONATION_ONCE );
		$tote     = $this->make_order( $user_id, self::TOTE );

		$calls_before = (int) $wc_mocks_get_orders_calls;
		$orders       = My_Account_Donations::get_user_orders( $user_id );
		My_Account_Donations::get_user_orders( $user_id );

		$this->assertSame( 1, (int) $wc_mocks_get_orders_calls - $calls_before );
		$this->assertSame( 'objects', $wc_mocks_get_orders_last_args['return'] ?? 'objects' );
		$this->assertEqualsCanonicalizing( $donation->get_related_orders( 'ids', 'any' ), $wc_mocks_get_orders_last_args['exclude'] );
		$this->assertNotContains( 'wc-checkout-draft', $wc_mocks_get_orders_last_args['status'] );
		$this->assertSame( [ $one_off ], $orders['donations'] );
		$this->assertSame( [ $tote ], $orders['orders'] );
	}

	/**
	 * An order with a donation and another product stays on the Orders page.
	 */
	public function test_mixed_order_stays_on_orders() {
		$user_id = $this->sign_in_reader();
		$mixed   = new WC_Order(
			[
				'customer_id' => $user_id,
				'status'      => 'completed',
				'total'       => 30,
				'items'       => [
					new WC_Order_Item_Product( [ 'product_id' => self::DONATION_ONCE ] ),
					new WC_Order_Item_Product( [ 'product_id' => self::TOTE ] ),
				],
			]
		);

		$orders = My_Account_Donations::get_user_orders( $user_id );
		$this->assertSame( [], $orders['donations'] );
		$this->assertSame( [ $mixed->get_id() ], array_map( fn( $order ) => $order->get_id(), $orders['orders'] ) );
		$this->assertNotContains( $mixed->get_id(), $orders['excluded_ids'] );
		$this->assertSame( 'orders', My_Account_Donations::get_section( $mixed ) );
		$this->assertNotContains( 'donations', $this->menu_keys() );
	}

	/**
	 * A checkout draft is neither a donation nor an order to list.
	 */
	public function test_checkout_drafts_are_left_out() {
		$user_id = $this->sign_in_reader();
		$this->make_order( $user_id, self::DONATION_ONCE )->data['status'] = 'checkout-draft';
		$this->make_order( $user_id, self::TOTE )->data['status']          = 'checkout-draft';

		$this->assertFalse( My_Account_Donations::user_has_donations( $user_id ) );
		$this->assertFalse( My_Account_Donations::user_has_listed_orders( $user_id ) );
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
	 * Without an integration that declares the donations section, donations live on
	 * the Donations endpoint.
	 */
	public function test_donations_endpoint_hosts_donations_by_default() {
		$this->assertSame( 'donations', My_Account_Donations::get_host_endpoint() );
		$this->assertFalse( My_Account_Donations::is_hosted_by_integration() );
		$this->assertNull( Integrations::get_my_account_section_endpoint( 'donations' ) );
	}

	/**
	 * The first active integration whose menu item declares the donations section
	 * hosts it.
	 */
	public function test_integration_declaring_donations_section_hosts_donations() {
		$host  = $this->host_donations_on_integration();
		$other = new Sample_Integration( 'second-host', 'Second host' );

		$other->my_account_menu_item = [
			'slug'    => 'other-donations',
			'label'   => 'Other donations',
			'section' => 'donations',
		];
		Integrations::register( $other );
		Integrations::enable( 'second-host' );
		Integrations::register_my_account_endpoints();

		$this->assertSame( $host, Integrations::get_my_account_section_endpoint( 'donations' ) );
		$this->assertSame( $host, My_Account_Donations::get_host_endpoint() );
		$this->assertTrue( My_Account_Donations::is_hosted_by_integration() );
	}

	/**
	 * When an integration hosts donations, a donor sees its page in place of the
	 * Donations tab, before Subscriptions, wherever the integration placed it.
	 */
	public function test_hosted_donations_add_no_donations_tab() {
		$host    = $this->host_donations_on_integration();
		$user_id = $this->sign_in_reader();
		$this->make_subscription( $user_id, self::DIGITAL );
		$this->make_subscription( $user_id, self::DONATION_MONTHLY );
		$menu = array_merge( [ $host => 'Donations' ], self::MENU );

		$keys = array_keys( My_Account_UI_V1::my_account_menu_items( My_Account_Donations::add_menu_item( $menu ) ) );

		$this->assertNotContains( 'donations', $keys );
		$this->assertSame( [ 'edit-account', $host, 'subscriptions', 'payment-methods' ], $keys );
	}

	/**
	 * The reader's WooCommerce donations follow the hosting page's own content, and
	 * only for a reader who has made one.
	 */
	public function test_hosted_donations_render_after_host_content() {
		$host    = $this->host_donations_on_integration();
		$user_id = $this->sign_in_reader();
		$hook    = 'woocommerce_account_' . $host . '_endpoint';
		$host_content = function() {
			echo '<p>Partner donations</p>';
		};
		add_action( $hook, $host_content );
		My_Account_Donations::register_host_endpoint_hooks();

		ob_start();
		do_action( $hook, '' );
		$without_donations = ob_get_clean();

		$this->make_order( $user_id, self::DONATION_ONCE );
		My_Account_Donations::reset_cache();
		ob_start();
		do_action( $hook, '' );
		$with_donations = ob_get_clean();

		remove_action( $hook, $host_content );
		remove_action( $hook, [ My_Account_Donations::class, 'render_host_endpoint' ], 20 );

		$this->assertSame( '<p>Partner donations</p>', $without_donations );
		$this->assertStringStartsWith( '<p>Partner donations</p>', $with_donations );
		$this->assertStringContainsString( '<h3 class="newspack-ui__font--m">Previous donations</h3>', $with_donations );
	}

	/**
	 * Section headings sit one level below the page title: h2 on the Donations page,
	 * h3 on a host page, whose own title is an h2. Card titles sit one level below those.
	 */
	public function test_section_heading_levels() {
		$user_id = $this->sign_in_reader();
		$this->make_order( $user_id, self::DONATION_ONCE );
		$this->make_subscription( $user_id, self::DONATION_MONTHLY );

		ob_start();
		My_Account_Donations::render_endpoint( '' );
		$own_page = ob_get_clean();
		ob_start();
		My_Account_Donations::render_host_endpoint( '' );
		$host_page = ob_get_clean();

		$this->assertStringContainsString( '<h2>Previous donations</h2>', $own_page );
		$this->assertStringNotContainsString( '<h3 class="newspack-ui__font--m">', $own_page );
		$this->assertMatchesRegularExpression( '#<h3 [^>]*newspack-my-account__subscription-card__title#', $own_page );
		$this->assertMatchesRegularExpression( '#<h4 [^>]*newspack-my-account__subscription-card__title#', $host_page );
		$this->assertStringContainsString( '<h3 class="newspack-ui__font--m">Previous donations</h3>', $host_page );
		$this->assertStringNotContainsString( '<h2', $host_page );
		$this->assertStringContainsString( 'newspack-my-account__donations--hosted', $host_page );
		$this->assertStringNotContainsString( 'newspack-my-account__donations--hosted', $own_page );
	}

	/**
	 * The Frequency column reads "One-time" for an order and the billing period for a subscription.
	 */
	public function test_frequency_column_reads_one_time_for_orders_and_the_period_for_recurring_donations() {
		$user_id = $this->sign_in_reader();

		$this->assertSame( 'One-time', My_Account_Donations::get_frequency_column_label( $this->make_order( $user_id, self::DONATION_ONCE ) ) );
		$this->assertSame( 'Monthly', My_Account_Donations::get_frequency_column_label( $this->make_subscription( $user_id, self::DONATION_MONTHLY ) ) );
		$yearly = $this->make_subscription( $user_id, self::DONATION_MONTHLY );
		$yearly->set_billing_period( 'year' );
		$this->assertSame( 'Yearly', My_Account_Donations::get_frequency_column_label( $yearly ) );
	}

	/**
	 * An ended recurring donation that was paid is listed under Previous donations, dated by its last paid order even when a later renewal failed, not as a card.
	 */
	public function test_ended_recurring_donation_is_listed_as_previous() {
		$user_id      = $this->sign_in_reader();
		$parent  = $this->make_dated_order( $user_id, 'completed', '2026-01-05 10:00:00', self::DONATION_MONTHLY );
		$renewal = $this->make_dated_order( $user_id, 'completed', '2026-03-05 10:00:00', self::DONATION_MONTHLY );
		$failed  = $this->make_dated_order( $user_id, 'failed', '2026-04-05 10:00:00', self::DONATION_MONTHLY );
		wcs_create_subscription(
			[
				'id'               => $this->next_subscription_id++,
				'customer_id'      => $user_id,
				'status'           => 'cancelled',
				'parent_id'        => $parent->get_id(),
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'items'            => [ new WC_Order_Item_Product( [ 'product_id' => self::DONATION_MONTHLY ] ) ],
				'related_orders'   => [
					'parent'  => [ $parent ],
					'renewal' => [ $renewal, $failed ],
				],
			]
		);
		My_Account_Donations::reset_cache();

		ob_start();
		My_Account_Donations::render_endpoint( '' );
		$output = ob_get_clean();

		$this->assertStringContainsString( '<h2>Previous donations</h2>', $output );
		$this->assertStringContainsString( 'Monthly', $output );
		$this->assertStringContainsString( 'March 5, 2026', $output );
		$this->assertStringNotContainsString( 'newspack-my-account__subscription-card', $output );
		$this->assertStringNotContainsString( 'Recurring donations', $output );
	}

	/**
	 * Previous donations are a full history: one-time orders in any status except checkout drafts, and every ended recurring donation, paid or not.
	 */
	public function test_previous_donations_list_every_status() {
		$user_id  = $this->sign_in_reader();
		$expected = [];
		foreach ( [ 'completed', 'refunded', 'failed', 'pending', 'cancelled', 'on-hold' ] as $status ) {
			$order      = new WC_Order(
				[
					'customer_id' => $user_id,
					'status'      => $status,
					'total'       => 10,
					'items'       => [ new WC_Order_Item_Product( [ 'product_id' => self::DONATION_ONCE ] ) ],
				]
			);
			$expected[] = $order->get_id();
		}
		$unpaid_parent = new WC_Order(
			[
				'customer_id' => $user_id,
				'status'      => 'failed',
				'total'       => 10,
				'items'       => [ new WC_Order_Item_Product( [ 'product_id' => self::DONATION_MONTHLY ] ) ],
			]
		);
		$never_paid    = wcs_create_subscription(
			[
				'id'               => $this->next_subscription_id++,
				'customer_id'      => $user_id,
				'status'           => 'cancelled',
				'parent_id'        => $unpaid_parent->get_id(),
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'items'            => [ new WC_Order_Item_Product( [ 'product_id' => self::DONATION_MONTHLY ] ) ],
				'related_orders'   => [ 'parent' => [ $unpaid_parent ] ],
			]
		);
		$expected[]    = $never_paid->get_id();
		$ended_paid    = $this->make_subscription( $user_id, self::DONATION_MONTHLY, [ 'date_created' => strtotime( '2026-01-02 10:00:00 UTC' ) ] );
		$ended_paid->set_status( 'cancelled' );
		$expected[] = $ended_paid->get_id();
		My_Account_Donations::reset_cache();

		$listed = My_Account_Donations::get_listed_donations( $user_id );

		$ids = array_map(
			function ( $donation ) {
				return $donation->get_id();
			},
			$listed['previous']
		);
		sort( $ids );
		sort( $expected );
		$this->assertSame( $expected, $ids );
		$this->assertSame( [], $listed['recurring'] );
	}

	/**
	 * A pending recurring donation is a live card even when its first payment never happened, and one that has ended is dated by its start when it never took a payment.
	 */
	public function test_pending_recurring_donation_is_live_and_unpaid_ended_one_is_dated_by_its_start() {
		$user_id = $this->sign_in_reader();
		$abandoned = new WC_Order(
			[
				'customer_id' => $user_id,
				'status'      => 'pending',
				'total'       => 10,
				'items'       => [ new WC_Order_Item_Product( [ 'product_id' => self::DONATION_MONTHLY ] ) ],
			]
		);
		$pending   = wcs_create_subscription(
			[
				'id'               => $this->next_subscription_id++,
				'customer_id'      => $user_id,
				'status'           => 'pending',
				'parent_id'        => $abandoned->get_id(),
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'items'            => [ new WC_Order_Item_Product( [ 'product_id' => self::DONATION_MONTHLY ] ) ],
				'related_orders'   => [ 'parent' => [ $abandoned ] ],
			]
		);
		$unpaid = new WC_Order(
			[
				'customer_id' => $user_id,
				'status'      => 'failed',
				'total'       => 10,
				'items'       => [ new WC_Order_Item_Product( [ 'product_id' => self::DONATION_MONTHLY ] ) ],
			]
		);
		$ended  = wcs_create_subscription(
			[
				'id'               => $this->next_subscription_id++,
				'customer_id'      => $user_id,
				'status'           => 'cancelled',
				'parent_id'        => $unpaid->get_id(),
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'times'            => [
					'start'        => strtotime( '2026-02-03 10:00:00 UTC' ),
					'date_created' => strtotime( '2026-02-20 10:00:00 UTC' ),
				],
				'items'            => [ new WC_Order_Item_Product( [ 'product_id' => self::DONATION_MONTHLY ] ) ],
				'related_orders'   => [ 'parent' => [ $unpaid ] ],
			]
		);
		My_Account_Donations::reset_cache();
		$listed = My_Account_Donations::get_listed_donations( $user_id );

		$this->assertSame( [ $pending ], $listed['recurring'] );
		$this->assertSame( [ $ended ], $listed['previous'] );
		$this->assertSame( strtotime( '2026-02-03 10:00:00 UTC' ), My_Account_Donations::get_history_timestamp( $ended ) );

		$no_start = wcs_create_subscription(
			[
				'id'               => $this->next_subscription_id++,
				'customer_id'      => $user_id,
				'status'           => 'expired',
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'times'            => [ 'date_created' => strtotime( '2026-03-04 10:00:00 UTC' ) ],
				'items'            => [ new WC_Order_Item_Product( [ 'product_id' => self::DONATION_MONTHLY ] ) ],
			]
		);
		$this->assertSame( strtotime( '2026-03-04 10:00:00 UTC' ), My_Account_Donations::get_history_timestamp( $no_start ) );
	}

	/**
	 * Previous donations run newest first across one-time orders and ended subscriptions, and a subscription sits at its last paid order even when a later renewal failed.
	 */
	public function test_previous_donations_are_ordered_newest_first() {
		$user_id    = $this->sign_in_reader();
		$newest  = $this->make_dated_order( $user_id, 'completed', '2026-03-01 10:00:00', self::DONATION_ONCE );
		$oldest  = $this->make_dated_order( $user_id, 'failed', '2026-01-01 10:00:00', self::DONATION_ONCE );
		$parent  = $this->make_dated_order( $user_id, 'completed', '2025-12-01 10:00:00', self::DONATION_MONTHLY );
		$renewal = $this->make_dated_order( $user_id, 'completed', '2026-02-01 10:00:00', self::DONATION_MONTHLY );
		$failed  = $this->make_dated_order( $user_id, 'failed', '2026-04-01 10:00:00', self::DONATION_MONTHLY );
		$subscription = wcs_create_subscription(
			[
				'id'               => $this->next_subscription_id++,
				'customer_id'      => $user_id,
				'status'           => 'cancelled',
				'parent_id'        => $parent->get_id(),
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'items'            => [ new WC_Order_Item_Product( [ 'product_id' => self::DONATION_MONTHLY ] ) ],
				'related_orders'   => [
					'parent'  => [ $parent ],
					'renewal' => [ $renewal, $failed ],
				],
			]
		);
		My_Account_Donations::reset_cache();

		$ids = array_map(
			function ( $donation ) {
				return $donation->get_id();
			},
			My_Account_Donations::get_listed_donations( $user_id )['previous']
		);

		$this->assertSame( [ $newest->get_id(), $subscription->get_id(), $oldest->get_id() ], $ids );
	}

	/**
	 * The Subscriptions page sends a reader it has nothing for to My Account, as its menu
	 * item is hidden: a one-time donor goes there rather than to Donations, since they have
	 * no subscription page to be sent away from.
	 */
	public function test_subscriptions_page_redirects_reader_without_subscriptions_to_my_account() {
		$this->sign_in_reader();
		$this->assertSame( wc_get_page_permalink( 'myaccount' ), $this->redirect_target( 'my-account/subscriptions', [ 'subscriptions' => '' ] ) );
		$this->assertSame( wc_get_page_permalink( 'myaccount' ), $this->redirect_target( 'my-account/subscriptions/2', [ 'subscriptions' => '2' ] ) );

		$user_id = $this->sign_in_reader();
		$this->make_order( $user_id, self::DONATION_ONCE );
		$this->assertSame( wc_get_page_permalink( 'myaccount' ), $this->redirect_target( 'my-account/subscriptions', [ 'subscriptions' => '' ] ) );
	}

	/**
	 * Dates show the site's calendar day: a payment just before midnight UTC lands on the next day in Auckland.
	 */
	public function test_dates_use_the_site_timezone() {
		update_option( 'timezone_string', 'Pacific/Auckland' );
		update_option( 'date_format', 'F j, Y' );

		$this->assertSame( 'December 21, 2026', My_Account_Donations::format_timestamp( strtotime( '2026-12-20 23:30:00 UTC' ) ) );
	}

	/**
	 * Previous donations paginate over every listed donation, and checkout drafts are not listed.
	 */
	public function test_previous_donations_paginate_over_listed_donations() {
		$user_id = $this->sign_in_reader();
		$per_page = get_option( 'posts_per_page' );
		update_option( 'posts_per_page', 1 );
		$this->make_order( $user_id, self::DONATION_ONCE );
		$this->make_order( $user_id, self::DONATION_ONCE );
		new WC_Order(
			[
				'customer_id' => $user_id,
				'status'      => 'checkout-draft',
				'total'       => 10,
				'items'       => [ new WC_Order_Item_Product( [ 'product_id' => self::DONATION_ONCE ] ) ],
			]
		);
		new WC_Order(
			[
				'customer_id' => $user_id,
				'status'      => 'failed',
				'total'       => 10,
				'items'       => [ new WC_Order_Item_Product( [ 'product_id' => self::DONATION_ONCE ] ) ],
			]
		);
		My_Account_Donations::reset_cache();

		ob_start();
		My_Account_Donations::render_endpoint( '2' );
		$second_page = ob_get_clean();
		ob_start();
		My_Account_Donations::render_endpoint( '4' );
		$fourth_page = ob_get_clean();
		update_option( 'posts_per_page', $per_page );

		$this->assertStringContainsString( '<h2>Previous donations</h2>', $second_page );
		$this->assertStringContainsString( 'woocommerce-Button--next', $second_page );
		$this->assertStringContainsString( 'You&#039;ve reached the end of your donations', $fourth_page );
	}

	/**
	 * A host can hold back the appended donations: nothing renders and the host is told so.
	 */
	public function test_host_can_hold_back_appended_donations() {
		$user_id = $this->sign_in_reader();
		$this->make_order( $user_id, self::DONATION_ONCE );
		$host = $this->host_donations_on_integration();
		My_Account_Donations::register_host_endpoint_hooks();
		$hold_back = '__return_false';
		add_filter( 'newspack_my_account_append_donations', $hold_back );

		ob_start();
		My_Account_Donations::render_host_endpoint( '' );
		$html = ob_get_clean();
		$held = My_Account_Donations::appends_donations_to( $host, $user_id );

		remove_filter( 'newspack_my_account_append_donations', $hold_back );
		ob_start();
		My_Account_Donations::render_host_endpoint( '' );
		$listed = ob_get_clean();
		$lists  = My_Account_Donations::appends_donations_to( $host, $user_id );
		remove_action( 'woocommerce_account_' . $host . '_endpoint', [ My_Account_Donations::class, 'render_host_endpoint' ], 20 );

		$this->assertSame( '', $html );
		$this->assertFalse( $held );
		$this->assertStringContainsString( 'Previous donations', $listed );
		$this->assertTrue( $lists );
	}

	/**
	 * The filter that holds donations back receives the default, the hosting
	 * endpoint and the reader.
	 */
	public function test_hold_back_filter_receives_the_endpoint_and_the_reader() {
		$user_id = $this->sign_in_reader();
		$this->make_order( $user_id, self::DONATION_ONCE );
		$host  = $this->host_donations_on_integration();
		$calls = [];
		$spy   = function( $append, $endpoint, $reader_id ) use ( &$calls ) {
			$calls[] = [ $append, $endpoint, $reader_id ];
			return $append;
		};
		add_filter( 'newspack_my_account_append_donations', $spy, 10, 3 );
		My_Account_Donations::register_host_endpoint_hooks();

		My_Account_Donations::appends_donations_to( $host, $user_id );
		ob_start();
		My_Account_Donations::render_host_endpoint( '' );
		ob_end_clean();

		remove_filter( 'newspack_my_account_append_donations', $spy, 10 );
		remove_action( 'woocommerce_account_' . $host . '_endpoint', [ My_Account_Donations::class, 'render_host_endpoint' ], 20 );
		$this->assertNotEmpty( $calls );
		foreach ( $calls as $call ) {
			$this->assertSame( [ true, $host, $user_id ], $call );
		}
	}

	/**
	 * A host learns whether its page lists the reader's WooCommerce donations: only on
	 * the hosting page, while they are appended there, for a reader who has made one.
	 */
	public function test_host_learns_whether_donations_are_appended() {
		$user_id = $this->sign_in_reader();
		$this->make_order( $user_id, self::DONATION_ONCE );
		$this->assertFalse( My_Account_Donations::appends_donations_to( 'donations', $user_id ) );

		$host = $this->host_donations_on_integration();
		$this->assertFalse( My_Account_Donations::appends_donations_to( $host, $user_id ), 'Not appended until the hook is registered.' );

		My_Account_Donations::register_host_endpoint_hooks();
		$other_reader = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$this->assertTrue( My_Account_Donations::appends_donations_to( $host, $user_id ) );
		$this->assertFalse( My_Account_Donations::appends_donations_to( 'another-page', $user_id ) );
		$this->assertFalse( My_Account_Donations::appends_donations_to( $host, $other_reader ) );

		remove_action( 'woocommerce_account_' . $host . '_endpoint', [ My_Account_Donations::class, 'render_host_endpoint' ], 20 );
	}

	/**
	 * Without an integration that hosts donations, no account page appends them.
	 */
	public function test_unhosted_donations_render_nowhere_else() {
		global $wp_filter;
		My_Account_Donations::register_host_endpoint_hooks();

		$hooks_with_host_render = array_filter(
			array_keys( $wp_filter ),
			function( $hook ) {
				return 1 === preg_match( '/^woocommerce_account_.+_endpoint$/', $hook )
					&& false !== has_action( $hook, [ My_Account_Donations::class, 'render_host_endpoint' ] );
			}
		);

		$this->assertSame( [], array_values( $hooks_with_host_render ) );
	}

	/**
	 * When an integration hosts donations, donations belong to its page: the menu
	 * highlights it and back links lead to it.
	 */
	public function test_hosted_donations_section_and_back_link() {
		$host     = $this->host_donations_on_integration();
		$user_id  = $this->sign_in_reader();
		$donation = $this->make_subscription( $user_id, self::DONATION_MONTHLY );
		$one_off  = $this->make_order( $user_id, self::DONATION_ONCE );
		$digital  = $this->make_subscription( $user_id, self::DIGITAL );
		add_filter(
			'newspack_test_wc_account_menu_items',
			function( $items ) use ( $host ) {
				return $items + [ $host => 'Donations' ];
			}
		);

		$this->assertSame( $host, My_Account_Donations::get_section( $donation ) );
		$this->assertSame( $host, My_Account_Donations::get_section( $one_off ) );
		$this->assertSame( 'subscriptions', My_Account_Donations::get_section( $digital ) );
		$this->assertSame(
			[
				'url'   => wc_get_account_endpoint_url( $host ),
				'label' => 'Back to donations',
			],
			My_Account_UI_V1::get_back_link( $donation )
		);
	}

	/**
	 * When an integration hosts donations, the Donations page sends the reader to its
	 * page. A recurring donor's Subscriptions page, with nothing for them, goes to My Account.
	 */
	public function test_hosted_donations_redirects() {
		$host    = $this->host_donations_on_integration();
		$user_id = $this->sign_in_reader();

		$this->assertSame( wc_get_account_endpoint_url( $host ), $this->redirect_target( 'my-account/donations', [ 'donations' => '' ] ) );
		$this->assertSame( wc_get_account_endpoint_url( $host ), $this->redirect_target( 'my-account/donations/2', [ 'donations' => '2' ] ) );
		$this->assertNull( $this->redirect_target( 'my-account/' . $host, [ $host => '' ] ) );

		$this->make_subscription( $user_id, self::DONATION_MONTHLY );
		$this->assertSame( wc_get_page_permalink( 'myaccount' ), $this->redirect_target( 'my-account/subscriptions', [ 'subscriptions' => '' ] ) );
	}

	/**
	 * When an integration hosts donations, the delete-account modal points a recurring
	 * donor at its page.
	 */
	public function test_hosted_donations_delete_account_modal() {
		$host    = $this->host_donations_on_integration();
		$user_id = $this->sign_in_reader();
		update_user_meta( $user_id, Reader_Activation::READER, true );
		$this->make_subscription( $user_id, self::DONATION_MONTHLY );
		add_filter(
			'newspack_test_wc_account_menu_items',
			function( $items ) use ( $host ) {
				return $items + [ $host => 'Donations' ];
			}
		);

		ob_start();
		My_Account_UI_V1::delete_account_modal();
		$modal = ob_get_clean();

		$this->assertStringContainsString( 'Manage donations', $modal );
		$this->assertStringContainsString( 'href="' . esc_url( \Newspack\My_Account::get_endpoint_url( $host ) ) . '"', $modal );
		$this->assertStringNotContainsString( 'Manage subscriptions', $modal );
	}

	/**
	 * A recurring donation is named by how often it renews.
	 */
	public function test_frequency_label() {
		$user_id  = $this->sign_in_reader();
		$donation = $this->make_subscription( $user_id, self::DONATION_MONTHLY );
		$this->assertSame( 'Monthly donation', My_Account_Donations::get_frequency_label( $donation ) );
		$donation->data['billing_period'] = 'year';
		$this->assertSame( 'Yearly donation', My_Account_Donations::get_frequency_label( $donation ) );
		$donation->data['billing_interval'] = 3;
		$this->assertSame( 'Recurring donation', My_Account_Donations::get_frequency_label( $donation ) );
	}

	/**
	 * Subscription dates inside a week of now, past or future, show as absolute dates in the site's format, never as "In 3 days" or "2 days ago".
	 *
	 * @dataProvider near_date_provider
	 *
	 * @param string $date_type   Date type.
	 * @param int    $offset      Seconds from now.
	 * @param string $date_format Site date format.
	 */
	public function test_dates_inside_a_week_are_absolute( string $date_type, int $offset, string $date_format ) {
		update_option( 'date_format', $date_format );
		$user_id   = $this->sign_in_reader();
		$timestamp = time() + $offset;
		$sub       = $this->make_subscription( $user_id, self::DONATION_MONTHLY, [ $date_type => $timestamp ] );

		$this->assertMatchesRegularExpression( '/^(In |\d+ \w+ ago)/', $sub->get_date_to_display( $date_type ) );
		$this->assertSame( wp_date( $date_format, $timestamp ), My_Account_Donations::format_subscription_date( $sub, $date_type ) );
	}

	/**
	 * Cases for test_dates_inside_a_week_are_absolute.
	 *
	 * @return array[]
	 */
	public function near_date_provider(): array {
		return [
			'next payment, default format' => [ 'next_payment', 3 * DAY_IN_SECONDS, 'F j, Y' ],
			'next payment, custom format'  => [ 'next_payment', 3 * DAY_IN_SECONDS, 'd/m/Y' ],
			'latest payment'               => [ 'last_order_date_created', -2 * DAY_IN_SECONDS, 'F j, Y' ],
		];
	}

	/**
	 * A date is shown in the site's timezone, so a late-evening UTC payment lands on the next day east of UTC.
	 */
	public function test_subscription_date_is_shown_in_the_site_timezone() {
		update_option( 'date_format', 'Y-m-d' );
		update_option( 'timezone_string', 'Pacific/Auckland' );
		$user_id = $this->sign_in_reader();
		$sub     = $this->make_subscription( $user_id, self::DONATION_MONTHLY, [ 'next_payment' => strtotime( '2040-12-05 23:00:00 UTC' ) ] );

		$this->assertSame( '2040-12-06', My_Account_Donations::format_subscription_date( $sub, 'next_payment' ) );
	}

	/**
	 * The Donations tab dates the next donation in the site's format.
	 */
	public function test_donations_tab_next_donation_follows_the_date_format() {
		update_option( 'date_format', 'd/m/Y' );
		$user_id = $this->sign_in_reader();
		$next    = time() + 3 * DAY_IN_SECONDS;
		$this->make_subscription( $user_id, self::DONATION_MONTHLY, [ 'next_payment' => $next ] );

		ob_start();
		My_Account_Donations::render_endpoint( '' );
		$this->assertStringContainsString( 'Next donation: ' . wp_date( 'd/m/Y', $next ), ob_get_clean() );
	}

	/**
	 * The helper returns what WooCommerce Subscriptions returns when a date is missing.
	 */
	public function test_missing_subscription_date_falls_back_to_wcs_text() {
		$user_id = $this->sign_in_reader();
		$sub     = $this->make_subscription( $user_id, self::DONATION_MONTHLY );

		foreach ( [ 'end', 'next_payment', 'trial_end' ] as $date_type ) {
			$this->assertSame( $sub->get_date_to_display( $date_type ), My_Account_Donations::format_subscription_date( $sub, $date_type ) );
		}
	}

	/**
	 * The next payment of a subscription that is not active falls back to WooCommerce Subscriptions' text, even with a date set.
	 */
	public function test_next_payment_of_an_on_hold_subscription_falls_back_to_wcs_text() {
		$user_id = $this->sign_in_reader();
		$sub     = $this->make_subscription( $user_id, self::DONATION_MONTHLY, [ 'next_payment' => time() + 20 * DAY_IN_SECONDS ] );
		$sub->update_status( 'on-hold' );

		$this->assertSame( '-', $sub->get_date_to_display( 'next_payment' ) );
		$this->assertSame( '-', My_Account_Donations::format_subscription_date( $sub, 'next_payment' ) );
	}

	/**
	 * The filter WooCommerce Subscriptions applies to a displayed date applies to the absolute date too.
	 */
	public function test_subscription_date_filter_is_applied() {
		$user_id = $this->sign_in_reader();
		$sub     = $this->make_subscription( $user_id, self::DONATION_MONTHLY, [ 'next_payment' => time() + 20 * DAY_IN_SECONDS ] );
		$filter  = function ( $date, $date_type ) {
			return $date_type . ': ' . $date;
		};
		add_filter( 'woocommerce_subscription_date_to_display', $filter, 10, 2 );

		$this->assertStringStartsWith( 'next_payment: ', My_Account_Donations::format_subscription_date( $sub, 'next_payment' ) );

		remove_filter( 'woocommerce_subscription_date_to_display', $filter, 10 );
	}

	/**
	 * Note dates are given in UTC and shown in the site's date format, time format and timezone.
	 */
	public function test_note_date_uses_site_formats_and_timezone() {
		update_option( 'date_format', 'd/m/Y' );
		update_option( 'time_format', 'H:i' );
		update_option( 'timezone_string', 'America/New_York' );

		$this->assertSame( '05/12/2026 at 13:30', My_Account_Donations::format_note_date( '2026-12-05 18:30:00' ) );

		update_option( 'time_format', 'g:i a' );
		$this->assertSame( '05/12/2026 at 1:30 pm', My_Account_Donations::format_note_date( '2026-12-05 18:30:00' ) );
		$this->assertSame( '', My_Account_Donations::format_note_date( '' ) );
	}

	/**
	 * The cancel confirmation of an active donation names the next payment in the site's format.
	 */
	public function test_cancel_modal_names_the_next_payment_as_an_absolute_date() {
		update_option( 'date_format', 'd/m/Y' );
		$user_id = $this->sign_in_reader();
		update_user_meta( $user_id, Reader_Activation::READER, true );
		$next = time() + 3 * DAY_IN_SECONDS;
		$sub  = $this->make_subscription( $user_id, self::DONATION_MONTHLY, [ 'next_payment' => $next ] );

		ob_start();
		My_Account_UI_V1::cancel_subscription_modal( $sub );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'We won\'t take any more payments, including the one due on <strong>' . wp_date( 'd/m/Y', $next ) . '</strong>.', $html );
		$this->assertStringNotContainsString( 'continue until', $html );
		$this->assertStringNotContainsString( 'In 3 days', $html );
	}

	/**
	 * A donation subscription staged with paid orders, or with none.
	 *
	 * @param int   $user_id Customer.
	 * @param bool  $paid    Whether it has a paid order.
	 * @param array $extra   More subscription data.
	 * @return WC_Subscription
	 */
	private function make_dated_donation( int $user_id, bool $paid, array $extra = [] ): WC_Subscription {
		$parent = $this->make_dated_order( $user_id, $paid ? 'completed' : 'failed', '2026-11-05 10:00:00', self::DONATION_MONTHLY );
		return wcs_create_subscription(
			$extra + [
				'id'               => $this->next_subscription_id++,
				'customer_id'      => $user_id,
				'status'           => 'active',
				'parent_id'        => $parent->get_id(),
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'times'            => [ 'next_payment' => time() + 3 * DAY_IN_SECONDS ],
				'items'            => [ new WC_Order_Item_Product( [ 'product_id' => self::DONATION_MONTHLY ] ) ],
				'related_orders'   => [ 'parent' => [ $parent ] ],
			]
		);
	}

	/**
	 * A donation card does not show how the reader pays, whatever the method.
	 */
	public function test_donation_card_leaves_out_the_payment_method() {
		$user_id = $this->sign_in_reader();
		$this->make_dated_donation(
			$user_id,
			true,
			[
				'requires_manual_renewal' => false,
				'payment_method_title'    => 'Visa ending in 4242',
			]
		);

		ob_start();
		My_Account_Donations::render_endpoint( '' );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Next donation:', $html );
		$this->assertStringNotContainsString( 'Visa ending in 4242', $html );
	}

	/**
	 * The last donation named in the cancel confirmation skips refunded and zero-total orders.
	 */
	public function test_cancel_modal_last_donation_skips_refunded_and_free_orders() {
		update_option( 'date_format', 'd/m/Y' );
		$user_id = $this->sign_in_reader();
		update_user_meta( $user_id, Reader_Activation::READER, true );
		$parent   = $this->make_dated_order( $user_id, 'completed', '2026-09-05 10:00:00', self::DONATION_MONTHLY );
		$refunded = $this->make_dated_order( $user_id, 'refunded', '2026-10-05 10:00:00', self::DONATION_MONTHLY );
		$free     = $this->make_dated_order( $user_id, 'completed', '2026-11-05 10:00:00', self::DONATION_MONTHLY, 0 );
		$sub      = $this->make_dated_donation(
			$user_id,
			true,
			[
				'related_orders' => [
					'parent'  => [ $parent ],
					'renewal' => [ $refunded, $free ],
				],
			]
		);

		ob_start();
		My_Account_UI_V1::cancel_subscription_modal( $sub );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Your last donation was on 05/09/2026.', $html );
	}

	/**
	 * The cancel confirmation of a donation names the date of its last paid donation in the site's format, and
	 * leaves the sentence out when nothing was ever paid.
	 */
	public function test_cancel_modal_names_the_last_donation_only_when_paid() {
		update_option( 'date_format', 'd/m/Y' );
		$user_id = $this->sign_in_reader();
		update_user_meta( $user_id, Reader_Activation::READER, true );

		ob_start();
		My_Account_UI_V1::cancel_subscription_modal( $this->make_dated_donation( $user_id, true ) );
		$paid = ob_get_clean();
		ob_start();
		My_Account_UI_V1::cancel_subscription_modal( $this->make_dated_donation( $user_id, false ) );
		$unpaid = ob_get_clean();

		$this->assertStringContainsString( 'Your last donation was on 05/11/2026.', $paid );
		$this->assertStringNotContainsString( 'Your last donation', $unpaid );
		$this->assertStringContainsString( 'We won\'t take any more payments', $unpaid );
	}

	/**
	 * An on-hold donation with a next payment date does not promise it will "continue until -".
	 */
	public function test_cancel_modal_of_an_on_hold_donation_has_no_placeholder_date() {
		$user_id = $this->sign_in_reader();
		update_user_meta( $user_id, Reader_Activation::READER, true );
		$sub = $this->make_subscription( $user_id, self::DONATION_MONTHLY, [ 'next_payment' => time() + 20 * DAY_IN_SECONDS ] );
		$sub->update_status( 'on-hold' );

		ob_start();
		My_Account_UI_V1::cancel_subscription_modal( $sub );
		$html = ob_get_clean();

		$this->assertStringNotContainsString( 'continue until', $html );
		$this->assertStringContainsString( "we won't take any more payments", html_entity_decode( $html, ENT_QUOTES ) );
	}

	/**
	 * A next payment inside 30 days reads relative, with the full date in the site's format as the title.
	 */
	public function test_near_next_payment_html_is_relative_with_the_full_date_in_the_title() {
		update_option( 'date_format', 'd/m/Y' );
		$user_id = $this->sign_in_reader();
		$next    = time() + 3 * DAY_IN_SECONDS;
		$sub     = $this->make_subscription( $user_id, self::DONATION_MONTHLY, [ 'next_payment' => $next ] );

		$this->assertSame(
			sprintf( '<time datetime="%s" title="%s">In 3 days</time>', wp_date( 'c', $next ), wp_date( 'd/m/Y', $next ) ),
			My_Account_Donations::format_subscription_date_html( $sub, 'next_payment' )
		);
	}

	/**
	 * A latest payment from an hour ago reads relative.
	 */
	public function test_recent_latest_payment_html_is_relative() {
		$user_id = $this->sign_in_reader();
		$latest  = time() - HOUR_IN_SECONDS;
		$sub     = $this->make_subscription( $user_id, self::DONATION_MONTHLY, [ 'last_order_date_created' => $latest ] );

		$this->assertStringContainsString( '>1 hour ago</time>', My_Account_Donations::format_subscription_date_html( $sub, 'last_order_date_created' ) );
	}

	/**
	 * Beyond 30 days, the next payment is an absolute date in the site's format.
	 */
	public function test_far_next_payment_html_is_absolute() {
		update_option( 'date_format', 'd/m/Y' );
		$user_id = $this->sign_in_reader();
		$far     = time() + 45 * DAY_IN_SECONDS;
		$sub     = $this->make_subscription(
			$user_id,
			self::DONATION_MONTHLY,
			[ 'next_payment' => $far ]
		);

		$this->assertSame( wp_date( 'd/m/Y', $far ), My_Account_Donations::format_subscription_date_html( $sub, 'next_payment' ) );
	}

	/**
	 * An on-hold subscription's next payment falls back to the WooCommerce Subscriptions text, not a relative date.
	 */
	public function test_on_hold_next_payment_html_falls_back() {
		$user_id = $this->sign_in_reader();
		$sub     = $this->make_subscription( $user_id, self::DONATION_MONTHLY, [ 'next_payment' => time() + 3 * DAY_IN_SECONDS ] );
		$sub->update_status( 'on-hold' );

		$this->assertSame( '-', My_Account_Donations::format_subscription_date_html( $sub, 'next_payment' ) );
	}

	/**
	 * Every status in the Previous donations table is an icon and its label, never a badge.
	 */
	public function test_previous_donations_table_shows_statuses_as_icon_and_text() {
		$user_id = $this->sign_in_reader();
		$this->make_dated_order( $user_id, 'failed', '2026-03-05 10:00:00', self::DONATION_ONCE );
		$parent = $this->make_dated_order( $user_id, 'completed', '2026-01-05 10:00:00', self::DONATION_MONTHLY );
		wcs_create_subscription(
			[
				'id'               => $this->next_subscription_id++,
				'customer_id'      => $user_id,
				'status'           => 'cancelled',
				'parent_id'        => $parent->get_id(),
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'items'            => [ new WC_Order_Item_Product( [ 'product_id' => self::DONATION_MONTHLY ] ) ],
				'related_orders'   => [ 'parent' => [ $parent ] ],
			]
		);
		My_Account_Donations::reset_cache();

		ob_start();
		My_Account_Donations::render_endpoint( '' );
		$output = ob_get_clean();

		$this->assertSame( 1, preg_match( '/<table\b.*?<\/table>/s', $output, $table ) );
		$this->assertSame( 2, substr_count( $table[0], 'class="newspack-ui__status' ) );
		$this->assertStringNotContainsString( 'newspack-ui__badge', $table[0] );
		$this->assertStringContainsString( 'Pay now', $table[0] );
	}
}
