<?php
/**
 * The quantity of a payment for an existing subscription.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Fixes the quantity of a cart item that pays for a subscription the reader already has.
 *
 * To take a renewal, resubscribe or initial payment by hand, WooCommerce Subscriptions
 * puts the subscription's line items back in the cart at their stored quantity. WooCommerce
 * rewrites a renewal order to match the cart, but the subscription keeps its seats, so a
 * reader who lowered the quantity could pay for one seat and renew all of them.
 *
 * This holds for every subscription product, priced by the plan or by the reader. A reader
 * can still remove the item from the cart.
 */
class Subscription_Payment_Quantity {
	/**
	 * Initialize hooks and filters.
	 */
	public static function init(): void {
		if ( ! WooCommerce_Subscriptions::is_active() ) {
			return;
		}
		self::add_filters();
	}

	/**
	 * Register the filters.
	 */
	public static function add_filters(): void {
		add_filter( 'woocommerce_store_api_product_quantity_minimum', [ __CLASS__, 'fix_quantity' ], 20, 3 );
		add_filter( 'woocommerce_store_api_product_quantity_maximum', [ __CLASS__, 'fix_quantity' ], 20, 3 );
		add_filter( 'woocommerce_store_api_product_quantity_editable', [ __CLASS__, 'prevent_quantity_edit' ], 20, 3 );
		add_filter( 'woocommerce_update_cart_validation', [ __CLASS__, 'validate_cart_update' ], 9, 4 );
	}

	/**
	 * Fix the quantity of a payment, as both the lowest and the highest the cart accepts.
	 *
	 * @param int|float   $limit     The minimum or maximum quantity.
	 * @param \WC_Product $product   The product.
	 * @param array|null  $cart_item Cart item, when the product is in the cart.
	 *
	 * @return int|float
	 */
	public static function fix_quantity( $limit, $product = null, $cart_item = null ) {
		return WooCommerce_Subscriptions::is_payment_cart_item( $cart_item ) ? $cart_item['quantity'] : $limit;
	}

	/**
	 * Hide the quantity control of a payment in the block cart.
	 *
	 * @param bool        $can_edit  Whether the quantity can be edited.
	 * @param \WC_Product $product   The product.
	 * @param array|null  $cart_item Cart item, when the product is in the cart.
	 *
	 * @return bool
	 */
	public static function prevent_quantity_edit( $can_edit, $product = null, $cart_item = null ) {
		return WooCommerce_Subscriptions::is_payment_cart_item( $cart_item ) ? false : $can_edit;
	}

	/**
	 * Refuse a new quantity for a payment in the classic cart. Zero removes the item, which is allowed.
	 *
	 * @param bool      $passed        Whether the update passed validation so far.
	 * @param string    $cart_item_key Cart item key.
	 * @param array     $cart_item     Cart item.
	 * @param int|float $quantity      Requested quantity.
	 *
	 * @return bool
	 */
	public static function validate_cart_update( $passed, $cart_item_key, $cart_item, $quantity ) {
		if ( ! $passed || ! WooCommerce_Subscriptions::is_payment_cart_item( $cart_item ) || in_array( (float) $quantity, [ 0.0, (float) $cart_item['quantity'] ], true ) ) {
			return $passed;
		}
		wc_add_notice( __( 'The quantity cannot be changed while paying for an existing subscription.', 'newspack-plugin' ), 'error' );
		return false;
	}
}
