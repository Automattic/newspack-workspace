<?php
/**
 * Tests for the Subscribers wizard account fixes (NPPD-2796).
 *
 * A reader whose subscription is on an account with an older email signs in
 * with the email they remember and gets a new, empty account. The fixes either
 * move that email onto the subscription account, deleting the empty account,
 * or move the subscription. Both act on other people's accounts, so the tests
 * pin the guards: which accounts count as empty, and which subscriptions may move.
 *
 * @package Newspack\Tests
 */

use Newspack\Group_Subscription;
use Newspack\Group_Subscription_Settings;
use Newspack\Guest_Contributor_Role;
use Newspack\Reader_Activation\Integrations;
use Newspack\Subscribers_Accounts;

/**
 * The account-fix routes under /wizard/newspack-subscribers/.
 *
 * @group WooCommerce_Subscriptions_Integration
 * @group subscribers-wizard
 */
class Test_Subscribers_Wizard_Accounts_Endpoints extends WP_UnitTestCase {

	const BASE = '/newspack/v1/wizard/newspack-subscribers';

	/**
	 * The mock product store as it was before the test, restored after it.
	 *
	 * @var array
	 */
	private $products_before = [];

	/**
	 * The integrations the test registered, disabled after it.
	 *
	 * @var string[]
	 */
	private $integration_ids = [];

	/**
	 * Include the WC mocks and turn on the feature flag before the class boots.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__, 3 ) . '/mocks/wc-mocks.php';
		require_once dirname( __DIR__, 3 ) . '/mocks/payment-tokens-mocks.php';
		require_once dirname( __DIR__, 3 ) . '/mocks/wcs-gifting-mock.php';
		require_once dirname( __DIR__, 2 ) . '/integrations/class-failing-sample-integration.php';
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
	}

	/**
	 * Reset the mock stores, log in as an admin and register the routes.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $orders_database, $products_database;
		$subscriptions_database     = [];
		$orders_database            = [];
		$this->products_before      = (array) $products_database;
		\WC_Payment_Tokens::$tokens = [];
		\WCS_Gifting::$recipients   = [];
		wp_set_current_user( $this->factory()->user->create( [ 'role' => 'administrator' ] ) );
		do_action( 'rest_api_init' );
	}

	/**
	 * Reset the mock stores.
	 */
	public function tear_down() {
		global $subscriptions_database, $orders_database, $products_database;
		$subscriptions_database     = [];
		$orders_database            = [];
		$products_database          = $this->products_before;
		\WC_Payment_Tokens::$tokens = [];
		\WCS_Gifting::$recipients   = [];
		array_map( [ Integrations::class, 'disable' ], $this->integration_ids );
		$this->integration_ids = [];
		parent::tear_down();
	}

	/**
	 * Create a reader account.
	 *
	 * @param string $email The account email.
	 * @param array  $args  Extra user fields.
	 * @return int User ID.
	 */
	private function reader( $email, $args = [] ) {
		return $this->factory()->user->create(
			array_merge(
				[
					'role'       => 'subscriber',
					'user_email' => $email,
				],
				$args 
			) 
		);
	}

	/**
	 * Create an active subscription for a customer.
	 *
	 * @param int   $customer_id The customer's user ID.
	 * @param array $data        Extra subscription data.
	 * @return WC_Subscription
	 */
	private function subscription( $customer_id, $data = [] ) {
		return wcs_create_subscription(
			array_merge(
				[
					'customer_id'      => $customer_id,
					'status'           => 'active',
					'billing_email'    => get_userdata( $customer_id )->user_email,
					'billing_period'   => 'month',
					'billing_interval' => 1,
				],
				$data
			)
		);
	}

	/**
	 * Create an active subscription to a "Digital Monthly" product for a customer.
	 *
	 * @param int $customer_id The customer's user ID.
	 * @return WC_Subscription
	 */
	private function subscription_to_digital_monthly( $customer_id ) {
		global $products_database;
		$products_database[9101] = new \WC_Product(
			[
				'id'   => 9101,
				'name' => 'Digital Monthly',
				'type' => 'subscription',
			]
		);
		return $this->subscription( $customer_id, [ 'items' => [ new \WC_Order_Item_Product( [ 'product_id' => 9101 ] ) ] ] );
	}

