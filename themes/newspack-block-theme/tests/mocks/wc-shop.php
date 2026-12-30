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

function wc_get_product( $product_id = 0 ) {
	return new class( $product_id ) {
		/**
		 * Product ID.
		 *
		 * @var int
		 */
		private $id;

		/**
		 * Constructor.
		 *
		 * @param int $id Product ID.
		 */
		public function __construct( $id ) {
			$this->id = $id;
		}

		/**
		 * Product ID.
		 *
		 * @return int
		 */
		public function get_id() {
			return $this->id;
		}

		/**
		 * Number of reviews.
		 *
		 * @return int
		 */
		public function get_review_count() {
			return $GLOBALS['newspack_block_theme_review_count'] ?? 0;
		}

		/**
		 * Products the publisher linked to this one.
		 *
		 * @return int[]
		 */
		public function get_upsell_ids() {
			return $GLOBALS['newspack_block_theme_upsells'] ?? [];
		}
	};
}

function wc_products_array_filter_visible( $product ) {
	return ! in_array( $product->get_id(), $GLOBALS['newspack_block_theme_hidden_products'] ?? [], true );
}

function is_product_category() {
	return 'category' === ( $GLOBALS['newspack_block_theme_shop_page'] ?? '' );
}
