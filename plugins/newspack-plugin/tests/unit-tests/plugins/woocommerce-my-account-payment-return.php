<?php
/**
 * Tests for where a reader lands after paying from My Account.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account_Payment_Return;
use Newspack\WooCommerce_Products;

require_once __DIR__ . '/../../mocks/wc-mocks.php';
require_once __DIR__ . '/../../mocks/wc-my-account.php';

/**
 * A payment started from My Account returns the reader to the donation or subscription
 * it paid for, with a snackbar that matches what the payment did. Checkouts started
 * anywhere else keep WooCommerce's return.
 *
 * @group My_Account_Payment_Return
 */
class Newspack_Test_My_Account_Payment_Return extends WP_UnitTestCase {
	const DONATION_PRODUCT = 9301;
	const DIGITAL_PRODUCT  = 9302;

	/**
	 * Reader under test.
	 *
	 * @var int
	 */
	private $reader_id;

	/**
	 * Next mock subscription ID.
	 *
	 * @var int
	 */
	private $next_subscription_id = 9700;

	/**
	 * Set up products and a signed-in reader, grant view_order to an order's or
	 * subscription's owner as WooCommerce does, and stand in for the redirect and exit.
	 */
	public function set_up() {
		parent::set_up();
		global $orders_database, $subscriptions_database, $products_database, $wc_mock_notices;
		$orders_database        = [];
		$subscriptions_database = [];
		$products_database      = [];
		$wc_mock_notices        = [];
		// Another suite's leftover would make wcs_order_contains_renewal() ignore the order's meta.
		unset( $GLOBALS['teams_mock_is_renewal'] );
		foreach ( [ self::DONATION_PRODUCT, self::DIGITAL_PRODUCT ] as $product_id ) {
			wc_create_mock_product(
				[
					'id'   => $product_id,
					'name' => 'Product ' . $product_id,
				]
			);
		}
		update_post_meta( self::DONATION_PRODUCT, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );

		$this->reader_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $this->reader_id );

