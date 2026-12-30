<?php
/**
 * Mocks of the WooCommerce functions the shop templates ask about the current page.
 *
 * @package Newspack_Block_Theme
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing

function is_woocommerce() {
	return ! empty( $GLOBALS['newspack_block_theme_shop_page'] );
}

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
