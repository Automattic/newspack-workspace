<?php
/**
 * Mock of the class of Newspack Plugin that finds WooCommerce content on a request.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack;

/**
 * Mock class.
 */
class WooCommerce_Content_Detector {
	/**
	 * Whether the request has WooCommerce content, as set by the test.
	 *
	 * @var bool
	 */
	public static $has_content = false;

	/**
	 * Whether the request has WooCommerce content.
	 *
	 * @return bool
	 */
	public static function current_request_has_woocommerce_content() {
		return self::$has_content;
	}
}
