<?php // phpcs:ignoreFile
/**
 * A stand-in for the WooCommerce Name Your Price plugin's helper class, which reads
 * the product's `_nyp` flag as the plugin does, and the WooCommerce price helpers the
 * name-your-price amount field prints with.
 *
 * Only require this from a test annotated `@runInSeparateProcess`: defining the class
 * in the main suite process would tell every later test that the plugin is active.
 *
 * @package Newspack\Tests
 */

if ( ! class_exists( 'WC_Name_Your_Price_Helpers' ) ) {
	/**
	 * Name Your Price helpers.
	 */
	class WC_Name_Your_Price_Helpers {
		/**
		 * Whether a product is name-your-price.
		 *
		 * @param \WC_Product|int $product Product or ID.
		 * @return bool
		 */
		public static function is_nyp( $product ) {
			$product = is_numeric( $product ) ? wc_get_product( $product ) : $product;
			return $product && 'yes' === $product->get_meta( '_nyp' );
		}

		/**
		 * Suggested price.
		 *
		 * @param \WC_Product|int $product Product or ID.
		 * @return string
		 */
		public static function get_suggested_price( $product ) {
			$product = is_numeric( $product ) ? wc_get_product( $product ) : $product;
			return $product ? (string) $product->get_meta( '_suggested_price' ) : '';
		}

		/**
		 * Minimum price.
		 *
		 * @param \WC_Product|int $product Product or ID.
		 * @return string
		 */
		public static function get_minimum_price( $product ) {
			$product = is_numeric( $product ) ? wc_get_product( $product ) : $product;
			return $product ? (string) $product->get_meta( '_min_price' ) : '';
		}
	}
}

if ( ! function_exists( 'get_woocommerce_currency_symbol' ) ) {
	/**
	 * Currency symbol.
	 *
	 * @return string
	 */
	function get_woocommerce_currency_symbol() {
		return '$';
	}
}

if ( ! function_exists( 'wc_get_price_decimals' ) ) {
	/**
	 * Price decimals.
	 *
	 * @return int
	 */
	function wc_get_price_decimals() {
		return 2;
	}
}
