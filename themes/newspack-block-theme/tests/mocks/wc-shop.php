<?php
/**
 * Mocks of the WooCommerce functions the shop templates ask about the current page.
 *
 * @package Newspack_Block_Theme
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing

require_once __DIR__ . '/wc-conditionals.php';

function is_shop() {
	return 'shop' === ( $GLOBALS['newspack_block_theme_shop_page'] ?? '' );
}

function is_product() {
	return 'product' === ( $GLOBALS['newspack_block_theme_shop_page'] ?? '' );
}

function wc_get_page_id( $page ) {
	return $GLOBALS['newspack_block_theme_wc_pages'][ $page ] ?? -1;
}

function wc_get_cart_url() {
	return 'https://example.org/cart/';
}

function wc_get_product() {
	return new class() {
		/**
		 * Number of reviews.
		 *
		 * @return int
		 */
		public function get_review_count() {
			return $GLOBALS['newspack_block_theme_review_count'] ?? 0;
		}
	};
}
