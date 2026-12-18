<?php
/**
 * Newspack Block Theme Light and Dark Switch handling.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Lets patterns place newspack-plugin's Light and Dark Switch block only when it exists.
 */
final class Color_Scheme_Switch {
	const BLOCK = 'newspack/color-scheme-switch';

	/**
	 * Whether the Light and Dark Switch block is registered.
	 *
	 * Patterns read their content when they are used, after newspack-plugin registers its blocks on init, so the registry is reliable here.
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		return \WP_Block_Type_Registry::get_instance()->is_registered( self::BLOCK );
	}
}
