<?php
/**
 * Reader abilities on WooCommerce subscriptions.
 *
 * @package Newspack
 */

namespace Newspack\Abilities;

use Newspack\Subscribers_Payments;
use Newspack\WooCommerce_Subscriptions_Gifting;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Refund a subscription's latest payment, and cancel a subscription. Any
 * subscription: donations, plans, gifts and groups alike. Both run through
 * the same code as the Subscribers screens' refund route.
 */
final class Subscription_Abilities {
	const REFUND = 'newspack/refund-subscription';
	const CANCEL = 'newspack/cancel-subscription';

	/**
	 * Register, when WooCommerce Subscriptions is there.
	 */
	public static function register() {
		if ( ! function_exists( 'wcs_get_subscription' ) || ! function_exists( 'wc_create_refund' ) ) {
			return;
		}

		$output_schema = [
			'type'       => 'object',
			'properties' => [
				'refunded'      => [ 'type' => [ 'number', 'null' ] ],
				'gatewayRefund' => [ 'type' => 'boolean' ],
				'cancelled'     => [ 'type' => 'boolean' ],
			],
		];

		Registry::register(
			self::REFUND,
			[
				'label'            => __( 'Refund subscription payment', 'newspack-plugin' ),
				'description'      => __( 'Refund the latest paid order of an active subscription, and optionally cancel the subscription. The payment gateway returns the money when it can; otherwise the refund is recorded only.', 'newspack-plugin' ),
				'tier'             => Registry::TIER_MONEY,
				'input_schema'     => [
					'type'       => 'object',
					'properties' => [
						'subscription_id' => [
							'type'    => 'integer',
							'minimum' => 1,
						],
						'cancel'          => [
							'type'    => 'boolean',
							'default' => false,
						],
						'reason'          => Registry::reason_schema(),
					],
					'required'   => [ 'subscription_id' ],
				],
				'output_schema'    => $output_schema,
				'reader'           => [ __CLASS__, 'subscription_reader' ],
				'preflight'        => [ __CLASS__, 'refund_preflight' ],
				'changes'          => [ __CLASS__, 'changes' ],
				'execute_callback' => [ __CLASS__, 'execute_refund' ],
				'recover'          => [ __CLASS__, 'recover_refund' ],
			]
		);

		Registry::register(
			self::CANCEL,
			[
				'label'            => __( 'Cancel subscription', 'newspack-plugin' ),
				'description'      => __( 'Cancel a subscription, with no refund. Renewals stop.', 'newspack-plugin' ),
				'tier'             => Registry::TIER_MONEY,
				'input_schema'     => [
					'type'       => 'object',
					'properties' => [
						'subscription_id' => [
							'type'    => 'integer',
							'minimum' => 1,
						],
						'reason'          => Registry::reason_schema(),
					],
					'required'   => [ 'subscription_id' ],
				],
				'output_schema'    => $output_schema,
				'reader'           => [ __CLASS__, 'subscription_reader' ],
				'preflight'        => [ __CLASS__, 'cancel_preflight' ],
				'changes'          => [ __CLASS__, 'changes' ],
				'execute_callback' => [ __CLASS__, 'execute_cancel' ],
				'recover'          => [ __CLASS__, 'recover_cancel' ],
			]
		);
	}

	/**
	 * The subscription's holder: the gift recipient, otherwise the customer.
	 *
	 * @param array $input Input.
	 */
	public static function subscription_reader( array $input ): array {
		$subscription = wcs_get_subscription( (int) ( $input['subscription_id'] ?? 0 ) );
		return [
			'user_id'     => $subscription ? WooCommerce_Subscriptions_Gifting::get_holder_id( $subscription ) : 0,
			'object_type' => 'subscription',
			'object_id'   => (int) ( $input['subscription_id'] ?? 0 ),
		];
	}

