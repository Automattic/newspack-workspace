<?php
/**
 * Subscription refund and cancel as reader abilities.
 *
 * @package Newspack\Tests
 */

namespace Newspack\Tests\Unit\Abilities;

use Newspack\Abilities\Approvals;
use Newspack\Abilities\Audit_Log;

/**
 * Subscription abilities.
 *
 * @group reader-abilities
 */
class Test_Subscription_Abilities extends \WP_UnitTestCase {

	const REFUND = 'newspack/refund-subscription';
	const CANCEL = 'newspack/cancel-subscription';

	/**
	 * The reader the subscription was given to.
	 *
	 * @var int
	 */
	private $recipient_id;

	/**
	 * The subscription's latest paid order.
	 *
	 * @var \WC_Order
	 */
	private $order;

	/**
	 * A gifted subscription.
	 *
	 * @var \WC_Subscription
	 */
	private $subscription;

	/**
	 * Load the WooCommerce mocks.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__, 2 ) . '/mocks/wc-mocks.php';
		require_once dirname( __DIR__, 2 ) . '/mocks/payment-tokens-mocks.php';
		require_once dirname( __DIR__, 2 ) . '/mocks/wcs-gifting-mock.php';
	}

	/**
	 * Reset the mocks and register the abilities.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $orders_database, $wc_mock_refunds, $wc_mock_refund_result, $wc_mock_gateways_by_order;
		$subscriptions_database    = [];
		$orders_database           = [];
		$wc_mock_refunds           = [];
		$wc_mock_refund_result     = null;
		$wc_mock_gateways_by_order = [];
		\WCS_Gifting::$recipients  = [];
		do_action( 'wp_abilities_api_init', \WP_Abilities_Registry::get_instance() );

		$purchaser_id       = self::factory()->user->create();
		$this->recipient_id = self::factory()->user->create();
		$this->order        = new \WC_Order(
			[
				'customer_id' => $purchaser_id,
				'status'      => 'completed',
				'total'       => 100,
				'currency'    => 'USD',
			]
		);
		$this->subscription = wcs_create_subscription(
			[
				'customer_id'    => $purchaser_id,
				'status'         => 'active',
				'total'          => 100,
				'related_orders' => [ 'any' => [ $this->order ] ],
			]
		);
		\WCS_Gifting::$recipients[ $this->subscription->get_id() ] = $this->recipient_id;
		$wc_mock_gateways_by_order[ $this->order->get_id() ]       = new \Mock_Refundable_Gateway();

		$store_staff_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		get_userdata( $store_staff_id )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $store_staff_id );
	}

	/**
	 * Refund subscription refunds the latest payment and cancels, with the
	 * reason staff gave in the cancellation note.
	 */
	public function test_refund_subscription_refunds_the_latest_payment_and_cancels() {
		global $wc_mock_refunds;

		$result = Approvals::approve_and_run(
			self::REFUND,
			[
				'subscription_id' => $this->subscription->get_id(),
				'cancel'          => true,
				'reason'          => 'Charged twice.',
			],
			'k1'
		);

		$this->assertSame( 100.0, (float) $result['refunded'] );
		$this->assertTrue( $result['cancelled'] );
		$this->assertCount( 1, $wc_mock_refunds );
		$this->assertSame( $this->order->get_id(), $wc_mock_refunds[0]['order_id'] );
		$this->assertSame( 'cancelled', $this->subscription->get_status() );
		$this->assertStringEndsWith( 'Reason: Charged twice.', end( $this->subscription->data['status_updates'] )['note'] );

		$row = Audit_Log::get_rows( [ 'outcome' => 'ok' ], 1 )[0];
		$this->assertSame( $this->recipient_id, (int) $row['reader_user_id'], 'The reader is who holds the gift, not who paid for it.' );
	}

	/**
	 * A refund that does not cancel still records the reason staff gave.
	 */
	public function test_a_refund_alone_records_the_reason() {
		Approvals::approve_and_run(
			self::REFUND,
			[
				'subscription_id' => $this->subscription->get_id(),
				'reason'          => 'Charged twice.',
			],
			'k-refund-only'
		);

		$this->assertStringEndsWith( 'Reason: Charged twice.', end( $this->subscription->data['order_notes'] ) );
	}

	/**
	 * A renewal after approval is refused.
	 */
	public function test_a_renewal_after_approval_is_refused() {
		global $wc_mock_refunds;
		$input    = [ 'subscription_id' => $this->subscription->get_id() ];
		$approval = Approvals::request( self::REFUND, $input );
		Approvals::approve( $approval['id'] );

		// A renewal lands: the latest paid order is now a different one.
		$renewal = new \WC_Order(
			[
				'status'   => 'completed',
				'total'    => 100,
				'currency' => 'USD',
			]
		);
		$this->subscription->data['related_orders']['any'][] = $renewal;

		$refused = wp_get_ability( self::REFUND )->execute(
			$input + [
				'approval_id'     => $approval['id'],
				'idempotency_key' => 'k1',
			]
		);
		$this->assertSame( 'newspack_abilities_expectation_changed', $refused->get_error_code() );
		$this->assertEmpty( $wc_mock_refunds );
	}

	/**
	 * Cancel subscription moves no money.
	 */
	public function test_cancel_subscription_moves_no_money() {
		global $wc_mock_refunds;

		$result = Approvals::approve_and_run( self::CANCEL, [ 'subscription_id' => $this->subscription->get_id() ], 'k1' );

		$this->assertTrue( $result['cancelled'] );
		$this->assertNull( $result['refunded'] );
		$this->assertEmpty( $wc_mock_refunds );
		$this->assertSame( 'cancelled', $this->subscription->get_status() );
	}

	/**
	 * A cancellation writes the reason staff gave into the subscription's
	 * note.
	 */
	public function test_cancel_subscription_records_its_reason() {
		Approvals::approve_and_run(
			self::CANCEL,
			[
				'subscription_id' => $this->subscription->get_id(),
				'reason'          => 'Moving abroad.',
			],
			'k1'
		);

		$this->assertStringEndsWith( 'Reason: Moving abroad.', end( $this->subscription->data['status_updates'] )['note'] );
	}
}
