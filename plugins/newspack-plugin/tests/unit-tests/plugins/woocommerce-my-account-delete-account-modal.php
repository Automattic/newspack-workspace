<?php
/**
 * Tests for the My Account delete-account modal.
 *
 * @package Newspack\Tests
 */

use Newspack\Active_Subscriptions_Reader_Data;
use Newspack\Group_Subscription;
use Newspack\Group_Subscription_Settings;
use Newspack\My_Account_Donations;
use Newspack\My_Account_UI_V1;
use Newspack\Reader_Activation;
use Newspack\Reader_Data;
use Newspack\WooCommerce_Products;

/**
 * Test what the delete-account modal tells a reader about their donations and
 * the subscriptions they pay for.
 *
 * @group My_Account_Delete_Account_Modal
 */
class Newspack_Test_My_Account_Delete_Account_Modal extends WP_UnitTestCase {

	/**
	 * The signed-in reader.
	 *
	 * @var int
	 */
	private $reader_id;

	/**
	 * Load the WooCommerce Subscriptions mocks the subscription tests build from.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__, 2 ) . '/mocks/wc-mocks.php';
		require_once dirname( __DIR__, 2 ) . '/mocks/wcs-gifting-mock.php';
		require_once dirname( __DIR__, 2 ) . '/mocks/wc-account-menu-items.php';
	}

	/**
	 * Sign in a reader for each test, with no subscriptions in the mock store.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $orders_database;
		$subscriptions_database   = [];
		$orders_database          = [];
		\WCS_Gifting::$recipients = [];
		Group_Subscription::reset_cache();
		My_Account_Donations::reset_cache();
		$this->reader_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		update_user_meta( $this->reader_id, Reader_Activation::READER, true );
		wp_set_current_user( $this->reader_id );
	}

	/**
	 * Sign the reader out and empty the mock subscription store and the gifting
	 * stub's recipient map, which is static and shared across test classes.
	 */
	public function tear_down() {
		global $subscriptions_database, $orders_database;
		$subscriptions_database   = [];
		$orders_database          = [];
		\WCS_Gifting::$recipients = [];
		Group_Subscription::reset_cache();
		My_Account_Donations::reset_cache();
		remove_all_filters( 'newspack_test_wc_account_menu_items' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * The modal markup as the signed-in reader sees it.
	 *
	 * @return string Modal markup.
	 */
	private function render_delete_account_modal() {
		ob_start();
		My_Account_UI_V1::delete_account_modal();
		return ob_get_clean();
	}

	/**
	 * Create an active subscription with one line item, because the reader data
	 * item reads its products from the line items.
	 *
	 * @param int    $customer_id Who pays for it.
	 * @param string $status      Subscription status.
	 *
	 * @return \WC_Subscription
	 */
	private function create_subscription( int $customer_id, string $status = 'active' ) {
		return \wcs_create_subscription(
			[
				'customer_id' => $customer_id,
				'status'      => $status,
				'products'    => [ 101 ],
				'items'       => [ new \WC_Order_Item_Product( [ 'product_id' => 101 ] ) ],
			]
		);
	}

	/**
	 * A former donor has no recurring donation left, so the modal no longer warns
	 * about cancelling one.
	 */
	public function test_former_donor_is_not_warned_about_recurring_payments() {
		Reader_Data::set_is_donor( time(), [ 'user_id' => $this->reader_id ] );
		$donor_modal = $this->render_delete_account_modal();
		$this->assertStringNotContainsString( 'recurring payments will be canceled', $donor_modal );

		Reader_Data::set_is_former_donor( time(), [ 'user_id' => $this->reader_id ] );
		$former_donor_modal = $this->render_delete_account_modal();
		$this->assertStringNotContainsString( 'recurring payments will be canceled', $former_donor_modal );
		$this->assertStringNotContainsString( 'Manage subscriptions', $former_donor_modal );
	}

	/**
	 * A successful request closes the modal and shows a snackbar naming the email address.
	 */
	public function test_request_shows_a_snackbar_naming_the_email() {
		$modal = $this->render_delete_account_modal();
		$email = get_userdata( $this->reader_id )->user_email;

		$this->assertStringContainsString( 'data-fetch="{', $modal );
		$this->assertStringContainsString( esc_attr( wp_json_encode( 'Check ' . $email . ' for a link to delete your account.' ) ), $modal );
	}

	/**
	 * The modal says the button emails a link, since the snackbar hides itself.
	 */
	public function test_modal_explains_that_a_link_is_emailed() {
		$this->assertStringContainsString( 'email you a link', $this->render_delete_account_modal() );
	}

	/**
	 * The request only sends an email, so Delete account takes the outline red after
	 * Cancel and nothing claims focus over the alternatives.
	 */
	public function test_request_leads_with_cancel_and_outline_delete() {
		$modal = $this->render_delete_account_modal();

		$this->assertStringNotContainsString( 'data-autofocus', $modal );
		$this->assertStringContainsString( 'newspack-ui__button--destructive newspack-ui__button--outline', $modal );
		$this->assertLessThan( strpos( $modal, '<span>Delete account</span>' ), strpos( $modal, '<span>Cancel</span>' ) );
	}

	/**
	 * The modal lays its actions out in a row when it is medium and stacks them when
	 * it is small.
	 */
	public function test_actions_follow_the_modal_size() {
		Reader_Data::set_is_donor( time(), [ 'user_id' => $this->reader_id ] );
		$modal = $this->render_delete_account_modal();
		$this->assertStringContainsString( 'newspack-ui__modal--medium', $modal );
		$this->assertStringContainsString( 'newspack-ui__stack--justify-end', $modal );

		Reader_Data::set_is_former_donor( time(), [ 'user_id' => $this->reader_id ] );
		$modal = $this->render_delete_account_modal();
		$this->assertStringContainsString( 'newspack-ui__modal--small', $modal );
		$this->assertStringNotContainsString( 'newspack-ui__stack--justify-end', $modal );
	}

	/**
	 * A reader who bought a gift pays for it but doesn't hold it, which leaves
	 * their `active_subscriptions` item empty. Deleting their account doesn't
	 * cancel the gift, so they are not warned about recurring payments, matching
	 * the Delete account row.
	 */
	public function test_gift_buyer_is_not_warned_about_recurring_payments() {
		$recipient_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$gift         = $this->create_subscription( $this->reader_id );
		\WCS_Gifting::$recipients[ $gift->get_id() ] = $recipient_id;
		add_filter(
			'wcs_get_users_subscriptions',
			function ( $subscriptions, $user_id ) use ( $gift, $recipient_id ) {
				if ( (int) $user_id === $recipient_id ) {
					$subscriptions[ $gift->get_id() ] = $gift;
				}
				return $subscriptions;
			},
			10,
			2
		);
		Active_Subscriptions_Reader_Data::refresh( $this->reader_id );
		$this->assertSame( [], Reader_Data::get_active_subscriptions( $this->reader_id ), 'The buyer does not hold the gift.' );

		$modal = $this->render_delete_account_modal();

		$this->assertStringNotContainsString( 'recurring payments will be canceled', $modal );
		$this->assertStringNotContainsString( 'Manage subscriptions', $modal );
	}

	/**
	 * A gift's recipient holds its product, so their `active_subscriptions` item is
	 * not empty, but the buyer pays for it. The recipient has no recurring payment
	 * to warn about or manage, so the warning can't come from the item.
	 */
	public function test_gift_recipient_is_not_warned_about_recurring_payments() {
		$buyer_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$gift     = $this->create_subscription( $buyer_id );
		\WCS_Gifting::$recipients[ $gift->get_id() ] = $this->reader_id;
		add_filter(
			'wcs_get_users_subscriptions',
			function ( $subscriptions, $user_id ) use ( $gift ) {
				if ( (int) $user_id === $this->reader_id ) {
					$subscriptions[ $gift->get_id() ] = $gift;
				}
				return $subscriptions;
			},
			10,
			2
		);
		Active_Subscriptions_Reader_Data::refresh( $this->reader_id );
		$this->assertSame( [ 101 ], Reader_Data::get_active_subscriptions( $this->reader_id ), 'The recipient holds the gift product.' );

		$modal = $this->render_delete_account_modal();

		$this->assertStringNotContainsString( 'recurring payments will be canceled', $modal );
		$this->assertStringNotContainsString( 'Manage subscriptions', $modal );
	}

	/**
	 * A member of a group subscription uses the owner's subscription and pays for
	 * nothing, so there is no recurring payment to warn about or manage.
	 */
	public function test_group_member_is_not_warned_about_recurring_payments() {
		$owner_id     = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$subscription = $this->create_subscription( $owner_id );
		$subscription->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		add_user_meta( $this->reader_id, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $subscription->get_id() );
		Group_Subscription::reset_cache();
		Reader_Activation::set_reader_verified( $this->reader_id );
		Active_Subscriptions_Reader_Data::refresh( $this->reader_id );
		$this->assertSame( [ 101 ], Reader_Data::get_active_subscriptions( $this->reader_id ), 'The member holds the group product.' );

		$modal = $this->render_delete_account_modal();

		$this->assertStringNotContainsString( 'recurring payments will be canceled', $modal );
		$this->assertStringNotContainsString( 'Manage subscriptions', $modal );
	}

	/**
	 * Show the Donations page in the stubbed account menu.
	 */
	private function show_donations_in_menu() {
		add_filter(
			'newspack_test_wc_account_menu_items',
			function ( $items ) {
				return $items + [ My_Account_Donations::ENDPOINT => 'Donations' ];
			}
		);
	}

	/**
	 * Create a donation product.
	 *
	 * @param int $product_id Product ID.
	 */
	private function create_donation_product( int $product_id ) {
		wc_create_mock_product( [ 'id' => $product_id ] );
		update_post_meta( $product_id, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
	}

	/**
	 * A reader whose only subscriptions are recurring donations is pointed at the
	 * Donations page. One who also has another subscription, whatever its status,
	 * is pointed at both pages, since Subscriptions no longer lists donations.
	 */
	public function test_recurring_donor_is_pointed_at_donations() {
		$this->create_donation_product( 9201 );
		\wcs_create_subscription(
			[
				'customer_id' => $this->reader_id,
				'status'      => 'active',
				'items'       => [ new \WC_Order_Item_Product( [ 'product_id' => 9201 ] ) ],
			]
		);
		Reader_Data::set_is_donor( time(), [ 'user_id' => $this->reader_id ] );
		$this->show_donations_in_menu();

		$donor_modal = $this->render_delete_account_modal();
		My_Account_Donations::reset_cache();
		$this->create_subscription( $this->reader_id, 'expired' );
		$mixed_modal = $this->render_delete_account_modal();

		$this->assertStringContainsString( 'Manage donations', $donor_modal );
		$this->assertStringNotContainsString( 'Manage subscriptions', $donor_modal );
		$this->assertStringContainsString( 'recurring payments will be canceled', $donor_modal );
		$this->assertStringContainsString( 'Manage subscriptions', $mixed_modal );
		$this->assertStringContainsString( 'Manage donations', $mixed_modal );
	}

	/**
	 * A reader whose donations were all one-off has no recurring donation to cancel,
	 * so the modal offers no Donations row.
	 */
	public function test_one_off_donor_is_not_pointed_at_donations() {
		$this->create_donation_product( 9202 );
		new \WC_Order(
			[
				'customer_id' => $this->reader_id,
				'status'      => 'completed',
				'total'       => 10,
				'items'       => [ new \WC_Order_Item_Product( [ 'product_id' => 9202 ] ) ],
			]
		);
		Reader_Data::set_is_donor( time(), [ 'user_id' => $this->reader_id ] );
		$this->show_donations_in_menu();

		$modal = $this->render_delete_account_modal();

		$this->assertTrue( My_Account_Donations::user_has_donations( $this->reader_id ) );
		$this->assertStringNotContainsString( 'recurring payments will be canceled', $modal );
		$this->assertStringNotContainsString( 'Manage donations', $modal );
		$this->assertStringNotContainsString( 'cancel recurring donations', $modal );
		$this->assertStringNotContainsString( 'Manage subscriptions', $modal );
	}

	/**
	 * A reader with an active subscription of their own is warned, and stops being
	 * warned once it is cancelled.
	 */
	public function test_subscriber_is_warned_until_their_subscription_is_cancelled() {
		$subscription = $this->create_subscription( $this->reader_id );
		$modal        = $this->render_delete_account_modal();
		$this->assertStringContainsString( 'recurring payments will be canceled', $modal );
		$this->assertStringContainsString( 'Manage subscriptions', $modal );

		$subscription->update_status( 'cancelled' );
		$modal = $this->render_delete_account_modal();
		$this->assertStringNotContainsString( 'recurring payments will be canceled', $modal );
		$this->assertStringNotContainsString( 'Manage subscriptions', $modal );
	}

	/**
	 * A subscription on hold after a failed payment still bills the reader once
	 * the payment goes through, so deleting cancels it and the reader is warned.
	 */
	public function test_on_hold_subscriber_is_warned_about_recurring_payments() {
		$this->create_subscription( $this->reader_id, 'on-hold' );
		$modal = $this->render_delete_account_modal();

		$this->assertStringContainsString( 'recurring payments will be canceled', $modal );
		$this->assertStringContainsString( 'Manage subscriptions', $modal );
	}
}
