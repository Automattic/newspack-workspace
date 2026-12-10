<?php
/**
 * Tests paying a renewal from an email in the modal checkout.
 *
 * @package Newspack\Tests
 */

use Newspack\Renewal_Payment_Link;

require_once __DIR__ . '/../mocks/wc-mocks.php';

/**
 * Renewal emails link to the homepage, which opens the order in the modal checkout
 * for the reader whose order it is.
 *
 * @group renewal-payment-link
 */
class Newspack_Test_Renewal_Payment_Link extends WP_UnitTestCase {
	/**
	 * The reader the order belongs to.
	 *
	 * @var int
	 */
	private $reader_id;

	/**
	 * The renewal orders of each subscription, oldest first.
	 *
	 * @var array<int, int[]>
	 */
	private $renewals = [];

	/**
	 * Set up a reader, WooCommerce's rule for who can pay an order, and WooCommerce
	 * Subscriptions' rules for when a renewal order can be paid.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $orders_database;
		$subscriptions_database = [];
		$orders_database        = [];
		$this->reader_id        = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$this->renewals         = [];
		add_filter( 'user_has_cap', [ $this, 'grant_pay_for_order' ], 10, 4 );
		add_filter( 'woocommerce_my_account_my_orders_actions', [ $this, 'apply_subscriptions_pay_rules' ], 10, 2 );
		add_filter( 'allowed_redirect_hosts', [ $this, 'allow_mock_hosts' ] );
		$this->reset_pending_checkout();
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		$_GET = [];
		remove_filter( 'user_has_cap', [ $this, 'grant_pay_for_order' ], 10 );
		remove_filter( 'woocommerce_my_account_my_orders_actions', [ $this, 'apply_subscriptions_pay_rules' ], 10 );
		remove_filter( 'allowed_redirect_hosts', [ $this, 'allow_mock_hosts' ] );
		remove_all_filters( 'newspack_reader_activation_enabled' );
		remove_all_filters( 'newspack_reader_activation_should_render_auth' );
		Renewal_Payment_Link::end_email_template( Renewal_Payment_Link::EMAIL_TEMPLATES[0] );
		$this->reset_pending_checkout();
		parent::tear_down();
	}

	/**
	 * WooCommerce's `pay_for_order` rule: the order's customer can pay it.
	 *
	 * @param array   $allcaps All caps.
	 * @param array   $caps    Required caps.
	 * @param array   $args    Cap check args.
	 * @param WP_User $user    User.
	 * @return array
	 */
	public function grant_pay_for_order( $allcaps, $caps, $args, $user ) {
		if ( 'pay_for_order' === ( $args[0] ?? '' ) ) {
			$order                     = wc_get_order( (int) ( $args[2] ?? 0 ) );
			$allcaps['pay_for_order'] = $order && (int) $order->get_customer_id() === (int) $user->ID;
		}
		return $allcaps;
	}

	/**
	 * WooCommerce Subscriptions' rules for a renewal order's Pay action: the subscription
	 * is on hold or pending, and the order is its latest.
	 *
	 * @param array    $actions Order actions.
	 * @param WC_Order $order   The order.
	 * @return array
	 */
	public function apply_subscriptions_pay_rules( $actions, $order ) {
		$subscription = wcs_get_subscription( (int) $order->get_meta( '_subscription_renewal' ) );
		if ( $subscription && ( ! $subscription->has_status( [ 'on-hold', 'pending' ] ) || max( $this->renewals[ $subscription->get_id() ] ) !== $order->get_id() ) ) {
			unset( $actions['pay'] );
		}
		return $actions;
	}

	/**
	 * The WooCommerce mocks put My Account and the payment page on these hosts.
	 *
	 * @param string[] $hosts Allowed hosts.
	 * @return string[]
	 */
	public function allow_mock_hosts( $hosts ) {
		return array_merge( $hosts, [ 'example.com', 'example.test' ] );
	}

	/**
	 * Forget what an earlier request opened.
	 */
	private function reset_pending_checkout() {
		$property = new ReflectionProperty( Renewal_Payment_Link::class, 'checkout' );
		$property->setAccessible( true );
		$property->setValue( null, null );
	}