	/**
	 * Send a request to one of the routes.
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Path under the wizard base.
	 * @param array  $params Request parameters.
	 * @return WP_REST_Response
	 */
	private function call( $method, $path, $params = [] ) {
		$request = new WP_REST_Request( $method, self::BASE . $path );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The check tells the dialog which confirmation to show: a free email, an
	 * empty account it would delete, or an account with history, which offers
	 * the reader's movable subscriptions instead. A gift the reader paid for
	 * can't move, so it is not offered.
	 */
	public function test_email_check_classifies_the_account_holding_the_email() {
		$subscriber = $this->reader( 'old@example.test' );
		$this->subscription( $subscriber );
		$gift = $this->subscription( $subscriber );
		\WCS_Gifting::$recipients[ $gift->get_id() ] = $this->reader( 'friend@example.test' );

		$this->assertSame( 'unused', $this->call( 'GET', "/subscribers/$subscriber/email-check", [ 'email' => 'new@example.test' ] )->get_data()['state'] );

		$empty = $this->reader( 'empty@example.test' );
		$check = $this->call( 'GET', "/subscribers/$subscriber/email-check", [ 'email' => 'empty@example.test' ] )->get_data();
		$this->assertSame( 'empty', $check['state'] );
		$this->assertSame( $empty, $check['account']['id'] );

		$with_card = $this->reader( 'card@example.test' );
		$card      = new \WC_Payment_Token_CC();
		$card->set_token( 'tok_saved' );
		$card->set_user_id( $with_card );
		$card->save();
		$check = $this->call( 'GET', "/subscribers/$subscriber/email-check", [ 'email' => 'card@example.test' ] )->get_data();
		$this->assertSame( 'has-history', $check['state'] );
		$this->assertCount( 1, $check['movableSubscriptions'], 'The gift is not offered.' );
	}

	/**
	 * The dialog shows the reader who keeps the email beside the account that
	 * holds it, so the check describes both: what each has, and the card the
	 * reader pays with (the default one when there are several).
	 */
	public function test_email_check_describes_the_reader_and_their_saved_card() {
		$subscriber = $this->reader( 'kept@example.test' );
		$this->subscription_to_digital_monthly( $subscriber );
		$other = new \WC_Payment_Token_CC( 'mastercard', '4444', 'tok_other', $subscriber, 'stripe' );
		$other->save();
		$default = new \WC_Payment_Token_CC( 'visa', '4242', 'tok_default', $subscriber, 'stripe' );
		$default->set_default( true );
		$default->save();
		$empty = $this->reader( 'stray@example.test' );

		$check = $this->call( 'GET', "/subscribers/$subscriber/email-check", [ 'email' => 'stray@example.test' ] )->get_data();

		$this->assertSame( $subscriber, $check['reader']['id'] );
		$this->assertSame( 1, $check['reader']['subscriptions'] );
		$this->assertSame(
			[
				'brand' => 'visa',
				'last4' => '4242',
			],
			$check['reader']['card']
		);
		$this->assertSame( $empty, $check['account']['id'] );
		$this->assertNull( $check['account']['card'] );
		$this->assertSame( 'Digital Monthly', $check['reader']['plan'] );
	}

	/**
	 * The Change email field says which subscriptions' billing email follows the
	 * reader's: the ones they pay for, by plan name, and none on an empty account.
	 * A gift they received keeps the buyer's billing email, so it isn't named.
	 */
	public function test_billing_plans_name_the_subscriptions_the_reader_pays_for() {
		$subscriber = $this->reader( 'pays@example.test' );
		$this->subscription_to_digital_monthly( $subscriber );
		$empty = $this->reader( 'pays.nothing@example.test' );

		$this->assertSame( [ 'Digital Monthly' ], Subscribers_Accounts::billing_plans( get_userdata( $subscriber ) ) );
		$this->assertSame( [], Subscribers_Accounts::billing_plans( get_userdata( $empty ) ) );

		$buyer    = $this->reader( 'gives@example.test' );
		$received = $this->subscription_to_digital_monthly( $buyer );
		\WCS_Gifting::$recipients[ $received->get_id() ] = $empty;
		add_filter(
			'wcs_get_users_subscriptions',
			static function ( $subscriptions, $user_id ) {
				foreach ( \WCS_Gifting::$recipients as $subscription_id => $recipient_id ) {
					if ( $recipient_id === $user_id ) {
						$subscriptions[ $subscription_id ] = wcs_get_subscription( $subscription_id );
					}
				}
				return $subscriptions;
			},
			10,
			2
		);
		$this->assertArrayHasKey( $received->get_id(), wcs_get_users_subscriptions( $empty ) );
		$this->assertSame( [], Subscribers_Accounts::billing_plans( get_userdata( $empty ) ) );
	}

	/**
	 * A refusal that isn't about the admin's permission, such as deleting on a
	 * multisite network, keeps its own message and is reported as unavailable,
	 * so the dialogs don't send the admin to an administrator who can't help.
	 */
	public function test_delete_refusal_summary_reports_an_unavailable_deletion() {
		// Only is_multisite() reaches the 'unavailable' branch, and the single-site suite can't switch it on.
		$summarize = new \ReflectionMethod( Subscribers_Accounts::class, 'summarize_delete_refusal' );
		$message = 'Deleting an account is not available on a multisite network. Delete the empty account from the network admin first.';

		$this->assertSame(
			[
				'reason'  => 'unavailable',
				'message' => $message,
			],
			$summarize->invoke( null, new \WP_Error( 'newspack_subscribers_multisite_delete', $message ) )
		);
		$this->assertNull( $summarize->invoke( null, null ) );
	}

	/**
	 * An empty account's profile tells an admin who may not delete users that
	 * merging needs an administrator, rather than that it can't be done here, and
	 * leaves out the Change email details for a reader they can't edit.
	 */
	public function test_profile_of_an_empty_account_says_merging_needs_permission() {
		$empty   = $this->reader( 'stray.profile@example.test' );
		$manager = $this->factory()->user->create( [ 'role' => 'subscriber' ] );
		get_userdata( $manager )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $manager );

		$profile = $this->call( 'GET', "/subscribers/$empty" )->get_data();

		$this->assertTrue( $profile['isEmptyAccount'] );
		$this->assertFalse( $profile['canMerge'] );
		$this->assertSame( 'permission', $profile['mergeRefusalReason'] );
		$this->assertFalse( $profile['canChangeEmail'] );
		$this->assertArrayNotHasKey( 'billingPlans', $profile );
	}

