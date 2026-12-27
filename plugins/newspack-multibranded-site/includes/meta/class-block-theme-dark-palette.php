<?php
/**
 * Newspack Multibranded site: block theme dark palette meta.
 *
 * @package Newspack
 */

namespace Newspack_Multibranded_Site\Meta;

use Newspack_Multibranded_Site\Meta;

/**
 * The dark colors a brand picked itself, on block themes. The theme works out the others.
 */
class Block_Theme_Dark_Palette extends Meta {

	const COLOR_PATTERN = '^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$';

	/**
	 * Gets the meta key
	 *
	 * @return string
	 */
	public static function get_key() {
		return '_block_theme_dark_palette';
	}

	/**
	 * Gets the meta description
	 *
	 * @return string
	 */
	public static function get_description() {
		return __( 'On block themes, the dark mode colors changed for this brand: a hex color code keyed by palette color slug', 'newspack-multibranded-site' );
	}

	/**
	 * Gets the meta schema
	 *
	 * @return array
	 */
	public static function get_schema() {
		return [
			'type'                 => 'object',
			'default'              => [],
			'additionalProperties' => [
				'type'      => 'string',
				'maxLength' => 7,
				'pattern'   => self::COLOR_PATTERN,
			],
		];
	}

	/**
	 * Sanitizes the meta value
	 *
	 * @param mixed $value The value.
	 * @return array Hex color codes keyed by palette color slug.
	 */
	public static function sanitize( $value ) {
		return array_filter(
			is_array( $value ) ? $value : [],
			function ( $color, $slug ) {
				return preg_match( '/^[a-z0-9_-]+$/i', (string) $slug ) && is_string( $color ) && preg_match( '/' . self::COLOR_PATTERN . '/D', $color );
			},
			ARRAY_FILTER_USE_BOTH
		);
	}
}