	/**
	 * A renewal order of the reader's that awaits payment.
	 *
	 * @param array                $data         Order data to override.
	 * @param WC_Subscription|null $subscription The subscription it renews, or a new one on hold.
	 * @return WC_Order
	 */
	private function create_renewal_order( $data = [], $subscription = null ) {
		$subscription = $subscription ?? wcs_create_subscription(
			[
				'customer_id' => $this->reader_id,
				'status'      => 'on-hold',
			]
		);
		$order        = new WC_Order(
			array_merge(
				[
					'status'      => 'failed',
					'customer_id' => $this->reader_id,
					'total'       => 100,
					'order_key'   => 'wc_order_Ab12Cd34',
				],
				$data
			)
		);
		$order->update_meta_data( '_subscription_renewal', $subscription->get_id() );
		$this->renewals[ $subscription->get_id() ][] = $order->get_id();
		return $order;
	}

	/**
	 * The link to the order in the modal checkout.
	 *
	 * @param WC_Order $order The order.
	 * @return string
	 */
	private function get_link( WC_Order $order ) {
		return home_url( '/?np_pay_order=' . $order->get_id() . '&np_order_key=' . $order->get_order_key() );
	}

	/**
	 * Run the link handler and return where it redirected, if anywhere.
	 *
	 * @param array $query The request's query args.
	 * @return string|null
	 */
	private function handle_link( array $query ) {
		$_GET     = $query;
		$location = null;
		$capture  = function ( $url ) use ( &$location ) {
			$location = $url;
			throw new \Exception( 'redirect_intercepted' );
		};
		add_filter( 'wp_redirect', $capture, 1 );
		try {
			Renewal_Payment_Link::handle_link();
		} catch ( \Exception $e ) {
			unset( $e );
		}
		remove_filter( 'wp_redirect', $capture, 1 );
		return $location;
	}

	/**
	 * The query args of a link to the order.
	 *
	 * @param WC_Order $order The order.
	 * @param array    $args  Args to override.
	 * @return array
	 */
	private function link_query( WC_Order $order, $args = [] ) {
		return array_merge(
			[
				Renewal_Payment_Link::ORDER_PARAM => (string) $order->get_id(),
				Renewal_Payment_Link::KEY_PARAM   => $order->get_order_key(),
			],
			$args
		);
	}

	/**
	 * The renewal emails from WooCommerce Subscriptions link to the modal checkout, and
	 * every other payment link, including another order's in the same email, stays on
	 * WooCommerce's payment page. init() only hooks in
	 * with WooCommerce Subscriptions active, so the template callbacks run directly.
	 */
	public function test_renewal_emails_link_to_the_modal_checkout() {
		$order       = $this->create_renewal_order();
		$payment_url = $order->get_checkout_payment_url();

		foreach ( Renewal_Payment_Link::EMAIL_TEMPLATES as $template ) {
			Renewal_Payment_Link::start_email_template( $template, '', '', [ 'order' => $order ] );
			$this->assertSame( $this->get_link( $order ), apply_filters( 'woocommerce_get_checkout_payment_url', $payment_url, $order ), $template );
			Renewal_Payment_Link::end_email_template( $template );
			$this->assertSame( $payment_url, apply_filters( 'woocommerce_get_checkout_payment_url', $payment_url, $order ), 'After ' . $template );
		}

		Renewal_Payment_Link::start_email_template( 'emails/customer-invoice.php', '', '', [ 'order' => $order ] );
		$this->assertSame( $payment_url, apply_filters( 'woocommerce_get_checkout_payment_url', $payment_url, $order ), 'Another email' );

		$other_order = $this->create_renewal_order();
		Renewal_Payment_Link::start_email_template( Renewal_Payment_Link::EMAIL_TEMPLATES[0], '', '', [ 'order' => $order ] );
		$this->assertSame( $other_order->get_checkout_payment_url(), apply_filters( 'woocommerce_get_checkout_payment_url', $other_order->get_checkout_payment_url(), $other_order ), 'Another order' );
	}

	/**
	 * An order that no longer needs payment keeps its own link.
	 */
	public function test_paid_order_keeps_its_payment_url() {
		$order = $this->create_renewal_order( [ 'status' => 'processing' ] );
		Renewal_Payment_Link::start_email_template( Renewal_Payment_Link::EMAIL_TEMPLATES[0], '', '', [ 'order' => $order ] );
		$this->assertSame( 'https://example.test/pay', apply_filters( 'woocommerce_get_checkout_payment_url', 'https://example.test/pay', $order ) );
		$this->assertSame( $order->get_checkout_payment_url(), Renewal_Payment_Link::get_payment_url( $order ) );
	}

