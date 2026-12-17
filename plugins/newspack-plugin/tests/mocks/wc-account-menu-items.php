<?php
/**
 * WooCommerce account menu mock.
 *
 * @package Newspack\Tests
 */

if ( ! function_exists( 'wc_get_account_menu_items' ) ) {
	/**
	 * Stub for WooCommerce wc_get_account_menu_items(): the default account menu,
	 * which a test can change through `newspack_test_wc_account_menu_items`.
	 *
	 * @return string[]
	 */
	function wc_get_account_menu_items() {
		return apply_filters(
			'newspack_test_wc_account_menu_items',
			[
				'dashboard'       => 'Dashboard',
				'orders'          => 'Orders',
				'edit-account'    => 'Account details',
				'customer-logout' => 'Log out',
			]
		);
	}
}
