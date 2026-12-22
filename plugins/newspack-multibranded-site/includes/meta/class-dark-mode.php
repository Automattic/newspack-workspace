<?php
/**
 * Newspack Multibranded site: dark mode meta.
 *
 * @package Newspack
 */

namespace Newspack_Multibranded_Site\Meta;

use Newspack_Multibranded_Site\Meta;

/**
 * Whether a brand takes part in the site's dark mode.
 */
class Dark_Mode extends Meta {

	/**
	 * Gets the meta key
	 *
	 * @return string
	 */
	public static function get_key() {
		return '_dark_mode';
	}

	/**
	 * Gets the meta description
	 *
	 * @return string
	 */
	public static function get_description() {
		return __( 'Whether this brand’s pages have a dark version (yes) or stay light for every reader (no). Has no effect while dark mode is off for the site', 'newspack-multibranded-site' );
	}

	/**
	 * Gets the meta schema
	 *
	 * @return array
	 */
	public static function get_schema() {
		return [
			'type'    => 'string',
			'enum'    => [ 'yes', 'no' ],
			'default' => 'yes',
		];
	}

	/**
	 * Sanitizes the meta value
	 *
	 * @param mixed $value The value.
	 * @return string
	 */
	public static function sanitize( $value ) {
		return 'no' === $value ? 'no' : 'yes';
	}
}
