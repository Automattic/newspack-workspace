<?php
/**
 * Tests group plans given as gifts.
 *
 * @package Newspack\Tests
 */

use Newspack\Emails;
use Newspack\Gift_Group_Subscriptions;
use Newspack\Gift_Subscriptions;
use Newspack\Group_Subscription;
use Newspack\Group_Subscription_MyAccount;
use Newspack\Group_Subscription_Settings;
use Newspack\My_Account_Donations;

require_once NEWSPACK_ABSPATH . 'tests/mocks/wc-mocks.php';
require_once NEWSPACK_ABSPATH . 'tests/mocks/wcs-gifting-mock.php';
require_once NEWSPACK_ABSPATH . 'tests/mocks/newsletters-mocks.php';
require_once NEWSPACK_ABSPATH . 'tests/mocks/wc-my-account.php';

/**
 * Group gifts: the giver pays for the seats, the recipient owns the group once they start it.
 *
 * @group Gift_Subscriptions
 * @group Gift_Group_Subscriptions
 */
class Newspack_Test_Gift_Group_Subscriptions extends WP_UnitTestCase {

	/**
	 * Per-seat group plan.
	 */
	const PER_SEAT = 9711;

	/**
	 * Group plan with a set number of seats.
	 */
	const FIXED = 9714;

	/**
	 * Plan for one reader.
	 */
	const SINGLE = 9712;

	/**
	 * Next mock subscription ID.
	 *
	 * @var int
	 */
	private $next_id = 9900;

	/**
	 * Reader who buys the gift.
	 *
	 * @var int
	 */
	private $giver_id;

	/**
	 * Reader who receives it.
	 *
	 * @var int
	 */
	private $recipient_id;

	/**
	 * Published email posts.
	 *
	 * @var int[]
	 */
	private $email_posts = [];

