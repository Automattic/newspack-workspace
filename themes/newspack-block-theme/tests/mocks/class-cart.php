<?php
/**
 * Mock of the WooCommerce Cart block class, which registers the Cart heading pattern on `wp_loaded`.
 *
 * @package Newspack_Block_Theme
 */

namespace Automattic\WooCommerce\Blocks\BlockTypes;

/**
 * Mock class.
 */
class Cart {
	/**
	 * Register the Cart heading pattern.
	 */
	public function register_patterns() {
		register_block_pattern(
			'woocommerce/cart-heading',
			[
				'title'    => '',
				'inserter' => false,
				'content'  => '<!-- wp:paragraph --><p>Test</p><!-- /wp:paragraph -->',
			]
		);
	}
}
