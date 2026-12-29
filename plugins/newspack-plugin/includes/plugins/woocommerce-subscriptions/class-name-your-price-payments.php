<?php
/**
 * Payments for existing name-your-price subscriptions.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Lets a reader pay for a name-your-price subscription at the price it already has.
 *
 * To take a renewal, resubscribe or initial payment by hand, WooCommerce Subscriptions
 * puts the subscription's line items back in the cart, and Name Your Price checks them
 * against the product's current minimum and maximum. Those limits rule what a reader may
 * choose to pay for a new plan. Here the price is already set, so a publisher who raises
 * a minimum would otherwise lock out every reader below it.
 *
 * Name Your Price checks when an item is added and again at checkout, through the same
 * limit filters. From 4.0 a reader can also edit a price in the cart. With the limits gone
 * nothing would bound that edit, so it is turned off for these payments.
 *
 * The quantity is fixed too. WooCommerce rewrites a renewal order to match the cart, but the
 * subscription keeps its seats, so a reader could pay for one seat and renew all of them.
 */
class Name_Your_Price_Payments {
	/**
	 * Whether the item being added to the cart takes a payment for an existing subscription.
	 *
	 * @var bool
	 */
	private static bool $is_adding_payment = false;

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
		// Name Your Price runs at 5 on both hooks. Its limit and price filters don't say
		// which cart item they are for, so that is recorded just before and cleared just after.
		add_filter( 'woocommerce_add_to_cart_validation', [ __CLASS__, 'before_validation' ], 4, 6 );
		add_filter( 'woocommerce_add_to_cart_validation', [ __CLASS__, 'after_name_your_price' ], 6 );
		add_filter( 'woocommerce_add_cart_item_data', [ __CLASS__, 'before_add_cart_item_data' ], 4 );
		add_filter( 'woocommerce_add_cart_item_data', [ __CLASS__, 'after_name_your_price' ], 6 );

		add_filter( 'woocommerce_order_again_cart_item_data', [ __CLASS__, 'use_line_item_price' ], 6, 3 );

		add_filter( 'wc_nyp_raw_minimum_price', [ __CLASS__, 'remove_limit' ], 10, 3 );
		add_filter( 'wc_nyp_raw_maximum_price', [ __CLASS__, 'remove_limit' ], 10, 3 );
		add_filter( 'wc_nyp_get_posted_price', [ __CLASS__, 'ignore_requested_value' ] );
		add_filter( 'wc_nyp_get_posted_period', [ __CLASS__, 'ignore_requested_value' ] );

		// Name Your Price 4.0 also refuses the edit itself when this returns false.
		add_filter( 'wc_nyp_show_edit_link_in_cart', [ __CLASS__, 'prevent_price_edit' ], 10, 2 );