	/**
	 * A reader with an order the profile doesn't list, such as a one-off product,
	 * is not an empty account, so the profile doesn't say they paid for nothing.
	 */
	public function test_profile_of_a_reader_with_an_order_is_not_an_empty_account() {
		$buyer = $this->reader( 'order.buyer@example.test' );
		wc_create_order(
			[
				'customer_id' => $buyer,
				'status'      => 'completed',
			]
		);

		$profile = $this->call( 'GET', "/subscribers/$buyer" )->get_data();

		$this->assertFalse( $profile['isEmptyAccount'] );
		$this->assertSame( 'orders', $profile['historyReason'] );
		$this->assertArrayNotHasKey( 'canMerge', $profile );
	}

	/**
	 * A profile with history links to the reader's orders in WooCommerce, in
	 * the legacy posts storage these tests run on.
	 */
	public function test_profile_with_history_links_to_the_readers_orders() {
		$buyer = $this->reader( 'orders.link@example.test' );
		wc_create_order(
			[
				'customer_id' => $buyer,
				'status'      => 'completed',
			] 
		);
		wp_get_current_user()->add_cap( 'edit_shop_orders' );

		$profile = $this->call( 'GET', "/subscribers/$buyer" )->get_data();

		$this->assertSame( admin_url( "edit.php?post_type=shop_order&_customer_user=$buyer" ), $profile['ordersUrl'] );
	}

	/**
	 * Without the capability to edit orders, the profile has no orders link.
	 */
	public function test_profile_has_no_orders_link_without_the_capability() {
		$buyer = $this->reader( 'orders.nolink@example.test' );
		wc_create_order(
			[
				'customer_id' => $buyer,
				'status'      => 'completed',
			] 
		);
		$manager = $this->factory()->user->create( [ 'role' => 'subscriber' ] );
		get_userdata( $manager )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $manager );

		$profile = $this->call( 'GET', "/subscribers/$buyer" )->get_data();

