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
		delete_option( Gift_Subscriptions::DEFAULT_OPTION );
		Group_Subscription::reset_cache();
		Gift_Subscriptions::flush_cache();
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
				'parent_order'            => $order,
				'parent_id'               => $order->get_id(),
				'items'                   => [ new WC_Order_Item_Product( [ 'product_id' => self::SINGLE ] ) ],
				'meta'                    => $meta,
			]
		);
		WCS_Gifting::$recipients[ $gift->get_id() ] = $this->recipient_id;
		Gift_Subscriptions::flush_cache();
		return $gift;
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
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
		update_option( Gift_Subscriptions::DEFAULT_OPTION, 'enabled' );

		$this->assertTrue( Gift_Group_Subscriptions::is_available() );
		$this->assertTrue( Gift_Subscriptions::is_giftable_product( self::FIXED ) );
		$this->assertFalse( Gift_Subscriptions::is_giftable_product( self::PER_SEAT ) );
	}

	/**
	 * A group plan with a free trial can be given, and the gift in the cart drops the
	 * trial.
	 */
	public function test_group_plan_with_a_trial_is_given_without_its_trial() {
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
		update_option( Gift_Subscriptions::DEFAULT_OPTION, 'enabled' );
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

		$gift = Gift_Subscriptions::drop_gift_trial(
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
		$this->assertTrue( user_can( $this->giver_id, 'view_order', $gift->get_id() ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's own capability.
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
	 * The ending email tells the recipient of a group gift that the people they invited
	 * lose access too, and reads as before for any other gift.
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
		$this->assertStringContainsString( 'will lose access then, too.', $messages[0] );
		$this->assertStringNotContainsString( 'will lose access then, too.', $messages[1] );
		$this->assertStringContainsString( 'Subscribe to keep reading', $messages[1] );
	}

	/**
	 * A group gift's page shows its seats to the giver and to the recipient, and the link
	 * to the group page only to the recipient once the gift is started.
	 */
	public function test_group_gift_page_shows_group_details_by_viewer() {
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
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
		$this->assertStringContainsString( '1 of 4 seats used', $giver );
		$this->assertStringNotContainsString( $group_url, $giver );

		$before = $page( $this->recipient_id );
		$this->assertStringContainsString( '1 of 4 seats used', $before );
		$this->assertStringNotContainsString( $group_url, $before );

		Gift_Subscriptions::activate( $gift );
		$after = $page( $this->recipient_id );
		$this->assertStringContainsString( 'of 4 seats used', $after );
		$this->assertStringContainsString( $group_url, $after );
		$this->assertStringNotContainsString( $group_url, $page( $this->giver_id ), 'The giver doesn’t manage the group.' );

		$plain = $this->create_waiting_gift( false );
		ob_start();
		load_template( NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/gift-subscription.php', false, [ 'subscription' => $plain ] );
		$this->assertStringNotContainsString( 'seats used', (string) ob_get_clean() );
		wp_set_current_user( 0 );
	}

	/**
	 * When the gift ends, its members lose the group, as when any group ends.
	 */
	public function test_members_lose_the_group_when_the_gift_ends() {
		$gift      = $this->create_waiting_gift();
		$member_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		Gift_Subscriptions::activate( $gift );
		add_user_meta( $member_id, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $gift->get_id() );
		Group_Subscription::reset_cache();

		$this->assertSame( [ $gift->get_id() ], Group_Subscription::get_group_ids_for_user( $member_id ) );

		$gift->set_status( 'expired' );
		Group_Subscription::reset_cache();

		$this->assertSame( [], Group_Subscription::get_group_ids_for_user( $member_id ) );
	}
}
