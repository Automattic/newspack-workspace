<?php // phpcs:disable WordPress.Files.FileName.InvalidClassFileName -- mirrors the theme class name.
/**
 * Stand-in for the dark mode class of newspack-block-theme.
 *
 * @package Newspack\Tests
 */

namespace Newspack_Block_Theme;

if ( ! class_exists( __NAMESPACE__ . '\Dark_Mode' ) ) {
	/**
	 * The parts of the theme's class that the plugin calls.
	 */
	final class Dark_Mode {

		/**
		 * Whether the page has a dark version, before the filter.
		 *
		 * @var bool
		 */
		public static $enabled = true;

		/**
		 * Whether the site's colors are light.
		 *
		 * @var bool
		 */
		public static $light_base = true;

		const LIGHT = [
			'base'     => '#ffffff',
			'contrast' => '#1e1e1e',
			'accent'   => '#003da5',
		];

		const DARK = [
			'base'     => '#1e1e1e',
			'contrast' => '#ffffff',
			'accent'   => '#95bdff',
		];

		/**
		 * Whether the page has a dark version.
		 *
		 * @return bool
		 */
		public static function is_enabled(): bool {
			return (bool) \apply_filters( 'newspack_dark_mode_enabled', self::$enabled );
		}

		/**
		 * Whether the site's colors are light.
		 *
		 * @return bool
		 */
		public static function is_light_base(): bool {
			return self::$light_base;
		}

		/**
		 * The light palette.
		 *
		 * @return string[]
		 */
		public static function get_light_palette(): array {
			return self::LIGHT;
		}

		/**
		 * The dark palette.
		 *
		 * @return string[]
		 */
		public static function get_palette(): array {
			return self::DARK;
		}

		/**
		 * Wrap declarations in a recognizable scope.
		 *
		 * @param string $declarations    CSS declarations.
		 * @param string $selector_suffix Selector suffix.
		 * @return string
		 */
		public static function scope_css( string $declarations, string $selector_suffix = '' ): string {
			return 'DARK' . $selector_suffix . '{' . $declarations . '}';
		}
	}
}