	/**
	 * Set up plans, readers and the gift emails.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $products_database, $orders_database;
		$subscriptions_database  = [];
		$products_database       = [];
		$orders_database         = [];
		WCS_Gifting::$recipients = [];
		Gift_Subscriptions::flush_cache();
		Group_Subscription::reset_cache();
		reset_phpmailer_instance();

		wc_create_mock_product(
			[
				'id'   => self::PER_SEAT,
				'name' => 'Family plan',
				'type' => 'subscription',
				'meta' => [
					'_subscription_period'                 => 'year',
					'_newspack_group_subscription_enabled' => 'yes',
					'_newspack_group_subscription_pricing_mode' => Group_Subscription_Settings::PRICING_MODE_PER_SEAT,
					'_newspack_group_subscription_min_seats' => '1',
					'_newspack_group_subscription_max_seats' => '6',
				],
			]
		);
		wc_create_mock_product(
			[
				'id'   => self::FIXED,
				'name' => 'Household plan',
				'type' => 'subscription',
				'meta' => [
					'_subscription_period'                 => 'year',
					'_newspack_group_subscription_enabled' => 'yes',
					'_newspack_group_subscription_limit'   => '4',
				],
			]
		);
		wc_create_mock_product(
			[
				'id'   => self::SINGLE,
				'name' => 'Digital access',
				'type' => 'subscription',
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
				'first_name'   => 'Sam',
				'last_name'    => 'Okafor',
			]
		);

		add_filter( 'newspack_gift_subscriptions_available', '__return_true' );
		add_filter( 'newspack_reader_activation_enabled', '__return_true' );
		Emails::reset_email_configs_cache();
		foreach ( [ Gift_Subscriptions::EMAIL_RECEIVED, Gift_Subscriptions::EMAIL_OPENED, Gift_Subscriptions::EMAIL_ENDING ] as $type ) {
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
		$_GET     = [];
		$_REQUEST = [];
		wp_set_current_user( 0 );
		remove_filter( 'newspack_gift_subscriptions_available', '__return_true' );
		remove_filter( 'newspack_reader_activation_enabled', '__return_true' );
		foreach ( $this->email_posts as $post_id ) {
			wp_delete_post( $post_id, true );
		}
		$this->email_posts = [];
		Emails::reset_email_configs_cache();
		delete_option( Gift_Subscriptions::ENABLE_OPTION );
		Group_Subscription::reset_cache();
		Gift_Subscriptions::flush_cache();
		My_Account_Donations::reset_cache();
		delete_option( 'woocommerce_erasure_request_removes_subscription_data' );
		$customer_eraser = new ReflectionProperty( Gift_Subscriptions::class, 'customer_eraser' );
		$customer_eraser->setAccessible( true );
		$customer_eraser->setValue( null, null );
		reset_phpmailer_instance();
		parent::tear_down();
	}

	/**
	 * A paid gift waiting for Sam: a group of four, unless it is a plan for one.
	 *
	 * @param bool $group Whether the gift is a group plan.
	 * @return WC_Subscription
	 */
	private function create_waiting_gift( bool $group = true ): WC_Subscription {
		$order = wc_create_order(
			[
				'status'             => 'processing',
				'customer_id'        => $this->giver_id,
				'total'              => 48,
				'billing_first_name' => 'Maya',
				'billing_last_name'  => 'Chen',
				'billing_email'      => 'maya.chen@yourgroovydomain.com',
				'date_paid'          => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
			]
		);
		$meta  = [
			Gift_Subscriptions::META_GIFT           => '1',
			Gift_Subscriptions::META_PAID           => time() - HOUR_IN_SECONDS,
			Gift_Subscriptions::META_RECIPIENT_NAME => 'Sam Okafor',
			'_recipient_user'                       => (string) $this->recipient_id,
			'_recipient_user_email_address'         => 'sam.okafor@yourgroovydomain.com',
		];
		if ( $group ) {
			$meta[ Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled' ] = 'yes';
			$meta[ Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'limit' ]   = 4;
		}
		$gift = wcs_create_subscription(
			[
				'id'                      => $this->next_id++,
				'customer_id'             => $this->giver_id,
				'status'                  => 'pending',
				'billing_period'          => 'year',
				'billing_interval'        => 1,
				'billing_first_name'      => 'Maya',
				'billing_last_name'       => 'Chen',
				'billing_email'           => 'maya.chen@yourgroovydomain.com',
				'billing_address_1'       => '1 Giver Street',
				'payment_method'          => 'stripe',
				'requires_manual_renewal' => true,
				'total'                   => 48,
				'parent_order'            => $order,
				'parent_id'               => $order->get_id(),
				'related_orders'          => [ 'parent' => [ $order ] ],
				'items'                   => [ new WC_Order_Item_Product( [ 'product_id' => self::SINGLE ] ) ],
				'meta'                    => $meta,
			]
		);
		WCS_Gifting::$recipients[ $gift->get_id() ] = $this->recipient_id;
		Gift_Subscriptions::flush_cache();
		return $gift;
	}

	/**
	 * Register a stand-in for WooCommerce Subscriptions' eraser for the subscriptions a person
	 * bought, which finds subscriptions by their customer, cancels and blanks what it is let
	 * erase, and return the wrapped callback.
	 *
	 * @return callable
	 */
	private function wrap_fake_customer_eraser() {
		$fake     = function ( $email_address, $page ) {
			global $subscriptions_database;
			$user     = get_user_by( 'email', $email_address );
			$response = [
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => [],
				'done'           => true,
			];
			foreach ( $subscriptions_database as $subscription ) {
				if ( ! $user || (int) $subscription->get_customer_id() !== (int) $user->ID ) {
					continue;
				}
				if ( apply_filters( 'woocommerce_privacy_erase_subscription_personal_data', true, $subscription ) ) {
					$subscription->update_status( 'cancelled' );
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
		return $erasers[ Gift_Subscriptions::CUSTOMER_ERASER ]['callback'];
	}

	/**
	 * Addresses the last email went to.
	 *
	 * @return string[]
	 */
	private function get_last_email_recipients(): array {
		$sent = tests_retrieve_phpmailer_instance()->get_sent();
		return $sent ? array_map( fn( $to ) => $to[0], $sent->to ) : [];
	}

	/**
	 * A group plan with a set number of seats can be given where its recipient can
	 * manage the group. A plan priced per seat can't, since the giver would choose the seats.
	 */
	public function test_only_fixed_seat_group_plans_are_giftable() {
		update_option( Gift_Subscriptions::ENABLE_OPTION, 'yes' );

		$this->assertTrue( Gift_Group_Subscriptions::is_available() );
		$this->assertTrue( Gift_Subscriptions::is_giftable_product( self::FIXED ) );
		$this->assertFalse( Gift_Subscriptions::is_giftable_product( self::PER_SEAT ) );
	}

	/**
	 * A group plan with no seat limit can't be given, since the gift buys a set number
	 * of seats.
	 */
	public function test_unlimited_group_plans_are_not_giftable() {
		update_option( Gift_Subscriptions::ENABLE_OPTION, 'yes' );
		wc_create_mock_product(
			[
				'id'   => 9715,
				'name' => 'Newsroom plan',
				'type' => 'subscription',
				'meta' => [
					'_subscription_period'                 => 'year',
					'_newspack_group_subscription_enabled' => 'yes',
					'_newspack_group_subscription_limit'   => '0',
				],
			]
		);

		$this->assertFalse( Gift_Subscriptions::is_giftable_product( 9715 ) );
	}

	/**
	 * A group plan with a free trial can be given, and the gift in the cart drops the
	 * trial.
	 */
	public function test_group_plan_with_a_trial_is_given_without_its_trial() {
		update_option( Gift_Subscriptions::ENABLE_OPTION, 'yes' );
		$plan = wc_create_mock_product(
			[
				'id'   => 9713,
				'name' => 'Family plan with a trial',
				'type' => 'subscription',
				'meta' => [
					'_subscription_period'                 => 'year',
					'_subscription_trial_length'           => 7,
					'_subscription_trial_period'           => 'day',
					'_newspack_group_subscription_enabled' => 'yes',
					'_newspack_group_subscription_limit'   => '4',
				],
			]
		);

		$this->assertTrue( Gift_Subscriptions::is_giftable_product( 9713 ) );

		$gift = Gift_Subscriptions::apply_gift_terms(
			[
				'product_id'                      => 9713,
				'variation_id'                    => 0,
				'quantity'                        => 1,
				Gift_Subscriptions::CART_ITEM_KEY => 1,
				'data'                            => clone $plan,
			]
		);
		$this->assertSame( 0, WC_Subscriptions_Product::get_trial_length( $gift['data'] ) );
		$this->assertSame( 7, WC_Subscriptions_Product::get_trial_length( $plan ) );
	}

	/**
	 * A started group gift is one of the recipient's subscriptions, counted once for the
	 * Subscriptions menu item, and not the giver's.
	 */
	public function test_started_group_gift_is_named_once_in_the_menu() {
		update_option( Gift_Subscriptions::ENABLE_OPTION, 'yes' );
		$gift = $this->create_waiting_gift();
		Gift_Subscriptions::activate( $gift );

		$label = function ( int $user_id ) {
			wp_set_current_user( $user_id );
			My_Account_Donations::reset_cache();
			Gift_Subscriptions::flush_cache();
			Group_Subscription::reset_cache();
			return \Newspack\My_Account_UI_V1::my_account_menu_items( [ 'subscriptions' => 'Subscriptions' ] )['subscriptions'] ?? null;
		};

		$this->assertSame( 'Subscription', $label( $this->recipient_id ) );
		$this->assertSame( 'Subscriptions', $label( $this->giver_id ) );
		wp_set_current_user( 0 );
	}

	/**
	 * Until the recipient starts it, nobody manages a group gift: not the giver, who
	 * bought it, and not the recipient, who doesn't own it yet.
	 */
	public function test_nobody_manages_a_group_gift_before_it_starts() {
		$gift = $this->create_waiting_gift();

		$this->assertTrue( Group_Subscription::is_group( $gift ) );
		$this->assertSame( [], Group_Subscription::get_managers( $gift ) );
		$this->assertSame( [], Group_Subscription::get_managed_subscriptions_for_user( $this->giver_id ) );
		$this->assertTrue( Gift_Subscriptions::is_giver( $gift, $this->giver_id ) );
	}

	/**
	 * Starting a group gift makes its recipient the owner, with their own billing
	 * details and no payment method on record, and leaves the giver out of the group.
	 */
	public function test_starting_a_group_gift_hands_the_group_to_its_recipient() {
		$gift = $this->create_waiting_gift();

		$this->assertTrue( Gift_Subscriptions::activate( $gift ) );

		$this->assertTrue( Gift_Group_Subscriptions::is_handed_over( $gift ) );
		$this->assertSame( $this->recipient_id, (int) $gift->get_customer_id() );
		$this->assertSame( 'sam.okafor@yourgroovydomain.com', $gift->get_billing_email() );
		$this->assertSame( 'Sam', $gift->get_billing_first_name() );
		$this->assertSame( '', $gift->get_billing_address_1(), 'The giver’s address doesn’t stay with the group.' );
		$this->assertSame( '', $gift->get_payment_method() );
		$this->assertSame( [ $this->recipient_id ], Group_Subscription::get_managers( $gift ) );
		$this->assertFalse( (bool) Group_Subscription::user_is_member( $this->giver_id, $gift ), 'The giver takes no seat.' );
		$this->assertSame( [ $gift->get_id() ], Group_Subscription::get_managed_subscriptions_for_user( $this->recipient_id, true ) );
		$this->assertSame( [], Group_Subscription::get_managed_subscriptions_for_user( $this->giver_id ) );
	}

	/**
	 * The giver keeps their view of a handed-over gift: it stays among their gifts, names
	 * them from the order they paid with, and they are the one told it was opened.
	 */
	public function test_giver_keeps_their_view_of_a_handed_over_gift() {
		$gift = $this->create_waiting_gift();

		Gift_Subscriptions::activate( $gift );

		$this->assertSame( [ 'maya.chen@yourgroovydomain.com' ], $this->get_last_email_recipients() );
		$this->assertTrue( Gift_Subscriptions::is_giver( $gift, $this->giver_id ) );
		$this->assertFalse( Gift_Subscriptions::is_giver( $gift, $this->recipient_id ) );
		$this->assertTrue( Gift_Subscriptions::is_recipient( $gift, $this->recipient_id ) );
		$this->assertSame( 'Maya Chen', Gift_Subscriptions::get_giver_name( $gift ) );
		$this->assertFalse( Gift_Subscriptions::is_buyer_deleted( $gift ) );
		$this->assertSame( [ $gift->get_id() ], array_map( fn( $s ) => $s->get_id(), Gift_Subscriptions::get_given_gifts( $this->giver_id ) ) );
		$this->assertSame( [], Gift_Subscriptions::get_given_gifts( $this->recipient_id ) );
	}

	/**
	 * In My Account, the giver of a handed-over group gift can open its page. Nobody else
	 * gets that, nor does the giver anywhere else, nor for a gift not handed over.
	 */
	public function test_only_the_giver_views_a_handed_over_gift_in_my_account() {
		$gift    = $this->create_waiting_gift();
		$waiting = $this->create_waiting_gift();
		$other   = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		Gift_Subscriptions::activate( $gift );
		$can = fn( int $user_id, WC_Subscription $subscription ) => user_can( $user_id, 'view_order', $subscription->get_id() ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's own capability.

		$this->assertFalse( $can( $this->giver_id, $gift ), 'Not outside My Account.' );

		$GLOBALS['newspack_test_is_account_page'] = true;
		try {
			$this->assertTrue( $can( $this->giver_id, $gift ) );
			$this->assertFalse( $can( $other, $gift ) );
			$this->assertFalse( $can( $this->giver_id, $waiting ), 'Not for a gift that wasn’t handed over.' );
		} finally {
			unset( $GLOBALS['newspack_test_is_account_page'] );
		}
	}

	/**
	 * Once a group gift is handed over, its recipient is its customer but never sees what
	 * the giver paid: not in their Previous subscriptions table once it ends, nor as their
	 * first payment. The giver still sees it on the gift's page.
	 */
	public function test_recipient_never_sees_what_the_giver_paid() {
		update_option( Gift_Subscriptions::ENABLE_OPTION, 'yes' );
		$gift = $this->create_waiting_gift();
		Gift_Subscriptions::activate( $gift );

		$this->assertTrue( \Newspack\My_Account_Subscriptions::hides_billing( $gift, $this->recipient_id ) );
		$this->assertFalse( \Newspack\My_Account_Subscriptions::hides_billing( $gift, $this->giver_id ) );

		$first_payment = new ReflectionMethod( \Newspack\My_Account_Overview::class, 'get_first_subscription_payment' );
		$first_payment->setAccessible( true );
		My_Account_Donations::reset_cache();
		$this->assertSame( 0, $first_payment->invoke( null, $this->recipient_id ), 'The giver’s payment isn’t the recipient’s first.' );

		$gift->update_status( 'expired' );
		$gift->update_dates( [ 'end' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ] );
		wcs_create_subscription(
			[
				'id'          => $this->next_id++,
				'customer_id' => $this->recipient_id,
				'status'      => 'active',
				'total'       => 5,
				'items'       => [ new WC_Order_Item_Product( [ 'product_id' => self::SINGLE ] ) ],
			]
		);
		$page = function ( int $user_id, string $template ) use ( $gift ): string {
			wp_set_current_user( $user_id );
			My_Account_Donations::reset_cache();
			Gift_Subscriptions::flush_cache();
			Group_Subscription::reset_cache();
			ob_start();
			load_template( NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/' . $template, false, [ 'subscription' => $gift ] );
			return (string) ob_get_clean();
		};
		$subscriptions = $page( $this->recipient_id, 'my-subscriptions.php' );
		$this->assertStringContainsString( 'woocommerce-orders-table__cell-order-total newspack-my-account__cell--empty', $subscriptions, 'The ended gift is in the Previous subscriptions table.' );
		$this->assertStringNotContainsString( '48.00', $subscriptions );
		$this->assertStringContainsString( '48', $page( $this->giver_id, 'gift-subscription.php' ) );
		wp_set_current_user( 0 );
	}

	/**
	 * Handing a group gift over drops what described the giver as its customer.
	 */
	public function test_hand_over_drops_the_givers_customer_details() {
		$gift = $this->create_waiting_gift();
		$gift->set_shipping_city( 'Leeds' );
		$gift->set_shipping_last_name( 'Chen' );
		$gift->set_customer_ip_address( '203.0.113.7' );
		$gift->set_customer_user_agent( 'Mozilla/5.0' );

		Gift_Subscriptions::activate( $gift );

		$this->assertSame( '', $gift->get_shipping_city() );
		$this->assertSame( '', $gift->get_shipping_last_name() );
		$this->assertSame( '', $gift->get_customer_ip_address() );
		$this->assertSame( '', $gift->get_customer_user_agent() );
	}

	/**
	 * The giver's erasure reaches a group gift handed to its recipient, which isn't theirs
	 * any more: their note and their link to it go, and the recipient keeps the group.
	 */
	public function test_giver_erasure_reaches_a_handed_over_gift() {
		update_option( 'woocommerce_erasure_request_removes_subscription_data', 'yes' );
		$gift = $this->create_waiting_gift();
		$gift->update_meta_data( Gift_Subscriptions::META_NOTE, 'Enjoy!' );
		Gift_Subscriptions::activate( $gift );

		$response = call_user_func( $this->wrap_fake_customer_eraser(), 'maya.chen@yourgroovydomain.com', 1 );

		$this->assertTrue( $gift->has_status( 'active' ), 'The gift isn’t canceled.' );
		$this->assertSame( '', (string) $gift->get_meta( Gift_Subscriptions::META_NOTE ) );
		$this->assertSame( 0, Gift_Group_Subscriptions::get_giver_id( $gift ) );
		$this->assertTrue( Gift_Group_Subscriptions::is_handed_over( $gift ) );
		$this->assertSame( $this->recipient_id, (int) $gift->get_customer_id() );
		$this->assertSame( 'sam.okafor@yourgroovydomain.com', $gift->get_billing_email() );
		$this->assertSame( [ $this->recipient_id ], Group_Subscription::get_managers( $gift ) );
		$this->assertSame( 'someone', Gift_Subscriptions::get_giver_name( $gift ) );
		$this->assertSame( [], Gift_Subscriptions::get_given_gifts( $this->giver_id ) );
		$this->assertTrue( \Newspack\My_Account_Subscriptions::hides_billing( $gift, $this->recipient_id ) );
		$this->assertTrue( $response['items_removed'] );
		$this->assertContains( sprintf( 'Removed the giver’s personal data from gift subscription %s. The gift keeps running.', $gift->get_order_number() ), $response['messages'] );
	}

	/**
	 * With the store's setting off, the giver's erasure keeps a handed-over gift as is.
	 */
	public function test_giver_erasure_with_the_setting_off_keeps_a_handed_over_gift() {
		$gift = $this->create_waiting_gift();
		$gift->update_meta_data( Gift_Subscriptions::META_NOTE, 'Enjoy!' );
		Gift_Subscriptions::activate( $gift );

		$response = call_user_func( $this->wrap_fake_customer_eraser(), 'maya.chen@yourgroovydomain.com', 1 );

		$this->assertSame( 'Enjoy!', $gift->get_meta( Gift_Subscriptions::META_NOTE ) );
		$this->assertSame( $this->giver_id, Gift_Group_Subscriptions::get_giver_id( $gift ) );
		$this->assertTrue( $response['items_retained'] );
	}

	/**
	 * The recipient's erasure clears the billing details a handed-over gift took from them,
	 * and the group keeps running with them as its owner.
	 */
	public function test_recipient_erasure_clears_the_owner_billing_and_keeps_the_group() {
		$gift = $this->create_waiting_gift();
		Gift_Subscriptions::activate( $gift );

		$response = call_user_func( $this->wrap_fake_customer_eraser(), 'sam.okafor@yourgroovydomain.com', 1 );

		$this->assertTrue( $gift->has_status( 'active' ), 'The gift isn’t canceled.' );
		$this->assertSame( '', $gift->get_billing_email() );
		$this->assertSame( '', $gift->get_billing_first_name() );
		$this->assertSame( $this->recipient_id, (int) $gift->get_customer_id() );
		$this->assertSame( [ $this->recipient_id ], Group_Subscription::get_managers( $gift ) );
		$this->assertTrue( $response['items_removed'] );
		$this->assertNotContains( sprintf( 'Personal data within subscription %s has been retained.', $gift->get_order_number() ), $response['messages'] );
	}

	/**
	 * The giver's export lists the group gifts they gave once handed over, with their note.
	 */
	public function test_giver_export_lists_handed_over_gifts() {
		$gift = $this->create_waiting_gift();
		$gift->update_meta_data( Gift_Subscriptions::META_NOTE, 'Enjoy!' );
		Gift_Subscriptions::activate( $gift );

		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', [] );
		$this->assertArrayHasKey( 'newspack-gift-group-subscriptions-given', $exporters );
		$export = call_user_func( $exporters['newspack-gift-group-subscriptions-given']['callback'], 'maya.chen@yourgroovydomain.com', 1 );

		$this->assertCount( 1, $export['data'] );
		$this->assertSame( 'subscription-' . $gift->get_id(), $export['data'][0]['item_id'] );
		$this->assertContains( 'Enjoy!', wp_list_pluck( $export['data'][0]['data'], 'value' ) );
		$this->assertSame( [], call_user_func( $exporters['newspack-gift-group-subscriptions-given']['callback'], 'sam.okafor@yourgroovydomain.com', 1 )['data'] );
	}

	/**
	 * The export of the reader who owns a handed-over gift leaves out what its giver paid.
	 */
	public function test_owner_export_leaves_out_the_price_of_a_handed_over_gift() {
		$gift  = $this->create_waiting_gift();
		$props = [
			'order_number' => 'Subscription Number',
			'total'        => 'Recurring Total',
		];
		$this->assertArrayHasKey( 'total', apply_filters( 'woocommerce_privacy_export_subscription_personal_data_props', $props, $gift ) );

		Gift_Subscriptions::activate( $gift );

		$this->assertSame( [ 'order_number' ], array_keys( apply_filters( 'woocommerce_privacy_export_subscription_personal_data_props', $props, $gift ) ) );
	}

	/**
	 * The giver's invoice for a handed-over group gift leads back to the gift.
	 */
	public function test_giver_invoice_leads_back_to_a_handed_over_gift() {
		$gift = $this->create_waiting_gift();
		Gift_Subscriptions::activate( $gift );
		wp_set_current_user( $this->giver_id );
		$GLOBALS['newspack_test_is_account_page'] = true;
		try {
			$back = \Newspack\My_Account_Invoices::get_back_link( $gift->get_parent() );
		} finally {
			unset( $GLOBALS['newspack_test_is_account_page'] );
			wp_set_current_user( 0 );
		}

		$this->assertSame( $gift->get_view_order_url(), $back['url'] );
		$this->assertSame( 'Back to gift', $back['label'] );
	}

	/**
	 * A group gift started by someone else, an admin say, is handed over too.
	 */
	public function test_group_gift_started_elsewhere_is_handed_over() {
		$gift = $this->create_waiting_gift();
		$gift->set_status( 'active' );

		Gift_Subscriptions::start_unopened_gift( $gift );

		$this->assertSame( $this->recipient_id, (int) $gift->get_customer_id() );
		$this->assertSame( $this->giver_id, Gift_Group_Subscriptions::get_giver_id( $gift ) );
	}

	/**
	 * A group gift that can't be handed over says so in its notes, and the admin action
	 * it points to hands it to the recipient as starting it would have.
	 */
	public function test_failed_hand_over_is_noted_and_an_admin_can_hand_it_over() {
		$gift = $this->create_waiting_gift();
		$this->assertSame( [], apply_filters( 'woocommerce_order_actions', [], $gift ), 'Nothing to hand over before the gift starts.' );
		WCS_Gifting::$recipients[ $gift->get_id() ] = PHP_INT_MAX;

		Gift_Subscriptions::activate( $gift );

		$this->assertFalse( Gift_Group_Subscriptions::is_handed_over( $gift ) );
		$notes = implode( "\n", $gift->data['order_notes'] ?? [] );
		$this->assertStringContainsString( 'nobody manages it yet', $notes );
		$this->assertStringContainsString( 'Hand the Gift to Its Recipient', $notes );
		$this->assertStringNotContainsString( 'Change its owner', $notes );
		$this->assertSame( [], Group_Subscription::get_managers( $gift ) );
		$this->assertArrayHasKey( Gift_Group_Subscriptions::ORDER_ACTION, apply_filters( 'woocommerce_order_actions', [], $gift ) );

		WCS_Gifting::$recipients[ $gift->get_id() ] = $this->recipient_id;
		do_action( 'woocommerce_order_action_' . Gift_Group_Subscriptions::ORDER_ACTION, $gift );
		Group_Subscription::reset_cache();

		$this->assertTrue( Gift_Group_Subscriptions::is_handed_over( $gift ) );
		$this->assertSame( $this->recipient_id, (int) $gift->get_customer_id() );
		$this->assertSame( $this->giver_id, Gift_Group_Subscriptions::get_giver_id( $gift ) );
		$this->assertFalse( (bool) Group_Subscription::user_is_member( $this->giver_id, $gift ), 'The giver takes no seat.' );
		$this->assertSame( [ $this->recipient_id ], Group_Subscription::get_managers( $gift ) );
		$this->assertSame( [ $gift->get_id() ], Group_Subscription::get_managed_subscriptions_for_user( $this->recipient_id, true ) );
		$this->assertTrue( \Newspack\My_Account_Subscriptions::hides_billing( $gift, $this->recipient_id ) );
		$this->assertStringContainsString( 'by admin action', implode( "\n", $gift->data['order_notes'] ) );
		$this->assertSame( [], apply_filters( 'woocommerce_order_actions', [], $gift ), 'A handed-over gift has nothing left to hand over.' );
	}

	/**
	 * An admin saving a handed-over gift keeps its recipient, though the recipient is also
	 * its customer, which WooCommerce Subscriptions' recipient save refuses. Other
	 * subscriptions still go through that save.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_admin_save_keeps_a_handed_over_gifts_recipient() {
		$gifting_admin = new class() {
			/**
			 * IDs of the subscriptions the recipient save ran for.
			 *
			 * @var int[]
			 */
			public static $saved = [];

			/**
			 * Remove the recipient of a subscription whose recipient is its customer, as the
			 * gifting extension's recipient save does.
			 *
			 * @param int $post_id Subscription ID.
			 */
			public static function save_subscription_recipient_meta( $post_id ) {
				self::$saved[] = $post_id;
				$subscription  = wcs_get_subscription( $post_id );
				if ( (int) $subscription->get_meta( '_recipient_user' ) === (int) $subscription->get_customer_id() ) {
					$subscription->delete_meta_data( '_recipient_user' );
					unset( WCS_Gifting::$recipients[ $post_id ] );
				}
			}
		};
		class_alias( get_class( $gifting_admin ), 'WCSG_Admin' );
		add_action( 'woocommerce_process_shop_order_meta', 'WCSG_Admin::save_subscription_recipient_meta', 50, 2 );
		$waiting = $this->create_waiting_gift();
		$gift    = $this->create_waiting_gift();
		Gift_Subscriptions::activate( $gift );
		$this->assertTrue( Gift_Group_Subscriptions::is_handed_over( $gift ) );

		do_action( 'woocommerce_process_shop_order_meta', $waiting->get_id(), $waiting );
		do_action( 'woocommerce_process_shop_order_meta', $gift->get_id(), $gift );

		$this->assertSame( [ $waiting->get_id() ], WCSG_Admin::$saved );
		$this->assertSame( (string) $this->recipient_id, (string) $gift->get_meta( '_recipient_user' ) );
		$this->assertSame( $this->recipient_id, WCS_Gifting::get_recipient_user( $gift ) );
	}

	/**
	 * Making the recipient the owner of a group gift that wasn't handed over hands it to
	 * them, rather than leaving the giver in the group.
	 */
	public function test_changing_the_owner_to_the_recipient_hands_the_gift_over() {
		$gift = $this->create_waiting_gift();
		WCS_Gifting::$recipients[ $gift->get_id() ] = PHP_INT_MAX;
		Gift_Subscriptions::activate( $gift );
		WCS_Gifting::$recipients[ $gift->get_id() ] = $this->recipient_id;

		$this->assertTrue( Group_Subscription::change_owner( $gift, $this->recipient_id ) );
		Group_Subscription::reset_cache();

		$this->assertTrue( Gift_Group_Subscriptions::is_handed_over( $gift ) );
		$this->assertSame( $this->recipient_id, (int) $gift->get_customer_id() );
		$this->assertSame( $this->giver_id, Gift_Group_Subscriptions::get_giver_id( $gift ) );
		$this->assertFalse( (bool) Group_Subscription::user_is_member( $this->giver_id, $gift ), 'The giver takes no seat.' );
		$this->assertSame( [ $this->recipient_id ], Group_Subscription::get_managers( $gift ) );
		$this->assertTrue( \Newspack\My_Account_Subscriptions::hides_billing( $gift, $this->recipient_id ) );
	}

	/**
	 * A group gift that wasn't handed over can't go to anyone but its recipient.
	 */
	public function test_changing_the_owner_to_someone_else_is_refused() {
		$gift = $this->create_waiting_gift();
		WCS_Gifting::$recipients[ $gift->get_id() ] = PHP_INT_MAX;
		Gift_Subscriptions::activate( $gift );
		WCS_Gifting::$recipients[ $gift->get_id() ] = $this->recipient_id;
		$someone_else = self::factory()->user->create();

		$result = Group_Subscription::change_owner( $gift, $someone_else );

		$this->assertWPError( $result );
		$this->assertFalse( Gift_Group_Subscriptions::is_handed_over( $gift ) );
		$this->assertSame( $this->giver_id, (int) $gift->get_customer_id() );
	}

	/**
	 * A group gift nobody has started can't change owner: the hand-over would record the
	 * new owner as its giver.
	 */
	public function test_changing_the_owner_of_an_unstarted_gift_is_refused() {
		$gift         = $this->create_waiting_gift();
		$someone_else = self::factory()->user->create();

		$this->assertWPError( Group_Subscription::change_owner( $gift, $someone_else ) );
		$this->assertSame( $this->giver_id, (int) $gift->get_customer_id() );
	}

	/**
	 * A group gift handed to its recipient can't change owner again: the gift would stay
	 * the previous recipient's, and the new owner would get no access from it.
	 */
	public function test_changing_the_owner_of_a_handed_over_gift_is_refused() {
		$gift = $this->create_waiting_gift();
		WCS_Gifting::$recipients[ $gift->get_id() ] = PHP_INT_MAX;
		Gift_Subscriptions::activate( $gift );
		WCS_Gifting::$recipients[ $gift->get_id() ] = $this->recipient_id;
		$this->assertTrue( Group_Subscription::change_owner( $gift, $this->recipient_id ) );
		$someone_else = self::factory()->user->create();

		$this->assertWPError( Group_Subscription::change_owner( $gift, $someone_else ) );
		$this->assertSame( $this->recipient_id, (int) $gift->get_customer_id() );
		$this->assertSame( [ $this->recipient_id ], Group_Subscription::get_managers( $gift ) );
	}

	/**
	 * The hand-over action isn't offered for a gift of a plan for one reader.
	 */
	public function test_hand_over_action_is_only_for_group_gifts() {
		$gift = $this->create_waiting_gift( false );

		Gift_Subscriptions::activate( $gift );

		$this->assertSame( [], apply_filters( 'woocommerce_order_actions', [], $gift ) );
	}

	/**
	 * A gift of a plan for one reader keeps its giver as its customer.
	 */
	public function test_gift_for_one_reader_is_not_handed_over() {
		$gift = $this->create_waiting_gift( false );

		Gift_Subscriptions::activate( $gift );

		$this->assertFalse( Gift_Group_Subscriptions::is_handed_over( $gift ) );
		$this->assertSame( $this->giver_id, (int) $gift->get_customer_id() );
		$fallback = 'https://example.com/my-account/subscriptions';
		$this->assertSame( $fallback, Gift_Group_Subscriptions::get_started_url( $gift, $fallback ) );
	}

	/**
	 * Once started, the recipient lands on the group page.
	 */
	public function test_recipient_lands_on_the_group_page() {
		$gift = $this->create_waiting_gift();

		Gift_Subscriptions::activate( $gift );

		$this->assertSame( Group_Subscription_MyAccount::get_group_url( $gift ), Gift_Group_Subscriptions::get_started_url( $gift, 'https://example.com/my-account/subscriptions' ) );
	}

	/**
	 * The dialogs that start a group gift say how many people the recipient can invite.
	 */
	public function test_start_text_counts_the_seats_to_share() {
		$this->assertSame( 'You can invite up to 3 people to join your group.', Gift_Group_Subscriptions::get_start_text( $this->create_waiting_gift() ) );
		$this->assertSame( '', Gift_Group_Subscriptions::get_start_text( $this->create_waiting_gift( false ) ) );
	}

	/**
	 * The ending email tells the recipient of a group gift that the people they added
	 * lose access too, in the site's word for a group, and reads as before for any other gift.
	 */
	public function test_ending_email_mentions_the_group_only_for_a_group_gift() {
		$messages = [];
		$keep     = function ( $args ) use ( &$messages ) {
			$messages[] = $args['message'];
			return $args;
		};
		add_filter( 'wp_mail', $keep, 99 );

		foreach ( [ true, false ] as $group ) {
			$gift = $this->create_waiting_gift( $group );
			$gift->update_meta_data( Gift_Subscriptions::META_OPENED, time() - DAY_IN_SECONDS );
			$gift->set_status( 'active' );
			$gift->update_dates( [ 'end' => gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS ) ] );
			$this->assertTrue( Gift_Subscriptions::send_ending_email( $gift->get_id() ) );
		}
		remove_filter( 'wp_mail', $keep, 99 );

		$this->assertCount( 2, $messages );
		$this->assertStringContainsString( 'Anyone you’ve added to your group will lose access then, too.', $messages[0] );
		$this->assertStringNotContainsString( '*GROUP_LABEL*', $messages[0] );
		$this->assertStringNotContainsString( 'will lose access then, too.', $messages[1] );
		$this->assertStringContainsString( 'Subscribe to keep reading', $messages[1] );
	}

	/**
	 * A group gift's page shows its size to the giver and its usage to the recipient, and the link
	 * to the group page only to the recipient once the gift is started.
	 */
	public function test_group_gift_page_shows_group_details_by_viewer() {
		update_option( Gift_Subscriptions::ENABLE_OPTION, 'yes' );
		$gift = $this->create_waiting_gift();
		$page = function ( int $user_id ) use ( $gift ): string {
			wp_set_current_user( $user_id );
			Group_Subscription::reset_cache();
			ob_start();
			load_template( NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/gift-subscription.php', false, [ 'subscription' => $gift ] );
			return (string) ob_get_clean();
		};
		$group_url = Group_Subscription_MyAccount::get_group_url( $gift );

		$giver = $page( $this->giver_id );
		$this->assertStringContainsString( '4 seats', $giver );
		$this->assertStringNotContainsString( 'seats used', $giver, 'The giver sees the plan’s size, not its usage.' );
		$this->assertStringNotContainsString( $group_url, $giver );

		$before = $page( $this->recipient_id );
		$this->assertStringContainsString( '1 of 4 seats used', $before );
		$this->assertStringNotContainsString( $group_url, $before );

		Gift_Subscriptions::activate( $gift );
		$after = $page( $this->recipient_id );
		$this->assertStringContainsString( 'of 4 seats used', $after );
		$this->assertStringContainsString( $group_url, $after );
		$this->assertStringNotContainsString( '<bdi>', $after, 'An unnamed group doesn’t repeat the plan’s name.' );
		$gift->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'name', 'The Okafors' );
		$this->assertStringContainsString( '<bdi>The Okafors</bdi>', $page( $this->recipient_id ) );
		$this->assertStringNotContainsString( $group_url, $page( $this->giver_id ), 'The giver doesn’t manage the group.' );

		$plain = $this->create_waiting_gift( false );
		ob_start();
		load_template( NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/gift-subscription.php', false, [ 'subscription' => $plain ] );
		$this->assertStringNotContainsString( 'seats used', (string) ob_get_clean() );
		wp_set_current_user( 0 );
	}
}
