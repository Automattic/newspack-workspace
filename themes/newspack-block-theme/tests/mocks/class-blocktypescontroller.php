<?php
/**
 * Mock of the WooCommerce Blocks class that registers most of its internal patterns on `wp_loaded`.
 *
 * @package Newspack_Block_Theme
 */

namespace Automattic\WooCommerce\Blocks;

/**
 * Mock class.
 */
class BlockTypesController {
	/**
	 * The patterns WooCommerce's templates and default pages reference.
	 */
	const PATTERNS = [
		'woocommerce/order-confirmation-totals-heading',
		'woocommerce/order-confirmation-billing-heading',
		'woocommerce/order-confirmation-shipping-heading',
		'woocommerce/order-confirmation-downloads-heading',
		'woocommerce/order-confirmation-additional-fields-heading',
		'woocommerce/cart-empty-message',
		'woocommerce/cart-new-in-store-message',
		'woocommerce/cart-cross-sells-message',
	];

	/**
	 * Register the patterns.
	 */
	public function register_block_patterns() {
		foreach ( self::PATTERNS as $name ) {
			register_block_pattern(
				$name,
				[
					'title'    => '',
					'inserter' => false,
					'content'  => '<!-- wp:paragraph --><p>Test</p><!-- /wp:paragraph -->',
				]
			);
		}
	}
}
