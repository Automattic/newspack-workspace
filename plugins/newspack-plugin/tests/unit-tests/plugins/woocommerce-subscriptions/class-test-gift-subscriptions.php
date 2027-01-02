<?php
/**
 * Tests gift subscriptions: one billing period, paid once, started by the recipient.
 *
 * @package Newspack\Tests
 */

use Newspack\Data_Events\Connectors\Contact_Sync_Connector;
use Newspack\Emails;
use Newspack\Gift_Subscriptions;
use Newspack\My_Account_Donations;
use Newspack\My_Account_Gift_Subscriptions;
use Newspack\My_Account_Invoices;
use Newspack\My_Account_Subscriptions;
use Newspack\Reader_Activation;
use Newspack\Reader_Activation\Sync\Contact_Metadata\Engagement;
use Newspack\Reader_Activation\Sync\Contact_Metadata\Subscription as Subscription_Metadata;
use Newspack\Sign_In_Page;
use Newspack\Subscriptions_Tiers;
use Newspack\WooCommerce_Connection;
use Newspack\WooCommerce_My_Account;

require_once NEWSPACK_ABSPATH . 'tests/mocks/wc-mocks.php';
require_once NEWSPACK_ABSPATH . 'tests/mocks/wcs-gifting-mock.php';
require_once NEWSPACK_ABSPATH . 'tests/mocks/wcsg-recipient-management-mock.php';
require_once NEWSPACK_ABSPATH . 'tests/mocks/newsletters-mocks.php';
require_once NEWSPACK_ABSPATH . 'tests/mocks/wc-my-account.php';
require_once NEWSPACK_ABSPATH . 'tests/mocks/payment-tokens-mocks.php';
require_once NEWSPACK_ABSPATH . 'tests/mocks/class-wc-coupon.php';
require_once NEWSPACK_ABSPATH . 'tests/mocks/newspack-network-mocks.php';

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Test file mixes a WooCommerce stub with the test class.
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
 * Gift subscriptions.
 *
 * @group Gift_Subscriptions
 */
class Newspack_Test_Gift_Subscriptions extends WP_UnitTestCase {

	/**
	 * Monthly plan product ID.
	 */
	const MONTHLY = 9701;

	/**
	 * Yearly plan product ID.
	 */
	const YEARLY = 9702;

	/**
	 * The gifting extension's own switch.
	 */
	const EXTENSION_ENABLE_OPTION = 'woocommerce_subscriptions_gifting_enable_gifting';

	/**
	 * The gifting extension's default for plans that don't set their own gifting option.
	 */
	const EXTENSION_DEFAULT_OPTION = 'woocommerce_subscriptions_gifting_default_option';

	/**
	 * Key in the gift email.
	 */
	const KEY = 'gift-key-from-the-email';

	/**
	 * Next mock subscription ID.
	 *
	 * @var int
	 */
	private $next_id = 9800;

	/**
	 * Reader who buys gifts.
	 *
	 * @var int
	 */
	private $giver_id;

	/**
	 * Reader who receives gifts.
	 *
	 * @var int
	 */
	private $recipient_id;

	/**
	 * Published email posts, so Emails::send_email() sends.
	 *
	 * @var int[]
	 */
	private $email_posts = [];

	/**
	 * Set up products, readers and the gift emails.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $products_database, $orders_database;
		$subscriptions_database  = [];
		$products_database       = [];
		$orders_database         = [];
		WCS_Gifting::$recipients = [];
		Gift_Subscriptions::flush_cache();
		reset_phpmailer_instance();

		wc_create_mock_product(
			[
				'id'   => self::MONTHLY,
				'name' => 'Digital access',
				'type' => 'subscription',
			]
		);
		wc_create_mock_product(
			[
				'id'   => self::YEARLY,
				'name' => 'All access',
				'type' => 'subscription',
				'meta' => [ '_subscription_period' => 'year' ],
			]
		);

		$this->giver_id     = self::factory()->user->create(
			[
				'user_email'   => 'maya.chen@yourgroovydomain.com',
				'display_name' => 'Maya Chen',
			]
		);
		$this->recipient_id = self::factory()->user->create(
			[
				'user_email'   => 'sam.okafor@yourgroovydomain.com',
				'display_name' => 'Sam Okafor',
			]
		);

		add_filter( 'newspack_gift_subscriptions_available', '__return_true' );
		add_filter( 'newspack_reader_activation_enabled', '__return_true' );
		add_filter( 'wcs_get_users_subscriptions', [ $this, 'list_gifts_for_recipient' ], 10, 2 );
		Reader_Activation::add_default_reader_metadata( $this->recipient_id );
		Emails::reset_email_configs_cache();
		foreach ( [ Gift_Subscriptions::EMAIL_RECEIVED, Gift_Subscriptions::EMAIL_OPENED, Gift_Subscriptions::EMAIL_ENDING, Gift_Subscriptions::EMAIL_REMINDER ] as $type ) {
			$this->email_posts[] = wp_insert_post(
				[
					'post_type'   => Emails::POST_TYPE,
					'post_status' => 'publish',
					'post_title'  => $type,
					'meta_input'  => [
						Emails::EMAIL_CONFIG_NAME_META => $type,
						\Newspack_Newsletters::EMAIL_HTML_META => '<p>*GIFT_DESCRIPTION*</p>',
					],
				]
			);
		}
	}

	/**
	 * Reset the stores and filters.
	 */
	public function tear_down() {
		global $subscriptions_database;
		$subscriptions_database  = [];
		WCS_Gifting::$recipients = [];
		$GLOBALS['wc_mock_notices'] = [];
		$eraser = new ReflectionProperty( Gift_Subscriptions::class, 'extension_gift_eraser' );
		$eraser->setAccessible( true );
		$eraser->setValue( null, null );
		$customer_eraser = new ReflectionProperty( Gift_Subscriptions::class, 'customer_eraser' );
		$customer_eraser->setAccessible( true );
		$customer_eraser->setValue( null, null );
		Gift_Subscriptions::forget_store_api_order_request( null );
		unset( $GLOBALS['newspack_test_is_account_page'] );
		unset( $_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] ); // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		$_GET  = [];
		$_POST = [];
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] ); // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		wp_set_current_user( 0 );
		remove_filter( 'newspack_gift_subscriptions_available', '__return_true' );
		remove_filter( 'newspack_reader_activation_enabled', '__return_true' );
		remove_filter( 'wcs_get_users_subscriptions', [ $this, 'list_gifts_for_recipient' ], 10 );
		foreach ( $this->email_posts as $post_id ) {
			wp_delete_post( $post_id, true );
		}
		$this->email_posts = [];
		Emails::reset_email_configs_cache();
		delete_option( Gift_Subscriptions::ENABLE_OPTION );
		delete_option( Gift_Subscriptions::OFFER_OPTION );
		unset( $GLOBALS['newspack_test_coupons'] );
		delete_option( self::EXTENSION_ENABLE_OPTION );
		delete_option( self::EXTENSION_DEFAULT_OPTION );
		reset_phpmailer_instance();
		parent::tear_down();
	}

	/**
	 * List each gift under its recipient, as the gifting extension does.
	 *
	 * @param array $subscriptions Subscriptions keyed by ID.
	 * @param int   $user_id       User ID.
	 * @return array
	 */
	public function list_gifts_for_recipient( $subscriptions, $user_id ): array {
		foreach ( WCS_Gifting::$recipients as $subscription_id => $recipient_id ) {
			if ( (int) $recipient_id === (int) $user_id ) {
				$subscriptions[ $subscription_id ] = wcs_get_subscription( $subscription_id );
			}
		}
		return $subscriptions;
	}

	/**
	 * Create a subscription.
	 *
	 * @param array $data Overrides.
	 * @return WC_Subscription
	 */
	private function create_subscription( array $data = [] ): WC_Subscription {
		$product_id = $data['product_id'] ?? self::MONTHLY;
		unset( $data['product_id'] );
		Gift_Subscriptions::flush_cache();
		return wcs_create_subscription(
			array_merge(
				[
					'id'                 => $this->next_id++,
					'customer_id'        => $this->giver_id,
					'status'             => 'pending',
					'billing_period'     => self::YEARLY === $product_id ? 'year' : 'month',
					'billing_interval'   => 1,
					'billing_first_name' => 'Maya',
					'billing_last_name'  => 'Chen',
					'billing_email'      => 'maya.chen@yourgroovydomain.com',
					'items'              => [ new WC_Order_Item_Product( [ 'product_id' => $product_id ] ) ],
				],
				$data
			)
		);
	}

	/**
	 * Create a subscription as checkout does for a gift to Sam.
	 *
	 * @param bool $from_gift_picker Whether it was bought through the gift plan picker.
	 * @return WC_Subscription
	 */
	private function create_checkout_subscription( bool $from_gift_picker ): WC_Subscription {
		return $this->create_subscription(
			[
				'meta'  => [ '_recipient_user_email_address' => 'sam.okafor@yourgroovydomain.com' ],
				'items' => [
					new WC_Order_Item_Product(
						[
							'product_id' => self::MONTHLY,
							'meta'       => $from_gift_picker ? [ Gift_Subscriptions::META_GIFT => '1' ] : [],
						]
					),
				],
			]
		);
	}

	/**
	 * Create a paid gift waiting for the recipient.
	 *
	 * @param array $data Overrides.
	 * @return WC_Subscription
	 */
	private function create_waiting_gift( array $data = [] ): WC_Subscription {
		$order = wc_create_order(
			[
				'status'      => 'processing',
				'customer_id' => $this->giver_id,
				'total'       => 8,
			]
		);
		$gift  = $this->create_subscription(
			array_merge(
				[
					'parent_order' => $order,
					'parent_id'    => $order->get_id(),
					'meta'         => [
						Gift_Subscriptions::META_GIFT   => '1',
						Gift_Subscriptions::META_PAID   => time() - HOUR_IN_SECONDS,
						Gift_Subscriptions::META_RECIPIENT_NAME => 'Sam Okafor',
						'_recipient_user'               => (string) $this->recipient_id,
						'_recipient_user_email_address' => 'sam.okafor@yourgroovydomain.com',
					],
				],
				$data
			)
		);
		WCS_Gifting::$recipients[ $gift->get_id() ] = $this->recipient_id;
		return $gift;
	}

	/**
	 * Give a reader a running subscription of their own, which lets them give one from
	 * My Account.
	 *
	 * @param int    $user_id Reader.
	 * @param string $status  Subscription status.
	 * @return WC_Subscription
	 */
	private function create_own_subscription( int $user_id, string $status = 'active' ): WC_Subscription {
		$subscription = $this->create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => $status,
			]
		);
		My_Account_Donations::reset_cache();
		return $subscription;
	}

	/**
	 * Addresses the last email went to.
	 *
	 * @return string[]
	 */
	private function get_last_email_recipients(): array {
		$mailer = tests_retrieve_phpmailer_instance();
		$sent   = $mailer->get_sent();
		return $sent ? array_map(
			function ( $to ) {
				return $to[0];
			},
			$sent->to
		) : [];
	}

	/**
	 * A gift bought at checkout is set never to renew: manual renewal, no next payment.
	 */
	public function test_checkout_marks_gift_as_never_renewing() {
		Gift_Subscriptions::update_setting( true );
		$subscription = $this->create_checkout_subscription( true );
		$subscription->update_dates( [ 'next_payment' => gmdate( 'Y-m-d H:i:s', strtotime( '+1 month' ) ) ] );

		Gift_Subscriptions::mark_gift( $subscription );

		$this->assertTrue( Gift_Subscriptions::is_gift( $subscription ) );
		$this->assertTrue( $subscription->get_requires_manual_renewal(), 'A gift must never charge the giver automatically.' );
		$this->assertSame( 0, $subscription->get_time( 'next_payment' ), 'A gift has no next payment.' );
	}

	/**
	 * Paying for an order of gifts doesn't activate them; anything else activates as usual.
	 */
	public function test_paid_order_keeps_gifts_pending() {
		$gift = $this->create_waiting_gift();
		$this->assertFalse( Gift_Subscriptions::keep_waiting_gifts_pending( true, 'completed', 'pending', [ $gift ] ) );

		$own = $this->create_subscription();
		$this->assertTrue( Gift_Subscriptions::keep_waiting_gifts_pending( true, 'completed', 'pending', [ $own ] ) );

		$gift->update_meta_data( Gift_Subscriptions::META_OPENED, time() );
		$this->assertTrue( Gift_Subscriptions::keep_waiting_gifts_pending( true, 'completed', 'pending', [ $gift ] ) );
	}

	/**
	 * A started gift still never renews: no next payment, manual renewal, and a fixed end.
	 */
	public function test_started_gift_never_renews() {
		$gift = $this->create_waiting_gift();
		$gift->update_dates( [ 'next_payment' => gmdate( 'Y-m-d H:i:s', strtotime( '+1 month' ) ) ] );

		$this->assertTrue( Gift_Subscriptions::activate( $gift ) );

		$this->assertTrue( $gift->get_requires_manual_renewal() );
		$this->assertSame( 0, $gift->get_time( 'next_payment' ) );
		$this->assertGreaterThan( time(), $gift->get_time( 'end' ) );
		$this->assertSame( [], Gift_Subscriptions::remove_actions( [ 'cancel' => [] ], $gift ), 'Neither reader can cancel or renew a gift.' );
		$this->assertFalse( Gift_Subscriptions::deny_for_gift( true, $gift ), 'A gift can not be renewed early or resubscribed to.' );
	}

	/**
	 * A waiting gift gives no access, to anyone; once started, only the recipient gets it.
	 */
	public function test_access_only_from_activation() {
		$gift = $this->create_waiting_gift();

		$this->assertSame( [], WooCommerce_Connection::get_active_subscriptions_for_user( $this->recipient_id ) );
		$this->assertFalse( Gift_Subscriptions::user_has_access( $this->recipient_id ) );
		$this->assertSame( [], WooCommerce_Connection::get_active_subscriptions_for_user( $this->giver_id ) );

		Gift_Subscriptions::activate( $gift );

		$this->assertSame( [ $gift->get_id() ], WooCommerce_Connection::get_active_subscriptions_for_user( $this->recipient_id ) );
		$this->assertSame( [], WooCommerce_Connection::get_active_subscriptions_for_user( $this->giver_id ), 'The giver never gets access from a gift.' );
	}

	/**
	 * Starting a gift runs one billing period from now.
	 */
	public function test_activation_sets_dates() {
		$monthly = $this->create_waiting_gift();
		$yearly  = $this->create_waiting_gift( [ 'product_id' => self::YEARLY ] );
		$before  = time();

		Gift_Subscriptions::activate( $monthly );
		Gift_Subscriptions::activate( $yearly );

		$this->assertTrue( $monthly->has_status( 'active' ) );
		$this->assertEqualsWithDelta( $before, $monthly->get_time( 'start' ), 5 );
		$this->assertEqualsWithDelta( strtotime( '+1 month', $before ), $monthly->get_time( 'end' ), 5 );
		$this->assertEqualsWithDelta( strtotime( '+1 year', $before ), $yearly->get_time( 'end' ), 5 );
		$this->assertEqualsWithDelta( $before, (int) $monthly->get_meta( Gift_Subscriptions::META_OPENED ), 5 );
		$this->assertFalse( Gift_Subscriptions::is_waiting( $monthly ) );
		$this->assertFalse( Gift_Subscriptions::activate( $monthly ), 'A gift starts once.' );
	}

	/**
	 * A gift never starts on its own, even for a recipient with no other access: not when
	 * they sign in, visit My Account or follow its link signed in. It gives no access and
	 * tells the giver nothing until the recipient starts it.
	 */
	public function test_gift_never_starts_on_its_own() {
		$this->verify_recipient();
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift, true );
		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $gift->get_id() . ':' . self::KEY; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		reset_phpmailer_instance();

		do_action( 'wp_login', 'sam', get_userdata( $this->recipient_id ) );
		wp_set_current_user( $this->recipient_id );
		$this->visit_account_page();
		$this->visit_account_page( [ Gift_Subscriptions::LINK_GIFT_ARG => $gift->get_id() ] );

		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );
		$this->assertSame( [], WooCommerce_Connection::get_active_subscriptions_for_user( $this->recipient_id ) );
		$this->assertSame( [], $this->get_last_email_recipients(), 'The giver hears nothing before the start.' );
		$this->assertSame( [], $this->get_notices() );
	}

	/**
	 * A recipient who already pays keeps their gift waiting until they choose to
	 * start it, and starting it leaves their own subscription alone.
	 */
	public function test_subscribed_recipient_gift_waits_until_started() {
		$next_payment = gmdate( 'Y-m-d H:i:s', strtotime( '+12 days' ) );
		$own          = $this->create_subscription(
			[
				'customer_id' => $this->recipient_id,
				'status'      => 'active',
			]
		);
		$own->update_dates( [ 'next_payment' => $next_payment ] );
		$gift = $this->create_waiting_gift();

		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );
		$this->assertSame( [ $gift->get_id() ], array_map( fn( $s ) => $s->get_id(), Gift_Subscriptions::get_waiting_gifts( $this->recipient_id ) ) );

		$this->assertTrue( Gift_Subscriptions::activate( $gift ), 'Start gift starts it.' );

		$this->assertTrue( $gift->has_status( 'active' ) );
		$this->assertTrue( $own->has_status( 'active' ) );
		$this->assertSame( $next_payment, $own->get_date( 'next_payment' ), 'The recipient keeps their own renewal.' );
	}

	/**
	 * The giver only ever sees a gift waiting to be opened, opened or ended: a suspended
	 * gift reads as opened.
	 */
	public function test_giver_sees_only_sent_active_or_ended() {
		$gift = $this->create_waiting_gift();
		$this->assertSame( 'sent', Gift_Subscriptions::get_giver_state( $gift ) );

		$expected = [
			'active'         => 'active',
			'pending-cancel' => 'active',
			'on-hold'        => 'suspended',
			'expired'        => 'ended',
			'cancelled'      => 'ended',
			'pending'        => 'ended',
		];
		$gift->update_meta_data( Gift_Subscriptions::META_OPENED, time() );
		foreach ( $expected as $status => $state ) {
			$gift->set_status( $status );
			$this->assertSame( $state, Gift_Subscriptions::get_giver_state( $gift ), "Status $status." );
		}

		$labels = array_map( [ Gift_Subscriptions::class, 'get_state_label' ], [ 'sent', 'active', 'ended', 'on-hold', 'expired' ] );
		$this->assertSame( [ 'Unopened', 'Opened', 'Ended', 'Ended', 'Ended' ], $labels );
		$this->assertSame( 'Opened', Gift_Subscriptions::get_state_label( 'suspended' ) );
		$this->assertSame( 'success', Gift_Subscriptions::get_state_modifier( 'suspended' ) );
		$this->assertSame( 'Not started', Gift_Subscriptions::get_state_label( 'sent', false ), 'The recipient didn’t send the gift.' );
	}

	/**
	 * Starting a gift emails the giver, not the recipient.
	 */
	public function test_activation_emails_the_giver() {
		$gift = $this->create_waiting_gift();

		Gift_Subscriptions::activate( $gift );

		$this->assertSame( [ 'maya.chen@yourgroovydomain.com' ], $this->get_last_email_recipients() );
	}

	/**
	 * The gift email goes to the recipient, with a key only it carries.
	 */
	public function test_received_email_goes_to_recipient() {
		$gift = $this->create_waiting_gift();

		$this->assertTrue( Gift_Subscriptions::send_received_email( $gift ) );

		$this->assertSame( [ 'sam.okafor@yourgroovydomain.com' ], $this->get_last_email_recipients() );
		$this->assertNotEmpty( $gift->get_meta( Gift_Subscriptions::META_KEY ) );
	}

	/**
	 * The setting is our own, off by default, and never touches the gifting extension's.
	 */
	public function test_setting_on_and_off() {
		update_option( self::EXTENSION_DEFAULT_OPTION, 'disabled' );
		$this->assertFalse( Gift_Subscriptions::get_setting() );
		$this->assertFalse( Gift_Subscriptions::is_enabled() );
		$this->assertFalse( Reader_Activation::get_setting( Gift_Subscriptions::SETTING ) );

		Reader_Activation::update_setting( Gift_Subscriptions::SETTING, true );

		$this->assertSame( 'yes', get_option( Gift_Subscriptions::ENABLE_OPTION ) );
		$this->assertFalse( get_option( self::EXTENSION_ENABLE_OPTION ), 'The extension’s switch is left alone.' );
		$this->assertSame( 'disabled', get_option( self::EXTENSION_DEFAULT_OPTION ), 'The extension’s default is left alone.' );
		$this->assertTrue( Gift_Subscriptions::is_enabled() );
		$this->assertTrue( Reader_Activation::get_setting( Gift_Subscriptions::SETTING ) );

		update_option( self::EXTENSION_ENABLE_OPTION, 'yes' );
		Reader_Activation::update_setting( Gift_Subscriptions::SETTING, false );

		$this->assertSame( 'no', get_option( Gift_Subscriptions::ENABLE_OPTION ) );
		$this->assertSame( 'yes', get_option( self::EXTENSION_ENABLE_OPTION ), 'Turning ours off leaves the extension as it was.' );
		$this->assertFalse( Gift_Subscriptions::is_enabled() );
	}

	/**
	 * The setting is always on the settings screen, reads as off where the site can't
	 * offer gifts, and can't be turned on there.
	 */
	public function test_setting_stays_off_where_gifts_are_unavailable() {
		remove_filter( 'newspack_gift_subscriptions_available', '__return_true' );
		add_filter( 'newspack_gift_subscriptions_available', '__return_false' );

		$this->assertArrayHasKey( Gift_Subscriptions::SETTING, Reader_Activation::get_settings() );
		$this->assertArrayHasKey( Gift_Subscriptions::DESCRIPTION_SETTING, Reader_Activation::get_settings() );

		Reader_Activation::update_setting( Gift_Subscriptions::SETTING, true );
		$this->assertSame( 'no', get_option( Gift_Subscriptions::ENABLE_OPTION ), 'It can’t be turned on.' );

		update_option( Gift_Subscriptions::ENABLE_OPTION, 'yes' );
		$this->assertFalse( Gift_Subscriptions::is_enabled(), 'Gifting is off where the site can not offer it.' );
		$this->assertFalse( Reader_Activation::get_setting( Gift_Subscriptions::SETTING ) );

		remove_filter( 'newspack_gift_subscriptions_available', '__return_false' );
	}

	/**
	 * The reason gifts can't be offered names the first requirement the site misses.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_unavailable_reason_names_the_first_unmet_requirement() {
		remove_filter( 'newspack_gift_subscriptions_available', '__return_true' );
		$reason = fn() => Gift_Subscriptions::get_unavailable_reason();

		if ( ! function_exists( 'WC' ) ) {
			$this->assertSame( 'Install and activate WooCommerce Subscriptions to offer gifts.', $reason() );
			require_once NEWSPACK_ABSPATH . 'tests/mocks/wc-cart-global-mock.php';
		}

		add_filter( 'newspack_my_account_version', fn() => '0.0.0' );
		$this->assertSame( 'Gifts need Newspack’s My Account pages, and this site uses WooCommerce’s own.', $reason() );
		remove_all_filters( 'newspack_my_account_version' );

		remove_filter( 'newspack_reader_activation_enabled', '__return_true' );
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		$this->assertSame( 'Turn on Audience Management to offer gifts.', $reason() );
		remove_filter( 'newspack_reader_activation_enabled', '__return_false' );
		add_filter( 'newspack_reader_activation_enabled', '__return_true' );

		$this->assertSame( '', $reason() );
		$this->assertTrue( Gift_Subscriptions::is_available() );

		add_filter( 'newspack_gift_subscriptions_available', '__return_false' );
		$this->assertSame( 'Gifts aren’t available on this site.', $reason(), 'A site the filter turns away gets a reason too.' );
		remove_filter( 'newspack_gift_subscriptions_available', '__return_false' );

		require_once NEWSPACK_ABSPATH . 'tests/mocks/wc-memberships-active-mock.php';
		$this->assertSame( 'Gifts aren’t available while WooCommerce Memberships is active.', $reason() );
	}

	/**
	 * While gifts are on, the gifting extension runs and treats plans that follow its
	 * default as giftable, whatever its own settings say. With gifts off, it decides.
	 */
	public function test_gifts_keep_the_extension_on_without_its_settings() {
		update_option( self::EXTENSION_ENABLE_OPTION, 'yes' );
		$this->assertFalse( apply_filters( 'wcsg_enable_gifting', false ), 'With ours off, the extension’s own answer stands.' );
		$this->assertTrue( apply_filters( 'wcsg_enable_gifting', true ) );
		$this->assertFalse( apply_filters( 'wcsg_is_enabled_for_all_products', false ) );
		$this->assertFalse( Gift_Subscriptions::filter_giftable_product( false, wc_get_product( self::MONTHLY ) ) );
		$this->assertTrue( Gift_Subscriptions::filter_giftable_product( true, wc_get_product( self::MONTHLY ) ) );

		add_action( 'woocommerce_after_cart_item_name', 'WCSG_Cart::print_gifting_option_cart', 10 );
		Gift_Subscriptions::hide_extension_gift_options();
		$this->assertSame( 10, has_action( 'woocommerce_after_cart_item_name', 'WCSG_Cart::print_gifting_option_cart' ), 'With ours off, the extension keeps its options.' );
		remove_action( 'woocommerce_after_cart_item_name', 'WCSG_Cart::print_gifting_option_cart', 10 );

		update_option( self::EXTENSION_ENABLE_OPTION, 'no' );
		Gift_Subscriptions::update_setting( true );

		$this->assertTrue( apply_filters( 'wcsg_enable_gifting', false ) );
		$this->assertTrue( apply_filters( 'wcsg_is_enabled_for_all_products', false ) );
		$this->assertTrue( Gift_Subscriptions::is_giftable_product( self::MONTHLY ), 'A plan that follows the default can be given.' );
		$this->assertTrue( Gift_Subscriptions::filter_giftable_product( false, wc_get_product( self::MONTHLY ) ), 'Our answer wins over the extension’s.' );

		wc_create_mock_product(
			[
				'id'   => 9716,
				'type' => 'subscription',
				'meta' => [ '_subscription_gifting' => 'disabled' ],
			]
		);
		$this->assertFalse( Gift_Subscriptions::is_giftable_product( 9716 ), 'A plan that turns gifting off stays out.' );
		$this->assertFalse( Gift_Subscriptions::filter_giftable_product( true, wc_get_product( 9716 ) ) );
	}

	/**
	 * While gifts are on, the gifting extension's switch says it has no effect.
	 */
	public function test_extension_switch_explains_itself_while_gifts_are_on() {
		$settings = [
			[ 'id' => 'woocommerce_subscriptions_gifting' ],
			[
				'id'   => self::EXTENSION_ENABLE_OPTION,
				'type' => 'checkbox',
			],
		];

		$this->assertSame( $settings, Gift_Subscriptions::explain_extension_setting( $settings ) );

		Gift_Subscriptions::update_setting( true );
		$explained = Gift_Subscriptions::explain_extension_setting( $settings );

		$this->assertArrayNotHasKey( 'desc_tip', $explained[0] );
		$this->assertSame( 'Newspack gift subscriptions are on, so this setting is ignored. To use it, turn them off in Audience > My Account.', $explained[1]['desc_tip'] );
	}

	/**
	 * With the setting off, checkout makes no new gifts, but gifts already bought still start.
	 */
	public function test_setting_off_stops_new_gifts_only() {
		$subscription = $this->create_checkout_subscription( true );
		Gift_Subscriptions::mark_gift( $subscription );
		$this->assertFalse( Gift_Subscriptions::is_gift( $subscription ), 'No new gifts while the setting is off.' );

		$gift = $this->create_waiting_gift();
		$this->assertTrue( Gift_Subscriptions::activate( $gift ), 'A gift bought earlier still starts.' );
	}

	/**
	 * What a gift stores for the key emailed to an address.
	 *
	 * @param string $email Address the key was emailed to.
	 * @return string
	 */
	private static function hash_key( string $email = 'sam.okafor@yourgroovydomain.com' ): string {
		return wp_hash( self::KEY . '|' . $email, 'auth', 'sha256' );
	}

	/**
	 * Give a gift the key its email carries.
	 *
	 * @param WC_Subscription $gift          Gift.
	 * @param bool            $created_by_it Whether the gift created the recipient's account.
	 */
	private function email_key( WC_Subscription $gift, bool $created_by_it = false ): void {
		$gift->update_meta_data( Gift_Subscriptions::META_KEY, self::hash_key() );
		if ( $created_by_it ) {
			$gift->update_meta_data( Gift_Subscriptions::META_CREATED_ACCOUNT, $this->recipient_id );
		}
	}

	/**
	 * Mark the recipient's email address verified, as it is once they've signed in by an
	 * emailed link or code.
	 */
	private function verify_recipient(): void {
		update_user_meta( $this->recipient_id, Reader_Activation::EMAIL_VERIFIED, true );
	}

	/**
	 * A wrong key, or one already used, opens nothing and signs no one in.
	 */
	public function test_open_link_with_a_wrong_or_spent_key_does_nothing() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift, true );

		$url = Gift_Subscriptions::open_gift( $gift->get_id(), 'not-the-key' );

		$this->assertStringContainsString( Gift_Subscriptions::NOTICE_QUERY_ARG . '=link-used', $url );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );

		$gift->delete_meta_data( Gift_Subscriptions::META_KEY );
		Gift_Subscriptions::open_gift( $gift->get_id(), self::KEY );

		$this->assertSame( 0, get_current_user_id(), 'A spent key signs no one in.' );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );
	}

	/**
	 * The link never signs in an account that isn't a reader's.
	 */
	public function test_open_link_never_signs_in_a_non_reader() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift, true );
		delete_user_meta( $this->recipient_id, Reader_Activation::READER );
		( new WP_User( $this->recipient_id ) )->set_role( 'editor' );

		Gift_Subscriptions::open_gift( $gift->get_id(), self::KEY );

		$this->assertSame( 0, get_current_user_id() );
		$this->assertSame( self::hash_key(), $gift->get_meta( Gift_Subscriptions::META_KEY ) );
	}

	/**
	 * Someone signed in to another account is refused, stays signed in to it, and
	 * the link keeps working for the recipient.
	 */
	public function test_open_link_refuses_a_different_signed_in_reader() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift, true );
		wp_set_current_user( $this->giver_id );

		$url = Gift_Subscriptions::open_gift( $gift->get_id(), self::KEY );

		$this->assertStringContainsString( Gift_Subscriptions::NOTICE_QUERY_ARG . '=signed-in', $url );
		$this->assertSame( $this->giver_id, get_current_user_id() );
		$this->assertSame( self::hash_key(), $gift->get_meta( Gift_Subscriptions::META_KEY ) );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );
	}

	/**
	 * An account that existed before the gift is sent to sign in, and comes
	 * back to the gift after, asked to confirm the start, without its key in the
	 * address: the key isn't spent and nobody is signed in. With the sign-in
	 * modal turned off, that's on My Account.
	 */
	public function test_open_link_sends_an_existing_account_to_sign_in() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift );
		add_filter( 'newspack_reader_activation_should_render_auth', '__return_false' );

		$url = Gift_Subscriptions::open_gift( $gift->get_id(), self::KEY );
		remove_filter( 'newspack_reader_activation_should_render_auth', '__return_false' );

		$this->assertStringContainsString( Gift_Subscriptions::NOTICE_QUERY_ARG . '=sign-in', $url );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame(
			add_query_arg(
				[
					Gift_Subscriptions::LINK_GIFT_ARG   => $gift->get_id(),
					Gift_Subscriptions::START_QUERY_ARG => $gift->get_id(),
				],
				wc_get_account_endpoint_url( 'subscriptions' )
			),
			rawurldecode( $query['redirect'] ),
			'After signing in, the reader lands on the gift with its "Start gift" confirmation open.'
		);
		$this->assertStringNotContainsString( self::KEY, $url );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertSame( self::hash_key(), $gift->get_meta( Gift_Subscriptions::META_KEY ) );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );
	}

	/**
	 * An account the gift created is signed in and verified, with any password
	 * set on it before then revoked, and the gift the link belongs to starts.
	 */
	public function test_open_link_signs_in_the_account_the_gift_created_and_starts_its_gift() {
		$older = $this->create_waiting_gift();
		$gift  = $this->create_waiting_gift();
		$this->email_key( $gift, true );
		wp_set_password( 'set-before-verification', $this->recipient_id );

		$url = Gift_Subscriptions::open_gift( $gift->get_id(), self::KEY );

		$this->assertSame( $this->recipient_id, get_current_user_id() );
		$this->assertTrue( Reader_Activation::is_reader_verified( get_userdata( $this->recipient_id ) ) );
		$this->assertFalse( wp_check_password( 'set-before-verification', get_userdata( $this->recipient_id )->user_pass, $this->recipient_id ), 'A password set before verification stops working.' );
		$this->assertTrue( $gift->has_status( 'active' ), 'The gift the link belongs to starts.' );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $older ) );
		$this->assertStringContainsString( 'gift=' . $gift->get_id(), $url );
		$this->assertSame( '', (string) $gift->get_meta( Gift_Subscriptions::META_KEY ) );
	}

	/**
	 * Once the account the gift created is used another way, by setting a password or by a
	 * sign-in other than the gift link, the link stops signing it in: it still shows the
	 * gift, and the reader signs in as usual. Signing in through the link doesn't count.
	 */
	public function test_open_link_stops_signing_in_once_the_account_is_used() {
		update_user_meta( $this->recipient_id, Reader_Activation::REGISTRATION_METHOD, Gift_Subscriptions::REGISTRATION_METHOD );
		update_user_meta( $this->recipient_id, Reader_Activation::WITHOUT_PASSWORD, true );

		$first = $this->create_waiting_gift();
		$this->email_key( $first, true );
		Gift_Subscriptions::open_gift( $first->get_id(), self::KEY );
		$this->assertSame( $this->recipient_id, get_current_user_id(), 'The link signs the new account in.' );
		$this->assertEmpty( get_user_meta( $this->recipient_id, Gift_Subscriptions::USER_META_SIGNED_IN, true ), 'Its own sign-in doesn\'t count.' );
		wp_set_current_user( 0 );

		$second = $this->create_waiting_gift();
		$this->email_key( $second, true );
		$user = get_userdata( $this->recipient_id );
		do_action( 'wp_login', $user->user_login, $user );
		wp_set_current_user( 0 );
		$this->assertSame( Gift_Subscriptions::get_sign_in_url( $second ), Gift_Subscriptions::open_gift( $second->get_id(), self::KEY ), 'After another sign-in, the reader signs in as usual.' );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $second ) );

		delete_user_meta( $this->recipient_id, Gift_Subscriptions::USER_META_SIGNED_IN );
		delete_user_meta( $this->recipient_id, Reader_Activation::WITHOUT_PASSWORD );
		$this->assertSame( Gift_Subscriptions::get_sign_in_url( $second ), Gift_Subscriptions::open_gift( $second->get_id(), self::KEY ), 'Once a password is set, the same.' );
		$this->assertSame( 0, get_current_user_id() );
	}

	/**
	 * Removing a gift's personal data erases the recipient's names, email and the note,
	 * the gifting extension's copy of the email included, so the giver's page can't fall
	 * back to it.
	 */
	public function test_personal_data_removal_erases_what_the_giver_entered() {
		$gift = $this->create_waiting_gift();
		$keys = $this->add_entered_recipient_data( $gift );
		$gift->update_meta_data( Gift_Subscriptions::META_SHIPPING, [ 'address_1' => '12 Harbour Road' ] );
		$gift->save();
		$this->assertSame( 'sam.okafor@yourgroovydomain.com', Gift_Subscriptions::get_gift_email( $gift ) );

		do_action( 'woocommerce_privacy_before_remove_subscription_personal_data', $gift );

		foreach ( $keys as $key ) {
			$this->assertSame( '', (string) $gift->get_meta( $key ), $key );
		}
		$this->assertEmpty( $gift->get_meta( Gift_Subscriptions::META_SHIPPING ), 'The typed delivery address goes.' );
		$this->assertSame( '', Gift_Subscriptions::get_gift_email( $gift ) );
		$this->assertSame( '', Gift_Subscriptions::get_recipient_name( $gift ) );
		$this->assertTrue( Gift_Subscriptions::is_gift( $gift ), 'It stays a gift.' );
	}

	/**
	 * A recipient's erasure request clears what their gifts hold about them, found by their
	 * account, by the address the giver entered, or by the gifting extension's copy of it,
	 * while the store's setting for erasing subscription data is on. A gift that can still be
	 * paid for and other people's gifts are left alone; canceled gifts, free ones included, and
	 * gifts whose order is gone, aren't.
	 */
	public function test_recipient_erasure_clears_their_gifts() {
		$this->assertArrayHasKey( 'newspack-gift-subscriptions-recipient', apply_filters( 'wp_privacy_personal_data_erasers', [] ) );

		$by_account = $this->create_waiting_gift();
		$this->add_entered_recipient_data( $by_account );
		$by_entered = $this->create_waiting_gift(
			[
				'meta' => [
					Gift_Subscriptions::META_GIFT => '1',
					Gift_Subscriptions::META_PAID => time(),
					Gift_Subscriptions::META_RECIPIENT_EMAIL => 'sam.okafor@yourgroovydomain.com',
					Gift_Subscriptions::META_RECIPIENT_NAME => 'Sam Okafor',
				],
			]
		);
		$by_extension = $this->create_waiting_gift(
			[
				'meta' => [
					Gift_Subscriptions::META_GIFT   => '1',
					Gift_Subscriptions::META_PAID   => time(),
					'_recipient_user_email_address' => 'sam.okafor@yourgroovydomain.com',
				],
			]
		);
		$other = $this->create_waiting_gift(
			[
				'meta' => [
					Gift_Subscriptions::META_GIFT => '1',
					Gift_Subscriptions::META_PAID => time(),
					Gift_Subscriptions::META_RECIPIENT_EMAIL => 'ada.lowe@yourgroovydomain.com',
					Gift_Subscriptions::META_RECIPIENT_NAME => 'Ada Lowe',
				],
			]
		);

		$unpaid = $this->create_waiting_gift(
			[
				'meta' => [
					Gift_Subscriptions::META_GIFT => '1',
					Gift_Subscriptions::META_RECIPIENT_EMAIL => 'sam.okafor@yourgroovydomain.com',
					Gift_Subscriptions::META_RECIPIENT_NAME => 'Sam Okafor',
				],
			]
		);

		$cancelled = $this->create_waiting_gift(
			[
				'status' => 'cancelled',
				'meta'   => [
					Gift_Subscriptions::META_GIFT => '1',
					Gift_Subscriptions::META_RECIPIENT_EMAIL => 'sam.okafor@yourgroovydomain.com',
					Gift_Subscriptions::META_RECIPIENT_NAME => 'Sam Okafor',
				],
			]
		);
		$free_order   = wc_create_order(
			[
				'status'      => 'processing',
				'customer_id' => $this->giver_id,
				'total'       => 0,
			]
		);
		$refused_free = $this->create_waiting_gift(
			[
				'status'       => 'cancelled',
				'parent_order' => $free_order,
				'parent_id'    => $free_order->get_id(),
				'meta'         => [
					Gift_Subscriptions::META_GIFT   => '1',
					Gift_Subscriptions::META_RECIPIENT_EMAIL => 'sam.okafor@yourgroovydomain.com',
					Gift_Subscriptions::META_RECIPIENT_NAME => 'Sam Okafor',
					'_recipient_user_email_address' => 'sam.okafor@yourgroovydomain.com',
				],
			]
		);

		$orphaned = $this->create_waiting_gift(
			[
				'parent_order' => null,
				'parent_id'    => 0,
				'meta'         => [
					Gift_Subscriptions::META_GIFT => '1',
					Gift_Subscriptions::META_RECIPIENT_EMAIL => 'sam.okafor@yourgroovydomain.com',
					Gift_Subscriptions::META_RECIPIENT_NAME => 'Sam Okafor',
				],
			]
		);

		delete_option( 'woocommerce_erasure_request_removes_subscription_data' );
		$response = Gift_Subscriptions::erase_recipient_data( 'sam.okafor@yourgroovydomain.com' );
		$this->assertFalse( $response['items_removed'] );
		$this->assertTrue( $response['items_retained'] );
		$this->assertSame( 'Sam Okafor', Gift_Subscriptions::get_recipient_name( $by_account ), 'Kept while the store keeps subscription data.' );

		update_option( 'woocommerce_erasure_request_removes_subscription_data', 'yes' );
		$response = Gift_Subscriptions::erase_recipient_data( 'sam.okafor@yourgroovydomain.com' );
		delete_option( 'woocommerce_erasure_request_removes_subscription_data' );

		$this->assertTrue( $response['items_removed'] );
		$this->assertTrue( $response['items_retained'], 'The gift not paid for yet is reported as kept.' );
		$this->assertCount( 7, $response['messages'] );
		foreach ( [ $cancelled, $refused_free, $orphaned ] as $ended ) {
			$this->assertSame( '', Gift_Subscriptions::get_gift_email( wcs_get_subscription( $ended->get_id() ) ), 'A gift that can no longer be paid for is erased.' );
		}
		$this->assertSame( 'sam.okafor@yourgroovydomain.com', Gift_Subscriptions::get_gift_email( wcs_get_subscription( $unpaid->get_id() ) ), 'A gift not paid for yet keeps the address it goes to.' );
		foreach ( [ $by_account, $by_entered, $by_extension ] as $gift ) {
			$gift = wcs_get_subscription( $gift->get_id() );
			$this->assertSame( '', Gift_Subscriptions::get_gift_email( $gift ), (string) $gift->get_id() );
			$this->assertSame( '', Gift_Subscriptions::get_recipient_name( $gift ), (string) $gift->get_id() );
			$this->assertSame( '', (string) $gift->get_meta( Gift_Subscriptions::META_NOTE ) );
			$this->assertTrue( Gift_Subscriptions::is_gift( $gift ), 'It stays a gift.' );
		}
		$this->assertSame( 'Ada Lowe', Gift_Subscriptions::get_recipient_name( wcs_get_subscription( $other->get_id() ) ) );
	}

	/**
	 * The gifting extension's eraser for subscriptions someone received skips gifts, which
	 * it would cancel, and still erases other subscriptions.
	 */
	public function test_extension_eraser_leaves_gifts_alone() {
		$gift  = $this->create_waiting_gift();
		$plain = $this->create_subscription();
		$seen  = [];
		$fake  = function ( $email_address, $page ) use ( $gift, $plain, &$seen ) {
			$response = [
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => [],
				'done'           => true,
			];
			foreach ( [ $gift, $plain ] as $subscription ) {
				$seen[ $subscription->get_id() ] = apply_filters( 'woocommerce_privacy_erase_subscription_personal_data', true, $subscription );
				if ( $seen[ $subscription->get_id() ] ) {
					$response['messages'][]    = sprintf( 'Removed personal data from subscription %s.', $subscription->get_order_number() );
					$response['items_removed'] = true;
				} else {
					$response['messages'][]     = sprintf( 'Personal data within subscription %s has been retained.', $subscription->get_order_number() );
					$response['items_retained'] = true;
				}
			}
			return $response;
		};
		$register = function ( $erasers ) use ( $fake ) {
			$erasers[ Gift_Subscriptions::EXTENSION_ERASER ] = [
				'eraser_friendly_name' => 'Recipient Subscription Data',
				'callback'             => $fake,
			];
			return $erasers;
		};
		add_filter( 'wp_privacy_personal_data_erasers', $register );
		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', [] );
		remove_filter( 'wp_privacy_personal_data_erasers', $register );

		$this->assertSame( [ Gift_Subscriptions::class, 'erase_extension_gift_data' ], $erasers[ Gift_Subscriptions::EXTENSION_ERASER ]['callback'] );
		$response = call_user_func( $erasers[ Gift_Subscriptions::EXTENSION_ERASER ]['callback'], 'sam.okafor@yourgroovydomain.com', 1 );
		$this->assertSame( [ sprintf( 'Removed personal data from subscription %s.', $plain->get_order_number() ) ], $response['messages'], 'The report leaves the gift out.' );
		$this->assertFalse( $response['items_retained'] );

		$this->assertFalse( $seen[ $gift->get_id() ], 'The gift isn’t canceled.' );
		$this->assertTrue( $seen[ $plain->get_id() ], 'Other subscriptions are erased as before.' );
		$this->assertTrue( apply_filters( 'woocommerce_privacy_erase_subscription_personal_data', true, $gift ), 'Only that eraser skips gifts.' );
	}

	/**
	 * Register a stand-in for WooCommerce Subscriptions' eraser for the subscriptions a person
	 * bought, which cancels and blanks what it is let erase, and return the wrapped callback.
	 *
	 * @param WC_Subscription[] $subscriptions What the eraser finds.
	 * @return callable
	 */
	private function wrap_fake_customer_eraser( array $subscriptions ) {
		$fake     = function ( $email_address, $page ) use ( $subscriptions ) {
			$response = [
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => [],
				'done'           => true,
			];
			foreach ( $subscriptions as $subscription ) {
				if ( apply_filters( 'woocommerce_privacy_erase_subscription_personal_data', true, $subscription ) ) {
					$subscription->update_status( 'cancelled' );
					$subscription->set_billing_first_name( 'xxxx' );
					$response['messages'][]    = sprintf( 'Removed personal data from subscription %s.', $subscription->get_order_number() );
					$response['items_removed'] = true;
				} else {
					$response['messages'][]     = sprintf( 'Personal data within subscription %s has been retained.', $subscription->get_order_number() );
					$response['items_retained'] = true;
				}
			}
			return $response;
		};
		$register = function ( $erasers ) use ( $fake ) {
			$erasers[ Gift_Subscriptions::CUSTOMER_ERASER ] = [
				'eraser_friendly_name' => 'Subscriptions Data',
				'callback'             => $fake,
			];
			return $erasers;
		};
		add_filter( 'wp_privacy_personal_data_erasers', $register );
		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', [] );
		remove_filter( 'wp_privacy_personal_data_erasers', $register );
		$this->assertSame( [ Gift_Subscriptions::class, 'erase_customer_subscription_data' ], $erasers[ Gift_Subscriptions::CUSTOMER_ERASER ]['callback'] );
		return $erasers[ Gift_Subscriptions::CUSTOMER_ERASER ]['callback'];
	}

	/**
	 * A giver's erasure request leaves the gifts they bought running: their own details come
	 * off the gift and the note goes, the recipient's stay on an unopened gift, and a plain
	 * subscription of theirs is erased as before.
	 */
	public function test_giver_erasure_keeps_the_gift_and_erases_the_giver() {
		$gift = $this->create_waiting_gift(
			[
				'billing_first_name'  => 'Maya',
				'billing_last_name'   => 'Chen',
				'billing_email'       => 'maya.chen@yourgroovydomain.com',
				'shipping_city'       => 'Leeds',
				'shipping_last_name'  => 'Chen',
				'customer_ip_address' => '203.0.113.7',
				'customer_user_agent' => 'Mozilla/5.0',
			]
		);
		$gift->update_status( 'active' );
		$this->add_entered_recipient_data( $gift );
		$plain = $this->create_subscription( [ 'billing_first_name' => 'Maya' ] );
		$plain->update_status( 'active' );

		$callback = $this->wrap_fake_customer_eraser( [ $gift, $plain ] );
		$response = call_user_func( $callback, 'maya.chen@yourgroovydomain.com', 1 );

		$this->assertTrue( $gift->has_status( 'active' ), 'The gift isn’t canceled.' );
		$this->assertSame( '', $gift->get_billing_first_name() );
		$this->assertSame( '', $gift->get_billing_email() );
		$this->assertSame( 0, (int) $gift->get_customer_id() );
		$this->assertSame( '', $gift->get_shipping_city() );
		$this->assertSame( '', $gift->get_shipping_last_name() );
		$this->assertSame( '', $gift->get_customer_ip_address() );
		$this->assertSame( '', $gift->get_customer_user_agent() );
		$this->assertSame( '', (string) $gift->get_meta( Gift_Subscriptions::META_NOTE ), 'The giver’s note goes.' );
		$this->assertSame( 'Sam Okafor', Gift_Subscriptions::get_recipient_name( $gift ), 'The recipient’s details stay.' );
		$this->assertSame( 'sam.okafor@yourgroovydomain.com', Gift_Subscriptions::get_gift_email( $gift ) );
		$this->assertSame( 'someone', Gift_Subscriptions::get_giver_name( $gift ), 'The recipient no longer sees the giver’s name.' );
		$this->assertTrue( Gift_Subscriptions::is_gift( $gift ) );

		$this->assertTrue( $plain->has_status( 'cancelled' ), 'Other subscriptions are erased as before.' );
		$this->assertSame( 'xxxx', $plain->get_billing_first_name() );

		$this->assertTrue( $response['items_removed'] );
		$this->assertFalse( $response['items_retained'] );
		$this->assertContains( sprintf( 'Removed personal data from subscription %s.', $plain->get_order_number() ), $response['messages'] );
		$this->assertNotContains( sprintf( 'Removed personal data from subscription %s.', $gift->get_order_number() ), $response['messages'], 'No line claims the gift was ended.' );
		$this->assertNotContains( sprintf( 'Personal data within subscription %s has been retained.', $gift->get_order_number() ), $response['messages'], 'No line contradicts the removal.' );
		$this->assertContains( sprintf( 'Removed the giver’s personal data from gift subscription %s. The gift keeps running.', $gift->get_order_number() ), $response['messages'] );
	}

	/**
	 * With the store's setting off, a giver's erasure request keeps everything, as
	 * WooCommerce Subscriptions reports it.
	 */
	public function test_giver_erasure_with_the_setting_off_keeps_the_gift_as_is() {
		$gift = $this->create_waiting_gift( [ 'billing_first_name' => 'Maya' ] );
		$gift->update_status( 'active' );
		$this->add_entered_recipient_data( $gift );
		$off = function ( $erase ) {
			return false;
		};
		add_filter( 'woocommerce_privacy_erase_subscription_personal_data', $off, 10, 2 );
		$response = call_user_func( $this->wrap_fake_customer_eraser( [ $gift ] ), 'maya.chen@yourgroovydomain.com', 1 );
		remove_filter( 'woocommerce_privacy_erase_subscription_personal_data', $off, 10 );

		$this->assertSame( 'Maya', $gift->get_billing_first_name() );
		$this->assertSame( 'Enjoy!', $gift->get_meta( Gift_Subscriptions::META_NOTE ) );
		$this->assertTrue( $gift->has_status( 'active' ) );
		$this->assertTrue( $response['items_retained'] );
		$this->assertFalse( $response['items_removed'] );
	}

	/**
	 * Opening a gift whose giver was erased still fires the subscription event, so the
	 * recipient's access, sync and deals follow, but without a buyer to report: no user and
	 * no email.
	 */
	public function test_erased_giver_gift_still_fires_its_event_without_the_buyer() {
		$events  = [];
		$capture = function ( $action_name, $timestamp, $data ) use ( &$events ) {
			$events[ $action_name ][] = $data;
		};
		add_action( 'newspack_data_event_dispatch', $capture, 10, 3 );

		$kept = $this->create_waiting_gift( [ 'billing_email' => 'maya.chen@yourgroovydomain.com' ] );
		$kept->add_product( new WC_Product( [ 'id' => 5001 ] ) );
		do_action( 'woocommerce_subscription_status_updated', $kept, 'active', 'pending' );
		$this->assertSame( $this->giver_id, $events['product_subscription_changed'][0]['user_id'], 'A gift with a buyer reports them.' );

		$events = [];
		$erased = $this->create_waiting_gift( [ 'billing_email' => 'maya.chen@yourgroovydomain.com' ] );
		$erased->add_product( new WC_Product( [ 'id' => 5001 ] ) );
		Gift_Subscriptions::erase_giver_data( $erased );
		do_action( 'woocommerce_subscription_status_updated', $erased, 'active', 'pending' );
		remove_action( 'newspack_data_event_dispatch', $capture, 10 );

		$this->assertCount( 1, $events['product_subscription_changed'] ?? [] );
		$data = $events['product_subscription_changed'][0];
		$this->assertSame( 0, $data['user_id'] );
		$this->assertSame( '', $data['email'] );
		$this->assertSame( $erased->get_id(), $data['subscription_id'] );
		$this->assertSame( $this->recipient_id, \Newspack\WooCommerce_Subscriptions::get_subscription_readers( $erased->get_id() )['recipient'], 'The recipient is still reached.' );
	}

	/**
	 * Fill in what a giver enters about the recipient.
	 *
	 * @param WC_Subscription $gift Gift.
	 * @return string[] The keys set.
	 */
	private function add_entered_recipient_data( WC_Subscription $gift ): array {
		$values = [
			Gift_Subscriptions::META_RECIPIENT_FIRST => 'Sam',
			Gift_Subscriptions::META_RECIPIENT_LAST  => 'Okafor',
			Gift_Subscriptions::META_RECIPIENT_NAME  => 'Sam Okafor',
			Gift_Subscriptions::META_RECIPIENT_EMAIL => 'sam.okafor@yourgroovydomain.com',
			Gift_Subscriptions::META_NOTE            => 'Enjoy!',
			'_recipient_user_email_address'          => 'sam.okafor@yourgroovydomain.com',
		];
		foreach ( $values as $key => $value ) {
			$gift->update_meta_data( $key, $value );
		}
		$gift->save();
		return array_keys( $values );
	}

	/**
	 * An account the gift created that can't use magic links is sent to sign in.
	 */
	public function test_open_link_respects_magic_link_opt_out() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift, true );
		add_filter( 'newspack_can_magic_link', '__return_false' );

		$url = Gift_Subscriptions::open_gift( $gift->get_id(), self::KEY );
		remove_filter( 'newspack_can_magic_link', '__return_false' );

		$this->assertSame( Gift_Subscriptions::get_sign_in_url( $gift ), $url );
		$this->assertSame( 0, get_current_user_id() );
	}

	/**
	 * Where the sign-in modal is available, an account that existed before the gift signs
	 * in through it on the homepage, and comes back to the gift asked to confirm the start.
	 * The key stays out of the address, isn't spent, and nobody is signed in.
	 */
	public function test_open_link_sends_an_existing_account_to_the_sign_in_modal() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift );

		$url = Gift_Subscriptions::open_gift( $gift->get_id(), self::KEY );

		$this->assertSame( home_url( '/' ), strtok( $url, '?' ) );
		$this->assertSame( 'signin_modal', wp_parse_url( $url, PHP_URL_FRAGMENT ) );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( [ 'redirect' ], array_keys( $query ) );
		$this->assertSame( $this->get_start_url( $gift ), rawurldecode( $query['redirect'] ) );
		$this->assertStringNotContainsString( self::KEY, $url );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertSame( self::hash_key(), $gift->get_meta( Gift_Subscriptions::META_KEY ) );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );
	}

	/**
	 * With sign-in on its own page, the link leads there instead, and then to the gift.
	 */
	public function test_open_link_sends_an_existing_account_to_the_sign_in_page() {
		Reader_Activation::update_setting( 'enabled', true );
		Reader_Activation::update_setting( 'sign_in_display', 'page' );
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift );

		$url = Gift_Subscriptions::open_gift( $gift->get_id(), self::KEY );
		Reader_Activation::update_setting( 'sign_in_display', 'modal' );

		$this->assertSame( Sign_In_Page::get_url( $this->get_start_url( $gift ) ), $url );
		$this->assertStringNotContainsString( 'signin_modal', $url );
		$this->assertStringNotContainsString( self::KEY, $url );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );
	}

	/**
	 * Address of the gift with its "Start gift" confirmation open.
	 *
	 * @param WC_Subscription $gift Gift.
	 * @return string
	 */
	private function get_start_url( WC_Subscription $gift ): string {
		return add_query_arg(
			[
				Gift_Subscriptions::LINK_GIFT_ARG   => $gift->get_id(),
				Gift_Subscriptions::START_QUERY_ARG => $gift->get_id(),
			],
			wc_get_account_endpoint_url( 'subscriptions' )
		);
	}

	/**
	 * A gift whose plan was unpublished after it was bought still starts, and
	 * only that gift gets the exemption.
	 */
	public function test_gift_starts_after_its_plan_is_unpublished() {
		wc_create_mock_product(
			[
				'id'     => self::MONTHLY,
				'name'   => 'Digital access',
				'type'   => 'subscription',
				'status' => 'draft',
			]
		);
		$gift  = $this->create_waiting_gift();
		$other = $this->create_subscription( [ 'customer_id' => $this->recipient_id ] );
		$this->email_key( $gift );

		$this->assertTrue( Gift_Subscriptions::activate( $gift ) );

		$this->assertTrue( $gift->has_status( 'active' ) );
		$this->assertFalse( $other->can_be_updated_to( 'active' ), 'Other subscriptions of the plan still can not start.' );
	}

	/**
	 * A start that fails keeps the gift waiting with its dates and its link.
	 */
	public function test_failed_start_leaves_the_gift_as_it_was() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift );
		$start = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		$gift->update_dates( [ 'start' => $start ] );
		$checks           = 0;
		$refuse_on_update = function ( $can ) use ( &$checks ) {
			return 1 === ++$checks ? $can : false;
		};
		add_filter( 'woocommerce_can_subscription_be_updated_to_active', $refuse_on_update, 20 );

		$started = Gift_Subscriptions::activate( $gift );
		remove_filter( 'woocommerce_can_subscription_be_updated_to_active', $refuse_on_update, 20 );

		$this->assertFalse( $started );

		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );
		$this->assertSame( $start, $gift->get_date( 'start' ) );
		$this->assertSame( 0, $gift->get_date( 'end' ) );
		$this->assertSame( self::hash_key(), $gift->get_meta( Gift_Subscriptions::META_KEY ), 'The link still works.' );
	}

	/**
	 * A gift whose order was refunded can't be opened, and its giver sees it ended.
	 */
	public function test_refunded_gift_can_not_be_opened() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift, true );
		$gift->get_parent()->data['status'] = 'refunded';

		$this->assertFalse( Gift_Subscriptions::is_waiting( $gift ) );
		$this->assertStringContainsString( Gift_Subscriptions::NOTICE_QUERY_ARG . '=link-used', Gift_Subscriptions::open_gift( $gift->get_id(), self::KEY ) );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertFalse( Gift_Subscriptions::activate( $gift ) );
		$this->assertSame( 'ended', Gift_Subscriptions::get_giver_state( $gift ) );
	}

	/**
	 * A gift made with the gifting extension's own checkbox keeps renewing:
	 * only the gift plan picker sells one-period gifts.
	 */
	public function test_gifting_checkbox_keeps_its_recurring_gift() {
		Gift_Subscriptions::update_setting( true );
		$subscription = $this->create_checkout_subscription( false );

		Gift_Subscriptions::mark_gift( $subscription );

		$this->assertFalse( Gift_Subscriptions::is_gift( $subscription ) );
		$this->assertFalse( $subscription->get_requires_manual_renewal() );
	}

	/**
	 * A gift made active without being opened, by an admin for example, still
	 * runs one billing period from now with no renewal.
	 */
	public function test_gift_activated_elsewhere_runs_one_period() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift );
		$gift->update_dates( [ 'next_payment' => gmdate( 'Y-m-d H:i:s', strtotime( '+1 month' ) ) ] );
		$before = time();

		$gift->update_status( 'active' );

		$this->assertSame( 0, $gift->get_time( 'next_payment' ) );
		$this->assertEqualsWithDelta( strtotime( '+1 month', $before ), $gift->get_time( 'end' ), 5 );
		$this->assertTrue( $gift->get_requires_manual_renewal() );
		$this->assertSame( '', (string) $gift->get_meta( Gift_Subscriptions::META_KEY ), 'The gift link stops working once the gift runs.' );
	}

	/**
	 * A plan can be given only when nothing about it changes what one payment
	 * buys, and the gifting extension lets readers give it.
	 */
	public function test_limited_plans_and_plans_with_gifting_off_are_not_giftable() {
		Gift_Subscriptions::update_setting( true );
		$this->assertTrue( Gift_Subscriptions::is_giftable_product( self::MONTHLY ) );

		wc_create_mock_product(
			[
				'id'   => 9703,
				'type' => 'subscription',
				'meta' => [ '_subscription_limit' => 'active' ],
			]
		);
		wc_create_mock_product(
			[
				'id'   => 9704,
				'type' => 'subscription',
				'meta' => [ '_subscription_gifting' => 'disabled' ],
			]
		);

		$this->assertFalse( Gift_Subscriptions::is_giftable_product( 9703 ), 'A limit would block the recipient, or the giver, from subscribing.' );
		$this->assertFalse( Gift_Subscriptions::is_giftable_product( 9704 ) );
	}

	/**
	 * While gifts are on, no donation gets the gifting extension's checkbox, even one
	 * that turns gifting on for itself. With gifts off, the extension decides.
	 */
	public function test_donations_get_no_gift_checkbox_while_gifts_are_on() {
		Gift_Subscriptions::update_setting( true );
		$donation = wc_create_mock_product(
			[
				'id'   => 9705,
				'type' => 'subscription',
			]
		);
		$opted_in = wc_create_mock_product(
			[
				'id'   => 9706,
				'type' => 'subscription',
				'meta' => [ '_subscription_gifting' => 'enabled' ],
			]
		);
		update_post_meta( 9705, \Newspack\WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		update_post_meta( 9706, \Newspack\WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );

		$this->assertFalse( Gift_Subscriptions::filter_giftable_product( true, $donation ) );
		$this->assertFalse( Gift_Subscriptions::filter_giftable_product( true, $opted_in ) );

		Gift_Subscriptions::update_setting( false );
		$this->assertTrue( Gift_Subscriptions::filter_giftable_product( true, $opted_in ), 'With gifts off, the extension decides.' );

		delete_post_meta( 9705, \Newspack\WooCommerce_Products::DONATION_FLAG_META_KEY );
		delete_post_meta( 9706, \Newspack\WooCommerce_Products::DONATION_FLAG_META_KEY );
	}

	/**
	 * Notices added this request.
	 *
	 * @return string[] Notice types keyed by notice.
	 */
	private function get_notices(): array {
		return array_column( $GLOBALS['wc_mock_notices'] ?? [], 'type', 'notice' );
	}

	/**
	 * Only the giver can resend the gift email, and not again within minutes.
	 */
	public function test_only_the_giver_can_resend_and_not_too_often() {
		$gift = $this->create_waiting_gift();
		$gift->update_meta_data( Gift_Subscriptions::META_EMAIL_SENT, time() - Gift_Subscriptions::RESEND_INTERVAL - 1 );

		$this->assertFalse( Gift_Subscriptions::resend_email( $gift, $this->recipient_id ) );
		$this->assertSame( [], $this->get_last_email_recipients() );

		$this->assertTrue( Gift_Subscriptions::resend_email( $gift, $this->giver_id ) );
		$this->assertSame( [ 'sam.okafor@yourgroovydomain.com' ], $this->get_last_email_recipients() );
		$this->assertSame( 1, (int) $gift->get_meta( Gift_Subscriptions::META_RESENDS ) );

		$this->assertFalse( Gift_Subscriptions::resend_email( $gift, $this->giver_id ), 'Not within minutes of the last email.' );
		$this->assertSame( 1, (int) $gift->get_meta( Gift_Subscriptions::META_RESENDS ) );
	}

	/**
	 * The giver can resend only a few times; after that they're told how the
	 * recipient can find the gift.
	 */
	public function test_resends_stop_at_the_limit() {
		$gift = $this->create_waiting_gift();
		$gift->update_meta_data( Gift_Subscriptions::META_RESENDS, Gift_Subscriptions::RESEND_LIMIT );

		$this->assertFalse( Gift_Subscriptions::can_resend( $gift ) );
		$this->assertFalse( Gift_Subscriptions::resend_email( $gift, $this->giver_id ) );
		$this->assertSame( [], $this->get_last_email_recipients() );
		$this->assertSame( 'notice', $this->get_notices()[ Gift_Subscriptions::get_resend_limit_text( $gift ) ] ?? '' );
	}

	/**
	 * When the email fails to send, the link sent before keeps working and the
	 * giver is told.
	 */
	public function test_failed_send_keeps_the_earlier_link() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift );
		wp_update_post(
			[
				'ID'          => $this->email_posts[0],
				'post_status' => 'draft',
			]
		);

		$this->assertFalse( Gift_Subscriptions::resend_email( $gift, $this->giver_id ) );

		$this->assertSame( self::hash_key(), $gift->get_meta( Gift_Subscriptions::META_KEY ) );
		$this->assertSame( '', (string) $gift->get_meta( Gift_Subscriptions::META_EMAIL_SENT ) );
		$this->assertContains( 'error', $this->get_notices() );
	}

	/**
	 * Only the recipient can start a waiting gift.
	 */
	public function test_only_the_recipient_can_start_a_gift() {
		$this->verify_recipient();
		$gift     = $this->create_waiting_gift();
		$stranger = self::factory()->user->create();

		$this->assertFalse( Gift_Subscriptions::start_gift( $gift, $this->giver_id ) );
		$this->assertFalse( Gift_Subscriptions::start_gift( $gift, $stranger ) );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );

		$this->assertTrue( Gift_Subscriptions::start_gift( $gift, $this->recipient_id ) );
		$this->assertTrue( $gift->has_status( 'active' ) );
	}

	/**
	 * A gift whose order cost nothing, through a coupon, goes through like a paid one: its
	 * recipient gets the gift email.
	 */
	public function test_free_gift_goes_through() {
		$order = wc_create_order(
			[
				'status'      => 'processing',
				'customer_id' => $this->giver_id,
				'total'       => 0,
			]
		);
		$gift  = $this->create_subscription(
			[
				'parent_order' => $order,
				'parent_id'    => $order->get_id(),
				'meta'         => [
					Gift_Subscriptions::META_GIFT   => '1',
					'_recipient_user'               => (string) $this->recipient_id,
					'_recipient_user_email_address' => 'sam.okafor@yourgroovydomain.com',
				],
			]
		);
		WCS_Gifting::$recipients[ $gift->get_id() ] = $this->recipient_id;

		Gift_Subscriptions::prepare_paid_gifts( $order->get_id() );
		Gift_Subscriptions::send_paid_gift_emails( $order->get_id() );

		$this->assertTrue( $gift->has_status( 'pending' ) );
		$this->assertNotEmpty( $gift->get_meta( Gift_Subscriptions::META_PAID ) );
		$this->assertSame( 'sent', Gift_Subscriptions::get_giver_state( $gift ) );
		$this->assertSame( [ 'sam.okafor@yourgroovydomain.com' ], $this->get_last_email_recipients() );
	}

	/**
	 * The account made for a gift's recipient isn't announced as the buyer's
	 * checkout registration.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_recipient_account_is_not_the_checkout_registration() {
		if ( ! function_exists( 'wc_create_new_customer' ) ) {
			/**
			 * Stand-in for WooCommerce's customer creation, isolated to this process.
			 *
			 * @param string $email    Email.
			 * @param string $username Username.
			 * @param string $password Password.
			 * @param array  $args     User data.
			 * @return int|WP_Error
			 */
			function wc_create_new_customer( $email, $username = '', $password = '', $args = [] ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce function, isolated to a separate test process.
				$user_id = wp_insert_user(
					[
						'user_login' => $username ? $username : $email,
						'user_email' => $email,
						'user_pass'  => $password ? $password : wp_generate_password(),
					]
				);
				if ( ! is_wp_error( $user_id ) ) {
					do_action( 'woocommerce_created_customer', $user_id, $args, false );
				}
				return $user_id;
			}
		}
		$checkout = new ReflectionProperty( \Newspack\Data_Events\Woo_User_Registration::class, 'processing_checkout' );
		$checkout->setAccessible( true );
		$checkout->setValue( null, true );

		$user_id = Gift_Subscriptions::create_recipient_account( 'new.reader@example.test' );

		$this->assertGreaterThan( 0, $user_id );
		$this->assertSame( '', get_userdata( $user_id )->first_name, 'The account gets no name until its owner opens the gift.' );
		$this->assertSame( 0, did_action( 'newspack_registered_reader_via_woo' ) );
		$this->assertSame( 0, did_action( 'newspack_registered_reader' ), 'It is announced once the gift reaches its recipient.' );
		$this->assertSame( '1', get_user_meta( $user_id, Gift_Subscriptions::USER_META_UNANNOUNCED, true ) );
		$this->assertSame( Gift_Subscriptions::REGISTRATION_METHOD, get_user_meta( $user_id, \Newspack\Reader_Activation::REGISTRATION_METHOD, true ) );
		$this->assertSame( 1, has_action( 'woocommerce_created_customer', [ \Newspack\Data_Events\Woo_User_Registration::class, 'created_customer' ] ), 'The buyer’s own account is still claimed.' );
	}

	/**
	 * The giver sees the address they sent the gift to, even after the
	 * recipient changes their account's address.
	 */
	public function test_giver_sees_the_address_they_entered() {
		Gift_Subscriptions::update_setting( true );
		$subscription = $this->create_checkout_subscription( true );
		Gift_Subscriptions::mark_gift( $subscription );

		WCS_Gifting::$recipients[ $subscription->get_id() ] = $this->recipient_id;
		wp_update_user(
			[
				'ID'         => $this->recipient_id,
				'user_email' => 'sam.private@example.test',
			]
		);

		$this->assertSame( 'sam.okafor@yourgroovydomain.com', Gift_Subscriptions::get_gift_email( $subscription ) );
		$this->assertSame( 'sam.private@example.test', Gift_Subscriptions::get_recipient_email( $subscription ), 'The gift email still reaches the account.' );
	}

	/**
	 * Load the Subscriptions page of My Account with a query string.
	 *
	 * @param array $query Query arguments.
	 */
	private function visit_account_page( array $query = [] ): void {
		$GLOBALS['newspack_test_is_account_page'] = true;
		$_GET                                     = $query;
		Gift_Subscriptions::process_account_requests();
	}

	/**
	 * A recipient who follows the gift link signed in finds the gift waiting for them to
	 * start it.
	 */
	public function test_link_visit_leaves_the_gift_waiting() {
		$gift = $this->create_waiting_gift();
		wp_set_current_user( $this->recipient_id );

		$this->visit_account_page( [ Gift_Subscriptions::LINK_GIFT_ARG => $gift->get_id() ] );

		$this->assertTrue( wcs_get_subscription( $gift->get_id() )->has_status( 'pending' ) );
		$this->assertSame( [ $gift->get_id() ], array_map( fn( $s ) => $s->get_id(), Gift_Subscriptions::get_waiting_gifts( $this->recipient_id ) ) );
	}

	/**
	 * A gift marked at checkout shows among its giver's gifts on the same
	 * request, even after they were looked up before it was marked.
	 */
	public function test_marked_gift_shows_among_given_gifts_at_once() {
		Gift_Subscriptions::update_setting( true );
		$subscription = $this->create_checkout_subscription( true );
		$this->assertSame( [], Gift_Subscriptions::get_given_gifts( $this->giver_id ) );

		Gift_Subscriptions::mark_gift( $subscription );

		$this->assertCount( 1, Gift_Subscriptions::get_given_gifts( $this->giver_id ) );
	}

	/**
	 * A gift an admin makes active no longer shows as waiting on the same
	 * request. Swapping the stored gift for a copy stands in for WooCommerce
	 * Subscriptions loading a new object on each lookup.
	 */
	public function test_gift_started_by_an_admin_stops_waiting_at_once() {
		global $subscriptions_database;
		$gift = $this->create_waiting_gift();
		$this->assertCount( 1, Gift_Subscriptions::get_waiting_gifts( $this->recipient_id ) );
		$subscriptions_database[ $gift->get_id() ] = clone $gift;

		Gift_Subscriptions::start_unopened_gift( wcs_get_subscription( $gift->get_id() ) );

		$this->assertSame( [], Gift_Subscriptions::get_waiting_gifts( $this->recipient_id ) );
	}

	/**
	 * A plan picked as a gift becomes a gift only when the variation picked
	 * can be given, whatever its parent allows.
	 */
	public function test_gift_cart_item_follows_the_variation_picked() {
		Gift_Subscriptions::update_setting( true );
		wc_create_mock_product(
			[
				'id'        => 9707,
				'type'      => 'subscription_variation',
				'parent_id' => self::MONTHLY,
				'meta'      => [ '_subscription_gifting' => 'disabled' ],
			]
		);
		wc_create_mock_product(
			[
				'id'        => 9708,
				'type'      => 'subscription_variation',
				'parent_id' => self::MONTHLY,
			]
		);
		$_GET[ Gift_Subscriptions::CART_ITEM_KEY ] = '1';

		$this->assertArrayNotHasKey( Gift_Subscriptions::CART_ITEM_KEY, Gift_Subscriptions::add_cart_item_data( [], self::MONTHLY, 9707 ) );
		$this->assertArrayHasKey( Gift_Subscriptions::CART_ITEM_KEY, Gift_Subscriptions::add_cart_item_data( [], self::MONTHLY, 9708 ) );

		$_GET = [];
		$this->assertArrayNotHasKey( Gift_Subscriptions::CART_ITEM_KEY, Gift_Subscriptions::add_cart_item_data( [], self::MONTHLY, 9708 ), 'Only the gift plan picker marks a gift.' );
	}

	/**
	 * A plan with no gifting option of its own can be given while gifts are on, even
	 * where the gifting extension's default leaves plans out.
	 */
	public function test_plans_follow_our_setting_not_the_extension_default() {
		update_option( self::EXTENSION_DEFAULT_OPTION, 'disabled' );
		$this->assertFalse( Gift_Subscriptions::is_giftable_product( self::MONTHLY ), 'Not while gifts are off.' );

		Gift_Subscriptions::update_setting( true );

		$this->assertTrue( Gift_Subscriptions::is_giftable_product( self::MONTHLY ) );
	}

	/**
	 * A gift whose payment hasn't come through reads as unpaid to its giver,
	 * not sent, until the order is paid.
	 */
	public function test_unpaid_gift_reads_as_not_paid_yet() {
		$gift = $this->create_waiting_gift();
		$gift->delete_meta_data( Gift_Subscriptions::META_PAID );
		$gift->get_parent()->data['status'] = 'on-hold';

		$this->assertSame( 'unpaid', Gift_Subscriptions::get_giver_state( $gift ) );
		$this->assertSame( 'Unpaid', Gift_Subscriptions::get_state_label( 'unpaid' ) );

		$gift->get_parent()->data['status'] = 'processing';
		$this->assertSame( 'unpaid', Gift_Subscriptions::get_giver_state( $gift ), 'Not sent until the gift email can go out.' );

		$gift->update_meta_data( Gift_Subscriptions::META_PAID, time() );
		$this->assertSame( 'sent', Gift_Subscriptions::get_giver_state( $gift ) );
	}

	/**
	 * A gift whose payment failed reads as unpaid, so its giver can pay again; one
	 * whose order was refunded has ended, and one whose order was canceled before it was
	 * paid reads as canceled.
	 */
	public function test_failed_payment_reads_as_not_paid_yet() {
		$gift = $this->create_waiting_gift();
		$gift->delete_meta_data( Gift_Subscriptions::META_PAID );
		$gift->get_parent()->data['status'] = 'failed';

		$this->assertSame( 'unpaid', Gift_Subscriptions::get_giver_state( $gift ) );

		$gift->get_parent()->data['status'] = 'refunded';
		$this->assertSame( 'ended', Gift_Subscriptions::get_giver_state( $gift ) );

		$gift->get_parent()->data['status'] = 'cancelled';
		$this->assertSame( 'canceled', Gift_Subscriptions::get_giver_state( $gift ) );
	}

	/**
	 * What WooCommerce Subscriptions does when a user is deleted: every gifted subscription it
	 * reads for them loses its recipient, as if the deleted user were the recipient.
	 *
	 * @param int $user_id The user being deleted.
	 */
	public function strip_recipients_of_deleted_user( $user_id ): void {
		foreach ( wcs_get_users_subscriptions( $user_id ) as $subscription ) {
			if ( WCS_Gifting::is_gifted_subscription( $subscription ) ) {
				unset( WCS_Gifting::$recipients[ $subscription->get_id() ] );
			}
		}
	}

	/**
	 * A gift runs on for its recipient when the reader who bought it deletes their account:
	 * the recipient keeps it and its access, and nothing renews.
	 */
	public function test_gift_carries_on_when_the_buyer_is_deleted() {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		add_action( 'delete_user', [ $this, 'strip_recipients_of_deleted_user' ], 10 );
		$gift = $this->create_waiting_gift();
		$gift->update_status( 'active' );
		$this->assertSame( $this->recipient_id, \Newspack\WooCommerce_Subscriptions_Gifting::get_recipient_id( $gift ) );

		wp_delete_user( $this->giver_id );
		Gift_Subscriptions::flush_cache();

		$this->assertSame( $this->recipient_id, \Newspack\WooCommerce_Subscriptions_Gifting::get_recipient_id( $gift ), 'The recipient stays on the gift.' );
		$this->assertTrue( $gift->has_status( 'active' ) );
		$this->assertTrue( Gift_Subscriptions::is_recipient( $gift, $this->recipient_id ) );
		$this->assertCount( 1, Gift_Subscriptions::get_received_gifts( $this->recipient_id ) );
		$this->assertTrue( Gift_Subscriptions::user_has_access( $this->recipient_id ) );
		$this->assertSame( 0, $gift->get_time( 'next_payment' ), 'Nothing renews.' );
		$this->assertSame( 'Maya Chen', Gift_Subscriptions::get_giver_name( $gift ), 'The stored name stays.' );
		remove_action( 'delete_user', [ $this, 'strip_recipients_of_deleted_user' ], 10 );
	}

	/**
	 * The gifts a deleted buyer bought are held back only while they are deleted, and only
	 * their own: the subscriptions WooCommerce Subscriptions reads for anyone else, and a
	 * gift the deleted user received, are untouched.
	 */
	public function test_only_the_deleted_buyers_gifts_are_held_back() {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$gift = $this->create_waiting_gift();
		$own  = $this->create_subscription();
		$this->assertCount( 2, wcs_get_users_subscriptions( $this->giver_id ) );

		$seen = [];
		add_action(
			'delete_user',
			function ( $user_id ) use ( &$seen ) {
				$seen[ $user_id ] = array_map( fn( $subscription ) => $subscription->get_id(), array_values( wcs_get_users_subscriptions( $user_id ) ) );
			},
			10
		);
		wp_delete_user( $this->giver_id );
		$this->assertSame( [ $own->get_id() ], $seen[ $this->giver_id ], 'WooCommerce Subscriptions reads only what the buyer pays for.' );
		$this->assertCount( 1, wcs_get_users_subscriptions( $this->recipient_id ), 'The filter is gone once the deletion is.' );

		wp_delete_user( $this->recipient_id );
		$this->assertSame( [ $gift->get_id() ], $seen[ $this->recipient_id ], 'A deleted recipient still reads their gift, as before.' );
	}

	/**
	 * Deleting the buyer from Network Admin holds back their gifts the same way.
	 */
	public function test_network_deletion_holds_back_the_buyers_gifts() {
		$gift = $this->create_waiting_gift();
		$own  = $this->create_subscription();
		$seen = [];
		$read = function ( $user_id ) use ( &$seen ) {
			$seen = array_keys( wcs_get_users_subscriptions( $user_id ) );
		};
		add_action( 'wpmu_delete_user', $read, 10 );

		do_action( 'wpmu_delete_user', $this->giver_id, get_userdata( $this->giver_id ) );
		remove_action( 'wpmu_delete_user', $read, 10 );

		$this->assertSame( [ $own->get_id() ], $seen );
		$this->assertNotEmpty( $gift->get_meta( Gift_Subscriptions::META_BUYER_DELETED ) );
		$this->assertCount( 2, wcs_get_users_subscriptions( $this->giver_id ), 'The filter is gone once the deletion is.' );
	}

	/**
	 * A buyer who deleted their account and left no billing name on the gift is never named
	 * by the billing email, and nobody is emailed when the gift is opened, even once
	 * WooCommerce has cleared the gift's customer.
	 */
	public function test_deleted_buyer_without_a_stored_name_is_never_named_by_email() {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$gift = $this->create_waiting_gift(
			[
				'billing_first_name' => '',
				'billing_last_name'  => '',
				'billing_email'      => 'maya.chen@yourgroovydomain.com',
			]
		);
		$this->assertSame( 'Maya Chen', Gift_Subscriptions::get_giver_name( $gift ), 'Before: the account name.' );
		wp_delete_user( $this->giver_id );
		$gift->set_customer_id( 0 );
		$gift->save();
		$this->assertSame( 'someone', Gift_Subscriptions::get_giver_name( $gift ) );

		reset_phpmailer_instance();
		$this->assertTrue( Gift_Subscriptions::activate( $gift ), 'The gift still starts.' );
		$this->assertSame( [], $this->get_last_email_recipients(), 'Nobody is emailed that it was opened.' );
	}

	/**
	 * While gifts are on, the gifting extension's checkbox follows the gift plan
	 * picker's rules, so it can't make a gift of a plan the picker leaves out, such as
	 * one with a subscription limit, nor leave out a plan the picker offers. With gifts
	 * off, the extension decides as before.
	 */
	public function test_gift_checkbox_follows_the_gift_rules_while_gifts_are_on() {
		Gift_Subscriptions::update_setting( true );
		$limited = wc_create_mock_product(
			[
				'id'   => 9707,
				'type' => 'subscription',
				'meta' => [ '_subscription_limit' => 'active' ],
			]
		);
		$plan    = wc_get_product( self::MONTHLY );

		$this->assertFalse( Gift_Subscriptions::is_giftable_product( 9707 ), 'The gift picker leaves a limited plan out.' );
		$this->assertFalse( Gift_Subscriptions::filter_giftable_product( true, $limited ) );
		$this->assertTrue( Gift_Subscriptions::filter_giftable_product( true, $plan ) );
		$this->assertTrue( Gift_Subscriptions::filter_giftable_product( false, $plan ), 'The extension’s own default doesn’t leave a plan out.' );

		Gift_Subscriptions::update_setting( false );
		$this->assertTrue( Gift_Subscriptions::filter_giftable_product( true, $limited ), 'With gifts off, the extension decides.' );
	}

	/**
	 * A variable plan keeps the checkbox while any of its variations can be given,
	 * since the extension shows it per variation.
	 */
	public function test_variable_plan_keeps_the_gift_checkbox_while_a_variation_can_be_given() {
		Gift_Subscriptions::update_setting( true );
		wc_create_mock_product(
			[
				'id'        => 9711,
				'type'      => 'subscription_variation',
				'parent_id' => 9710,
				'meta'      => [ '_subscription_limit' => 'active' ],
			]
		);
		wc_create_mock_product(
			[
				'id'        => 9712,
				'type'      => 'subscription_variation',
				'parent_id' => 9710,
			]
		);
		$variable = wc_create_mock_product(
			[
				'id'       => 9710,
				'type'     => 'variable-subscription',
				'children' => [ 9711, 9712 ],
			]
		);
		$limited  = wc_create_mock_product(
			[
				'id'       => 9713,
				'type'     => 'variable-subscription',
				'children' => [ 9711 ],
			]
		);

		$this->assertTrue( Gift_Subscriptions::filter_giftable_product( true, $variable ) );
		$this->assertFalse( Gift_Subscriptions::filter_giftable_product( true, $limited ) );
		$this->assertFalse( Gift_Subscriptions::filter_giftable_product( true, wc_get_product( 9711 ) ) );
		$this->assertTrue( Gift_Subscriptions::filter_giftable_product( true, wc_get_product( 9712 ) ) );
	}

	/**
	 * While gifts are on, the gifting extension's own gift options leave the product
	 * page, the cart, the classic checkout and the block cart and checkout, which
	 * only ask for an email. With gifts off, they stay.
	 */
	public function test_extension_gift_options_hide_while_gifts_are_on() {
		$hooks = [
			[ 'woocommerce_before_add_to_cart_button', 'WCSG_Product::add_gifting_option_product', 10 ],
			[ 'woocommerce_after_cart_item_name', 'WCSG_Cart::print_gifting_option_cart', 10 ],
			[ 'woocommerce_checkout_cart_item_quantity', 'WCSG_Checkout::add_gifting_option_checkout', 1 ],
			[ 'woocommerce_get_item_data', 'WCSG_Checkout::woocommerce_get_item_data', 10 ],
		];
		$add   = function () use ( $hooks ) {
			foreach ( $hooks as [ $hook, $callback, $priority ] ) {
				add_filter( $hook, $callback, $priority, 3 );
			}
		};

		$add();
		Gift_Subscriptions::update_setting( false );
		Gift_Subscriptions::hide_extension_gift_options();
		foreach ( $hooks as [ $hook, $callback, $priority ] ) {
			$this->assertSame( $priority, has_filter( $hook, $callback ), "$hook stays with gifts off." );
		}

		Gift_Subscriptions::update_setting( true );
		Gift_Subscriptions::hide_extension_gift_options();
		foreach ( $hooks as [ $hook, $callback ] ) {
			$this->assertFalse( has_filter( $hook, $callback ), "$hook goes with gifts on." );
		}
	}

	/**
	 * A plan whose price the reader names can't be given: the picker has no
	 * price to show, and the gift would cost whatever the giver typed.
	 */
	public function test_name_your_price_plans_are_not_giftable() {
		Gift_Subscriptions::update_setting( true );
		wc_create_mock_product(
			[
				'id'   => 9708,
				'type' => 'subscription',
				'meta' => [ '_nyp' => 'yes' ],
			]
		);

		$this->assertFalse( Gift_Subscriptions::is_giftable_product( 9708 ) );
	}

	/**
	 * Following the gift link moves its key into a cookie and lands on an
	 * address without it. Runs in its own process, where nothing has been
	 * printed yet, so the redirect can go out.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_link_visit_lands_on_an_address_without_its_key() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift, true );
		$link = Gift_Subscriptions::get_open_url( $gift, self::KEY );
		parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $query );
		$_SERVER['REQUEST_URI'] = (string) wp_parse_url( $link, PHP_URL_PATH ) . '?' . wp_parse_url( $link, PHP_URL_QUERY );
		$this->assertFalse( headers_sent(), 'Sanity: a separate process has sent no headers.' );

		$landing = $this->get_redirect(
			function () use ( $query ) {
				$this->visit_account_page( $query );
			}
		);

		$this->assertStringNotContainsString( self::KEY, $landing );
		parse_str( (string) wp_parse_url( $landing, PHP_URL_QUERY ), $landing_query );
		$this->assertSame( [ Gift_Subscriptions::LINK_GIFT_ARG => (string) $gift->get_id() ], $landing_query );
		$this->assertSame( $gift->get_id() . ':' . self::KEY, $_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] ?? '' ); // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );
	}

	/**
	 * Once headers are sent, the key can't move into a cookie, so it stays in
	 * the address rather than being lost to a redirect that can't go out.
	 */
	public function test_link_visit_keeps_its_key_once_headers_are_sent() {
		$gift = $this->create_waiting_gift();
		$this->assertTrue( headers_sent(), 'Sanity: the test bootstrap has printed.' );
		$_GET = [
			Gift_Subscriptions::LINK_GIFT_ARG => (string) $gift->get_id(),
			Gift_Subscriptions::LINK_KEY_ARG  => self::KEY,
		];

		$this->assertSame( '', Gift_Subscriptions::take_key_off_link() );
		$this->assertArrayNotHasKey( Gift_Subscriptions::LINK_COOKIE, $_COOKIE ); // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
	}

	/**
	 * Where a request redirects to, caught before WordPress exits.
	 *
	 * @param callable $request Request that should redirect.
	 * @return string
	 * @throws RuntimeException When the request fails for a reason other than redirecting.
	 */
	private function get_redirect( callable $request ): string {
		$location = null;
		$catch    = function ( $url ) use ( &$location ) {
			$location = (string) $url;
			throw new RuntimeException( 'Redirected.' );
		};
		$allow_account_host = function ( $hosts ) {
			return array_merge( $hosts, [ (string) wp_parse_url( wc_get_account_endpoint_url( 'subscriptions' ), PHP_URL_HOST ) ] );
		};
		add_filter( 'wp_redirect', $catch );
		add_filter( 'allowed_redirect_hosts', $allow_account_host );
		try {
			$request();
		} catch ( RuntimeException $e ) {
			if ( null === $location ) {
				throw $e;
			}
		} finally {
			remove_filter( 'wp_redirect', $catch );
			remove_filter( 'allowed_redirect_hosts', $allow_account_host );
		}
		$this->assertNotNull( $location, 'The request did not redirect.' );
		return (string) $location;
	}

	/**
	 * The gift link cookie is forgotten once the gift's recipient lands on it signed in,
	 * and kept for anyone else.
	 */
	public function test_gift_link_is_forgotten_once_its_recipient_is_signed_in() {
		$this->verify_recipient();
		$gift = $this->create_waiting_gift();
		$link = $gift->get_id() . ':' . self::KEY;

		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $link; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		wp_set_current_user( $this->giver_id );
		$this->visit_account_page( [ Gift_Subscriptions::LINK_GIFT_ARG => $gift->get_id() ] );
		$this->assertSame( $link, $_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] ?? '' ); // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		wp_set_current_user( $this->recipient_id );
		$this->visit_account_page( [ Gift_Subscriptions::LINK_GIFT_ARG => $gift->get_id() ] );
		$this->assertArrayNotHasKey( Gift_Subscriptions::LINK_COOKIE, $_COOKIE ); // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
	}

	/**
	 * The "Start gift" form starts the gift with the key from the gift link
	 * cookie. Posted without that cookie, from another site for example, or
	 * with the cookie of another gift, it opens nothing, even with the key in
	 * the form and from a page of this site.
	 */
	public function test_open_form_needs_the_gift_link_cookie() {
		$gift  = $this->create_waiting_gift();
		$other = $this->create_waiting_gift();
		$this->email_key( $gift, true );
		$_POST                  = [
			'action'                          => Gift_Subscriptions::OPEN_ACTION,
			Gift_Subscriptions::LINK_GIFT_ARG => (string) $gift->get_id(),
			Gift_Subscriptions::LINK_KEY_ARG  => self::KEY,
		];
		$_SERVER['HTTP_ORIGIN'] = home_url();

		foreach ( [ '', $other->get_id() . ':' . self::KEY ] as $cookie ) {
			if ( $cookie ) {
				$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $cookie; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
			}

			$url = $this->get_redirect( [ Gift_Subscriptions::class, 'process_open_link' ] );

			$this->assertStringContainsString( Gift_Subscriptions::NOTICE_QUERY_ARG . '=link-expired', $url );
			$this->assertSame( 0, get_current_user_id() );
			$this->assertSame( self::hash_key(), $gift->get_meta( Gift_Subscriptions::META_KEY ) );
			$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );
		}
		unset( $_SERVER['HTTP_ORIGIN'] );

		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $gift->get_id() . ':' . self::KEY; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		$this->get_redirect( [ Gift_Subscriptions::class, 'process_open_link' ] );

		$this->assertSame( $this->recipient_id, get_current_user_id(), 'The cookie of this gift opens it.' );
		$this->assertTrue( $gift->has_status( 'active' ) );
	}

	/**
	 * The "Start gift" dialog never carries the gift key: it stays in the gift
	 * link cookie.
	 */
	public function test_open_dialog_carries_no_key() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift );
		add_filter( 'newspack_reader_activation_should_render_auth', '__return_false' );
		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $gift->get_id() . ':' . self::KEY; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		remove_all_actions( 'wp_footer' );

		$this->visit_account_page( [ Gift_Subscriptions::LINK_GIFT_ARG => $gift->get_id() ] );
		remove_filter( 'newspack_reader_activation_should_render_auth', '__return_false' );
		ob_start();
		do_action( 'wp_footer' );
		$footer = (string) ob_get_clean();

		$this->assertStringContainsString( 'value="' . Gift_Subscriptions::OPEN_ACTION . '"', $footer, 'The page asks the reader to open the gift.' );
		$this->assertStringContainsString( 'value="' . $gift->get_id() . '"', $footer );
		$this->assertStringNotContainsString( self::KEY, $footer );
		$this->assertStringNotContainsString( Gift_Subscriptions::LINK_KEY_ARG, $footer );
		$this->assertMatchesRegularExpression( '/^\s*<div class="newspack-ui">\s*<dialog /', $footer, 'The dialog sits in a newspack-ui wrapper, which styles it.' );
		$this->assertSame( 1, substr_count( $footer, 'class="newspack-ui"' ), 'No wrapper inside the dialog.' );
	}

	/**
	 * Once the gift link cookie has expired, the landing page can't tell
	 * whether the link still works, so it asks the reader to follow it again
	 * rather than saying it no longer works, and shows no dialog. A reader
	 * signed in to another account is asked to sign out first.
	 */
	public function test_link_landing_without_its_cookie_asks_to_follow_the_link_again() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift, true );
		remove_all_actions( 'wp_footer' );

		$this->visit_account_page( [ Gift_Subscriptions::LINK_GIFT_ARG => $gift->get_id() ] );

		$this->assertSame( [ Gift_Subscriptions::get_link_notice( 'link-expired' ) => 'notice' ], $this->get_notices() );
		$this->assertFalse( has_action( 'wp_footer' ), 'No dialog without the cookie.' );

		$GLOBALS['wc_mock_notices'] = [];
		wp_set_current_user( $this->giver_id );
		$this->visit_account_page( [ Gift_Subscriptions::LINK_GIFT_ARG => $gift->get_id() ] );

		$this->assertSame( [ Gift_Subscriptions::get_link_notice( 'signed-in' ) => 'notice' ], $this->get_notices() );
		$this->assertSame( self::hash_key(), $gift->get_meta( Gift_Subscriptions::META_KEY ) );
	}

	/**
	 * A reader signed in to another account who follows a gift link that no
	 * longer works is asked to sign out before signing in with the address
	 * the gift went to.
	 */
	public function test_dead_link_tells_a_signed_in_reader_where_the_gift_is() {
		$gift = $this->create_waiting_gift();
		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $gift->get_id() . ':' . self::KEY; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		wp_set_current_user( $this->giver_id );

		$this->visit_account_page( [ Gift_Subscriptions::LINK_GIFT_ARG => $gift->get_id() ] );

		$this->assertSame( [ Gift_Subscriptions::get_link_notice( 'link-used', true ) => 'notice' ], $this->get_notices() );
		$this->assertStringContainsString( 'sign out, then sign in', Gift_Subscriptions::get_link_notice( 'link-used', true ) );
	}

	/**
	 * A gift that fails to start from its link keeps the link working. Starting it from the
	 * link starts it even for a reader who already has access, since they chose to.
	 */
	public function test_open_link_spends_the_key_only_once_the_gift_is_handled() {
		$this->verify_recipient();
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift, true );
		wp_set_current_user( $this->recipient_id );
		$refuse = function () {
			return false;
		};
		add_filter( 'woocommerce_can_subscription_be_updated_to_active', $refuse, 20 );

		Gift_Subscriptions::open_gift( $gift->get_id(), self::KEY );
		remove_filter( 'woocommerce_can_subscription_be_updated_to_active', $refuse, 20 );

		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );
		$this->assertSame( self::hash_key(), $gift->get_meta( Gift_Subscriptions::META_KEY ), 'The link still works after a failed start.' );

		$this->create_subscription(
			[
				'customer_id' => $this->recipient_id,
				'status'      => 'active',
			]
		);
		Gift_Subscriptions::open_gift( $gift->get_id(), self::KEY );

		$this->assertTrue( $gift->has_status( 'active' ) );
		$this->assertSame( '', (string) $gift->get_meta( Gift_Subscriptions::META_KEY ) );
	}

	/**
	 * A gift that fails to start from its link says so on the page the reader lands on,
	 * and still waits there for them to start it.
	 */
	public function test_failed_start_from_the_link_says_so() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift, true );
		$refuse = function () {
			return false;
		};
		add_filter( 'woocommerce_can_subscription_be_updated_to_active', $refuse, 20 );

		$url = Gift_Subscriptions::open_gift( $gift->get_id(), self::KEY );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->visit_account_page( $query );
		remove_filter( 'woocommerce_can_subscription_be_updated_to_active', $refuse, 20 );

		$this->assertSame( $this->recipient_id, get_current_user_id() );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );
		$this->assertSame( [ 'We couldn’t start your gift. Try again later.' => 'error' ], $this->get_notices() );

		$GLOBALS['wc_mock_notices'] = [];
		$this->visit_account_page();

		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ), 'Visiting My Account again starts nothing.' );
		$this->assertSame( [], $this->get_notices() );
	}

	/**
	 * The gift email says the link signs the recipient in only when it will:
	 * for an account the gift created. A recipient who already had an account
	 * is told to sign in with it.
	 */
	public function test_gift_email_says_how_the_recipient_signs_in() {
		$existing = $this->create_waiting_gift();
		$created  = $this->create_waiting_gift();
		$this->email_key( $created, true );
		$email = 'sam.okafor@yourgroovydomain.com';

		Gift_Subscriptions::send_received_email( $existing );
		$this->assertStringContainsString( esc_html( Gift_Subscriptions::get_sign_in_text( $existing, $email ) ), quoted_printable_decode( tests_retrieve_phpmailer_instance()->get_sent()->body ) );
		$this->assertSame( 'To see the gift, sign in with ' . $email . '.', Gift_Subscriptions::get_sign_in_text( $existing, $email ) );

		reset_phpmailer_instance();
		Gift_Subscriptions::send_received_email( $created );
		$this->assertStringContainsString( esc_html( Gift_Subscriptions::get_sign_in_text( $created, $email ) ), quoted_printable_decode( tests_retrieve_phpmailer_instance()->get_sent()->body ) );
		$this->assertSame( 'Starting the gift signs you in as ' . $email . ', so don’t forward this email.', Gift_Subscriptions::get_sign_in_text( $created, $email ) );
	}

	/**
	 * The giver's note is a paragraph of its own in the gift email; with no note, the email
	 * has no empty paragraph where it would be.
	 */
	public function test_gift_email_gives_the_note_its_own_paragraph() {
		$with_note = $this->create_waiting_gift();
		$with_note->update_meta_data( Gift_Subscriptions::META_NOTE, 'Happy birthday!' );
		$without_note = $this->create_waiting_gift();

		Gift_Subscriptions::send_received_email( $with_note );
		$body = quoted_printable_decode( tests_retrieve_phpmailer_instance()->get_sent()->body );
		$this->assertMatchesRegularExpression( '#</p>\s*<p class="' . Gift_Subscriptions::NOTE_PARAGRAPH_CLASS . '"[^>]*>[^<]*wrote: “Happy birthday!”</p>#', $body );

		reset_phpmailer_instance();
		$with_note->update_meta_data( Gift_Subscriptions::META_NOTE, "Happy birthday!\nSee you <soon>" );
		Gift_Subscriptions::send_received_email( $with_note );
		$body = quoted_printable_decode( tests_retrieve_phpmailer_instance()->get_sent()->body );
		$this->assertStringContainsString( 'Happy birthday!<br>' . "\n" . 'See you &lt;soon&gt;', $body, 'The note keeps its line breaks, and nothing else of the giver\'s turns into markup.' );

		reset_phpmailer_instance();
		Gift_Subscriptions::send_received_email( $without_note );
		$body = quoted_printable_decode( tests_retrieve_phpmailer_instance()->get_sent()->body );
		$this->assertStringNotContainsString( Gift_Subscriptions::NOTE_PARAGRAPH_CLASS, $body );
		$this->assertStringNotContainsString( 'wrote:', $body );
		$this->assertDoesNotMatchRegularExpression( '#<p[^>]*>\s*</p>#', $body, 'No empty paragraph.' );
	}

	/**
	 * Only an empty note paragraph comes out of an email.
	 */
	public function test_remove_empty_note() {
		$class = Gift_Subscriptions::NOTE_PARAGRAPH_CLASS;
		$this->assertSame( '<p>One</p>', Gift_Subscriptions::remove_empty_paragraph( '<p>One</p><p class="' . $class . '" style="padding-top:24px"> </p>', $class ) );
		$kept = '<p>One</p><p class="' . $class . '">Hi</p>';
		$this->assertSame( $kept, Gift_Subscriptions::remove_empty_paragraph( $kept, $class ) );
		$this->assertSame( '<p class="other"></p>', Gift_Subscriptions::remove_empty_paragraph( '<p class="other"></p>', $class ) );
	}

	/**
	 * Stand in for WooCommerce's cart. Defines WC(), so only a test running in
	 * its own process may call it.
	 *
	 * @param array $items Cart items.
	 * @param float $total Cart total.
	 */
	private function stub_cart( array $items, float $total = 8 ): void {
		if ( ! $this->isInIsolation() ) {
			$this->fail( 'stub_cart() defines WC(), which would leak into later tests outside a separate process.' );
		}
		if ( ! function_exists( 'WC' ) ) {
			/**
			 * Stand-in for WooCommerce's WC(), isolated to this process.
			 *
			 * @return object
			 */
			function WC() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce global, isolated to a separate test process.
				return $GLOBALS['newspack_test_wc'];
			}
		}
		$cart        = new class( $items ) extends WC_Cart {
			/**
			 * Cart total.
			 *
			 * @var float
			 */
			public $total = 0;

			/**
			 * Cart total.
			 *
			 * @param string $context Context.
			 * @return float
			 */
			public function get_total( $context = 'view' ) {
				return $this->total;
			}
		};
		$cart->total = $total;
		$GLOBALS['newspack_test_wc'] = (object) [ 'cart' => $cart ];
		$GLOBALS['wc_mock_notices']  = [];
	}

	/**
	 * A cart item picked from the gift plan picker.
	 *
	 * @param int $product_id Product ID.
	 * @return array
	 */
	private function gift_cart_item( int $product_id = self::MONTHLY ): array {
		return [
			'product_id'                      => $product_id,
			'variation_id'                    => 0,
			Gift_Subscriptions::CART_ITEM_KEY => 1,
		];
	}

	/**
	 * A gift in the cart is refused through the Store API, which express checkout and the
	 * cart and checkout blocks use, until the modal checkout's recipient step has passed.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_cart_refuses_a_gift_through_the_store_api() {
		Gift_Subscriptions::update_setting( true );
		$this->stub_cart( [ $this->gift_cart_item() ] );
		$cart                        = $GLOBALS['newspack_test_wc']->cart;
		$GLOBALS['newspack_test_wc'] = new class( $cart ) {
			/**
			 * Cart.
			 *
			 * @var object
			 */
			public $cart;

			/**
			 * Constructor.
			 *
			 * @param object $cart Cart.
			 */
			public function __construct( $cart ) {
				$this->cart = $cart;
			}

			/**
			 * A Store API request.
			 *
			 * @return bool
			 */
			public function is_store_api_request() {
				return true;
			}
		};

		$this->serve_route( 'GET', '/wc/store/v1/cart' );
		Gift_Subscriptions::check_cart_items();
		$this->assertSame( [], $this->get_notices(), 'Reading the cart reports nothing.' );
		$this->assertArrayNotHasKey( 'wcsg_gift_recipients_email', $GLOBALS['newspack_test_wc']->cart->get_cart()[0] );

		$this->serve_route( 'POST', '/wc/store/v1/checkout' );
		Gift_Subscriptions::check_cart_items();

		$notices = $this->get_notices();
		$this->assertSame( [ 'error' ], array_values( $notices ) );
		$this->assertStringContainsString( 'Fill in who this gift is for', (string) array_key_first( $notices ) );
	}

	/**
	 * The recipient step keeps who the gift is for, for this cart's gift only, and forgets
	 * it when the fields fail, the gift becomes another item or the cart changes.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_recipient_step_keeps_the_recipient_for_this_cart() {
		Gift_Subscriptions::update_setting( true );
		$this->stub_checkout( [ 'gift-key' => $this->gift_cart_item() + [ 'key' => 'gift-key' ] ], false );
		$this->post_recipient();

		Gift_Subscriptions::save_checkout_recipient( [], new WP_Error() );
		$this->assertSame( $this->saved_recipient(), Gift_Subscriptions::get_saved_recipient() );

		$errors = new WP_Error( 'newspack_gift_first_name', 'Enter their first name.' );
		Gift_Subscriptions::save_checkout_recipient( [], $errors );
		$this->assertNull( Gift_Subscriptions::get_saved_recipient(), 'A name error clears it.' );

		$this->post_recipient( [ 'wcsg_gift_recipients_email' => 'not-an-email' ] );
		Gift_Subscriptions::save_checkout_recipient( [], new WP_Error() );
		$this->assertNull( Gift_Subscriptions::get_saved_recipient(), 'An invalid email address clears it.' );

		$this->post_recipient();
		Gift_Subscriptions::save_checkout_recipient( [], new WP_Error() );
		$GLOBALS['newspack_test_wc']->cart->cart_contents = [ 'other-key' => $this->gift_cart_item() + [ 'key' => 'other-key' ] ];
		$this->assertNull( Gift_Subscriptions::get_saved_recipient(), 'Another cart item never gets it.' );

		$GLOBALS['newspack_test_wc']->cart->cart_contents = [ 'gift-key' => $this->gift_cart_item() + [ 'key' => 'gift-key' ] ];
		$this->assertNotNull( Gift_Subscriptions::get_saved_recipient() );
		do_action( 'woocommerce_add_to_cart', 'gift-key' );
		$this->assertNull( Gift_Subscriptions::get_saved_recipient(), 'A cart change clears it.' );

		Gift_Subscriptions::save_checkout_recipient( [], new WP_Error() );
		do_action( 'woocommerce_cart_emptied' );
		$this->assertNull( Gift_Subscriptions::get_saved_recipient(), 'Emptying the cart after the order clears it.' );
	}

	/**
	 * Once the recipient step has passed, express checkout can buy the gift through the
	 * Store API, and the gift gets the recipient's details the form would have posted.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_store_api_gift_is_filled_from_the_recipient_step() {
		Gift_Subscriptions::update_setting( true );
		$this->stub_checkout( [ 'gift-key' => $this->gift_cart_item() + [ 'key' => 'gift-key' ] ], false );
		$this->post_recipient();
		Gift_Subscriptions::save_checkout_recipient( [], new WP_Error() );
		$_POST = [];
		$GLOBALS['newspack_test_wc']->store_api = true;

		$this->serve_route( 'GET', '/wc/store/v1/cart' );
		Gift_Subscriptions::check_cart_items();
		$this->assertArrayNotHasKey( 'wcsg_gift_recipients_email', $GLOBALS['newspack_test_wc']->cart->cart_contents['gift-key'], 'Reading the cart leaves the recurring cart key alone.' );

		$this->serve_route( 'POST', '/wc/store/v1/checkout' );
		Gift_Subscriptions::check_cart_items();
		$this->assertSame( [], $this->get_notices() );
		$this->assertSame( 'sam.okafor@yourgroovydomain.com', $GLOBALS['newspack_test_wc']->cart->cart_contents['gift-key']['wcsg_gift_recipients_email'] );

		$subscription = $this->create_subscription(
			[
				'items' => [
					new WC_Order_Item_Product(
						[
							'product_id' => self::MONTHLY,
							'meta'       => [ Gift_Subscriptions::META_GIFT => '1' ],
						]
					),
				],
			]
		);
		$limited = $this->create_subscription(
			[
				'items' => [
					new WC_Order_Item_Product(
						[
							'product_id' => 9703,
							'meta'       => [ Gift_Subscriptions::META_GIFT => '1' ],
						]
					),
				],
			]
		);
		Gift_Subscriptions::mark_gift( $limited );
		$this->assertSame( '', (string) $limited->get_meta( '_recipient_user_email_address' ), 'A plan that can’t be given gets no recipient.' );

		// Signed in to an account with the recipient's address, the step's check would now fail.
		wp_set_current_user( $this->recipient_id );
		Gift_Subscriptions::mark_gift( $subscription );

		$this->assertTrue( Gift_Subscriptions::is_gift( $subscription ) );
		$this->assertSame( 'sam.okafor@yourgroovydomain.com', Gift_Subscriptions::get_gift_email( $subscription ) );
		$this->assertSame( 'Sam Okafor', Gift_Subscriptions::get_recipient_name( $subscription ) );
		$this->assertSame( 'Enjoy!', (string) $subscription->get_meta( Gift_Subscriptions::META_NOTE ) );
	}

	/**
	 * Through the Store API, a gift the recipient step passed is still refused when it would
	 * go to the buyer's own billing address, when its address has too many unopened gifts,
	 * and, with the plan's own message, when gifts were turned off since. A free one goes
	 * through.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_store_api_gift_runs_the_checkout_checks() {
		Gift_Subscriptions::update_setting( true );
		$this->stub_checkout( [ 'gift-key' => $this->gift_cart_item() + [ 'key' => 'gift-key' ] ], false );
		$this->post_recipient();
		Gift_Subscriptions::save_checkout_recipient( [], new WP_Error() );
		$_POST = [];
		$GLOBALS['newspack_test_wc']->store_api = true;
		$this->serve_route( 'POST', '/wc/store/v1/checkout' );
		$customer                              = new WC_Customer( 0 );
		$GLOBALS['newspack_test_wc']->customer = $customer;

		$customer->set_billing_email( 'Sam.Okafor@YourGroovyDomain.com' );
		Gift_Subscriptions::check_cart_items();
		$this->assertStringContainsString( 'You can’t send a gift to yourself', (string) array_key_first( $this->get_notices() ) );

		$GLOBALS['wc_mock_notices'] = [];
		$customer->set_billing_email( 'maya.chen@yourgroovydomain.com' );
		$GLOBALS['newspack_test_wc']->cart->total = 0;
		Gift_Subscriptions::check_cart_items();
		$this->assertSame( [], $this->get_notices() );

		$limit = function () {
			return 0;
		};
		add_filter( 'newspack_gift_subscriptions_unopened_limit', $limit );
		Gift_Subscriptions::check_cart_items();
		$this->assertSame( [ 'We can’t send a gift to this email address right now. Try another address, or try again later.' ], array_keys( $this->get_notices() ) );
		remove_filter( 'newspack_gift_subscriptions_unopened_limit', $limit );

		$GLOBALS['wc_mock_notices']               = [];
		$GLOBALS['newspack_test_wc']->cart->total = 8;
		Gift_Subscriptions::check_cart_items();
		$this->assertSame( [], $this->get_notices() );

		Gift_Subscriptions::update_setting( false );
		Gift_Subscriptions::check_cart_items();
		$this->assertSame( [ 'This plan can’t be given as a gift anymore. Choose another plan.' ], array_keys( $this->get_notices() ) );
	}

	/**
	 * A gift sent on a date needs a date from tomorrow to a year from today, in the site's
	 * time zone; the recipient step keeps the choice only once it passes. Other choices
	 * ignore any date sent with them.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_send_date_is_checked_and_kept_with_the_recipient() {
		update_option( 'timezone_string', 'America/New_York' );
		Gift_Subscriptions::update_setting( true );
		$this->stub_checkout( [ 'gift-key' => $this->gift_cart_item() + [ 'key' => 'gift-key' ] ], false );
		$range = Gift_Subscriptions::get_send_date_range();
		$today = new DateTimeImmutable( 'today', wp_timezone() );
		$this->assertSame( $today->modify( '+1 day' )->format( 'Y-m-d' ), $range['min'] );
		$this->assertSame( $today->modify( '+1 year' )->format( 'Y-m-d' ), $range['max'] );

		$refused = [
			''                        => 'Choose a date to send it.',
			$today->format( 'Y-m-d' ) => 'Choose a date between tomorrow and ',
			$today->modify( '+1 year +1 day' )->format( 'Y-m-d' ) => 'Choose a date between tomorrow and ',
			'2027-02-30'              => 'Choose a date between tomorrow and ',
			'soon'                    => 'Choose a date between tomorrow and ',
		];
		foreach ( $refused as $date => $message ) {
			$this->post_recipient(
				[
					Gift_Subscriptions::FIELD_DELIVERY  => 'date',
					Gift_Subscriptions::FIELD_SEND_DATE => $date,
				]
			);
			$errors = new WP_Error();
			Gift_Subscriptions::validate_checkout( [], $errors );
			$this->assertStringStartsWith( $message, (string) $errors->get_error_message( 'newspack_gift_send_date' ), "Date “{$date}” is refused." );
			Gift_Subscriptions::save_checkout_recipient( [], $errors );
			$this->assertNull( Gift_Subscriptions::get_saved_recipient() );
		}

		$this->post_recipient(
			[
				Gift_Subscriptions::FIELD_DELIVERY  => 'date',
				Gift_Subscriptions::FIELD_SEND_DATE => $range['max'],
			]
		);
		$errors = new WP_Error();
		Gift_Subscriptions::validate_checkout( [], $errors );
		$this->assertSame( [], $errors->get_error_codes() );
		Gift_Subscriptions::save_checkout_recipient( [], $errors );
		$saved = Gift_Subscriptions::get_saved_recipient();
		$this->assertSame( [ 'date', $range['max'] ], [ $saved['delivery'], $saved['send_date'] ] );

		$this->post_recipient(
			[
				Gift_Subscriptions::FIELD_DELIVERY  => 'self',
				Gift_Subscriptions::FIELD_SEND_DATE => 'soon',
			]
		);
		$errors = new WP_Error();
		Gift_Subscriptions::validate_checkout( [], $errors );
		$this->assertSame( [], $errors->get_error_codes() );
		Gift_Subscriptions::save_checkout_recipient( [], $errors );
		$saved = Gift_Subscriptions::get_saved_recipient();
		$this->assertSame( [ 'self', '' ], [ $saved['delivery'], $saved['send_date'] ] );
	}

	/**
	 * A gift that ships starts with an empty delivery address, and keeps the one typed on
	 * its own step, so express checkout, whose wallet sends an address of its own, ships
	 * it there; without one, the Store API refuses it.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_store_api_gift_ships_to_the_typed_address() {
		Gift_Subscriptions::update_setting( true );
		$this->stub_checkout( [ 'gift-key' => $this->gift_cart_item() + [ 'key' => 'gift-key' ] ], false );
		$GLOBALS['newspack_test_wc']->cart->needs_shipping_address = true;
		$this->assertSame( '', Gift_Subscriptions::blank_gift_shipping_field( null, 'shipping_address_1' ), 'The giver’s own address isn’t filled in.' );
		$this->assertNull( Gift_Subscriptions::blank_gift_shipping_field( null, 'shipping_country' ) );
		$this->assertNull( Gift_Subscriptions::blank_gift_shipping_field( null, 'billing_address_1' ) );
		$this->post_recipient( [ Gift_Subscriptions::FIELD_DELIVERY => 'self' ] );
		$typed = [
			'first_name' => 'Sam',
			'last_name'  => 'Okafor',
			'address_1'  => '12 Harbour Road',
			'city'       => 'Portland',
			'state'      => 'ME',
			'postcode'   => '04101',
			'country'    => 'US',
		];
		Gift_Subscriptions::save_checkout_recipient( array_combine( array_map( fn( $key ) => 'shipping_' . $key, array_keys( $typed ) ), $typed ), new WP_Error() );
		$this->assertSame( $typed, Gift_Subscriptions::get_saved_recipient()['shipping'] );

		$_POST = [];
		$GLOBALS['newspack_test_wc']->store_api = true;
		$this->serve_route( 'POST', '/wc/store/v1/checkout' );
		Gift_Subscriptions::check_cart_items();
		$this->assertSame( [], $this->get_notices() );

		$order = wc_create_order( [ 'status' => 'pending' ] );
		$order->set_shipping_address_1( '1 Wallet Way' );
		$order->set_shipping_city( 'Cupertino' );
		Gift_Subscriptions::apply_saved_shipping( $order );
		$this->assertSame( array_merge( array_fill_keys( Gift_Subscriptions::SHIPPING_FIELDS, '' ), $typed ), $order->get_address( 'shipping' ) );

		$GLOBALS['newspack_test_wc']->store_api = false;
		$this->post_recipient();
		Gift_Subscriptions::save_checkout_recipient( [], new WP_Error() );
		$_POST = [];
		$GLOBALS['newspack_test_wc']->store_api = true;
		Gift_Subscriptions::check_cart_items();
		$this->assertSame( [ 'Fill in the delivery address first, then try again.' ], array_keys( $this->get_notices() ) );
	}

	/**
	 * A gift keeps how it reaches its recipient. One sent on a date goes out at 8:00 that
	 * morning in the site's time zone.
	 */
	public function test_checkout_keeps_how_the_gift_is_delivered() {
		update_option( 'timezone_string', 'America/New_York' );
		Gift_Subscriptions::update_setting( true );
		$this->assertSame( gmmktime( 13, 0, 0, 12, 24, 2026 ), Gift_Subscriptions::get_send_time( '2026-12-24' ) );
		$this->assertSame( gmmktime( 12, 0, 0, 7, 4, 2027 ), Gift_Subscriptions::get_send_time( '2027-07-04' ), 'Daylight saving time moves it.' );

		$expected = [
			'now'  => [ Gift_Subscriptions::DELIVERY_EMAIL, '' ],
			'self' => [ Gift_Subscriptions::DELIVERY_SELF, '' ],
			'date' => [ Gift_Subscriptions::DELIVERY_SCHEDULED, gmmktime( 13, 0, 0, 12, 24, 2026 ) ],
			'junk' => [ Gift_Subscriptions::DELIVERY_EMAIL, '' ],
		];
		foreach ( $expected as $choice => [ $delivery, $send_at ] ) {
			$_POST        = [
				Gift_Subscriptions::FIELD_DELIVERY  => $choice,
				Gift_Subscriptions::FIELD_SEND_DATE => '2026-12-24',
			];
			$subscription = $this->create_checkout_subscription( true );
			Gift_Subscriptions::mark_gift( $subscription );
			$this->assertSame( $delivery, $subscription->get_meta( Gift_Subscriptions::META_DELIVERY ), $choice );
			$this->assertSame( $send_at, $subscription->get_meta( Gift_Subscriptions::META_SEND_AT ), $choice );
		}
		delete_option( 'timezone_string' );
	}

	/**
	 * Paying for a gift leaves the recipient's account without the delivery address, since
	 * the email may be mistyped, and the gift keeps the address the giver typed even after
	 * the gifting extension copies the account's own address onto it.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_paid_gift_ships_to_the_typed_address() {
		if ( ! function_exists( 'wc_create_new_customer' ) ) {
			/**
			 * Stand-in for WooCommerce's customer creation, isolated to this process.
			 *
			 * @param string $email    Email.
			 * @param string $username Username.
			 * @param string $password Password.
			 * @return int|WP_Error
			 */
			function wc_create_new_customer( $email, $username = '', $password = '' ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce function, isolated to a separate test process.
				return wp_insert_user(
					[
						'user_login' => $username ? $username : $email,
						'user_email' => $email,
						'user_pass'  => $password ? $password : wp_generate_password(),
					]
				);
			}
		}
		Gift_Subscriptions::update_setting( true );
		$typed = [
			'first_name' => 'Sam',
			'last_name'  => 'Okafor',
			'address_1'  => '12 Harbour Road',
			'city'       => 'Portland',
			'state'      => 'ME',
			'postcode'   => '04101',
			'country'    => 'US',
		];
		$order = wc_create_order(
			[
				'status'      => 'processing',
				'customer_id' => $this->giver_id,
				'total'       => 8,
			]
		);
		foreach ( $typed as $field => $value ) {
			$order->{'set_shipping_' . $field}( $value );
		}
		update_user_meta( $this->recipient_id, 'shipping_city', 'Bangor' );
		update_user_meta( $this->recipient_id, 'shipping_phone', '555-0100' );
		$gifts = [];
		foreach ( [ 'sam.okafor@yourgroovydomain.com', 'lee.park@yourgroovydomain.com' ] as $email ) {
			$gifts[] = $this->create_subscription(
				[
					'parent_order' => $order,
					'parent_id'    => $order->get_id(),
					'meta'         => [
						Gift_Subscriptions::META_GIFT   => '1',
						'_recipient_user_email_address' => $email,
					],
				]
			);
		}

		Gift_Subscriptions::prepare_paid_gifts( $order->get_id() );

		$account = fn( int $user_id ) => array_filter( array_combine( Gift_Subscriptions::SHIPPING_FIELDS, array_map( fn( $field ) => (string) get_user_meta( $user_id, 'shipping_' . $field, true ), Gift_Subscriptions::SHIPPING_FIELDS ) ) );
		$this->assertSame(
			[
				'city'  => 'Bangor',
				'phone' => '555-0100',
			],
			$account( $this->recipient_id ),
			'An existing account matched by email is left as it was.'
		);
		$this->assertSame( [], $account( (int) email_exists( 'lee.park@yourgroovydomain.com' ) ), 'A new account gets no address yet.' );

		foreach ( $gifts as $gift ) {
			$gift->set_shipping_address_1( '' );
			$gift->set_shipping_city( 'Bangor' );
		}
		Gift_Subscriptions::restore_gift_shipping( $order->get_id() );
		$this->assertSame( '', $gifts[0]->get_meta( Gift_Subscriptions::META_SHIPPING ), 'An order that doesn’t ship has no delivery address, whatever a wallet left on it.' );
		$order->data['needs_shipping_address'] = true;
		Gift_Subscriptions::restore_gift_shipping( $order->get_id() );
		foreach ( $gifts as $gift ) {
			$this->assertSame( [ '12 Harbour Road', 'Portland', 'ME' ], [ $gift->get_shipping_address_1(), $gift->get_shipping_city(), $gift->get_shipping_state() ] );
			$this->assertSame( $typed, $gift->get_meta( Gift_Subscriptions::META_SHIPPING ), 'The typed address is kept for the recipient.' );
		}
	}

	/**
	 * Starting a gift gives the recipient's account the delivery address, when the account
	 * has no shipping address yet; a country on its own doesn't count as one, and a field
	 * the giver left empty, such as the phone, keeps the account's. An account that has an
	 * address keeps it, untouched.
	 */
	public function test_started_gift_fills_an_empty_shipping_address() {
		$typed   = [
			'first_name' => 'Sam',
			'last_name'  => 'Okafor',
			'address_1'  => '12 Harbour Road',
			'city'       => 'Portland',
			'state'      => 'ME',
			'postcode'   => '04101',
			'country'    => 'US',
		];
		$account = fn( int $user_id ) => array_filter( array_combine( Gift_Subscriptions::SHIPPING_FIELDS, array_map( fn( $field ) => (string) get_user_meta( $user_id, 'shipping_' . $field, true ), Gift_Subscriptions::SHIPPING_FIELDS ) ) );
		$start   = function () use ( $typed ) {
			$gift = $this->create_waiting_gift();
			$gift->update_meta_data( Gift_Subscriptions::META_SHIPPING, $typed );
			$this->assertTrue( Gift_Subscriptions::activate( $gift ) );
			$this->assertSame( '', $gift->get_meta( Gift_Subscriptions::META_SHIPPING ), 'The gift no longer holds the address.' );
		};

		update_user_meta( $this->recipient_id, 'shipping_country', 'GB' );
		update_user_meta( $this->recipient_id, 'shipping_phone', '555-0100' );
		$start();
		$this->assertSame( array_merge( $typed, [ 'phone' => '555-0100' ] ), $account( $this->recipient_id ), 'The typed address replaces a lone country and keeps the phone.' );

		$kept = [
			'address_1' => '3 Mill Lane',
			'city'      => 'Bangor',
		];
		foreach ( Gift_Subscriptions::SHIPPING_FIELDS as $field ) {
			delete_user_meta( $this->recipient_id, 'shipping_' . $field );
		}
		foreach ( $kept as $field => $value ) {
			update_user_meta( $this->recipient_id, 'shipping_' . $field, $value );
		}
		$start();
		$this->assertSame( $kept, $account( $this->recipient_id ), 'An address the reader has is left alone.' );
	}

	/**
	 * A giver correcting a gift's email address gives neither account the delivery address:
	 * only starting the gift does.
	 */
	public function test_changed_recipient_gets_no_shipping_address() {
		$other = self::factory()->user->create( [ 'user_email' => 'zz.other@yourgroovydomain.com' ] );
		$gift  = $this->create_waiting_gift();
		$gift->set_shipping_address_1( '12 Harbour Road' );
		$gift->set_shipping_city( 'Portland' );
		$gift->update_meta_data( Gift_Subscriptions::META_SHIPPING, [ 'address_1' => '12 Harbour Road' ] );

		$this->assertTrue( Gift_Subscriptions::change_recipient( $gift, 'zz.other@yourgroovydomain.com', $this->giver_id ) );

		foreach ( [ $this->recipient_id, $other ] as $user_id ) {
			$this->assertSame( '', (string) get_user_meta( $user_id, 'shipping_address_1', true ) );
		}
		$this->assertSame( [ 'address_1' => '12 Harbour Road' ], $gift->get_meta( Gift_Subscriptions::META_SHIPPING ), 'The corrected recipient can still get it.' );
		$this->assertSame( '', implode( '', $gift->get_address( 'shipping' ) ), 'The gift itself no longer holds the previous recipient’s address.' );
	}

	/**
	 * An address removed from a gift since it was paid stays off it when its order is
	 * completed: the recipient's or the giver's data was erased, or the recipient changed.
	 *
	 * @testWith ["recipient"]
	 *           ["giver"]
	 *           ["change"]
	 *
	 * @param string $removed_by What removed it.
	 */
	public function test_completed_order_leaves_a_removed_address_off_the_gift( string $removed_by ) {
		self::factory()->user->create( [ 'user_email' => 'zz.other@yourgroovydomain.com' ] );
		$gift  = $this->create_waiting_gift();
		$order = $gift->get_parent();
		$gift->set_billing_email( 'maya.chen@yourgroovydomain.com' );
		$order->data['needs_shipping_address'] = true;
		$order->set_shipping_address_1( '12 Harbour Road' );
		$order->set_shipping_city( 'Portland' );
		Gift_Subscriptions::restore_gift_shipping( $order->get_id() );
		$this->assertSame( '12 Harbour Road', $gift->get_shipping_address_1() );

		if ( 'recipient' === $removed_by ) {
			Gift_Subscriptions::remove_personal_data( $gift );
		} elseif ( 'giver' === $removed_by ) {
			Gift_Subscriptions::erase_giver_data( $gift );
		} else {
			$this->assertTrue( Gift_Subscriptions::change_recipient( $gift, 'zz.other@yourgroovydomain.com', $this->giver_id ) );
		}
		$kept = $gift->get_meta( Gift_Subscriptions::META_SHIPPING );
		$gift->set_shipping_address_1( '3 Mill Lane' );
		Gift_Subscriptions::restore_gift_shipping( $order->get_id() );

		$this->assertSame( '', implode( '', $gift->get_address( 'shipping' ) ) );
		$this->assertSame( $kept, $gift->get_meta( Gift_Subscriptions::META_SHIPPING ) );
	}

	/**
	 * A gift that doesn't ship holds no shipping address, whether or not it was started
	 * before its order was completed.
	 */
	public function test_gift_that_does_not_ship_holds_no_address() {
		$waiting = $this->create_waiting_gift();
		$opened  = $this->create_waiting_gift();
		$opened->update_meta_data( Gift_Subscriptions::META_OPENED, time() );
		$opened->data['status'] = 'active';
		foreach ( [ $waiting, $opened ] as $gift ) {
			$gift->set_shipping_address_1( '3 Mill Lane' );
			$gift->set_shipping_city( 'Bangor' );

			Gift_Subscriptions::restore_gift_shipping( $gift->get_parent_id() );

			$this->assertSame( '', implode( '', $gift->get_address( 'shipping' ) ) );
		}
	}

	/**
	 * A gift an admin starts gives the account it points at no delivery address: only the
	 * recipient starting it proves the account is theirs.
	 */
	public function test_gift_started_by_an_admin_gives_no_shipping_address() {
		$gift = $this->create_waiting_gift();
		$gift->update_meta_data( Gift_Subscriptions::META_SHIPPING, [ 'address_1' => '12 Harbour Road' ] );

		Gift_Subscriptions::start_unopened_gift( $gift );

		$this->assertNotEmpty( $gift->get_meta( Gift_Subscriptions::META_OPENED ) );
		$this->assertSame( '', (string) get_user_meta( $this->recipient_id, 'shipping_address_1', true ) );
		$this->assertSame( '', $gift->get_meta( Gift_Subscriptions::META_SHIPPING ), 'The unused address goes.' );
	}

	/**
	 * Once the giver's data is erased, the address they typed never reaches the recipient:
	 * the erasure drops it, and a gift marked as erased never hands one on.
	 */
	public function test_erased_giver_address_never_reaches_the_recipient() {
		$typed  = [
			'address_1' => '12 Harbour Road',
			'city'      => 'Portland',
		];
		$erased = $this->create_waiting_gift();
		$erased->update_meta_data( Gift_Subscriptions::META_SHIPPING, $typed );
		Gift_Subscriptions::erase_giver_data( $erased );
		$this->assertSame( '', $erased->get_meta( Gift_Subscriptions::META_SHIPPING ) );
		$this->assertTrue( Gift_Subscriptions::activate( $erased ) );
		$this->assertSame( '', (string) get_user_meta( $this->recipient_id, 'shipping_address_1', true ) );

		$marked = $this->create_waiting_gift();
		$marked->update_meta_data( Gift_Subscriptions::META_SHIPPING, $typed );
		$marked->update_meta_data( Gift_Subscriptions::META_BUYER_DELETED, time() );
		$this->assertTrue( Gift_Subscriptions::activate( $marked ) );
		$this->assertSame( '', (string) get_user_meta( $this->recipient_id, 'shipping_address_1', true ) );
		$this->assertSame( '', $marked->get_meta( Gift_Subscriptions::META_SHIPPING ) );
	}

	/**
	 * A canceled gift, or one whose order is refunded, drops the address the giver typed.
	 */
	public function test_canceled_or_refunded_gift_drops_the_typed_address() {
		$canceled = $this->create_waiting_gift();
		$canceled->update_meta_data( Gift_Subscriptions::META_SHIPPING, [ 'address_1' => '12 Harbour Road' ] );
		$canceled->set_status( 'cancelled' );
		Gift_Subscriptions::stop_delivery_of_unwaiting_gift( $canceled );
		$this->assertSame( '', $canceled->get_meta( Gift_Subscriptions::META_SHIPPING ) );

		$refunded = $this->create_waiting_gift();
		$refunded->update_meta_data( Gift_Subscriptions::META_SHIPPING, [ 'address_1' => '12 Harbour Road' ] );
		Gift_Subscriptions::stop_delivery_of_order_gifts( $refunded->get_parent()->get_id() );
		$this->assertSame( '', $refunded->get_meta( Gift_Subscriptions::META_SHIPPING ) );
	}

	/**
	 * A gift with no typed address holds whatever account it first matched had, so the
	 * recipient it moves to never gets that address when they start it.
	 */
	public function test_moved_gift_never_hands_on_the_first_account_address() {
		$other = self::factory()->user->create( [ 'user_email' => 'zz.other@yourgroovydomain.com' ] );
		$gift  = $this->create_waiting_gift();
		$gift->set_shipping_address_1( '3 Mill Lane' );
		$gift->set_shipping_city( 'Bangor' );

		$this->assertTrue( Gift_Subscriptions::change_recipient( $gift, 'zz.other@yourgroovydomain.com', $this->giver_id ) );
		$this->assertTrue( Gift_Subscriptions::activate( $gift ) );

		foreach ( Gift_Subscriptions::SHIPPING_FIELDS as $field ) {
			$this->assertSame( '', (string) get_user_meta( $other, 'shipping_' . $field, true ) );
		}
	}

	/**
	 * Only a POST to the Store API's checkout route runs the gift's order checks, whether it
	 * comes on its own or inside a batch; cart updates and the checkout's totals don't.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_store_api_order_checks_follow_each_dispatched_request() {
		Gift_Subscriptions::update_setting( true );
		$this->stub_checkout( [ 'gift-key' => $this->gift_cart_item() + [ 'key' => 'gift-key' ] ], true );
		$refused = function () {
			$GLOBALS['wc_mock_notices'] = [];
			Gift_Subscriptions::check_cart_items();
			return array_key_exists( 'Fill in who this gift is for first, then try again.', $this->get_notices() );
		};

		$this->serve_route( 'POST', '/wc/store/v1/checkout' );
		$this->assertTrue( $refused(), 'A checkout POST runs the checks.' );
		apply_filters( 'rest_request_after_callbacks', null, [], new WP_REST_Request( 'POST', '/wc/store/v1/checkout' ) );
		$this->assertFalse( $refused(), 'Nothing runs once it is served.' );

		$this->serve_route( 'POST', '/wc/store/v1/batch' );
		$this->serve_route( 'POST', '/WC/Store/v1/Checkout' );
		$this->assertTrue( $refused(), 'A checkout sent in a batch runs them too.' );

		$this->serve_route( 'POST', '/wc/store/v1/batch' );
		$this->serve_route( 'POST', '/wc/store/v1/cart/update-customer' );
		$this->assertFalse( $refused(), 'A batched cart update doesn’t.' );

		$this->serve_route( 'PATCH', '/wc/store/v1/checkout' );
		$this->assertFalse( $refused(), 'Updating the checkout’s totals doesn’t.' );

		$this->serve_route( 'POST', '/wc/store/v1/checkout/123' );
		$this->assertFalse( $refused(), 'Paying for an existing order doesn’t.' );
	}

	/**
	 * Start serving a REST request, as WordPress does for it and for each request in a batch.
	 *
	 * @param string $method HTTP method.
	 * @param string $route  Route.
	 */
	private function serve_route( string $method, string $route ): void {
		apply_filters( 'rest_request_before_callbacks', null, [], new WP_REST_Request( $method, $route ) );
	}

	/**
	 * Stand in for a checkout request with a session, through the Store API or not.
	 *
	 * @param array $items     Cart items.
	 * @param bool  $store_api Whether the request comes through the Store API.
	 */
	private function stub_checkout( array $items, bool $store_api ): void {
		$this->stub_cart( $items );
		$GLOBALS['newspack_test_wc'] = new class( $GLOBALS['newspack_test_wc']->cart, $store_api ) {
			/**
			 * Cart.
			 *
			 * @var object
			 */
			public $cart;

			/**
			 * Session.
			 *
			 * @var object
			 */
			public $session;

			/**
			 * Whether the request comes through the Store API.
			 *
			 * @var bool
			 */
			public $store_api;

			/**
			 * Customer.
			 *
			 * @var object|null
			 */
			public $customer = null;

			/**
			 * Constructor.
			 *
			 * @param object $cart      Cart.
			 * @param bool   $store_api Whether the request comes through the Store API.
			 */
			public function __construct( $cart, bool $store_api ) {
				$this->cart      = $cart;
				$this->store_api = $store_api;
				$this->session   = new class() {
					/**
					 * Session data.
					 *
					 * @var array
					 */
					private $data = [];

					/**
					 * Get a session value.
					 *
					 * @param string $key     Key.
					 * @param mixed  $default Default.
					 * @return mixed
					 */
					public function get( $key, $default = null ) { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound -- Matches WC_Session.
						return $this->data[ $key ] ?? $default;
					}

					/**
					 * Set a session value.
					 *
					 * @param string $key   Key.
					 * @param mixed  $value Value.
					 */
					public function set( $key, $value ) {
						$this->data[ $key ] = $value;
					}
				};
			}

			/**
			 * Whether the request comes through the Store API.
			 *
			 * @return bool
			 */
			public function is_store_api_request() {
				return $this->store_api;
			}
		};
	}

	/**
	 * Post the recipient step's fields.
	 *
	 * @param array $overrides Fields to change.
	 */
	private function post_recipient( array $overrides = [] ): void {
		$_POST = array_merge(
			[
				Gift_Subscriptions::FIELD_FIRST_NAME => 'Sam',
				Gift_Subscriptions::FIELD_LAST_NAME  => 'Okafor',
				Gift_Subscriptions::FIELD_NOTE       => 'Enjoy!',
				'wcsg_gift_recipients_email'         => 'sam.okafor@yourgroovydomain.com',
			],
			$overrides
		);
	}

	/**
	 * What post_recipient() keeps.
	 *
	 * @return array
	 */
	private function saved_recipient(): array {
		return [
			'first_name' => 'Sam',
			'last_name'  => 'Okafor',
			'note'       => 'Enjoy!',
			'email'      => 'sam.okafor@yourgroovydomain.com',
			'delivery'   => 'now',
			'send_date'  => '',
			'shipping'   => [],
		];
	}

	/**
	 * While gifts are on, the gifting extension's blocks option and its Store API update
	 * are off; with gifts off, they work as before.
	 */
	public function test_extension_blocks_option_is_off_while_gifts_are_on() {
		$request = new WP_REST_Request( 'POST', '/wc/store/v1/cart/extensions' );
		$request->set_param( 'namespace', 'wcsg-cart' );
		$other = new WP_REST_Request( 'POST', '/wc/store/v1/cart/extensions' );
		$other->set_param( 'namespace', 'something-else' );

		Gift_Subscriptions::update_setting( true );
		$this->assertSame( [], apply_filters( 'wcsg_compatible_blocks', [ 'cart', 'checkout' ] ) );
		$this->assertWPError( Gift_Subscriptions::refuse_extension_cart_update( null, [], $request ) );
		$this->assertNull( Gift_Subscriptions::refuse_extension_cart_update( null, [], $other ), 'Other extensions are left alone.' );
		$upper = new WP_REST_Request( 'POST', '/WC/Store/v1/Cart/Extensions' );
		$upper->set_param( 'namespace', 'wcsg-cart' );
		$this->assertWPError( Gift_Subscriptions::refuse_extension_cart_update( null, [], $upper ), 'Routes match whatever their case, as in WordPress.' );

		Gift_Subscriptions::update_setting( false );
		$this->assertSame( [ 'cart', 'checkout' ], apply_filters( 'wcsg_compatible_blocks', [ 'cart', 'checkout' ] ) );
		$this->assertNull( Gift_Subscriptions::refuse_extension_cart_update( null, [], $request ) );
	}

	/**
	 * A gift from the plan picker is bought on its own, and only while its plan
	 * can still be given.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_cart_refuses_mixed_gifts_and_plans_no_longer_giftable() {
		Gift_Subscriptions::update_setting( true );
		wc_create_mock_product(
			[
				'id'   => 9709,
				'type' => 'subscription',
				'meta' => [ '_subscription_limit' => 'active' ],
			]
		);

		$this->stub_cart( [ $this->gift_cart_item() ] );
		Gift_Subscriptions::check_cart_items();
		$this->assertSame( [], $this->get_notices(), 'A gift on its own checks out.' );

		$this->stub_cart(
			[
				$this->gift_cart_item(),
				[
					'product_id'   => self::YEARLY,
					'variation_id' => 0,
				],
			]
		);
		Gift_Subscriptions::check_cart_items();
		$this->assertSame( [ 'error' ], array_values( $this->get_notices() ), 'A gift with other items is refused.' );

		$this->stub_cart( [ $this->gift_cart_item( 9709 ) ] );
		Gift_Subscriptions::check_cart_items();
		$this->assertSame( [ 'error' ], array_values( $this->get_notices() ), 'A plan that can no longer be given is refused.' );
	}

	/**
	 * Ticking "This is a gift" turns the cart's plan into a gift, when the plan can
	 * be given and gifts are on. Unticking turns it back and drops the recipient.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_gift_checkbox_switches_the_cart_to_a_gift_and_back() {
		Gift_Subscriptions::update_setting( true );
		$plan = [
			'product_id'   => self::MONTHLY,
			'variation_id' => 0,
		];

		$this->stub_cart( [ 'item' => $plan ] );
		$this->assertTrue( Gift_Subscriptions::set_cart_gift( true ) );
		$item = WC()->cart->cart_contents['item'];
		$this->assertSame( 1, $item[ Gift_Subscriptions::CART_ITEM_KEY ] );
		$this->assertTrue( Gift_Subscriptions::is_gift_cart() );
		$this->assertTrue( Gift_Subscriptions::is_checkbox_gift_cart() );

		WC()->cart->cart_contents['item']['wcsg_gift_recipients_email'] = 'sam.okafor@yourgroovydomain.com';
		$this->assertTrue( Gift_Subscriptions::set_cart_gift( false ) );
		$this->assertSame( $plan, WC()->cart->cart_contents['item'], 'Unticking leaves the plan as it was.' );
		$this->assertFalse( Gift_Subscriptions::is_gift_cart() );
	}

	/**
	 * The checkbox can't make a gift of a plan the gift rules leave out, nor make
	 * any gift while gifts are off, and can't undo a gift from the gift plan picker.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_gift_checkbox_refuses_what_the_rules_leave_out() {
		Gift_Subscriptions::update_setting( true );
		wc_create_mock_product(
			[
				'id'   => 9709,
				'type' => 'subscription',
				'meta' => [ '_subscription_limit' => 'active' ],
			]
		);
		$plan = [
			'product_id'   => self::MONTHLY,
			'variation_id' => 0,
		];

		$this->stub_cart(
			[
				'item' => [
					'product_id'   => 9709,
					'variation_id' => 0,
				],
			] 
		);
		$this->assertFalse( Gift_Subscriptions::set_cart_gift( true ), 'A plan with a subscription limit can’t be given.' );
		$this->assertArrayNotHasKey( Gift_Subscriptions::CART_ITEM_KEY, WC()->cart->cart_contents['item'] );

		$this->stub_cart( [ 'item' => $plan + [ 'subscription_renewal' => [ 'subscription_id' => 1 ] ] ] );
		$this->assertFalse( Gift_Subscriptions::set_cart_gift( true ), 'A renewal can’t become a gift.' );

		$this->stub_cart(
			[
				'a' => $plan,
				'b' => $plan,
			] 
		);
		$this->assertFalse( Gift_Subscriptions::set_cart_gift( true ), 'A gift is bought on its own.' );

		$this->stub_cart( [ 'item' => $this->gift_cart_item() ] );
		$this->assertFalse( Gift_Subscriptions::set_cart_gift( false ), 'A gift from the picker stays a gift.' );
		$this->assertTrue( Gift_Subscriptions::is_gift_cart() );
		$this->assertFalse( Gift_Subscriptions::is_checkbox_gift_cart() );

		Gift_Subscriptions::update_setting( false );
		$this->stub_cart( [ 'item' => $plan ] );
		$this->assertFalse( Gift_Subscriptions::set_cart_gift( true ), 'No gifts while gifts are off.' );
	}

	/**
	 * While gifts are on, a cart can't check out a gift made with the gifting
	 * extension alone, which would renew on the giver's card. Our gifts, renewals and
	 * resubscriptions of earlier gifts, and every cart while gifts are off, check out.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_cart_refuses_a_renewing_gift_while_gifts_are_on() {
		Gift_Subscriptions::update_setting( true );
		$extension_gift = [
			'product_id'                 => self::MONTHLY,
			'variation_id'               => 0,
			'wcsg_gift_recipients_email' => 'sam.okafor@yourgroovydomain.com',
		];

		$this->stub_cart( [ $extension_gift ] );
		Gift_Subscriptions::check_cart_items();
		$this->assertSame( [ 'error' ], array_values( $this->get_notices() ) );

		$this->stub_cart( [ $extension_gift + [ Gift_Subscriptions::CART_ITEM_KEY => 1 ] ] );
		Gift_Subscriptions::check_cart_items();
		$this->assertSame( [], $this->get_notices(), 'Our gift checks out.' );

		$this->stub_cart( [ $extension_gift + [ 'subscription_resubscribe' => [ 'subscription_id' => 1 ] ] ] );
		Gift_Subscriptions::check_cart_items();
		$this->assertSame( [], $this->get_notices(), 'An earlier gift can be resubscribed to.' );

		Gift_Subscriptions::update_setting( false );
		$this->stub_cart( [ $extension_gift ] );
		Gift_Subscriptions::check_cart_items();
		$this->assertSame( [], $this->get_notices(), 'With gifts off, the extension’s gift checks out.' );
	}

	/**
	 * A plan with a seven-day free trial.
	 *
	 * @return WC_Product
	 */
	private function create_trial_plan(): WC_Product {
		return wc_create_mock_product(
			[
				'id'   => 9714,
				'name' => 'Digital access with a trial',
				'type' => 'subscription',
				'meta' => [
					'_subscription_trial_length' => 7,
					'_subscription_trial_period' => 'day',
				],
			]
		);
	}

	/**
	 * A plan with a free trial can be given. The gift in the cart has no trial, so the
	 * giver pays for the billing period it covers, while the plan keeps its trial for
	 * anyone who buys it for themselves.
	 */
	public function test_a_plan_with_a_trial_is_given_without_its_trial() {
		Gift_Subscriptions::update_setting( true );
		$plan = $this->create_trial_plan();

		$this->assertTrue( Gift_Subscriptions::is_giftable_product( 9714 ) );
		$this->assertTrue( Gift_Subscriptions::filter_giftable_product( true, $plan ) );

		$gift = Gift_Subscriptions::apply_gift_terms( $this->gift_cart_item( 9714 ) + [ 'data' => clone $plan ] );
		$this->assertSame( 0, WC_Subscriptions_Product::get_trial_length( $gift['data'] ), 'The gift has no trial.' );
		$this->assertSame( 7, WC_Subscriptions_Product::get_trial_length( $plan ), 'The plan keeps its trial.' );

		$own = Gift_Subscriptions::apply_gift_terms(
			[
				'product_id'   => 9714,
				'variation_id' => 0,
				'data'         => clone $plan,
			]
		);
		$this->assertSame( 7, WC_Subscriptions_Product::get_trial_length( $own['data'] ), 'A plan bought for oneself keeps its trial.' );

		$this->assertSame( 10, has_filter( 'woocommerce_add_cart_item', [ Gift_Subscriptions::class, 'apply_gift_terms' ] ), 'A gift added to the cart has no trial.' );
		$this->assertSame( 20, has_filter( 'woocommerce_get_cart_item_from_session', [ Gift_Subscriptions::class, 'apply_gift_terms' ] ), 'Nor once the cart is loaded again.' );
	}

	/**
	 * Ticking "This is a gift" takes the trial off the plan in the cart; unticking puts
	 * it back.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_gift_checkbox_takes_the_trial_off_and_back_on() {
		Gift_Subscriptions::update_setting( true );
		$plan = $this->create_trial_plan();
		$this->stub_cart(
			[
				'item' => [
					'product_id'   => 9714,
					'variation_id' => 0,
					'data'         => clone $plan,
				],
			]
		);

		$this->assertTrue( Gift_Subscriptions::set_cart_gift( true ) );
		$this->assertSame( 0, WC_Subscriptions_Product::get_trial_length( WC()->cart->cart_contents['item']['data'] ) );

		$this->assertTrue( Gift_Subscriptions::set_cart_gift( false ) );
		$this->assertSame( 7, WC_Subscriptions_Product::get_trial_length( WC()->cart->cart_contents['item']['data'] ) );
	}

	/**
	 * A gift's line item loses the trial flag WooCommerce Subscriptions takes from the
	 * plan, which would count the whole payment as a sign-up fee. Other line items keep it.
	 */
	public function test_gift_line_item_has_no_trial_flag() {
		$this->create_trial_plan();
		$gift = new WC_Order_Item_Product(
			[
				'product_id' => 9714,
				'meta'       => [ '_has_trial' => 'true' ],
			]
		);
		$own  = new WC_Order_Item_Product(
			[
				'product_id' => 9714,
				'meta'       => [ '_has_trial' => 'true' ],
			]
		);

		Gift_Subscriptions::mark_line_item( $gift, 'gift', $this->gift_cart_item( 9714 ) );
		Gift_Subscriptions::mark_line_item( $own, 'own', [ 'product_id' => 9714 ] );

		$this->assertSame( '1', $gift->get_meta( Gift_Subscriptions::META_GIFT ) );
		$this->assertSame( '', $gift->get_meta( '_has_trial' ) );
		$this->assertSame( 'true', $own->get_meta( '_has_trial' ) );
		$this->assertSame( '', $own->get_meta( Gift_Subscriptions::META_GIFT ) );
		$this->assertSame( 20, has_action( 'woocommerce_checkout_create_order_line_item', [ Gift_Subscriptions::class, 'mark_line_item' ] ), 'It runs after WooCommerce Subscriptions sets the flag.' );
	}

	/**
	 * A paid gift of a plan with a trial isn't taken for a free one, and once started it
	 * runs one billing period, with no trial.
	 */
	public function test_paid_gift_of_a_trial_plan_runs_one_billing_period() {
		Gift_Subscriptions::update_setting( true );
		$this->create_trial_plan();
		$order = wc_create_order(
			[
				'status'      => 'processing',
				'customer_id' => $this->giver_id,
				'total'       => 8,
			]
		);
		$gift  = $this->create_subscription(
			[
				'product_id'   => 9714,
				'parent_order' => $order,
				'parent_id'    => $order->get_id(),
				'meta'         => [
					Gift_Subscriptions::META_GIFT   => '1',
					'_recipient_user'               => (string) $this->recipient_id,
					'_recipient_user_email_address' => 'sam.okafor@yourgroovydomain.com',
				],
			]
		);
		WCS_Gifting::$recipients[ $gift->get_id() ] = $this->recipient_id;

		Gift_Subscriptions::prepare_paid_gifts( $order->get_id() );
		$this->assertTrue( $gift->has_status( 'pending' ), 'The gift isn’t canceled as free.' );
		$this->assertNotEmpty( $gift->get_meta( Gift_Subscriptions::META_PAID ) );

		$this->assertTrue( Gift_Subscriptions::activate( $gift ) );
		$this->assertSame( 0, $gift->get_time( 'trial_end' ) );
		$this->assertSame( wcs_add_time( 1, 'month', $gift->get_time( 'start' ) ), $gift->get_time( 'end' ) );
	}

	/**
	 * A gift can be checked out for nothing, with a coupon, until the giver has given as many
	 * free gifts as allowed today. An address with too many unopened gifts is refused on its
	 * field.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_checkout_limits_gifts() {
		Gift_Subscriptions::update_setting( true );
		$_POST[ Gift_Subscriptions::FIELD_FIRST_NAME ] = 'Sam';
		$_POST[ Gift_Subscriptions::FIELD_LAST_NAME ]  = 'Okafor';

		$this->stub_cart( [ $this->gift_cart_item() ], 8 );
		$errors = new WP_Error();
		Gift_Subscriptions::validate_checkout( [], $errors );
		$this->assertSame( [], $errors->get_error_codes() );

		$this->stub_cart( [ $this->gift_cart_item() ], 0 );
		$errors = new WP_Error();
		Gift_Subscriptions::validate_checkout( [], $errors );
		$this->assertSame( [], $errors->get_error_codes() );

		wp_set_current_user( $this->giver_id );
		$this->create_recent_gifts( 2, 0 );
		$errors = new WP_Error();
		Gift_Subscriptions::validate_checkout( [], $errors );
		$this->assertSame( [ 'newspack_gift_limit' ], $errors->get_error_codes() );

		$this->stub_cart( [ $this->gift_cart_item() ], 8 );
		$_POST['wcsg_gift_recipients_email'] = 'sam.okafor@yourgroovydomain.com';
		$errors                              = new WP_Error();
		Gift_Subscriptions::validate_checkout( [], $errors );
		$this->assertSame( [], $errors->get_error_codes() );

		$this->create_waiting_gift( [ 'customer_id' => $this->recipient_id ] );
		$this->create_waiting_gift();
		$this->create_waiting_gift();
		$errors = new WP_Error();
		Gift_Subscriptions::validate_checkout( [], $errors );
		$this->assertSame( [ 'newspack_gift_recipient_limit' ], $errors->get_error_codes() );
		$this->assertSame( [ 'id' => 'wcsg_gift_recipients_email' ], $errors->get_error_data( 'newspack_gift_recipient_limit' ) );
	}

	/**
	 * Following the gift link signed out opens nothing by itself, even from a
	 * page of this site: the key isn't spent, the gift still waits, and nobody
	 * is signed in.
	 */
	public function test_following_the_link_opens_nothing_by_itself() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift );
		add_filter( 'newspack_reader_activation_should_render_auth', '__return_false' );
		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $gift->get_id() . ':' . self::KEY; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE

		$this->visit_account_page( [ Gift_Subscriptions::LINK_GIFT_ARG => $gift->get_id() ] );
		remove_filter( 'newspack_reader_activation_should_render_auth', '__return_false' );

		$this->assertSame( self::hash_key(), $gift->get_meta( Gift_Subscriptions::META_KEY ) );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );
		$this->assertSame( 0, get_current_user_id() );
	}

	/**
	 * Someone signed in to another account who follows the gift link is told
	 * so, and the link keeps working for the recipient.
	 */
	public function test_following_the_link_signed_in_as_someone_else() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift, true );
		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $gift->get_id() . ':' . self::KEY; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		wp_set_current_user( $this->giver_id );

		$this->visit_account_page( [ Gift_Subscriptions::LINK_GIFT_ARG => $gift->get_id() ] );

		$this->assertSame( [ Gift_Subscriptions::get_link_notice( 'signed-in' ) => 'notice' ], $this->get_notices() );
		$this->assertSame( self::hash_key(), $gift->get_meta( Gift_Subscriptions::META_KEY ) );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );
		$this->assertSame( $this->giver_id, get_current_user_id() );
	}

	/**
	 * A signed-out reader who follows the link to a gift for an account that existed before
	 * it goes straight to the sign-in modal on the homepage, which brings them back to the
	 * gift with its "Start gift" confirmation open. The key stays in the gift link cookie,
	 * out of every address, and nothing opens or signs in.
	 */
	public function test_signed_out_link_visit_opens_the_sign_in_modal() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift );
		$link = $gift->get_id() . ':' . self::KEY;
		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $link; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		remove_all_actions( 'wp_footer' );

		$url = $this->get_redirect(
			function () use ( $gift ) {
				$this->visit_account_page( [ Gift_Subscriptions::LINK_GIFT_ARG => $gift->get_id() ] );
			}
		);

		$this->assertSame( Gift_Subscriptions::get_sign_in_url( $gift ), $url );
		$this->assertSame( home_url( '/' ), strtok( $url, '?' ) );
		$this->assertSame( 'signin_modal', wp_parse_url( $url, PHP_URL_FRAGMENT ) );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( $this->get_start_url( $gift ), rawurldecode( $query['redirect'] ) );
		$this->assertStringNotContainsString( self::KEY, rawurldecode( $url ) );
		$this->assertStringNotContainsString( Gift_Subscriptions::LINK_KEY_ARG, rawurldecode( $url ) );
		$this->assertSame( $link, $_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] ?? '', 'The gift link cookie is kept.' ); // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$this->assertFalse( has_action( 'wp_footer' ), 'No "Start gift" dialog.' );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertSame( self::hash_key(), $gift->get_meta( Gift_Subscriptions::META_KEY ) );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );
	}

	/**
	 * Without the sign-in modal, a signed-out reader who follows the gift link gets the
	 * "Start gift" dialog on My Account.
	 */
	public function test_link_visit_keeps_the_dialog_without_the_modal() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift );
		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $gift->get_id() . ':' . self::KEY; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE

		add_filter( 'newspack_reader_activation_should_render_auth', '__return_false' );
		$footer = $this->visit_link_without_redirect( $gift );
		remove_filter( 'newspack_reader_activation_should_render_auth', '__return_false' );

		$this->assertStringContainsString( 'value="' . Gift_Subscriptions::OPEN_ACTION . '"', $footer );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );
	}

	/**
	 * A signed-out reader who follows the link to the account the gift created lands on the
	 * homepage with the "Start gift" dialog open over it, as many times as they follow it:
	 * nobody is signed in or verified, the key isn't spent and stays out of every address,
	 * and nothing starts.
	 */
	public function test_link_visit_shows_the_account_the_gift_created_its_dialog_over_the_homepage() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift, true );
		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $gift->get_id() . ':' . self::KEY; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE

		foreach ( [ 'first', 'second' ] as $visit ) {
			$GLOBALS['wp_the_query'] = new WP_Query();
			$GLOBALS['wp_query']     = $GLOBALS['wp_the_query']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			remove_all_actions( 'wp_footer' );
			$url = $this->get_redirect(
				function () use ( $gift ) {
					$this->visit_account_page( [ Gift_Subscriptions::LINK_GIFT_ARG => $gift->get_id() ] );
				}
			);
			$this->assertSame( add_query_arg( Gift_Subscriptions::LINK_GIFT_ARG, $gift->get_id(), home_url( '/' ) ), $url, $visit );
			$this->assertFalse( has_action( 'wp_footer' ), $visit . ': no dialog over the signed-out account page.' );

			$footer = $this->visit_homepage( $url );

			$this->assertStringContainsString( 'value="' . Gift_Subscriptions::OPEN_ACTION . '"', $footer, $visit );
			$this->assertMatchesRegularExpression( '/<input[^>]* name="' . Gift_Subscriptions::LINK_GIFT_ARG . '"[^>]* value="' . $gift->get_id() . '"/', $footer, $visit );
			$this->assertStringNotContainsString( self::KEY, $footer . $url, $visit );
			$this->assertSame( 0, get_current_user_id(), $visit . ': following the link signs no one in.' );
			$this->assertFalse( Reader_Activation::is_reader_verified( get_userdata( $this->recipient_id ) ), $visit );
			$this->assertSame( self::hash_key(), $gift->get_meta( Gift_Subscriptions::META_KEY ), $visit );
			$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ), $visit );
		}
	}

	/**
	 * The homepage shows a gift's dialog only for the signed-out recipient who just followed
	 * its link. Anyone else who reaches it with the gift's ID goes to My Account, which says
	 * what to do.
	 */
	public function test_homepage_shows_the_dialog_only_for_the_link_just_followed() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift, true );
		$account_url = add_query_arg( Gift_Subscriptions::LINK_GIFT_ARG, $gift->get_id(), wc_get_account_endpoint_url( 'subscriptions' ) );
		$this->go_to( Gift_Subscriptions::get_open_dialog_url( $gift ) );

		$this->assertSame( $account_url, $this->get_redirect( [ Gift_Subscriptions::class, 'process_homepage_link_visit' ] ), 'Without the gift link cookie.' );

		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $gift->get_id() . ':' . self::KEY; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		wp_set_current_user( $this->recipient_id );
		$this->assertSame( $account_url, $this->get_redirect( [ Gift_Subscriptions::class, 'process_homepage_link_visit' ] ), 'Signed in.' );

		wp_set_current_user( 0 );
		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $gift->get_id() . ':wrong-key'; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		$this->assertSame( $account_url, $this->get_redirect( [ Gift_Subscriptions::class, 'process_homepage_link_visit' ] ), 'With the gift\'s own ID but a wrong key.' );
		$this->assertFalse( has_filter( 'newspack_popups_assess_has_disabled_popups', '__return_true' ) );

		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $gift->get_id() . ':' . self::KEY; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		$gift->delete_meta_data( Gift_Subscriptions::META_CREATED_ACCOUNT );
		$this->assertSame( $account_url, $this->get_redirect( [ Gift_Subscriptions::class, 'process_homepage_link_visit' ] ), 'For an account the link can\'t sign in.' );
		$this->assertFalse( has_filter( 'newspack_popups_assess_has_disabled_popups', '__return_true' ) );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );
	}

	/**
	 * The homepage dialog turns campaign prompts off for its request, and shows even when a
	 * site's filter hides the sign-in modal on the homepage only, which would otherwise loop
	 * between the homepage and My Account.
	 */
	public function test_homepage_dialog_turns_prompts_off_and_ignores_the_modal_on_the_homepage() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift, true );
		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $gift->get_id() . ':' . self::KEY; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		$url = Gift_Subscriptions::get_open_dialog_url( $gift );

		$hide = function ( $render ) {
			return is_front_page() ? false : $render;
		};
		add_filter( 'newspack_reader_activation_should_render_auth', $hide );
		$footer = $this->visit_homepage( $url );

		$this->assertTrue( is_front_page() );
		$this->assertStringContainsString( 'value="' . Gift_Subscriptions::OPEN_ACTION . '"', $footer );
		$this->assertNotFalse( has_filter( 'newspack_popups_assess_has_disabled_popups', '__return_true' ) );
	}

	/**
	 * Without the sign-in modal, the account the gift created gets the "Start gift" dialog
	 * on My Account, and following the link signs no one in there either.
	 */
	public function test_link_visit_shows_the_account_the_gift_created_its_dialog_without_the_modal() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift, true );
		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $gift->get_id() . ':' . self::KEY; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE

		add_filter( 'newspack_reader_activation_should_render_auth', '__return_false' );
		try {
			$footer = $this->visit_link_without_redirect( $gift );
		} finally {
			remove_filter( 'newspack_reader_activation_should_render_auth', '__return_false' );
		}

		$this->assertStringContainsString( 'value="' . Gift_Subscriptions::OPEN_ACTION . '"', $footer );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertSame( self::hash_key(), $gift->get_meta( Gift_Subscriptions::META_KEY ) );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );
	}

	/**
	 * "Start gift" in the dialog signs in the account the gift created, verifies it and
	 * starts the gift in one step, spends the key, and lands the reader on their
	 * Subscriptions page with the gift's "started" notice. That sign-in isn't the account
	 * being used another way.
	 */
	public function test_start_from_the_dialog_signs_in_and_starts_the_gift() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift, true );
		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $gift->get_id() . ':' . self::KEY; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		$_POST[ Gift_Subscriptions::LINK_GIFT_ARG ] = (string) $gift->get_id();

		$url = $this->get_redirect( [ Gift_Subscriptions::class, 'process_open_link' ] );

		$this->assertSame( wc_get_account_endpoint_url( 'subscriptions' ), strtok( $url, '?' ) );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( 'started', $query[ Gift_Subscriptions::NOTICE_QUERY_ARG ] ?? '' );
		$this->assertSame( (string) $gift->get_id(), $query['gift'] ?? '' );
		$this->assertSame( $this->recipient_id, get_current_user_id() );
		$this->assertTrue( Reader_Activation::is_reader_verified( get_userdata( $this->recipient_id ) ) );
		$this->assertEmpty( get_user_meta( $this->recipient_id, Gift_Subscriptions::USER_META_SIGNED_IN, true ) );
		$this->assertTrue( $gift->has_status( 'active' ) );
		$this->assertSame( '', (string) $gift->get_meta( Gift_Subscriptions::META_KEY ) );
	}

	/**
	 * When signing in the account the gift created fails, "Start gift" stops there: the
	 * reader is sent to sign in, and the gift still waits with its key unspent.
	 */
	public function test_start_stops_when_signing_in_fails() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift, true );
		$refuse_sign_in = function ( $is_reader ) {
			return in_array( 'set_current_reader', array_column( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ), 'function' ), true ) ? false : $is_reader; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
		};
		add_filter( 'newspack_is_user_reader', $refuse_sign_in );
		try {
			$url = Gift_Subscriptions::open_gift( $gift->get_id(), self::KEY );
		} finally {
			remove_filter( 'newspack_is_user_reader', $refuse_sign_in );
		}

		$this->assertSame( Gift_Subscriptions::get_sign_in_url( $gift ), $url );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertFalse( Reader_Activation::is_reader_verified( get_userdata( $this->recipient_id ) ) );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );
		$this->assertSame( self::hash_key(), $gift->get_meta( Gift_Subscriptions::META_KEY ) );
	}

	/**
	 * A signed-in reader who follows the gift link never goes to the sign-in modal: the
	 * recipient lands on their gift, and anyone else is asked to sign out.
	 */
	public function test_signed_in_link_visit_never_opens_the_sign_in_modal() {
		$this->verify_recipient();
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift );

		foreach ( [ $this->giver_id, $this->recipient_id ] as $user_id ) {
			$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $gift->get_id() . ':' . self::KEY; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
			$GLOBALS['wc_mock_notices']                 = [];
			wp_set_current_user( $user_id );

			$footer = $this->visit_link_without_redirect( $gift );

			$this->assertStringNotContainsString( Gift_Subscriptions::OPEN_ACTION, $footer );
			$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );
		}
		$this->assertSame( [], $this->get_notices(), 'The recipient lands on the gift.' );
		$this->assertArrayNotHasKey( Gift_Subscriptions::LINK_COOKIE, $_COOKIE ); // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
	}

	/**
	 * A recipient signed in to an account that still has to verify its email address is
	 * asked to verify when they follow the gift link, and nothing starts the gift before
	 * they do: not the link, not the "Start gift" form, not the link's own dialog. The
	 * gift link cookie stays, and the key isn't spent. Only a gift link without the key from
	 * the email gets here: the key proves the recipient has the address.
	 */
	public function test_unverified_recipient_must_verify_before_the_gift_starts() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift );
		$link = $gift->get_id() . ':not-the-key-from-the-email';
		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $link; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		wp_set_current_user( $this->recipient_id );
		$this->assertTrue( Gift_Subscriptions::must_verify( $this->recipient_id ), 'Sanity: the recipient is unverified.' );

		$this->set_permalink_structure( '/%postname%/' );
		$page_id = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_name'  => 'my-account',
				'post_title' => 'My Account',
			]
		);
		update_option( \Newspack\My_Account::PAGE_ID_OPTION, $page_id );
		$on_site = fn() => get_permalink( $page_id );
		add_filter( 'newspack_test_wc_account_url', $on_site );
		$url = $this->get_redirect(
			function () use ( $gift ) {
				$this->visit_account_page( [ Gift_Subscriptions::LINK_GIFT_ARG => $gift->get_id() ] );
			}
		);
		$expected_return = $this->get_start_url( $gift );
		remove_filter( 'newspack_test_wc_account_url', $on_site );
		delete_option( \Newspack\My_Account::PAGE_ID_OPTION );
		$this->set_permalink_structure( '' );

		$this->assertSame( home_url( '/' ), strtok( $url, '?' ) );
		$this->assertSame( 'verify_modal', wp_parse_url( $url, PHP_URL_FRAGMENT ), 'The homepage verify modal opens.' );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( $expected_return, rawurldecode( $query['redirect'] ), 'It returns to the gift.' );
		$this->assertStringNotContainsString( self::KEY, rawurldecode( $url ) );

		add_filter( 'newspack_reader_activation_should_render_auth', '__return_false' );
		$footer = $this->visit_link_without_redirect( $gift );
		remove_filter( 'newspack_reader_activation_should_render_auth', '__return_false' );

		$this->assertSame( [], $this->get_notices(), 'Nothing waits in the session to show up after the reader verifies.' );
		$this->assertStringNotContainsString( Gift_Subscriptions::OPEN_ACTION, $footer );
		$this->assertSame( $link, $_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] ?? '', 'The gift link cookie stays.' ); // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		$this->assertFalse( Gift_Subscriptions::start_gift( $gift, $this->recipient_id ) );

		$_POST = [
			Gift_Subscriptions::FORM_ACTION_FIELD => 'start',
			'subscription_id'                     => (string) $gift->get_id(),
			'_wpnonce'                            => wp_create_nonce( Gift_Subscriptions::FORM_ACTION_FIELD . '_start_' . $gift->get_id() ),
		];
		$this->get_redirect(
			function () {
				$this->visit_account_page();
			}
		);
		$_POST = [];

		$this->assertSame( Gift_Subscriptions::get_start_url( $gift ), Gift_Subscriptions::open_gift( $gift->get_id(), self::KEY ) );
		$this->assertFalse( Reader_Activation::is_reader_verified( get_userdata( $this->recipient_id ) ), 'The link verifies nobody signed in.' );
		$this->assertSame( self::hash_key(), $gift->get_meta( Gift_Subscriptions::META_KEY ) );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );
	}

	/**
	 * The email that verifies a recipient who followed the gift link brings them back to
	 * the gift with its "Start gift" confirmation open. Without the gift link cookie, for
	 * anyone else, or once the gift has started, it goes where it always did.
	 */
	public function test_verification_email_brings_the_recipient_back_to_the_gift() {
		$gift        = $this->create_waiting_gift();
		$account_url = wc_get_account_endpoint_url( 'dashboard' );
		$filter      = 'newspack_reader_activation_verification_redirect_url';

		$this->assertSame( $account_url, apply_filters( $filter, $account_url, get_userdata( $this->recipient_id ) ), 'Without the cookie.' );

		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $gift->get_id() . ':' . self::KEY; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		$url = apply_filters( $filter, $account_url, get_userdata( $this->recipient_id ) );

		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( strtok( $account_url, '?' ), strtok( $url, '?' ) );
		$this->assertSame( Gift_Subscriptions::get_start_url( $gift ), rawurldecode( $query['redirect'] ) );
		$this->assertStringNotContainsString( self::KEY, rawurldecode( $url ) );
		$this->assertSame( $account_url, apply_filters( $filter, $account_url, get_userdata( $this->giver_id ) ), 'For anyone else.' );

		Gift_Subscriptions::activate( $gift );
		$this->assertSame( $account_url, apply_filters( $filter, $account_url, get_userdata( $this->recipient_id ) ), 'Once the gift started.' );
	}

	/**
	 * Once verified, the recipient lands on their gift as any signed-in recipient does:
	 * no prompt to verify, and the gift link cookie is spent.
	 */
	public function test_verified_recipient_lands_on_the_gift() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift );
		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $gift->get_id() . ':' . self::KEY; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		wp_set_current_user( $this->recipient_id );
		Reader_Activation::set_reader_verified( $this->recipient_id );
		$GLOBALS['wc_mock_notices'] = [];

		$this->visit_link_without_redirect( $gift );

		$this->assertSame( [], $this->get_notices() );
		$this->assertArrayNotHasKey( Gift_Subscriptions::LINK_COOKIE, $_COOKIE ); // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		$this->assertTrue( Gift_Subscriptions::start_gift( $gift, $this->recipient_id ) );
	}

	/**
	 * The key in the gift email proves the recipient has the address, so a recipient
	 * signed in and unverified who follows it is verified and lands on their gift.
	 */
	public function test_valid_key_verifies_the_signed_in_recipient() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift );
		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $gift->get_id() . ':' . self::KEY; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		wp_set_current_user( $this->recipient_id );
		$this->assertTrue( Gift_Subscriptions::must_verify( $this->recipient_id ), 'Sanity: the recipient is unverified.' );

		$this->visit_link_without_redirect( $gift );

		$this->assertTrue( Reader_Activation::is_reader_verified( get_userdata( $this->recipient_id ) ) );
		$this->assertFalse( Gift_Subscriptions::must_verify( $this->recipient_id ) );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ), 'The gift still waits for the recipient to start it.' );
		$this->assertTrue( Gift_Subscriptions::start_gift( $gift, $this->recipient_id ) );
	}

	/**
	 * Following the key does not verify anyone but the recipient.
	 */
	public function test_valid_key_does_not_verify_another_signed_in_reader() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift );
		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $gift->get_id() . ':' . self::KEY; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		Reader_Activation::add_default_reader_metadata( $this->giver_id );
		wp_set_current_user( $this->giver_id );
		$this->assertTrue( Gift_Subscriptions::must_verify( $this->giver_id ), 'Sanity: the giver is unverified.' );

		$this->visit_link_without_redirect( $gift );

		$this->assertTrue( Gift_Subscriptions::must_verify( $this->giver_id ) );
		$this->assertTrue( Gift_Subscriptions::must_verify( $this->recipient_id ) );
	}

	/**
	 * Without the key from the email, or with a wrong one, an unverified recipient is
	 * still sent to verify.
	 */
	public function test_missing_or_wrong_key_still_sends_the_recipient_to_verify() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift );
		wp_set_current_user( $this->recipient_id );

		foreach ( [ $gift->get_id() . ':wrong-key', (string) $gift->get_id() ] as $cookie ) {
			$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $cookie; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
			$this->set_permalink_structure( '/%postname%/' );
			$page_id = self::factory()->post->create(
				[
					'post_type'  => 'page',
					'post_name'  => 'my-account',
					'post_title' => 'My Account',
				]
			);
			update_option( \Newspack\My_Account::PAGE_ID_OPTION, $page_id );
			$on_site = fn() => get_permalink( $page_id );
			add_filter( 'newspack_test_wc_account_url', $on_site );
			$url = $this->get_redirect(
				function () use ( $gift ) {
					$this->visit_account_page( [ Gift_Subscriptions::LINK_GIFT_ARG => $gift->get_id() ] );
				}
			);
			remove_filter( 'newspack_test_wc_account_url', $on_site );
			delete_option( \Newspack\My_Account::PAGE_ID_OPTION );
			$this->set_permalink_structure( '' );

			$this->assertSame( 'verify_modal', wp_parse_url( $url, PHP_URL_FRAGMENT ) );
			$this->assertTrue( Gift_Subscriptions::must_verify( $this->recipient_id ) );
		}
	}

	/**
	 * Load the homepage a gift link sent the reader to, and return what it prints in its footer.
	 *
	 * @param string $url Homepage address, with the gift's ID.
	 * @return string
	 * @throws RuntimeException When the visit redirects.
	 */
	private function visit_homepage( string $url ): string {
		$refuse = function ( $location ) {
			throw new RuntimeException( 'Unexpected redirect to ' . $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		};
		$this->go_to( $url );
		$GLOBALS['newspack_test_is_account_page'] = false;
		remove_all_actions( 'wp_footer' );
		add_filter( 'wp_redirect', $refuse );
		try {
			Gift_Subscriptions::process_homepage_link_visit();
		} finally {
			remove_filter( 'wp_redirect', $refuse );
		}
		return $this->capture(
			function () {
				do_action( 'wp_footer' );
			}
		);
	}

	/**
	 * Follow a gift link that must not redirect, and return what the page prints in its footer.
	 *
	 * @param WC_Subscription $gift Gift.
	 * @return string
	 * @throws RuntimeException When the visit redirects.
	 */
	private function visit_link_without_redirect( WC_Subscription $gift ): string {
		$refuse = function ( $url ) {
			throw new RuntimeException( 'Unexpected redirect to ' . $url ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		};
		remove_all_actions( 'wp_footer' );
		add_filter( 'wp_redirect', $refuse );
		try {
			$this->visit_account_page( [ Gift_Subscriptions::LINK_GIFT_ARG => $gift->get_id() ] );
		} finally {
			remove_filter( 'wp_redirect', $refuse );
		}
		return $this->capture(
			function () {
				do_action( 'wp_footer' );
			}
		);
	}

	/**
	 * Markup a callback prints.
	 *
	 * @param callable $render Callback.
	 * @return string
	 */
	private function capture( callable $render ): string {
		ob_start();
		$render();
		return (string) ob_get_clean();
	}

	/**
	 * Gift callouts use the standard box padding, start their content on the left, and size
	 * their buttons like the other My Account buttons.
	 */
	public function test_callouts_are_compact_with_small_buttons() {
		$gift = $this->create_waiting_gift();

		$html = $this->capture( fn() => My_Account_Gift_Subscriptions::render_waiting_callout( $gift ) );

		$this->assertStringContainsString( 'newspack-my-account__callout', $html );
		$this->assertStringNotContainsString( 'newspack-ui__box--large', $html );
		$this->assertMatchesRegularExpression( '/<button[^>]*newspack-ui__button--small[^>]*data-newspack-my-account-modal=/', $html );
	}

	/**
	 * Both dialogs that start a gift submit with a "Start gift" button and close with a
	 * "Not now" link under it, styled as a newspack-ui link, not a button.
	 */
	public function test_start_gift_dialogs_offer_not_now_as_a_link() {
		$gift = $this->create_waiting_gift();
		wp_set_current_user( $this->recipient_id );

		$dialogs = [
			'confirm' => $this->capture( fn() => My_Account_Gift_Subscriptions::render_waiting_callout( $gift ) ),
			'open'    => $this->capture( fn() => My_Account_Gift_Subscriptions::render_open_dialog( $gift ) ),
		];
		foreach ( $dialogs as $name => $html ) {
			$form = substr( $html, (int) strpos( $html, '<form' ), (int) strpos( $html, '</form>' ) - (int) strpos( $html, '<form' ) );
			$this->assertMatchesRegularExpression( '/<button class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide" type="submit">Start gift<\/button>/', $form, $name );
			$this->assertMatchesRegularExpression( '/<button class="newspack-ui__link newspack-ui__modal__close" type="button">Not now<\/button>/', $form, $name );
			$this->assertSame( 1, substr_count( $html, 'Not now' ), $name . ': no ghost button as well.' );
		}
	}

	/**
	 * The giver's resend button is a small button too.
	 */
	public function test_resend_button_is_small() {
		$gift = $this->create_waiting_gift();
		wp_set_current_user( $this->giver_id );

		$html = $this->capture( fn() => load_template( NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/gift-subscription.php', false, [ 'subscription' => $gift ] ) );

		$this->assertMatchesRegularExpression( '/<button type="submit" class="[^"]*newspack-ui__button--small[^"]*">/', $html );
	}

	/**
	 * Each row of the gifts a reader gave shows its state as a status indicator, an icon and
	 * a label, in the four states a giver cares about, colored as the gift page's badge. An
	 * ended gift is neutral, as a canceled one is.
	 */
	public function test_given_gifts_show_status_indicators_colored_like_the_gift_page() {
		$sent = $this->create_waiting_gift();

		$unpaid = $this->create_waiting_gift();
		$unpaid->delete_meta_data( Gift_Subscriptions::META_PAID );
		$unpaid->get_parent()->data['status'] = 'pending';

		$opened = $this->create_waiting_gift();
		$opened->update_meta_data( Gift_Subscriptions::META_OPENED, time() );
		$opened->set_status( 'active' );

		$ended = $this->create_waiting_gift();
		$ended->update_meta_data( Gift_Subscriptions::META_OPENED, time() - YEAR_IN_SECONDS );
		$ended->set_status( 'expired' );

		$expected = [
			[ $unpaid, 'warning', 'Unpaid' ],
			[ $sent, '', 'Unopened' ],
			[ $opened, 'success', 'Opened' ],
			[ $ended, '', 'Ended' ],
		];
		foreach ( $expected as [ $gift, $modifier, $label ] ) {
			$html = $this->capture( fn() => My_Account_Gift_Subscriptions::render_given_row( $gift ) );
			$this->assertStringNotContainsString( 'newspack-ui__badge', $html, $label );
			$class = 'newspack-ui__status' . ( $modifier ? ' newspack-ui__status--' . $modifier : '' );
			$this->assertMatchesRegularExpression( '/<span class="' . preg_quote( $class, '/' ) . '"><svg.*?<\/svg>' . preg_quote( $label, '/' ) . '<\/span>/s', $html, $label );

			wp_set_current_user( $this->giver_id );
			$page = $this->capture( fn() => load_template( NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/gift-subscription.php', false, [ 'subscription' => $gift ] ) );
			$this->assertStringContainsString( 'newspack-ui__badge--' . ( $modifier ? $modifier : 'secondary' ) . '">' . $label . '</span>', $page, 'The gift page badge takes the same color.' );
			$this->assertSame( 1, substr_count( $page, '>' . $label . '<' ), 'The gift page shows its state once.' );
		}

		wp_set_current_user( $this->recipient_id );
		$page = $this->capture( fn() => load_template( NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/gift-subscription.php', false, [ 'subscription' => $ended ] ) );
		$this->assertStringContainsString( 'newspack-ui__badge--secondary">Ended</span>', $page, 'The recipient reads their ended gift as neutral, as on its card.' );
	}

	/**
	 * The giver never sees "Active": an opened gift reads as opened, whether or not it still runs.
	 */
	public function test_giver_labels_leave_out_active() {
		$labels = array_map( [ Gift_Subscriptions::class, 'get_state_label' ], [ 'unpaid', 'sent', 'active', 'ended' ] );

		$this->assertSame( [ 'Unpaid', 'Unopened', 'Opened', 'Ended' ], $labels );
		$this->assertSame( 'Active', Gift_Subscriptions::get_state_label( 'active', false ), 'The recipient still sees their gift as active.' );
	}

	/**
	 * The gifts a reader gave sit right under the "Give a subscription" callout, in the same
	 * section, without a heading of their own: the table is named for screen readers only.
	 */
	public function test_gifts_given_sit_under_the_give_callout() {
		Gift_Subscriptions::update_setting( true );
		$this->create_waiting_gift();
		$this->create_own_subscription( $this->giver_id );
		wp_set_current_user( $this->giver_id );

		$html = $this->capture( fn() => wc_get_template( 'myaccount/my-subscriptions.php', [ 'current_page' => 1 ] ) );

		$this->assertSame( 1, preg_match( '/<section class="[^"]*newspack-my-account__subscriptions--give">(.*?)<\/section>/s', $html, $section ), 'One section holds both.' );
		$give    = strpos( $section[1], '<h2>Give a subscription</h2>' );
		$callout = strpos( $section[1], 'newspack-my-account__callout' );
		$table   = strpos( $section[1], 'woocommerce-orders-table--gifts' );
		$this->assertNotFalse( $give, 'The Give heading shows.' );
		$this->assertNotFalse( $table, 'The gifts given show.' );
		$this->assertTrue( $give < $callout && $callout < $table, 'Heading, then callout, then table.' );
		$this->assertStringNotContainsString( '<h2 id="newspack-my-account__gifts-given-heading">', $html, 'No visible heading for the table.' );
		$this->assertStringContainsString( '<caption class="screen-reader-text">Gifts you’ve given</caption>', $section[1] );
	}

	/**
	 * The "Give a subscription" callout shows the default description until the publisher
	 * writes one, then theirs, escaped.
	 */
	public function test_give_callout_description_default_and_custom() {
		Gift_Subscriptions::update_setting( true );
		$this->giver_id = $this->factory->user->create( [ 'role' => 'customer' ] );
		$this->create_own_subscription( $this->giver_id );
		wp_set_current_user( $this->giver_id );
		$render = fn() => $this->capture( fn() => wc_get_template( 'myaccount/my-subscriptions.php', [ 'current_page' => 1 ] ) );

		$this->assertStringContainsString( '>You pay once, and it doesn’t renew. They start it when they’re ready.</p>', $render() );

		update_option( Gift_Subscriptions::DESCRIPTION_OPTION, 'Share our reporting with someone you love.' );
		$html = $render();
		$this->assertStringContainsString( '>Share our reporting with someone you love.</p>', $html );
		$this->assertStringNotContainsString( 'You pay once', $html );

		update_option( Gift_Subscriptions::DESCRIPTION_OPTION, '   ' );
		$this->assertStringContainsString( 'You pay once, and it doesn’t renew.', $render(), 'Blank means the default.' );
	}

	/**
	 * The description is saved as one line of plain text, through the Audience Management
	 * setting the My Account screen saves.
	 */
	public function test_give_description_is_sanitized_on_save() {
		Gift_Subscriptions::update_setting( true );
		$this->assertArrayHasKey( Gift_Subscriptions::DESCRIPTION_SETTING, Gift_Subscriptions::add_setting_config( [] ) );

		\Newspack\Reader_Activation::update_setting( Gift_Subscriptions::DESCRIPTION_SETTING, "  <b>Give</b> <script>alert(1)</script>the news\nthis year  " );

		$this->assertSame( 'Give the news this year', get_option( Gift_Subscriptions::DESCRIPTION_OPTION ) );
		$this->assertSame( 'Give the news this year', \Newspack\Reader_Activation::get_setting( Gift_Subscriptions::DESCRIPTION_SETTING ) );
		$this->assertSame( 'Give the news this year', Gift_Subscriptions::get_description_text() );
		$this->assertSame( '', Gift_Subscriptions::sanitize_description( [ 'not', 'text' ] ) );
	}

	/**
	 * A description is escaped where it shows.
	 */
	public function test_give_description_is_escaped_on_output() {
		Gift_Subscriptions::update_setting( true );
		$this->giver_id = $this->factory->user->create( [ 'role' => 'customer' ] );
		$this->create_own_subscription( $this->giver_id );
		wp_set_current_user( $this->giver_id );
		remove_all_filters( 'sanitize_option_' . Gift_Subscriptions::DESCRIPTION_OPTION );
		update_option( Gift_Subscriptions::DESCRIPTION_OPTION, 'Tom & Jerry say "hi"' );
		add_filter( 'sanitize_option_' . Gift_Subscriptions::DESCRIPTION_OPTION, [ Gift_Subscriptions::class, 'sanitize_description' ] );

		$html = $this->capture( fn() => wc_get_template( 'myaccount/my-subscriptions.php', [ 'current_page' => 1 ] ) );

		$this->assertStringContainsString( 'Tom &amp; Jerry say &quot;hi&quot;', $html );
	}

	/**
	 * With no gifts given, the Give section holds only its heading and callout.
	 */
	public function test_give_section_without_gifts_given() {
		Gift_Subscriptions::update_setting( true );
		$this->giver_id = $this->factory->user->create( [ 'role' => 'customer' ] );
		$this->create_own_subscription( $this->giver_id );
		wp_set_current_user( $this->giver_id );

		$html = $this->capture( fn() => wc_get_template( 'myaccount/my-subscriptions.php', [ 'current_page' => 1 ] ) );

		$this->assertStringContainsString( '<h2>Give a subscription</h2>', $html );
		$this->assertStringContainsString( 'newspack-my-account__callout', $html );
		$this->assertStringNotContainsString( 'woocommerce-orders-table--gifts', $html );
		$this->assertStringNotContainsString( 'Gifts you’ve given', $html );
	}

	/**
	 * The Subscriptions page as the current reader sees it. Whatever it leaves for the
	 * footer, such as the gift plan picker, is all the footer then holds.
	 *
	 * @return string
	 */
	private function render_subscriptions_page(): string {
		remove_all_actions( 'wp_footer' );
		My_Account_Donations::reset_cache();
		return $this->capture( fn() => wc_get_template( 'myaccount/my-subscriptions.php', [ 'current_page' => 1 ] ) );
	}

	/**
	 * A signed-in reader with no subscription of their own can give one: one with nothing
	 * at all, and one who only received a gift. The Subscriptions page opens for them.
	 */
	public function test_reader_without_own_subscription_can_give() {
		Gift_Subscriptions::update_setting( true );
		$this->create_opened_gift( time() + MONTH_IN_SECONDS );
		$this->create_own_subscription( $this->recipient_id, 'cancelled' );
		wp_set_current_user( $this->recipient_id );

		$page = $this->render_subscriptions_page();

		$this->assertTrue( My_Account_Gift_Subscriptions::can_give( $this->recipient_id ) );
		$this->assertStringContainsString( '<h2>Give a subscription</h2>', $page );
		$this->assertStringContainsString( 'data-newspack-my-account-modal="' . My_Account_Gift_Subscriptions::PICKER_ID . '"', $page );

		$reader = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $reader );
		My_Account_Donations::reset_cache();
		$this->assertTrue( My_Account_Gift_Subscriptions::can_give( $reader ) );
		$this->assertTrue( My_Account_Donations::current_user_has_subscriptions_page(), 'A reader with nothing else reaches the page to give.' );
	}

	/**
	 * Nobody gets a way to give while gifts are off, or when signed out. A reader with
	 * nothing else then has no Subscriptions page, unless the site has plans to offer them.
	 */
	public function test_nobody_can_give_while_gifts_are_off() {
		$reader = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $reader );

		$this->assertFalse( My_Account_Gift_Subscriptions::can_give( $reader ) );
		$this->assertTrue( My_Account_Donations::current_user_has_subscriptions_page() );
		add_filter( 'newspack_my_account_subscribe_tiers', '__return_empty_array' );
		My_Account_Donations::reset_cache();
		$this->assertFalse( My_Account_Donations::current_user_has_subscriptions_page() );
		remove_filter( 'newspack_my_account_subscribe_tiers', '__return_empty_array' );

		Gift_Subscriptions::update_setting( true );
		$this->assertFalse( My_Account_Gift_Subscriptions::can_give( 0 ) );
	}

	/**
	 * With gifts off, a giver keeps the gifts they gave on the page, but gets no way to
	 * give another.
	 */
	public function test_giver_sees_gifts_but_cannot_give_while_gifts_are_off() {
		$this->create_waiting_gift();
		wp_set_current_user( $this->giver_id );

		$page = $this->render_subscriptions_page();

		$this->assertTrue( My_Account_Donations::current_user_has_subscriptions_page() );
		$this->assertStringContainsString( '<h2 id="newspack-my-account__gifts-given-heading">Gifts you’ve given</h2>', $page );
		$this->assertStringContainsString( 'woocommerce-orders-table--gifts', $page );
		$this->assertStringNotContainsString( 'Give a subscription', $page );
		$this->assertStringNotContainsString( 'newspack-my-account__' . My_Account_Gift_Subscriptions::PICKER_ID, $this->capture( fn() => do_action( 'wp_footer' ) ), 'No gift plan picker.' );
	}

	/**
	 * A subscriber gets the way to give and its plan picker, beside the gifts they gave,
	 * while their subscription runs, is set to end or is on hold.
	 */
	public function test_subscriber_can_give() {
		Gift_Subscriptions::update_setting( true );
		$this->create_waiting_gift();
		$own = $this->create_own_subscription( $this->giver_id, 'on-hold' );
		wp_set_current_user( $this->giver_id );

		$page = $this->render_subscriptions_page();

		$this->assertTrue( My_Account_Gift_Subscriptions::can_give( $this->giver_id ) );
		$this->assertStringContainsString( '<h2>Give a subscription</h2>', $page );
		$this->assertStringContainsString( 'data-newspack-my-account-modal="' . My_Account_Gift_Subscriptions::PICKER_ID . '"', $page );
		$this->assertTrue( has_action( 'wp_footer' ), 'The plan picker follows in the footer.' );
		$this->assertStringContainsString( 'woocommerce-orders-table--gifts', $page );

		foreach ( [ 'active', 'pending-cancel' ] as $status ) {
			$own->set_status( $status );
			My_Account_Donations::reset_cache();
			$this->assertTrue( My_Account_Gift_Subscriptions::can_give( $this->giver_id ), $status );
		}
	}

	/**
	 * With gifts turned off, the gifts already given keep a visible heading, which names the table.
	 */
	public function test_gifts_given_keep_their_heading_when_gifts_are_off() {
		$this->create_waiting_gift();
		Gift_Subscriptions::update_setting( false );
		wp_set_current_user( $this->giver_id );

		$html = $this->capture( fn() => wc_get_template( 'myaccount/my-subscriptions.php', [ 'current_page' => 1 ] ) );

		$this->assertStringNotContainsString( 'Give a subscription', $html );
		$this->assertStringNotContainsString( 'data-newspack-my-account-modal="' . My_Account_Gift_Subscriptions::PICKER_ID . '"', $html );
		$this->assertStringContainsString( '<h2 id="newspack-my-account__gifts-given-heading">Gifts you’ve given</h2>', $html );
		$this->assertStringContainsString( 'aria-labelledby="newspack-my-account__gifts-given-heading"', $html );
		$this->assertStringNotContainsString( '<caption', $html );
	}

	/**
	 * The rows of a gift's page as its giver sees them, label => value.
	 *
	 * @param WC_Subscription $gift Gift.
	 * @return array<string, string>
	 */
	private function get_giver_rows( WC_Subscription $gift ): array {
		wp_set_current_user( $this->giver_id );
		$html = $this->capture( fn() => load_template( NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/gift-subscription.php', false, [ 'subscription' => $gift ] ) );
		preg_match_all( '/<tr>\s*<td>([^<]*)<\/td>\s*<td>(.*?)<\/td>\s*<\/tr>/s', $html, $matches );
		return array_combine( $matches[1], array_map( 'trim', $matches[2] ) );
	}

	/**
	 * The giver sees no dates while the gift waits for payment or to be opened.
	 */
	public function test_giver_sees_no_dates_before_the_gift_is_opened() {
		update_option( 'date_format', 'F j, Y' );
		$sent   = $this->create_waiting_gift();
		$unpaid = $this->create_waiting_gift();
		$unpaid->delete_meta_data( Gift_Subscriptions::META_PAID );

		foreach ( [
			'sent'   => $sent,
			'unpaid' => $unpaid,
		] as $state => $gift ) {
			$this->assertSame( $state, Gift_Subscriptions::get_giver_state( $gift ) );
			$rows = $this->get_giver_rows( $gift );
			$this->assertArrayHasKey( 'For', $rows, $state );
			foreach ( [ 'Started', 'Until', 'Ended' ] as $label ) {
				$this->assertArrayNotHasKey( $label, $rows, $state . ': ' . $label );
			}
		}
	}

	/**
	 * Once the gift is opened, the giver sees when it started and until when it runs, whether
	 * it runs on, was canceled to the end of its term, or is on hold.
	 */
	public function test_giver_sees_when_an_opened_gift_started_and_runs_until() {
		update_option( 'date_format', 'F j, Y' );
		$end = strtotime( '2027-01-11 12:00:00' );
		foreach ( [ 'active', 'pending-cancel', 'on-hold' ] as $status ) {
			$gift = $this->create_opened_gift( $end, $status );
			$this->assertSame( 'on-hold' === $status ? 'suspended' : 'active', Gift_Subscriptions::get_giver_state( $gift ), $status );

			$rows = $this->get_giver_rows( $gift );

			$this->assertSame( 'December 12, 2026', $rows['Started'] ?? '', $status );
			$this->assertSame( 'January 11, 2027', $rows['Until'] ?? '', $status );
			$this->assertArrayNotHasKey( 'Ended', $rows, $status );
			$this->assertSame( [ 'For', 'Started', 'Until' ], array_slice( array_keys( $rows ), 0, 3 ), $status );
		}
	}

	/**
	 * An ended gift shows when it started and the day it really ended.
	 */
	public function test_giver_sees_when_an_ended_gift_started_and_ended() {
		update_option( 'date_format', 'F j, Y' );
		$gift = $this->create_opened_gift( strtotime( '2027-01-11 12:00:00' ), 'expired' );
		$this->assertSame( 'ended', Gift_Subscriptions::get_giver_state( $gift ) );

		$rows = $this->get_giver_rows( $gift );

		$this->assertSame( 'December 12, 2026', $rows['Started'] ?? '' );
		$this->assertSame( 'January 11, 2027', $rows['Ended'] ?? '' );
		$this->assertArrayNotHasKey( 'Until', $rows );

		$canceled = $this->create_opened_gift( strtotime( '2027-01-11 12:00:00' ), 'cancelled' );
		$canceled->update_dates( [ 'cancelled' => '2026-12-20 12:00:00' ] );
		$canceled->delete_date( 'end' );
		$rows = $this->get_giver_rows( $canceled );
		$this->assertSame( 'December 20, 2026', $rows['Ended'] ?? '', 'Without an end date, the day it was canceled.' );
	}

	/**
	 * The recipient's page shows "Until" while the gift runs and "Ended" with the real end
	 * date once it has ended, as the giver's does.
	 */
	public function test_recipient_sees_until_then_ended() {
		update_option( 'date_format', 'F j, Y' );
		$render = function ( WC_Subscription $gift ): array {
			wp_set_current_user( $this->recipient_id );
			$html = $this->capture( fn() => load_template( NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/gift-subscription.php', false, [ 'subscription' => $gift ] ) );
			preg_match_all( '/<tr>\s*<td>([^<]*)<\/td>\s*<td>(.*?)<\/td>\s*<\/tr>/s', $html, $matches );
			return array_combine( $matches[1], array_map( 'trim', $matches[2] ) );
		};

		$active = $render( $this->create_opened_gift( strtotime( '2027-01-11 12:00:00' ) ) );
		$this->assertSame( 'January 11, 2027', $active['Until'] ?? '' );
		$this->assertArrayNotHasKey( 'Ended', $active );

		$ended = $render( $this->create_opened_gift( strtotime( '2027-01-11 12:00:00' ), 'expired' ) );
		$this->assertSame( 'January 11, 2027', $ended['Ended'] ?? '' );
		$this->assertArrayNotHasKey( 'Until', $ended );

		$canceled = $this->create_opened_gift( strtotime( '2027-01-11 12:00:00' ), 'cancelled' );
		$canceled->update_dates( [ 'cancelled' => '2026-12-20 12:00:00' ] );
		$canceled->delete_date( 'end' );
		$this->assertSame( 'December 20, 2026', $render( $canceled )['Ended'] ?? '', 'Without an end date, the day it was canceled.' );
	}

	/**
	 * The giver's note stays in the email the recipient gets, not on the gift's page.
	 */
	public function test_recipient_page_has_no_note() {
		$gift = $this->create_opened_gift( strtotime( '2027-01-11 12:00:00' ) );
		$gift->update_meta_data( Gift_Subscriptions::META_NOTE, 'Happy birthday!' );
		wp_set_current_user( $this->recipient_id );

		$html = $this->capture( fn() => load_template( NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/gift-subscription.php', false, [ 'subscription' => $gift ] ) );

		$this->assertStringContainsString( '<td>From</td>', $html );
		$this->assertStringNotContainsString( '<td>Note</td>', $html );
		$this->assertStringNotContainsString( 'Happy birthday!', $html );
	}

	/**
	 * An unpaid gift whose order still asks to be paid shows no "We'll email…" line, since
	 * the alert above already says to pay; one waiting on a manual payment keeps it.
	 */
	public function test_unpaid_gift_callout_only_while_payment_is_not_due() {
		wp_set_current_user( $this->giver_id );
		$render = fn( $gift ) => $this->capture( fn() => load_template( NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/gift-subscription.php', false, [ 'subscription' => $gift ] ) );

		$due = $this->create_waiting_gift();
		$due->delete_meta_data( Gift_Subscriptions::META_PAID );
		$due->get_parent()->data['status'] = 'pending';
		$this->assertSame( 'unpaid', Gift_Subscriptions::get_giver_state( $due ) );
		$this->assertStringNotContainsString( 'a link to their gift once your payment goes through', $render( $due ) );

		$on_hold = $this->create_waiting_gift();
		$on_hold->delete_meta_data( Gift_Subscriptions::META_PAID );
		$on_hold->get_parent()->data['status'] = 'on-hold';
		$this->assertSame( 'unpaid', Gift_Subscriptions::get_giver_state( $on_hold ) );
		$this->assertStringContainsString( 'a link to their gift once your payment goes through', $render( $on_hold ) );
	}

	/**
	 * A gift refunded or canceled before it was opened shows no dates to its giver.
	 */
	public function test_giver_sees_no_dates_for_a_gift_ended_before_it_was_opened() {
		$gift = $this->create_waiting_gift();
		$gift->get_parent()->data['status'] = 'refunded';
		$gift->update_dates( [ 'end' => '2027-01-11 12:00:00' ] );
		$this->assertSame( 'ended', Gift_Subscriptions::get_giver_state( $gift ) );

		$rows = $this->get_giver_rows( $gift );

		foreach ( [ 'Started', 'Until', 'Ended' ] as $label ) {
			$this->assertArrayNotHasKey( $label, $rows, $label );
		}
	}

	/**
	 * A gift its recipient opened, ending at a given time.
	 *
	 * @param int    $end    When it ends.
	 * @param string $status Its status.
	 * @return WC_Subscription
	 */
	private function create_opened_gift( int $end, string $status = 'active' ): WC_Subscription {
		$gift = $this->create_waiting_gift();
		$gift->update_meta_data( Gift_Subscriptions::META_OPENED, $end - MONTH_IN_SECONDS );
		$gift->set_status( $status );
		$gift->update_dates( [ 'end' => gmdate( 'Y-m-d H:i:s', $end ) ] );
		return $gift;
	}

	/**
	 * The recipient is offered the gift's plan from two weeks before the gift ends, and
	 * once it has ended; not before, and not while the gift waits to be opened.
	 */
	public function test_subscribe_offer_opens_two_weeks_before_the_end() {
		$this->assertNull( Gift_Subscriptions::get_subscribe_offer( $this->create_waiting_gift(), $this->recipient_id ) );
		$this->assertNull( Gift_Subscriptions::get_subscribe_offer( $this->create_opened_gift( time() + 20 * DAY_IN_SECONDS ), $this->recipient_id ) );

		$ending = Gift_Subscriptions::get_subscribe_offer( $this->create_opened_gift( time() + 10 * DAY_IN_SECONDS ), $this->recipient_id );
		$this->assertSame( self::MONTHLY, $ending['product']->get_id() );
		$this->assertFalse( $ending['ended'] );

		$ended = Gift_Subscriptions::get_subscribe_offer( $this->create_opened_gift( time() - DAY_IN_SECONDS, 'expired' ), $this->recipient_id );
		$this->assertSame( self::MONTHLY, $ended['product']->get_id() );
		$this->assertTrue( $ended['ended'] );

		$this->assertNull( Gift_Subscriptions::get_subscribe_offer( $this->create_opened_gift( time() + DAY_IN_SECONDS ), $this->giver_id ), 'Only the recipient is offered a subscription.' );
	}

	/**
	 * When the gift's plan can't be bought any more, the offer is the primary product, and
	 * there's no offer when that can't be bought either.
	 */
	public function test_subscribe_offer_falls_back_to_the_primary_product() {
		global $products_database;
		$gift = $this->create_opened_gift( time() + DAY_IN_SECONDS );
		wc_create_mock_product(
			[
				'id'     => self::MONTHLY,
				'name'   => 'Digital access',
				'type'   => 'subscription',
				'status' => 'draft',
			]
		);
		update_option( 'newspack_subscriptions_primary_subscription_tier_product', self::YEARLY );

		$this->assertSame( self::YEARLY, Gift_Subscriptions::get_subscribe_offer( $gift, $this->recipient_id )['product']->get_id() );

		unset( $products_database[ self::YEARLY ] );
		$this->assertNull( Gift_Subscriptions::get_subscribe_offer( $gift, $this->recipient_id ) );
		delete_option( 'newspack_subscriptions_primary_subscription_tier_product' );
	}

	/**
	 * A recipient who already pays for the gift's plan isn't offered it; one whose own
	 * subscription to it ended is.
	 */
	public function test_no_subscribe_offer_for_a_recipient_who_pays_for_the_plan() {
		$gift = $this->create_opened_gift( time() + DAY_IN_SECONDS );
		$own  = $this->create_subscription(
			[
				'customer_id' => $this->recipient_id,
				'status'      => 'active',
			]
		);

		$this->assertNull( Gift_Subscriptions::get_subscribe_offer( $gift, $this->recipient_id ) );

		$own->set_status( 'cancelled' );
		$this->assertNotNull( Gift_Subscriptions::get_subscribe_offer( $gift, $this->recipient_id ) );
	}

	/**
	 * An ended gift's card reads as a neutral "Ended", never WooCommerce's red "Expired",
	 * and gives the date it ended.
	 */
	public function test_ended_gift_card_reads_as_ended() {
		$gift = $this->create_opened_gift( time() - DAY_IN_SECONDS, 'expired' );
		wp_set_current_user( $this->recipient_id );

		$card = $this->capture( fn() => My_Account_Gift_Subscriptions::render_received_card( $gift ) );

		$this->assertStringContainsString( 'newspack-ui__badge--secondary">Ended</span>', $card );
		$this->assertStringNotContainsString( 'Expired', $card );
		$this->assertStringContainsString( 'Ended ' . My_Account_Donations::format_timestamp( $gift->get_time( 'end' ) ), $card, 'The date reads as when it ended, as on the gift page.' );
		$this->assertStringNotContainsString( 'Until ', $card );
		$this->assertStringNotContainsString( 'From ', $card, 'The card doesn’t say who it’s from; the gift’s page does.' );
	}

	/**
	 * A suspended gift has cut its recipient's access, so it reads as on hold, a warning,
	 * as their own on-hold subscriptions do, on its card and on its page. Its giver still
	 * sees it as opened, down to the row's markup.
	 */
	public function test_suspended_gift_reads_as_on_hold_for_its_recipient() {
		$gift    = $this->create_opened_gift( time() + MONTH_IN_SECONDS, 'on-hold' );
		$on_hold = 'newspack-ui__badge--warning">' . wcs_get_subscription_status_name( 'on-hold' ) . '</span>';
		wp_set_current_user( $this->recipient_id );

		$card = $this->capture( fn() => My_Account_Gift_Subscriptions::render_received_card( $gift ) );
		$page = $this->capture( fn() => load_template( NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/gift-subscription.php', false, [ 'subscription' => $gift ] ) );

		$this->assertStringContainsString( $on_hold, $card );
		$this->assertStringNotContainsString( '>Active<', $card );
		$this->assertStringContainsString( $on_hold, $page );
		$this->assertStringNotContainsString( 'newspack-ui__badge--success', $page );

		$row = $this->capture( fn() => My_Account_Gift_Subscriptions::render_given_row( $gift ) );
		$this->assertStringContainsString( 'row--status-active', $row, 'The giver sees an opened gift, not that it is on hold.' );
		$this->assertStringNotContainsString( 'suspended', $row );
	}

	/**
	 * In Previous subscriptions, an ended gift's status is an icon and text like every other row's.
	 */
	public function test_ended_gift_row_shows_an_inline_status() {
		$this->create_opened_gift( time() - DAY_IN_SECONDS, 'expired' );
		$this->create_opened_gift( time() - 2 * DAY_IN_SECONDS, 'expired' );
		wp_set_current_user( $this->recipient_id );

		$html  = $this->capture( fn() => wc_get_template( 'myaccount/my-subscriptions.php', [ 'current_page' => 1 ] ) );
		$table = substr( $html, (int) strpos( $html, '<table' ) );

		$this->assertMatchesRegularExpression( '/woocommerce-orders-table__cell-order-status"[^>]*>\s*<span class="newspack-ui__status">.*?Ended<\/span>/s', $table );
		$this->assertStringNotContainsString( 'newspack-ui__badge--secondary">Ended', $table );
	}

	/**
	 * The gift's card and page show the offer as a line and a Subscribe button that opens
	 * the checkout for the plan.
	 */
	public function test_subscribe_offer_shows_on_the_gift_card_and_page() {
		$gift = $this->create_opened_gift( time() + 3 * DAY_IN_SECONDS );
		wp_set_current_user( $this->recipient_id );

		$card = $this->capture( fn() => My_Account_Gift_Subscriptions::render_received_card( $gift ) );
		$page = $this->capture( fn() => load_template( NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/gift-subscription.php', false, [ 'subscription' => $gift ] ) );

		foreach ( [ $card, $page ] as $html ) {
			$this->assertMatchesRegularExpression( '/<a class="[^"]*newspack-my-account__gift-subscribe[^"]*" href="[^"]*newspack_checkout=1[^"]*product_id=' . self::MONTHLY . '/', $html );
			$this->assertStringContainsString( '">Subscribe <span class="screen-reader-text">Digital access</span>', $html );
		}

		wp_set_current_user( $this->giver_id );
		$this->assertSame( '', My_Account_Gift_Subscriptions::get_subscribe_offer_markup( $gift ), 'The giver isn’t offered the plan.' );
	}

	/**
	 * The offer before a gift ends is information; once the gift has ended, it's a warning,
	 * on the gift's card and its page.
	 */
	public function test_subscribe_offer_warns_once_the_gift_has_ended() {
		$ending = $this->create_opened_gift( time() + 3 * DAY_IN_SECONDS );
		$ended  = $this->create_opened_gift( time() - DAY_IN_SECONDS, 'expired' );
		wp_set_current_user( $this->recipient_id );

		foreach ( [ 'card', 'page' ] as $placement ) {
			$this->assertStringNotContainsString( 'newspack-ui__notice--', My_Account_Gift_Subscriptions::get_subscribe_offer_markup( $ending, $placement ), "Before it ends, on the $placement." );
			$this->assertStringContainsString( 'newspack-ui__notice--warning', My_Account_Gift_Subscriptions::get_subscribe_offer_markup( $ended, $placement ), "Once it has ended, on the $placement." );
		}
		$this->assertStringContainsString( 'newspack-ui__notice--warning', $this->capture( fn() => My_Account_Gift_Subscriptions::render_received_card( $ended ) ) );
	}

	/**
	 * The Subscriptions menu item is named for one subscription when the page lists one, a
	 * gift the reader received included, though the page stays a list while gifts are on.
	 * Gifts the reader gave, and a gift waiting to be started, aren't listed as theirs.
	 */
	public function test_subscriptions_menu_item_is_named_for_one_listed_subscription() {
		Gift_Subscriptions::update_setting( true );
		$label = function ( int $user_id ) {
			wp_set_current_user( $user_id );
			My_Account_Donations::reset_cache();
			Gift_Subscriptions::flush_cache();
			return \Newspack\My_Account_UI_V1::my_account_menu_items( [ 'subscriptions' => 'Subscriptions' ] )['subscriptions'] ?? null;
		};

		$this->create_opened_gift( time() + MONTH_IN_SECONDS );
		$this->assertSame( 'Subscription', $label( $this->recipient_id ), 'A gift the reader received.' );

		$this->create_waiting_gift();
		$this->assertSame( 'Subscription', $label( $this->recipient_id ), 'A gift waiting to be started doesn’t count.' );

		$this->assertSame( 'Subscriptions', $label( $this->giver_id ), 'Gifts the reader gave aren’t theirs.' );
		$this->create_subscription( [ 'status' => 'active' ] );
		$this->assertSame( 'Subscription', $label( $this->giver_id ), 'Their own subscription, beside the gifts they gave.' );

		$this->create_subscription(
			[
				'customer_id' => $this->recipient_id,
				'status'      => 'active',
			]
		);
		$this->assertSame( 'Subscriptions', $label( $this->recipient_id ), 'A gift and a subscription of their own.' );
		wp_set_current_user( 0 );
	}

	/**
	 * The browser tab names the Subscriptions page as its menu item does. Later pages of the
	 * list keep their own title.
	 */
	public function test_subscriptions_page_title_follows_the_menu_item() {
		Gift_Subscriptions::update_setting( true );
		$title = function ( int $user_id, string $endpoint_title = 'Subscriptions' ) {
			wp_set_current_user( $user_id );
			My_Account_Donations::reset_cache();
			Gift_Subscriptions::flush_cache();
			return \Newspack\My_Account_UI_V1::subscriptions_endpoint_title( $endpoint_title );
		};

		$this->create_opened_gift( time() + MONTH_IN_SECONDS );
		$this->assertSame( 'Subscription', $title( $this->recipient_id ) );
		$this->assertSame( 'Subscriptions (page 2)', $title( $this->recipient_id, 'Subscriptions (page 2)' ) );

		$this->create_subscription(
			[
				'customer_id' => $this->recipient_id,
				'status'      => 'active',
			]
		);
		$this->assertSame( 'Subscriptions', $title( $this->recipient_id ) );
		wp_set_current_user( 0 );
	}

	/**
	 * When the ending email for a gift is scheduled to go out.
	 *
	 * @param WC_Subscription $gift Gift.
	 * @return int|false
	 */
	private function get_ending_email_time( WC_Subscription $gift ) {
		return as_next_scheduled_action( Gift_Subscriptions::ENDING_ACTION, [ $gift->get_id() ], Gift_Subscriptions::ACTION_GROUP );
	}

	/**
	 * Opening a gift schedules its ending email a week before it ends; a gift that ends
	 * sooner than a week gets none.
	 */
	public function test_opening_schedules_the_ending_email_a_week_before_the_end() {
		$gift = $this->create_waiting_gift();
		Gift_Subscriptions::activate( $gift );
		$this->assertEqualsWithDelta( $gift->get_time( 'end' ) - WEEK_IN_SECONDS, $this->get_ending_email_time( $gift ), 5 );

		$short = $this->create_waiting_gift(
			[
				'billing_period'   => 'day',
				'billing_interval' => 3,
			]
		);
		Gift_Subscriptions::activate( $short );
		$this->assertFalse( $this->get_ending_email_time( $short ) );
	}

	/**
	 * The ending email goes to the recipient once, with a link that opens the checkout from
	 * the gift's page.
	 */
	public function test_ending_email_goes_once_to_the_recipient() {
		$gift = $this->create_opened_gift( time() + WEEK_IN_SECONDS );
		$sent = [];
		$keep = function ( $args ) use ( &$sent ) {
			$sent[] = $args;
			return $args;
		};
		add_filter( 'wp_mail', $keep );

		$this->assertTrue( Gift_Subscriptions::send_ending_email( $gift->get_id() ) );
		$this->assertFalse( Gift_Subscriptions::send_ending_email( $gift->get_id() ), 'It goes out once.' );
		remove_filter( 'wp_mail', $keep );

		$this->assertCount( 1, $sent );
		$this->assertSame( 'sam.okafor@yourgroovydomain.com', is_array( $sent[0]['to'] ) ? $sent[0]['to'][0] : $sent[0]['to'] );
	}

	/**
	 * An ending email that fails to send is tried once more, six hours later.
	 */
	public function test_failed_ending_email_is_retried_once() {
		$gift = $this->create_opened_gift( time() + WEEK_IN_SECONDS );
		add_filter( 'pre_wp_mail', '__return_false' );

		$this->assertFalse( Gift_Subscriptions::send_ending_email( $gift->get_id() ) );
		$retry = [ $gift->get_id(), true ];
		$this->assertEqualsWithDelta( time() + 6 * HOUR_IN_SECONDS, as_next_scheduled_action( Gift_Subscriptions::ENDING_ACTION, $retry, Gift_Subscriptions::ACTION_GROUP ), 5 );

		as_unschedule_all_actions( Gift_Subscriptions::ENDING_ACTION, $retry, Gift_Subscriptions::ACTION_GROUP );
		$this->assertFalse( Gift_Subscriptions::send_ending_email( $gift->get_id(), true ) );
		$this->assertFalse( as_next_scheduled_action( Gift_Subscriptions::ENDING_ACTION, $retry, Gift_Subscriptions::ACTION_GROUP ), 'Only once.' );
		remove_filter( 'pre_wp_mail', '__return_false' );

		$this->assertTrue( Gift_Subscriptions::send_ending_email( $gift->get_id(), true ) );
	}

	/**
	 * No ending email for a recipient who already pays for the plan, or for a gift that no
	 * longer runs.
	 */
	public function test_no_ending_email_for_a_subscriber_or_an_ended_gift() {
		$gift = $this->create_opened_gift( time() + WEEK_IN_SECONDS );
		$this->create_subscription(
			[
				'customer_id' => $this->recipient_id,
				'status'      => 'active',
			]
		);
		$this->assertFalse( Gift_Subscriptions::send_ending_email( $gift->get_id() ) );

		$ended = $this->create_opened_gift( time() + WEEK_IN_SECONDS, 'cancelled' );
		$this->assertFalse( Gift_Subscriptions::send_ending_email( $ended->get_id() ) );
	}

	/**
	 * The ending email is registered with the other reader emails, so publishers can edit it,
	 * and it replaces WooCommerce Subscriptions' expiration reminder, which would reach the giver.
	 */
	public function test_ending_email_is_registered_and_replaces_the_expiry_reminder() {
		$configs = Gift_Subscriptions::add_email_configs( [] );
		$this->assertArrayHasKey( Gift_Subscriptions::EMAIL_ENDING, $configs );
		$this->assertFileExists( $configs[ Gift_Subscriptions::EMAIL_ENDING ]['template'] );
		$this->assertContains( '*SUBSCRIBE_URL*', array_column( $configs[ Gift_Subscriptions::EMAIL_ENDING ]['available_placeholders'], 'template' ) );

		$gift = $this->create_opened_gift( time() + WEEK_IN_SECONDS );
		$this->assertFalse( Gift_Subscriptions::hold_back_expiry_reminder( true, $gift ) );
		$this->assertTrue( Gift_Subscriptions::hold_back_expiry_reminder( true, $this->create_subscription() ) );
	}

	/**
	 * The gift email says its link shows the gift, and that the gift starts when the
	 * recipient chooses to start it; the link's dialog starts it with a "Start gift" button.
	 */
	public function test_gift_email_says_the_link_shows_the_gift() {
		$template = require NEWSPACK_ABSPATH . 'includes/templates/reader-activation-emails/gift-subscription-received.php';
		$this->assertStringContainsString( 'The link below shows your gift. It starts when you choose to start it.', $template['post_content'] );
		$this->assertStringContainsString( '>See your gift</a>', $template['email_html'] );
		$this->assertStringNotContainsString( 'until you open it', $template['post_content'] );

		$gift   = $this->create_waiting_gift();
		$dialog = $this->capture( fn() => My_Account_Gift_Subscriptions::render_open_dialog( $gift ) );
		$this->assertStringContainsString( 'Start your gift', $dialog );
		$this->assertStringContainsString( 'Start gift', $dialog );
		$this->assertStringNotContainsString( 'Open gift', $dialog );
	}

	/**
	 * The ending email offers the gift's plan with a Subscribe button, and its link opens
	 * the checkout from the gift's page.
	 */
	public function test_ending_email_offers_to_subscribe() {
		$template = require NEWSPACK_ABSPATH . 'includes/templates/reader-activation-emails/gift-subscription-ending.php';
		$this->assertStringContainsString( 'Subscribe to keep reading', $template['post_content'] );
		$this->assertStringContainsString( 'href="*SUBSCRIBE_URL*"', $template['post_content'] );
		$this->assertStringContainsString( '>Subscribe</a>', $template['email_html'] );
	}

	/**
	 * Grant view_order to an order's customer, as WooCommerce does.
	 *
	 * @param array  $caps    Primitive capabilities.
	 * @param string $cap     Capability checked.
	 * @param int    $user_id User ID.
	 * @param array  $args    Arguments, the order ID first.
	 * @return array
	 */
	public function grant_view_own_order( $caps, $cap, $user_id, $args ) {
		if ( 'view_order' !== $cap ) {
			return $caps;
		}
		$order = wc_get_order( (int) ( $args[0] ?? 0 ) );
		return $order && (int) $order->get_customer_id() === (int) $user_id ? [ 'read' ] : [ 'manage_woocommerce' ];
	}

	/**
	 * The giver can open the invoice for a gift they bought; its recipient can't.
	 */
	public function test_only_the_giver_can_open_the_gift_invoice() {
		add_filter( 'map_meta_cap', [ $this, 'grant_view_own_order' ], 10, 4 );
		$gift  = $this->create_waiting_gift();
		$order = $gift->get_parent();

		wp_set_current_user( $this->giver_id );
		$this->assertSame( $order, My_Account_Invoices::get_viewable_order( $order->get_id() ) );

		wp_set_current_user( $this->recipient_id );
		$this->assertNull( My_Account_Invoices::get_viewable_order( $order->get_id() ) );
		remove_filter( 'map_meta_cap', [ $this, 'grant_view_own_order' ], 10 );
	}

	/**
	 * The invoice names a gift's line item as a gift, with who it's for as the giver
	 * entered it. Other line items keep their name.
	 */
	public function test_invoice_names_the_gift_and_its_recipient() {
		$gift  = $this->create_waiting_gift();
		$order = $gift->get_parent();
		$item  = new WC_Order_Item_Product(
			[
				'product_id' => self::MONTHLY,
				'name'       => 'Digital access',
				'meta'       => [ Gift_Subscriptions::META_GIFT => '1' ],
			]
		);

		$this->assertSame( [ 'Gift: Digital access, 1 month', 'For Sam Okafor' ], My_Account_Invoices::get_item_lines( $order, $item ) );
		$this->assertSame(
			[ 'Digital access' ],
			My_Account_Invoices::get_item_lines(
				$order,
				new WC_Order_Item_Product(
					[
						'product_id' => self::MONTHLY,
						'name'       => 'Digital access',
					]
				)
			)
		);
	}

	/**
	 * The giver's gift page lists the gift's payment under Billing history, its number
	 * opening the invoice. The recipient's page has no billing.
	 */
	public function test_gift_page_shows_billing_history_to_the_giver_only() {
		add_filter( 'map_meta_cap', [ $this, 'grant_view_own_order' ], 10, 4 );
		$gift    = $this->create_opened_gift( time() + MONTH_IN_SECONDS );
		$order   = $gift->get_parent();
		$invoice = My_Account_Invoices::get_invoice_url( $order );
		$render  = fn() => load_template( NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/gift-subscription.php', false, [ 'subscription' => $gift ] );

		wp_set_current_user( $this->giver_id );
		$giver_page = $this->capture( $render );
		$this->assertStringContainsString( 'Billing history', $giver_page );
		$this->assertStringContainsString( 'href="' . esc_url( $invoice ) . '" target="_blank"', $giver_page );

		wp_set_current_user( $this->recipient_id );
		$recipient_page = $this->capture( $render );
		$this->assertStringNotContainsString( 'Billing history', $recipient_page );
		$this->assertStringNotContainsString( esc_url( $invoice ), $recipient_page );
		remove_filter( 'map_meta_cap', [ $this, 'grant_view_own_order' ], 10 );
	}

	/**
	 * The giver's gift page header has a "View invoice" button, opening the same invoice as
	 * the Billing history row, in a new tab, once the gift is paid for and whatever its state.
	 * A gift waiting for payment has no invoice yet, and the recipient never gets the button.
	 */
	public function test_giver_gift_page_header_links_the_invoice() {
		add_filter( 'map_meta_cap', [ $this, 'grant_view_own_order' ], 10, 4 );
		$header_button = function ( WC_Subscription $gift ): string {
			$html = $this->capture( fn() => load_template( NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/gift-subscription.php', false, [ 'subscription' => $gift ] ) );
			$header = substr( $html, 0, (int) strpos( $html, '</header>' ) );
			return preg_match( '/<div class="newspack-my-account__subscription--actions[^"]*">\s*(<a [^>]*>[^<]*<\/a>)/', $header, $match ) ? $match[1] : '';
		};

		$gifts = [
			'sent'   => $this->create_waiting_gift(),
			'active' => $this->create_opened_gift( time() + MONTH_IN_SECONDS ),
			'ended'  => $this->create_opened_gift( time() - DAY_IN_SECONDS, 'expired' ),
		];
		wp_set_current_user( $this->giver_id );
		foreach ( $gifts as $state => $gift ) {
			$button = $header_button( $gift );
			$this->assertStringContainsString( 'href="' . esc_url( My_Account_Invoices::get_invoice_url( $gift->get_parent() ) ) . '" target="_blank" rel="noopener" aria-label="View invoice (opens in a new tab)">View invoice</a>', $button, $state );
			$this->assertStringContainsString( 'newspack-ui__button--outline', $button, $state );
		}

		$unpaid = $this->create_waiting_gift();
		$unpaid->delete_meta_data( Gift_Subscriptions::META_PAID );
		$unpaid->get_parent()->data['status'] = 'pending';
		$this->assertSame( 'unpaid', Gift_Subscriptions::get_giver_state( $unpaid ) );
		$this->assertSame( '', $header_button( $unpaid ), 'No invoice before the gift is paid for.' );

		wp_set_current_user( $this->recipient_id );
		$this->assertSame( '', $header_button( $gifts['active'] ), 'The recipient gets no invoice.' );
		remove_filter( 'map_meta_cap', [ $this, 'grant_view_own_order' ], 10 );
	}

	/**
	 * Checkout asks for the recipient's first and last names, and the gift keeps both.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_checkout_asks_for_first_and_last_name() {
		Gift_Subscriptions::update_setting( true );
		$this->stub_cart( [ $this->gift_cart_item() ], 8 );

		$errors = new WP_Error();
		Gift_Subscriptions::validate_checkout( [], $errors );
		$this->assertSame( [ 'newspack_gift_first_name', 'newspack_gift_last_name' ], $errors->get_error_codes() );

		$_POST[ Gift_Subscriptions::FIELD_FIRST_NAME ] = ' Sam ';
		$_POST[ Gift_Subscriptions::FIELD_LAST_NAME ]  = 'Okafor';
		$errors = new WP_Error();
		Gift_Subscriptions::validate_checkout( [], $errors );
		$this->assertSame( [], $errors->get_error_codes() );

		$subscription = $this->create_checkout_subscription( true );
		Gift_Subscriptions::mark_gift( $subscription );
		$this->assertSame( 'Sam', $subscription->get_meta( Gift_Subscriptions::META_RECIPIENT_FIRST ) );
		$this->assertSame( 'Okafor', $subscription->get_meta( Gift_Subscriptions::META_RECIPIENT_LAST ) );
		$this->assertSame( 'Sam Okafor', Gift_Subscriptions::get_recipient_name( $subscription ) );
		$this->assertSame( 'Sam', Gift_Subscriptions::get_recipient_first_name( $subscription ) );
	}

	/**
	 * A gift bought when checkout asked for one full name still shows it, and its first word
	 * is the first name.
	 */
	public function test_single_name_gift_still_shows_its_name() {
		$gift = $this->create_waiting_gift(
			[
				'meta' => [
					Gift_Subscriptions::META_GIFT => '1',
					Gift_Subscriptions::META_RECIPIENT_NAME => 'Sam Okafor Jr',
				],
			]
		);

		$this->assertSame( 'Sam Okafor Jr', Gift_Subscriptions::get_recipient_name( $gift ) );
		$this->assertSame( 'Sam', Gift_Subscriptions::get_recipient_first_name( $gift ) );

		$unnamed = $this->create_waiting_gift(
			[
				'meta' => [
					Gift_Subscriptions::META_GIFT => '1',
					Gift_Subscriptions::META_RECIPIENT_EMAIL => 'sam.okafor@yourgroovydomain.com',
				],
			]
		);
		$this->assertSame( 'sam.okafor@yourgroovydomain.com', Gift_Subscriptions::get_recipient_name( $unnamed ), 'A gift without a name falls back to the address.' );
	}

	/**
	 * A gift for a recipient account, waiting to be opened.
	 *
	 * @param int   $recipient_id Recipient.
	 * @param array $meta         Extra gift meta.
	 * @return WC_Subscription
	 */
	private function create_named_gift_for( int $recipient_id, array $meta = [] ): WC_Subscription {
		$gift = $this->create_waiting_gift(
			[
				'meta' => array_merge(
					[
						Gift_Subscriptions::META_GIFT => '1',
						Gift_Subscriptions::META_PAID => time() - HOUR_IN_SECONDS,
						Gift_Subscriptions::META_RECIPIENT_FIRST => 'Daniel',
						Gift_Subscriptions::META_RECIPIENT_LAST => 'Brooks',
						'_recipient_user'             => (string) $recipient_id,
					],
					$meta
				),
			]
		);
		WCS_Gifting::$recipients[ $gift->get_id() ] = $recipient_id;
		return $gift;
	}

	/**
	 * An account the gift created gets the recipient's names when its owner opens the gift,
	 * and a display name made from them.
	 */
	public function test_opening_names_the_account_the_gift_created() {
		$user_data = \Newspack\Reader_Activation::canonize_user_data( [ 'user_email' => 'daniel.brooks@yourgroovydomain.com' ] );
		$user_id   = self::factory()->user->create( $user_data );
		$gift      = $this->create_named_gift_for( $user_id, [ Gift_Subscriptions::META_CREATED_ACCOUNT => $user_id ] );
		$this->assertSame( '', get_userdata( $user_id )->first_name );

		$this->assertTrue( Gift_Subscriptions::activate( $gift ) );

		$user = get_userdata( $user_id );
		$this->assertSame( 'Daniel', $user->first_name );
		$this->assertSame( 'Brooks', $user->last_name );
		$this->assertSame( 'Daniel Brooks', $user->display_name );
	}

	/**
	 * An existing account without names gets the gift's names. Its display name changes
	 * only while it's still the one made from the email address.
	 */
	public function test_opening_fills_an_existing_account_without_names() {
		$generic = self::factory()->user->create( [ 'user_email' => 'daniel.brooks@yourgroovydomain.com' ] );
		wp_update_user(
			[
				'ID'           => $generic,
				'display_name' => \Newspack\Reader_Activation::generate_user_nicename( 'daniel.brooks@yourgroovydomain.com' ),
			]
		);
		$this->assertTrue( Gift_Subscriptions::activate( $this->create_named_gift_for( $generic ) ) );
		$user = get_userdata( $generic );
		$this->assertSame( [ 'Daniel', 'Brooks', 'Daniel Brooks' ], [ $user->first_name, $user->last_name, $user->display_name ] );

		$chosen = self::factory()->user->create(
			[
				'user_email'   => 'dan@yourgroovydomain.com',
				'display_name' => 'Dan B',
			]
		);
		$this->assertTrue( Gift_Subscriptions::activate( $this->create_named_gift_for( $chosen ) ) );
		$user = get_userdata( $chosen );
		$this->assertSame( [ 'Daniel', 'Brooks', 'Dan B' ], [ $user->first_name, $user->last_name, $user->display_name ], 'A display name the reader chose stays.' );
	}

	/**
	 * Names the reader already has are never replaced, and a display name made from the
	 * email address takes their own names.
	 */
	public function test_opening_keeps_the_names_a_reader_has() {
		$user_id = self::factory()->user->create(
			[
				'user_email' => 'danny@yourgroovydomain.com',
				'first_name' => 'Danny',
				'last_name'  => 'Brookes',
			]
		);
		wp_update_user(
			[
				'ID'           => $user_id,
				'display_name' => \Newspack\Reader_Activation::generate_user_nicename( 'danny@yourgroovydomain.com' ),
			]
		);

		$this->assertTrue( Gift_Subscriptions::activate( $this->create_named_gift_for( $user_id ) ) );

		$user = get_userdata( $user_id );
		$this->assertSame( [ 'Danny', 'Brookes', 'Danny Brookes' ], [ $user->first_name, $user->last_name, $user->display_name ] );
	}

	/**
	 * A plan with gift terms: $45 for 3 months on a $10 monthly plan with a sign-up fee.
	 *
	 * @param int   $id   Product ID.
	 * @param array $meta Extra meta.
	 * @return WC_Product
	 */
	private function create_plan_with_gift_terms( int $id = 9720, array $meta = [] ): WC_Product {
		return wc_create_mock_product(
			[
				'id'    => $id,
				'name'  => 'Digital access',
				'type'  => 'subscription',
				'price' => '10',
				'meta'  => array_merge(
					[
						'_subscription_price'              => '10',
						'_subscription_sign_up_fee'        => '5',
						'_subscription_trial_length'       => 7,
						Gift_Subscriptions::PRODUCT_PRICE  => '45',
						Gift_Subscriptions::PRODUCT_LENGTH => '3',
						Gift_Subscriptions::PRODUCT_LENGTH_PERIOD => 'month',
					],
					$meta
				),
			]
		);
	}

	/**
	 * Gift terms fall back to the plan: no price of their own, and one billing period.
	 * A variation inherits its plan's terms and overrides them field by field, and a
	 * length without a period it can use is ignored.
	 */
	public function test_gift_terms_fall_back_to_the_plan() {
		$yearly = wc_get_product( self::YEARLY );
		$this->assertSame(
			[
				'price'     => null,
				'interval'  => 1,
				'period'    => 'year',
				'message'   => '',
				'gift_only' => false,
			],
			Gift_Subscriptions::get_gift_terms( $yearly )
		);

		$plan      = $this->create_plan_with_gift_terms( 9720, [ Gift_Subscriptions::PRODUCT_EMAIL_MESSAGE => 'Includes the print edition.' ] );
		$inherits  = wc_create_mock_product(
			[
				'id'        => 9721,
				'type'      => 'subscription_variation',
				'parent_id' => 9720,
			]
		);
		$overrides = wc_create_mock_product(
			[
				'id'        => 9722,
				'type'      => 'subscription_variation',
				'parent_id' => 9720,
				'meta'      => [
					Gift_Subscriptions::PRODUCT_PRICE  => '80',
					Gift_Subscriptions::PRODUCT_LENGTH => '1',
					Gift_Subscriptions::PRODUCT_LENGTH_PERIOD => 'year',
				],
			]
		);
		$terms = Gift_Subscriptions::get_gift_terms( $inherits );
		$this->assertSame( [ 45.0, 3, 'month', 'Includes the print edition.' ], [ $terms['price'], $terms['interval'], $terms['period'], $terms['message'] ] );
		$terms = Gift_Subscriptions::get_gift_terms( $overrides );
		$this->assertSame( [ 80.0, 1, 'year', 'Includes the print edition.' ], [ $terms['price'], $terms['interval'], $terms['period'], $terms['message'] ] );

		$no_period = wc_create_mock_product(
			[
				'id'   => 9723,
				'type' => 'subscription',
				'meta' => [
					'_subscription_period'             => 'week',
					'_subscription_period_interval'    => 2,
					Gift_Subscriptions::PRODUCT_LENGTH => '6',
				],
			]
		);
		$terms = Gift_Subscriptions::get_gift_terms( $no_period );
		$this->assertSame( [ 2, 'week' ], [ $terms['interval'], $terms['period'] ], 'A length without a period is ignored.' );
		$this->assertSame( '2 weeks', Gift_Subscriptions::get_product_length_label( $no_period ) );
		$this->assertSame( '3 months', Gift_Subscriptions::get_product_length_label( $plan ) );
	}

	/**
	 * A gift in the cart sells on its plan's gift terms: the gift price replaces the price
	 * and the sign-up fee, and the gift length is its billing period. The plan itself, and
	 * the same plan bought for oneself, keep their own terms.
	 */
	public function test_gift_in_the_cart_sells_on_its_gift_terms() {
		$plan = $this->create_plan_with_gift_terms();

		$gift    = Gift_Subscriptions::apply_gift_terms( $this->gift_cart_item( 9720 ) + [ 'data' => clone $plan ] );
		$product = $gift['data'];
		$this->assertSame( 45.0, (float) $product->get_price() );
		$this->assertSame( 45.0, (float) $product->get_meta( '_subscription_price' ) );
		$this->assertSame( 0.0, WC_Subscriptions_Product::get_sign_up_fee( $product ) );
		$this->assertSame( 0, WC_Subscriptions_Product::get_trial_length( $product ) );
		$this->assertSame( [ 'month', 3 ], [ WC_Subscriptions_Product::get_period( $product ), WC_Subscriptions_Product::get_interval( $product ) ] );

		$again = Gift_Subscriptions::apply_gift_terms( $gift );
		$this->assertSame( [ 45.0, 'month', 3 ], [ (float) $again['data']->get_price(), WC_Subscriptions_Product::get_period( $again['data'] ), WC_Subscriptions_Product::get_interval( $again['data'] ) ], 'Loading the cart again changes nothing.' );

		$this->assertSame( 10.0, (float) $plan->get_price() );
		$this->assertSame( 5.0, WC_Subscriptions_Product::get_sign_up_fee( $plan ) );
		$this->assertSame( 1, WC_Subscriptions_Product::get_interval( $plan ) );

		$own = Gift_Subscriptions::apply_gift_terms(
			[
				'product_id'   => 9720,
				'variation_id' => 0,
				'data'         => clone $plan,
			]
		);
		$this->assertSame( 10.0, (float) $own['data']->get_price(), 'A plan bought for oneself keeps its price.' );
		$this->assertSame( 1, WC_Subscriptions_Product::get_interval( $own['data'] ) );

		$length_only = wc_create_mock_product(
			[
				'id'    => 9724,
				'type'  => 'subscription',
				'price' => '100',
				'meta'  => [
					'_subscription_period'             => 'year',
					'_subscription_sign_up_fee'        => '5',
					Gift_Subscriptions::PRODUCT_LENGTH => '2',
					Gift_Subscriptions::PRODUCT_LENGTH_PERIOD => 'year',
				],
			]
		);
		$gift = Gift_Subscriptions::apply_gift_terms( $this->gift_cart_item( 9724 ) + [ 'data' => clone $length_only ] );
		$this->assertSame( 100.0, (float) $gift['data']->get_price(), 'Without a gift price, the plan’s price stays.' );
		$this->assertSame( 5.0, WC_Subscriptions_Product::get_sign_up_fee( $gift['data'] ), 'And so does its sign-up fee.' );
		$this->assertSame( 2, WC_Subscriptions_Product::get_interval( $gift['data'] ) );
	}

	/**
	 * Unticking "This is a gift" puts the plan's own price, sign-up fee, billing period
	 * and trial back.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_unticking_the_gift_checkbox_restores_the_plan_terms() {
		Gift_Subscriptions::update_setting( true );
		$plan = $this->create_plan_with_gift_terms();
		$this->stub_cart(
			[
				'item' => [
					'product_id'   => 9720,
					'variation_id' => 0,
					'data'         => clone $plan,
				],
			]
		);

		$this->assertTrue( Gift_Subscriptions::set_cart_gift( true ) );
		$product = WC()->cart->cart_contents['item']['data'];
		$this->assertSame( [ 45.0, 3 ], [ (float) $product->get_price(), WC_Subscriptions_Product::get_interval( $product ) ] );

		$this->assertTrue( Gift_Subscriptions::set_cart_gift( false ) );
		$product = WC()->cart->cart_contents['item']['data'];
		$this->assertSame( 10.0, (float) $product->get_price() );
		$this->assertSame( 10.0, (float) $product->get_meta( '_subscription_price' ) );
		$this->assertSame( 5.0, WC_Subscriptions_Product::get_sign_up_fee( $product ) );
		$this->assertSame( [ 'month', 1 ], [ WC_Subscriptions_Product::get_period( $product ), WC_Subscriptions_Product::get_interval( $product ) ] );
		$this->assertSame( 7, WC_Subscriptions_Product::get_trial_length( $product ) );
	}

	/**
	 * A gift sold on a gift length runs that long once started, and records the terms it
	 * was sold on.
	 */
	public function test_gift_runs_for_its_gift_length() {
		Gift_Subscriptions::update_setting( true );
		$this->create_plan_with_gift_terms();
		$lengths = [
			[ 3, 'month', '+3 months' ],
			[ 12, 'month', '+12 months' ],
			[ 2, 'week', '+2 weeks' ],
		];
		foreach ( $lengths as [ $interval, $period, $expected ] ) {
			$gift   = $this->create_waiting_gift(
				[
					'product_id'       => 9720,
					'billing_interval' => $interval,
					'billing_period'   => $period,
				]
			);
			$before = time();
			$this->assertTrue( Gift_Subscriptions::activate( $gift ) );
			$this->assertEqualsWithDelta( strtotime( $expected, $before ), $gift->get_time( 'end' ), 5, $expected );
			$this->assertEqualsWithDelta( strtotime( $expected, $before ), Gift_Subscriptions::get_end_time( $gift, $before ), 5 );
		}

		$checkout = $this->create_subscription(
			[
				'product_id'       => 9720,
				'billing_interval' => 3,
				'meta'             => [ '_recipient_user_email_address' => 'sam.okafor@yourgroovydomain.com' ],
				'items'            => [
					new WC_Order_Item_Product(
						[
							'product_id' => 9720,
							'meta'       => [ Gift_Subscriptions::META_GIFT => '1' ],
						]
					),
				],
			]
		);
		Gift_Subscriptions::mark_gift( $checkout );
		$this->assertSame(
			[
				'price'    => 45.0,
				'interval' => 3,
				'period'   => 'month',
			],
			$checkout->get_meta( Gift_Subscriptions::META_TERMS )
		);
		$this->assertSame( '3 months', Gift_Subscriptions::get_subscription_length_label( $checkout ) );
	}

	/**
	 * A plan sold only as a gift is hidden from the shop and left out of every tier and
	 * subscribe offer, while the gift plan picker still offers it.
	 */
	public function test_gift_only_plan_is_offered_only_as_a_gift() {
		Gift_Subscriptions::update_setting( true );
		$plan      = $this->create_plan_with_gift_terms( 9720, [ Gift_Subscriptions::PRODUCT_GIFT_ONLY => 'yes' ] );
		$variation = wc_create_mock_product(
			[
				'id'        => 9721,
				'type'      => 'subscription_variation',
				'parent_id' => 9720,
			]
		);

		$this->assertTrue( Gift_Subscriptions::is_gift_only( $plan ) );
		$this->assertTrue( Gift_Subscriptions::is_gift_only( $variation ), 'A variation follows its plan.' );
		$this->assertFalse( Gift_Subscriptions::is_gift_only( self::MONTHLY ) );
		$this->assertTrue( Gift_Subscriptions::get_gift_terms( $variation )['gift_only'] );

		$this->assertFalse( Gift_Subscriptions::hide_gift_only_product( true, 9720 ) );
		$this->assertFalse( Gift_Subscriptions::hide_gift_only_product( true, 9721 ) );
		$this->assertTrue( Gift_Subscriptions::hide_gift_only_product( true, self::MONTHLY ) );

		$tier_ids = function ( array $tiers ): array {
			$ids = [];
			foreach ( $tiers as $products ) {
				foreach ( $products as $product ) {
					$ids[] = $product->get_id();
				}
			}
			return $ids;
		};
		$this->assertNotContains( 9720, $tier_ids( \Newspack\Subscriptions_Tiers::get_tiers_by_frequency() ) );
		$this->assertContains( self::MONTHLY, $tier_ids( \Newspack\Subscriptions_Tiers::get_tiers_by_frequency() ) );
		$this->assertContains( 9720, $tier_ids( \Newspack\Subscriptions_Tiers::get_tiers_by_frequency( null, null, true ) ) );
		$this->assertNotContains( 9720, array_map( fn( $product ) => $product->get_id(), \Newspack\Subscriptions_Tiers::get_tier_eligible_products( [ 'subscription' ] ) ) );
		$this->assertContains( 9720, $tier_ids( Gift_Subscriptions::get_plans()['groups'] ), 'The gift plan picker offers it.' );

		$gift = $this->create_waiting_gift( [ 'product_id' => 9720 ] );
		$this->assertNull( Gift_Subscriptions::get_subscribe_product( $gift ), 'Its recipient isn’t offered it to subscribe to.' );
	}

	/**
	 * A plan sold only as a gift can't be added to the cart from the shop, checked out
	 * for oneself, or turned back from a gift with the checkbox. As a gift it checks out,
	 * and an earlier subscription to it still renews.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_gift_only_plan_is_refused_for_oneself() {
		Gift_Subscriptions::update_setting( true );
		$this->create_plan_with_gift_terms( 9720, [ Gift_Subscriptions::PRODUCT_GIFT_ONLY => 'yes' ] );
		$own = [
			'product_id'   => 9720,
			'variation_id' => 0,
		];

		$this->stub_cart( [] );
		$this->assertFalse( Gift_Subscriptions::refuse_gift_only_purchase( true, 9720, 1 ) );
		$this->assertSame( [ 'error' ], array_values( $this->get_notices() ) );
		$this->assertTrue( Gift_Subscriptions::refuse_gift_only_purchase( true, self::MONTHLY, 1 ), 'Other plans add as before.' );
		$_GET[ Gift_Subscriptions::CART_ITEM_KEY ] = '1';
		$this->assertTrue( Gift_Subscriptions::refuse_gift_only_purchase( true, 9720, 1 ), 'Added as a gift, it goes in.' );
		$_GET = [];

		$this->stub_cart( [ 'item' => $own ] );
		Gift_Subscriptions::check_cart_items();
		$this->assertSame( [ 'This plan can only be given as a gift. Remove it from your cart to continue.' => 'error' ], $this->get_notices() );

		$this->stub_cart( [ 'item' => $own + [ 'subscription_renewal' => [ 'subscription_id' => 1 ] ] ] );
		Gift_Subscriptions::check_cart_items();
		$this->assertSame( [], $this->get_notices(), 'An earlier subscription to it renews.' );

		$this->stub_cart( [ 'item' => $this->gift_cart_item( 9720 ) ] );
		Gift_Subscriptions::check_cart_items();
		$this->assertSame( [], $this->get_notices(), 'As a gift it checks out.' );

		$this->stub_cart( [ 'item' => $own ] );
		$this->assertTrue( Gift_Subscriptions::set_cart_gift( true ) );
		$this->assertFalse( Gift_Subscriptions::set_cart_gift( false ), 'Unticking the checkbox can’t make it a plan for oneself.' );
		$this->assertTrue( Gift_Subscriptions::is_gift_cart() );
	}

	/**
	 * The gift fields save through the product options: a price above zero or nothing, a
	 * length within bounds or nothing, and a plain-text email message cut to its maximum,
	 * on a plan and on a variation.
	 */
	public function test_gift_fields_render_and_save() {
		Gift_Subscriptions::update_setting( true );
		$plan      = wc_create_mock_product(
			[
				'id'   => 9725,
				'type' => 'subscription',
			]
		);
		$variation = wc_create_mock_product(
			[
				'id'        => 9726,
				'type'      => 'subscription_variation',
				'parent_id' => 9725,
			]
		);

		$_POST = [
			'product-type'                            => 'subscription',
			Gift_Subscriptions::PRODUCT_PRICE         => '0',
			Gift_Subscriptions::PRODUCT_LENGTH        => '',
			Gift_Subscriptions::PRODUCT_LENGTH_PERIOD => 'month',
			Gift_Subscriptions::PRODUCT_EMAIL_MESSAGE => "Includes the <b>print</b> edition.\nEnjoy.",
			Gift_Subscriptions::PRODUCT_GIFT_ONLY     => 'on',
		];
		\Newspack\WooCommerce_Products::save_custom_product_options( 9725 );
		$this->assertSame( '', $plan->get_meta( Gift_Subscriptions::PRODUCT_PRICE ), 'A gift price of 0 is no gift price.' );
		$this->assertSame( '', $plan->get_meta( Gift_Subscriptions::PRODUCT_LENGTH ), 'An empty length stays empty.' );
		$this->assertSame( "Includes the print edition.\nEnjoy.", $plan->get_meta( Gift_Subscriptions::PRODUCT_EMAIL_MESSAGE ) );
		$this->assertSame( 'yes', $plan->get_meta( Gift_Subscriptions::PRODUCT_GIFT_ONLY ) );

		$_POST = [
			Gift_Subscriptions::PRODUCT_PRICE         => [ 2 => '45.50' ],
			Gift_Subscriptions::PRODUCT_LENGTH        => [ 2 => '30' ],
			Gift_Subscriptions::PRODUCT_LENGTH_PERIOD => [ 2 => 'week' ],
			Gift_Subscriptions::PRODUCT_EMAIL_MESSAGE => [ 2 => str_repeat( 'a', Gift_Subscriptions::EMAIL_MESSAGE_MAX + 50 ) ],
		];
		\Newspack\WooCommerce_Products::save_custom_variation_options( $variation, 2 );
		$_POST = [];
		$this->assertSame( '45.5', $variation->get_meta( Gift_Subscriptions::PRODUCT_PRICE ) );
		$this->assertSame( Gift_Subscriptions::LENGTH_MAX, $variation->get_meta( Gift_Subscriptions::PRODUCT_LENGTH ) );
		$this->assertSame( 'week', $variation->get_meta( Gift_Subscriptions::PRODUCT_LENGTH_PERIOD ) );
		$this->assertSame( Gift_Subscriptions::EMAIL_MESSAGE_MAX, mb_strlen( $variation->get_meta( Gift_Subscriptions::PRODUCT_EMAIL_MESSAGE ) ) );
		$this->assertSame( '', $variation->get_meta( Gift_Subscriptions::PRODUCT_GIFT_ONLY ), 'Gift Only is set on the plan, not a variation.' );

		ob_start();
		\Newspack\WooCommerce_Products::show_custom_variation_pricing_options(
			2,
			[ Gift_Subscriptions::PRODUCT_EMAIL_MESSAGE => [ 'Includes the print edition.' ] ],
			(object) [ 'ID' => 9726 ]
		);
		$form = ob_get_clean();
		$this->assertStringContainsString( '<textarea id="' . Gift_Subscriptions::PRODUCT_EMAIL_MESSAGE . '_2" name="' . Gift_Subscriptions::PRODUCT_EMAIL_MESSAGE . '[2]">Includes the print edition.</textarea>', $form );
		$this->assertStringContainsString( 'name="' . Gift_Subscriptions::PRODUCT_LENGTH . '[2]" value=""', $form, 'An empty length shows empty.' );
		$this->assertStringNotContainsString( 'show_if_subscription', $form, 'Variation fields stay visible on a variable plan.' );
	}

	/**
	 * A gift length other than one billing period of the plan saves only with a gift
	 * price. Without one, the length goes back to what it was, or to one billing period
	 * when that needs a gift price too, and the publisher is told why.
	 */
	public function test_custom_gift_length_needs_a_gift_price() {
		global $wc_mock_meta_box_errors;
		wc_mocks_reset_meta_box_errors();
		Gift_Subscriptions::update_setting( true );
		$plan = wc_create_mock_product(
			[
				'id'   => 9727,
				'name' => 'All access',
				'type' => 'subscription',
				'meta' => [
					'_subscription_period'             => 'year',
					Gift_Subscriptions::PRODUCT_LENGTH => 12,
					Gift_Subscriptions::PRODUCT_LENGTH_PERIOD => 'month',
				],
			]
		);
		$save_plan = function ( array $fields ) {
			$_POST = $fields + [ 'product-type' => 'subscription' ];
			do_action( 'woocommerce_process_product_meta', 9727 );
			$_POST = [];
		};

		$save_plan(
			[
				Gift_Subscriptions::PRODUCT_LENGTH        => '6',
				Gift_Subscriptions::PRODUCT_LENGTH_PERIOD => 'month',
			]
		);
		$this->assertSame( [ 12, 'month' ], [ $plan->get_meta( Gift_Subscriptions::PRODUCT_LENGTH ), $plan->get_meta( Gift_Subscriptions::PRODUCT_LENGTH_PERIOD ) ], 'The length it had stays.' );
		$this->assertSame( [ 'Gift Length wasn’t saved for All access. Add a Gift Price to sell a gift that’s longer or shorter than one billing period.' ], $wc_mock_meta_box_errors );

		wc_mocks_reset_meta_box_errors();
		$save_plan(
			[
				Gift_Subscriptions::PRODUCT_LENGTH        => '1',
				Gift_Subscriptions::PRODUCT_LENGTH_PERIOD => 'year',
			]
		);
		$this->assertSame( [ 1, 'year' ], [ $plan->get_meta( Gift_Subscriptions::PRODUCT_LENGTH ), $plan->get_meta( Gift_Subscriptions::PRODUCT_LENGTH_PERIOD ) ], 'One billing period needs no gift price.' );
		$this->assertSame( [], $wc_mock_meta_box_errors );

		$save_plan(
			[
				Gift_Subscriptions::PRODUCT_PRICE         => '150',
				Gift_Subscriptions::PRODUCT_LENGTH        => '2',
				Gift_Subscriptions::PRODUCT_LENGTH_PERIOD => 'year',
			]
		);
		$this->assertSame( [ 2, 'year' ], [ $plan->get_meta( Gift_Subscriptions::PRODUCT_LENGTH ), $plan->get_meta( Gift_Subscriptions::PRODUCT_LENGTH_PERIOD ) ], 'With a gift price, any length saves.' );
		$this->assertSame( [], $wc_mock_meta_box_errors );

		$variation = wc_create_mock_product(
			[
				'id'        => 9728,
				'name'      => 'All access - Print',
				'type'      => 'subscription_variation',
				'parent_id' => 9729,
				'meta'      => [
					Gift_Subscriptions::PRODUCT_PRICE  => '45',
					Gift_Subscriptions::PRODUCT_LENGTH => 3,
					Gift_Subscriptions::PRODUCT_LENGTH_PERIOD => 'month',
				],
			]
		);
		$_POST = [
			Gift_Subscriptions::PRODUCT_PRICE         => [ 1 => '' ],
			Gift_Subscriptions::PRODUCT_LENGTH        => [ 1 => '3' ],
			Gift_Subscriptions::PRODUCT_LENGTH_PERIOD => [ 1 => 'month' ],
		];
		do_action( 'woocommerce_admin_process_variation_object', $variation, 1 );
		do_action( 'woocommerce_save_product_variation', 9728, 1 );
		$_POST = [];
		$this->assertSame( '', $variation->get_meta( Gift_Subscriptions::PRODUCT_LENGTH ), 'With the gift price gone, the length it had needs one too, so the gift lasts one billing period.' );
		$this->assertSame( 1, Gift_Subscriptions::get_gift_terms( $variation )['interval'] );
		$this->assertCount( 1, $wc_mock_meta_box_errors );
		$this->assertStringContainsString( 'All access - Print', $wc_mock_meta_box_errors[0] );
	}

	/**
	 * A gift-only plan carries the visibility terms of a hidden product, so catalogs that
	 * query products, such as the product blocks and the Store API, leave it out. Its
	 * terms come back after WooCommerce replaces them, and a plan that stops being
	 * gift-only gets back the catalog visibility it had.
	 */
	public function test_gift_only_plan_is_left_out_of_product_queries() {
		if ( ! taxonomy_exists( 'product_visibility' ) ) {
			register_taxonomy( 'product_visibility', 'product' );
		}
		$id    = self::factory()->post->create();
		$plan  = wc_create_mock_product(
			[
				'id'                 => $id,
				'type'               => 'subscription',
				'catalog_visibility' => 'catalog',
				'meta'               => [ Gift_Subscriptions::PRODUCT_GIFT_ONLY => 'yes' ],
			]
		);
		$terms = function () use ( $id ): array {
			$slugs = wp_get_object_terms( $id, 'product_visibility', [ 'fields' => 'slugs' ] );
			sort( $slugs );
			return $slugs;
		};
		wp_set_object_terms( $id, [ 'featured', 'exclude-from-search' ], 'product_visibility' );

		do_action( 'woocommerce_after_product_object_save', $plan, null );
		$this->assertSame( [ 'exclude-from-catalog', 'exclude-from-search', 'featured' ], $terms() );

		wp_set_object_terms( $id, [ 'featured', 'exclude-from-search' ], 'product_visibility' );
		do_action( 'woocommerce_product_set_visibility', $id, 'catalog' );
		$this->assertSame( [ 'exclude-from-catalog', 'exclude-from-search', 'featured' ], $terms(), 'WooCommerce resetting the terms doesn’t put it back in the catalog.' );

		$plan->set_catalog_visibility( 'hidden' );
		do_action( 'woocommerce_after_product_object_save', $plan, null );
		$this->assertSame( 'catalog', get_post_meta( $id, Gift_Subscriptions::PRODUCT_KEPT_VISIBILITY, true ), 'Read back from the terms as hidden, it keeps the visibility it had.' );

		$plan->update_meta_data( Gift_Subscriptions::PRODUCT_GIFT_ONLY, 'no' );
		do_action( 'woocommerce_after_product_object_save', $plan, null );
		$this->assertSame( [ 'exclude-from-search', 'featured' ], $terms(), 'No longer gift-only, it gets back the visibility it had.' );
		$this->assertSame( 'catalog', $plan->get_catalog_visibility( 'edit' ) );
		$this->assertSame( '', get_post_meta( $id, Gift_Subscriptions::PRODUCT_KEPT_VISIBILITY, true ) );
	}

	/**
	 * Plan IDs in each group of the gift picker.
	 *
	 * @param array $plans Plans as get_plans() returns them.
	 * @return array
	 */
	private function get_picker_ids( array $plans ): array {
		return array_map( fn( $products ) => array_map( fn( $product ) => $product->get_id(), $products ), $plans['groups'] );
	}

	/**
	 * The gift picker offers plans the shop shows, and a plan hidden from the shop only
	 * when it's sold only as a gift. While every gift lasts one month or one year it keeps
	 * its Monthly and Yearly tabs; any other length puts every plan in one list, the
	 * shortest gift first, then the cheapest.
	 */
	public function test_gift_picker_lays_out_plans_by_gift_length() {
		Gift_Subscriptions::update_setting( true );
		$plan = function ( int $id, array $data = [], array $meta = [] ) {
			return wc_create_mock_product(
				array_merge(
					[
						'id'    => $id,
						'name'  => 'Plan ' . $id,
						'type'  => 'subscription',
						'price' => '20',
						'meta'  => $meta,
					],
					$data
				)
			);
		};
		wc_get_product( self::MONTHLY )->set_price( '8' );
		wc_get_product( self::YEARLY )->set_price( '80' );
		$plan( 9730, [ 'catalog_visibility' => 'hidden' ] );
		$plan( 9731, [ 'catalog_visibility' => 'search' ] );
		$plan( 9732, [ 'catalog_visibility' => 'catalog' ] );
		$plan( 9733, [ 'catalog_visibility' => 'hidden' ], [ Gift_Subscriptions::PRODUCT_GIFT_ONLY => 'yes' ] );
		$plan( 9734, [ 'status' => 'private' ] );

		$plans = Gift_Subscriptions::get_plans();
		$this->assertSame( 'tabs', $plans['layout'] );
		$this->assertSame(
			[
				'month_1' => [ self::MONTHLY, 9732, 9733 ],
				'year_1'  => [ self::YEARLY ],
			],
			$this->get_picker_ids( $plans ),
			'Hidden, search-only and private plans are left out, unless sold only as a gift.'
		);

		$plan(
			9732,
			[ 'catalog_visibility' => 'catalog' ],
			[
				Gift_Subscriptions::PRODUCT_PRICE         => '45',
				Gift_Subscriptions::PRODUCT_LENGTH        => 3,
				Gift_Subscriptions::PRODUCT_LENGTH_PERIOD => 'month',
			]
		);
		$plans = Gift_Subscriptions::get_plans();
		$this->assertSame( 'list', $plans['layout'] );
		$this->assertSame( [ 'all' => [ self::MONTHLY, 9733, 9732, self::YEARLY ] ], $this->get_picker_ids( $plans ) );

		$plan(
			9732,
			[ 'catalog_visibility' => 'catalog' ],
			[
				Gift_Subscriptions::PRODUCT_PRICE         => '150',
				Gift_Subscriptions::PRODUCT_LENGTH        => 2,
				Gift_Subscriptions::PRODUCT_LENGTH_PERIOD => 'year',
			]
		);
		$plans = Gift_Subscriptions::get_plans();
		$this->assertSame( 'list', $plans['layout'] );
		$this->assertSame( [ 'all' => [ self::MONTHLY, 9733, self::YEARLY, 9732 ] ], $this->get_picker_ids( $plans ) );
	}

	/**
	 * A gift button's picker groups a product's plans by gift length like the gift picker:
	 * Monthly and Yearly tabs only while every gift lasts one month or one year, so a
	 * 3-month gift of a monthly plan never sits under Monthly. Plans sold only as a gift
	 * stay in it.
	 */
	public function test_gift_button_picker_groups_plans_by_gift_length() {
		Gift_Subscriptions::update_setting( true );
		$group = function ( array $children ) {
			return wc_create_mock_product(
				[
					'id'       => 9740,
					'type'     => 'grouped',
					'children' => $children,
				]
			);
		};
		$ids   = fn( array $tiers ) => array_map( fn( $products ) => array_map( fn( $product ) => $product->get_id(), $products ), $tiers );
		$this->create_plan_with_gift_terms( 9741, [ Gift_Subscriptions::PRODUCT_GIFT_ONLY => 'yes' ] );

		$this->assertSame(
			[
				'month_1' => [ self::MONTHLY ],
				'year_1'  => [ self::YEARLY ],
			],
			$ids( Gift_Subscriptions::get_gift_form_tiers( $group( [ self::MONTHLY, self::YEARLY ] ) ) )
		);
		$this->assertSame(
			[ 'all' => [ self::MONTHLY, 9741, self::YEARLY ] ],
			$ids( Gift_Subscriptions::get_gift_form_tiers( $group( [ self::YEARLY, 9741, self::MONTHLY ] ) ) ),
			'A 3-month gift puts every plan in one list, the gift-only plan included.'
		);
		$this->assertSame( [], Gift_Subscriptions::get_gift_form_tiers( null ) );

		$form_product = $group( [ self::MONTHLY, 9741 ] );
		$filter       = fn( $tiers, $product ) => Gift_Subscriptions::get_gift_form_tiers( $product );
		add_filter( 'newspack_subscriptions_tiers_form_tiers', $filter, 10, 2 );
		ob_start();
		Subscriptions_Tiers::render_form( $form_product );
		$html = ob_get_clean();
		remove_filter( 'newspack_subscriptions_tiers_form_tiers', $filter, 10 );
		$this->assertStringNotContainsString( 'newspack-ui__segmented-control__tabs', $html );
		$this->assertStringContainsString( 'value="9741"', $html, 'The form offers the gift-only plan.' );
	}

	/**
	 * The picker shows each plan's gift price and length, with the Monthly and Yearly tabs
	 * only while every gift fits them.
	 */
	public function test_gift_picker_renders_its_layout() {
		Gift_Subscriptions::update_setting( true );
		$render = function () {
			ob_start();
			My_Account_Gift_Subscriptions::render_plan_picker( Gift_Subscriptions::get_plans() );
			return ob_get_clean();
		};

		$tabs = $render();
		$this->assertStringContainsString( 'newspack-ui__segmented-control__tabs', $tabs );
		$this->assertStringContainsString( 'Each plan shows how long the gift lasts.', $tabs );

		$this->create_plan_with_gift_terms();
		$list = $render();
		$this->assertStringNotContainsString( 'newspack-ui__segmented-control__tabs', $list );
		$this->assertSame( 1, substr_count( $list, 'newspack-ui__segmented-control__panel' ), 'Every plan is in one list.' );
		$this->assertMatchesRegularExpression( '/3 months for <span class="woocommerce-Price-amount amount">.*45\.00/', $list, 'A plan shows its gift price and length.' );
	}

	/**
	 * The gift button's editor summary says what a gift sells for, only for a product
	 * that sets gift terms of its own.
	 */
	public function test_gift_summary_names_the_gift_terms() {
		$this->assertNull( Gift_Subscriptions::get_gift_summary( wc_get_product( self::MONTHLY ) ) );
		$this->assertSame( '3 months for $45.00', Gift_Subscriptions::get_gift_summary( $this->create_plan_with_gift_terms() ) );
		$variation = wc_create_mock_product(
			[
				'id'        => 9721,
				'type'      => 'subscription_variation',
				'parent_id' => 9720,
			]
		);
		$this->assertSame( '3 months for $45.00', Gift_Subscriptions::get_gift_summary( $variation ), 'A variation shows its plan’s gift terms.' );
	}

	/**
	 * A paid gift waiting to be delivered a given way.
	 *
	 * @param string $delivery How it's delivered.
	 * @param int    $send_at  When a scheduled gift's email goes out.
	 * @return WC_Subscription
	 */
	private function create_undelivered_gift( string $delivery, int $send_at = 0 ): WC_Subscription {
		$meta = [
			Gift_Subscriptions::META_GIFT           => '1',
			Gift_Subscriptions::META_PAID           => time() - HOUR_IN_SECONDS,
			Gift_Subscriptions::META_DELIVERY       => $delivery,
			Gift_Subscriptions::META_RECIPIENT_NAME => 'Sam Okafor',
			'_recipient_user'                       => (string) $this->recipient_id,
			'_recipient_user_email_address'         => 'sam.okafor@yourgroovydomain.com',
		];
		if ( $send_at ) {
			$meta[ Gift_Subscriptions::META_SEND_AT ] = $send_at;
		}
		return $this->create_waiting_gift( [ 'meta' => $meta ] );
	}

	/**
	 * When an action is next due for a gift.
	 *
	 * @param string $hook Action.
	 * @param array  $args Arguments.
	 * @return int|false
	 */
	private function next_action( string $hook, array $args ) {
		return as_next_scheduled_action( $hook, $args, Gift_Subscriptions::ACTION_GROUP );
	}

	/**
	 * Body of the last email sent.
	 *
	 * @return string
	 */
	private function get_last_email_body(): string {
		$sent = tests_retrieve_phpmailer_instance()->get_sent();
		return $sent ? quoted_printable_decode( $sent->body ) : '';
	}

	/**
	 * A scheduled gift sends nothing at payment, stays out of the recipient's account, and
	 * goes out once on its date, which starts its reminders.
	 */
	public function test_scheduled_gift_is_emailed_on_its_date() {
		$send_at = time() + 3 * DAY_IN_SECONDS;
		$gift    = $this->create_undelivered_gift( Gift_Subscriptions::DELIVERY_SCHEDULED, $send_at );

		Gift_Subscriptions::send_paid_gift_emails( $gift->get_parent_id() );

		$this->assertSame( [], $this->get_last_email_recipients() );
		$this->assertSame( $send_at, $this->next_action( Gift_Subscriptions::SEND_ACTION, [ $gift->get_id() ] ) );
		$this->assertFalse( Gift_Subscriptions::is_delivered( $gift ) );
		$this->assertSame( $send_at, Gift_Subscriptions::get_send_at( $gift ) );
		$this->assertSame( [], Gift_Subscriptions::get_waiting_gifts( $this->recipient_id ), 'The recipient doesn’t see it before its date.' );
		$this->assertFalse( Gift_Subscriptions::resend_email( $gift, $this->giver_id ), 'Nothing to resend before its date.' );

		$this->assertTrue( Gift_Subscriptions::send_scheduled_gift( $gift->get_id() ) );
		$this->assertSame( [ 'sam.okafor@yourgroovydomain.com' ], $this->get_last_email_recipients() );
		$this->assertTrue( Gift_Subscriptions::is_delivered( $gift ) );
		$this->assertSame( 0, Gift_Subscriptions::get_send_at( $gift ) );
		$this->assertCount( 1, Gift_Subscriptions::get_waiting_gifts( $this->recipient_id ) );
		$delivered = (int) $gift->get_meta( Gift_Subscriptions::META_DELIVERED );
		foreach ( Gift_Subscriptions::REMINDER_DAYS as $days ) {
			$this->assertSame( $delivered + $days * DAY_IN_SECONDS, $this->next_action( Gift_Subscriptions::REMINDER_ACTION, [ $gift->get_id(), $days ] ) );
		}

		reset_phpmailer_instance();
		$this->assertFalse( Gift_Subscriptions::send_scheduled_gift( $gift->get_id() ), 'It goes out once.' );
		$this->assertSame( [], $this->get_last_email_recipients() );
	}

	/**
	 * A scheduled gift paid for after its date goes out at once.
	 */
	public function test_scheduled_gift_past_its_date_is_emailed_at_once() {
		$gift = $this->create_undelivered_gift( Gift_Subscriptions::DELIVERY_SCHEDULED, time() - MINUTE_IN_SECONDS );

		Gift_Subscriptions::send_paid_gift_emails( $gift->get_parent_id() );

		$this->assertSame( [ 'sam.okafor@yourgroovydomain.com' ], $this->get_last_email_recipients() );
		$this->assertFalse( $this->next_action( Gift_Subscriptions::SEND_ACTION, [ $gift->get_id() ] ) );
	}

	/**
	 * A scheduled gift that stops waiting before its date, started or refunded, isn't sent,
	 * and its email is unscheduled once it starts.
	 */
	public function test_scheduled_gift_is_not_sent_once_it_stops_waiting() {
		$this->verify_recipient();
		$started = $this->create_undelivered_gift( Gift_Subscriptions::DELIVERY_SCHEDULED, time() + DAY_IN_SECONDS );
		Gift_Subscriptions::send_paid_gift_emails( $started->get_parent_id() );
		Gift_Subscriptions::activate( $started );

		$this->assertFalse( $this->next_action( Gift_Subscriptions::SEND_ACTION, [ $started->get_id() ] ) );
		$this->assertFalse( Gift_Subscriptions::send_scheduled_gift( $started->get_id() ) );

		$refunded = $this->create_undelivered_gift( Gift_Subscriptions::DELIVERY_SCHEDULED, time() + DAY_IN_SECONDS );
		$refunded->get_parent()->data['status'] = 'refunded';
		$this->assertFalse( Gift_Subscriptions::send_scheduled_gift( $refunded->get_id() ) );
		$this->assertSame( [ 'maya.chen@yourgroovydomain.com' ], $this->get_last_email_recipients(), 'Only the giver heard of the started gift.' );
	}

	/**
	 * A scheduled email that fails to send is tried again an hour later, a few times.
	 */
	public function test_failed_scheduled_email_is_retried() {
		$gift = $this->create_undelivered_gift( Gift_Subscriptions::DELIVERY_SCHEDULED, time() - MINUTE_IN_SECONDS );
		add_filter( 'pre_wp_mail', '__return_false' );

		$this->assertFalse( Gift_Subscriptions::send_scheduled_gift( $gift->get_id() ) );
		$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, $this->next_action( Gift_Subscriptions::SEND_ACTION, [ $gift->get_id(), 1 ] ), 5 );

		$this->assertFalse( Gift_Subscriptions::send_scheduled_gift( $gift->get_id(), Gift_Subscriptions::SEND_RETRY_LIMIT ) );
		$this->assertFalse( $this->next_action( Gift_Subscriptions::SEND_ACTION, [ $gift->get_id(), Gift_Subscriptions::SEND_RETRY_LIMIT + 1 ] ) );
		remove_filter( 'pre_wp_mail', '__return_false' );
		Gift_Subscriptions::unschedule_delivery( $gift );
		$this->assertFalse( $this->next_action( Gift_Subscriptions::SEND_ACTION, [ $gift->get_id(), 1 ] ) );
	}

	/**
	 * A gift its giver hands over sends no email and gets no reminders. Its link opens it,
	 * but never signs anyone in or verifies an address, and its first visit delivers it.
	 */
	public function test_handed_over_gift_has_a_link_and_no_email() {
		$gift = $this->create_undelivered_gift( Gift_Subscriptions::DELIVERY_SELF );
		$gift->update_meta_data( Gift_Subscriptions::META_CREATED_ACCOUNT, $this->recipient_id );

		Gift_Subscriptions::send_paid_gift_emails( $gift->get_parent_id() );

		$this->assertSame( [], $this->get_last_email_recipients() );
		$key = (string) $gift->get_meta( Gift_Subscriptions::META_LINK_KEY );
		$this->assertNotSame( '', $key );
		$this->assertTrue( Gift_Subscriptions::is_valid_key( $gift, $key ) );
		$this->assertSame( Gift_Subscriptions::get_open_url( $gift, $key ), Gift_Subscriptions::get_gift_link( $gift ) );
		$this->assertFalse( Gift_Subscriptions::is_delivered( $gift ) );
		$this->assertSame( [], Gift_Subscriptions::get_waiting_gifts( $this->recipient_id ) );
		$this->assertFalse( Gift_Subscriptions::resend_email( $gift, $this->giver_id ) );

		$url = Gift_Subscriptions::open_gift( $gift->get_id(), $key );
		$this->assertSame( 0, get_current_user_id(), 'The link signs no one in, even to the account the gift created.' );
		$this->assertSame( Gift_Subscriptions::get_sign_in_url( $gift ), $url );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $gift ) );

		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $gift->get_id() . ':' . $key; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		wp_set_current_user( $this->giver_id );
		$this->visit_link_without_redirect( $gift );
		$this->assertFalse( Gift_Subscriptions::is_delivered( $gift ), 'The giver trying the link doesn’t deliver it.' );

		wp_set_current_user( $this->recipient_id );
		$this->assertTrue( Gift_Subscriptions::must_verify( $this->recipient_id ), 'Sanity: the recipient is unverified.' );
		try {
			$this->visit_link_without_redirect( $gift );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'Unexpected redirect', $e->getMessage(), 'Sent to verify their address.' );
		}
		$this->assertTrue( Gift_Subscriptions::must_verify( $this->recipient_id ), 'The link doesn’t verify the recipient.' );
		$this->assertTrue( Gift_Subscriptions::is_delivered( $gift ) );
		$this->assertCount( 1, Gift_Subscriptions::get_waiting_gifts( $this->recipient_id ) );
		foreach ( Gift_Subscriptions::REMINDER_DAYS as $days ) {
			$this->assertFalse( $this->next_action( Gift_Subscriptions::REMINDER_ACTION, [ $gift->get_id(), $days ] ) );
		}
		$this->assertFalse( Gift_Subscriptions::send_reminder( $gift->get_id(), 7 ) );
		$this->assertSame( [], $this->get_last_email_recipients() );
	}

	/**
	 * The giver's page of a gift they hand over offers the link to copy; a scheduled gift's
	 * shows when it's sent and offers no resend.
	 */
	public function test_giver_page_offers_the_link_or_the_send_date() {
		$handed = $this->create_undelivered_gift( Gift_Subscriptions::DELIVERY_SELF );
		Gift_Subscriptions::send_paid_gift_emails( $handed->get_parent_id() );
		wp_set_current_user( $this->giver_id );

		$page = $this->capture(
			function () use ( $handed ) {
				load_template( NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/gift-subscription.php', false, [ 'subscription' => $handed ] );
			}
		);
		$this->assertStringContainsString( 'data-newspack-gift-link="' . esc_url( Gift_Subscriptions::get_gift_link( $handed ) ) . '"', $page );
		$this->assertStringNotContainsString( 'value="resend"', $page );

		$send_at   = time() + 2 * DAY_IN_SECONDS;
		$scheduled = $this->create_undelivered_gift( Gift_Subscriptions::DELIVERY_SCHEDULED, $send_at );
		$page      = $this->capture(
			function () use ( $scheduled ) {
				load_template( NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/gift-subscription.php', false, [ 'subscription' => $scheduled ] );
			}
		);
		$this->assertStringContainsString( My_Account_Donations::format_timestamp( $send_at ), $page );
		$this->assertStringNotContainsString( 'value="resend"', $page );
		$this->assertStringNotContainsString( 'data-newspack-gift-link', $page );

		$row = $this->capture(
			function () use ( $scheduled ) {
				My_Account_Gift_Subscriptions::render_given_row( $scheduled );
			}
		);
		$this->assertStringContainsString( 'Unopened, sends ' . My_Account_Donations::format_timestamp( $send_at ), $row );

		wp_set_current_user( $this->recipient_id );
		$page = $this->capture(
			function () use ( $scheduled ) {
				load_template( NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/gift-subscription.php', false, [ 'subscription' => $scheduled ] );
			}
		);
		$this->assertStringNotContainsString( 'Start gift', $page, 'The recipient can’t open it early by its address.' );
	}

	/**
	 * Reminders go to a recipient whose gift still waits, with a link of their own beside the
	 * earlier ones, and stop once the gift starts.
	 */
	public function test_reminders_keep_earlier_links_working() {
		$this->verify_recipient();
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift );
		$this->assertFalse( Gift_Subscriptions::send_reminder( $gift->get_id(), 7 ), 'Not before the gift reached them.' );

		Gift_Subscriptions::send_received_email( $gift );
		reset_phpmailer_instance();
		$this->assertTrue( Gift_Subscriptions::send_reminder( $gift->get_id(), 7 ) );
		$this->assertSame( [ 'sam.okafor@yourgroovydomain.com' ], $this->get_last_email_recipients() );
		$this->assertTrue( Gift_Subscriptions::is_valid_key( $gift, self::KEY ), 'The first link still works.' );
		$this->assertCount( 3, $gift->get_meta( Gift_Subscriptions::META_KEY ) );
		$this->assertSame( 0, (int) $gift->get_meta( Gift_Subscriptions::META_RESENDS ) );

		Gift_Subscriptions::send_reminder( $gift->get_id(), 30 );
		$this->assertCount( Gift_Subscriptions::KEY_LIMIT, $gift->get_meta( Gift_Subscriptions::META_KEY ) );
		$this->assertFalse( Gift_Subscriptions::is_valid_key( $gift, self::KEY ), 'A fourth key drops the oldest.' );

		Gift_Subscriptions::activate( $gift );
		reset_phpmailer_instance();
		$this->assertFalse( Gift_Subscriptions::send_reminder( $gift->get_id(), 30 ) );
		$this->assertSame( [], $this->get_last_email_recipients() );
		$this->assertFalse( $this->next_action( Gift_Subscriptions::REMINDER_ACTION, [ $gift->get_id(), 30 ] ) );
	}

	/**
	 * The plan's gift email message gets its own paragraph, escaped, and none when the plan
	 * has no message.
	 */
	public function test_gift_email_carries_the_plan_message() {
		$this->create_plan_with_gift_terms( 9720, [ Gift_Subscriptions::PRODUCT_EMAIL_MESSAGE => "Welcome aboard.\nRead <b>everything</b>." ] );
		$with_message = $this->create_waiting_gift( [ 'items' => [ new WC_Order_Item_Product( [ 'product_id' => 9720 ] ) ] ] );

		Gift_Subscriptions::send_received_email( $with_message );
		$body = $this->get_last_email_body();
		$this->assertMatchesRegularExpression( '#<p class="' . Gift_Subscriptions::MESSAGE_CLASS . '"[^>]*>Welcome aboard.<br>\s*Read &lt;b&gt;everything&lt;/b&gt;.</p>#', $body );

		reset_phpmailer_instance();
		Gift_Subscriptions::send_received_email( $this->create_waiting_gift() );
		$body = $this->get_last_email_body();
		$this->assertStringNotContainsString( Gift_Subscriptions::MESSAGE_CLASS, $body );
		$this->assertDoesNotMatchRegularExpression( '#<p[^>]*>\s*</p>#', $body );
	}

	/**
	 * The account a gift made is announced as a new reader once, when the gift reaches
	 * them, without signing anyone in; an account the recipient had is never announced.
	 */
	public function test_new_recipient_account_is_announced_on_delivery() {
		$events = [];
		$record = function ( ...$args ) use ( &$events ) {
			$events[] = $args;
		};
		add_action( 'newspack_registered_reader', $record, 10, 5 );
		$existing = $this->create_waiting_gift();
		Gift_Subscriptions::send_received_email( $existing );
		$this->assertSame( [], $events, 'No event for an account the recipient had.' );

		$scheduled = $this->create_undelivered_gift( Gift_Subscriptions::DELIVERY_SCHEDULED, time() + DAY_IN_SECONDS );
		update_user_meta( $this->recipient_id, Gift_Subscriptions::USER_META_UNANNOUNCED, 1 );
		Gift_Subscriptions::send_paid_gift_emails( $scheduled->get_parent_id() );
		$this->assertSame( [], $events, 'Not before the gift reaches them.' );

		Gift_Subscriptions::send_scheduled_gift( $scheduled->get_id() );
		Gift_Subscriptions::send_reminder( $scheduled->get_id(), 7 );
		remove_action( 'newspack_registered_reader', $record, 10 );

		$this->assertCount( 1, $events );
		$this->assertSame( [ 'sam.okafor@yourgroovydomain.com', false, $this->recipient_id, false ], array_slice( $events[0], 0, 4 ) );
		$this->assertSame( Gift_Subscriptions::REGISTRATION_METHOD, $events[0][4]['registration_method'] );
		$this->assertSame( '', get_user_meta( $this->recipient_id, Gift_Subscriptions::USER_META_UNANNOUNCED, true ) );
		$this->assertSame( 0, did_action( 'newspack_registered_reader_via_woo' ) );
		$this->assertSame( 0, get_current_user_id() );
	}

	/**
	 * A reader account a gift made, never used.
	 *
	 * @param string $email Email address.
	 * @return int
	 */
	private function create_unused_gift_account( string $email ): int {
		$user_id = self::factory()->user->create( [ 'user_email' => $email ] );
		Reader_Activation::add_default_reader_metadata( $user_id );
		update_user_meta( $user_id, Reader_Activation::REGISTRATION_METHOD, Gift_Subscriptions::REGISTRATION_METHOD );
		update_user_meta( $user_id, Gift_Subscriptions::USER_META_UNANNOUNCED, 1 );
		return $user_id;
	}

	/**
	 * A gift the giver hands over can be emailed instead: the email goes out, and the link
	 * they copied stops working. Only the giver can do it.
	 */
	public function test_handed_over_gift_can_be_emailed_instead() {
		$gift = $this->create_undelivered_gift( Gift_Subscriptions::DELIVERY_SELF );
		Gift_Subscriptions::send_paid_gift_emails( $gift->get_parent_id() );
		$key = (string) $gift->get_meta( Gift_Subscriptions::META_LINK_KEY );
		$this->assertTrue( Gift_Subscriptions::can_send_now( $gift ) );

		$this->assertFalse( Gift_Subscriptions::send_now( $gift, $this->recipient_id ) );
		$this->assertSame( [], $this->get_last_email_recipients() );

		$this->assertTrue( Gift_Subscriptions::send_now( $gift, $this->giver_id ) );
		$this->assertSame( [ 'sam.okafor@yourgroovydomain.com' ], $this->get_last_email_recipients() );
		$this->assertSame( Gift_Subscriptions::DELIVERY_EMAIL, Gift_Subscriptions::get_delivery( $gift ) );
		$this->assertSame( '', (string) $gift->get_meta( Gift_Subscriptions::META_LINK_KEY ) );
		$this->assertFalse( Gift_Subscriptions::is_valid_key( $gift, $key ), 'The copied link stops working.' );
		$this->assertCount( 1, $gift->get_meta( Gift_Subscriptions::META_KEY ) );
		$this->assertSame( '', Gift_Subscriptions::get_gift_link( $gift ) );
		$this->assertTrue( Gift_Subscriptions::is_delivered( $gift ) );
		$this->assertFalse( Gift_Subscriptions::can_send_now( $gift ) );
		$this->assertSame( 'success', $this->get_notices()['We emailed the gift to sam.okafor@yourgroovydomain.com.'] ?? '' );
	}

	/**
	 * A gift its recipient already opened by the handed-over link still gets reminders once
	 * it's emailed instead.
	 */
	public function test_handed_over_gift_emailed_after_its_link_was_opened_gets_reminders() {
		$gift = $this->create_undelivered_gift( Gift_Subscriptions::DELIVERY_SELF );
		Gift_Subscriptions::send_paid_gift_emails( $gift->get_parent_id() );
		Gift_Subscriptions::mark_delivered( $gift );

		$this->assertTrue( Gift_Subscriptions::send_now( $gift, $this->giver_id ) );
		foreach ( Gift_Subscriptions::REMINDER_DAYS as $days ) {
			$this->assertNotFalse( $this->next_action( Gift_Subscriptions::REMINDER_ACTION, [ $gift->get_id(), $days ] ) );
		}
	}

	/**
	 * A scheduled gift can be sent before its date; its scheduled email is unscheduled.
	 */
	public function test_scheduled_gift_can_be_sent_now() {
		$gift = $this->create_undelivered_gift( Gift_Subscriptions::DELIVERY_SCHEDULED, time() + 3 * DAY_IN_SECONDS );
		Gift_Subscriptions::send_paid_gift_emails( $gift->get_parent_id() );

		$this->assertTrue( Gift_Subscriptions::send_now( $gift, $this->giver_id ) );

		$this->assertSame( [ 'sam.okafor@yourgroovydomain.com' ], $this->get_last_email_recipients() );
		$this->assertFalse( $this->next_action( Gift_Subscriptions::SEND_ACTION, [ $gift->get_id() ] ) );
		$this->assertSame( 0, Gift_Subscriptions::get_send_at( $gift ) );
		$this->assertFalse( Gift_Subscriptions::can_send_now( $gift ) );
	}

	/**
	 * A scheduled gift whose email fails to go out now keeps its date.
	 */
	public function test_scheduled_gift_keeps_its_date_when_sending_now_fails() {
		$send_at = time() + 3 * DAY_IN_SECONDS;
		$gift    = $this->create_undelivered_gift( Gift_Subscriptions::DELIVERY_SCHEDULED, $send_at );
		Gift_Subscriptions::send_paid_gift_emails( $gift->get_parent_id() );
		add_filter( 'pre_wp_mail', '__return_false' );

		$this->assertFalse( Gift_Subscriptions::send_now( $gift, $this->giver_id ) );
		remove_filter( 'pre_wp_mail', '__return_false' );

		$this->assertSame( $send_at, $this->next_action( Gift_Subscriptions::SEND_ACTION, [ $gift->get_id() ] ) );
		$this->assertSame( Gift_Subscriptions::DELIVERY_SCHEDULED, Gift_Subscriptions::get_delivery( $gift ) );
		$this->assertContains( 'error', $this->get_notices() );
	}

	/**
	 * The giver can send an unopened gift to another address with an account: the gift moves
	 * to it and is emailed there only, and the earlier link stops working. The account it
	 * left, which the gift didn't make, is kept.
	 */
	public function test_giver_sends_gift_to_another_address() {
		$other = self::factory()->user->create( [ 'user_email' => 'zz.other@yourgroovydomain.com' ] );
		$gift  = $this->create_waiting_gift();
		$this->email_key( $gift );
		$gift->update_meta_data( Gift_Subscriptions::META_RECIPIENT_EMAIL, 'sam.okafor@yourgroovydomain.com' );
		$changes = [];
		$record  = function ( $subscription, $new_id, $old_id ) use ( &$changes ) {
			$changes[] = [ $new_id, $old_id ];
		};
		add_action( 'woocommerce_subscriptions_gifting_recipient_changed', $record, 5, 3 );

		$this->assertTrue( Gift_Subscriptions::change_recipient( $gift, 'zz.other@yourgroovydomain.com', $this->giver_id ) );
		remove_action( 'woocommerce_subscriptions_gifting_recipient_changed', $record, 5 );

		$this->assertSame( [ [ $other, $this->recipient_id ] ], $changes );
		$this->assertSame( $other, \Newspack\WooCommerce_Subscriptions_Gifting::get_recipient_id( $gift ) );
		$this->assertSame( (string) $other, $gift->get_meta( '_recipient_user' ) );
		$this->assertSame( 'zz.other@yourgroovydomain.com', Gift_Subscriptions::get_gift_email( $gift ) );
		$this->assertSame( 'zz.other@yourgroovydomain.com', $gift->get_meta( '_recipient_user_email_address' ) );
		$this->assertSame( '', (string) $gift->get_meta( Gift_Subscriptions::META_CREATED_ACCOUNT ) );
		$this->assertSame( [ 'zz.other@yourgroovydomain.com' ], $this->get_last_email_recipients() );
		$this->assertFalse( Gift_Subscriptions::is_valid_key( $gift, self::KEY ), 'The link sent to the old address stops working.' );
		$this->assertNotFalse( get_userdata( $this->recipient_id ), 'An account the gift didn’t make is kept.' );
		$this->assertSame( [], Gift_Subscriptions::get_received_gifts( $this->recipient_id ) );
		$this->assertSame( 1, (int) $gift->get_meta( Gift_Subscriptions::META_RESENDS ) );
		$this->assertContains( 'Gift recipient changed from sam.okafor@yourgroovydomain.com to zz.other@yourgroovydomain.com by the giver.', $gift->data['order_notes'] );
		$this->assertSame( 'success', $this->get_notices()['We emailed the gift to zz.other@yourgroovydomain.com.'] ?? '' );
	}

	/**
	 * A gift to an address without an account makes one, and the unused account the gift
	 * made for the old address is deleted.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_new_address_gets_an_account_and_the_unused_one_goes() {
		if ( ! function_exists( 'wc_create_new_customer' ) ) {
			/**
			 * Stand-in for WooCommerce's customer creation, isolated to this process.
			 *
			 * @param string $email    Email.
			 * @param string $username Username.
			 * @param string $password Password.
			 * @return int|WP_Error
			 */
			function wc_create_new_customer( $email, $username = '', $password = '' ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce function, isolated to a separate test process.
				return wp_insert_user(
					[
						'user_login' => $username ? $username : $email,
						'user_email' => $email,
						'user_pass'  => $password ? $password : wp_generate_password(),
					]
				);
			}
		}
		$old  = $this->create_unused_gift_account( 'zz.typo@yourgroovydomain.com' );
		$gift = $this->create_waiting_gift(
			[
				'meta' => [
					Gift_Subscriptions::META_GIFT   => '1',
					Gift_Subscriptions::META_PAID   => time() - HOUR_IN_SECONDS,
					Gift_Subscriptions::META_CREATED_ACCOUNT => $old,
					'_recipient_user'               => (string) $old,
					'_recipient_user_email_address' => 'zz.typo@yourgroovydomain.com',
				],
			]
		);
		WCS_Gifting::$recipients[ $gift->get_id() ] = $old;

		$this->assertTrue( Gift_Subscriptions::change_recipient( $gift, 'zz.fixed@yourgroovydomain.com', $this->giver_id ) );

		$new = (int) email_exists( 'zz.fixed@yourgroovydomain.com' );
		$this->assertGreaterThan( 0, $new );
		$this->assertSame( $new, \Newspack\WooCommerce_Subscriptions_Gifting::get_recipient_id( $gift ) );
		$this->assertSame( $new, (int) $gift->get_meta( Gift_Subscriptions::META_CREATED_ACCOUNT ) );
		$this->assertFalse( get_userdata( $old ), 'The unused account the gift made is deleted.' );
		$this->assertSame( [ 'zz.fixed@yourgroovydomain.com' ], $this->get_last_email_recipients() );
	}

	/**
	 * Only an account the gift made, that nobody signed in to, verified, set a password for,
	 * announced, ordered with or holds another subscription with, is deleted.
	 */
	public function test_only_an_unused_account_the_gift_made_is_deleted() {
		$gift  = $this->create_waiting_gift();
		$cases = [
			'signed in'      => function ( $user_id ) {
				update_user_meta( $user_id, Gift_Subscriptions::USER_META_SIGNED_IN, time() );
			},
			'verified'       => function ( $user_id ) {
				update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, true );
			},
			'has a password' => function ( $user_id ) {
				delete_user_meta( $user_id, Reader_Activation::WITHOUT_PASSWORD );
			},
			'announced'      => function ( $user_id ) {
				delete_user_meta( $user_id, Gift_Subscriptions::USER_META_UNANNOUNCED );
			},
			'has an order'   => function ( $user_id ) {
				wc_create_order(
					[
						'status'      => 'completed',
						'customer_id' => $user_id,
						'total'       => 5,
					]
				);
			},
			'subscribes'     => function ( $user_id ) {
				$this->create_own_subscription( $user_id );
			},
		];
		$n = 0;
		foreach ( $cases as $case => $use ) {
			$user_id = $this->create_unused_gift_account( 'zz.case' . ( ++$n ) . '@yourgroovydomain.com' );
			$use( $user_id );
			$this->assertFalse( Gift_Subscriptions::maybe_remove_unused_recipient_account( $user_id, $user_id, $gift ), $case );
			$this->assertNotFalse( get_userdata( $user_id ), $case );
		}
		$unused = $this->create_unused_gift_account( 'zz.unused@yourgroovydomain.com' );
		$this->assertFalse( Gift_Subscriptions::maybe_remove_unused_recipient_account( $unused, 0, $gift ), 'Not an account the gift made.' );
		$this->assertTrue( Gift_Subscriptions::maybe_remove_unused_recipient_account( $unused, $unused, $gift ) );
		$this->assertFalse( get_userdata( $unused ) );
	}

	/**
	 * Deleting an unused account a gift made stays on this site: the ESP contact for its
	 * email and the network's accounts with that email are left alone, neither deleted nor
	 * blanked. Deleting any other
	 * reader still syncs both.
	 */
	public function test_unused_account_deletion_stays_local() {
		$network = [];
		\Newspack\Data_Events::register_listener(
			'delete_user',
			'zz_network_user_deleted_probe',
			function ( $id, $reassign, $user ) use ( &$network ) {
				$network[] = (bool) apply_filters( 'newspack_network_process_user_deleted', true, $user->user_email );
			}
		);
		$watching = [];
		$watch    = function () use ( &$watching ) {
			$watching[] = \Newspack_Network\User_Update_Watcher::$enabled;
		};
		add_action( 'deleted_user_meta', $watch );
		$synced = [];
		$record = function ( $timestamp, $data ) use ( &$synced ) {
			$synced[] = $data['email'];
		};
		add_action( 'newspack_data_event_dispatch_reader_delete_sync', $record, 10, 2 );

		$unused = $this->create_unused_gift_account( 'zz.unused@yourgroovydomain.com' );
		$this->assertTrue( Gift_Subscriptions::maybe_remove_unused_recipient_account( $unused, $unused, $this->create_waiting_gift() ) );
		$this->assertSame( [], $synced, 'No ESP deletion sync for the pruned account.' );
		$this->assertSame( [ false ], $network, 'No network deletion for the pruned account.' );
		remove_action( 'deleted_user_meta', $watch );
		$this->assertNotEmpty( $watching );
		$this->assertNotContains( true, $watching, 'Removing the account’s details is no network update.' );
		$this->assertTrue( \Newspack_Network\User_Update_Watcher::$enabled, 'Network updates are watched again afterwards.' );

		$reader = $this->create_unused_gift_account( 'zz.reader@yourgroovydomain.com' );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $reader );
		remove_action( 'newspack_data_event_dispatch_reader_delete_sync', $record, 10 );
		$this->assertSame( [ 'zz.reader@yourgroovydomain.com' ], $synced, 'A normal reader deletion still syncs.' );
		$this->assertSame( [ false, true ], $network, 'A normal reader deletion still reaches the network.' );
	}

	/**
	 * A new address must be valid and new, and can be set only a few times, minutes apart.
	 * Whether it has an account never changes what the giver is told.
	 */
	public function test_new_address_is_checked_without_saying_whether_it_has_an_account() {
		self::factory()->user->create( [ 'user_email' => 'zz.exists@yourgroovydomain.com' ] );
		$gift = $this->create_waiting_gift();
		$gift->update_meta_data( Gift_Subscriptions::META_RECIPIENT_EMAIL, 'sam.okafor@yourgroovydomain.com' );
		$different = 'Enter a different email address.';

		$this->assertSame( 'Enter a valid email address.', Gift_Subscriptions::get_new_recipient_error( $gift, 'not-an-address', $this->giver_id ) );
		$this->assertSame( $different, Gift_Subscriptions::get_new_recipient_error( $gift, 'SAM.okafor@yourgroovydomain.com', $this->giver_id ) );
		$this->assertSame( $different, Gift_Subscriptions::get_new_recipient_error( $gift, 'maya.chen@yourgroovydomain.com', $this->giver_id ), 'Not the giver’s own.' );
		$this->assertSame( '', Gift_Subscriptions::get_new_recipient_error( $gift, 'zz.exists@yourgroovydomain.com', $this->giver_id ) );
		$this->assertSame( '', Gift_Subscriptions::get_new_recipient_error( $gift, 'zz.nobody@yourgroovydomain.com', $this->giver_id ) );

		$gift->update_meta_data( Gift_Subscriptions::META_CHANGED, time() - MINUTE_IN_SECONDS );
		$this->assertSame( 'You changed this gift a few minutes ago. Try again later.', Gift_Subscriptions::get_new_recipient_error( $gift, 'zz.exists@yourgroovydomain.com', $this->giver_id ) );
		$this->assertFalse( Gift_Subscriptions::change_recipient( $gift, 'zz.exists@yourgroovydomain.com', $this->giver_id ) );
		$this->assertSame( $this->recipient_id, \Newspack\WooCommerce_Subscriptions_Gifting::get_recipient_id( $gift ) );

		$gift->update_meta_data( Gift_Subscriptions::META_RESENDS, Gift_Subscriptions::RESEND_LIMIT );
		$this->assertSame( 'You can’t change this gift’s email address again.', Gift_Subscriptions::get_new_recipient_error( $gift, 'zz.exists@yourgroovydomain.com', $this->giver_id ) );

		$this->assertFalse( Gift_Subscriptions::change_recipient( $this->create_waiting_gift(), 'zz.exists@yourgroovydomain.com', $this->recipient_id ), 'Only the giver can.' );
	}

	/**
	 * A gift the giver hands over gets a new link for its new address, and no email.
	 */
	public function test_handed_over_gift_gets_a_new_link_for_its_new_address() {
		self::factory()->user->create( [ 'user_email' => 'zz.other@yourgroovydomain.com' ] );
		$gift = $this->create_undelivered_gift( Gift_Subscriptions::DELIVERY_SELF );
		Gift_Subscriptions::send_paid_gift_emails( $gift->get_parent_id() );
		$old_key = (string) $gift->get_meta( Gift_Subscriptions::META_LINK_KEY );

		$this->assertTrue( Gift_Subscriptions::change_recipient( $gift, 'zz.other@yourgroovydomain.com', $this->giver_id ) );

		$new_key = (string) $gift->get_meta( Gift_Subscriptions::META_LINK_KEY );
		$this->assertNotSame( '', $new_key );
		$this->assertNotSame( $old_key, $new_key );
		$this->assertFalse( Gift_Subscriptions::is_valid_key( $gift, $old_key ) );
		$this->assertTrue( Gift_Subscriptions::is_valid_key( $gift, $new_key ) );
		$this->assertSame( [], $this->get_last_email_recipients() );
	}

	/**
	 * A scheduled gift sent to a new address still waits for its date.
	 */
	public function test_scheduled_gift_keeps_its_date_for_a_new_address() {
		self::factory()->user->create( [ 'user_email' => 'zz.other@yourgroovydomain.com' ] );
		$send_at = time() + 2 * DAY_IN_SECONDS;
		$gift    = $this->create_undelivered_gift( Gift_Subscriptions::DELIVERY_SCHEDULED, $send_at );
		Gift_Subscriptions::send_paid_gift_emails( $gift->get_parent_id() );

		$this->assertTrue( Gift_Subscriptions::change_recipient( $gift, 'zz.other@yourgroovydomain.com', $this->giver_id ) );

		$this->assertSame( [], $this->get_last_email_recipients() );
		$this->assertSame( $send_at, $this->next_action( Gift_Subscriptions::SEND_ACTION, [ $gift->get_id() ] ) );
	}

	/**
	 * Canceling a paid gift refunds it through a gateway that can, cancels it, stops its
	 * links and reminders, and shows it as canceled to its giver only.
	 */
	public function test_canceled_gift_is_refunded_through_the_gateway() {
		global $wc_mock_refunds, $wc_mock_gateways_by_order;
		$wc_mock_refunds = [];
		$gift            = $this->create_waiting_gift();
		Gift_Subscriptions::send_received_email( $gift );
		$wc_mock_gateways_by_order[ $gift->get_parent_id() ] = new Mock_Refundable_Gateway();

		$this->assertSame( '', Gift_Subscriptions::cancel_gift( $gift, $this->recipient_id ), 'Only the giver can.' );
		$this->assertSame( 'refunded', Gift_Subscriptions::cancel_gift( $gift, $this->giver_id ) );

		$this->assertCount( 1, $wc_mock_refunds );
		$this->assertSame( $gift->get_parent_id(), $wc_mock_refunds[0]['order_id'] );
		$this->assertEquals( 8, $wc_mock_refunds[0]['amount'] );
		$this->assertTrue( $wc_mock_refunds[0]['refund_payment'] );
		$this->assertFalse( $wc_mock_refunds[0]['restock_items'] );
		$this->assertTrue( $gift->has_status( 'cancelled' ) );
		$this->assertSame( 'canceled', Gift_Subscriptions::get_giver_state( $gift ) );
		$this->assertSame( 'Canceled', Gift_Subscriptions::get_state_label( 'canceled' ) );
		$this->assertSame( 'error', Gift_Subscriptions::get_state_modifier( 'canceled' ) );
		$this->assertSame( '', Gift_Subscriptions::get_state_modifier( 'canceled', false ), 'The recipient reads it as ended, so it stays neutral for them.' );
		$this->assertSame( '', Gift_Subscriptions::get_state_modifier( 'ended' ), 'A gift that ran its course stays neutral.' );
		$this->assertSame( '', (string) $gift->get_meta( Gift_Subscriptions::META_KEY ) );
		foreach ( Gift_Subscriptions::REMINDER_DAYS as $days ) {
			$this->assertFalse( $this->next_action( Gift_Subscriptions::REMINDER_ACTION, [ $gift->get_id(), $days ] ) );
		}
		$this->assertSame( [], Gift_Subscriptions::get_received_gifts( $this->recipient_id ) );
		$this->assertFalse( My_Account_Gift_Subscriptions::is_listed( $gift, $this->recipient_id ) );
		$this->assertSame( 'success', $this->get_notices()[ sprintf( 'Gift canceled. We’ve refunded your %s.', html_entity_decode( wp_strip_all_tags( wc_price( 8 ) ), ENT_QUOTES, 'UTF-8' ) ) ] ?? '' );
		$wc_mock_gateways_by_order = [];
	}

	/**
	 * A gift whose gateway can't refund, or whose refund fails, is canceled and its order
	 * flagged for a refund by hand until one is recorded.
	 */
	public function test_canceled_gift_without_a_gateway_refund_is_flagged() {
		global $wc_mock_refunds, $wc_mock_refund_result, $wc_mock_gateways_by_order;
		wc_create_order( [ 'status' => 'completed' ] );
		$wc_mock_refunds = [];
		$by_hand         = $this->create_waiting_gift();
		$this->assertSame( 0, Gift_Subscriptions::count_refund_needed_orders(), 'A site that never turned gifts on asks nothing.' );
		Gift_Subscriptions::update_setting( true );

		$this->assertSame( 'refund-needed', Gift_Subscriptions::cancel_gift( $by_hand, $this->giver_id ) );
		$order = $by_hand->get_parent();
		$this->assertSame( [], $wc_mock_refunds );
		$this->assertSame( 1, (int) $order->get_meta( Gift_Subscriptions::ORDER_META_REFUND ) );
		$this->assertStringContainsString( 'Refund', end( $order->data['order_notes'] ) );
		$this->assertSame( 'success', $this->get_notices()[ sprintf( 'Gift canceled. You’ll get your %s back.', html_entity_decode( wp_strip_all_tags( wc_price( 8 ) ), ENT_QUOTES, 'UTF-8' ) ) ] ?? '' );

		$declined = $this->create_waiting_gift();
		$wc_mock_gateways_by_order[ $declined->get_parent_id() ] = new Mock_Refundable_Gateway();
		$wc_mock_refund_result                                   = new WP_Error( 'declined', 'Declined.' );
		$this->assertSame( 'refund-needed', Gift_Subscriptions::cancel_gift( $declined, $this->giver_id ) );
		$wc_mock_refund_result     = null;
		$wc_mock_gateways_by_order = [];

		$this->assertSame( 2, Gift_Subscriptions::count_refund_needed_orders() );
		$order->data['total_refunded'] = 3;
		Gift_Subscriptions::clear_refund_needed( $order->get_id() );
		$this->assertSame( 1, (int) $order->get_meta( Gift_Subscriptions::ORDER_META_REFUND ), 'A partial refund leaves it flagged.' );
		$this->assertSame( 2, Gift_Subscriptions::count_refund_needed_orders() );
		$order->data['total_refunded'] = 8;
		Gift_Subscriptions::clear_refund_needed( $order->get_id() );
		$this->assertSame( '', (string) $order->get_meta( Gift_Subscriptions::ORDER_META_REFUND ), 'A full refund clears it.' );
		$this->assertSame( 1, Gift_Subscriptions::count_refund_needed_orders() );
		$this->assertSame( 1, (int) $declined->get_parent()->get_meta( Gift_Subscriptions::ORDER_META_REFUND ) );
	}

	/**
	 * A free gift cancels with nothing to refund; a started gift can't be canceled.
	 */
	public function test_free_gift_cancels_and_a_started_one_cannot() {
		global $wc_mock_refunds;
		$wc_mock_refunds = [];
		$free            = $this->create_waiting_gift();
		$free->get_parent()->data['total'] = 0;
		wp_set_current_user( $this->giver_id );
		$page = $this->capture(
			function () use ( $free ) {
				load_template( NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/gift-subscription.php', false, [ 'subscription' => $free ] );
			}
		);
		$this->assertStringContainsString( '>Cancel gift<', $page, 'A free gift has nothing to refund.' );
		$this->assertStringNotContainsString( 'Cancel and refund', $page );
		$this->assertStringNotContainsString( 'get your', $page );
		$this->assertSame( 'free', Gift_Subscriptions::cancel_gift( $free, $this->giver_id ) );
		$this->assertSame( [], $wc_mock_refunds );
		$this->assertSame( '', (string) $free->get_parent()->get_meta( Gift_Subscriptions::ORDER_META_REFUND ) );

		$this->verify_recipient();
		$started = $this->create_waiting_gift();
		Gift_Subscriptions::activate( $started );
		$this->assertSame( '', Gift_Subscriptions::cancel_gift( $started, $this->giver_id ) );
		$this->assertFalse( Gift_Subscriptions::change_recipient( $started, 'zz.other@yourgroovydomain.com', $this->giver_id ) );
		$this->assertFalse( Gift_Subscriptions::send_now( $started, $this->giver_id ) );
		$this->assertTrue( $started->has_status( 'active' ) );
	}

	/**
	 * The link of a canceled gift says it's no longer available.
	 */
	public function test_canceled_gift_link_says_it_is_no_longer_available() {
		$gift = $this->create_waiting_gift();
		$this->email_key( $gift );
		Gift_Subscriptions::cancel_gift( $gift, $this->giver_id );
		$GLOBALS['wc_mock_notices'] = [];

		$_COOKIE[ Gift_Subscriptions::LINK_COOKIE ] = $gift->get_id() . ':' . self::KEY; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		$this->visit_link_without_redirect( $gift );

		$this->assertSame( [ 'This gift is no longer available.' => 'notice' ], $this->get_notices() );
	}

	/**
	 * The giver's page of an unopened gift offers to change its address and to cancel it;
	 * a canceled gift's page says so, offers neither, and its recipient can't see it.
	 */
	public function test_giver_page_offers_changes_until_the_gift_is_canceled() {
		$gift   = $this->create_waiting_gift();
		$render = function () use ( $gift ) {
			return $this->capture(
				function () use ( $gift ) {
					load_template( NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/gift-subscription.php', false, [ 'subscription' => $gift ] );
				}
			);
		};
		wp_set_current_user( $this->giver_id );
		$page = $render();
		$this->assertStringContainsString( 'data-newspack-my-account-modal="change-gift-email-' . $gift->get_id() . '"', $page );
		$this->assertStringContainsString( 'data-newspack-my-account-modal="cancel-gift-' . $gift->get_id() . '"', $page );
		$this->assertStringContainsString( 'value="change-recipient"', $page );
		$this->assertStringContainsString( 'name="' . Gift_Subscriptions::FIELD_NEW_EMAIL . '"', $page );
		$this->assertStringContainsString( 'value="cancel"', $page );
		$this->assertStringContainsString( 'you’ll get your', $page );
		$this->assertStringContainsString( 'Cancel and refund', $page );

		Gift_Subscriptions::cancel_gift( $gift, $this->giver_id );
		$page = $render();
		$this->assertStringNotContainsString( 'value="cancel"', $page );
		$this->assertStringNotContainsString( 'change-gift-email-', $page );
		$this->assertStringContainsString( '>Canceled<', $page );

		wp_set_current_user( $this->recipient_id );
		$this->assertStringContainsString( 'We couldn’t find this subscription.', $render() );
	}

	/**
	 * The giver's forms run only with their nonce, and land back on the gift's page.
	 */
	public function test_giver_forms_need_their_nonce() {
		self::factory()->user->create( [ 'user_email' => 'zz.other@yourgroovydomain.com' ] );
		$gift = $this->create_waiting_gift();
		wp_set_current_user( $this->giver_id );
		$post = function ( string $nonce ) use ( $gift ) {
			$_POST = [
				Gift_Subscriptions::FORM_ACTION_FIELD => 'change-recipient',
				'subscription_id'                     => (string) $gift->get_id(),
				'_wpnonce'                            => $nonce,
				Gift_Subscriptions::FIELD_NEW_EMAIL   => 'zz.other@yourgroovydomain.com',
			];
			$this->visit_account_page();
		};

		$post( 'wrong' );
		$this->assertSame( $this->recipient_id, \Newspack\WooCommerce_Subscriptions_Gifting::get_recipient_id( $gift ) );

		$nonce    = wp_create_nonce( Gift_Subscriptions::FORM_ACTION_FIELD . '_change-recipient_' . $gift->get_id() );
		$allow    = function ( $hosts ) use ( $gift ) {
			return array_merge( $hosts, [ (string) wp_parse_url( $gift->get_view_order_url(), PHP_URL_HOST ) ] );
		};
		add_filter( 'allowed_redirect_hosts', $allow );
		$location = $this->get_redirect(
			function () use ( $post, $nonce ) {
				$post( $nonce );
			}
		);
		remove_filter( 'allowed_redirect_hosts', $allow );
		$this->assertSame( $gift->get_view_order_url(), $location );
		$this->assertSame( 'zz.other@yourgroovydomain.com', Gift_Subscriptions::get_gift_email( $gift ) );
	}

	/**
	 * The publisher is told on the dashboard how many canceled gifts need a refund, with a
	 * link to those orders, and the orders screen lists only them when asked.
	 */
	public function test_publisher_is_told_which_canceled_gifts_need_a_refund() {
		Gift_Subscriptions::update_setting( true );
		Gift_Subscriptions::cancel_gift( $this->create_waiting_gift(), $this->giver_id );
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_userdata( $admin )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $admin );
		set_current_screen( 'dashboard' );

		$notice = $this->capture( [ Gift_Subscriptions::class, 'render_refund_notice' ] );
		$this->assertStringContainsString( '1 canceled gift needs a refund.', $notice );
		$this->assertStringContainsString( esc_url( Gift_Subscriptions::get_refund_needed_orders_url() ), $notice );
		$this->assertStringContainsString( Gift_Subscriptions::REFUND_QUERY_ARG . '=1', Gift_Subscriptions::get_refund_needed_orders_url() );

		$this->assertSame( [ 'status' => 'any' ], Gift_Subscriptions::filter_refund_needed_orders( [ 'status' => 'any' ] ) );
		$_GET[ Gift_Subscriptions::REFUND_QUERY_ARG ] = '1';
		$args = Gift_Subscriptions::filter_refund_needed_orders( [ 'status' => 'any' ] );
		$this->assertSame( Gift_Subscriptions::ORDER_META_REFUND, $args['meta_query'][0]['key'] );
		set_current_screen( 'front' );
	}

	/**
	 * Give gifts from the giver to Sam, bought a while ago.
	 *
	 * @param int    $count  Gifts.
	 * @param float  $total  Each order's total.
	 * @param int    $age    Seconds since they were bought.
	 * @param string $status Each order's status.
	 * @return WC_Subscription[]
	 */
	private function create_recent_gifts( int $count, float $total = 8, int $age = 0, string $status = 'processing' ): array {
		$gifts = [];
		for ( $i = 0; $i < $count; $i++ ) {
			$order   = wc_create_order(
				[
					'status'       => $status,
					'customer_id'  => $this->giver_id,
					'total'        => $total,
					'date_created' => gmdate( 'Y-m-d H:i:s', time() - $age ),
				]
			);
			$gifts[] = $this->create_waiting_gift(
				[
					'parent_order' => $order,
					'parent_id'    => $order->get_id(),
					'date_created' => gmdate( 'Y-m-d H:i:s', time() - $age ),
					'meta'         => [
						Gift_Subscriptions::META_GIFT   => '1',
						Gift_Subscriptions::META_PAID   => time() - $age,
						Gift_Subscriptions::META_RECIPIENT_EMAIL => 'ada.lowe@yourgroovydomain.com',
						'_recipient_user_email_address' => 'ada.lowe@yourgroovydomain.com',
					],
				]
			);
			unset( WCS_Gifting::$recipients[ end( $gifts )->get_id() ] );
		}
		return $gifts;
	}

	/**
	 * A giver can give five gifts in 24 hours, two of them free. Older gifts and gifts whose
	 * order failed or was canceled don't count, and both limits can be changed.
	 */
	public function test_giver_daily_limits() {
		wp_set_current_user( $this->giver_id );
		$this->create_recent_gifts( 2, 8, 2 * DAY_IN_SECONDS );
		$this->create_recent_gifts( 1, 8, 0, 'failed' );
		$this->create_recent_gifts( 1, 8, 0, 'cancelled' );
		$this->create_recent_gifts( 3 );
		$this->assertSame( '', Gift_Subscriptions::get_giver_limit_error( '', false ) );

		$this->create_recent_gifts( 1, 0 );
		$this->assertSame( '', Gift_Subscriptions::get_giver_limit_error( '', true ) );

		$this->create_recent_gifts( 1, 0 );
		$this->assertSame( 'You’ve given as many gifts as you can for now. Try again in 24 hours.', Gift_Subscriptions::get_giver_limit_error( '', false ) );

		$more = function () {
			return 10;
		};
		add_filter( 'newspack_gift_subscriptions_giver_daily_limit', $more );
		$this->assertSame( '', Gift_Subscriptions::get_giver_limit_error( '', false ) );
		$this->assertNotSame( '', Gift_Subscriptions::get_giver_limit_error( '', true ), 'Two free gifts were given today.' );
		add_filter( 'newspack_gift_subscriptions_free_daily_limit', $more );
		$this->assertSame( '', Gift_Subscriptions::get_giver_limit_error( '', true ) );
		remove_filter( 'newspack_gift_subscriptions_giver_daily_limit', $more );
		remove_filter( 'newspack_gift_subscriptions_free_daily_limit', $more );
	}

	/**
	 * A signed-out giver is counted by the account with their billing address and by their
	 * IP address.
	 */
	public function test_signed_out_giver_limits() {
		$this->create_recent_gifts( 5 );
		$this->assertNotSame( '', Gift_Subscriptions::get_giver_limit_error( 'maya.chen@yourgroovydomain.com', false ) );
		$this->assertSame( '', Gift_Subscriptions::get_giver_limit_error( 'someone.new@yourgroovydomain.com', false ) );

		Gift_Subscriptions::update_setting( true );
		$_SERVER['REMOTE_ADDR']          = '203.0.113.9'; // phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__ -- Test stand-in for the client's address.
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7'; // phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders -- Test stand-in for a header the client sets.
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertSame( '', Gift_Subscriptions::get_giver_limit_error( 'someone.new@yourgroovydomain.com', false ) );
			Gift_Subscriptions::mark_gift( $this->create_checkout_subscription( true ) );
		}
		$this->assertNotSame( '', Gift_Subscriptions::get_giver_limit_error( 'someone.new@yourgroovydomain.com', false ), 'Five gifts came from this IP address.' );
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.8'; // phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders -- Test stand-in for a header the client sets.
		$this->assertNotSame( '', Gift_Subscriptions::get_giver_limit_error( 'someone.new@yourgroovydomain.com', false ), 'A forwarding header the client sets changes nothing.' );
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'] ); // phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders -- Test stand-in for a header the client sets.
		$proxied = fn() => '203.0.113.11';
		add_filter( 'newspack_gift_subscriptions_client_ip', $proxied );
		$this->assertSame( '', Gift_Subscriptions::get_giver_limit_error( 'someone.new@yourgroovydomain.com', false ), 'A site behind a proxy can name the address.' );
		remove_filter( 'newspack_gift_subscriptions_client_ip', $proxied );

		$_SERVER['REMOTE_ADDR'] = '203.0.113.10'; // phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__ -- Test stand-in for the client's address.
		$this->assertSame( '', Gift_Subscriptions::get_giver_limit_error( 'someone.new@yourgroovydomain.com', false ) );
		delete_transient( Gift_Subscriptions::IP_TRANSIENT_PREFIX . wp_hash( '203.0.113.9', 'auth', 'sha256' ) );
		unset( $_SERVER['REMOTE_ADDR'] ); // phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__ -- Test stand-in for the client's address.
	}

	/**
	 * An address can have three unopened gifts waiting, from any giver; a fourth, and a
	 * change of address to it, is refused without saying anything about the address.
	 */
	public function test_unopened_gifts_limit_per_address() {
		$this->create_waiting_gift();
		$this->create_waiting_gift( [ 'customer_id' => self::factory()->user->create() ] );
		$this->assertFalse( Gift_Subscriptions::has_reached_unopened_limit( 'sam.okafor@yourgroovydomain.com' ) );

		$opened = $this->create_waiting_gift();
		$opened->update_meta_data( Gift_Subscriptions::META_OPENED, time() );
		$this->assertFalse( Gift_Subscriptions::has_reached_unopened_limit( 'sam.okafor@yourgroovydomain.com' ), 'An opened gift doesn’t count.' );

		$this->create_waiting_gift();
		$this->assertTrue( Gift_Subscriptions::has_reached_unopened_limit( 'sam.okafor@yourgroovydomain.com' ) );

		$other = $this->create_recent_gifts( 1 )[0];
		$this->assertSame(
			'We can’t send a gift to this email address right now. Try another address, or try again later.',
			Gift_Subscriptions::get_new_recipient_error( $other, 'sam.okafor@yourgroovydomain.com', $this->giver_id )
		);
		$this->assertSame( '', Gift_Subscriptions::get_new_recipient_error( $other, 'lee.park@yourgroovydomain.com', $this->giver_id ) );
	}

	/**
	 * An unpaid gift, and its order, is canceled a week after the order was placed, and then
	 * reads as canceled to its giver. One paid in the meantime is left alone, and a check run
	 * early waits for the week to pass.
	 */
	public function test_unpaid_gift_is_canceled_after_a_week() {
		$unpaid = $this->create_recent_gifts( 1, 8, 8 * DAY_IN_SECONDS, 'pending' )[0];
		$unpaid->delete_meta_data( Gift_Subscriptions::META_PAID );
		$failed = $this->create_recent_gifts( 1, 8, 8 * DAY_IN_SECONDS, 'failed' )[0];
		$failed->delete_meta_data( Gift_Subscriptions::META_PAID );
		$paid  = $this->create_recent_gifts( 1, 8, 8 * DAY_IN_SECONDS )[0];
		$young = $this->create_recent_gifts( 1, 8, 2 * HOUR_IN_SECONDS, 'pending' )[0];
		$young->delete_meta_data( Gift_Subscriptions::META_PAID );

		foreach ( [ $unpaid, $failed ] as $gift ) {
			$this->assertSame( 'unpaid', Gift_Subscriptions::get_giver_state( $gift ) );
			$this->assertTrue( Gift_Subscriptions::cancel_unpaid_gift( $gift->get_id() ) );
			$this->assertTrue( $gift->get_parent()->has_status( 'cancelled' ) );
			$this->assertTrue( $gift->has_status( 'cancelled' ) );
			$this->assertSame( 'canceled', Gift_Subscriptions::get_giver_state( $gift ) );
			$this->assertGreaterThan( 0, Gift_Subscriptions::get_canceled_time( $gift ) );
			$this->assertFalse( Gift_Subscriptions::is_canceled_by_giver( $gift ) );
		}

		$this->assertFalse( Gift_Subscriptions::cancel_unpaid_gift( $paid->get_id() ) );
		$this->assertTrue( $paid->has_status( 'pending' ) );

		$this->assertFalse( Gift_Subscriptions::cancel_unpaid_gift( $young->get_id() ) );
		$this->assertTrue( $young->get_parent()->has_status( 'pending' ) );
		$this->assertEqualsWithDelta(
			$young->get_parent()->get_date_created()->getTimestamp() + 7 * DAY_IN_SECONDS,
			as_next_scheduled_action( Gift_Subscriptions::UNPAID_ACTION, [ $young->get_id() ], Gift_Subscriptions::ACTION_GROUP ),
			5
		);
		as_unschedule_all_actions( Gift_Subscriptions::UNPAID_ACTION, [ $young->get_id() ], Gift_Subscriptions::ACTION_GROUP );
	}

	/**
	 * A gift bought at checkout gets its unpaid check a week after its order, which paying
	 * for it removes.
	 */
	public function test_unpaid_check_is_scheduled_and_cleared() {
		Gift_Subscriptions::update_setting( true );
		$order        = wc_create_order(
			[
				'status'      => 'pending',
				'customer_id' => $this->giver_id,
				'total'       => 8,
			]
		);
		$subscription = $this->create_subscription(
			[
				'parent_order' => $order,
				'parent_id'    => $order->get_id(),
				'meta'         => [ '_recipient_user_email_address' => 'sam.okafor@yourgroovydomain.com' ],
				'items'        => [
					new WC_Order_Item_Product(
						[
							'product_id' => self::MONTHLY,
							'meta'       => [ Gift_Subscriptions::META_GIFT => '1' ],
						]
					),
				],
			]
		);
		Gift_Subscriptions::mark_gift( $subscription );
		$args = [ $subscription->get_id() ];
		$this->assertEqualsWithDelta( $order->get_date_created()->getTimestamp() + 7 * DAY_IN_SECONDS, as_next_scheduled_action( Gift_Subscriptions::UNPAID_ACTION, $args, Gift_Subscriptions::ACTION_GROUP ), 5 );

		$order->data['status'] = 'processing';
		Gift_Subscriptions::prepare_paid_gifts( $order->get_id() );
		$this->assertFalse( as_next_scheduled_action( Gift_Subscriptions::UNPAID_ACTION, $args, Gift_Subscriptions::ACTION_GROUP ) );
	}

	/**
	 * WooCommerce's own cancellation of unpaid orders leaves an order of gifts alone for a
	 * week, and other orders as they were.
	 */
	public function test_hold_stock_cancellation_spares_gift_orders_for_a_week() {
		$young = $this->create_recent_gifts( 1, 8, 2 * HOUR_IN_SECONDS, 'pending' )[0];
		$old   = $this->create_recent_gifts( 1, 8, 8 * DAY_IN_SECONDS, 'pending' )[0];
		$plain = wc_create_order(
			[
				'status'       => 'pending',
				'customer_id'  => $this->giver_id,
				'total'        => 8,
				'date_created' => gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ),
			]
		);

		$this->assertFalse( apply_filters( 'woocommerce_cancel_unpaid_order', true, $young->get_parent() ) );
		$this->assertTrue( apply_filters( 'woocommerce_cancel_unpaid_order', true, $old->get_parent() ) );
		$this->assertTrue( apply_filters( 'woocommerce_cancel_unpaid_order', true, $plain ) );
		$this->assertFalse( apply_filters( 'woocommerce_cancel_unpaid_order', false, $plain ) );
	}

	/**
	 * A free gift asks for no card, though WooCommerce Subscriptions would ask for one to
	 * charge renewals; a paid gift and a free cart that isn't a gift keep their answer.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_free_gift_needs_no_card() {
		Gift_Subscriptions::update_setting( true );
		$this->stub_cart( [ $this->gift_cart_item() ], 0 );
		$cart = $GLOBALS['newspack_test_wc']->cart;
		$this->assertFalse( apply_filters( 'woocommerce_cart_needs_payment', true, $cart ) );

		$cart->total = 8;
		$this->assertTrue( apply_filters( 'woocommerce_cart_needs_payment', true, $cart ) );

		$this->stub_cart( [ [ 'product_id' => self::MONTHLY ] ], 0 );
		$this->assertTrue( apply_filters( 'woocommerce_cart_needs_payment', true, $GLOBALS['newspack_test_wc']->cart ) );
	}
	/**
	 * Offer the gift's recipient a coupon. Usable unless a test changes it.
	 *
	 * @param array $data Coupon data to change.
	 */
	private function set_offer_coupon( array $data = [] ): void {
		$GLOBALS['newspack_test_coupons'] = [
			'save20' => array_merge(
				[
					'id'            => 9901,
					'discount_type' => 'percent',
					'amount'        => 20,
				],
				$data
			),
		];
		update_option( Gift_Subscriptions::OFFER_OPTION, 'save20' );
	}

	/**
	 * With an offer set, the notice names the discount and its Subscribe button carries the
	 * coupon to the checkout, before and after the gift ends.
	 */
	public function test_subscribe_offer_carries_the_offer_coupon() {
		$this->set_offer_coupon();
		$ending = $this->create_opened_gift( time() + 3 * DAY_IN_SECONDS );
		$ended  = $this->create_opened_gift( time() - DAY_IN_SECONDS, 'expired' );
		wp_set_current_user( $this->recipient_id );

		$markup = My_Account_Gift_Subscriptions::get_subscribe_offer_markup( $ending );
		$this->assertStringContainsString( 'Subscribe to keep reading and get 20% off your first payment.', $markup );
		$this->assertMatchesRegularExpression( '/href="[^"]*product_id=' . self::MONTHLY . '[^"]*coupon=save20/', $markup );
		$this->assertStringContainsString( 'Your gift ended on', My_Account_Gift_Subscriptions::get_subscribe_offer_markup( $ended ) );
		$this->assertStringContainsString( 'and get 20% off your first payment.', My_Account_Gift_Subscriptions::get_subscribe_offer_markup( $ended ) );

		delete_option( Gift_Subscriptions::OFFER_OPTION );
		$markup = My_Account_Gift_Subscriptions::get_subscribe_offer_markup( $ending );
		$this->assertStringContainsString( 'Subscribe to keep reading.', $markup );
		$this->assertStringNotContainsString( 'coupon=', $markup );
	}

	/**
	 * A coupon that couldn't be used on the plan, or by the recipient, isn't offered.
	 *
	 * @dataProvider unusable_offer_coupons
	 *
	 * @param array $data Coupon data.
	 */
	public function test_unusable_offer_coupon_is_not_offered( array $data ) {
		$this->set_offer_coupon();
		$plan = new WC_Product(
			[
				'id'    => self::MONTHLY,
				'type'  => 'subscription',
				'price' => 8,
			]
		);
		$this->assertInstanceOf( WC_Coupon::class, Gift_Subscriptions::get_offer_coupon( $plan, $this->recipient_id ) );

		if ( isset( $data['used_by'] ) ) {
			$data['used_by'] = [ (string) $this->recipient_id ];
		}
		$this->set_offer_coupon( $data );
		$this->assertNull( Gift_Subscriptions::get_offer_coupon( $plan, $this->recipient_id ) );
	}

	/**
	 * Coupons that can't be offered.
	 *
	 * @return array
	 */
	public function unusable_offer_coupons(): array {
		return [
			'expired'                => [ [ 'date_expires' => time() - HOUR_IN_SECONDS ] ],
			'used up'                => [
				[
					'usage_limit' => 10,
					'usage_count' => 10,
				],
			],
			'unpublished'            => [ [ 'status' => 'draft' ] ],
			'for other plans'        => [ [ 'product_ids' => [ self::YEARLY ] ] ],
			'not for this plan'      => [ [ 'excluded_product_ids' => [ self::MONTHLY ] ] ],
			'only for a sign-up fee' => [ [ 'discount_type' => 'sign_up_fee' ] ],
			'for other addresses'    => [ [ 'email_restrictions' => [ '*@example.com' ] ] ],
			'above its spend limit'  => [ [ 'maximum_amount' => '5' ] ],
			'below its spend limit'  => [ [ 'minimum_amount' => '20' ] ],
			'used by the reader'     => [
				[
					'usage_limit_per_user' => 1,
					'used_by'              => [ 'RECIPIENT' ],
				],
			],
		];
	}

	/**
	 * An offer set to a coupon that was deleted is no offer, whether the coupon is gone or
	 * WooCommerce can no longer load it, and the notice still offers to subscribe.
	 *
	 * @dataProvider deleted_offer_coupons
	 *
	 * @param array $coupons Coupons left behind.
	 */
	public function test_deleted_offer_coupon_is_no_offer( array $coupons ) {
		$this->set_offer_coupon();
		$GLOBALS['newspack_test_coupons'] = $coupons;
		$ending                           = $this->create_opened_gift( time() + 3 * DAY_IN_SECONDS );
		wp_set_current_user( $this->recipient_id );

		$this->assertNull( Gift_Subscriptions::get_offer_coupon( wc_get_product( self::MONTHLY ), $this->recipient_id ) );
		$markup = My_Account_Gift_Subscriptions::get_subscribe_offer_markup( $ending );
		$this->assertStringContainsString( 'Subscribe to keep reading.', $markup );
		$this->assertStringNotContainsString( 'coupon=', $markup );
	}

	/**
	 * What a deleted offer coupon leaves behind.
	 *
	 * @return array
	 */
	public function deleted_offer_coupons(): array {
		return [
			'gone'                => [ [] ],
			'cached but unloaded' => [
				[
					'save20' => [
						'id'    => 9901,
						'stale' => true,
					],
				],
			],
		];
	}

	/**
	 * A coupon limited to the plan, or to the recipient's address, is offered.
	 */
	public function test_restricted_offer_coupon_is_offered_where_it_applies() {
		$this->set_offer_coupon(
			[
				'product_ids'        => [ self::MONTHLY ],
				'email_restrictions' => [ '*@yourgroovydomain.com' ],
			]
		);
		$this->assertInstanceOf( WC_Coupon::class, Gift_Subscriptions::get_offer_coupon( wc_get_product( self::MONTHLY ), $this->recipient_id ) );
		$url = Gift_Subscriptions::get_subscribe_url( wc_get_product( self::MONTHLY ), Gift_Subscriptions::get_offer_coupon( wc_get_product( self::MONTHLY ) ) );
		$this->assertSame( 'save20', wp_parse_args( (string) wp_parse_url( $url, PHP_URL_QUERY ) )['coupon'] ?? '' );
	}

	/**
	 * The offer names its discount, a percentage or an amount in the store's currency, and
	 * the payments it takes it off: only the first for a WooCommerce coupon, each payment up
	 * to its limit for a recurring one.
	 */
	public function test_offer_label_names_the_discount_and_its_payments() {
		$label = function ( array $data ): string {
			$this->set_offer_coupon( $data );
			return Gift_Subscriptions::get_offer_label( new WC_Coupon( 'save20' ) );
		};
		$this->assertSame( '12.50% off your first payment', $label( [ 'amount' => 12.5 ] ) );
		$this->assertSame(
			'$5.00 off your first payment',
			$label(
				[
					'discount_type' => 'fixed_cart',
					'amount'        => 5,
				]
			)
		);
		$this->assertSame(
			'$5.00 off',
			$label(
				[
					'discount_type' => 'recurring_fee',
					'amount'        => 5,
				]
			)
		);
		$this->assertSame( '20% off', $label( [ 'discount_type' => 'recurring_percent' ] ) );
		$this->assertSame(
			'20% off your first payment',
			$label(
				[
					'discount_type' => 'recurring_percent',
					'meta'          => [ Gift_Subscriptions::OFFER_PAYMENTS_META => '1' ],
				]
			)
		);
		$this->assertSame(
			'20% off your first 3 payments',
			$label(
				[
					'discount_type' => 'recurring_percent',
					'meta'          => [ Gift_Subscriptions::OFFER_PAYMENTS_META => '3' ],
				]
			)
		);
		$this->assertSame( '', $label( [ 'amount' => 0 ] ) );
	}

	/**
	 * The ending email carries the offer in its own paragraph, and drops the paragraph when
	 * there's no offer.
	 */
	public function test_ending_email_carries_the_offer() {
		foreach ( $this->email_posts as $post_id ) {
			update_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, '<p>*GIFT_DESCRIPTION*</p><p class="' . Gift_Subscriptions::OFFER_PARAGRAPH_CLASS . '">*GIFT_OFFER*</p>' );
		}
		Emails::reset_email_configs_cache();
		$this->set_offer_coupon();

		$this->assertTrue( Gift_Subscriptions::send_ending_email( $this->create_opened_gift( time() + WEEK_IN_SECONDS )->get_id() ) );
		$this->assertStringContainsString( 'Subscribe before it ends and you’ll get 20% off your first payment.', $this->get_last_email_body() );

		reset_phpmailer_instance();
		delete_option( Gift_Subscriptions::OFFER_OPTION );
		$this->assertTrue( Gift_Subscriptions::send_ending_email( $this->create_opened_gift( time() + WEEK_IN_SECONDS )->get_id() ) );
		$this->assertStringNotContainsString( Gift_Subscriptions::OFFER_PARAGRAPH_CLASS, $this->get_last_email_body() );

		$template = require NEWSPACK_ABSPATH . 'includes/templates/reader-activation-emails/gift-subscription-ending.php';
		foreach ( [ 'post_content', 'email_html' ] as $part ) {
			$this->assertMatchesRegularExpression( '#<p class="' . Gift_Subscriptions::OFFER_PARAGRAPH_CLASS . '" style="[^"]*">\*GIFT_OFFER\*</p>#', $template[ $part ] );
		}
	}

	/**
	 * The offer setting keeps a coupon code.
	 */
	public function test_offer_setting_is_saved_as_a_coupon_code() {
		$this->assertArrayHasKey( Gift_Subscriptions::OFFER_SETTING, Gift_Subscriptions::add_setting_config( [] ) );
		update_option( Gift_Subscriptions::OFFER_OPTION, ' <b>Save20</b> ' );
		$this->assertSame( 'Save20', get_option( Gift_Subscriptions::OFFER_OPTION ) );
	}

	/**
	 * A recipient's contact carries the end date of the latest gift they started, and none
	 * for a gift they haven't started.
	 */
	public function test_gift_end_date_is_synced_for_started_gifts() {
		$this->create_waiting_gift();
		$this->assertSame( '', ( new Subscription_Metadata( $this->recipient_id ) )->get_metadata()['Gift_End_Date'] );

		$end = strtotime( '+20 days 10:00:00' );
		$this->create_opened_gift( $end - 10 * DAY_IN_SECONDS, 'expired' );
		$this->create_opened_gift( $end );
		Gift_Subscriptions::flush_cache();
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $end ), ( new Subscription_Metadata( $this->recipient_id ) )->get_metadata()['Gift_End_Date'] );
		$this->assertArrayHasKey( 'Gift_End_Date', Subscription_Metadata::get_fields() );
	}

	/**
	 * A giver's subscriber status comes from their own subscriptions, not from gifts they
	 * gave. A gift canceled before it was paid for counts for no one.
	 */
	public function test_given_and_unpaid_gifts_stay_out_of_the_subscriber_status() {
		$this->create_opened_gift( time() + MONTH_IN_SECONDS );
		$giver = ( new Subscription_Metadata( $this->giver_id ) )->get_metadata();
		$this->assertSame( '', $giver['Subscriber_Status'] );
		$this->assertSame( 0, $giver['Active_Subscription_Count'] );
		$this->assertSame( 'active', ( new Subscription_Metadata( $this->recipient_id ) )->get_metadata()['Subscriber_Status'] );

		$this->create_own_subscription( $this->giver_id );
		$this->assertSame( 'active', ( new Subscription_Metadata( $this->giver_id ) )->get_metadata()['Subscriber_Status'] );

		$other = self::factory()->user->create( [ 'user_email' => 'ada.lowe@yourgroovydomain.com' ] );
		$gift  = $this->create_waiting_gift(
			[
				'status' => 'cancelled',
				'meta'   => [
					Gift_Subscriptions::META_GIFT => '1',
					Gift_Subscriptions::META_UNPAID_CANCELLED => time(),
					'_recipient_user'             => (string) $other,
				],
			]
		);
		WCS_Gifting::$recipients[ $gift->get_id() ] = $other;
		$this->assertTrue( Gift_Subscriptions::is_canceled_unpaid( $gift ) );
		$this->assertSame( '', ( new Subscription_Metadata( $other ) )->get_metadata()['Subscriber_Status'] );
	}

	/**
	 * When a gift starts or ends, its recipient's contact syncs along with the giver's. A
	 * gift canceled before it was paid for never reached its recipient, so they don't sync.
	 */
	public function test_recipient_syncs_when_a_gift_starts_or_ends() {
		$synced = [];
		$keep   = function ( $contact ) use ( &$synced ) {
			$synced[] = $contact['email'];
			return $contact;
		};
		add_filter( 'newspack_reader_activation_is_syncing_allowed', '__return_true' );
		add_filter( 'newspack_esp_sync_contact', $keep );
		$update = function ( WC_Subscription $gift, string $from, string $to ) {
			Contact_Sync_Connector::subscription_updated(
				time(),
				[
					'subscription_id' => $gift->get_id(),
					'status_before'   => $from,
					'status_after'    => $to,
				],
				null
			);
		};

		$gift = $this->create_opened_gift( time() + MONTH_IN_SECONDS );
		$update( $gift, 'pending', 'active' );
		$update( $gift, 'active', 'expired' );
		$this->assertSame( 2, count( array_keys( $synced, 'sam.okafor@yourgroovydomain.com', true ) ), 'The recipient syncs at the start and the end.' );

		$synced = [];
		$unpaid = $this->create_waiting_gift(
			[
				'status' => 'cancelled',
				'meta'   => [
					Gift_Subscriptions::META_GIFT => '1',
					Gift_Subscriptions::META_UNPAID_CANCELLED => time(),
					'_recipient_user'             => (string) $this->recipient_id,
				],
			]
		);
		$update( $unpaid, 'pending', 'cancelled' );
		$this->assertNotContains( 'sam.okafor@yourgroovydomain.com', $synced );

		remove_filter( 'newspack_reader_activation_is_syncing_allowed', '__return_true' );
		remove_filter( 'newspack_esp_sync_contact', $keep );
	}

	/**
	 * A gift the recipient hasn't started adds nothing to their contact, whether it's
	 * waiting for its send date or already in their inbox: a status such as pending could
	 * put them in a campaign that spoils the surprise. Once started, it counts.
	 */
	public function test_unstarted_gift_stays_out_of_the_recipient_contact() {
		$this->create_waiting_gift(
			[
				'meta' => [
					Gift_Subscriptions::META_GIFT     => '1',
					Gift_Subscriptions::META_PAID     => time() - HOUR_IN_SECONDS,
					Gift_Subscriptions::META_DELIVERY => Gift_Subscriptions::DELIVERY_SCHEDULED,
					Gift_Subscriptions::META_SEND_AT  => time() + WEEK_IN_SECONDS,
					'_recipient_user'                 => (string) $this->recipient_id,
				],
			]
		);
		$this->create_waiting_gift();
		$metadata = ( new Subscription_Metadata( $this->recipient_id ) )->get_metadata();
		$this->assertSame( '', $metadata['Subscriber_Status'] );
		$this->assertSame( 0, $metadata['Active_Subscription_Count'] );
		$this->assertSame( '', $metadata['Subscription_Product_Name'] );
		$this->assertSame( '', $metadata['Subscription_Start_Date'] );

		$this->create_opened_gift( time() + MONTH_IN_SECONDS );
		$this->assertSame( 'active', ( new Subscription_Metadata( $this->recipient_id ) )->get_metadata()['Subscriber_Status'] );
	}

	/**
	 * Nothing that happens to a gift before its recipient starts it syncs their contact,
	 * so the ESP doesn't hear about them, or create a contact for them, ahead of the gift.
	 */
	public function test_unstarted_gift_doesnt_sync_its_recipient() {
		$synced = [];
		$keep   = function ( $contact ) use ( &$synced ) {
			$synced[] = $contact['email'];
			return $contact;
		};
		add_filter( 'newspack_reader_activation_is_syncing_allowed', '__return_true' );
		add_filter( 'newspack_esp_sync_contact', $keep );

		$waiting = $this->create_waiting_gift();
		Contact_Sync_Connector::subscription_updated(
			time(),
			[
				'subscription_id' => $waiting->get_id(),
				'status_before'   => 'pending',
				'status_after'    => 'cancelled',
			],
			null
		);
		$this->assertNotContains( 'sam.okafor@yourgroovydomain.com', $synced );

		$scheduled = function (): array {
			$actions = as_get_scheduled_actions(
				[
					'hook'     => 'newspack_scheduled_esp_sync',
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 100,
				]
			);
			return array_map( fn( $action ) => (int) $action->get_args()[0], array_values( $actions ) );
		};
		Contact_Sync_Connector::subscription_readers_changed( [ $this->recipient_id ], $waiting );
		$this->assertNotContains( $this->recipient_id, $scheduled() );

		Contact_Sync_Connector::subscription_readers_changed( [ $this->recipient_id ], $this->create_opened_gift( time() + MONTH_IN_SECONDS ) );
		$this->assertContains( $this->recipient_id, $scheduled() );

		remove_filter( 'newspack_reader_activation_is_syncing_allowed', '__return_true' );
		remove_filter( 'newspack_esp_sync_contact', $keep );
	}

	/**
	 * A reader with nothing sees a way to subscribe above the way to give. Its picker offers
	 * the site's plans, leaving out plans sold only as a gift and plans hidden from the shop,
	 * and buys them for the reader, not as a gift.
	 */
	public function test_reader_with_nothing_is_offered_plans_to_subscribe() {
		Gift_Subscriptions::update_setting( true );
		$this->create_plan_with_gift_terms( 9720, [ Gift_Subscriptions::PRODUCT_GIFT_ONLY => 'yes' ] );
		wc_create_mock_product(
			[
				'id'                 => 9730,
				'name'               => 'Hidden plan',
				'type'               => 'subscription',
				'price'              => '9',
				'catalog_visibility' => 'hidden',
				'meta'               => [
					'_subscription_price'           => '9',
					'_subscription_period'          => 'month',
					'_subscription_period_interval' => 1,
				],
			]
		);
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		$page = $this->render_subscriptions_page();

		$this->assertStringContainsString( '<h2>Subscribe</h2>', $page );
		$this->assertStringContainsString( 'You don’t have a subscription yet.', $page );
		$this->assertStringContainsString( 'data-newspack-my-account-modal="' . My_Account_Subscriptions::SUBSCRIBE_PICKER_ID . '"', $page );
		$this->assertLessThan( strpos( $page, '<h2>Give a subscription</h2>' ), strpos( $page, '<h2>Subscribe</h2>' ) );
		$this->assertStringNotContainsString( 'Browse products', $page );

		$ids = [];
		foreach ( My_Account_Subscriptions::get_subscribe_tiers() as $products ) {
			foreach ( $products as $product ) {
				$ids[] = $product->get_id();
			}
		}
		$this->assertContains( self::MONTHLY, $ids );
		$this->assertNotContains( 9720, $ids );
		$this->assertNotContains( 9730, $ids );

		$picker = $this->capture( [ My_Account_Subscriptions::class, 'render_subscribe_picker' ] );
		$this->assertStringContainsString( 'id="newspack-my-account__' . My_Account_Subscriptions::SUBSCRIBE_PICKER_ID . '"', $picker );
		$this->assertStringNotContainsString( 'name="' . Gift_Subscriptions::CART_ITEM_KEY . '"', $picker );
	}

	/**
	 * A reader who has access some other way, through a membership or a rule of a content
	 * gate, isn't told they have nothing, and plans are offered more quietly.
	 *
	 * @testWith ["membership"]
	 *           ["gate"]
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @param string $access Where their access comes from.
	 */
	public function test_reader_with_other_access_is_not_told_they_have_nothing( string $access ) {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $user_id );
		if ( 'membership' === $access ) {
			require_once NEWSPACK_ABSPATH . 'tests/mocks/wc-memberships-mocks.php';
			$grant = function () use ( $user_id ) {
				$GLOBALS['wc_memberships_active_memberships'][ $user_id ] = [ 5 ];
			};
		} else {
			if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
				define( 'NEWSPACK_CONTENT_GATES', true );
			}
			$gate_id = self::factory()->post->create( [ 'post_type' => \Newspack\Content_Gate::GATE_CPT ] );
			update_post_meta(
				$gate_id,
				'custom_access',
				[
					'active'       => true,
					'access_rules' => [
						[
							[
								'slug'  => 'subscription',
								'value' => [ self::MONTHLY ],
							],
						],
					],
				]
			);
			$grant = fn() => add_filter( 'newspack_access_rules_has_active_subscription', '__return_true' );
		}
		$this->assertStringContainsString( 'You don’t have a subscription yet.', $this->render_subscriptions_page() );

		$grant();
		$page = $this->render_subscriptions_page();

		$this->assertStringNotContainsString( 'You don’t have a subscription yet.', $page );
		$this->assertStringContainsString( 'You have access without a subscription.', $page );
		$this->assertMatchesRegularExpression( '/newspack-ui__button--outline[^>]*data-newspack-my-account-modal="' . My_Account_Subscriptions::SUBSCRIBE_PICKER_ID . '"/', $page );
	}

	/**
	 * A reader with a subscription of their own isn't offered plans to subscribe to.
	 */
	public function test_subscriber_is_not_offered_plans_to_subscribe() {
		$this->create_own_subscription( $this->recipient_id );
		wp_set_current_user( $this->recipient_id );
		$this->assertStringNotContainsString( '<h2>Subscribe</h2>', $this->render_subscriptions_page() );
	}

	/**
	 * A gift paid for late is paid on its own order, which knows who it's for. Any other
	 * subscription still goes through a new cart.
	 */
	public function test_late_payment_is_taken_on_the_gift_order() {
		$gift = $this->create_recent_gifts( 1, 8, 0, 'pending' )[0];
		$own  = wc_create_order( [ 'status' => 'pending' ] );
		$this->create_subscription(
			[
				'parent_order' => $own,
				'parent_id'    => $own->get_id(),
			]
		);

		$this->assertFalse( apply_filters( 'wcs_setup_cart_for_subscription_initial_payment', true, $gift->get_parent() ) );
		$this->assertTrue( apply_filters( 'wcs_setup_cart_for_subscription_initial_payment', true, $own ) );
	}

	/**
	 * Paying for a gift late returns its giver to the gift, without a message about a
	 * subscription of their own.
	 */
	public function test_late_payment_returns_to_the_gift() {
		$gift = $this->create_waiting_gift();
		wp_set_current_user( $this->giver_id );
		$allow = fn( $caps ) => $caps + [ 'view_order' => true ];
		add_filter( 'user_has_cap', $allow );
		$destination = \Newspack\My_Account_Payment_Return::get_destination( $gift->get_parent() );
		remove_filter( 'user_has_cap', $allow );

		$this->assertSame( $gift->get_view_order_url(), $destination['url'] );
		$this->assertSame( '', $destination['message'] );
	}

	/**
	 * A declined card leaves the gift, so its giver can still pay for it.
	 */
	public function test_declined_payment_keeps_the_gift() {
		$gift = $this->create_recent_gifts( 1, 8, 0, 'failed' )[0];

		\Newspack\On_Hold_Duration::trash_subscription_on_failed_payment( $gift, 'pending' );

		$this->assertTrue( $gift->has_status( 'pending' ) );
	}

	/**
	 * A plan with a fixed length is given without it, and gets it back when it stops being a
	 * gift, whatever the gift's own length.
	 *
	 * @testWith [1, 0]
	 *           [12, 0]
	 *           [12, 12]
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @param int $plan_length Billing periods the plan runs for.
	 * @param int $gift_length Months the gift lasts, or 0 for the plan's billing period.
	 */
	public function test_fixed_length_plan_is_given_without_its_length( int $plan_length, int $gift_length ) {
		Gift_Subscriptions::update_setting( true );
		$meta = [ '_subscription_length' => $plan_length ];
		if ( $gift_length ) {
			$meta += [
				Gift_Subscriptions::PRODUCT_PRICE         => '40',
				Gift_Subscriptions::PRODUCT_LENGTH        => $gift_length,
				Gift_Subscriptions::PRODUCT_LENGTH_PERIOD => 'month',
			];
		}
		wc_create_mock_product(
			[
				'id'    => 9730,
				'type'  => 'subscription',
				'price' => 8,
				'meta'  => $meta,
			]
		);
		$in_cart = clone wc_get_product( 9730 );

		$item = Gift_Subscriptions::apply_gift_terms(
			[
				'data'                            => $in_cart,
				Gift_Subscriptions::CART_ITEM_KEY => 1,
			]
		);

		$this->assertSame( 0, (int) $item['data']->get_meta( '_subscription_length' ) );
		$this->assertSame( $gift_length ? $gift_length : 1, (int) $item['data']->get_meta( '_subscription_period_interval' ) );

		$item['product_id']                             = 9730;
		$item[ Gift_Subscriptions::CART_ITEM_CHECKBOX ] = 1;
		$this->stub_cart( [ 'item' => $item ] );
		$this->assertTrue( Gift_Subscriptions::set_cart_gift( false ) );
		$this->assertSame( $plan_length, (int) WC()->cart->cart_contents['item']['data']->get_meta( '_subscription_length' ), 'Bought for themselves, the plan has its length again.' );
	}

	/**
	 * A wallet that pays for a gift that ships is charged for the address the giver typed, and
	 * the giver's own address stays on their account, whether or not they had one.
	 *
	 * @testWith ["9 Giver Street"]
	 *           [""]
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @param string $own_address Address the giver keeps.
	 */
	public function test_wallet_gift_is_priced_on_the_typed_address_and_keeps_the_givers( string $own_address ) {
		Gift_Subscriptions::update_setting( true );
		update_user_meta( $this->giver_id, 'shipping_address_1', $own_address );
		$this->stub_checkout( [ 'gift-key' => $this->gift_cart_item() + [ 'key' => 'gift-key' ] ], false );
		$GLOBALS['newspack_test_wc']->cart->needs_shipping_address = true;
		$this->post_recipient();
		Gift_Subscriptions::save_checkout_recipient( [ 'shipping_address_1' => '12 Harbour Road' ], new WP_Error() );
		$_POST = [];
		$GLOBALS['newspack_test_wc']->store_api = true;

		$visit = new WC_Customer( $this->giver_id );
		$GLOBALS['newspack_test_wc']->customer = $visit;
		$visit->set_shipping_address_1( '1 Wallet Way' );
		Gift_Subscriptions::price_on_saved_shipping( $visit );
		$this->assertSame( '12 Harbour Road', $visit->get_shipping_address_1() );

		$this->serve_route( 'POST', '/wc/store/v1/checkout' );
		Gift_Subscriptions::apply_saved_shipping( wc_create_order( [ 'status' => 'pending' ] ) );
		$account = new WC_Customer( $this->giver_id );
		$account->set_shipping_address_1( '12 Harbour Road' );
		do_action( 'woocommerce_before_customer_object_save', $account );
		$this->assertSame( $own_address, $account->get_shipping_address_1() );
		do_action( 'woocommerce_before_customer_object_save', $visit );
		$this->assertSame( '12 Harbour Road', $visit->get_shipping_address_1(), 'The cart keeps its price.' );
	}

	/**
	 * A wallet that pays a gift's order late doesn't change where the gift ships.
	 */
	public function test_wallet_keeps_the_delivery_address_of_an_order_paid_late() {
		$gift = $this->create_recent_gifts( 1, 8, 0, 'pending' )[0];
		$gift->get_parent()->set_shipping_address_1( '12 Harbour Road' );
		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout/' . $gift->get_parent_id() );
		$request->set_param( 'shipping_address', [ 'address_1' => '1 Wallet Way' ] );

		apply_filters( 'rest_request_before_callbacks', null, [], $request );

		$this->assertSame( '12 Harbour Road', $request->get_param( 'shipping_address' )['address_1'] );
	}

	/**
	 * A gift email sent at once that fails is tried again, and the giver is told until it
	 * goes out. After the last try, a note tells the publisher.
	 */
	public function test_failed_gift_email_is_retried_and_owned_up_to() {
		$gift = $this->create_undelivered_gift( Gift_Subscriptions::DELIVERY_EMAIL );
		add_filter( 'pre_wp_mail', '__return_false' );

		Gift_Subscriptions::send_paid_gift_emails( $gift->get_parent_id() );
		$this->assertTrue( Gift_Subscriptions::is_email_failing( $gift ) );
		$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, $this->next_action( Gift_Subscriptions::SEND_ACTION, [ $gift->get_id(), 1 ] ), 5 );

		Gift_Subscriptions::send_scheduled_gift( $gift->get_id(), Gift_Subscriptions::SEND_RETRY_LIMIT );
		$this->assertContains( 'The gift email couldn’t be sent to sam.okafor@yourgroovydomain.com. Its giver can send it again or change the address.', $gift->data['order_notes'] );
		remove_filter( 'pre_wp_mail', '__return_false' );

		$this->assertTrue( Gift_Subscriptions::send_scheduled_gift( $gift->get_id(), 1 ) );
		$this->assertSame( [ 'sam.okafor@yourgroovydomain.com' ], $this->get_last_email_recipients() );
		$this->assertFalse( Gift_Subscriptions::is_email_failing( $gift ) );
		$this->assertFalse( Gift_Subscriptions::send_scheduled_gift( $gift->get_id(), 2 ), 'It goes out once.' );
	}

	/**
	 * A payment that arrives after the gift was canceled for not being paid is flagged for a
	 * refund, once, since nothing is sent for it.
	 */
	public function test_payment_after_the_gift_was_canceled_is_flagged_for_a_refund() {
		$gift = $this->create_recent_gifts( 1, 8, 8 * DAY_IN_SECONDS, 'pending' )[0];
		$gift->delete_meta_data( Gift_Subscriptions::META_PAID );
		Gift_Subscriptions::cancel_unpaid_gift( $gift->get_id() );
		$order                 = $gift->get_parent();
		$order->data['status'] = 'processing';

		Gift_Subscriptions::prepare_paid_gifts( $order->get_id() );
		Gift_Subscriptions::prepare_paid_gifts( $order->get_id() );

		$this->assertSame( 1, (int) $order->get_meta( Gift_Subscriptions::ORDER_META_REFUND ) );
		$this->assertCount( 1, preg_grep( '/arrived after the gift was canceled/', $order->data['order_notes'] ) );
		$this->assertSame( '', (string) $gift->get_meta( '_recipient_user_email_address' ), 'The gifting extension emails whoever this names.' );
		$this->assertSame( '', (string) $gift->get_meta( Gift_Subscriptions::META_PAID ) );
	}

	/**
	 * A link stops working once the recipient's account has another address than the one it
	 * was sent to. A link the giver hands over was sent to none, and keeps working.
	 */
	public function test_link_stops_working_once_the_account_changes_address() {
		$emailed = $this->create_waiting_gift();
		$this->email_key( $emailed, true );
		$handed_over = $this->create_undelivered_gift( Gift_Subscriptions::DELIVERY_SELF );
		Gift_Subscriptions::send_paid_gift_emails( $handed_over->get_parent_id() );
		$this->assertTrue( Gift_Subscriptions::is_valid_key( $emailed, self::KEY ) );

		wp_update_user(
			[
				'ID'         => $this->recipient_id,
				'user_email' => 'sam.new@yourgroovydomain.com',
			]
		);

		$this->assertFalse( Gift_Subscriptions::is_valid_key( $emailed, self::KEY ) );
		Gift_Subscriptions::open_gift( $emailed->get_id(), self::KEY );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertNotSame( '', Gift_Subscriptions::get_gift_link( $handed_over ) );
	}

	/**
	 * Once the order of a gift that ships is completed, its giver can't cancel it. A gift that
	 * doesn't ship can be canceled until it starts.
	 */
	public function test_giver_cannot_cancel_a_gift_that_was_shipped() {
		$shipped = $this->create_waiting_gift();
		$shipped->get_parent()->data['needs_shipping_address'] = true;
		$this->assertTrue( Gift_Subscriptions::can_cancel( $shipped ), 'Not completed yet.' );

		$shipped->get_parent()->data['status'] = 'completed';
		$this->assertSame( '', Gift_Subscriptions::cancel_gift( $shipped, $this->giver_id ) );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $shipped ) );
		$this->assertStringNotContainsString( 'Cancel gift', $this->capture( fn() => My_Account_Gift_Subscriptions::render_giver_menu( $shipped ) ) );

		$digital = $this->create_waiting_gift();
		$digital->get_parent()->data['status'] = 'completed';
		$this->assertTrue( Gift_Subscriptions::can_cancel( $digital ) );
	}

	/**
	 * A paid gift that ships waits in processing until the publisher completes its order, even
	 * when its plan auto-completes orders. Every other order gets the status it always did.
	 *
	 * @testWith ["yes", "completed"]
	 *           ["no", "processing"]
	 *
	 * @param string $auto_complete Whether the plan auto-completes orders.
	 * @param string $usual_status  Status any other paid order of the plan gets.
	 */
	public function test_only_a_gift_that_ships_waits_to_be_completed_by_hand( string $auto_complete, string $usual_status ) {
		$plan        = wc_create_mock_product(
			[
				'id'   => 9740,
				'type' => 'subscription',
				'meta' => [ '_newspack_autocomplete_orders' => $auto_complete ],
			]
		);
		$paid_status = function ( bool $is_gift, bool $ships ) use ( $plan ) {
			$item  = new WC_Order_Item_Product(
				[
					'product_id' => 9740,
					'meta'       => $is_gift ? [ Gift_Subscriptions::META_GIFT => '1' ] : [],
				]
			);
			$order = wc_create_order(
				[
					'status'                 => 'pending',
					'customer_id'            => $this->giver_id,
					'total'                  => 8,
					'items'                  => [ $item ],
					'needs_shipping_address' => $ships,
				]
			);
			$status = \Newspack\WooCommerce_Products::require_order_processing( true, $plan ) ? 'processing' : 'completed';
			return apply_filters( 'woocommerce_payment_complete_order_status', $status, $order->get_id(), $order );
		};

		$this->assertSame( 'processing', $paid_status( true, true ) );
		$this->assertSame( $usual_status, $paid_status( true, false ), 'A gift that doesn’t ship.' );
		$this->assertSame( $usual_status, $paid_status( false, true ), 'An ordinary order that ships.' );
		$this->assertSame( $usual_status, $paid_status( false, false ), 'An ordinary order.' );
	}

	/**
	 * The purchase of a gift that ships is reported once, when it's paid, and not again when
	 * its order is completed. Any other order is reported when it's completed. A purchase from
	 * a content gate is reported as one too.
	 */
	public function test_purchase_of_a_gift_that_ships_is_reported_when_paid() {
		$create_order = fn( bool $is_gift ) => wc_create_order(
			[
				'status'                 => 'processing',
				'customer_id'            => $this->giver_id,
				'total'                  => 8,
				'needs_shipping_address' => true,
				'meta'                   => [ '_gate_post_id' => 77 ],
				'items'                  => [
					new WC_Order_Item_Product(
						[
							'product_id' => self::MONTHLY,
							'meta'       => $is_gift ? [ Gift_Subscriptions::META_GIFT => '1' ] : [],
						]
					),
				],
			]
		);
		$reported     = [];
		$from_gate    = [];
		$record       = function ( $timestamp, $data ) use ( &$reported ) {
			$reported[] = $data['platform_data']['order_id'];
		};
		$record_gate  = function ( $timestamp, $data ) use ( &$from_gate ) {
			$from_gate[] = [ $data['order_id'], $data['action'] ];
		};
		add_action( 'newspack_data_event_dispatch_order_completed', $record, 10, 2 );
		add_action( 'newspack_data_event_dispatch_gate_interaction', $record_gate, 10, 2 );

		$gift     = $create_order( true );
		$ordinary = $create_order( false );
		foreach ( [ $gift, $ordinary ] as $order ) {
			do_action( 'woocommerce_order_status_processing', $order->get_id(), $order );
		}
		$this->assertSame( [ $gift->get_id() ], $reported );
		$this->assertSame( [ [ $gift->get_id(), 'form_submission_success' ] ], $from_gate );
		foreach ( [ $gift, $ordinary ] as $order ) {
			do_action( 'woocommerce_order_status_completed', $order->get_id(), $order );
		}
		remove_action( 'newspack_data_event_dispatch_order_completed', $record, 10 );
		remove_action( 'newspack_data_event_dispatch_gate_interaction', $record_gate, 10 );
		$this->assertSame( [ $gift->get_id(), $ordinary->get_id() ], $reported );
		$this->assertSame( [ [ $gift->get_id(), 'form_submission_success' ], [ $ordinary->get_id(), 'form_submission_success' ] ], $from_gate );
	}

	/**
	 * Give a gift that ships, paid for and not completed yet.
	 *
	 * @param array $order Order data to change.
	 * @return WC_Subscription
	 */
	private function create_gift_to_ship( array $order = [] ): WC_Subscription {
		$parent = wc_create_order(
			array_merge(
				[
					'status'                 => 'processing',
					'customer_id'            => $this->giver_id,
					'total'                  => 8,
					'date_created'           => gmdate( 'Y-m-d H:i:s' ),
					'needs_shipping_address' => true,
					'items'                  => [
						new WC_Order_Item_Product(
							[
								'product_id' => self::MONTHLY,
								'meta'       => [ Gift_Subscriptions::META_GIFT => '1' ],
							]
						),
					],
				],
				$order
			)
		);
		return $this->create_waiting_gift(
			[
				'parent_order' => $parent,
				'parent_id'    => $parent->get_id(),
			]
		);
	}

	/**
	 * A recipient who changes their email address before the order is completed keeps the gift,
	 * whether or not they started it. The gifting extension would otherwise find nobody at the
	 * old address, make a new account for it and move the gift there.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $started Whether they started the gift.
	 */
	public function test_completed_order_leaves_the_gift_with_its_recipient( bool $started ) {
		$gift = $this->create_gift_to_ship();
		if ( $started ) {
			$this->assertTrue( Gift_Subscriptions::activate( $gift ) );
		}
		wp_update_user(
			[
				'ID'         => $this->recipient_id,
				'user_email' => 'sam.new@yourgroovydomain.com',
			]
		);

		$gift->get_parent()->update_status( 'completed' );

		$this->assertSame( $this->recipient_id, WCS_Gifting::get_recipient_user( $gift ) );
		$this->assertFalse( email_exists( 'sam.okafor@yourgroovydomain.com' ) );
		$this->assertSame( 'sam.okafor@yourgroovydomain.com', Gift_Subscriptions::get_gift_email( $gift ), 'Its giver still sees the address they entered.' );
	}

	/**
	 * A gift canceled by its giver, or by the publisher, makes nobody an account when its
	 * order is completed.
	 */
	public function test_completed_order_of_a_canceled_gift_makes_no_account() {
		$by_giver     = $this->create_gift_to_ship();
		$by_publisher = $this->create_gift_to_ship();
		foreach ( [ $by_giver, $by_publisher ] as $i => $gift ) {
			$email   = "zz.canceled$i@yourgroovydomain.com";
			$user_id = $this->create_unused_gift_account( $email );
			WCS_Gifting::set_recipient_user( $gift, $user_id );
			$gift->update_meta_data( '_recipient_user_email_address', $email );
			$gift->update_meta_data( Gift_Subscriptions::META_CREATED_ACCOUNT, $user_id );
		}
		$this->assertSame( 'refund-needed', Gift_Subscriptions::cancel_gift( $by_giver, $this->giver_id ) );
		$this->assertSame( '', $by_giver->get_meta( '_recipient_user_email_address' ) );
		$by_publisher->update_status( 'cancelled' );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( (int) email_exists( 'zz.canceled1@yourgroovydomain.com' ) );

		foreach ( [ $by_giver, $by_publisher ] as $i => $gift ) {
			$gift->get_parent()->update_status( 'completed' );
			$this->assertFalse( email_exists( "zz.canceled$i@yourgroovydomain.com" ) );
		}
	}

	/**
	 * Nobody ships a canceled gift: the order of a free one is canceled with it, and one to
	 * refund by hand says so. Canceling a free gift doesn't give its giver another for the day.
	 */
	public function test_order_of_a_canceled_gift_is_not_shipped() {
		$free = $this->create_gift_to_ship( [ 'total' => 0 ] );
		$this->assertSame( 'free', Gift_Subscriptions::cancel_gift( $free, $this->giver_id ) );
		$this->assertTrue( $free->get_parent()->has_status( 'cancelled' ) );

		$paid = $this->create_gift_to_ship();
		$this->assertSame( 'refund-needed', Gift_Subscriptions::cancel_gift( $paid, $this->giver_id ) );
		$this->assertStringContainsString( 'Don’t ship it, and refund', end( $paid->get_parent()->data['order_notes'] ) );

		wp_set_current_user( $this->giver_id );
		$one = fn() => 1;
		add_filter( 'newspack_gift_subscriptions_free_daily_limit', $one );
		$this->assertNotSame( '', Gift_Subscriptions::get_giver_limit_error( '', true ) );
		remove_filter( 'newspack_gift_subscriptions_free_daily_limit', $one );
	}

	/**
	 * A gift the publisher starts before its order is paid still gets its recipient once the
	 * payment arrives, such as a bank transfer.
	 */
	public function test_gift_started_before_payment_gets_its_recipient_when_paid() {
		$gift = $this->create_gift_to_ship( [ 'status' => 'on-hold' ] );
		unset( WCS_Gifting::$recipients[ $gift->get_id() ] );
		$gift->delete_meta_data( '_recipient_user' );
		$gift->delete_meta_data( Gift_Subscriptions::META_PAID );
		$gift->update_meta_data( '_recipient_user_email_address', 'nora.lind@yourgroovydomain.com' );
		Gift_Subscriptions::start_unopened_gift( $gift );

		$gift->get_parent()->update_status( 'processing' );

		$account_id = email_exists( 'nora.lind@yourgroovydomain.com' );
		$this->assertNotFalse( $account_id );
		$this->assertSame( $account_id, (int) WCS_Gifting::get_recipient_user( $gift ) );
	}

	/**
	 * A completed order sends nothing for a gift whose recipient's account is gone.
	 */
	public function test_completed_order_does_not_email_a_lost_recipient() {
		$gift = $this->create_gift_to_ship();
		unset( WCS_Gifting::$recipients[ $gift->get_id() ] );
		$gift->delete_meta_data( '_recipient_user_email_address' );
		$gift->update_meta_data( Gift_Subscriptions::META_RECIPIENT_EMAIL, 'sam.okafor@yourgroovydomain.com' );

		$gift->get_parent()->update_status( 'completed' );

		$this->assertFalse( $this->next_action( Gift_Subscriptions::SEND_ACTION, [ $gift->get_id(), 1 ] ) );
	}

	/**
	 * A giver's last payment is the gift that waits to ship, unless they completed an order
	 * since. An ordinary order still counts once it's completed.
	 */
	public function test_last_payment_counts_a_gift_that_waits_to_ship() {
		Gift_Subscriptions::update_setting( true );
		$create_order = fn( string $status, int $age, string $source ) => wc_create_order(
			[
				'status'       => $status,
				'customer_id'  => $this->giver_id,
				'total'        => 8,
				'date_created' => gmdate( 'Y-m-d H:i:s', time() - $age ),
				'meta'         => [ 'utm' => [ 'source' => $source ] ],
			]
		);
		$last_source  = fn() => ( new Engagement( $this->giver_id ) )->get_metadata()['Last_Payment_UTM_Source'];
		$create_order( 'completed', 3 * DAY_IN_SECONDS, 'older' );
		$create_order( 'processing', 0, 'ordinary' );
		$this->assertSame( 'older', $last_source() );

		$this->create_gift_to_ship(
			[
				'date_created' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
				'meta'         => [ 'utm' => [ 'source' => 'gift' ] ],
			]
		);
		$this->assertSame( 'gift', $last_source() );

		$create_order( 'completed', HOUR_IN_SECONDS, 'newer' );
		$this->assertSame( 'newer', $last_source() );
	}

	/**
	 * A giver whose gift waits to ship keeps Orders and Payment methods in My Account, even
	 * when a group gift has already gone to its recipient, and gets their name from billing.
	 */
	public function test_giver_of_a_gift_that_waits_to_ship_is_a_customer() {
		Gift_Subscriptions::update_setting( true );
		Reader_Activation::set_reader_verified( $this->giver_id );
		wp_set_current_user( $this->giver_id );
		wp_update_user(
			[
				'ID'           => $this->giver_id,
				'display_name' => 'maya.chen',
			]
		);
		$menu  = fn() => array_keys(
			WooCommerce_My_Account::my_account_menu_items(
				[
					'orders'          => 'Orders',
					'payment-methods' => 'Payment information',
				]
			)
		);
		$gift  = $this->create_gift_to_ship();
		$order = $gift->get_parent();
		$order->set_billing_first_name( 'Maya' );
		$order->set_billing_last_name( 'Chen' );
		$gift->set_customer_id( $this->recipient_id );
		$this->assertSame( [ 'orders', 'payment-methods' ], $menu() );

		WooCommerce_Connection::maybe_update_giver_display_name( $order->get_id(), $order );
		$this->assertSame( 'Maya Chen', get_userdata( $this->giver_id )->display_name );

		$order->data['needs_shipping_address'] = false;
		$this->assertSame( [], $menu() );
	}

	/**
	 * The auto-complete option says that gifts that ship wait, while gifts are on.
	 */
	public function test_auto_complete_option_mentions_gifts_that_ship() {
		$describe = fn() => \Newspack\WooCommerce_Products::get_custom_options()['newspack_autocomplete_orders']['description'];
		$sentence = 'If a gift ships, its order stays in Processing until you complete it.';
		$this->assertStringNotContainsString( $sentence, $describe() );
		Gift_Subscriptions::update_setting( true );
		$this->assertStringContainsString( $sentence, $describe() );
	}

	/**
	 * An offer that leaves out sale items isn't made for a plan on sale.
	 */
	public function test_offer_that_leaves_out_sale_items_is_not_made_for_a_plan_on_sale() {
		$this->set_offer_coupon( [ 'exclude_sale_items' => true ] );
		$plan = wc_get_product( self::MONTHLY );
		$this->assertInstanceOf( WC_Coupon::class, Gift_Subscriptions::get_offer_coupon( $plan ) );

		add_filter( 'woocommerce_product_is_on_sale', '__return_true' );
		$this->assertNull( Gift_Subscriptions::get_offer_coupon( $plan ) );
		remove_filter( 'woocommerce_product_is_on_sale', '__return_true' );
	}

	/**
	 * Deleting the recipient's account ends a gift they started. One still waiting stops being
	 * sent, and its giver can send it again, to the same address too, or cancel it.
	 */
	public function test_deleted_recipient_ends_a_started_gift_and_frees_a_waiting_one() {
		$started = $this->create_opened_gift( time() + 20 * DAY_IN_SECONDS );
		$waiting = $this->create_undelivered_gift( Gift_Subscriptions::DELIVERY_SCHEDULED, time() + DAY_IN_SECONDS );
		Gift_Subscriptions::send_paid_gift_emails( $waiting->get_parent_id() );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $this->recipient_id );

		$this->assertTrue( $started->has_status( 'cancelled' ) );
		$this->assertTrue( Gift_Subscriptions::is_waiting( $waiting ) );
		$this->assertFalse( $this->next_action( Gift_Subscriptions::SEND_ACTION, [ $waiting->get_id() ] ) );

		// WooCommerce Subscriptions then takes the recipient off the gift.
		$waiting->delete_meta_data( '_recipient_user_email_address' );
		$waiting->update_meta_data( Gift_Subscriptions::META_RECIPIENT_EMAIL, 'sam.okafor@yourgroovydomain.com' );
		$this->assertTrue( Gift_Subscriptions::has_lost_recipient( $waiting ) );
		$this->assertSame( '', Gift_Subscriptions::get_new_recipient_error( $waiting, 'sam.okafor@yourgroovydomain.com', $this->giver_id ) );
		$this->assertNotSame( '', Gift_Subscriptions::cancel_gift( $waiting, $this->giver_id ) );
	}

	/**
	 * A gift is marked as erased only while it leaves its giver, which keeps their address
	 * from going out to the network's other sites. Left on, the mark would hide the gift from
	 * WooCommerce Subscriptions' retention clean-up and its next owner from the network.
	 */
	public function test_erased_giver_is_marked_only_while_the_gift_changes_hands() {
		$waiting = $this->create_waiting_gift();
		$gift    = new class( array_merge( $waiting->data, [ 'meta' => $waiting->meta ] ) ) extends WC_Subscription {
			/**
			 * Customer and mark at each save.
			 *
			 * @var array
			 */
			public $marks = [];

			/**
			 * Note the customer and the mark.
			 *
			 * @return bool
			 */
			public function save() {
				$this->marks[] = [ $this->get_customer_id(), $this->get_meta( '_anonymized' ) ];
				return parent::save();
			}
		};

		Gift_Subscriptions::erase_giver_data( $gift );

		$this->assertSame( [ [ 0, 'yes' ], [ 0, '' ] ], $gift->marks );
	}

	/**
	 * Erasing a recipient clears the gift's own delivery address too.
	 */
	public function test_recipient_erasure_clears_the_gift_delivery_address() {
		$gift = $this->create_waiting_gift();
		$gift->set_shipping_address_1( '12 Harbour Road' );

		Gift_Subscriptions::remove_personal_data( $gift );

		$this->assertSame( '', $gift->get_address( 'shipping' )['address_1'] );
	}

	/**
	 * A recipient's export lists what the giver entered, only for gifts that reached them,
	 * whichever exporter lists them. The giver's lists every gift they gave.
	 */
	public function test_export_leaves_out_gifts_that_have_not_reached_the_recipient() {
		$emailed = $this->create_waiting_gift();
		$emailed->update_meta_data( Gift_Subscriptions::META_EMAIL_SENT, time() );
		$emailed->update_meta_data( Gift_Subscriptions::META_NOTE, 'Enjoy!' );
		$secret   = $this->create_undelivered_gift( Gift_Subscriptions::DELIVERY_SELF );
		$register = function ( $exporters ) use ( $emailed, $secret ) {
			$exporters['woocommerce-gifted-subscriptions-data'] = [
				'callback' => fn() => [
					'data' => [ [ 'item_id' => 'subscription-' . $emailed->get_id() ], [ 'item_id' => 'subscription-' . $secret->get_id() ] ],
					'done' => true,
				],
			];
			$exporters['woocommerce-gifted-order-data']         = [
				'callback' => fn() => [
					'data' => [ [ 'item_id' => 'order-' . $secret->get_parent_id() ] ],
					'done' => true,
				],
			];
			return $exporters;
		};
		add_filter( 'wp_privacy_personal_data_exporters', $register );
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', [] );
		remove_filter( 'wp_privacy_personal_data_exporters', $register );
		$exported = fn( $key, $email ) => call_user_func( $exporters[ $key ]['callback'], $email, 1 )['data'];

		$received = $exported( 'newspack-gift-subscriptions', 'sam.okafor@yourgroovydomain.com' );
		$this->assertSame( [ 'subscription-' . $emailed->get_id() ], array_column( $received, 'item_id' ) );
		$this->assertContains( 'Enjoy!', array_column( $received[0]['data'], 'value' ) );
		$this->assertSame( [ 'subscription-' . $emailed->get_id() ], array_column( $exported( 'woocommerce-gifted-subscriptions-data', 'sam.okafor@yourgroovydomain.com' ), 'item_id' ) );
		$this->assertSame( [], $exported( 'woocommerce-gifted-order-data', 'sam.okafor@yourgroovydomain.com' ) );
		$this->assertCount( 2, $exported( 'newspack-gift-subscriptions', 'maya.chen@yourgroovydomain.com' ) );
	}

	/**
	 * An account a gift made whose owner signs in before the gift reaches them is announced
	 * as a new reader then, and not again when it does.
	 */
	public function test_new_recipient_who_signs_in_first_is_announced_once() {
		$user_id = $this->create_unused_gift_account( 'zz.early@yourgroovydomain.com' );
		$events  = did_action( 'newspack_registered_reader' );

		Gift_Subscriptions::note_other_sign_in( 'zz.early', get_userdata( $user_id ) );
		Gift_Subscriptions::note_other_sign_in( 'zz.early', get_userdata( $user_id ) );

		$this->assertSame( $events + 1, did_action( 'newspack_registered_reader' ) );
	}

	/**
	 * Orders a giver started and hasn't paid for don't use up their gifts for the day.
	 */
	public function test_unpaid_orders_do_not_count_toward_the_daily_limit() {
		wp_set_current_user( $this->giver_id );
		$this->create_recent_gifts( Gift_Subscriptions::GIVER_DAILY_LIMIT, 8, 0, 'pending' );
		$this->assertSame( '', Gift_Subscriptions::get_giver_limit_error( '', false ) );
	}

	/**
	 * An unpaid gift still counts when it's paid: the limits are checked again on its payment
	 * page and through the Store API, and the gift being paid never counts against itself.
	 */
	public function test_limits_are_checked_again_when_an_unpaid_gift_is_paid() {
		wp_set_current_user( $this->giver_id );
		$unpaid = $this->create_recent_gifts( 1, 8, 3 * DAY_IN_SECONDS, 'pending' )[0];
		$unpaid->delete_meta_data( Gift_Subscriptions::META_PAID );
		$failed = $this->create_recent_gifts( 1, 8, 0, 'failed' )[0];
		$failed->delete_meta_data( Gift_Subscriptions::META_PAID );
		$errors = function ( $order ) {
			$GLOBALS['wc_mock_notices'] = [];
			do_action( 'woocommerce_before_pay_action', $order );
			$store_api = new WP_Error();
			do_action( 'woocommerce_checkout_validate_order_before_payment', $order, $store_api );
			$notices = array_column( $GLOBALS['wc_mock_notices'], 'notice' );
			$this->assertSame( $notices, $store_api->get_error_messages() );
			return $notices;
		};

		$any_number = fn() => 100;
		add_filter( 'newspack_gift_subscriptions_unopened_limit', $any_number );
		$this->create_recent_gifts( Gift_Subscriptions::GIVER_DAILY_LIMIT - 1 );
		$this->assertSame( [], $errors( $unpaid->get_parent() ) );
		$this->assertSame( [], $errors( $failed->get_parent() ) );

		$late = $this->create_recent_gifts( 1, 8, 2 * DAY_IN_SECONDS )[0];
		$this->assertSame( [], $errors( $unpaid->get_parent() ) );
		$late->update_meta_data( Gift_Subscriptions::META_PAID, time() );
		foreach ( [ $unpaid, $failed ] as $gift ) {
			$this->assertSame( [ 'You’ve given as many gifts as you can for now. Try again in 24 hours.' ], $errors( $gift->get_parent() ) );
		}
		$ordinary = wc_create_order(
			[
				'status'      => 'pending',
				'customer_id' => $this->giver_id,
				'total'       => 8,
			]
		);
		$this->assertSame( [], $errors( $ordinary ), 'An ordinary order is left alone.' );
		remove_filter( 'newspack_gift_subscriptions_unopened_limit', $any_number );
	}

	/**
	 * Paying for a gift is refused once its recipient has as many waiting as allowed.
	 */
	public function test_waiting_gifts_limit_is_checked_again_when_an_unpaid_gift_is_paid() {
		wp_set_current_user( $this->giver_id );
		$unpaid = $this->create_recent_gifts( 1, 8, 0, 'pending' )[0];
		$unpaid->update_meta_data( Gift_Subscriptions::META_RECIPIENT_EMAIL, 'sam.okafor@yourgroovydomain.com' );
		$unpaid->update_meta_data( '_recipient_user_email_address', 'sam.okafor@yourgroovydomain.com' );
		$unpaid->delete_meta_data( Gift_Subscriptions::META_PAID );
		for ( $i = 1; $i < Gift_Subscriptions::UNOPENED_LIMIT; $i++ ) {
			$this->create_waiting_gift( [ 'customer_id' => self::factory()->user->create() ] );
		}
		$errors = new WP_Error();
		Gift_Subscriptions::check_store_api_late_payment( $unpaid->get_parent(), $errors );
		$this->assertSame( [], $errors->get_error_messages() );

		$this->create_waiting_gift( [ 'customer_id' => self::factory()->user->create() ] );
		Gift_Subscriptions::check_store_api_late_payment( $unpaid->get_parent(), $errors );
		$this->assertSame( [ 'We can’t send a gift to this email address right now. Try another address, or try again later.' ], $errors->get_error_messages() );
	}

	/**
	 * A signed-out giver's late payment counts against their IP address from when it's paid.
	 */
	public function test_late_payment_counts_against_the_ip_address() {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.19'; // phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__ -- Test stand-in for the client's address.
		$gifts                  = $this->create_recent_gifts( Gift_Subscriptions::GIVER_DAILY_LIMIT, 8, 2 * DAY_IN_SECONDS, 'pending' );
		$any_number             = fn() => 100;
		add_filter( 'newspack_gift_subscriptions_unopened_limit', $any_number );
		foreach ( $gifts as $gift ) {
			$gift->get_parent()->data['billing_email'] = 'someone.new@yourgroovydomain.com';
			$errors                                    = new WP_Error();
			Gift_Subscriptions::check_store_api_late_payment( $gift->get_parent(), $errors );
			$this->assertFalse( $errors->has_errors() );
			$gift->get_parent()->data['status'] = 'processing';
			$gift->update_meta_data( Gift_Subscriptions::META_PAID, time() );
		}
		$this->assertNotSame( '', Gift_Subscriptions::get_giver_limit_error( 'someone.new@yourgroovydomain.com', false ) );
		remove_filter( 'newspack_gift_subscriptions_unopened_limit', $any_number );
		delete_transient( Gift_Subscriptions::IP_TRANSIENT_PREFIX . wp_hash( '203.0.113.19', 'auth', 'sha256' ) );
		unset( $_SERVER['REMOTE_ADDR'] ); // phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__ -- Test stand-in for the client's address.
	}

	/**
	 * The note on a new gift says how long that gift lasts.
	 */
	public function test_order_note_names_the_gift_length() {
		Gift_Subscriptions::update_setting( true );
		$gift                           = $this->create_checkout_subscription( true );
		$gift->data['billing_interval'] = 6;

		Gift_Subscriptions::mark_gift( $gift );

		$this->assertContains( 'Gift of 6 months, paid once. The recipient chooses when it starts, and it doesn’t renew.', $gift->data['order_notes'] );
	}
}
