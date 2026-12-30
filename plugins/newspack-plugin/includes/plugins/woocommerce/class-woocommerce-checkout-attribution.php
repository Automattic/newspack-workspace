<?php
/**
 * Keep attribution on orders placed through the WooCommerce Store API.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Carries attribution params from the checkout URL to Store API orders.
 *
 * The checkout form submits these params with the order, in hidden inputs. The Checkout
 * block and the wallet buttons create the order through the Store API, which receives
 * none of them, so they are kept in the customer session from the time the checkout loads.
 *
 * Attribution is last touch within the WooCommerce session: the params of a checkout the
 * reader abandoned can land on a later wallet order, if no other checkout load replaced them.
 */
final class WooCommerce_Checkout_Attribution {
	/**
	 * Session key holding the attribution params of the last checkout load.
	 *
	 * @var string
	 */
	const SESSION_KEY = 'newspack_checkout_attribution';

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		\add_action( 'template_redirect', [ __CLASS__, 'remember_request_params' ], 5 );
		\add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ __CLASS__, 'add_to_order' ] );
	}

	/**
	 * Store the attribution params of a checkout load, in place of any stored before.
	 *
	 * The checkout endpoints, such as order received and order pay, belong to an order that
	 * exists already, so they clear the params instead.
	 */
	public static function remember_request_params(): void {
		if ( ! function_exists( 'WC' ) || ! function_exists( 'is_checkout' ) || ! \is_checkout() || ! \WC()->session ) {
			return;
		}

		$params = \is_wc_endpoint_url() ? [] : self::get_request_params();
		if ( \WC()->session->get( self::SESSION_KEY, [] ) === $params ) {
			return;
		}
		\WC()->session->set( self::SESSION_KEY, empty( $params ) ? null : $params );
	}

	/**
	 * Add the stored params to a Store API order, under the same meta keys as the checkout form.
	 *
	 * WooCommerce saves the order after this hook. An existing order being paid keeps the
	 * attribution it was placed with.
	 *
	 * @param \WC_Order $order Order object.
	 */
	public static function add_to_order( $order ): void {
		if ( ! function_exists( 'WC' ) || ! \WC()->session || \is_wc_endpoint_url( 'order-pay' ) ) {
			return;
		}

		$params = \WC()->session->get( self::SESSION_KEY, [] );
		if ( empty( $params ) || ! is_array( $params ) ) {
			return;
		}

		foreach ( $params as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}

		$utm = [];
		foreach ( WooCommerce_Order_UTM::$params as $param ) {
			if ( isset( $params[ 'utm_' . $param ] ) ) {
				$utm[ $param ] = $params[ 'utm_' . $param ];
			}
		}
		if ( ! empty( $utm ) ) {
			$order->update_meta_data( 'utm', $utm );
		}
	}

	/**
	 * Get the attribution params in the current request's URL.
	 *
	 * @return string[] Param values keyed by name.
	 */
	private static function get_request_params(): array {
		$params = [];
		foreach ( array_keys( Donations::DONATION_ORDER_META_KEYS ) as $key ) {
			// phpcs:disable WordPress.Security.NonceVerification.Recommended
			if ( ! isset( $_GET[ $key ] ) || ! is_string( $_GET[ $key ] ) ) {
				continue;
			}
			$value = \sanitize_text_field( \wp_unslash( $_GET[ $key ] ) );
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
			if ( '' !== $value ) {
				$params[ $key ] = $value;
			}
		}
		return $params;
	}
}
WooCommerce_Checkout_Attribution::init();
