<?php
/**
 * Newspack Block Theme dark palette.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Works out a dark palette from a light one.
 *
 * The theme's default palette has a dark version a designer picked. A color the
 * publisher changed keeps its own hue and takes the contrast its role has in
 * that version, measured by APCA. The method follows newspack-ui's dark scale,
 * which packages/ui-shadcn/dark-palette/DECISIONS.md explains.
 */
final class Dark_Palette {
	/**
	 * The theme.json palette. tests/test-dark-palette.php pins the two together.
	 */
	const LIGHT = [
		'accent'     => '#003da5',
		'accent-2'   => '#2055b0',
		'accent-3'   => '#9fb6dd',
		'base'       => '#ffffff',
		'base-2'     => '#f0f0f0',
		'base-3'     => '#dddddd',
		'base-4'     => '#cccccc',
		'base-5'     => '#949494',
		'contrast'   => '#1e1e1e',
		'contrast-2' => '#5d5d5d',
		'contrast-3' => '#6c6c6c',
	];

	const DARK = [
		'accent'     => '#95bdff',
		'accent-2'   => '#89a8dc',
		'accent-3'   => '#7a90b5',
		'base'       => '#1e1e1e',
		'base-2'     => '#292929',
		'base-3'     => '#5d5d5d',
		'base-4'     => '#747474',
		'base-5'     => '#afafaf',
		'contrast'   => '#ffffff',
		'contrast-2' => '#dadada',
		'contrast-3' => '#d0d0d0',
	];

	/**
	 * Roles used as text, and the least contrast they need on the dark base.
	 */
	const TEXT_ROLES = [ 'accent', 'contrast', 'contrast-2', 'contrast-3' ];

	const TEXT_LC = 60;

	/**
	 * The most OKLCH chroma a dark base keeps. More reads as a colored page.
	 */
	const MAX_BASE_CHROMA = 0.015;

	/**
	 * Chroma below this is a gray, whose hue is only rounding noise.
	 */
	const GRAY_CHROMA = 0.002;

	/**
	 * Work out the dark palette.
	 *
	 * @param string[] $light     Light colors keyed by slug.
	 * @param string[] $reference Dark colors to use as they are, keyed by slug.
	 * @return string[] Dark colors keyed by slug, in the order of $light. A value that is not a hex color is returned as it came.
	 */
	public static function generate( array $light, array $reference = [] ): array {
		$light_base = self::normalize( $light['base'] ?? self::LIGHT['base'] );
		$light_base = '' === $light_base ? self::LIGHT['base'] : substr( $light_base, 0, 7 );
		$dark_base  = self::normalize( $reference['base'] ?? '' );
		$dark_base  = '' === $dark_base ? self::base( $light_base ) : substr( $dark_base, 0, 7 );

		$dark = [];
		foreach ( $light as $slug => $value ) {
			$color = self::normalize( $value );
			$fixed = self::normalize( $reference[ $slug ] ?? '' );
			if ( '' === $color ) {
				$dark[ $slug ] = $value;
				continue;
			}
			if ( '' !== $fixed ) {
				$dark[ $slug ] = $fixed;
				continue;
			}

			$hex   = substr( $color, 0, 7 );
			$alpha = substr( $color, 7 );
			if ( 'base' === $slug ) {
				$dark[ $slug ] = $dark_base . $alpha;
			} elseif ( isset( self::DARK[ $slug ] ) ) {
				$dark[ $slug ] = self::role( $slug, $hex, $dark_base ) . $alpha;
			} else {
				$dark[ $slug ] = self::extra( $hex, $light_base, $dark_base ) . $alpha;
			}
		}

		return $dark;
	}

	/**
	 * The dark base for a light one: the default dark base's lightness, with a hint of the light base's hue.
	 *
	 * @param string $light_base The light base.
	 * @return string
	 */
	private static function base( string $light_base ): string {
		$lab    = Button_States::to_oklab( $light_base );
		$chroma = hypot( $lab[1], $lab[2] );
		if ( $chroma < self::GRAY_CHROMA ) {
			return self::DARK['base'];
		}

		return self::with_lightness( $light_base, Status_Colors::oklab_lightness( self::DARK['base'] ), self::MAX_BASE_CHROMA );
	}

	/**
	 * The dark color of one of the theme's own roles.
	 *
	 * @param string $slug      The role.
	 * @param string $color     The light color.
	 * @param string $dark_base The dark base.
	 * @return string
	 */
	private static function role( string $slug, string $color, string $dark_base ): string {
		$table = self::DARK[ $slug ];
		$lc    = Status_Colors::lc( $table, self::DARK['base'] );

		// APCA reads 0 for colors this close to the base, so lightness places them.
		if ( 0.0 === $lc ) {
			if ( self::LIGHT[ $slug ] === $color ) {
				return $table;
			}
			$step = Status_Colors::oklab_lightness( $table ) - Status_Colors::oklab_lightness( self::DARK['base'] );

			return self::with_lightness( $color, Status_Colors::oklab_lightness( $dark_base ) + $step );
		}

		$floor = in_array( $slug, self::TEXT_ROLES, true ) ? self::TEXT_LC : 0;
		if ( self::LIGHT[ $slug ] === $color && Status_Colors::lc( $table, $dark_base ) >= $floor ) {
			return $table;
		}

		return self::with_contrast( $color, max( $lc, $floor ), $dark_base );
	}