	/**
	 * What a refund will do: which order, how much, and whether it cancels.
	 * A renewal or another refund since approval changes this.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function refund_preflight( array $input ) {
		$subscription = self::subscription( $input );
		if ( is_wp_error( $subscription ) ) {
			return $subscription;
		}
		if ( ! $subscription->has_status( [ 'active', 'pending-cancel' ] ) ) {
			return new WP_Error( 'newspack_payments_not_refundable', __( 'Only an active subscription can be refunded.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}
		$order = Subscribers_Payments::latest_refundable_order( $subscription );
		if ( ! $order ) {
			return new WP_Error( 'newspack_payments_no_refundable_order', __( 'There is no paid order left to refund on this subscription.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}
		$cancel = ! empty( $input['cancel'] );
		if ( $cancel && ! $subscription->can_be_updated_to( 'cancelled' ) ) {
			return self::cannot_cancel();
		}
		$gateway = function_exists( 'wc_get_payment_gateway_by_order' ) ? wc_get_payment_gateway_by_order( $order ) : false;
		return [
			'subscription_id' => $subscription->get_id(),
			'status'          => $subscription->get_status(),
			'order_id'        => $order->get_id(),
			// Whether the reader gets money back, or the refund is recorded only:
			// the person approving sees which.
			'gateway_refund'  => (bool) ( $gateway && $gateway->supports( 'refunds' ) ),
			'amount'          => Subscribers_Payments::order_remaining( $order ),
			'currency'        => (string) $order->get_currency(),
			'cancel'          => $cancel,
		];
	}

	/**
	 * What a cancellation will do: the status it moves from.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function cancel_preflight( array $input ) {
		$subscription = self::subscription( $input );
		if ( is_wp_error( $subscription ) ) {
			return $subscription;
		}
		if ( ! $subscription->has_status( 'cancelled' ) && ! $subscription->can_be_updated_to( 'cancelled' ) ) {
			return self::cannot_cancel();
		}
		return [
			'subscription_id' => $subscription->get_id(),
			'status'          => $subscription->get_status(),
		];
	}

	/**
	 * Refund, and cancel if asked.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function execute_refund( array $input ) {
		$plan = self::refund_preflight( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		return Subscribers_Payments::refund_and_cancel( wcs_get_subscription( $plan['subscription_id'] ), true, $plan['cancel'], $plan['amount'], Actor::label(), $input['reason'] ?? '' );
	}

	/**
	 * Cancel.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function execute_cancel( array $input ) {
		$plan = self::cancel_preflight( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		return Subscribers_Payments::refund_and_cancel( wcs_get_subscription( $plan['subscription_id'] ), false, true, null, Actor::label(), $input['reason'] ?? '' );
	}

	/**
	 * What a refund did before the site crashed. The cancellation comes after
	 * the refund, so without a refund there is none.
	 *
	 * @param array $input    Input.
	 * @param int   $log_id   The call's audit row.
	 * @param array $progress What the call noted.
	 * @return array|WP_Error|null
	 */
	public static function recover_refund( array $input, int $log_id, array $progress ) {
		$refund = Money_Call::find_refund( $log_id, $progress );
		if ( ! $refund || is_wp_error( $refund ) ) {
			return $refund;
		}
		$subscription = wcs_get_subscription( (int) $input['subscription_id'] );
		$result       = [
			'refunded'      => (float) $refund->get_amount(),
			'gatewayRefund' => (bool) $progress['gateway_refund'],
			'cancelled'     => $subscription && $subscription->has_status( 'cancelled' ),
		];
		if ( ! empty( $input['cancel'] ) && ! $result['cancelled'] ) {
			// The same error as a cancellation that failed after the refund. The
			// ability words it from what was done.
			return new WP_Error( 'newspack_payments_cancel_failed', '', $result );
		}
		return $result;
	}

	/**
	 * What a cancellation did before the site crashed: the subscription's
	 * status says it, once the call noted that it started. A started one without
	 * that status may have dropped the next payment date already.
	 *
	 * @param array $input    Input.
	 * @param int   $log_id   The call's audit row.
	 * @param array $progress What the call noted.
	 * @return array|WP_Error|null
	 */
	public static function recover_cancel( array $input, int $log_id, array $progress ) {
		if ( empty( $progress['cancelling'] ) ) {
			return null;
		}
		$subscription = self::subscription( $input );
		if ( is_wp_error( $subscription ) || ! $subscription->has_status( 'cancelled' ) ) {
			return Money_Call::crashed();
		}
		return [
			'refunded'      => null,
			'gatewayRefund' => false,
			'cancelled'     => true,
		];
	}

	/**
	 * What changed, for the audit row: what was refunded and whether the
	 * subscription was cancelled.
	 *
	 * @param array $input  Input.
	 * @param array $output Output.
	 */
	public static function changes( array $input, array $output ): array {
		return array_merge( [ 'subscription_id' => (int) $input['subscription_id'] ], $output );
	}

	/**
	 * The subscription the input names.
	 *
	 * @param array $input Input.
	 * @return \WC_Subscription|WP_Error
	 */
	private static function subscription( array $input ) {
		$subscription = wcs_get_subscription( (int) ( $input['subscription_id'] ?? 0 ) );
		if ( ! $subscription ) {
			return new WP_Error( 'newspack_payments_subscription_not_found', __( 'Subscription not found.', 'newspack-plugin' ), [ 'status' => 404 ] );
		}
		return $subscription;
	}

	/**
	 * The refusal for a subscription WooCommerce will not cancel.
	 */
	private static function cannot_cancel(): WP_Error {
		return new WP_Error( 'newspack_payments_cannot_cancel', __( 'This subscription cannot be canceled in its current state.', 'newspack-plugin' ), [ 'status' => 400 ] );
	}
}
