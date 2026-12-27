<?php
/**
 * Newspack Multibranded site: reversed logo meta.
 *
 * @package Newspack
 */

namespace Newspack_Multibranded_Site\Meta;

/**
 * A brand's reversed logo.
 */
class Logo_Reversed extends Logo {

	/**
	 * Gets the meta key
	 *
	 * @return string
	 */
	public static function get_key() {
		return '_logo_reversed';
	}

	/**
	 * Gets the meta description
	 *
	 * @return string
	 */
	public static function get_description() {
		return __( 'The ID of the attachment this brand uses as its logo on dark backgrounds', 'newspack-multibranded-site' );
	}

	/**
	 * Sanitizes the meta value
	 *
	 * @param mixed $value The value.
	 * @return int
	 */
	public static function sanitize( $value ) {
		return absint( $value );
	}
}
