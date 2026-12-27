<?php
/**
 * Newspack dark mode.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the active theme's dark mode, and saves its on/off setting.
 *
 * The theme makes the dark palette and prints the page's own styles. A theme takes part with
 * add_theme_support( 'newspack-dark-mode' ).
 */
final class Dark_Mode {

	const THEME_SUPPORT = 'newspack-dark-mode';

	/**
	 * The option that turns dark mode off: '1', the default, or '0'.
	 */
	const OPTION = 'newspack_dark_mode';

	const THEME_CLASS = '\Newspack_Block_Theme\Dark_Mode';

	/**
	 * The key in settings.custom of the user global styles that holds the dark colors the publisher picked.
	 */
	const OVERRIDES_SETTING = 'newspackDarkPalette';

	/**
	 * Register hooks.
	 */
	public static function init(): void {
		\add_filter( 'newspack_dark_mode_enabled', [ __CLASS__, 'require_theme_style' ] );
		\add_filter( 'newspack_setup_wizard_settings', [ __CLASS__, 'add_wizard_setting' ] );
		\add_filter( 'newspack_setup_wizard_update_setting', [ __CLASS__, 'update_wizard_setting' ], 10, 3 );
	}

	/**
	 * Keep the page light while newspack-ui has its Neutral style, which has no dark colors.
	 *
	 * @param bool $enabled Whether the page has a dark version.
	 *
	 * @return bool
	 */
	public static function require_theme_style( $enabled ) {
		return $enabled && Newspack_UI_Theme_Style::is_active();
	}

	/**
	 * Whether the active theme has a dark mode.
	 *
	 * @return bool
	 */
	public static function is_supported(): bool {
		return \current_theme_supports( self::THEME_SUPPORT ) && class_exists( self::THEME_CLASS );
	}

	/**
	 * Whether this request's page has a dark version.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return self::is_supported() && (bool) call_user_func( [ self::THEME_CLASS, 'is_enabled' ] );
	}

	/**
	 * Whether the site's own colors are light. A site that is dark to begin with has no second version.
	 *
	 * @return bool
	 */
	public static function is_light_base(): bool {
		return self::is_supported() && (bool) call_user_func( [ self::THEME_CLASS, 'is_light_base' ] );
	}

	/**
	 * Whether the site's own setting is on.
	 *
	 * @return bool
	 */
	public static function is_setting_on(): bool {
		return newspack_string_to_bool( \get_option( self::OPTION, '1' ) );
	}

	/**
	 * The dark palette.
	 *
	 * @return array<string,string> Hex color by slug. Empty when the theme has no dark mode.
	 */
	public static function get_palette(): array {
		return self::is_supported() ? (array) call_user_func( [ self::THEME_CLASS, 'get_palette' ] ) : [];
	}

	/**
	 * The light palette the dark one is made from.
	 *
	 * @return array<string,string> Hex color by slug. Empty when the theme has no dark mode.
	 */
	public static function get_light_palette(): array {
		return self::is_supported() ? (array) call_user_func( [ self::THEME_CLASS, 'get_light_palette' ] ) : [];
	}

	/**
	 * The dark colors the publisher picked rather than left to follow the light ones.
	 *
	 * @return array<string,string> Hex color by slug. Empty when the theme has no dark mode.
	 */
	public static function get_overrides(): array {
		return self::is_supported() && method_exists( self::THEME_CLASS, 'get_overrides' )
			? (array) call_user_func( [ self::THEME_CLASS, 'get_overrides' ] )
			: [];
	}

	/**
	 * Wrap declarations in the dark scope.
	 *
	 * @param string $declarations    CSS declarations.
	 * @param string $selector_suffix What follows ':root' in the selector, such as ' .my-class'.
	 *
	 * @return string The rules. Empty when there is nothing to print or the theme has no dark mode.
	 */
	public static function scope_css( string $declarations, string $selector_suffix = '' ): string {
		if ( '' === $declarations || ! self::is_supported() ) {
			return '';
		}

		return (string) call_user_func( [ self::THEME_CLASS, 'scope_css' ], $declarations, $selector_suffix );
	}

	/**
	 * Add the setting to the data of Newspack > Settings > Theme and Brand.
	 *
	 * @param array $settings The settings.
	 *
	 * @return array
	 */
	public static function add_wizard_setting( $settings ) {
		if ( self::is_supported() ) {
			$settings[ self::OPTION ] = self::is_setting_on();
		}

		return $settings;
	}

	/**
	 * Save the setting.
	 *
	 * @param bool   $handled Whether another callback saved the setting.
	 * @param string $key     The setting's key.
	 * @param mixed  $value   The setting's value.
	 *
	 * @return bool
	 */
	public static function update_wizard_setting( $handled, $key, $value ) {
		if ( self::OPTION !== $key ) {
			return $handled;
		}
		\update_option( self::OPTION, newspack_string_to_bool( $value ) ? '1' : '0' );

		return true;
	}
}
Dark_Mode::init();
