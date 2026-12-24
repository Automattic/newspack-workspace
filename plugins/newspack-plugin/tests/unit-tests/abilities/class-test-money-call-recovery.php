<?php
/**
 * A money call whose site crashed halfway: what repeating its key answers.
 *
 * @package Newspack\Tests
 */

namespace Newspack\Tests\Unit\Abilities;

use Newspack\Abilities\Approvals;
use Newspack\Abilities\Audit_Log;
use Newspack\Abilities\Money_Call;

/**
 * Crash recovery.
 *
 * @group reader-abilities
 */
class Test_Money_Call_Recovery extends \WP_UnitTestCase {

	const REFUND_ORDER = 'newspack/refund-order';
	const REFUND       = 'newspack/refund-subscription';
	const CANCEL       = 'newspack/cancel-subscription';

	const KEY = 'the-key';

	/**
	 * The subscription's latest paid order.
	 *
	 * @var \WC_Order
	 */
	private $order;

	/**
	 * An active subscription.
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
	 * Reset the mocks and sign in as store staff.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $orders_database, $wc_mock_refunds, $wc_mock_refund_result, $wc_mock_gateways_by_order;
		$subscriptions_database = [];
		$orders_database        = [];
		$wc_mock_refunds        = [];
		$wc_mock_refund_result  = null;
		do_action( 'wp_abilities_api_init', \WP_Abilities_Registry::get_instance() );

		$reader_id                 = self::factory()->user->create();
		$this->order               = new \WC_Order(
			[
				'customer_id' => $reader_id,
				'status'      => 'completed',
				'total'       => 100,
				'currency'    => 'USD',
			]
		);
		$this->subscription        = wcs_create_subscription(
			[
				'customer_id'    => $reader_id,
				'status'         => 'active',
				'total'          => 100,
				'related_orders' => [ 'any' => [ $this->order ] ],
			]
		);
		$wc_mock_gateways_by_order = [ $this->order->get_id() => new \Mock_Refundable_Gateway() ];

		$store_staff_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		get_userdata( $store_staff_id )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $store_staff_id );
	}

	/**
	 * Input for one ability.
	 *
	 * @param string $name Ability name.
	 */
	private function input( string $name ): array {
		if ( self::REFUND_ORDER === $name ) {
			return [
				'order_id'       => $this->order->get_id(),
				'amount'         => 20,
				'refund_payment' => true,
			];
		}
		return [ 'subscription_id' => $this->subscription->get_id() ] + ( self::REFUND === $name ? [ 'cancel' => true ] : [] );
	}

	/**
	 * Call an ability with the key.
	 *
	 * @param string $name Ability name.
	 * @param string $key  Idempotency key.
	 */
	private function call( string $name, string $key = self::KEY ) {
		return Approvals::approve_and_run( $name, $this->input( $name ), $key );
	}

	/**
	 * Call an ability on a site that dies when the hook fires: nothing after it
	 * runs, and nothing after it is written.
	 *
	 * @param string $name Ability name.
	 * @param string $hook Where the site dies.
	 * @param string $key  Idempotency key.
	 */
	private function call_and_die_at( string $name, string $hook, string $key = self::KEY ): void {
		$write_nothing = fn( $query ) => preg_match( '/^\s*(UPDATE|INSERT)/i', $query ) ? 'DO 0' : $query;
		$die           = function () use ( $write_nothing ) {
			add_filter( 'query', $write_nothing );
			throw new \Error( 'The site died.' );
		};
		add_action( $hook, $die, 1 );
		try {
			// Core turns an error thrown by the ability into a WP_Error.
			$this->call( $name, $key );
		} catch ( \Error $e ) {
			$this->assertSame( 'The site died.', $e->getMessage() );
		}
		$this->assertNotFalse( has_filter( 'query', $write_nothing ), "The site died at $hook." );
		remove_filter( 'query', $write_nothing );
		remove_action( $hook, $die, 1 );
		$this->assertSame( Audit_Log::OUTCOME_STARTED, Audit_Log::find_by_key( $name, $key )['outcome'], 'The dead call left its row open.' );
	}

