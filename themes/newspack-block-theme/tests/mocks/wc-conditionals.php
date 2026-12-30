<?php
/**
 * Mocks of WooCommerce's page conditionals. Each answers true when the test lists it
 * in `$GLOBALS['newspack_block_theme_wc_conditionals']`.
 *
 * @package Newspack_Block_Theme
 */

/**
 * Whether the test says a conditional is true.
 *
 * @param string $name Conditional name.
 * @return bool
 */
function newspack_block_theme_mock_conditional( $name ) {
	return in_array( $name, $GLOBALS['newspack_block_theme_wc_conditionals'] ?? [], true );
}

/**
 * Whether the request is for the account page.
 *
 * @return bool
 */
function is_account_page() {
	return newspack_block_theme_mock_conditional( 'is_account_page' );
}

/**
 * Whether the request is for the shop, a product or a product taxonomy.
 *
 * @return bool
 */
function is_woocommerce() {
	return newspack_block_theme_mock_conditional( 'is_woocommerce' );
}

/**
 * Whether the request is for the cart.
 *
 * @return bool
 */
function is_cart() {
	return newspack_block_theme_mock_conditional( 'is_cart' );
}

/**
 * Whether the request is for checkout.
 *
 * @return bool
 */
function is_checkout() {
	return newspack_block_theme_mock_conditional( 'is_checkout' );
}

/**
 * Whether the request is for paying for an order.
 *
 * @return bool
 */
function is_checkout_pay_page() {
	return newspack_block_theme_mock_conditional( 'is_checkout_pay_page' );
}

/**
 * Whether the store notice shows on every page.
 *
 * @return bool
 */
function is_store_notice_showing() {
	return newspack_block_theme_mock_conditional( 'is_store_notice_showing' );
}
