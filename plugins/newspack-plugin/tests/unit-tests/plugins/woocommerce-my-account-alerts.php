<?php
/**
 * Tests for the payment alerts at the top of My Account pages and the My Account drawer.
 *
 * @package Newspack\Tests
 */

use Newspack\Gift_Subscriptions;
use Newspack\Group_Subscription;
use Newspack\My_Account;
use Newspack\My_Account_Alerts;
use Newspack\My_Account_Drawer;
use Newspack\My_Account_Donations;
use Newspack\My_Account_Subscriptions;
use Newspack\Newspack_UI;
use Newspack\Newspack_UI_Icons;
use Newspack\Reader_Activation;
use Newspack\WooCommerce_Products;

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Test file mixes a WooCommerce stub with the test class.

require_once __DIR__ . '/../../mocks/wc-mocks.php';
require_once __DIR__ . '/../../mocks/payment-tokens-mocks.php';
require_once __DIR__ . '/../../mocks/wc-my-account.php';
require_once __DIR__ . '/../../mocks/wcs-gifting-mock.php';
require_once __DIR__ . '/../../mocks/wc-account-menu-items.php';

if ( ! function_exists( 'wc_get_account_menu_item_classes' ) ) {
	/**
	 * Stub for WooCommerce wc_get_account_menu_item_classes().
	 *
	 * @param string $endpoint Menu item endpoint.
	 * @return string
	 */
	function wc_get_account_menu_item_classes( $endpoint ) {
		return 'woocommerce-MyAccount-navigation-link woocommerce-MyAccount-navigation-link--' . $endpoint;
	}
}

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
 * A failed or due payment, or a card that expires before the next payment, shows as
 * one alert with the button that fixes it.
 *
 * @group My_Account_Alerts
 */
class Newspack_Test_My_Account_Alerts extends WP_UnitTestCase {

	/**
	 * Monthly donation product ID.
	 */
	const DONATION_MONTHLY = 9301;

	/**
	 * Subscription product ID.
	 */
	const DIGITAL = 9302;

	/**
	 * Second subscription product ID.
	 */
	const PRINT = 9303;

	/**
	 * Next mock subscription ID.
	 *
	 * @var int
	 */
	private $next_subscription_id = 9700;

