<?php
/**
 * Tests for the My Account Overview: its setting, the root URL, the menu, the cards and
 * the payment alert.
 *
 * @package Newspack\Tests
 */

use Newspack\Content_Gate;
use Newspack\Content_Gifting;
use Newspack\Group_Subscription;
use Newspack\Group_Subscription_Settings;
use Newspack\Metering;
use Newspack\My_Account;
use Newspack\My_Account_Alerts;
use Newspack\My_Account_Drawer;
use Newspack\My_Account_Donations;
use Newspack\My_Account_Invoices;
use Newspack\My_Account_Overview;
use Newspack\My_Account_Subscriptions;
use Newspack\My_Account_UI_V1;
use Newspack\Reader_Activation;
use Newspack\Reader_Activation\Integrations;
use Newspack\Site_Meter;
use Newspack\WooCommerce_My_Account;
use Newspack\WooCommerce_Products;

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Test file mixes a WooCommerce stub with the test class.

require_once __DIR__ . '/../../mocks/wc-mocks.php';
require_once __DIR__ . '/../../mocks/payment-tokens-mocks.php';
require_once __DIR__ . '/../../mocks/wc-my-account.php';
require_once __DIR__ . '/../../mocks/wcs-gifting-mock.php';
require_once __DIR__ . '/../../mocks/wc-account-menu-items.php';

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
 * The Overview takes the My Account root URL when the publisher turns it on.
 *
 * Runs in separate processes so the WooCommerce stubs other suites declare first don't
 * stand in for the ones this suite loads.
 *
 * @group My_Account_Overview
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Newspack_Test_My_Account_Overview extends WP_UnitTestCase {

	/**
	 * Monthly donation product ID.
	 */
	const DONATION_MONTHLY = 9801;

	/**
	 * One-time donation product ID.
	 */
	const DONATION_ONCE = 9802;

	/**
	 * Subscription product ID.
	 */
	const DIGITAL = 9803;

	/**
	 * The menu WooCommerce builds before Newspack's filters run.
	 */
	const MENU = [
		'dashboard'       => 'Dashboard',
		'orders'          => 'Orders',
		'subscriptions'   => 'Subscriptions',
		'payment-methods' => 'Payment methods',
		'edit-account'    => 'Account details',
		'newsletters'     => 'Newsletters',
		'customer-logout' => 'Log out',
	];

	/**
	 * Next mock subscription ID.
	 *
	 * @var int
	 */
	private $next_subscription_id = 9900;

	/**
	 * Products, a clean store and a known date format.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $orders_database, $products_database;
		$subscriptions_database = [];
		$orders_database        = [];
		$products_database      = [];
		foreach ( [ self::DONATION_MONTHLY, self::DONATION_ONCE, self::DIGITAL ] as $product_id ) {
			wc_create_mock_product(
				[
					'id'   => $product_id,
					'name' => 'Product ' . $product_id,
				]
			);
		}
		update_post_meta( self::DONATION_MONTHLY, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		update_post_meta( self::DONATION_ONCE, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		update_option( 'date_format', 'F j, Y' );
		WC_Payment_Tokens::$tokens = [];
		add_filter( 'newspack_test_wc_account_url', [ $this, 'account_endpoint_url' ], 10, 2 );
		$this->reset_caches();
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		global $wp;
		WC_Payment_Tokens::$tokens = [];
		$wp->query_vars            = [];
		unset( $GLOBALS['newspack_test_is_account_page'] );
		delete_option( Reader_Activation::OPTIONS_PREFIX . My_Account_Overview::SETTING );
		delete_option( Reader_Activation::OPTIONS_PREFIX . My_Account_Alerts::SETTING );
		remove_filter( 'newspack_test_wc_account_url', [ $this, 'account_endpoint_url' ], 10 );
		remove_all_filters( 'newspack_test_wc_account_menu_items' );
		remove_all_filters( 'newspack_my_account_tabs' );
		delete_option( My_Account::PAGE_ID_OPTION );
		$this->reset_caches();
		wp_set_current_user( 0 );
		parent::tear_down();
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
	 * Forget what the request memoized.
	 */
	private function reset_caches(): void {
		My_Account_Donations::reset_cache();
		My_Account_Subscriptions::reset_cache();
		My_Account_Alerts::reset_cache();
		My_Account_Invoices::reset_request_cache();
		My_Account_Overview::reset_cache();
		wp_cache_flush();
	}

	/**
	 * Turn the Overview on or off.
	 *
	 * @param bool $on Whether the Overview is on.
	 */
	private function set_overview( bool $on ): void {
		Reader_Activation::update_setting( My_Account_Overview::SETTING, $on );
	}

	/**
	 * A verified reader, signed in.
	 *
	 * @param bool   $verified Whether the reader verified their account.
	 * @param string $email    Email address, when the test signs in more than one reader.
	 * @return int User ID.
	 */
	private function sign_in_reader( bool $verified = true, string $email = '' ): int {
		$user_id = $this->factory->user->create(
			[
				'role'            => 'subscriber',
				'user_email'      => $email ? $email : ( $verified ? 'reader@yourgroovydomain.com' : 'unverified@yourgroovydomain.com' ),
				'user_registered' => '2025-06-10 12:00:00',
			]
		);
		update_user_meta( $user_id, Reader_Activation::READER, true );
		update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, $verified );
		wp_set_current_user( $user_id );
		return $user_id;
	}

	/**
	 * A subscription.
	 *
	 * @param int    $user_id    Customer.
	 * @param int    $product_id Product.
	 * @param string $status     Status.
	 * @param array  $extra      More subscription data.
	 * @return WC_Subscription
	 */
	private function make_subscription( int $user_id, int $product_id, string $status = 'active', array $extra = [] ): WC_Subscription {
		$next_payment = strtotime( '2027-01-14 12:00:00 UTC' );
		return wcs_create_subscription(
			array_replace_recursive(
				[
					'id'                      => $this->next_subscription_id++,
					'customer_id'             => $user_id,
					'status'                  => $status,
					'total'                   => 12,
					'billing_period'          => 'month',
					'billing_interval'        => 1,
					'requires_manual_renewal' => true,
					'times'                   => [
						'start'        => strtotime( '2026-09-14 12:00:00 UTC' ),
						'next_payment' => $next_payment,
					],
					'related_orders'          => [
						'parent' => [
							new WC_Order(
								[
									'status'       => 'completed',
									'total'        => 12,
									'date_created' => '2026-09-14 12:00:00',
									'date_paid'    => '2026-09-14 12:00:00',
								]
							),
						],
					],
					'items'                   => [
						new WC_Order_Item_Product(
							[
								'product_id' => $product_id,
								'name'       => 'Digital Subscription',
							]
						),
					],
				],
				$extra
			)
		);
	}

	/**
	 * An on-hold subscription whose renewal payment failed.
	 *
	 * @param int $user_id Customer.
	 * @return WC_Subscription
	 */
	private function make_failed_renewal( int $user_id ): WC_Subscription {
		$renewal = new WC_Order(
			[
				'status'       => 'failed',
				'total'        => 12,
				'currency'     => 'USD',
				'date_created' => '2026-12-01 15:00:00',
			]
		);
		return $this->make_subscription( $user_id, self::DIGITAL, 'on-hold', [ 'related_orders' => [ 'renewal' => [ $renewal ] ] ] );
	}

	/**
	 * The reader's menu, from the real filter chain: the Donations item (999), the base
	 * menu filter (1000) and the v1 menu filter (1001).
	 *
	 * @return string[] Menu items, keyed by endpoint.
	 */
	private function menu(): array {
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
		$this->reset_caches();
		$items = apply_filters( 'woocommerce_account_menu_items', self::MENU );
		foreach ( $added as $priority => $callback ) {
			remove_filter( 'woocommerce_account_menu_items', $callback, $priority );
		}
		return $items;
	}

	/**
	 * The reader's Overview cards, with the menu they see.
	 *
	 * @param int $user_id The reader.
	 * @return array[]
	 */
	private function cards( int $user_id ): array {
		$menu = $this->menu();
		add_filter( 'newspack_test_wc_account_menu_items', fn() => $menu );
		$this->reset_caches();
		return My_Account_Overview::get_cards( $user_id );
	}

	/**
	 * The Overview's markup for a reader.
	 *
	 * @param int $user_id The reader.
	 * @return string
	 */
	private function overview_html( int $user_id ): string {
		$cards = $this->cards( $user_id );
		ob_start();
		load_template( NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/overview.php', false, [ 'cards' => $cards ] );
		return (string) ob_get_clean();
	}

	/**
	 * Visible text of some markup, on one line.
	 *
	 * @param string $html Markup.
	 * @return string
	 */
	private static function text( string $html ): string {
		return trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}

	/**
	 * The Overview's layout: the titles of the cards across the page, the titles of the
	 * cards in the grid, and whether a lone grid card spans the row.
	 *
	 * @param string $html The Overview's markup.
	 * @return array{wide: string[], grid: string[], single: bool}
	 */
	private static function layout( string $html ): array {
		$document = new DOMDocument();
		libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="utf-8"?>' . $html );
		libxml_clear_errors();
		$xpath  = new DOMXPath( $document );
		$titles = fn( string $query ) => array_map( fn( $node ) => trim( $node->textContent ), iterator_to_array( $xpath->query( $query ) ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode's own property.
		return [
			'wide'   => $titles( "//div[contains(@class,'newspack-my-account__subscription-list')]/div[contains(@class,'newspack-my-account__subscription-card')]//strong[contains(@class,'__title')]" ),
			'grid'   => $titles( "//div[contains(@class,'newspack-my-account__overview-grid')]/div[contains(@class,'newspack-my-account__overview-card')]//h2" ),
			'single' => 1 === $xpath->query( "//div[contains(@class,'newspack-my-account__overview-grid--single')]" )->length,
		];
	}

	/**
	 * Where redirect_to_account_details() sends a request for the root URL.
	 *
	 * @return string|null Redirect target, or null when there is no redirect.
	 * @throws Exception When the redirect check fails for another reason.
	 */
	private function root_redirect(): ?string {
		global $wp;
		$root      = wc_get_page_permalink( 'myaccount' );
		$home_url  = function( $url, $path ) use ( $root ) {
			return 'my-account' === $path ? $root : $url;
		};
		$allow     = function( $hosts ) {
			return array_merge( $hosts, [ 'example.com' ] );
		};
		$target    = null;
		$capture   = function( $location ) use ( &$target ) {
			$target = $location;
			throw new Exception( 'redirect_intercepted' );
		};
		$saved     = $wp->request;
		$wp->request = 'my-account';
		add_filter( 'home_url', $home_url, 10, 2 );
		add_filter( 'allowed_redirect_hosts', $allow );
		add_filter( 'wp_redirect', $capture, 1 );
		try {
			WooCommerce_My_Account::redirect_to_account_details();
		} catch ( Exception $e ) {
			if ( 'redirect_intercepted' !== $e->getMessage() ) {
				throw $e;
			}
		} finally {
			remove_filter( 'wp_redirect', $capture, 1 );
			remove_filter( 'allowed_redirect_hosts', $allow );
			remove_filter( 'home_url', $home_url, 10 );
			$wp->request = $saved;
		}
		return $target;
	}

	/**
	 * The setting is off by default, stored as a flag, and saved through the Audience
	 * Management route the My Account tab posts to.
	 */
	public function test_setting_is_off_by_default_and_saved_as_a_flag() {
		$this->assertFalse( My_Account_Overview::is_enabled() );
		$this->assertFalse( Reader_Activation::get_settings()[ My_Account_Overview::SETTING ] );

		$this->assertSame( 1, My_Account_Overview::sanitize( 'yes' ) );
		$this->assertSame( 0, My_Account_Overview::sanitize( 'false' ) );
		update_option( Reader_Activation::OPTIONS_PREFIX . My_Account_Overview::SETTING, 'false' );
		$this->assertSame( 0, get_option( Reader_Activation::OPTIONS_PREFIX . My_Account_Overview::SETTING ) );

		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$request = new WP_REST_Request( 'POST', '/newspack/v1/wizard/newspack-audience/audience-management' );
		$request->set_body_params( [ My_Account_Overview::SETTING => 'true' ] );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['config'][ My_Account_Overview::SETTING ] );
		$this->assertSame( 1, (int) get_option( Reader_Activation::OPTIONS_PREFIX . My_Account_Overview::SETTING ) );
		$this->assertTrue( My_Account_Overview::is_enabled() );
	}

	/**
	 * Off, the root URL sends a signed-in reader to Account settings as it always has.
	 * On, it shows the Overview, except to a reader who hasn't verified their account.
	 */
	public function test_root_url_shows_the_overview_only_when_on() {
		$edit_account = wc_get_account_endpoint_url( 'edit-account' );
		$this->sign_in_reader();
		$this->assertSame( $edit_account, $this->root_redirect(), 'Off, the root redirects.' );

		$this->set_overview( true );
		$this->assertNull( $this->root_redirect(), 'On, the root shows the Overview.' );

		$this->sign_in_reader( false );
		$this->assertSame( $edit_account, $this->root_redirect(), 'An unverified reader still lands on Account settings.' );
	}

	/**
	 * Off, the menu is today's: no Overview, Account settings first, Donations before
	 * Subscriptions. On, the Overview leads, Subscription comes before Donations, then
	 * Newsletters, Orders, Payment information, and Account settings last.
	 */
	public function test_menu_order_follows_the_setting() {
		$user_id = $this->sign_in_reader();
		$this->make_subscription( $user_id, self::DIGITAL );
		$this->make_subscription( $user_id, self::DONATION_MONTHLY );

		$this->assertSame(
			[ 'edit-account', 'newsletters', 'donations', 'subscriptions', 'payment-methods' ],
			array_keys( $this->menu() )
		);

		$this->set_overview( true );
		$menu = $this->menu();
		$this->assertSame(
			[ 'dashboard', 'subscriptions', 'donations', 'newsletters', 'payment-methods', 'edit-account' ],
			array_keys( $menu )
		);
		$this->assertSame( 'Overview', $menu['dashboard'] );
	}

	/**
	 * On a site where a reader only donates, Donations follows the Overview.
	 */
	public function test_donations_follow_the_overview_for_a_donor() {
		$user_id = $this->sign_in_reader();
		$this->make_subscription( $user_id, self::DONATION_MONTHLY );
		$this->set_overview( true );

		$this->assertSame( [ 'dashboard', 'donations', 'newsletters', 'payment-methods', 'edit-account' ], array_keys( $this->menu() ) );
	}

	/**
	 * A reader who hasn't verified their account still only sees Account settings.
	 */
	public function test_unverified_reader_has_no_overview_item() {
		$this->sign_in_reader( false );
		$this->set_overview( true );

		$this->assertSame( [ 'edit-account' ], array_keys( $this->menu() ) );
	}

	/**
	 * A subscriber gets their subscription across the top, then Newsletters and Account:
	 * plan, status, price and next payment, and a link to the subscription.
	 */
	public function test_subscriber_cards() {
		$user_id      = $this->sign_in_reader();
		$subscription = $this->make_subscription( $user_id, self::DIGITAL );
		$this->set_overview( true );

		$cards = $this->cards( $user_id );
		$this->assertSame( [ 'subscription', 'newsletters', 'account' ], array_column( $cards, 'key' ) );
		$this->assertSame( 'Digital Subscription', $cards[0]['title'] );
		$this->assertSame(
			[
				'modifier' => 'success',
				'label'    => 'Active',
			],
			$cards[0]['status'] 
		);
		$this->assertSame( [ '$12.00', 'Next payment: January 14, 2027' ], $cards[0]['lines'] );
		$this->assertSame( $subscription->get_view_order_url(), $cards[0]['actions'][0]['url'] );
		$this->assertSame( 'Manage subscription', $cards[0]['actions'][0]['label'] );
		$this->assertSame( 'Subscriber since September 2026', self::text( $cards[2]['lines'][1] ) );

		$html = $this->overview_html( $user_id );
		$this->assertSame(
			[
				'wide'   => [ 'Digital Subscription' ],
				'grid'   => [ 'Newsletters', 'Account' ],
				'single' => false,
			],
			self::layout( $html ),
			'The subscription goes across the page as the Subscriptions page shows it; the rest pair up.'
		);
		$this->assertStringContainsString( '<span class="newspack-ui__badge newspack-ui__badge--success">Active</span>', $html );
		$this->assertStringNotContainsString( 'newspack-ui__notice', $html );
	}

	/**
	 * A donor gets their recurring donation across the top, with what they gave this year
	 * and their statement, and no subscription card.
	 */
	public function test_donor_cards() {
		$user_id = $this->sign_in_reader();
		$year    = (int) wp_date( 'Y' );
		$paid    = new WC_Order(
			[
				'customer_id'  => $user_id,
				'status'       => 'completed',
				'total'        => 15,
				'currency'     => 'USD',
				'date_created' => $year . '-01-03 12:00:00',
				'date_paid'    => $year . '-01-03 12:00:00',
				'items'        => [ new WC_Order_Item_Product( [ 'product_id' => self::DONATION_MONTHLY ] ) ],
			]
		);
		$this->make_subscription( $user_id, self::DONATION_MONTHLY, 'active', [ 'related_orders' => [ 'parent' => [ $paid ] ] ] );
		$this->set_overview( true );

		$cards = $this->cards( $user_id );
		$this->assertSame( [ 'donation', 'newsletters', 'account' ], array_column( $cards, 'key' ) );
		$this->assertSame( '$12.00', $cards[0]['title'], 'Titled by its amount, as the Donations page titles it.' );
		$this->assertSame( 'Next donation: January 14, 2027', $cards[0]['lines'][0] );
		$this->assertSame( 'You have given $15.00 this year. · View your ' . $year . ' statement (opens in a new tab)', self::text( $cards[0]['lines'][1] ) );
		$this->assertStringContainsString( 'href="' . esc_url( My_Account_Invoices::get_statement_url( (string) $year ) ) . '"', $cards[0]['lines'][1] );
		$this->assertSame( [ 'Manage donation' ], array_column( $cards[0]['actions'], 'label' ) );
		$this->assertSame( 'Donor since January ' . $year, $cards[2]['lines'][1] );
		$this->assertStringContainsString( 'You have given <span class="woocommerce-Price-amount amount"><bdi>', $this->overview_html( $user_id ), 'Amounts keep their bdi.' );
	}

	/**
	 * A reader who subscribes and gives gets four cards, two by two, subscription first.
	 */
	public function test_subscriber_and_donor_cards() {
		$user_id = $this->sign_in_reader();
		$this->make_subscription( $user_id, self::DIGITAL );
		$this->make_subscription( $user_id, self::DONATION_MONTHLY );
		$this->set_overview( true );

		$this->assertSame( [ 'subscription', 'donation', 'newsletters', 'account' ], array_column( $this->cards( $user_id ), 'key' ) );
		$layout = self::layout( $this->overview_html( $user_id ) );
		$this->assertSame( [ 'Digital Subscription', '$12.00' ], $layout['wide'] );
		$this->assertSame( [ 'Newsletters', 'Account' ], $layout['grid'] );
	}

	/**
	 * A one-time donor's card leads to their donations.
	 */
	public function test_one_time_donor_card_links_to_donations() {
		$user_id = $this->sign_in_reader();
		new WC_Order(
			[
				'customer_id' => $user_id,
				'status'      => 'completed',
				'total'       => 10,
				'items'       => [ new WC_Order_Item_Product( [ 'product_id' => self::DONATION_ONCE ] ) ],
			]
		);
		$this->set_overview( true );

		$cards = $this->cards( $user_id );
		$this->assertSame( 'donation', $cards[0]['key'] );
		$this->assertSame( 'Donations', $cards[0]['title'] );
		$this->assertSame( wc_get_account_endpoint_url( 'donations' ), $cards[0]['actions'][0]['url'] );
	}

	/**
	 * A registered reader with nothing paid gets a free account card only when there is
	 * something to put on it, and their account with when they joined.
	 */
	public function test_registered_reader_cards() {
		$user_id = $this->sign_in_reader();
		$this->set_overview( true );

		$cards = $this->cards( $user_id );
		$this->assertSame( [ 'newsletters', 'account' ], array_column( $cards, 'key' ), 'No subscription options and no meter: no free account card.' );
		$this->assertSame( 'reader@yourgroovydomain.com', self::text( $cards[1]['lines'][0] ) );
		$this->assertSame( 'Reader since June 2025', $cards[1]['lines'][1] );
		$this->assertSame( wc_get_account_endpoint_url( 'edit-account' ), $cards[1]['actions'][0]['url'] );

		$url = fn() => 'https://example.com/subscribe/';
		add_filter( 'newspack_my_account_overview_subscribe_url', $url );
		$cards = $this->cards( $user_id );
		remove_filter( 'newspack_my_account_overview_subscribe_url', $url );
		$this->assertSame( [ 'free', 'newsletters', 'account' ], array_column( $cards, 'key' ) );
		$this->assertSame( 'Free account', $cards[0]['title'] );
		$this->assertSame( 'See subscription options', $cards[0]['actions'][0]['label'] );
		$this->assertSame( 'https://example.com/subscribe/', $cards[0]['actions'][0]['url'] );
	}

	/**
	 * A failed renewal reads as Payment failed on the card, in the badge severity the
	 * payment alert uses, and the card carries no notice of its own.
	 */
	public function test_failed_payment_card() {
		$user_id      = $this->sign_in_reader();
		$subscription = $this->make_failed_renewal( $user_id );
		$this->set_overview( true );

		$card = $this->cards( $user_id )[0];
		$this->assertSame( 'Payment failed', $card['status']['label'] );
		$this->assertSame( My_Account_Subscriptions::get_notice_type( $subscription ), $card['status']['modifier'] );
		$this->assertSame( 'Payment due: December 1, 2026', $card['lines'][1] );
		$this->assertStringNotContainsString( 'newspack-ui__notice', $this->overview_html( $user_id ) );
	}

	/**
	 * With Show Alerts off, the Overview still leads with the payment alert, while
	 * other My Account pages don't. With the Overview off, the root shows nothing.
	 */
	public function test_overview_shows_the_alert_with_alerts_off() {
		global $wp;
		$user_id = $this->sign_in_reader();
		$this->make_failed_renewal( $user_id );
		Reader_Activation::update_setting( My_Account_Alerts::SETTING, false );
		$GLOBALS['newspack_test_is_account_page'] = true;
		$page_alert = function ( array $query_vars ): string {
			global $wp;
			$wp->query_vars = $query_vars;
			$this->reset_caches();
			ob_start();
			My_Account_Alerts::render_page_alert();
			return (string) ob_get_clean();
		};

		$this->assertSame( '', $page_alert( [ 'page' => '' ] ), 'Off, the root shows no alert.' );

		$this->set_overview( true );
		$this->assertStringContainsString( '>Pay $12.00 <span', $page_alert( [ 'page' => '' ] ) );
		$this->assertSame( '', $page_alert( [ 'edit-account' => '' ] ), 'Other pages follow Show Alerts.' );
		$this->assertSame( [], My_Account_Alerts::get_alerts(), 'The drawer follows Show Alerts.' );
	}

	/**
	 * Content around the My Account shortcode follows the page readers land on: Account
	 * settings while the Overview is off, the Overview while it is on.
	 */
	public function test_content_around_shortcode_follows_the_overview() {
		global $wp, $post;
		$this->sign_in_reader();
		$GLOBALS['newspack_test_is_account_page'] = true;
		$post = self::factory()->post->create_and_get( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			[
				'post_type'    => 'page',
				'post_content' => 'Before the account [woocommerce_my_account]',
			]
		);
		setup_postdata( $post );
		$renders = function ( array $query_vars ): bool {
			global $wp;
			$wp->query_vars = $query_vars;
			remove_all_actions( 'woocommerce_account_content' );
			My_Account_UI_V1::render_content_around_shortcode();
			return (bool) has_action( 'woocommerce_account_content' );
		};

		$this->assertTrue( $renders( [ 'edit-account' => '' ] ), 'Off: on Account settings.' );
		$this->assertFalse( $renders( [ 'orders' => '' ] ) );

		$this->set_overview( true );
		$this->assertTrue( $renders( [ 'page' => '' ] ), 'On: on the Overview.' );
		$this->assertFalse( $renders( [ 'edit-account' => '' ] ), 'On: not on Account settings.' );

		wp_reset_postdata();
	}

	/**
	 * The drawer's cached menu is built again when the Overview is turned on or off, so
	 * its Overview item comes and goes at once.
	 */
	public function test_drawer_cache_follows_the_overview_setting() {
		$this->sign_in_reader();
		update_option( My_Account::PAGE_ID_OPTION, self::factory()->post->create( [ 'post_type' => 'page' ] ) );
		$builds = (object) [ 'count' => 0 ];
		add_filter(
			'newspack_my_account_tabs',
			function ( $tabs ) use ( $builds ) {
				$builds->count++;
				return $tabs;
			}
		);
		$request_drawer = function () {
			My_Account_Alerts::reset_cache();
			rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/' . NEWSPACK_API_NAMESPACE . My_Account_Drawer::REST_ROUTE ) );
		};

		$request_drawer();
		$request_drawer();
		$this->assertSame( 1, $builds->count, 'Served from the cache.' );

		$this->set_overview( true );
		$request_drawer();
		$this->assertSame( 2, $builds->count );
	}

	/**
	 * A primary product that was deleted, unpublished or can't be bought leaves the free
	 * account card to the subscribe URL filter rather than breaking the page.
	 */
	public function test_free_account_card_skips_a_primary_product_readers_cannot_buy() {
		$user_id = $this->sign_in_reader();
		$this->set_overview( true );
		$url = fn() => 'https://example.com/subscribe/';
		add_filter( 'newspack_my_account_overview_subscribe_url', $url );

		update_option( 'newspack_subscriptions_primary_subscription_tier_product', 424242 );
		$this->assertNull( My_Account_Overview::get_subscribe_product(), 'Deleted.' );
		$this->assertSame( 'https://example.com/subscribe/', $this->cards( $user_id )[0]['actions'][0]['url'] );

		foreach ( [ [ 'status' => 'draft' ], [ 'purchasable' => false ] ] as $state ) {
			wc_create_mock_product( array_merge( [ 'id' => 9804 ], $state ) );
			update_option( 'newspack_subscriptions_primary_subscription_tier_product', 9804 );
			$this->assertNull( My_Account_Overview::get_subscribe_product(), wp_json_encode( $state ) );
		}

		wc_create_mock_product( [ 'id' => 9804 ] );
		$this->assertSame( 9804, My_Account_Overview::get_subscribe_product()->get_id() );
		delete_option( 'newspack_subscriptions_primary_subscription_tier_product' );
	}

	/**
	 * When an integration's page hosts donations, its menu item shows for every reader,
	 * so only a reader who has donated gets a donation card, and one who hasn't gets
	 * their free account card.
	 */
	public function test_integration_hosted_donations_card_only_for_donors() {
		require_once __DIR__ . '/../integrations/class-sample-integration.php';
		$integration                       = new Sample_Integration( 'donations-host', 'Donations host' );
		$integration->my_account_menu_item = [
			'slug'    => 'partner-donations',
			'label'   => 'Donations',
			'section' => 'donations',
		];
		Integrations::register( $integration );
		Integrations::enable( 'donations-host' );
		Integrations::register_my_account_endpoints();
		$this->set_overview( true );
		add_filter( 'newspack_my_account_overview_subscribe_url', fn() => 'https://example.com/subscribe/' );

		$reader = $this->sign_in_reader();
		$this->assertArrayHasKey( 'partner-donations', $this->menu() );
		$this->assertSame( [ 'free', 'newsletters', 'account' ], array_column( $this->cards( $reader ), 'key' ) );

		$donor = $this->sign_in_reader( true, 'donor@yourgroovydomain.com' );
		$this->make_subscription( $donor, self::DONATION_MONTHLY );
		$this->assertSame( [ 'donation', 'newsletters', 'account' ], array_column( $this->cards( $donor ), 'key' ) );
	}

	/**
	 * A reader whose subscription has ended gets their free account card next to the
	 * link to past subscriptions, while a subscriber doesn't.
	 */
	public function test_free_account_card_follows_access_in_progress() {
		$this->set_overview( true );
		add_filter( 'newspack_my_account_overview_subscribe_url', fn() => 'https://example.com/subscribe/' );

		$lapsed = $this->sign_in_reader();
		$this->make_subscription( $lapsed, self::DIGITAL, 'expired' );
		$this->assertSame( [ 'subscription', 'free', 'newsletters', 'account' ], array_column( $this->cards( $lapsed ), 'key' ) );

		$subscriber = $this->sign_in_reader( true, 'subscriber@yourgroovydomain.com' );
		$this->make_subscription( $subscriber, self::DIGITAL );
		$this->assertNotContains( 'free', array_column( $this->cards( $subscriber ), 'key' ) );
	}

	/**
	 * A gift recipient sees the subscription's status and, once it's canceled, when it
	 * ends, but not the buyer's price or payments.
	 */
	public function test_gift_recipient_card_leaves_out_billing() {
		$buyer     = $this->sign_in_reader( true, 'buyer@yourgroovydomain.com' );
		$recipient = $this->sign_in_reader();
		$active    = $this->make_subscription( $buyer, self::DIGITAL );
		$ending    = $this->make_subscription( $buyer, self::DIGITAL, 'pending-cancel', [ 'times' => [ 'end' => strtotime( '2027-02-01 12:00:00 UTC' ) ] ] );
		WCS_Gifting::$recipients[ $active->get_id() ] = $recipient;
		WCS_Gifting::$recipients[ $ending->get_id() ] = $recipient;
		add_filter(
			'wcs_get_users_subscriptions',
			function ( $subscriptions, $user_id ) use ( $recipient, $active, $ending ) {
				if ( $user_id === $recipient ) {
					$subscriptions[ $active->get_id() ] = $active;
					$subscriptions[ $ending->get_id() ] = $ending;
				}
				return $subscriptions;
			},
			10,
			2
		);
		$this->set_overview( true );

		$cards = array_values( array_filter( $this->cards( $recipient ), fn( $card ) => 'subscription' === $card['key'] ) );
		$this->assertCount( 2, $cards );
		$this->assertSame( 'Active', $cards[0]['status']['label'] );
		$this->assertSame( [], $cards[0]['lines'] );
		$this->assertSame( [ 'Ends: February 1, 2027' ], $cards[1]['lines'] );
		WCS_Gifting::$recipients = [];
	}

	/**
	 * "Subscriber since" counts only subscriptions the reader paid for, and "Donor since"
	 * reads the first donation whatever the giving summary setting.
	 */
	public function test_since_line_counts_only_what_the_reader_paid() {
		$this->set_overview( true );
		$since = fn( int $user_id ) => array_values( array_filter( $this->cards( $user_id ), fn( $card ) => 'account' === $card['key'] ) )[0]['lines'][1];

		$unpaid = $this->sign_in_reader();
		$this->make_subscription( $unpaid, self::DIGITAL, 'pending', [ 'related_orders' => [ 'parent' => [ new WC_Order( [ 'status' => 'pending' ] ) ] ] ] );
		$this->assertSame( 'Reader since June 2025', $since( $unpaid ), 'An abandoned checkout.' );

		$owner  = $this->sign_in_reader( true, 'owner@yourgroovydomain.com' );
		$member = $this->sign_in_reader( true, 'member@yourgroovydomain.com' );
		$group  = $this->make_subscription( $owner, self::DIGITAL );
		add_filter(
			'wcs_get_users_subscriptions',
			function ( $subscriptions, $user_id ) use ( $member, $group ) {
				if ( $user_id === $member ) {
					$subscriptions[ $group->get_id() ] = $group;
				}
				return $subscriptions;
			},
			10,
			2
		);
		$this->assertSame( 'Reader since June 2025', $since( $member ), "Someone else's subscription." );
		$this->assertSame( 'Subscriber since September 2026', $since( $owner ) );

		update_option( 'newspack_my_account_giving_summary', 0 );
		$donor = $this->sign_in_reader( true, 'giver@yourgroovydomain.com' );
		new WC_Order(
			[
				'customer_id'  => $donor,
				'status'       => 'completed',
				'total'        => 10,
				'date_created' => '2025-03-04 12:00:00',
				'date_paid'    => '2025-03-04 12:00:00',
				'items'        => [ new WC_Order_Item_Product( [ 'product_id' => self::DONATION_ONCE ] ) ],
			]
		);
		$this->assertSame( 'Donor since March 2025', $since( $donor ), 'With the giving summary off.' );
		delete_option( 'newspack_my_account_giving_summary' );
	}

	/**
	 * The gift allowance belongs to the reader, so with two subscriptions it shows once.
	 */
	public function test_gift_allowance_shows_once() {
		Content_Gifting::set_enabled( true );
		Content_Gifting::set_gifting_limit( 10 );
		Content_Gifting::set_gifting_reset_interval( 'month' );
		$user_id = $this->sign_in_reader();
		$this->make_subscription( $user_id, self::DIGITAL );
		$this->make_subscription( $user_id, self::DIGITAL );
		$this->set_overview( true );

		$lines = array_merge( ...array_column( array_filter( $this->cards( $user_id ), fn( $card ) => 'subscription' === $card['key'] ), 'lines' ) );
		$this->assertSame( [ '10 gift articles left this month' ], array_values( preg_grep( '/gift article/', $lines ) ) );
	}

	/**
	 * A site that takes the dashboard out of the menu keeps My Account opening on
	 * Account settings, so the Overview never shows without its menu item.
	 */
	public function test_root_redirects_when_a_site_disables_the_dashboard() {
		$this->sign_in_reader();
		$this->set_overview( true );
		add_filter( 'newspack_test_wc_account_menu_items', fn() => $this->menu() );
		$this->assertNull( $this->root_redirect() );

		add_filter( 'newspack_my_account_disabled_pages', fn( $pages ) => array_merge( $pages, [ 'dashboard' ] ) );
		My_Account_Overview::reset_cache();
		$this->assertSame( wc_get_account_endpoint_url( 'edit-account' ), $this->root_redirect() );
		$this->assertFalse( My_Account_Overview::is_shown_to_current_reader() );
	}

	/**
	 * A registered reader's free account card goes across the page, and a lone card
	 * below it spans the row.
	 */
	public function test_free_account_card_goes_across_and_a_lone_card_spans() {
		$user_id = $this->sign_in_reader();
		$this->set_overview( true );
		add_filter( 'newspack_my_account_overview_subscribe_url', fn() => 'https://example.com/subscribe/' );
		$without_newsletters = function ( $items ) {
			unset( $items['newsletters'] );
			return $items;
		};
		add_filter( 'woocommerce_account_menu_items', $without_newsletters, 2000 );

		$this->assertSame(
			[
				'wide'   => [ 'Free account' ],
				'grid'   => [ 'Account' ],
				'single' => true,
			],
			self::layout( $this->overview_html( $user_id ) )
		);
		remove_filter( 'woocommerce_account_menu_items', $without_newsletters, 2000 );
	}

	/**
	 * WooCommerce's dashboard template gives way to the Overview only while it's on and
	 * for a verified reader, and the Overview still fires the dashboard action.
	 */
	public function test_dashboard_template_swap() {
		$default  = '/woocommerce/templates/myaccount/dashboard.php';
		$template = fn() => My_Account_UI_V1::wc_get_template( $default, 'myaccount/dashboard.php' );
		$this->sign_in_reader();
		$this->assertSame( $default, $template(), 'Off.' );

		$this->set_overview( true );
		$this->reset_caches();
		$this->assertStringEndsWith( 'templates/v1/overview.php', $template() );

		$this->sign_in_reader( false );
		$this->reset_caches();
		$this->assertSame( $default, $template(), 'Unverified.' );

		$user_id = $this->sign_in_reader( true, 'hooked@yourgroovydomain.com' );
		add_action( 'woocommerce_account_dashboard', fn() => print( '<p>Third-party note</p>' ) );
		$this->assertStringContainsString( '<p>Third-party note</p>', $this->overview_html( $user_id ) );
	}

	/**
	 * A group manager's menu keeps the group page right after Subscription, with the
	 * Overview first and Account settings last.
	 */
	public function test_group_manager_menu_order() {
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
		$user_id = $this->sign_in_reader();
		$group   = $this->make_subscription( $user_id, self::DIGITAL );
		$group->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		$this->make_subscription( $user_id, self::DONATION_MONTHLY );
		Group_Subscription::reset_cache();
		$this->set_overview( true );

		$this->assertSame(
			[ 'dashboard', 'subscriptions', 'group', 'donations', 'newsletters', 'payment-methods', 'edit-account' ],
			array_keys( $this->menu() )
		);
	}

	/**
	 * With one site-wide allowance metering signed-in readers on a published gate, the
	 * free account card says how many articles the reader has left this period.
	 */
	public function test_free_articles_left_with_a_metered_gate() {
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
		$user_id = $this->sign_in_reader();
		$this->set_overview( true );
		$this->assertNull( My_Account_Overview::get_free_articles_left( $user_id ), 'No gate meters anyone yet.' );

		update_option( Site_Meter::ADOPTED_OPTION, 1 );
		update_option( Site_Meter::OPTION_PREFIX . 'registered_count', 5 );
		update_option( Site_Meter::OPTION_PREFIX . 'period', 'month' );
		$gate_id = $this->factory->post->create(
			[
				'post_type'   => Content_Gate::GATE_CPT,
				'post_status' => 'publish',
			]
		);
		update_post_meta(
			$gate_id,
			'custom_access',
			[
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'email_domain',
							'value' => 'nobody.example',
						],
					],
				],
				'metering'     => [
					'enabled' => true,
					'count'   => 5,
					'period'  => 'month',
					'scope'   => Site_Meter::SCOPE_SITE,
				],
			]
		);
		update_user_meta(
			$user_id,
			Metering::METERING_META_KEY . '_' . Site_Meter::get_shared_meter_key(),
			[
				'content'    => [ 11, 12 ],
				'expiration' => time() + DAY_IN_SECONDS,
			]
		);

		$this->assertSame(
			[
				'remaining' => 3,
				'period'    => 'month',
			],
			My_Account_Overview::get_free_articles_left( $user_id )
		);
		$this->assertSame( [ '3 free articles left this month' ], $this->cards( $user_id )[0]['lines'] );
	}
}