	/**
	 * Fire a hook when a call has spent its approval and has done nothing yet.
	 */
	private function announce_spent_approvals(): void {
		add_filter(
			'query',
			function ( $query ) {
				if ( str_starts_with( $query, 'UPDATE' ) && str_contains( $query, Approvals::STATUS_CONSUMED ) ) {
					do_action( 'newspack_test_approval_spent' );
				}
				return $query;
			}
		);
	}

	/**
	 * Where a refund died, and what repeating its key answers.
	 */
	public function refund_crashes(): array {
		$never_ran = 'newspack_abilities_call_never_ran';
		$crashed   = 'newspack_abilities_call_crashed';
		return [
			'order, before the refund'            => [ self::REFUND_ORDER, 'newspack_test_approval_spent', $never_ran, 0 ],
			'order, with its record just saved'   => [ self::REFUND_ORDER, 'woocommerce_create_refund', $crashed, 0 ],
			'order, waiting for the gateway'      => [ self::REFUND_ORDER, 'wc_mock_gateway_refund', $crashed, 1 ],
			'order, after the refund'             => [ self::REFUND_ORDER, 'woocommerce_order_refunded', null, 1 ],
			'subscription, waiting for gateway'   => [ self::REFUND, 'wc_mock_gateway_refund', $crashed, 1 ],
			'subscription, refunded, still there' => [ self::REFUND, 'woocommerce_order_refunded', 'newspack_payments_cancel_failed', 1 ],
			'subscription, while cancelling'      => [ self::REFUND, 'woocommerce_subscription_pre_update_status', 'newspack_payments_cancel_failed', 1 ],
		];
	}

	/**
	 * Repeating the key says what the dead refund did, as often as it is asked,
	 * and never asks for the money again. A refund of the same amount that
	 * someone makes by hand in between changes nothing.
	 *
	 * @dataProvider refund_crashes
	 * @param string      $name    Ability name.
	 * @param string      $hook    Where the site dies.
	 * @param string|null $error   Error code, or null for the first call's result.
	 * @param int         $refunds Refunds the dead call started.
	 */
	public function test_repeating_the_key_says_what_a_dead_refund_did( $name, $hook, $error, $refunds ) {
		global $wc_mock_refunds, $orders_database;
		$this->announce_spent_approvals();
		$this->call_and_die_at( $name, $hook );
		$this->assertCount( $refunds, $wc_mock_refunds );

		$by_hand = new \WC_Order_Refund(
			[
				'parent_id'        => $this->order->get_id(),
				'amount'           => self::REFUND_ORDER === $name ? 20 : 100,
				'refunded_payment' => true,
				'date_created'     => gmdate( 'Y-m-d H:i:s' ),
			]
		);
		// WooCommerce lists the newest refund first.
		array_unshift( $orders_database, array_pop( $orders_database ) );

		$first  = $this->call( $name );
		$second = $this->call( $name );

		$this->assertCount( $refunds, $wc_mock_refunds, 'Repeating the key moved no money.' );
		$this->assertEquals( $first, $second );
		if ( null === $error ) {
			$this->assertSame( 20.0, (float) $first['amount'] );
			$this->assertTrue( $first['gateway_refund'] );
			$this->assertNotSame( $by_hand->get_id(), $first['refund_id'] );
			return;
		}
		$this->assertSame( $error, $first->get_error_code() );
		if ( 'newspack_payments_cancel_failed' === $error ) {
			$this->assertSame( 100.0, (float) $first->get_error_data()['refunded'], 'It says the money moved.' );
			$this->assertFalse( $first->get_error_data()['cancelled'] );
			$this->assertStringContainsString( 'money was returned, but the subscription was not canceled', $first->get_error_message() );
		}
	}

	/**
	 * A PHP error after the refund ends the call but not the request, so the
	 * row is closed as an error. Repeating the key still finds the refund.
	 */
	public function test_a_php_error_after_the_refund_does_not_hide_it() {
		$fail = function () {
			throw new \Error( 'A plugin failed.' );
		};
		add_action( 'woocommerce_order_refunded', $fail );
		$this->assertSame( 'ability_callback_exception', $this->call( self::REFUND_ORDER )->get_error_code() );
		remove_action( 'woocommerce_order_refunded', $fail );

		$this->assertSame( 20.0, (float) $this->call( self::REFUND_ORDER )['amount'] );
		$row = Audit_Log::get_rows( [ 'outcome' => 'ok' ], 1 )[0];
		$this->assertNull( $row['error_code'], 'The record says it went through.' );
	}

