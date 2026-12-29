<?php
/**
 * What a running money call has done so far.
 *
 * @package Newspack
 */

namespace Newspack\Abilities;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Leaves a trail that outlives a crash. A call notes on its audit row that it
 * is about to refund, before WooCommerce first saves the refund and again
 * before it asks the gateway, and marks the refund record as its own. After a
 * crash, the two together say how far the call got, and a refund someone made
 * by hand is never taken for the call's. A call that only cancels notes that it
 * is about to.
 */
final class Money_Call {
	/**
	 * Meta key, on refunds: the audit row of the call that made it.
	 */
	const REFUND_META = '_newspack_reader_ability_log_id';

	/**
	 * Audit row of the running call, until it has noted what it is about to do.
	 *
	 * @var int|null
	 */
	private static ?int $log_id = null;

	/**
	 * Order whose refund the running call saved first. A refund of another order
	 * comes from a hook, and is not the call's.
	 *
	 * @var int|null
	 */
	private static ?int $order_id = null;

	/**
	 * Run a money call, noting the refund or cancellation it makes. A money call
	 * can run inside another, from a hook, and leaves the outer one's trail alone.
	 *
	 * @param int      $log_id The call's audit row.
	 * @param callable $run    The call.
	 * @return mixed What the call returned.
	 */
	public static function track( int $log_id, callable $run ) {
		$outer          = [ self::$log_id, self::$order_id ];
		self::$log_id   = $log_id;
		self::$order_id = null;
		add_action( 'woocommerce_before_order_refund_object_save', [ __CLASS__, 'note_first_save' ] );
		add_action( 'woocommerce_create_refund', [ __CLASS__, 'note_refund' ], PHP_INT_MAX, 2 );
		add_action( 'woocommerce_subscription_pre_update_status', [ __CLASS__, 'note_cancellation' ], PHP_INT_MIN, 2 );
		try {
			return $run();
		} finally {
			[ self::$log_id, self::$order_id ] = $outer;
			if ( null === self::$log_id ) {
				remove_action( 'woocommerce_before_order_refund_object_save', [ __CLASS__, 'note_first_save' ] );
				remove_action( 'woocommerce_create_refund', [ __CLASS__, 'note_refund' ], PHP_INT_MAX );
				remove_action( 'woocommerce_subscription_pre_update_status', [ __CLASS__, 'note_cancellation' ], PHP_INT_MIN );
			}
		}
	}

	/**
	 * Note that a refund record is about to exist. WooCommerce saves it once
	 * while it adds up the taxes, before it says it is creating a refund. This
	 * can't stop the refund, because WooCommerce catches exceptions here;
	 * note_refund() can.
	 *
	 * @param \WC_Order_Refund $refund The refund.
	 */
	public static function note_first_save( $refund ): void {
		if ( null !== self::$log_id && null === self::$order_id ) {
			self::$order_id = (int) $refund->get_parent_id();
			Audit_Log::note_progress( self::$log_id, [ 'refund_order_id' => self::$order_id ] );
		}
	}

	/**
	 * Note a refund that WooCommerce is about to ask the gateway for. Only the
	 * first one is the call's own; a later one comes from code that reacts to it.
	 *
	 * @param \WC_Order_Refund $refund The refund.
	 * @param array            $args   Arguments of wc_create_refund().
	 * @throws \Exception When it can't be noted. WooCommerce then deletes the
	 *                    refund and does not ask the gateway.
	 */
	public static function note_refund( $refund, $args ): void {
		if ( null === self::$log_id || ( null !== self::$order_id && (int) $args['order_id'] !== self::$order_id ) ) {
			return;
		}
		$log_id       = self::$log_id;
		self::$log_id = null;
		$is_noted     = Audit_Log::note_progress(
			$log_id,
			[
				'refund_order_id' => (int) $args['order_id'],
				'gateway_refund'  => ! empty( $args['refund_payment'] ),
			]
		);
		if ( ! $is_noted ) {
			throw new \Exception( esc_html__( 'This refund could not be recorded, so it did not run.', 'newspack-plugin' ) );
		}
		$refund->update_meta_data( self::REFUND_META, $log_id );
	}

	/**
	 * Note a cancellation before WooCommerce Subscriptions starts it, because it
	 * drops the next payment date before it saves the status. Skipped once the
	 * call has noted a refund: a full refund can cancel by itself, and an
	 * exception there would make WooCommerce delete a refund that was paid out.
	 *
	 * @param string $old_status Status the subscription leaves.
	 * @param string $new_status Status it moves to.
	 * @throws \Exception When it can't be noted, which stops the cancellation.
	 */
	public static function note_cancellation( $old_status, $new_status ): void {
		if ( null === self::$log_id || 'cancelled' !== $new_status ) {
			return;
		}
		$log_id       = self::$log_id;
		self::$log_id = null;
		if ( ! Audit_Log::note_progress( $log_id, [ 'cancelling' => true ] ) ) {
			throw new \Exception( esc_html__( 'This cancellation could not be recorded, so it did not run.', 'newspack-plugin' ) );
		}
	}

	/**
	 * The refund a crashed call made.
	 *
	 * @param int   $log_id   The call's audit row.
	 * @param array $progress What the call noted.
	 * @return \WC_Order_Refund|WP_Error|null The refund when it went through,
	 *                                        null when the call never got to it,
	 *                                        an error when this site can't tell.
	 */
	public static function find_refund( int $log_id, array $progress ) {
		if ( empty( $progress['refund_order_id'] ) ) {
			return null;
		}
		if ( ! isset( $progress['gateway_refund'] ) ) {
			// It died while WooCommerce was saving the record. No money moved, but
			// a record may be left on the order, so it's not true that nothing ran.
			return self::crashed();
		}
		// Not WC_Order::get_refunds(), which can answer from a cache that the
		// crash left out of date.
		$refunds = wc_get_orders(
			[
				'type'   => 'shop_order_refund',
				'parent' => (int) $progress['refund_order_id'],
				'limit'  => -1,
			]
		);
		foreach ( $refunds as $refund ) {
			if ( (int) $refund->get_meta( self::REFUND_META ) !== $log_id ) {
				continue;
			}
			// WooCommerce sets this once the gateway has returned the money.
			return ! $progress['gateway_refund'] || $refund->get_refunded_payment() ? $refund : self::crashed();
		}
		// WooCommerce deletes the record when the gateway refuses, but so can a
		// person who finds a refund that looks stuck.
		return self::crashed();
	}

	/**
	 * The answer when the call died and this site can't tell what it did.
	 */
	public static function crashed(): WP_Error {
		return new WP_Error(
			'newspack_abilities_call_crashed',
			__( 'The site stopped while this action was running, so it is not known whether it went through. Check the order or subscription in WooCommerce, and any payment with the payment provider, before you try again.', 'newspack-plugin' ),
			[ 'status' => 409 ]
		);
	}

	/**
	 * The answer when the call died before it did anything.
	 */
	public static function never_ran(): WP_Error {
		return new WP_Error(
			'newspack_abilities_call_never_ran',
			__( 'The site stopped before this action did anything. Review it again to run it.', 'newspack-plugin' ),
			[ 'status' => 409 ]
		);
	}
}