	/**
	 * Without Audience Management there is no sign-in to open the payment after, so
	 * the emails keep WooCommerce's payment page.
	 */
	public function test_without_audience_management_emails_keep_the_payment_page() {
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		$order = $this->create_renewal_order();
		$this->assertSame( $order->get_checkout_payment_url(), Renewal_Payment_Link::get_payment_url( $order ) );

		Renewal_Payment_Link::start_email_template( Renewal_Payment_Link::EMAIL_TEMPLATES[0], '', '', [ 'order' => $order ] );
		$this->assertSame( 'https://example.test/pay', apply_filters( 'woocommerce_get_checkout_payment_url', 'https://example.test/pay', $order ) );
	}

	/**
	 * The link args are read only when both are well formed.
	 */
	public function test_link_args_must_be_well_formed() {
		$this->assertSame(
			[
				'np_pay_order' => '71',
				'np_order_key' => 'wc_order_Ab12-Cd_34',
			],
			Renewal_Payment_Link::get_link_args(
				[
					'np_pay_order' => '71',
					'np_order_key' => 'wc_order_Ab12-Cd_34',
					'utm_source'   => 'email',
				]
			)
		);
		foreach ( [
			[ 'np_pay_order' => '71' ],
			[ 'np_order_key' => 'wc_order_Ab12Cd34' ],
			[
				'pay_order' => '71',
				'order_key' => 'wc_order_Ab12Cd34',
			],
			[
				'np_pay_order' => '71abc',
				'np_order_key' => 'wc_order_Ab12Cd34',
			],
			[
				'np_pay_order' => [ '71' ],
				'np_order_key' => 'wc_order_Ab12Cd34',
			],
		] as $query ) {
			$this->assertSame( [], Renewal_Payment_Link::get_link_args( $query ), wp_json_encode( $query ) );
		}
	}

	/**
	 * The reader whose order it is gets the payment, as My Account's Pay button opens it.
	 */
	public function test_reader_gets_the_payment_for_their_order() {
		wp_set_current_user( $this->reader_id );
		$order = $this->create_renewal_order();

		$this->assertNull( $this->handle_link( $this->link_query( $order ) ) );
		$this->assertSame(
			[
				'paymentUrl'     => $order->get_checkout_payment_url(),
				'actionType'     => 'subscription_renewal',
				'subscriptionId' => (string) $order->get_meta( '_subscription_renewal' ),
			],
			Renewal_Payment_Link::get_pending_checkout()
		);
	}

	/**
	 * A signed-out reader is asked to sign in, without the page saying more about the order.
	 */
	public function test_signed_out_reader_signs_in_first() {
		wp_set_current_user( 0 );
		$order = $this->create_renewal_order();

		$this->assertNull( $this->handle_link( $this->link_query( $order ) ) );
		$this->assertSame( [ 'signIn' => true ], Renewal_Payment_Link::get_pending_checkout() );
	}

	/**
	 * Anything that isn't the signed-in reader's order to pay goes to My Account.
	 */
	public function test_links_that_cannot_be_paid_go_to_my_account() {
		$my_account = wc_get_page_permalink( 'myaccount' );
		$order      = $this->create_renewal_order();

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertSame( $my_account, $this->handle_link( $this->link_query( $order ) ), 'Another reader' );

		wp_set_current_user( $this->reader_id );
		$this->assertSame( $my_account, $this->handle_link( $this->link_query( $order, [ Renewal_Payment_Link::KEY_PARAM => 'wc_order_other' ] ) ), 'Wrong key' );
		$this->assertSame( $my_account, $this->handle_link( $this->link_query( $order, [ Renewal_Payment_Link::ORDER_PARAM => '9999' ] ) ), 'No such order' );
		$paid = $this->create_renewal_order( [ 'status' => 'processing' ] );
		$this->assertSame( $my_account, $this->handle_link( $this->link_query( $paid ) ), 'Paid' );

		wp_set_current_user( 0 );
		$this->assertSame( $my_account, $this->handle_link( $this->link_query( $order, [ Renewal_Payment_Link::KEY_PARAM => 'wc_order_other' ] ) ), 'Signed out, wrong key' );
		$this->assertSame( $my_account, $this->handle_link( $this->link_query( $paid ) ), 'Signed out, paid' );

		$this->assertNull( Renewal_Payment_Link::get_pending_checkout() );
	}

	/**
	 * A link opened where there is no modal checkout to open goes on to the payment page.
	 */
	public function test_link_without_audience_management_goes_to_the_payment_page() {
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		wp_set_current_user( $this->reader_id );
		$order = $this->create_renewal_order();

		$this->assertSame( $order->get_checkout_payment_url(), $this->handle_link( $this->link_query( $order ) ) );
	}

