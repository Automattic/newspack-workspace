<?php
/**
 * Newspack Block Theme field styles.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Exposes the text input, select and label global styles as CSS custom
 * properties, so controls that theme.json has no element for (date and color
 * inputs, checkboxes, radios, select2, the search block wrapper) follow the
 * same Global Styles edits as text inputs. theme.json sets no select styles,
 * so selects take the text input values unless the select element is styled.
 *
 * Values keep their theme.json references (`var(--wp--preset--…)`,
 * `var(--wp--custom--…)`, `calc(…)`) rather than being resolved, so they follow
 * palette and style variation previews in the Site Editor.
 */
final class Field_Styles {
	const PREFIX = '--newspack-block-theme-';

	const STYLESHEET_HANDLE = 'newspack_block_theme-style';

	const EDITOR_HANDLE = 'newspack-block-theme-field-styles';

	/**
	 * Paths in the textInput styles, keyed by the custom property suffix they feed.
	 *
	 * Border and radius values are read separately, since the Site Editor can save them per side or per corner.
	 */
	const FIELD_PATHS = [
		'field-background'        => [ 'color', 'background' ],
		'field-color'             => [ 'color', 'text' ],
		'field-min-height'        => [ 'dimensions', 'minHeight' ],
		'field-font-family'       => [ 'typography', 'fontFamily' ],
		'field-font-size'         => [ 'typography', 'fontSize' ],
		'field-line-height'       => [ 'typography', 'lineHeight' ],
		'field-placeholder-color' => [ '::placeholder', 'color', 'text' ],
	];

	/**
	 * Paths in the select styles, keyed by the custom property suffix they feed.
	 */
	const SELECT_PATHS = [
		'select-background'  => [ 'color', 'background' ],
		'select-color'       => [ 'color', 'text' ],
		'select-min-height'  => [ 'dimensions', 'minHeight' ],
		'select-font-family' => [ 'typography', 'fontFamily' ],
		'select-font-size'   => [ 'typography', 'fontSize' ],
		'select-line-height' => [ 'typography', 'lineHeight' ],
	];

	/**
	 * Paths in the label styles, keyed by the custom property suffix they feed.
	 */
	const LABEL_PATHS = [
		'label-color'       => [ 'color', 'text' ],
		'label-font-family' => [ 'typography', 'fontFamily' ],
		'label-font-size'   => [ 'typography', 'fontSize' ],
		'label-font-weight' => [ 'typography', 'fontWeight' ],
		'label-line-height' => [ 'typography', 'lineHeight' ],
	];

	const SIDES = [ 'top', 'right', 'bottom', 'left' ];

	const RADIUS_CORNERS = [ 'topLeft', 'topRight', 'bottomRight', 'bottomLeft' ];

	/**
	 * The custom properties, built once per request.
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $properties = null;

	/**
	 * Initializer.
	 */
	public static function init(): void {
		\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_front_end' ], 11 );
		\add_action( 'enqueue_block_assets', [ __CLASS__, 'enqueue_editor' ] );
		\add_action( 'save_post_wp_global_styles', [ __CLASS__, 'reset' ], 10, 0 );
		\add_action( 'switch_theme', [ __CLASS__, 'reset' ], 10, 0 );
		\add_action( 'switch_blog', [ __CLASS__, 'reset' ], 10, 0 );
	}

