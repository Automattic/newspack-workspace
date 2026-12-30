<?php
/**
 * Mock of WooCommerce's account page conditional.
 *
 * @package Newspack_Block_Theme
 */

/**
 * Whether the current request is for the account page, as set by the test.
 *
 * @return bool
 */
function is_account_page() {
	return ! empty( $GLOBALS['newspack_block_theme_is_account_page'] );
}
