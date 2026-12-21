<?php
/**
 * Keep WooCommerce's cached coupon lookups from outliving deleted coupons.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a deleted coupon's cached code lookup from breaking every request.
 *
 * WooCommerce caches which coupon ID a code belongs to, and clears that entry
 * only when a coupon is deleted through WC_Coupon::delete(). Deleting it any
 * other way, such as Delete Permanently in wp-admin or `wp post delete`, leaves
 * the entry behind in a persistent object cache. Every `new WC_Coupon( $code )`
 * then reads the missing post and throws, so a reader whose cart still holds
 * that code gets a fatal error on My Account and the checkout.
 */
final class WooCommerce_Coupon_Cache {
	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		\add_action( 'deleted_post', [ __CLASS__, 'forget_deleted_coupon' ], 10, 2 );
		\add_filter( 'woocommerce_get_coupon_id_from_code', [ __CLASS__, 'drop_missing_coupon_id' ], 10, 3 );
	}

	/**
	 * The object cache key WooCommerce stores a coupon code's IDs under, or an empty
	 * string when WooCommerce isn't loaded.
	 *
	 * @param string $code Coupon code.
	 * @return string
	 */
	public static function get_cache_key( string $code ): string {
		if ( ! class_exists( 'WC_Cache_Helper' ) || ! function_exists( 'wc_strtolower' ) ) {
			return '';
		}
		return \WC_Cache_Helper::get_cache_prefix( 'coupons' ) . 'coupon_id_from_code_' . md5( \wc_strtolower( $code ) );
	}

	/**
	 * Forget the code of a coupon deleted without WC_Coupon::delete().
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Deleted post.
	 */
	public static function forget_deleted_coupon( $post_id, $post = null ): void {
		if ( ! $post instanceof \WP_Post || 'shop_coupon' !== $post->post_type ) {
			return;
		}
		$key = self::get_cache_key( (string) $post->post_title );
		if ( '' !== $key ) {
			\wp_cache_delete( $key, 'coupons' );
		}
	}

	/**
	 * Look a code up again when its cached ID no longer belongs to a coupon, so the code
	 * reads as a coupon that doesn't exist instead of one WooCommerce can't load.
	 *
	 * @param int    $id      Coupon ID found for the code.
	 * @param string $code    Coupon code.
	 * @param int    $exclude Coupon ID left out of the lookup.
	 * @return int
	 */
	public static function drop_missing_coupon_id( $id, $code, $exclude = 0 ) {
		if ( ! $id || 'shop_coupon' === \get_post_type( (int) $id ) ) {
			return $id;
		}
		$key = self::get_cache_key( (string) $code );
		if ( '' !== $key ) {
			\wp_cache_delete( $key, 'coupons' );
		}
		if ( ! class_exists( 'WC_Data_Store' ) ) {
			return 0;
		}
		$ids = array_diff( array_filter( array_map( 'absint', (array) \WC_Data_Store::load( 'coupon' )->get_ids_by_code( (string) $code ) ) ), [ (int) $exclude ] );
		return absint( current( $ids ) );
	}
}
WooCommerce_Coupon_Cache::init();
