<?php
/**
 * Newspack Block Theme Site Logo handling.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Falls back to core's Site Logo block when newspack-plugin's one is not registered.
 */
final class Site_Logo {
	const BLOCK = 'newspack/site-logo';

	const CORE_BLOCK = 'core/site-logo';

	/**
	 * Attributes only the Newspack block has.
	 */
	const NEWSPACK_ATTRIBUTES = [ 'logo', 'inDarkMode', 'fallbackUrl', 'fallbackAlt', 'fallbackHref' ];

	/**
	 * Initializer.
	 */
	public static function init(): void {
		\add_filter( 'render_block_data', [ __CLASS__, 'render_block_data' ] );
	}

	/**
	 * The Site Logo block to use in patterns.
	 *
	 * Patterns read their content when they are used, after newspack-plugin registers its block on init, so the registry is reliable here.
	 *
	 * @return string The Newspack block when it is registered, core's otherwise.
	 */
	public static function block_name(): string {
		return \WP_Block_Type_Registry::get_instance()->is_registered( self::BLOCK ) ? self::BLOCK : self::CORE_BLOCK;
	}

	/**
	 * Render saved Newspack Site Logo blocks as core's when the Newspack block is gone.
	 *
	 * @param array $parsed_block The block being rendered.
	 * @return array
	 */
	public static function render_block_data( $parsed_block ) {
		if ( ! is_array( $parsed_block ) || self::BLOCK !== ( $parsed_block['blockName'] ?? null ) || self::BLOCK === self::block_name() ) {
			return $parsed_block;
		}

		$parsed_block['blockName'] = self::CORE_BLOCK;
		$parsed_block['attrs']     = array_diff_key( (array) ( $parsed_block['attrs'] ?? [] ), array_flip( self::NEWSPACK_ATTRIBUTES ) );
		return $parsed_block;
	}
}

Site_Logo::init();