	/**
	 * Attach the custom properties to the theme stylesheet on the front end.
	 */
	public static function enqueue_front_end(): void {
		$css = self::get_css();
		if ( '' !== $css && \wp_style_is( self::STYLESHEET_HANDLE, 'enqueued' ) ) {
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

		// A canvas that is not an iframe gets its dark palette on the wrapper, so the properties are declared there too.
		$css = self::get_css( ':root, :root .editor-styles-wrapper' );
		if ( '' === $css ) {
			return;
		}

		\wp_register_style( self::EDITOR_HANDLE, false, [], \wp_get_theme()->get( 'Version' ) );
		\wp_enqueue_style( self::EDITOR_HANDLE );
		\wp_add_inline_style( self::EDITOR_HANDLE, $css );
	}

	/**
	 * The rule declaring every custom property that has a safe value.
	 *
	 * @param string $selector The selector the properties are declared on.
	 * @return string The CSS, or an empty string when there is nothing to declare.
	 */
	public static function get_css( string $selector = ':root' ): string {
		$declarations = '';
		foreach ( self::get_properties() as $name => $value ) {
			$declarations .= sprintf( ' %s%s: %s;', self::PREFIX, $name, $value );
		}

		return '' === $declarations ? '' : $selector . ' {' . $declarations . ' }';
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
		$elements = \wp_get_global_styles( [ 'elements' ] );
		$field    = is_array( $elements['textInput'] ?? null ) ? $elements['textInput'] : [];
		$select   = is_array( $elements['select'] ?? null ) ? $elements['select'] : [];
		$label    = is_array( $elements['label'] ?? null ) ? $elements['label'] : [];

		$properties = array_merge(
			self::read_paths( $field, self::FIELD_PATHS ),
			self::read_border( $field, 'field' ),
			self::read_paths( $select, self::SELECT_PATHS ),
			self::read_border( $select, 'select' ),
			self::read_paths( $label, self::LABEL_PATHS )
		);

		$invalid_border = self::dig( $field, [ ':user-invalid', 'border' ] );

		$properties['field-invalid-border-color'] = is_array( $invalid_border ) ? self::border_value( $invalid_border, 'color' ) : null;

		foreach ( [
			'field'  => $field,
			'select' => $select,
		] as $prefix => $styles ) {
			$padding = $styles['spacing']['padding'] ?? null;
			foreach ( self::SIDES as $side ) {
				$properties[ $prefix . '-padding-' . $side ] = is_array( $padding ) ? ( $padding[ $side ] ?? null ) : $padding;
			}
		}

		self::$properties = [];
		foreach ( $properties as $name => $value ) {
			$value = self::sanitize_value( $value );
			if ( null === $value ) {
				continue;
			}
			if ( str_ends_with( $name, '-font-size' ) ) {
				$value = self::fluid_font_size( $value );
			}
			self::$properties[ $name ] = $value;
		}

		return self::$properties;
	}

	/**
	 * Drop the memoized properties after the global styles, the theme or the site change.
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
	 * as are unbalanced or crossed parentheses and brackets and unclosed
	 * quotes, which would swallow the declarations after it.
	 *
	 * @param mixed $value The raw value.
	 * @return string|null
	 */
	public static function sanitize_value( mixed $value ): ?string {
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			return null;
		}

		$value = trim( (string) $value );
		if ( '' === $value || strlen( $value ) > 400 ) {
			return null;
		}

		if ( str_starts_with( $value, 'var:' ) ) {
			if ( ! preg_match( '/^var:[a-z0-9|-]+$/i', $value ) ) {
				return null;
			}
			$value = 'var(--wp--' . str_replace( '|', '--', substr( $value, 4 ) ) . ')';
		}

		if ( preg_match( '/[;{}<>\\\\!@\x00-\x1f\x7f]|\/\*|\*\/|(?:url|image-set|cross-fade|src|expression)\s*\(/i', $value ) ) {
			return null;
		}

		$pairs = [
			')' => '(',
			']' => '[',
		];
		$open  = [];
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
			} elseif ( '(' === $char || '[' === $char ) {
				$open[] = $char;
			} elseif ( isset( $pairs[ $char ] ) && array_pop( $open ) !== $pairs[ $char ] ) {
				return null;
			}
		}

		return null === $quote && [] === $open ? $value : null;
	}

	/**
	 * Read paths from one element's styles.
	 *
	 * @param array                   $styles The element styles.
	 * @param array<string, string[]> $paths  Paths keyed by custom property suffix.
	 * @return array<string, mixed>
	 */
	private static function read_paths( array $styles, array $paths ): array {
		$values = [];
		foreach ( $paths as $name => $path ) {
			$values[ $name ] = self::dig( $styles, $path );
		}

		return $values;
	}

	/**
	 * Read an element's border, radius and focus border colour.
	 *
	 * @param array  $styles The element styles.
	 * @param string $prefix The custom property prefix, 'field' or 'select'.
	 * @return array<string, mixed>
	 */
	private static function read_border( array $styles, string $prefix ): array {
		$border       = is_array( $styles['border'] ?? null ) ? $styles['border'] : [];
		$focus_border = self::dig( $styles, [ ':focus-visible', 'border' ] );
		$focus_border = is_array( $focus_border ) ? $focus_border : [];

		return [
			$prefix . '-border-width'       => self::border_value( $border, 'width' ),
			$prefix . '-border-style'       => self::border_value( $border, 'style' ),
			$prefix . '-border-color'       => self::border_value( $border, 'color' ),
			$prefix . '-radius'             => self::radius_value( $border['radius'] ?? null ),
			$prefix . '-focus-border-color' => self::border_value( $focus_border, 'color' ),
		];
	}

	/**
	 * One border property as a single value: four identical per-side values count as one, differing sides give nothing.
	 *
	 * @param array  $border   The element's border.
	 * @param string $property 'width', 'style' or 'color'.
	 * @return mixed Null when the property is not set or the sides differ.
	 */
	private static function border_value( array $border, string $property ): mixed {
		$values = [];
		foreach ( self::SIDES as $side ) {
			if ( is_array( $border[ $side ] ?? null ) && isset( $border[ $side ][ $property ] ) ) {
				$values[] = $border[ $side ][ $property ];
			}
		}
		if ( [] === $values ) {
			return $border[ $property ] ?? null;
		}

		return self::single_value( $values );
	}

	/**
	 * A radius as a single value: four identical corners count as one, differing corners give nothing.
	 *
	 * @param mixed $radius The radius, a value or an array keyed by corner.
	 * @return mixed Null when the radius is not set or the corners differ.
	 */
	private static function radius_value( mixed $radius ): mixed {
		if ( ! is_array( $radius ) ) {
			return $radius;
		}

		$values = [];
		foreach ( self::RADIUS_CORNERS as $corner ) {
			if ( isset( $radius[ $corner ] ) ) {
				$values[] = $radius[ $corner ];
			}
		}

		return self::single_value( $values );
	}

	/**
	 * The one value four scalar values share, or null.
	 *
	 * @param array $values The per-side or per-corner values.
	 * @return mixed
	 */
	private static function single_value( array $values ): mixed {
		if ( 4 !== count( $values ) || count( array_filter( $values, 'is_scalar' ) ) !== 4 ) {
			return null;
		}

		return 1 === count( array_unique( array_map( 'strval', $values ) ) ) ? $values[0] : null;
	}

	/**
	 * A literal font size made fluid, as core does for element font sizes; references are left as they are.
	 *
	 * @param string $value The sanitized font size.
	 * @return string
	 */
	private static function fluid_font_size( string $value ): string {
		if ( str_contains( $value, '(' ) ) {
			return $value;
		}

		$fluid = \wp_get_typography_font_size_value( [ 'size' => $value ], \wp_get_global_settings() );

		return is_string( $fluid ) ? ( self::sanitize_value( $fluid ) ?? $value ) : $value;
	}

	/**
	 * Follow a path of keys into an array.
	 *
	 * @param array    $data The array.
	 * @param string[] $path The keys.
	 * @return mixed Null when the path does not exist.
	 */
	private static function dig( array $data, array $path ): mixed {
		foreach ( $path as $key ) {
			if ( ! is_array( $data ) || ! array_key_exists( $key, $data ) ) {
				return null;
			}
			$data = $data[ $key ];
		}

		return $data;
	}
}

Field_Styles::init();