	/**
	 * A request without the link args is left alone.
	 */
	public function test_other_requests_are_left_alone() {
		wp_set_current_user( $this->reader_id );
		$this->assertNull( $this->handle_link( [ Renewal_Payment_Link::ORDER_PARAM => '71' ] ) );
		$this->assertNull( Renewal_Payment_Link::get_pending_checkout() );
	}

	/**
	 * A renewal that WooCommerce Subscriptions would not let the reader pay from My
	 * Account, because the subscription is active again or a newer renewal replaced it,
	 * goes to My Account from a link, and its emails keep WooCommerce's payment page.
	 */
	public function test_renewal_subscriptions_would_not_let_the_reader_pay_goes_to_my_account() {
		$my_account   = wc_get_page_permalink( 'myaccount' );
		$active       = wcs_create_subscription(
			[
				'customer_id' => $this->reader_id,
				'status'      => 'active',
			]
		);
		$reactivated  = $this->create_renewal_order( [], $active );
		$superseded   = $this->create_renewal_order();
		$subscription = wcs_get_subscription( (int) $superseded->get_meta( '_subscription_renewal' ) );
		$latest       = $this->create_renewal_order( [], $subscription );

		wp_set_current_user( $this->reader_id );
		foreach ( [
			'Subscription active again' => $reactivated,
			'Newer renewal'             => $superseded,
		] as $case => $order ) {
			$this->assertTrue( $order->needs_payment(), $case );
			$this->assertSame( $my_account, $this->handle_link( $this->link_query( $order ) ), $case );
			$this->assertSame( $order->get_checkout_payment_url(), Renewal_Payment_Link::get_payment_url( $order ), $case );
			Renewal_Payment_Link::start_email_template( Renewal_Payment_Link::EMAIL_TEMPLATES[0], '', '', [ 'order' => $order ] );
			$this->assertSame( 'https://example.test/pay', apply_filters( 'woocommerce_get_checkout_payment_url', 'https://example.test/pay', $order ), $case );
			Renewal_Payment_Link::end_email_template( Renewal_Payment_Link::EMAIL_TEMPLATES[0] );
		}
		$this->assertNull( Renewal_Payment_Link::get_pending_checkout() );
		$this->assertSame( $this->get_link( $latest ), Renewal_Payment_Link::get_payment_url( $latest ), 'Latest renewal' );
	}

	/**
	 * An order key the link handler would not read keeps WooCommerce's payment page.
	 */
	public function test_order_key_the_link_cannot_carry_keeps_the_payment_page() {
		$order = $this->create_renewal_order( [ 'order_key' => 'wc_order_Ab12+Cd34' ] );
		$this->assertSame( $order->get_checkout_payment_url(), Renewal_Payment_Link::get_payment_url( $order ) );

		Renewal_Payment_Link::start_email_template( Renewal_Payment_Link::EMAIL_TEMPLATES[0], '', '', [ 'order' => $order ] );
		$this->assertSame( 'https://example.test/pay', apply_filters( 'woocommerce_get_checkout_payment_url', 'https://example.test/pay', $order ) );
	}

	/**
	 * Where the site does not render the sign-in modal, a signed-out reader goes to
	 * WooCommerce's payment page, which asks them to sign in, instead of a page that
	 * would never open the sign-in.
	 */
	public function test_signed_out_reader_without_the_sign_in_modal_goes_to_the_payment_page() {
		add_filter( 'newspack_reader_activation_should_render_auth', '__return_false' );
		wp_set_current_user( 0 );
		$order = $this->create_renewal_order();

		$this->assertSame( $order->get_checkout_payment_url(), $this->handle_link( $this->link_query( $order ) ) );
		$this->assertNull( Renewal_Payment_Link::get_pending_checkout() );
	}

	/**
	 * The sign-in page a link opens is never cached, since it depends on the link. Runs
	 * in its own process, where no output has gone out, so WordPress sends the headers.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_sign_in_page_is_not_cached() {
		wp_set_current_user( 0 );
		$order    = $this->create_renewal_order();
		$no_cache = 0;
		$count    = function ( $headers ) use ( &$no_cache ) {
			++$no_cache;
			return $headers;
		};
		add_filter( 'nocache_headers', $count );
		$this->handle_link( $this->link_query( $order ) );
		remove_filter( 'nocache_headers', $count );

		$this->assertSame( [ 'signIn' => true ], Renewal_Payment_Link::get_pending_checkout() );
		$this->assertSame( 1, $no_cache );
	}
}
