<?php
/**
 * Newspack Block Theme field styles.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Exposes the text input and label global styles as CSS custom properties, so
 * controls that theme.json has no element for (date and color inputs,
 * checkboxes, radios, select2, the search block wrapper) follow the same
 * Global Styles edits as text inputs.
 */
final class Field_Styles {
	const PREFIX = '--newspack-block-theme-';

	const STYLESHEET_HANDLE = 'newspack_block_theme-style';

	const EDITOR_HANDLE = 'newspack-block-theme-field-styles';

	/**
	 * Custom property suffixes keyed by their path in the textInput styles.
	 */
	const FIELD_PATHS = [
		'field-border-width'       => [ 'border', 'width' ],
		'field-border-style'       => [ 'border', 'style' ],
		'field-border-color'       => [ 'border', 'color' ],
		'field-radius'             => [ 'border', 'radius' ],
		'field-background'         => [ 'color', 'background' ],
		'field-color'              => [ 'color', 'text' ],
		'field-min-height'         => [ 'dimensions', 'minHeight' ],
		'field-font-family'        => [ 'typography', 'fontFamily' ],
		'field-font-size'          => [ 'typography', 'fontSize' ],
		'field-line-height'        => [ 'typography', 'lineHeight' ],
		'field-focus-border-color' => [ ':focus-visible', 'border', 'color' ],
		'field-placeholder-color'  => [ '::placeholder', 'color', 'text' ],
	];

	const PADDING_SIDES = [ 'top', 'right', 'bottom', 'left' ];

	/**
	 * The custom properties, built once per request.
	 *
	 * @var array<string, string>|null
	 */
	private static $properties = null;

	/**
	 * Initializer.
	 */
	public static function init(): void {
		\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_front_end' ], 11 );
		\add_action( 'enqueue_block_assets', [ __CLASS__, 'enqueue_editor' ] );
	}

	/**
	 * Attach the custom properties to the theme stylesheet on the front end.
	 */
	public static function enqueue_front_end(): void {
		$css = self::get_css();
		if ( '' !== $css && \wp_style_is( self::STYLESHEET_HANDLE, 'registered' ) ) {
			\wp_add_inline_style( self::STYLESHEET_HANDLE, $css );
		}
	}

	/**
	 * Print the custom properties in the editor canvas, where the theme
	 * stylesheet is loaded as an editor style rather than by handle.
	 */
	public static function enqueue_editor(): void {
		if ( ! \is_admin() ) {
			return;
		}

		$css = self::get_css();
		if ( '' === $css ) {
			return;
		}

		\wp_register_style( self::EDITOR_HANDLE, false, [], \wp_get_theme()->get( 'Version' ) );
		\wp_enqueue_style( self::EDITOR_HANDLE );
		\wp_add_inline_style( self::EDITOR_HANDLE, $css );
	}

	/**
	 * The :root rule declaring every custom property that has a safe value.
	 *
	 * @return string The CSS, or an empty string when there is nothing to declare.
	 */
	public static function get_css(): string {
		$declarations = '';
		foreach ( self::get_properties() as $name => $value ) {
			$declarations .= sprintf( ' %s%s: %s;', self::PREFIX, $name, $value );
		}

		return '' === $declarations ? '' : ':root {' . $declarations . ' }';
	}

	/**
	 * The custom property values keyed by name without the prefix.
	 *
	 * @return array<string, string>
	 */
	public static function get_properties(): array {
		if ( null !== self::$properties ) {
			return self::$properties;
		}

		// wp_get_global_styles() returns every style when a path is missing, so read the elements and dig in here.
		$elements = \wp_get_global_styles( [ 'elements' ], [ 'transforms' => [ 'resolve-variables' ] ] );
		$field    = is_array( $elements['textInput'] ?? null ) ? $elements['textInput'] : [];
		$label    = is_array( $elements['label'] ?? null ) ? $elements['label'] : [];

		$properties = [];
		foreach ( self::FIELD_PATHS as $name => $path ) {
			$properties[ $name ] = \_wp_array_get( $field, $path );
		}

		$padding = $field['spacing']['padding'] ?? null;
		foreach ( self::PADDING_SIDES as $side ) {
			$properties[ 'field-padding-' . $side ] = is_array( $padding ) ? ( $padding[ $side ] ?? null ) : $padding;
		}

		$properties['label-color'] = $label['color']['text'] ?? null;

		self::$properties = [];
		foreach ( $properties as $name => $value ) {
			$value = self::sanitize_value( $value );
			if ( null !== $value ) {
				self::$properties[ $name ] = $value;
			}
		}

		return self::$properties;
	}

	/**
	 * Drop the memoized properties after the global styles change.
	 */
	public static function reset(): void {
		self::$properties = null;
	}

	/**
	 * A value that is safe to print as a custom property, or null.
	 *
	 * Preset references in the `var:preset|color|slug` form, which the Global
	 * Styles UI saves, become CSS variables. Anything that could end the
	 * declaration or the rule, load a resource or open a comment is rejected,
	 * as are unbalanced brackets and quotes, which would swallow the
	 * declarations after it.
	 *
	 * @param mixed $value The raw value.
	 * @return string|null
	 */
	public static function sanitize_value( $value ): ?string {
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			return null;
		}

		$value = trim( (string) $value );
		if ( '' === $value || strlen( $value ) > 200 ) {
			return null;
		}

		if ( str_starts_with( $value, 'var:' ) ) {
			if ( ! preg_match( '/^var:[a-z0-9|-]+$/i', $value ) ) {
				return null;
			}
			$value = 'var(--wp--' . str_replace( '|', '--', substr( $value, 4 ) ) . ')';
		}

		if ( preg_match( '/[;{}<>\\\\!@\x00-\x1f\x7f]|\/\*|\*\/|url\s*\(|expression\s*\(/i', $value ) ) {
			return null;
		}

		$depth = 0;
		$quote = null;
		foreach ( str_split( $value ) as $char ) {
			if ( null !== $quote ) {
				if ( $char === $quote ) {
					$quote = null;
				}
				continue;
			}
			if ( '"' === $char || "'" === $char ) {
				$quote = $char;
			} elseif ( '(' === $char ) {
				++$depth;
			} elseif ( ')' === $char && --$depth < 0 ) {
				return null;
			}
		}

		return null === $quote && 0 === $depth ? $value : null;
	}
}

Field_Styles::init();
