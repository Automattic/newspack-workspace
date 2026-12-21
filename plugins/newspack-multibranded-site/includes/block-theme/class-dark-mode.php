<?php
/**
 * Newspack Multibranded site: brand dark mode on block themes.
 *
 * @package Newspack
 */

namespace Newspack_Multibranded_Site\Block_Theme;

use Newspack_Multibranded_Site\Meta\Block_Theme_Dark_Palette;
use Newspack_Multibranded_Site\Meta\Dark_Mode as Dark_Mode_Meta;

/**
 * Gives a brand's pages the brand's own dark palette, or none when the brand opted out.
 *
 * The theme owns dark mode. Both filters belong to it, so nothing here runs on a theme without one.
 */
class Dark_Mode {

	const THEME_MODE    = '\Newspack_Block_Theme\Dark_Mode';
	const THEME_PALETTE = '\Newspack_Block_Theme\Dark_Palette';

	/**
	 * Initializes.
	 */
	public static function init() {
		add_filter( 'newspack_dark_mode_enabled', [ __CLASS__, 'filter_enabled' ] );
		add_filter( 'newspack_dark_mode_palette', [ __CLASS__, 'filter_palette' ], 10, 2 );
	}

	/**
	 * Whether the active theme has a dark mode that brands can take part in.
	 *
	 * @return bool
	 */
	public static function is_supported() {
		return method_exists( self::THEME_MODE, 'get_palette' ) && method_exists( self::THEME_PALETTE, 'generate' );
	}

	/**
	 * Turns dark mode off on the pages of a brand that opted out. A brand can't turn it on.
	 *
	 * @param bool $enabled Whether the page has a dark version.
	 * @return bool
	 */
	public static function filter_enabled( $enabled ) {
		$brand = Block_Theme::current_brand();
		return $enabled && ! ( $brand && 'no' === get_term_meta( $brand->term_id, Dark_Mode_Meta::get_key(), true ) );
	}

	/**
	 * Replaces the dark palette with the brand's on its pages.
	 *
	 * The palette that comes in has the main site's picks on every color, the ones the brand changed included.
	 *
	 * @param string[] $dark  Dark colors keyed by slug.
	 * @param string[] $light The page's light colors, with the brand's, keyed by slug.
	 * @return string[]
	 */
	public static function filter_palette( $dark, $light ) {
		$brand = Block_Theme::current_brand();
		if ( ! $brand || ! is_array( $light ) || ! self::is_supported() ) {
			return $dark;
		}
		$settings = Colors::get_main_settings();
		$picks    = get_term_meta( $brand->term_id, Block_Theme_Dark_Palette::get_key(), true );

		return self::brand_palette(
			$light,
			wp_list_pluck( Colors::site_palette( $settings['color']['palette'] ?? [] ), 'color' ),
			(array) ( $settings['custom'][ self::overrides_setting() ] ?? [] ),
			is_array( $picks ) ? $picks : []
		);
	}

	/**
	 * A brand's dark palette.
	 *
	 * @param string[] $light      The brand's light colors.
	 * @param string[] $main_light The main site's light colors.
	 * @param string[] $main_picks The dark colors picked for the main site.
	 * @param string[] $picks      The dark colors picked for the brand.
	 * @return string[] All keyed by slug.
	 */
	private static function brand_palette( $light, $main_light, $main_picks, $picks ) {
		$generate = [ self::THEME_PALETTE, 'generate' ];

		// As the theme makes the main site's: its picked base first, so the other colors are measured on it.
		$main_dark = array_replace(
			call_user_func( $generate, $main_light, array_intersect_key( $main_picks, [ 'base' => true ] ) ),
			array_intersect_key( $main_picks, $main_light )
		);

		$known = [];
		foreach ( $light as $slug => $color ) {
			if ( isset( $picks[ $slug ] ) ) {
				$known[ $slug ] = $picks[ $slug ];
			} elseif ( isset( $main_dark[ $slug ] ) && 0 === strcasecmp( $color, $main_light[ $slug ] ) ) {
				$known[ $slug ] = $main_dark[ $slug ];
			}
		}

		return array_replace( call_user_func( $generate, $light, $known ), $known );
	}

	/**
	 * The key of the main site's dark colors in the custom settings of its global styles.
	 *
	 * @return string
	 */
	private static function overrides_setting() {
		$constant = self::THEME_MODE . '::OVERRIDES_SETTING';
		return defined( $constant ) ? constant( $constant ) : 'newspackDarkPalette';
	}

	/**
	 * What the brand settings screen needs.
	 *
	 * @return array|null Null when the active theme has no dark mode.
	 */
	public static function get_wizard_data() {
		if ( ! self::is_supported() ) {
			return null;
		}
		return [
			// The site's own setting. A site whose colors are dark can still have a light brand.
			'enabled' => rest_sanitize_boolean( get_option( constant( self::THEME_MODE . '::OPTION' ), '1' ) ),
			'palette' => (object) call_user_func( [ self::THEME_MODE, 'get_palette' ] ),
		];
	}
}