	/**
	 * A dead call that got through both steps answers with its result.
	 */
	public function test_a_refund_that_also_cancelled_answers_with_its_result() {
		$this->call_and_die_at( self::REFUND, 'woocommerce_order_refunded' );
		$this->subscription->update_status( 'cancelled' );

		$this->assertEquals(
			[
				'refunded'      => 100.0,
				'gatewayRefund' => true,
				'cancelled'     => true,
			],
			$this->call( self::REFUND )
		);
	}

	/**
	 * Someone can delete a refund that looks stuck, so a refund that was
	 * started and has no record is not proof that no money moved.
	 */
	public function test_a_deleted_refund_is_not_taken_for_one_that_never_ran() {
		global $orders_database;
		$this->call_and_die_at( self::REFUND_ORDER, 'wc_mock_gateway_refund' );
		array_pop( $orders_database );

		$this->assertSame( 'newspack_abilities_call_crashed', $this->call( self::REFUND_ORDER )->get_error_code() );
	}

	/**
	 * A refund that is only recorded asks no gateway, so its record is enough to
	 * say it went through.
	 */
	public function test_a_refund_that_was_only_recorded_is_not_called_uncertain() {
		global $wc_mock_gateways_by_order;
		$wc_mock_gateways_by_order = [];
		$this->call_and_die_at( self::REFUND, 'woocommerce_order_refunded' );

		$answer = $this->call( self::REFUND );
		$this->assertSame( 'newspack_payments_cancel_failed', $answer->get_error_code() );
		$this->assertStringContainsString( 'refund was recorded, but the subscription was not canceled', $answer->get_error_message() );
	}

	/**
	 * A money call that a hook runs inside another one leaves the outer call's
	 * trail alone.
	 */
	public function test_a_call_inside_a_call_does_not_hide_the_outer_refund() {
		add_action( 'woocommerce_before_order_refund_object_save', fn() => Money_Call::track( 0, '__return_null' ), PHP_INT_MIN );
		$this->call_and_die_at( self::REFUND_ORDER, 'wc_mock_gateway_refund' );

		$this->assertSame( 'newspack_abilities_call_crashed', $this->call( self::REFUND_ORDER )->get_error_code() );
	}

	/**
	 * A hook can refund another order while the call's refund is being created.
	 * That refund is not taken for the call's.
	 */
	public function test_a_refund_of_another_order_is_not_the_calls() {
		$other_order = new \WC_Order(
			[
				'status' => 'completed',
				'total'  => 5,
			]
		);
		$refund_it   = function () use ( $other_order, &$refund_it ) {
			remove_action( 'woocommerce_create_refund', $refund_it );
			wc_create_refund(
				[
					'order_id' => $other_order->get_id(),
					'amount'   => 5,
				]
			);
		};
		add_action( 'woocommerce_create_refund', $refund_it );
		$this->call_and_die_at( self::REFUND_ORDER, 'wc_mock_gateway_refund' );

		$this->assertSame( 'newspack_abilities_call_crashed', $this->call( self::REFUND_ORDER )->get_error_code() );
	}

	/**
	 * A cancellation that died before it started never ran. One that started may
	 * have dropped the next payment date, so only the status can say it is done.
	 */
	public function test_a_dead_cancellation_is_told_by_its_note_and_the_status() {
		$this->announce_spent_approvals();
		$this->call_and_die_at( self::CANCEL, 'newspack_test_approval_spent' );
		$repeat = fn() => $this->call( self::CANCEL, 'started' );
		$this->call_and_die_at( self::CANCEL, 'woocommerce_subscription_pre_update_status', 'started' );
		$this->assertSame( 'newspack_abilities_call_crashed', $repeat()->get_error_code() );
		$this->assertSame( 'active', $this->subscription->get_status(), 'Repeating the key cancels nothing.' );

		$this->subscription->update_status( 'cancelled' );
		$this->assertTrue( $repeat()['cancelled'] );
		$this->assertSame( 'newspack_abilities_call_never_ran', $this->call( self::CANCEL )->get_error_code(), 'Someone else cancelled it, not the call that died first.' );
	}

