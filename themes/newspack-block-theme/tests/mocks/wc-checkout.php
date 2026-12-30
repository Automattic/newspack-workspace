<?php
/**
 * Mocks of the WooCommerce functions the cart, checkout and order pages use.
 *
 * @package Newspack_Block_Theme
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing

require_once __DIR__ . '/wc-conditionals.php';

function WC() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid
	return (object) [
		'query' => new class() {
			/**
			 * Title of an endpoint.
			 *
			 * @param string $endpoint Endpoint.
			 * @return string
			 */
			public function get_endpoint_title( $endpoint ) {
				return 'order-received' === $endpoint ? 'Order received' : '';
			}
		},
	];
}

function wc_get_account_downloads_columns() {
	return [
		'download-product'   => 'Product',
		'download-remaining' => 'Downloads remaining',
		'download-file'      => 'Download',
	];
}
