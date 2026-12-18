<?php
/**
 * Newspack Multibranded site: alt logo meta.
 *
 * @package Newspack
 */

namespace Newspack_Multibranded_Site\Meta;

/**
 * A brand's alt logo.
 */
class Logo_Alt extends Logo {

	/**
	 * Gets the meta key
	 *
	 * @return string
	 */
	public static function get_key() {
		return '_logo_alt';
	}

	/**
	 * Gets the meta description
	 *
	 * @return string
	 */
	public static function get_description() {
		return __( 'The ID of the attachment this brand uses as its alt logo', 'newspack-multibranded-site' );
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