	/**
	 * A row without a trail, such as one written by an earlier version of the
	 * plugin, settles nothing.
	 */
	public function test_a_call_without_a_trail_is_never_said_to_have_done_nothing() {
		$this->call_and_die_at( self::REFUND_ORDER, 'wc_mock_gateway_refund' );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET changes = NULL', Audit_Log::get_table_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$this->assertSame( 'newspack_abilities_call_crashed', $this->call( self::REFUND_ORDER )->get_error_code() );
	}

	/**
	 * While the first call runs, on its own database connection, repeating its
	 * key says so, even though its row looks like a dead call's.
	 */
	public function test_a_running_call_is_reported_as_running() {
		$this->call_and_die_at( self::REFUND_ORDER, 'wc_mock_gateway_refund' );
		add_filter( 'newspack_reader_abilities_money_lock_wait', '__return_zero' );

		$ability = wp_get_ability( self::REFUND_ORDER );
		// The lock's name is a hash that nothing public returns.
		$key_lock_name = new \ReflectionMethod( $ability, 'key_lock_name' );
		$key_lock_name->setAccessible( true );
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$other->query( $other->prepare( 'SELECT GET_LOCK( %s, 0 )', $key_lock_name->invoke( $ability, self::KEY ) ) );

		// The key column ignores case, so the lock has to.
		$this->assertSame( 'newspack_abilities_call_in_progress', $this->call( self::REFUND_ORDER, strtoupper( self::KEY ) )->get_error_code() );

		// The first call's request ends, and its connection with it.
		$other->close();
		add_filter( 'newspack_reader_abilities_money_lock_wait', fn() => 5, 11 );
		$this->assertSame( 'newspack_abilities_call_crashed', $this->call( self::REFUND_ORDER )->get_error_code() );
	}

	/**
	 * A call that turns out to be alive, because it noted something new, is not
	 * settled over.
	 */
	public function test_a_call_that_moved_on_is_not_settled() {
		$this->call_and_die_at( self::REFUND_ORDER, 'wc_mock_gateway_refund' );
		$row = Audit_Log::find_by_key( self::REFUND_ORDER, self::KEY );
		Audit_Log::note_progress( (int) $row['id'], [ 'refund_order_id' => 1 ] );

		$this->assertFalse( Audit_Log::settle( $row, [ 'outcome' => Audit_Log::OUTCOME_ERROR ] ) );
	}

	/**
	 * What a call that lost its lock is about to do.
	 */
	public function calls_that_lost_their_lock(): array {
		return [
			'refund'       => [ self::REFUND_ORDER, 'woocommerce_before_order_refund_object_save' ],
			'cancellation' => [ self::CANCEL, 'woocommerce_subscription_pre_update_status' ],
		];
	}

	/**
	 * A call can lose its lock and still be alive. Once its key has answered
	 * "never ran", it can no longer refund or cancel.
	 *
	 * @dataProvider calls_that_lost_their_lock
	 * @param string $name Ability name.
	 * @param string $hook Fires right before the call acts.
	 */
	public function test_a_call_that_was_said_never_to_run_cannot_act( $name, $hook ) {
		global $wc_mock_refunds;
		$answer      = null;
		$repeat_once = function () use ( $name, $hook, &$answer, &$repeat_once ) {
			remove_action( $hook, $repeat_once, PHP_INT_MIN );
			$answer = $this->call( $name );
		};
		add_action( $hook, $repeat_once, PHP_INT_MIN );

		$first = $this->call( $name );

		$this->assertSame( 'newspack_abilities_call_never_ran', $answer->get_error_code() );
		$this->assertWPError( $first );
		$this->assertEmpty( $wc_mock_refunds, 'No refund reached the gateway.' );
		$this->assertSame( 'active', $this->subscription->get_status() );
	}
}
