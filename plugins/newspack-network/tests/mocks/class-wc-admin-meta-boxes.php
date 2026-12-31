<?php
/**
 * Mock of the WooCommerce class that shows errors on the product screen.
 *
 * @package Newspack_Network
 */

/**
 * Keeps the errors for a test to read.
 */
class WC_Admin_Meta_Boxes { // phpcs:ignore
	/**
	 * Errors added so far.
	 *
	 * @var string[]
	 */
	public static $errors = [];

	/**
	 * Add an error.
	 *
	 * @param string $text Error text.
	 */
	public static function add_error( $text ) {
		self::$errors[] = $text;
	}
}