		$this->assertFalse( $profile['isEmptyAccount'] );
		$this->assertArrayNotHasKey( 'ordersUrl', $profile );
	}

	/**
	 * A staff account is never empty, and the profile says it is staff.
	 */
	public function test_profile_of_a_staff_account_gives_staff_as_the_reason() {
		$editor = $this->factory()->user->create( [ 'role' => 'editor' ] );

		$profile = $this->call( 'GET', "/subscribers/$editor" )->get_data();

		$this->assertFalse( $profile['isEmptyAccount'] );
		$this->assertSame( 'staff', $profile['historyReason'] );
	}

	/**
	 * A reader with authored posts and nothing else gives posts as the reason.
	 */
	public function test_profile_of_a_reader_with_posts_gives_posts_as_the_reason() {
		$author = $this->reader( 'guest.author@example.test' );
		$this->factory()->post->create( [ 'post_author' => $author ] );

		$profile = $this->call( 'GET', "/subscribers/$author" )->get_data();

		$this->assertSame( 'posts', $profile['historyReason'] );
	}

	/**
	 * An empty account has no reason and no orders link.
	 */
	public function test_profile_of_an_empty_account_has_no_history_reason() {
		$empty = $this->reader( 'nothing.here@example.test' );

		$profile = $this->call( 'GET', "/subscribers/$empty" )->get_data();

		$this->assertTrue( $profile['isEmptyAccount'] );
		$this->assertArrayNotHasKey( 'historyReason', $profile );
		$this->assertArrayNotHasKey( 'ordersUrl', $profile );
	}

	/**
	 * The default fix: the empty account is deleted, and the subscription
	 * account takes its email, on the account and as the billing email of the
	 * subscriptions the reader pays for. A gift the reader received keeps the
	 * buyer's billing email.
	 */
	public function test_change_email_deletes_the_empty_account_and_moves_its_email() {
		$subscriber   = $this->reader( 'old@example.test' );
		$subscription = $this->subscription( $subscriber );
		$buyer        = $this->reader( 'buyer@example.test' );
		$received     = $this->subscription( $buyer );
		\WCS_Gifting::$recipients[ $received->get_id() ] = $subscriber;
		$empty = $this->reader( 'new@example.test' );
		// Like WooCommerce Subscriptions Gifting: a recipient's subscriptions include the gifts they received.
		$with_received_gifts = static function ( $subscriptions, $user_id ) {
			foreach ( \WCS_Gifting::$recipients as $subscription_id => $recipient_id ) {
				if ( $recipient_id === $user_id ) {
					$subscriptions[ $subscription_id ] = wcs_get_subscription( $subscription_id );
				}
			}
			return $subscriptions;
		};
		add_filter( 'wcs_get_users_subscriptions', $with_received_gifts, 10, 2 );
		// Record which data events are dispatched after every other filter had its say.
		$dispatched = [];
		$record     = static function ( $body, $action_name ) use ( &$dispatched ) {
			if ( ! is_wp_error( $body ) ) {
				$dispatched[] = $action_name;
			}
			return $body;
		};
		add_filter( 'newspack_data_events_dispatch_body', $record, PHP_INT_MAX, 2 );
		update_user_meta( $empty, \Newspack\Reader_Activation::READER, true );
		// Newspack Network deletes a reader on every site by email; ask it, as it does, during the deletion.
		$network_deletes = null;
		$ask_network     = static function ( $deleted_id, $reassign, $user ) use ( &$network_deletes ) {
			$network_deletes = apply_filters( 'newspack_network_process_user_deleted', true, $user->user_email );
		};
		add_action( 'delete_user', $ask_network, 10, 3 );
		// A verification link the reader requested from My Account earlier.
		update_user_meta( $subscriber, \Newspack\WooCommerce_My_Account::PENDING_EMAIL_CHANGE_META, 'typo@example.test' );

		$response = $this->call(
			'POST',
			"/subscribers/$subscriber/email",
			[
				'email'           => 'new@example.test',
				'replace_user_id' => $empty,
			]
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertFalse( get_userdata( $empty ) );
		$this->assertSame( 'new@example.test', get_userdata( $subscriber )->user_email );
		$this->assertSame( 'new@example.test', $subscription->get_billing_email() );
		$this->assertSame( 'buyer@example.test', $received->get_billing_email() );
		// The empty account's email is now the subscriber's, so the ESP must not delete or flag that contact.
		$this->assertContains( 'reader_deleted', $dispatched, 'The deletion itself is still reported.' );
		$this->assertNotContains( 'reader_delete_sync', $dispatched );
		$this->assertFalse( $network_deletes, 'The Network must not delete the reader who now holds the email on other sites.' );
		$this->assertSame( '', get_user_meta( $subscriber, \Newspack\WooCommerce_My_Account::PENDING_EMAIL_CHANGE_META, true ) );
		remove_action( 'delete_user', $ask_network, 10 );
		remove_filter( 'newspack_data_events_dispatch_body', $record, PHP_INT_MAX );
	}

	/**
	 * A payment link is emailed to the unpaid renewal order's billing email, so
	 * that order follows the new email. A paid order keeps the one it was placed with.
	 */
	public function test_change_email_updates_unpaid_renewals_only() {
		$subscriber   = $this->reader( 'lapsed@example.test' );
		$subscription = $this->subscription( $subscriber, [ 'status' => 'on-hold' ] );
		$renewal      = static fn( $status ) => new \WC_Order(
			[
				'customer_id'   => $subscriber,
				'status'        => $status,
				'total'         => 9,
				'billing_email' => 'lapsed@example.test',
			]
		);
		$unpaid       = $renewal( 'failed' );
		$paid         = $renewal( 'completed' );
		$subscription->data['related_orders']['renewal'] = [ $unpaid, $paid ];

		$response = $this->call( 'POST', "/subscribers/$subscriber/email", [ 'email' => 'current@example.test' ] );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'current@example.test', $unpaid->get_billing_email() );
		$this->assertSame( 'lapsed@example.test', $paid->get_billing_email() );
	}

	/**
	 * Register an active integration that answers every push the same way.
	 *
	 * @param string $id     The integration ID.
	 * @param string $name   The integration name.
	 * @param mixed  $answer What a push returns.
	 */
	private function integration( $id, $name, $answer ) {
		$integration         = new class( $id, $name ) extends Failing_Sample_Integration {
			/**
			 * What a push returns.
			 *
			 * @var mixed
			 */
			public $answer;

			/**
			 * Answer a push.
			 *
			 * @param array      $contact          The contact data.
			 * @param string     $context          The sync context.
			 * @param array|null $existing_contact Existing contact data.
			 * @return mixed
			 */
			public function push_contact_data( $contact, $context = '', $existing_contact = null ) {
				return $this->answer;
			}
		};
		$integration->answer = $answer;
		$this->assertTrue( Integrations::register( $integration ), 'An ID stays registered for the whole run, so each test needs its own.' );
		Integrations::enable( $id );
		$this->integration_ids[] = $id;
	}

	/**
	 * The email changes even when a newsletter service refuses the new one. The
	 * response names each service that failed, why, and whether Newspack tries
	 * again. A service that took the email but not every field did not fail.
	 */
	public function test_change_email_reports_each_service_that_was_not_updated() {
		add_filter( 'newspack_reader_activation_is_syncing_allowed', '__return_true' );
		$deals = 'Email address already exists in ActiveCampaign on contact 2, which has deals, so it was not merged into contact 1.';
		$this->integration( 'accounts_ok', 'Working', true );
		$this->integration( 'accounts_partial', 'Partial', [ 'unsynced_fields' => [ 'NP_Total' ] ] );
		$timeout = new WP_Error( 'save', 'The contact couldn&#039;t be saved.' );
		$timeout->add( 'timeout', 'The request timed out.' );
		$this->integration( 'accounts_timeout', 'Slow', $timeout );
		$this->integration( 'accounts_deals', 'ActiveCampaign', new WP_Error( 'duplicate', $deals ) );
		$subscriber = $this->reader( 'before@example.test' );

		$response = $this->call( 'POST', "/subscribers/$subscriber/email", [ 'email' => 'after@example.test' ] );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'after@example.test', get_userdata( $subscriber )->user_email );
		$this->assertSame(
			[
				[
					'service'   => 'Slow',
					'reason'    => "The contact couldn't be saved.; The request timed out.",
					'willRetry' => true,
				],
				[
					'service'   => 'ActiveCampaign',
					'reason'    => $deals,
					'willRetry' => false,
				],
			],
			$response->get_data()['contactSyncFailures']
		);
	}

	/**
	 * A retry is only promised when one was scheduled.
	 */
	public function test_change_email_promises_no_retry_that_was_not_scheduled() {
		add_filter( 'newspack_reader_activation_is_syncing_allowed', '__return_true' );
		add_filter( 'pre_as_schedule_single_action', '__return_zero' );
		$this->integration( 'accounts_unscheduled', 'Slow', new WP_Error( 'timeout', 'The request timed out.' ) );
		$subscriber = $this->reader( 'before@example.test' );

		$response = $this->call( 'POST', "/subscribers/$subscriber/email", [ 'email' => 'after@example.test' ] );

		$this->assertFalse( $response->get_data()['contactSyncFailures'][0]['willRetry'] );
	}

	/**
	 * A site with no newsletter service to update has nothing to warn about.
	 */
	public function test_change_email_reports_no_failure_without_a_service_to_update() {
		add_filter( 'newspack_reader_activation_is_syncing_allowed', '__return_true' );
		$subscriber = $this->reader( 'before@example.test' );

		$response = $this->call( 'POST', "/subscribers/$subscriber/email", [ 'email' => 'after@example.test' ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [], $response->get_data()['contactSyncFailures'] );
	}

	/**
	 * A site can filter a reader out of the sync, which must not fail the change.
	 */
	public function test_change_email_reports_no_failure_for_a_reader_left_out_of_the_sync() {
		add_filter( 'newspack_reader_activation_is_syncing_allowed', '__return_true' );
		add_filter( 'newspack_esp_sync_normalize_contact', '__return_false' );
		$this->integration( 'accounts_left_out', 'Working', true );
		$subscriber = $this->reader( 'before@example.test' );

		$response = $this->call( 'POST', "/subscribers/$subscriber/email", [ 'email' => 'after@example.test' ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [], $response->get_data()['contactSyncFailures'] );
	}

	/**
	 * Nothing is deleted unless the admin confirmed that very account, and the
	 * account is still empty: not staff, no orders, no subscriptions or group
	 * membership, no posts and no co-author credit.
	 *
	 * @dataProvider provide_accounts_that_must_not_be_deleted
	 *
	 * @param callable $make_holder Creates the account holding the email, and returns [ user ID, replace_user_id to send ].
	 * @param string   $code        The expected refusal.
	 */
	public function test_change_email_refuses_to_delete( $make_holder, $code ) {
		$subscriber             = $this->reader( 'old@example.test' );
		[ $holder, $confirmed ] = $make_holder( $this );

		$response = $this->call(
			'POST',
			"/subscribers/$subscriber/email",
			[
				'email'           => 'new@example.test',
				'replace_user_id' => $confirmed,
			]
		);

		$this->assertSame( $code, $response->get_data()['code'] );
		$this->assertInstanceOf( WP_User::class, get_userdata( $holder ) );
		$this->assertSame( 'old@example.test', get_userdata( $subscriber )->user_email );
	}

	/**
	 * The accounts the change must leave alone.
	 *
	 * @return array
	 */
	public function provide_accounts_that_must_not_be_deleted() {
		return [
			'not the confirmed account' => [
				static fn( $test ) => [
					$test->factory()->user->create(
						[
							'role'       => 'subscriber',
							'user_email' => 'new@example.test',
						] 
					),
					0,
				],
				'newspack_subscribers_email_in_use',
			],
			'staff'                     => [
				static function ( $test ) {
					$user_id = $test->factory()->user->create(
						[
							'role'       => 'editor',
							'user_email' => 'new@example.test',
						] 
					);
					return [ $user_id, $user_id ];
				},
				'newspack_subscribers_account_not_empty',
			],
			'has an order'              => [
				static function ( $test ) {
					global $orders_database;
					$user_id           = $test->factory()->user->create(
						[
							'role'       => 'subscriber',
							'user_email' => 'new@example.test',
						] 
					);
					$orders_database[] = new \WC_Order(
						[
							'id'          => 900,
							'customer_id' => $user_id,
							'status'      => 'completed',
						] 
					);
					return [ $user_id, $user_id ];
				},
				'newspack_subscribers_account_not_empty',
			],
			'authored a post'           => [
				static function ( $test ) {
					$author = $test->factory()->user->create(
						[
							'role'       => 'subscriber',
							'user_email' => 'new@example.test',
						]
					);
					$test->factory()->post->create(
						[
							'post_author' => $author,
							'post_status' => 'private',
						]
					);
					return [ $author, $author ];
				},
				'newspack_subscribers_account_not_empty',
			],
			// Co-Authors Plus credits live in a taxonomy, so no post names this reader as its author.
			'enabled as a co-author'    => [
				static function ( $test ) {
					$coauthor = $test->factory()->user->create(
						[
							'role'       => 'subscriber',
							'user_email' => 'new@example.test',
						]
					);
					get_userdata( $coauthor )->add_cap( Guest_Contributor_Role::ASSIGNABLE_TO_POSTS_CAPABILITY_NAME );
					return [ $coauthor, $coauthor ];
				},
				'newspack_subscribers_account_not_empty',
			],
			'is a group member'         => [
				static function ( $test ) {
					$member = $test->factory()->user->create(
						[
							'role'       => 'subscriber',
							'user_email' => 'new@example.test',
						]
					);
					add_user_meta( $member, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, 55 );
					return [ $member, $member ];
				},
				'newspack_subscribers_account_not_empty',
			],
			// In the order store only: WooCommerce Subscriptions caches each customer's
			// list, and a subscription imported straight into the database isn't on it.
			'has an uncached plan'      => [
				static function ( $test ) {
					global $orders_database;
					$imported          = $test->factory()->user->create(
						[
							'role'       => 'subscriber',
							'user_email' => 'new@example.test',
						]
					);
					$orders_database[] = new \WC_Subscription(
						[
							'id'          => 901,
							'customer_id' => $imported,
							'status'      => 'active',
						]
					);
					return [ $imported, $imported ];
				},
				'newspack_subscribers_account_not_empty',
			],
		];
	}

	/**
	 * A move changes the customer, and the billing email and name that receipts
	 * are sent and addressed to. The previous reader keeps the subscription's
	 * history but no longer holds it.
	 */
	public function test_move_subscription_changes_customer_and_billing_contact() {
		$from         = $this->reader( 'old@example.test' );
		$to           = $this->reader(
			'other@example.test',
			[
				'first_name' => 'Robin',
				'last_name'  => 'Reader',
			]
		);
		$subscription = $this->subscription( $from, [ 'billing_first_name' => 'Casey' ] );

		$response = $this->call(
			'POST',
			'/subscriptions/' . $subscription->get_id() . '/move',
			[
				'customer_id' => $from,
				'to_user_id'  => $to,
			] 
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( $to, $subscription->get_customer_id() );
		$this->assertSame( 'other@example.test', $subscription->get_billing_email() );
		$this->assertSame( 'Robin', $subscription->get_billing_first_name() );
		$this->assertSame( 'Reader', $subscription->get_billing_last_name() );
	}

	/**
	 * Group subscriptions have their own change-owner flow, a gift already has
	 * a buyer and a recipient, an ended subscription has nothing to move, and a
	 * stale screen must not move a plan that changed hands since it loaded.
	 *
	 * @dataProvider provide_subscriptions_that_must_not_move
	 *
	 * @param callable $prepare Adjusts the subscription; returns the customer_id to send, or null for the real one.
	 * @param string   $code    The expected refusal.
	 */
	public function test_move_subscription_refuses( $prepare, $code ) {
		$from         = $this->reader( 'old@example.test' );
		$to           = $this->reader( 'other@example.test' );
		$subscription = $this->subscription( $from );
		$customer_id  = $prepare( $subscription, $this ) ?? $from;

		$response = $this->call(
			'POST',
			'/subscriptions/' . $subscription->get_id() . '/move',
			[
				'customer_id' => $customer_id,
				'to_user_id'  => $to,
			] 
		);

		$this->assertSame( $code, $response->get_data()['code'] );
		$this->assertSame( $from, $subscription->get_customer_id() );
	}

	/**
	 * While WooCommerce Memberships runs, access comes from a membership that has
	 * its own owner and would stay with the previous reader, so the move is refused.
	 */
	public function test_move_subscription_refuses_when_a_membership_depends_on_it() {
		$from         = $this->reader( 'member@example.test' );
		$to           = $this->reader( 'other@example.test' );
		$subscription = $this->subscription( $from );
		$membership   = $this->factory()->post->create(
			[
				'post_type'   => 'wc_user_membership',
				'post_author' => $from,
			]
		);
		update_post_meta( $membership, '_subscription_id', $subscription->get_id() );
		$this->assertTrue( Subscribers_Accounts::is_movable( $subscription ), 'A membership left behind by an inactive plugin does not count.' );

		register_post_type( 'wc_user_membership' );
		$response = $this->call(
			'POST',
			'/subscriptions/' . $subscription->get_id() . '/move',
			[
				'customer_id' => $from,
				'to_user_id'  => $to,
			]
		);
		unregister_post_type( 'wc_user_membership' );

		$this->assertSame( 'newspack_subscribers_move_membership', $response->get_data()['code'] );
		$this->assertSame( $from, $subscription->get_customer_id() );
	}

	/**
	 * The subscriptions a move must refuse.
	 *
	 * @return array
	 */
	public function provide_subscriptions_that_must_not_move() {
		return [
			'group'     => [
				static function ( $subscription ) {
					$subscription->meta[ Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled' ] = 'yes';
					return null;
				},
				'newspack_subscribers_move_group',
			],
			'gift'      => [
				static function ( $subscription, $test ) {
					\WCS_Gifting::$recipients[ $subscription->get_id() ] = $test->factory()->user->create( [ 'role' => 'subscriber' ] );
					return null;
				},
				'newspack_subscribers_move_gift',
			],
			'cancelled' => [
				static function ( $subscription ) {
					$subscription->data['status'] = 'cancelled';
					return null;
				},
				'newspack_subscribers_move_ended',
			],
			'stale'     => [
				static fn( $subscription, $test ) => $test->factory()->user->create( [ 'role' => 'subscriber' ] ),
				'newspack_subscribers_customer_mismatch',
			],
		];
	}

	/**
	 * Staff accounts change email in Users, where WordPress decides who may edit
	 * whom; and only an admin who may delete users can delete the empty account.
	 * A Shop Manager passes the wizard's own check, so these are the guards that
	 * stop one from taking over an administrator's account.
	 */
	public function test_change_email_respects_who_may_edit_and_delete() {
		$staff = $this->factory()->user->create( [ 'role' => 'editor' ] );
		$this->assertSame(
			'newspack_subscribers_cannot_edit',
			$this->call( 'POST', "/subscribers/$staff/email", [ 'email' => 'takeover@example.test' ] )->get_data()['code']
		);

		$subscriber = $this->reader( 'old.address@example.test' );
		$empty      = $this->reader( 'new.address@example.test' );
		$manager    = $this->factory()->user->create( [ 'role' => 'subscriber' ] );
		get_userdata( $manager )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $manager );
		// Opening the wizard is not enough: WordPress must also let this admin edit the reader.
		$this->assertSame(
			'newspack_subscribers_cannot_edit',
			$this->call( 'GET', "/subscribers/$subscriber/email-check", [ 'email' => 'new.address@example.test' ] )->get_data()['code']
		);
		wp_get_current_user()->add_cap( 'edit_users' );

		$check = $this->call( 'GET', "/subscribers/$subscriber/email-check", [ 'email' => 'new.address@example.test' ] )->get_data();
		$this->assertSame( 'empty', $check['state'] );
		$this->assertFalse( $check['canDelete'] );
		$this->assertSame( 'permission', $check['deleteRefusalReason'] );
		$this->assertSame( 'permission', Subscribers_Accounts::delete_refusal_summary( get_userdata( $empty ) )['reason'] );
		$response = $this->call(
			'POST',
			"/subscribers/$subscriber/email",
			[
				'email'           => 'new.address@example.test',
				'replace_user_id' => $empty,
			]
		);
		$this->assertSame( 'newspack_subscribers_cannot_delete', $response->get_data()['code'] );
		$this->assertInstanceOf( WP_User::class, get_userdata( $empty ) );
	}

	/**
	 * An on-hold subscription usually waits on an unpaid renewal order, which
	 * only its customer can pay, so that order moves with the subscription. Paid
	 * orders stay. The move fires the readers-changed hook for both readers,
	 * which is what updates their access, reader data and newsletter lists.
	 */
	public function test_move_subscription_takes_unpaid_renewals_and_announces_both_readers() {
		$from         = $this->reader( 'moving.from@example.test' );
		$to           = $this->reader( 'moving.to@example.test' );
		$subscription = $this->subscription( $from, [ 'status' => 'on-hold' ] );
		$unpaid       = new \WC_Order(
			[
				'customer_id' => $from,
				'status'      => 'failed',
				'total'       => 9,
			]
		);
		$paid         = new \WC_Order(
			[
				'customer_id' => $from,
				'status'      => 'completed',
				'total'       => 9,
			]
		);
		$subscription->data['related_orders']['renewal'] = [ $unpaid, $paid ];
		$announced = [];
		$listen = static function ( $readers ) use ( &$announced ) {
			$announced = $readers;
		};
		add_action( 'newspack_subscription_readers_changed', $listen );

		$response = $this->call(
			'POST',
			'/subscriptions/' . $subscription->get_id() . '/move',
			[
				'customer_id' => $from,
				'to_user_id'  => $to,
			]
		);
		remove_action( 'newspack_subscription_readers_changed', $listen );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( $to, $unpaid->get_customer_id() );
		$this->assertSame( 'moving.to@example.test', $unpaid->get_billing_email() );
		$this->assertSame( $from, $paid->get_customer_id() );
		$this->assertEqualsCanonicalizing( [ $from, $to ], $announced );
	}

	/**
	 * An empty account names the accounts it likely duplicates: a live
	 * subscription billed to its email, or an account whose email has the same
	 * local part. An account with no live subscription is no help, so it is left out.
	 */
	public function test_likely_accounts_match_billing_email_and_email_local_part() {
		global $orders_database;
		$empty = get_userdata( $this->reader( 'jreed@newmail.example.test' ) );

		$by_billing = $this->reader( 'jordan@oldmail.example.test' );
		// The order store backs the billing-email lookup, as wc_get_orders() does.
		$orders_database[] = $this->subscription( $by_billing, [ 'billing_email' => 'jreed@newmail.example.test' ] );

		$by_local_part = $this->reader( 'jreed@oldmail.example.test' );
		$this->subscription( $by_local_part );

		$this->reader( 'jreed@third.example.test' ); // Same local part, no subscription.

		$reasons = wp_list_pluck( Subscribers_Accounts::likely_accounts( $empty ), 'reason', 'id' );

		$this->assertSame(
			[
				$by_billing    => 'billing-email',
				$by_local_part => 'email-prefix',
			],
			$reasons
		);
	}

	/**
	 * A reader picks their own display name, so a wildcard in it must not widen
	 * the name match to unrelated accounts.
	 */
	public function test_likely_accounts_ignore_wildcards_in_the_display_name() {
		$empty = $this->reader( 'wildcard.empty@example.test' );
		wp_update_user(
			[
				'ID'           => $empty,
				'display_name' => '*',
			] 
		);
		$unrelated = $this->reader( 'someone.else@example.test' );
		$this->subscription( $unrelated );

		$this->assertSame( [], Subscribers_Accounts::likely_accounts( get_userdata( $empty ) ) );
	}

	/**
	 * Newspack Network frees an email on another site with free_email(), when a
	 * reader's email change arrives and that site has its own copy of the
	 * empty account. The copy is deleted only when it is empty on that site
	 * too, and through the same deletion as the wizard's, so the network does
	 * not delete the reader who now holds the email.
	 */
	public function test_free_email_deletes_only_an_empty_account() {
		$empty = $this->reader( 'network-copy@example.test' );
		$kept  = $this->reader( 'network-buyer@example.test' );
		$this->subscription( $kept );
		$network_deletes = null;
		$ask_network     = static function ( $deleted_id, $reassign, $user ) use ( &$network_deletes ) {
			$network_deletes = apply_filters( 'newspack_network_process_user_deleted', true, $user->user_email );
		};
		add_action( 'delete_user', $ask_network, 10, 3 );

		$this->assertFalse( Subscribers_Accounts::free_email( get_userdata( $kept ) ) );
		$this->assertInstanceOf( WP_User::class, get_userdata( $kept ) );
		$this->assertTrue( Subscribers_Accounts::free_email( get_userdata( $empty ) ) );
		$this->assertFalse( get_userdata( $empty ) );
		$this->assertFalse( $network_deletes, 'The Network must not delete the reader who now holds the email on other sites.' );
	}
}