	/**
	 * Products, a clean store and a known date format.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $orders_database, $products_database;
		$subscriptions_database = [];
		$orders_database        = [];
		$products_database      = [];
		foreach ( [ self::DONATION_MONTHLY, self::DIGITAL, self::PRINT ] as $product_id ) {
			wc_create_mock_product(
				[
					'id'   => $product_id,
					'name' => 'Product ' . $product_id,
				]
			);
		}
		update_post_meta( self::DONATION_MONTHLY, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		update_option( 'date_format', 'F j, Y' );
		WC_Payment_Tokens::$tokens = [];
		WCS_Gifting::$recipients   = [];
		Group_Subscription::reset_cache();
		$this->reset_caches();
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		global $wp;
		WC_Payment_Tokens::$tokens = [];
		WCS_Gifting::$recipients   = [];
		$wp->query_vars            = [];
		unset( $GLOBALS['newspack_test_is_account_page'] );
		delete_option( Reader_Activation::OPTIONS_PREFIX . My_Account_Alerts::SETTING );
		delete_option( My_Account::PAGE_ID_OPTION );
		remove_all_filters( 'newspack_my_account_tabs' );
		$this->reset_caches();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Forget what the request memoized.
	 */
	private function reset_caches(): void {
		My_Account_Donations::reset_cache();
		My_Account_Subscriptions::reset_cache();
		My_Account_Alerts::reset_cache();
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
	 * A subscription.
	 *
	 * @param int    $user_id    Customer.
	 * @param int    $product_id Product.
	 * @param string $status     Status.
	 * @param array  $extra      More subscription data.
	 * @return WC_Subscription
	 */
	private function make_subscription( int $user_id, int $product_id, string $status, array $extra = [] ): WC_Subscription {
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
	 * An on-hold subscription whose renewal payment failed, or fell due when the
	 * renewal order is pending.
	 *
	 * @param int    $user_id        Customer.
	 * @param int    $product_id     Product.
	 * @param string $renewal_status Status of the renewal order.
	 * @param array  $extra          More subscription data.
	 * @return WC_Subscription
	 */
	private function make_failed_renewal( int $user_id, int $product_id, string $renewal_status = 'failed', array $extra = [] ): WC_Subscription {
		$renewal = new WC_Order(
			[
				'status'       => $renewal_status,
				'total'        => 250,
				'currency'     => 'USD',
				'date_created' => '2026-12-07 15:00:00',
			]
		);
		return $this->make_subscription( $user_id, $product_id, 'on-hold', array_replace_recursive( [ 'related_orders' => [ 'renewal' => [ $renewal ] ] ], $extra ) );
	}

	/**
	 * An active, automatically renewing subscription paid with a saved Stripe card
	 * that expires this month, before the payment the month after next.
	 *
	 * @param int   $user_id    Customer.
	 * @param int   $product_id Product.
	 * @param int   $card_year  The card's expiry year.
	 * @param array $extra      More subscription data.
	 * @return WC_Subscription
	 */
	private function make_expiring_card_subscription( int $user_id, int $product_id, int $card_year = 0, array $extra = [] ): WC_Subscription {
		$card = new WC_Payment_Token_CC();
		$card->set_token( 'pm_card' );
		$card->set_gateway_id( 'stripe' );
		$card->set_card_type( 'visa' );
		$card->set_last4( '4242' );
		$card->set_expiry_month( $card_year ? '01' : gmdate( 'm' ) );
		$card->set_expiry_year( (string) ( $card_year ? $card_year : gmdate( 'Y' ) ) );
		$card->set_user_id( $user_id );
		$card->save();
		$next_payment = gmmktime( 12, 0, 0, (int) gmdate( 'n' ) + 2, 1, (int) gmdate( 'Y' ) );
		return $this->make_subscription(
			$user_id,
			$product_id,
			'active',
			array_replace_recursive(
				[
					'payment_method'          => 'stripe',
					'requires_manual_renewal' => false,
					'meta'                    => [
						'_stripe_customer_id' => 'cus_reader',
						'_stripe_source_id'   => 'pm_card',
					],
					'dates'                   => [ 'next_payment' => gmdate( 'Y-m-d H:i:s', $next_payment ) ],
					'times'                   => [ 'next_payment' => $next_payment ],
				],
				$extra
			)
		);
	}

	/**
	 * The lead alert's markup, as a My Account page shows it.
	 *
	 * @return string Empty when there is no alert.
	 */
	private function alert_html(): string {
		$this->reset_caches();
		$alert = My_Account_Alerts::get_alerts()[0] ?? null;
		if ( ! $alert ) {
			return '';
		}
		ob_start();
		My_Account_Alerts::render( $alert );
		return (string) ob_get_clean();
	}

	/**
	 * A failed renewal payment leads with a notice naming its subscription and a Pay
	 * button, as a warning.
	 */
	public function test_failed_payment_alert() {
		$user_id      = $this->sign_in_reader();
		$subscription = $this->make_failed_renewal( $user_id, self::DIGITAL );
		$pay_url      = $subscription->get_last_order( 'all', [ 'renewal' ] )->get_checkout_payment_url();

		$alerts = My_Account_Alerts::get_alerts();
		$html   = $this->alert_html();

		$this->assertCount( 1, $alerts );
		$this->assertSame( 'payment', $alerts[0]['kind'] );
		$this->assertSame( 'warning', $alerts[0]['type'] );
		$this->assertStringContainsString( 'newspack-ui__notice--warning', $html );
		$this->assertStringContainsString( 'We couldn&#039;t take the $250.00 payment for Digital Subscription on December 7, 2026. Pay it to restart that subscription.', $html );
		$this->assertStringContainsString( 'href="' . esc_url( $pay_url ) . '"', $html );
		$this->assertStringContainsString( '>Pay $250.00 <span class="screen-reader-text">Digital Subscription</span></a>', $html );
		$this->assertStringContainsString( 'class="newspack-ui__notice newspack-my-account__alert newspack-ui__notice--warning"', $html );
		$this->assertStringContainsString( '<svg', $html, 'A page notice carries its icon, as the others in the content column do.' );
		$this->assertStringNotContainsString( 'role="status"', $html );
		$this->assertStringContainsString( 'newspack-ui__button newspack-ui__button--outline newspack-ui__button--small newspack-ui__button--medium-on-mobile pay"', $html, 'The alert button is outline, so it sits lightly in the notice.' );
		$this->assertStringContainsString( 'data-action="subscription_renewal"', $html );
		$this->assertStringContainsString( 'data-subscription-id="' . $subscription->get_id() . '"', $html );

		ob_start();
		My_Account_Alerts::print_drawer_templates();
		$drawer = ob_get_clean();
		$this->assertStringContainsString( 'newspack-ui__button--medium-on-mobile"', $drawer );
		foreach ( My_Account_Alerts::NOTICE_TYPES as $type ) {
			$this->assertMatchesRegularExpression(
				'#data-type="' . $type . '">\s*<div class="newspack-ui__notice[^"]*">\s*' . preg_quote( wp_kses( Newspack_UI_Icons::get_svg( Newspack_UI::get_notice_icons()[ $type ] ), Newspack_UI_Icons::sanitize_svgs() ), '#' ) . '#',
				$drawer,
				"The drawer's $type notice carries the page notice's icon, which its stylesheet hides where the drawer is narrow."
			);
		}
		$this->assertStringNotContainsString( 'role="status"', $drawer );
		$this->assertStringNotContainsString( 'data-', preg_replace( '/data-type="[a-z]+"/', '', $drawer ), 'Off My Account, the button is a plain link.' );
		$this->assertStringNotContainsString( ' pay"', $drawer );
	}

	/**
	 * A card that expires before the next payment asks the reader to update it.
	 */
	public function test_expiring_card_alert() {
		$user_id = $this->sign_in_reader();
		$this->make_expiring_card_subscription( $user_id, self::DIGITAL );

		$alerts = My_Account_Alerts::get_alerts();
		$html   = $this->alert_html();

		$this->assertCount( 1, $alerts );
		$this->assertSame( 'card', $alerts[0]['kind'] );
		$this->assertStringContainsString( 'newspack-ui__notice--warning', $html );
		$this->assertStringContainsString( 'The card for Digital Subscription expires before the next payment.', $html );
		$this->assertStringContainsString( '>Update payment method <span class="screen-reader-text">Digital Subscription</span></a>', $html );
		$this->assertStringContainsString( 'href="https://example.com/my-account"', $html );
	}

	/**
	 * Problems, the kind of alert each makes and what it says.
	 *
	 * @return array[]
	 */
	public function problem_provider(): array {
		return [
			'payment due'                           => [ 'due', 'payment', 'The $250.00 payment for Digital Subscription was due on December 7, 2026. Pay it to restart that subscription.' ],
			'expired card'                          => [ 'expired-card', 'card', 'The card for Digital Subscription has expired.' ],
			'failed monthly donation'               => [ 'failed-donation', 'payment', "We couldn't take your $250.00 monthly donation on December 7, 2026. Pay it to restart your donation." ],
			'failed yearly donation'                => [ 'failed-yearly-donation', 'payment', "We couldn't take your $250.00 yearly donation on December 7, 2026. Pay it to restart your donation." ],
			'failed recurring donation'             => [ 'failed-recurring-donation', 'payment', "We couldn't take your $250.00 recurring donation on December 7, 2026. Pay it to restart your donation." ],
			'monthly donation due'                  => [ 'due-donation', 'payment', 'Your $250.00 monthly donation was due on December 7, 2026. Pay it to restart your donation.' ],
			'yearly donation due'                   => [ 'due-yearly-donation', 'payment', 'Your $250.00 yearly donation was due on December 7, 2026. Pay it to restart your donation.' ],
			'recurring donation due'                => [ 'due-recurring-donation', 'payment', 'Your $250.00 recurring donation was due on December 7, 2026. Pay it to restart your donation.' ],
			'expired card on a donation'            => [ 'expired-donation-card', 'card', 'The card for your monthly donation has expired.' ],
			'expired card on a yearly donation'     => [ 'expired-yearly-donation-card', 'card', 'The card for your yearly donation has expired.' ],
			'expired card on a recurring donation'  => [ 'expired-recurring-donation-card', 'card', 'The card for your recurring donation has expired.' ],
			'expiring card on a donation'           => [ 'expiring-donation-card', 'card', 'The card for your monthly donation expires before the next donation.' ],
			'expiring card on a yearly donation'    => [ 'expiring-yearly-donation-card', 'card', 'The card for your yearly donation expires before the next donation.' ],
			'expiring card on a recurring donation' => [ 'expiring-recurring-donation-card', 'card', 'The card for your recurring donation expires before the next donation.' ],
		];
	}

	/**
	 * Each problem makes one alert of its kind, in its own words.
	 *
	 * @dataProvider problem_provider
	 *
	 * @param string $problem The problem to set up.
	 * @param string $kind    Expected alert kind.
	 * @param string $message Expected message.
	 */
	public function test_each_problem_makes_its_kind_of_alert( string $problem, string $kind, string $message ) {
		$user_id   = $this->sign_in_reader();
		$expired   = (int) gmdate( 'Y' ) - 1;
		$yearly    = [ 'billing_period' => 'year' ];
		$quarterly = [ 'billing_interval' => 3 ];
		match ( $problem ) {
			'due'                           => $this->make_failed_renewal( $user_id, self::DIGITAL, 'pending' ),
			'expired-card'                  => $this->make_expiring_card_subscription( $user_id, self::DIGITAL, $expired ),
			'failed-donation'               => $this->make_failed_renewal( $user_id, self::DONATION_MONTHLY ),
			'failed-yearly-donation'        => $this->make_failed_renewal( $user_id, self::DONATION_MONTHLY, 'failed', $yearly ),
			'failed-recurring-donation'     => $this->make_failed_renewal( $user_id, self::DONATION_MONTHLY, 'failed', $quarterly ),
			'due-donation'                  => $this->make_failed_renewal( $user_id, self::DONATION_MONTHLY, 'pending' ),
			'due-yearly-donation'           => $this->make_failed_renewal( $user_id, self::DONATION_MONTHLY, 'pending', $yearly ),
			'due-recurring-donation'        => $this->make_failed_renewal( $user_id, self::DONATION_MONTHLY, 'pending', $quarterly ),
			'expired-donation-card'         => $this->make_expiring_card_subscription( $user_id, self::DONATION_MONTHLY, $expired ),
			'expired-yearly-donation-card'  => $this->make_expiring_card_subscription( $user_id, self::DONATION_MONTHLY, $expired, $yearly ),
			'expired-recurring-donation-card' => $this->make_expiring_card_subscription( $user_id, self::DONATION_MONTHLY, $expired, $quarterly ),
			'expiring-donation-card'        => $this->make_expiring_card_subscription( $user_id, self::DONATION_MONTHLY ),
			'expiring-yearly-donation-card' => $this->make_expiring_card_subscription( $user_id, self::DONATION_MONTHLY, 0, $yearly ),
			'expiring-recurring-donation-card' => $this->make_expiring_card_subscription( $user_id, self::DONATION_MONTHLY, 0, $quarterly ),
		};

		$alerts = My_Account_Alerts::get_alerts();

		$this->assertCount( 1, $alerts );
		$this->assertSame( $kind, $alerts[0]['kind'] );
		$this->assertSame( $message, $alerts[0]['message'] );
	}

	/**
	 * With two subscriptions, the alert names the one with the problem.
	 */
	public function test_alert_names_the_subscription_with_the_problem() {
		$user_id = $this->sign_in_reader();
		$this->make_subscription( $user_id, self::DIGITAL, 'active' );
		$this->make_failed_renewal(
			$user_id,
			self::PRINT,
			'failed',
			[
				'items' => [
					new WC_Order_Item_Product(
						[
							'product_id' => self::PRINT,
							'name'       => 'News &amp; Views',
						]
					),
				],
			]
		);

		$alerts = My_Account_Alerts::get_alerts();
		$drawer = $this->request_drawer()['alert'];
		$html   = $this->alert_html();

		$this->assertCount( 1, $alerts );
		$this->assertSame( "We couldn't take the $250.00 payment for News & Views on December 7, 2026. Pay it to restart that subscription.", $alerts[0]['message'] );
		$this->assertStringContainsString( 'News & Views', $drawer['message'], 'The drawer fills the message as text, so it gets the name decoded.' );
		$this->assertSame( 'News & Views', $drawer['context'] );
		$this->assertSame( 1, substr_count( $html, 'payment for News &amp; Views on' ) );
		$this->assertStringContainsString( '<span class="screen-reader-text">News &amp; Views</span>', $html );
		$this->assertStringNotContainsString( '&amp;amp;', $html );
	}

	/**
	 * A payment to make leads over a card to update, and the drawer shows only that one.
	 */
	public function test_payment_leads_and_only_one_alert_shows() {
		$user_id = $this->sign_in_reader();
		$this->make_expiring_card_subscription( $user_id, self::DIGITAL );
		$this->make_failed_renewal( $user_id, self::DONATION_MONTHLY );

		$alerts = My_Account_Alerts::get_alerts();
		$html   = $this->alert_html();

		$this->assertSame( [ 'payment', 'card' ], array_column( $alerts, 'kind' ) );
		$this->assertSame( 1, substr_count( $html, 'newspack-my-account__alert' ) );
		$this->assertStringContainsString( 'Pay $250.00', $html );
	}

	/**
	 * No problem, no alert.
	 */
	public function test_nothing_when_payments_are_fine() {
		$user_id = $this->sign_in_reader();
		$this->make_subscription( $user_id, self::DIGITAL, 'active' );

		$this->assertSame( [], My_Account_Alerts::get_alerts() );
		$this->assertSame( '', $this->alert_html() );
		wp_set_current_user( 0 );
		$this->reset_caches();
		$this->assertSame( [], My_Account_Alerts::get_alerts(), 'A signed-out visitor gets none.' );
	}

	/**
	 * A gift recipient or a group member never sees the buyer's payment problems.
	 */
	public function test_only_the_paying_reader_sees_alerts() {
		$buyer     = $this->factory->user->create();
		$recipient = $this->sign_in_reader();
		$failed    = $this->make_failed_renewal( $buyer, self::DIGITAL );
		$card      = $this->make_expiring_card_subscription( $buyer, self::DIGITAL );
		WCS_Gifting::$recipients[ $failed->get_id() ] = $recipient;
		WCS_Gifting::$recipients[ $card->get_id() ]   = $recipient;
		$list_gifts                                   = function ( $subscriptions, $user_id ) use ( $recipient, $failed, $card ) {
			if ( $user_id === $recipient ) {
				$subscriptions[ $failed->get_id() ] = $failed;
				$subscriptions[ $card->get_id() ]   = $card;
			}
			return $subscriptions;
		};
		add_filter( 'wcs_get_users_subscriptions', $list_gifts, 10, 2 );

		$recipient_alerts = My_Account_Alerts::get_alerts();
		wp_set_current_user( $buyer );
		$this->reset_caches();
		$buyer_alerts = My_Account_Alerts::get_alerts();
		remove_filter( 'wcs_get_users_subscriptions', $list_gifts, 10 );

		$this->assertTrue( My_Account_Subscriptions::hides_billing( $failed, $recipient ) );
		$this->assertSame( [], $recipient_alerts );
		$this->assertSame( [ 'payment', 'card' ], array_column( $buyer_alerts, 'kind' ) );
	}

	/**
	 * Turning the setting off hides the alert everywhere. It's on by default.
	 */
	public function test_setting_turns_alerts_off() {
		$user_id = $this->sign_in_reader();
		$this->make_failed_renewal( $user_id, self::DIGITAL );

		$this->assertTrue( My_Account_Alerts::is_enabled(), 'On by default.' );
		$this->assertNotSame( '', $this->alert_html() );

		Reader_Activation::update_setting( My_Account_Alerts::SETTING, false );
		$this->reset_caches();

		$this->assertFalse( My_Account_Alerts::is_enabled() );
		$this->assertSame( [], My_Account_Alerts::get_alerts() );
		$this->assertSame( '', $this->alert_html() );
		$GLOBALS['newspack_test_is_account_page'] = true;
		$this->assertSame( '', $this->page_alert_html( [ 'edit-account' => '' ] ), 'No My Account page leads with one.' );
	}

	/**
	 * The setting is stored as a flag.
	 */
	public function test_setting_is_sanitized_to_a_flag() {
		$this->assertSame( 1, My_Account_Alerts::sanitize( 'yes' ) );
		$this->assertSame( 0, My_Account_Alerts::sanitize( '' ) );
		$this->assertSame( 0, My_Account_Alerts::sanitize( false ) );
	}

	/**
	 * Print the alert a My Account page leads with.
	 *
	 * @param array $query_vars The page's query vars.
	 * @return string
	 */
	private function page_alert_html( array $query_vars ): string {
		global $wp;
		$wp->query_vars = $query_vars;
		$this->reset_caches();
		ob_start();
		My_Account_Alerts::render_page_alert();
		return (string) ob_get_clean();
	}

	/**
	 * Every My Account page leads with the alert, above its title, except a page that
	 * already shows the subscription with its notice, and then the page's urgent notice
	 * steps aside. Off My Account, nothing prints.
	 */
	public function test_page_alert_leads_every_page_but_the_one_that_shows_it() {
		$user_id      = $this->sign_in_reader();
		$subscription = $this->make_failed_renewal( $user_id, self::DIGITAL );
		$GLOBALS['newspack_test_is_account_page'] = true;

		$this->assertSame( 0, has_action( 'woocommerce_account_content', [ My_Account_Alerts::class, 'render_page_alert' ] ) );
		foreach ( [ 'edit-account', 'orders', 'payment-methods', 'newsletters', 'donations' ] as $endpoint ) {
			$this->assertStringContainsString( '>Pay $250.00 <span', $this->page_alert_html( [ $endpoint => '' ] ), $endpoint );
		}
		$this->assertTrue( My_Account_Alerts::page_shows_payment( $subscription ), 'The page notice leaves the payment to the alert.' );

		$this->assertSame( '', $this->page_alert_html( [ 'view-subscription' => (string) $subscription->get_id() ] ) );
		$this->assertFalse( My_Account_Alerts::page_shows_payment( $subscription ) );
		$this->assertSame( '', $this->page_alert_html( [ 'subscriptions' => '' ] ), 'The subscription card carries the notice.' );

		$GLOBALS['newspack_test_is_account_page'] = false;
		$this->assertSame( '', $this->page_alert_html( [ 'edit-account' => '' ] ) );
		$this->assertFalse( My_Account_Alerts::page_shows_payment( $subscription ), 'Off My Account, there is no page alert.' );
	}

	/**
	 * A failed renewal order's own page asks for that payment in its header, so the page
	 * alert leaves it out there and leads with the next one. Any other order's page still
	 * leads with it.
	 */
	public function test_page_alert_leaves_the_payment_to_its_order_page() {
		$user_id      = $this->sign_in_reader();
		$subscription = $this->make_failed_renewal( $user_id, self::DIGITAL );
		$order_id     = My_Account_Subscriptions::get_failed_payment( $subscription, $user_id )['order_id'];
		$GLOBALS['newspack_test_is_account_page'] = true;

		$this->assertSame( '', $this->page_alert_html( [ 'view-order' => (string) $order_id ] ) );
		$this->assertFalse( My_Account_Alerts::page_shows_payment( $subscription ) );

		$this->assertStringContainsString( '>Pay $250.00 <span', $this->page_alert_html( [ 'view-order' => (string) ( $order_id + 1 ) ] ) );
		$this->assertTrue( My_Account_Alerts::page_shows_payment( $subscription ) );

		$this->make_expiring_card_subscription( $user_id, self::DONATION_MONTHLY );
		$this->assertStringContainsString( 'The card for your monthly donation expires before the next donation.', $this->page_alert_html( [ 'view-order' => (string) $order_id ] ), 'The order page leads with the next alert.' );
	}

	/**
	 * When the page already shows the lead alert's subscription, the page leads with the
	 * next alert it doesn't show.
	 */
	public function test_page_alert_falls_through_to_one_the_page_does_not_show() {
		global $wp;
		$user_id = $this->sign_in_reader();
		$failed  = $this->make_failed_renewal( $user_id, self::DIGITAL );
		$expiry  = $this->make_expiring_card_subscription( $user_id, self::DONATION_MONTHLY );
		$GLOBALS['newspack_test_is_account_page'] = true;

		$wp->query_vars = [ 'view-subscription' => (string) $failed->get_id() ];
		$this->reset_caches();
		$alert = My_Account_Alerts::get_page_alert();
		$this->assertSame( 'card', $alert['kind'] );
		$this->assertSame( $expiry->get_id(), $alert['subscription']->get_id() );
		$this->assertStringContainsString( 'The card for your monthly donation expires before the next donation.', $this->page_alert_html( [ 'view-subscription' => (string) $failed->get_id() ] ) );

		$wp->query_vars = [ 'subscriptions' => '' ];
		$this->reset_caches();
		$this->assertSame( 'card', My_Account_Alerts::get_page_alert()['kind'], 'The Subscriptions page has no card for the donation.' );
	}

	/**
	 * A gift the reader bought for someone else, as the giver's Subscriptions list holds it.
	 *
	 * @param int    $giver_id     Giver.
	 * @param int    $recipient_id Recipient.
	 * @param string $order_status Status of the order that pays for it.
	 * @param array  $meta         Gift meta, over the defaults.
	 * @return WC_Subscription
	 */
	private function make_gift( int $giver_id, int $recipient_id, string $order_status = 'pending', array $meta = [] ): WC_Subscription {
		$order = new WC_Order(
			[
				'status'      => $order_status,
				'total'       => 8,
				'currency'    => 'USD',
				'customer_id' => $giver_id,
			]
		);
		$gift  = $this->make_subscription(
			$giver_id,
			self::DIGITAL,
			'pending',
			[
				'parent_order'            => $order,
				'parent_id'               => $order->get_id(),
				'requires_manual_renewal' => false,
				'meta'                    => array_merge(
					[
						Gift_Subscriptions::META_GIFT => '1',
						Gift_Subscriptions::META_RECIPIENT_NAME => 'Ben Carter',
					],
					'processing' === $order_status ? [ Gift_Subscriptions::META_PAID => time() ] : [],
					$meta
				),
			]
		);
		WCS_Gifting::$recipients[ $gift->get_id() ] = $recipient_id;
		Gift_Subscriptions::flush_cache();
		return $gift;
	}

	/**
	 * A gift its giver hasn't paid for raises the payment alert, naming the person it is
	 * for, on every My Account page, including the Subscriptions page, which holds no card
	 * for it.
	 */
	public function test_unpaid_gift_alert_leads_every_page() {
		$giver_id  = $this->sign_in_reader();
		$recipient = $this->factory->user->create();
		$gift      = $this->make_gift( $giver_id, $recipient );
		$GLOBALS['newspack_test_is_account_page'] = true;

		$this->reset_caches();
		$alert = My_Account_Alerts::get_alerts()[0];
		$this->assertSame( 'payment', $alert['kind'] );
		$this->assertSame( 'warning', $alert['type'] );
		$this->assertSame( "Your gift for Ben Carter isn't paid yet. We'll send it once you pay.", $alert['message'] );
		$this->assertSame( 'Pay $8.00', $alert['button']['label'] );
		$this->assertSame( $gift->get_parent()->get_checkout_payment_url(), $alert['button']['url'] );

		foreach ( [ 'edit-account', 'orders', 'subscriptions', 'donations' ] as $endpoint ) {
			$html = $this->page_alert_html( [ $endpoint => '' ] );
			$this->assertStringContainsString( 'newspack-ui__notice--warning', $html, $endpoint );
			$this->assertStringContainsString( 'Your gift for Ben Carter isn&#039;t paid yet.', $html, $endpoint );
			$this->assertStringContainsString( '>Pay $8.00 <span', $html, $endpoint );
		}
		$this->assertStringContainsString( 'isn&#039;t paid yet', $this->page_alert_html( [ 'view-subscription' => (string) $gift->get_id() ] ), 'The gift page asks for no payment of its own.' );
	}

	/**
	 * A gift whose payment failed raises the same alert, with a button to pay again.
	 */
	public function test_failed_gift_payment_alerts_with_pay() {
		$giver_id = $this->sign_in_reader();
		$gift     = $this->make_gift( $giver_id, $this->factory->user->create(), 'failed' );
		$this->reset_caches();

		$alert = My_Account_Alerts::get_alerts()[0];
		$this->assertSame( "Your gift for Ben Carter isn't paid yet. We'll send it once you pay.", $alert['message'] );
		$this->assertSame( $gift->get_parent()->get_checkout_payment_url(), $alert['button']['url'] );
	}

	/**
	 * The alert names the recipient by name, falls back to their email, and shows a name
	 * stored with entities as text.
	 */
	public function test_unpaid_gift_alert_names_the_recipient() {
		$giver_id  = $this->sign_in_reader();
		$recipient = $this->factory->user->create();
		$gift      = $this->make_gift( $giver_id, $recipient, 'pending', [ Gift_Subscriptions::META_RECIPIENT_NAME => 'Ben &amp; Co' ] );
		$this->reset_caches();
		$this->assertStringContainsString( "Your gift for Ben & Co isn't paid yet.", My_Account_Alerts::get_alerts()[0]['message'] );

		$gift->update_meta_data( Gift_Subscriptions::META_RECIPIENT_NAME, '' );
		$gift->update_meta_data( Gift_Subscriptions::META_RECIPIENT_EMAIL, 'ben@yourgroovydomain.com' );
		$this->reset_caches();
		$this->assertStringContainsString( "Your gift for ben@yourgroovydomain.com isn't paid yet.", My_Account_Alerts::get_alerts()[0]['message'] );
	}

	/**
	 * The drawer leads with the gift alert too.
	 */
	public function test_drawer_route_carries_the_unpaid_gift_alert() {
		$giver_id = $this->sign_in_reader();
		$this->use_account_tabs();
		$gift = $this->make_gift( $giver_id, $this->factory->user->create() );

		$alert = $this->request_drawer()['alert'];

		$this->assertSame( 'warning', $alert['type'] );
		$this->assertSame( "Your gift for Ben Carter isn't paid yet. We'll send it once you pay.", $alert['message'] );
		$this->assertSame( 'Pay $8.00', $alert['label'] );
		$this->assertSame( esc_url_raw( $gift->get_parent()->get_checkout_payment_url() ), $alert['url'] );
	}

	/**
	 * A gift that is paid for raises nothing, and the recipient never sees the giver's
	 * alert.
	 */
	public function test_only_an_unpaid_gift_alerts_and_only_its_giver() {
		$giver_id     = $this->factory->user->create();
		$recipient_id = $this->factory->user->create();
		$unpaid       = $this->make_gift( $giver_id, $recipient_id );

		wp_set_current_user( $recipient_id );
		$list_gift = function ( $subscriptions, $user_id ) use ( $recipient_id, $unpaid ) {
			if ( $user_id === $recipient_id ) {
				$subscriptions[ $unpaid->get_id() ] = $unpaid;
			}
			return $subscriptions;
		};
		add_filter( 'wcs_get_users_subscriptions', $list_gift, 10, 2 );
		$this->reset_caches();
		$recipient_alerts = My_Account_Alerts::get_alerts();
		remove_filter( 'wcs_get_users_subscriptions', $list_gift, 10 );
		$this->assertSame( [], $recipient_alerts );

		$paid_giver = $this->sign_in_reader();
		$this->make_gift( $paid_giver, $recipient_id, 'processing' );
		$this->reset_caches();
		$this->assertSame( [], My_Account_Alerts::get_alerts(), 'A paid gift needs nothing.' );
	}

	/**
	 * The giver's gifts are a table of the same kind as the previous donations table: one row
	 * a gift, with the recipient, plan, status badge, date and a View link that names the gift.
	 * An unpaid gift's badge is a warning, like its alert, and the table holds no Pay button.
	 */
	public function test_given_gifts_table() {
		update_option( 'date_format', 'F j, Y' );
		$giver_id = $this->sign_in_reader();
		$gift     = $this->make_gift( $giver_id, $this->factory->user->create(), 'pending', [ Gift_Subscriptions::META_RECIPIENT_NAME => 'Ben &amp; Co' ] );

		ob_start();
		\Newspack\My_Account_Gift_Subscriptions::render_given_section( [ $gift ] );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<h2>Gifts you’ve given</h2>', $html );
		$this->assertStringContainsString( 'woocommerce-orders-table--subscriptions woocommerce-orders-table--gifts', $html );
		preg_match_all( '/<th class="[^"]*">(?:<span class="[^"]*">)?([^<]+)/', $html, $headings );
		$this->assertSame( [ 'Recipient', 'Plan', 'Status', 'Given', 'Gift page' ], array_map( 'trim', $headings[1] ) );
		foreach ( [ 'Recipient', 'Plan', 'Status', 'Given' ] as $label ) {
			$this->assertStringContainsString( 'data-title="' . $label . '"', $html );
		}
		$this->assertStringContainsString( 'Ben &amp; Co', $html );
		$this->assertStringContainsString( 'Product 9302, 1 month', $html );
		$this->assertMatchesRegularExpression( '/<span class="newspack-ui__status newspack-ui__status--warning"><svg.*?<\/svg>Not paid yet<\/span>/s', $html );
		$this->assertMatchesRegularExpression( '/<a href="[^"]+" class="newspack-ui__link">\s*View\s*<span class="screen-reader-text">\s*gift for Ben &amp; Co\s*<\/span>/', $html );
		$this->assertStringNotContainsString( 'Pay ', $html );
		$this->assertStringNotContainsString( 'newspack-ui__button', $html );

		ob_start();
		\Newspack\My_Account_Gift_Subscriptions::render_given_section( [] );
		$this->assertSame( '', (string) ob_get_clean(), 'No gifts, no section.' );
	}

	/**
	 * The received card's Gift badge is an outline badge.
	 */
	public function test_received_gift_badge_is_outline() {
		$giver_id  = $this->factory->user->create();
		$recipient = $this->sign_in_reader();
		$gift      = $this->make_gift( $giver_id, $recipient );

		ob_start();
		\Newspack\My_Account_Gift_Subscriptions::render_received_card( $gift );
		$received = (string) ob_get_clean();
		$this->assertStringContainsString( '<span class="newspack-ui__badge newspack-ui__badge--outline">Gift</span>', $received );
	}

	/**
	 * The sidebar carries no alert and no warning on its menu items.
	 */
	public function test_sidebar_has_no_alert() {
		$user_id = $this->sign_in_reader();
		$this->make_failed_renewal( $user_id, self::DIGITAL );
		$menu = function () {
			return [
				'edit-account'    => 'Account settings',
				'subscriptions'   => 'Subscriptions',
				'customer-logout' => 'Sign out',
			];
		};
		add_filter( 'newspack_test_wc_account_menu_items', $menu );
		$this->reset_caches();

		ob_start();
		include NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/navigation.php';
		$html = ob_get_clean();
		remove_filter( 'newspack_test_wc_account_menu_items', $menu );

		$this->assertMatchesRegularExpression( '#>\s*Subscriptions\s*</a>#', $html );
		$this->assertStringNotContainsString( 'Payment failed', $html );
		$this->assertStringNotContainsString( 'newspack-ui__notice', $html );
	}

	/**
	 * Native account tabs, and an account page for their URLs.
	 *
	 * @return object With a `count` of how many times the tabs were built.
	 */
	private function use_account_tabs() {
		update_option( My_Account::PAGE_ID_OPTION, self::factory()->post->create( [ 'post_type' => 'page' ] ) );
		$builds = (object) [ 'count' => 0 ];
		add_filter(
			'newspack_my_account_tabs',
			function () use ( $builds ) {
				$builds->count++;
				return [
					'edit-account'    => 'Account settings',
					'subscriptions'   => 'Subscriptions',
					'payment-methods' => 'Payment information',
				];
			}
		);
		return $builds;
	}

	/**
	 * Request the drawer's route.
	 *
	 * @return array The response data.
	 */
	private function request_drawer(): array {
		$this->reset_caches();
		return rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/' . NEWSPACK_API_NAMESPACE . My_Account_Drawer::REST_ROUTE ) )->get_data();
	}

	/**
	 * The drawer's route carries the alert, and its pages carry no warning of their own.
	 */
	public function test_drawer_route_carries_the_alert() {
		$user_id = $this->sign_in_reader();
		$this->use_account_tabs();
		$subscription = $this->make_failed_renewal( $user_id, self::DIGITAL );

		$data = $this->request_drawer();

		$this->assertSame(
			[
				'kind'    => 'payment',
				'type'    => 'warning',
				'message' => "We couldn't take the $250.00 payment for Digital Subscription on December 7, 2026. Pay it to restart that subscription.",
				'url'     => esc_url_raw( $subscription->get_last_order( 'all', [ 'renewal' ] )->get_checkout_payment_url() ),
				'label'   => 'Pay $250.00',
				'context' => 'Digital Subscription',
			],
			$data['alert']
		);
		foreach ( $data['items'] as $item ) {
			$this->assertSame( [ 'endpoint', 'label', 'url' ], array_keys( $item ), $item['endpoint'] );
		}
	}

	/**
	 * The drawer's cached alert follows the setting at once, and a reader's card change
	 * rebuilds it.
	 */
	public function test_drawer_cache_follows_the_setting_and_card_changes() {
		$user_id = $this->sign_in_reader();
		$builds  = $this->use_account_tabs();
		$this->make_expiring_card_subscription( $user_id, self::DIGITAL );

		$this->assertSame( 'Update payment method', $this->request_drawer()['alert']['label'] );
		$this->request_drawer();
		$this->assertSame( 1, $builds->count, 'Served from the cache.' );

		Reader_Activation::update_setting( My_Account_Alerts::SETTING, false );
		$off = $this->request_drawer();
		$this->assertNull( $off['alert'] );
		Reader_Activation::update_setting( My_Account_Alerts::SETTING, true );
		$this->assertNotNull( $this->request_drawer()['alert'] );
		$this->assertSame( 3, $builds->count );

		$card = new WC_Payment_Token_CC();
		$card->set_user_id( $user_id );
		foreach ( [ 'woocommerce_new_payment_token', 'woocommerce_payment_token_updated', 'woocommerce_payment_token_deleted', 'woocommerce_payment_token_set_default' ] as $hook ) {
			$this->assertSame( 10, has_action( $hook, [ My_Account_Alerts::class, 'bust_for_token' ] ), $hook );
		}
		My_Account_Alerts::bust_for_token( 1, $card );
		$this->request_drawer();
		$this->assertSame( 4, $builds->count );

		$this->assertSame( 10, has_action( 'woocommerce_subscription_payment_method_updated', [ My_Account_Drawer::class, 'bust_for_owner' ] ) );
	}
}