		add_filter(
			'map_meta_cap',
			function( $caps, $cap, $user_id, $args ) {
				if ( 'view_order' !== $cap ) {
					return $caps;
				}
				$order = wc_get_order( (int) ( $args[0] ?? 0 ) );
				return $order && (int) $order->get_customer_id() === (int) $user_id ? [ 'read' ] : [ 'manage_woocommerce' ];
			},
			10,
			4
		);
		add_filter(
			'newspack_test_wc_account_url',
			function( $url, $endpoint ) {
				return $url . '/' . $endpoint . '/';
			},
			10,
			2
		);
		add_filter(
			'allowed_redirect_hosts',
			function( $hosts ) {
				return array_merge( $hosts, [ 'example.com', 'example.test' ] );
			}
		);
		// phpcs:disable WordPressVIPMinimum.Hooks.AlwaysReturnInFilter.TerminatingInsteadOfReturn, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stands in for the redirect and the exit after it.
		add_filter(
			'wp_redirect',
			function( $location ) {
				throw new RuntimeException( $location );
			}
		);
		// phpcs:enable
	}

	/**
	 * Put back the globals the tests change.
	 */
	public function tear_down() {
		global $orders_database, $subscriptions_database, $products_database, $wc_mock_notices;
		unset( $GLOBALS['newspack_test_is_account_page'], $_GET[ My_Account_Payment_Return::QUERY_ARG ], $_REQUEST['my_account_checkout'], $_SERVER['HTTP_REFERER'] );
		$orders_database        = [];
		$subscriptions_database = [];
		$products_database      = [];
		$wc_mock_notices        = [];
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Create one of the reader's subscriptions.
	 *
	 * @param int   $product_id Product.
	 * @param array $data       Extra subscription data, such as its parent order.
	 * @return WC_Subscription
	 */
	private function make_subscription( int $product_id, array $data = [] ): WC_Subscription {
		$id = $this->next_subscription_id++;
		return wcs_create_subscription(
			$data + [
				'id'             => $id,
				'customer_id'    => $this->reader_id,
				'status'         => 'active',
				'view_order_url' => 'https://example.test/my-account/view-subscription/' . $id . '/',
				'items'          => [ new WC_Order_Item_Product( [ 'product_id' => $product_id ] ) ],
			]
		);
	}

	/**
	 * Create one of the reader's orders.
	 *
	 * @param int    $product_id Product.
	 * @param string $status     Order status.
	 * @param array  $meta       Order meta, such as the subscription it renews.
	 * @return WC_Order
	 */
	private function make_order( int $product_id, string $status, array $meta = [] ): WC_Order {
		return new WC_Order(
			[
				'customer_id' => $this->reader_id,
				'status'      => $status,
				'total'       => 10,
				'date_paid'   => in_array( $status, [ 'processing', 'completed' ], true ) ? '2026-12-01 12:00:00' : '',
				'items'       => [ new WC_Order_Item_Product( [ 'product_id' => $product_id ] ) ],
				'meta'        => $meta,
			]
		);
	}

	/**
	 * A resubscribe order that starts a new subscription, as Restart donation and
	 * Subscribe again create: the new subscription's parent, linked to the ended one.
	 *
	 * @param int    $product_id Product.
	 * @param string $status     Order status.
	 * @return array{0: WC_Order, 1: WC_Subscription, 2: WC_Subscription} The order, the ended subscription and the new one.
	 */
	private function make_resubscribe( int $product_id, string $status ): array {
		$ended = $this->make_subscription( $product_id, [ 'status' => 'cancelled' ] );
		$order = $this->make_order( $product_id, $status, [ '_subscription_resubscribe' => $ended->get_id() ] );
		$new   = $this->make_subscription( $product_id, [ 'parent_id' => $order->get_id() ] );
		return [ $order, $ended, $new ];
	}

	/**
	 * Request the return URL for an order and report where it redirects.
	 *
	 * @param WC_Order $order The order.
	 * @return string|null The redirect's location, or null when there is none.
	 */
	private function follow_return( WC_Order $order ): ?string {
		$GLOBALS['newspack_test_is_account_page']    = true;
		$_GET[ My_Account_Payment_Return::QUERY_ARG ] = (string) $order->get_id();
		try {
			My_Account_Payment_Return::handle_return();
		} catch ( RuntimeException $redirect ) {
			return $redirect->getMessage();
		}
		return null;
	}

	/**
	 * Restart donation and Subscribe again land on the new subscription they start, not
	 * the ended one, and say it restarted.
	 */
	public function test_restart_returns_to_the_new_subscription() {
		[ $order, , $new ] = $this->make_resubscribe( self::DONATION_PRODUCT, 'processing' );
		$destination       = My_Account_Payment_Return::get_destination( $order );
		$this->assertSame( $new->get_view_order_url(), $destination['url'] );
		$this->assertSame( 'Your donation has restarted.', $destination['message'] );
		$this->assertSame( 'success', $destination['notice_type'] );

		[ $order ] = $this->make_resubscribe( self::DIGITAL_PRODUCT, 'completed' );
		$this->assertSame( 'Your subscription has restarted.', My_Account_Payment_Return::get_destination( $order )['message'] );
	}

	/**
	 * A paid renewal, early renewal or switch lands on the subscription it pays for, with
	 * the snackbar for what that payment did.
	 *
	 * @dataProvider provide_payments_toward_a_subscription
	 *
	 * @param int    $product_id Product.
	 * @param string $relation   Meta that links the order to the subscription.
	 * @param bool   $is_early   Whether the renewal is an early one.
	 * @param string $message    Expected snackbar.
	 */
	public function test_payment_returns_to_its_subscription_with_its_snackbar( int $product_id, string $relation, bool $is_early, string $message ) {
		$subscription = $this->make_subscription( $product_id );
		$meta         = [ $relation => $subscription->get_id() ];
		if ( $is_early ) {
			$meta['_subscription_renewal_early'] = $subscription->get_id();
		}
		$destination = My_Account_Payment_Return::get_destination( $this->make_order( $product_id, 'processing', $meta ) );
		$this->assertSame( $subscription->get_view_order_url(), $destination['url'] );
		$this->assertSame( $message, $destination['message'] );
		$this->assertSame( 'success', $destination['notice_type'] );
	}

	/**
	 * Payments toward an existing subscription, and the snackbar each gets.
	 *
	 * @return array[]
	 */
	public function provide_payments_toward_a_subscription(): array {
		return [
			'failed donation payment'     => [ self::DONATION_PRODUCT, '_subscription_renewal', false, 'Payment received. Your donation is active again.' ],
			'failed subscription payment' => [ self::DIGITAL_PRODUCT, '_subscription_renewal', false, 'Payment received. Your subscription is active again.' ],
			'early donation renewal'      => [ self::DONATION_PRODUCT, '_subscription_renewal', true, 'Payment received. Thank you for your donation.' ],
			'early subscription renewal'  => [ self::DIGITAL_PRODUCT, '_subscription_renewal', true, 'Payment received. Your subscription has been renewed.' ],
			'donation amount change'      => [ self::DONATION_PRODUCT, '_subscription_switch', false, 'Your donation has been updated.' ],
			'subscription change'         => [ self::DIGITAL_PRODUCT, '_subscription_switch', false, 'Your subscription has been updated.' ],
		];
	}

	/**
	 * A payment that hasn't cleared says it is processing rather than claim the change,
	 * as an informational notice. A failed one says nothing: the page shows the failure.
	 */
	public function test_payment_still_processing_does_not_claim_success() {
		[ $order, , $new ] = $this->make_resubscribe( self::DONATION_PRODUCT, 'on-hold' );
		$destination       = My_Account_Payment_Return::get_destination( $order );
		$this->assertSame( $new->get_view_order_url(), $destination['url'] );
		$this->assertSame( 'Your payment is processing. Your donation will restart once it goes through.', $destination['message'] );
		$this->assertSame( 'notice', $destination['notice_type'] );

		$subscription = $this->make_subscription( self::DIGITAL_PRODUCT, [ 'status' => 'on-hold' ] );
		$renewal      = $this->make_order( self::DIGITAL_PRODUCT, 'pending', [ '_subscription_renewal' => $subscription->get_id() ] );
		$this->assertSame( "Your payment is processing. We'll update your subscription once it goes through.", My_Account_Payment_Return::get_destination( $renewal )['message'] );

		$failed = $this->make_order( self::DIGITAL_PRODUCT, 'failed', [ '_subscription_renewal' => $subscription->get_id() ] );
		$this->assertSame( $subscription->get_view_order_url(), My_Account_Payment_Return::get_destination( $failed )['url'] );
		$this->assertSame( '', My_Account_Payment_Return::get_destination( $failed )['message'] );
	}

	/**
	 * An order that isn't for a subscription keeps the destination it had before: a
	 * one-time donation goes back to the page it was paid from, else to the reader's
	 * Donations, and any other order to its own page.
	 */
	public function test_order_without_a_subscription_keeps_its_previous_destination() {
		$donation = $this->make_order( self::DONATION_PRODUCT, 'completed' );
		$this->assertSame( wc_get_account_endpoint_url( 'donations' ), My_Account_Payment_Return::get_destination( $donation )['url'] );
		$this->assertSame( '', My_Account_Payment_Return::get_destination( $donation )['message'] );

		$_SERVER['HTTP_REFERER'] = home_url( '/my-account/donations/' );
		$this->assertSame( home_url( '/my-account/donations/' ), My_Account_Payment_Return::get_destination( $donation )['url'] );

		$_SERVER['HTTP_REFERER'] = add_query_arg( My_Account_Payment_Return::QUERY_ARG, $donation->get_id(), home_url( '/my-account/' ) );
		$this->assertSame( wc_get_account_endpoint_url( 'donations' ), My_Account_Payment_Return::get_destination( $donation )['url'] );

		$product_order = $this->make_order( self::DIGITAL_PRODUCT, 'completed' );
		$this->assertSame( $product_order->get_view_order_url(), My_Account_Payment_Return::get_destination( $product_order )['url'] );
	}

	/**
	 * Returning from a payment redirects to the subscription with the snackbar queued.
	 * Another reader's order sends this one to My Account with nothing queued.
	 */
	public function test_return_redirects_the_owner_and_turns_away_anyone_else() {
		global $wc_mock_notices;
		$subscription = $this->make_subscription( self::DONATION_PRODUCT );
		$renewal      = $this->make_order( self::DONATION_PRODUCT, 'processing', [ '_subscription_renewal' => $subscription->get_id() ] );

		$this->assertSame( $subscription->get_view_order_url(), $this->follow_return( $renewal ) );
		$this->assertSame(
			[
				[
					'notice' => 'Payment received. Your donation is active again.',
					'type'   => 'success',
				],
			],
			$wc_mock_notices
		);

		$wc_mock_notices = [];
		$not_an_order    = new class(
			[
				'customer_id' => $this->reader_id,
				'status'      => 'active',
			]
		) extends WC_Order {
			/**
			 * A subscription, which WooCommerce also loads as an order.
			 *
			 * @return string
			 */
			public function get_type() {
				return 'shop_subscription';
			}
		};
		$this->assertSame( My_Account_Payment_Return::get_base_url(), $this->follow_return( $not_an_order ) );
		$this->assertSame( [], $wc_mock_notices );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertSame( My_Account_Payment_Return::get_base_url(), $this->follow_return( $renewal ) );
		$this->assertSame( [], $wc_mock_notices );
	}

	/**
	 * A checkout outside the modal returns to My Account only when it started there and
	 * has paid toward an existing subscription. The modal's own thank-you URL, an order
	 * not paid yet, a checkout started anywhere else, and a one-time donation keep
	 * WooCommerce's return.
	 */
	public function test_return_url_changes_only_for_my_account_subscription_payments() {
		$subscription  = $this->make_subscription( self::DONATION_PRODUCT );
		$renewal       = $this->make_order( self::DONATION_PRODUCT, 'processing', [ '_subscription_renewal' => $subscription->get_id() ] );
		$order_receive = 'https://example.test/checkout/order-received/' . $renewal->get_id() . '/';

		$this->assertSame( $order_receive, My_Account_Payment_Return::filter_return_url( $order_receive, $renewal ) );

		$_REQUEST['my_account_checkout'] = '1';
		$this->assertSame( My_Account_Payment_Return::get_return_url( $renewal ), My_Account_Payment_Return::filter_return_url( $order_receive, $renewal ) );

		$unpaid = $this->make_order( self::DONATION_PRODUCT, 'pending', [ '_subscription_renewal' => $subscription->get_id() ] );
		$this->assertSame( $order_receive, My_Account_Payment_Return::filter_return_url( $order_receive, $unpaid ) );

		$modal_receive = $order_receive . '?modal_checkout=1';
		$this->assertSame( $modal_receive, My_Account_Payment_Return::filter_return_url( $modal_receive, $renewal ) );

		$one_time = $this->make_order( self::DONATION_PRODUCT, 'processing' );
		$this->assertSame( $order_receive, My_Account_Payment_Return::filter_return_url( $order_receive, $one_time ) );
	}
}
