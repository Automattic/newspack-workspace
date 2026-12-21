<?php
/**
 * Tests that a deleted coupon's cached code lookup can't outlive the coupon.
 *
 * @package Newspack\Tests
 */

use Newspack\WooCommerce_Coupon_Cache;

/**
 * A reader whose cart still holds the code of a deleted coupon must still load
 * My Account and the checkout.
 *
 * WooCommerce isn't loaded in this suite. The tests that need its cache key stub
 * WC_Cache_Helper and wc_strtolower() in a separate process, so the stubs can't
 * flip the class_exists() gates for later tests in the run.
 *
 * @group WooCommerce_Coupon_Cache
 */
class Newspack_Test_WooCommerce_Coupon_Cache extends WP_UnitTestCase {
	/**
	 * Stub the WooCommerce helpers that build the cache key, in this process only.
	 */
	private function stub_cache_helpers() {
		if ( ! $this->isInIsolation() ) {
			$this->fail( 'stub_cache_helpers() may only be called from @runInSeparateProcess tests.' );
		}
		if ( ! class_exists( 'WC_Cache_Helper' ) ) {
			eval( 'class WC_Cache_Helper { public static function get_cache_prefix( $group ) { return "wc_cache_1_"; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
		}
		if ( ! function_exists( 'wc_strtolower' ) ) {
			eval( 'function wc_strtolower( $string ) { return strtolower( $string ); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
		}
	}

	/**
	 * A code whose cached ID no longer belongs to a coupon reads as no coupon, while a
	 * coupon that exists keeps its ID.
	 */
	public function test_code_of_a_deleted_coupon_finds_no_coupon() {
		$coupon_id = self::factory()->post->create( [ 'post_type' => 'shop_coupon' ] );
		$deleted   = self::factory()->post->create( [ 'post_type' => 'shop_coupon' ] );
		wp_delete_post( $deleted, true );
		$page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );

		$this->assertSame( $coupon_id, apply_filters( 'woocommerce_get_coupon_id_from_code', $coupon_id, 'save20', 0 ) );
		$this->assertSame( 0, apply_filters( 'woocommerce_get_coupon_id_from_code', $deleted, 'save20', 0 ) );
		$this->assertSame( 0, apply_filters( 'woocommerce_get_coupon_id_from_code', $page_id, 'save20', 0 ) );
		$this->assertSame( 0, apply_filters( 'woocommerce_get_coupon_id_from_code', 0, 'save20', 0 ) );
	}

	/**
	 * Deleting a coupon without WC_Coupon::delete(), as Delete Permanently does, forgets
	 * its cached code; deleting another post leaves the cache alone.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_deleting_a_coupon_forgets_its_code() {
		$this->stub_cache_helpers();
		$coupon_id = self::factory()->post->create(
			[
				'post_type'  => 'shop_coupon',
				'post_title' => 'Save20',
			]
		);
		$key       = WooCommerce_Coupon_Cache::get_cache_key( 'save20' );
		wp_cache_set( $key, [ $coupon_id ], 'coupons' );

		wp_delete_post( self::factory()->post->create(), true );
		$this->assertSame( [ $coupon_id ], wp_cache_get( $key, 'coupons' ) );

		wp_delete_post( $coupon_id, true );
		$this->assertFalse( wp_cache_get( $key, 'coupons' ) );
	}

	/**
	 * A cached code left over from a coupon deleted before this fix is forgotten the
	 * next time the code is looked up.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_stale_cached_code_is_forgotten_on_lookup() {
		$this->stub_cache_helpers();
		$key = WooCommerce_Coupon_Cache::get_cache_key( 'save20' );
		wp_cache_set( $key, [ PHP_INT_MAX ], 'coupons' );

		$this->assertSame( 0, apply_filters( 'woocommerce_get_coupon_id_from_code', PHP_INT_MAX, 'save20', 0 ) );
		$this->assertFalse( wp_cache_get( $key, 'coupons' ) );
	}
}
