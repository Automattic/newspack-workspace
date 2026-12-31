<?php
/**
 * Stand-ins for newspack-theme's default brand colors, which are theme code and are
 * not loaded here. They return the theme's own values.
 *
 * Only require this from a test annotated `@runInSeparateProcess`: defining them in
 * the main suite process would make every later test run as if the Newspack theme
 * were active.
 *
 * @package Newspack\Tests
 */

if ( ! function_exists( 'newspack_get_primary_color' ) ) {
	/**
	 * The theme's default primary color.
	 *
	 * @return string Hex color.
	 */
	function newspack_get_primary_color() {
		return '#003da5';
	}
}

if ( ! function_exists( 'newspack_get_secondary_color' ) ) {
	/**
	 * The theme's default secondary color.
	 *
	 * @return string Hex color.
	 */
	function newspack_get_secondary_color() {
		return '#555555';
	}
}
