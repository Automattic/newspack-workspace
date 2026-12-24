<?php
/**
 * Reader abilities on WooCommerce orders.
 *
 * @package Newspack
 */

namespace Newspack\Abilities;

use Newspack\Subscribers_Payments;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Order refund. Any paid order, donation or not.
 */
final class Order_Abilities {
	const REFUND = 'newspack/refund-order';

	/**
	 * Register, when WooCommerce is there.
	 */
	public static function register() {
		if ( ! function_exists( 'wc_get_order' ) || ! function_exists( 'wc_create_refund' ) ) {
			return;
		}

		Registry::register(
			self::REFUND,
			[
				'label'            => __( 'Refund order', 'newspack-plugin' ),
				'description'      => __( 'Refund a paid order, in full or in part. The caller chooses whether the payment gateway returns the money or the refund is only recorded.', 'newspack-plugin' ),
				'tier'             => Registry::TIER_MONEY,
				'input_schema'     => [
					'type'       => 'object',
					'properties' => [
						'order_id'       => [
							'type'    => 'integer',
							'minimum' => 1,
						],
						'amount'         => [
							'type'             => 'number',
							'exclusiveMinimum' => true,
							'minimum'          => 0,
							'description'      => 'Defaults to everything left to refund on the order.',
						],
						'refund_payment' => [
							'type'        => 'boolean',
							'description' => 'True: the gateway returns the money. False: the refund is recorded only.',
						],
						'reason'         => [ 'type' => 'string' ],
					],
					'required'   => [ 'order_id', 'refund_payment' ],
				],
				'output_schema'    => [
					'type'       => 'object',
					'properties' => [
						'refund_id'      => [ 'type' => 'integer' ],
						'order_id'       => [ 'type' => 'integer' ],
						'amount'         => [ 'type' => 'number' ],
						'currency'       => [ 'type' => 'string' ],
						'gateway_refund' => [ 'type' => 'boolean' ],
					],
				],
				'reader'           => [ __CLASS__, 'order_reader' ],
				'preflight'        => [ __CLASS__, 'refund_preflight' ],
				'changes'          => fn( $input, $output ) => $output,
				'execute_callback' => [ __CLASS__, 'execute_refund' ],
				'recover'          => [ __CLASS__, 'recover_refund' ],
			]
		);
	}

	/**
	 * The order's customer.
	 *
	 * @param array $input Input.
	 */
	public static function order_reader( array $input ): array {
		$order = wc_get_order( (int) ( $input['order_id'] ?? 0 ) );
		return [
			'user_id'     => $order ? (int) $order->get_customer_id() : 0,
			'object_type' => 'order',
			'object_id'   => (int) ( $input['order_id'] ?? 0 ),
		];
	}

	/**
	 * What a refund will do: which order, how much, in which currency, and
	 * how much the order has left. A refund that changed the balance since a
	 * person approved this changes the result, and the call is refused.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function refund_preflight( array $input ) {
		$order = wc_get_order( (int) $input['order_id'] );
		if ( ! $order || 'shop_order' !== $order->get_type() ) {
			return new WP_Error( 'newspack_refund_order_not_found', __( 'Order not found.', 'newspack-plugin' ), [ 'status' => 404 ] );
		}
		if ( ! $order->is_paid() ) {
			return new WP_Error( 'newspack_refund_order_not_paid', __( 'Only a paid order can be refunded.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}
		$decimals  = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
		$remaining = round( (float) $order->get_total() - (float) $order->get_total_refunded(), $decimals );
		$amount    = isset( $input['amount'] ) ? round( (float) $input['amount'], $decimals ) : $remaining;
		if ( $amount <= 0 || $amount > $remaining ) {
			return new WP_Error(
				'newspack_refund_exceeds_remaining',
				/* translators: %s: amount left to refund. */
				sprintf( __( 'The refund must be more than zero and at most %s, what is left on the order.', 'newspack-plugin' ), $remaining ),
				[ 'status' => 400 ]
			);
		}
		if ( ! empty( $input['refund_payment'] ) ) {
			$gateway = function_exists( 'wc_get_payment_gateway_by_order' ) ? wc_get_payment_gateway_by_order( $order ) : false;
			if ( ! $gateway || ! $gateway->supports( 'refunds' ) ) {
				return new WP_Error( 'newspack_refund_gateway_unsupported', __( 'This order\'s payment gateway cannot return the money. Record the refund only, and return the money by other means.', 'newspack-plugin' ), [ 'status' => 400 ] );
			}
		}
		return [
			'order_id'  => $order->get_id(),
			'currency'  => (string) $order->get_currency(),
			'remaining' => $remaining,
			'amount'    => $amount,
		];
	}

	/**
	 * Refund the order.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function execute_refund( array $input ) {
		$plan = self::refund_preflight( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$refund_payment = ! empty( $input['refund_payment'] );
		$refund         = wc_create_refund(
			[
				'order_id'       => $plan['order_id'],
				'amount'         => $plan['amount'],
				'reason'         => isset( $input['reason'] ) ? sanitize_text_field( $input['reason'] ) : '',
				'refund_payment' => $refund_payment,
				'restock_items'  => false,
			]
		);
		if ( is_wp_error( $refund ) ) {
			return new WP_Error( $refund->get_error_code(), $refund->get_error_message(), [ 'status' => 400 ] );
		}
		$order = wc_get_order( $plan['order_id'] );
		$order->add_order_note(
			sprintf(
				/* translators: 1: refunded amount and currency, 2: who refunded it. */
				__( 'Refunded %1$s via Newspack by %2$s.', 'newspack-plugin' ),
				Subscribers_Payments::format_note_amount( $plan['amount'], $order ),
				Actor::label()
			)
		);
		return [
			'refund_id'      => method_exists( $refund, 'get_id' ) ? (int) $refund->get_id() : 0,
			'order_id'       => $plan['order_id'],
			'amount'         => (float) $plan['amount'],
			'currency'       => $plan['currency'],
			'gateway_refund' => $refund_payment,
		];
	}

	/**
	 * What a refund did before the site crashed.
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
		return [
			'refund_id'      => (int) $refund->get_id(),
			'order_id'       => (int) $input['order_id'],
			'amount'         => (float) $refund->get_amount(),
			'currency'       => (string) $refund->get_currency(),
			'gateway_refund' => (bool) $progress['gateway_refund'],
		];
	}
}
