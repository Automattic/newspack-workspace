<?php
/**
 * Mock of the class of Newspack Plugin that runs the modal checkout.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Blocks;

/**
 * Mock class.
 */
class Modal_Checkout {
	/**
	 * Whether the current request is for the modal checkout, as set by the test.
	 *
	 * @var bool
	 */
	public static $is_modal = false;

	/**
	 * Whether the current request is for the modal checkout.
	 *
	 * @return bool
	 */
	public static function is_modal_checkout() {
		return self::$is_modal;
	}
}