	/**
	 * The dark color of a palette entry the theme does not know.
	 *
	 * It stands out from the dark base as much as it did from the light one.
	 *
	 * @param string $color      The light color.
	 * @param string $light_base The light base.
	 * @param string $dark_base  The dark base.
	 * @return string
	 */
	private static function extra( string $color, string $light_base, string $dark_base ): string {
		$lc = Status_Colors::lc( $color, $light_base );
		if ( 0.0 === $lc ) {
			$step = abs( Status_Colors::oklab_lightness( $light_base ) - Status_Colors::oklab_lightness( $color ) );

			return self::with_lightness( $color, Status_Colors::oklab_lightness( $dark_base ) + $step );
		}

		return self::with_contrast( $color, $lc, $dark_base );
	}

	/**
	 * Give a color the lightness that reaches a contrast on a dark base.
	 *
	 * @param string $color     The color, whose hue and chroma are kept.
	 * @param float  $lc        The APCA Lc to reach. White is the limit.
	 * @param string $dark_base The dark base.
	 * @return string The darkest color that reaches it.
	 */
	private static function with_contrast( string $color, float $lc, string $dark_base ): string {
		$low  = Status_Colors::oklab_lightness( $dark_base );
		$high = 1.0;
		// An 8-bit channel is about 0.004 wide, so 14 halvings settle every channel.
		for ( $i = 0; $i < 14; $i++ ) {
			$middle = ( $low + $high ) / 2;
			if ( Status_Colors::lc( self::with_lightness( $color, $middle ), $dark_base ) >= $lc ) {
				$high = $middle;
			} else {
				$low = $middle;
			}
		}

		return self::with_lightness( $color, $high );
	}

	/**
	 * Move a color to another OKLCH lightness.
	 *
	 * Hue stays. Chroma stays too, less what sRGB cannot show.
	 *
	 * @param string $color      The color.
	 * @param float  $lightness  The lightness, 0 to 1.
	 * @param float  $max_chroma The most chroma to keep.
	 * @return string The '#rrggbb' color.
	 */
	private static function with_lightness( string $color, float $lightness, float $max_chroma = 1.0 ): string {
		$lab    = Button_States::to_oklab( $color );
		$chroma = hypot( $lab[1], $lab[2] );
		if ( $chroma < self::GRAY_CHROMA ) {
			return Button_States::from_oklab( [ $lightness, 0.0, 0.0 ] );
		}

		$a    = $lab[1] / $chroma;
		$b    = $lab[2] / $chroma;
		$high = min( $chroma, $max_chroma );
		if ( self::in_gamut( [ $lightness, $a * $high, $b * $high ] ) ) {
			return Button_States::from_oklab( [ $lightness, $a * $high, $b * $high ] );
		}

		$low = 0.0;
		for ( $i = 0; $i < 14; $i++ ) {
			$middle = ( $low + $high ) / 2;
			if ( self::in_gamut( [ $lightness, $a * $middle, $b * $middle ] ) ) {
				$low = $middle;
			} else {
				$high = $middle;
			}
		}

		return Button_States::from_oklab( [ $lightness, $a * $low, $b * $low ] );
	}

	/**
	 * Whether sRGB can show an oklab color.
	 *
	 * @param float[] $lab [ L, a, b ].
	 * @return bool
	 */
	private static function in_gamut( array $lab ): bool {
		foreach ( Button_States::oklab_to_linear( $lab ) as $channel ) {
			if ( $channel < -0.0001 || $channel > 1.0001 ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Normalize a hex color to lowercase #rrggbb, or #rrggbbaa when it is see-through.
	 *
	 * @param mixed $value The value.
	 * @return string The color, or an empty string when it is not a hex color.
	 */
	private static function normalize( mixed $value ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^#(?:[0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})$/i', trim( $value ) ) ) {
			return '';
		}
		$hex = strtolower( ltrim( trim( $value ), '#' ) );
		if ( strlen( $hex ) < 6 ) {
			$hex = implode( '', array_map( fn( $digit ) => $digit . $digit, str_split( $hex ) ) );
		}

		return '#' . ( 8 === strlen( $hex ) && 'ff' === substr( $hex, 6 ) ? substr( $hex, 0, 6 ) : $hex );
	}
}