		add_filter( 'woocommerce_store_api_product_quantity_minimum', [ __CLASS__, 'fix_quantity' ], 20, 3 );
		add_filter( 'woocommerce_store_api_product_quantity_maximum', [ __CLASS__, 'fix_quantity' ], 20, 3 );
		add_filter( 'woocommerce_store_api_product_quantity_editable', [ __CLASS__, 'prevent_quantity_edit' ], 20, 3 );
		add_filter( 'woocommerce_update_cart_validation', [ __CLASS__, 'validate_cart_update' ], 9, 4 );
	}

	/**
	 * Record whether the item about to be validated is a payment.
	 *
	 * @param bool  $passed         Whether the item passed validation so far.
	 * @param int   $product_id     Product being added.
	 * @param int   $quantity       Requested quantity.
	 * @param int   $variation_id   Variation being added, if any.
	 * @param array $variations     Variation attributes, if any.
	 * @param array $cart_item_data Cart item data, when the caller has any.
	 *
	 * @return bool The unchanged validation result.
	 */
	public static function before_validation( $passed, $product_id = 0, $quantity = 1, $variation_id = 0, $variations = [], $cart_item_data = [] ) {
		self::$is_adding_payment = WooCommerce_Subscriptions::is_payment_cart_item( $cart_item_data );
		return $passed;
	}

	/**
	 * Record whether the item about to get its cart item data is a payment.
	 *
	 * @param array $cart_item_data Cart item data.
	 *
	 * @return array The unchanged cart item data.
	 */
	public static function before_add_cart_item_data( $cart_item_data ) {
		self::$is_adding_payment = WooCommerce_Subscriptions::is_payment_cart_item( $cart_item_data );
		return $cart_item_data;
	}

	/**
	 * Clear the record once Name Your Price has run.
	 *
	 * @param mixed $value The filtered value.
	 *
	 * @return mixed The unchanged value.
	 */
	public static function after_name_your_price( $value ) {
		self::$is_adding_payment = false;
		return $value;
	}

	/**
	 * Take the unit price of a payment from its line item, so the total matches the order's.
	 *
	 * Name Your Price 4.0 prefers the price stored at checkout, which goes stale when staff
	 * edit the line item. With no stored price, as on migrated subscriptions, it rounds the
	 * unit price to cents, and a $1,100 order for 14 seats comes to $1,099.98.
	 *
	 * @param array                  $cart_item_data Cart item data.
	 * @param \WC_Order_Item_Product $line_item      The line item being paid for.
	 * @param \WC_Abstract_Order     $order          The order or subscription it belongs to.
	 *
	 * @return array Cart item data.
	 */
	public static function use_line_item_price( $cart_item_data, $line_item, $order ) {
		if ( ! isset( $cart_item_data['nyp'] ) || ! WooCommerce_Subscriptions::is_payment_cart_item( $cart_item_data ) ) {
			return $cart_item_data;
		}

		// A first order's subtotal can include a sign-up fee or leave out a trial. The subscription's doesn't.
		if ( ! empty( $cart_item_data['subscription_initial_payment'] ) ) {
			$line_item = self::get_subscription_line_item( $line_item, $order );
		}

		$product = $line_item ? $line_item->get_product() : null;
		if ( ! $product || $line_item->get_quantity() <= 0 ) {
			return $cart_item_data;
		}

		// Use the line's own tax, as WooCommerce Subscriptions does. The store's rate can differ from the reader's.
		$line_price = (float) $line_item->get_subtotal();
		if ( $product->is_taxable() && $order->get_prices_include_tax() ) {
			$line_price += array_sum( $line_item->get_taxes()['subtotal'] ?? [] );
		}
		$cart_item_data['nyp'] = round( $line_price, wc_get_price_decimals() ) / $line_item->get_quantity();
		return $cart_item_data;
	}

	/**
	 * Get the subscription line item that a first order's line item started.
	 *
	 * @param \WC_Order_Item_Product $line_item The order's line item.
	 * @param \WC_Order              $order     The first order.
	 *
	 * @return \WC_Order_Item_Product|null Null unless exactly one line item has the product.
	 */
	private static function get_subscription_line_item( $line_item, $order ) {
		$product_id = wcs_get_canonical_product_id( $line_item );
		$matches    = [];
		foreach ( wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'parent' ] ) as $subscription ) {
			foreach ( $subscription->get_items() as $subscription_line_item ) {
				if ( wcs_get_canonical_product_id( $subscription_line_item ) === $product_id ) {
					$matches[] = $subscription_line_item;
				}
			}
		}
		return 1 === count( $matches ) ? $matches[0] : null;
	}

	/**
	 * Remove a minimum or maximum price from a payment for an existing subscription.
	 *
	 * @param string|false     $limit      The product's minimum or maximum price, or false when it has none.
	 * @param int              $product_id Product ID.
	 * @param \WC_Product|null $product    The product.
	 *
	 * @return string|false The limit, or false for a payment.
	 */
	public static function remove_limit( $limit, $product_id = 0, $product = null ) {
		return self::$is_adding_payment || self::is_payment_in_cart( $product ) ? false : $limit;
	}

	/**
	 * Ignore a price or billing period sent in the request while a payment is added.
	 *
	 * Name Your Price before 4.0 lets it replace the subscription's own, and with the
	 * limits removed nothing else would stop a reader from paying less.
	 *
	 * @param string $value The requested value.
	 *
	 * @return string The value, or an empty string for a payment.
	 */
	public static function ignore_requested_value( $value ) {
		return self::$is_adding_payment ? '' : $value;
	}

	/**
	 * Stop a reader from editing the price of a payment in the cart.
	 *
	 * @param bool  $can_edit  Whether the price can be edited.
	 * @param array $cart_item Cart item.
	 *
	 * @return bool
	 */
	public static function prevent_price_edit( $can_edit, $cart_item = [] ) {
		return WooCommerce_Subscriptions::is_payment_cart_item( $cart_item ) ? false : $can_edit;
	}

	/**
	 * Whether a cart item is a payment for a name-your-price subscription.
	 *
	 * @param array|null $cart_item Cart item.
	 *
	 * @return bool
	 */
	private static function is_name_your_price_payment( $cart_item ): bool {
		return isset( $cart_item['nyp'] ) && WooCommerce_Subscriptions::is_payment_cart_item( $cart_item );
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
		return self::is_name_your_price_payment( $cart_item ) ? $cart_item['quantity'] : $limit;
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
		return self::is_name_your_price_payment( $cart_item ) ? false : $can_edit;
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
		if ( ! $passed || ! self::is_name_your_price_payment( $cart_item ) || in_array( (float) $quantity, [ 0.0, (float) $cart_item['quantity'] ], true ) ) {
			return $passed;
		}
		wc_add_notice( __( 'The quantity cannot be changed while paying for an existing subscription.', 'newspack-plugin' ), 'error' );
		return false;
	}

	/**
	 * Whether a product object belongs to a cart item that is a payment.
	 *
	 * Compares the object and not the product ID, because the same cart can hold a new
	 * purchase of the same product.
	 *
	 * @param \WC_Product|null $product The product.
	 *
	 * @return bool
	 */
	private static function is_payment_in_cart( $product ): bool {
		if ( ! $product || ! function_exists( 'WC' ) || empty( WC()->cart->cart_contents ) ) {
			return false;
		}
		foreach ( WC()->cart->cart_contents as $cart_item ) {
			if ( isset( $cart_item['data'] ) && $cart_item['data'] === $product ) {
				return WooCommerce_Subscriptions::is_payment_cart_item( $cart_item );
			}
		}
		return false;
	}
}
