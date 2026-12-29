<?php
/**
 * Newspack Block Theme dark colors of single blocks.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Handles blocks with colors of their own when the page is dark.
 *
 * The dark palette reaches a block that uses palette colors. A custom
 * background stays the same in both schemes, so the text on it has to stay the
 * same too. Such a block keeps the whole light palette (it is "pinned") until
 * the author gives it a dark background.
 *
 * The result depends only on the block, never on the reader, so it is safe to cache.
 */
final class Block_Dark_Colors {
	/**
	 * Set from the editor: { text, background, gradient, keepLight }. The colors are CSS colors or
	 * var:preset|color|<slug>, which means the light palette's color.
	 */
	const ATTRIBUTE = 'newspackDark';

	/**
	 * The block support that asks for dark colors. It is 'button' on a block that has color support, skips color
	 * serialization and renders an inner core button with the same color attributes.
	 */
	const SUPPORT = 'newspackDarkColors';

	/**
	 * Holds the light palette for everything inside.
	 */
	const PINNED_CLASS = 'newspack-keep-light';

	/**
	 * Marks the theme's footers. A block with this class on a dark palette color is a dark surface in both schemes.
	 */
	const FOOTER_CLASS = 'is-footer';

	/**
	 * Added next to the pinned class when a block is pinned because it is a dark surface.
	 */
	const DARK_SURFACE_CLASS = 'newspack-dark-surface';

	/**
	 * Palette slugs of the classic theme. The stylesheet maps their classes to palette colors.
	 */
	const LEGACY_SLUGS = [ 'primary', 'primary-variation', 'secondary', 'secondary-variation', 'dark-gray', 'medium-gray', 'light-gray', 'white' ];

	const COLOR_FUNCTIONS = 'rgba?|hsla?|hwb|lab|lch|oklab|oklch|color';

	/**
	 * Dark slugs of the palettes of this request, keyed by a hash of the palette.
	 *
	 * @var array[]
	 */
	private static $dark_slugs = [];

	/**
	 * Initializer.
	 */
	public static function init(): void {
		\add_filter( 'register_block_type_args', [ __CLASS__, 'register_attribute' ], 10, 2 );
		// After Button_States and Focus_Color, which read the light colors.
		\add_filter( 'render_block', [ __CLASS__, 'render_block' ], 20, 2 );
	}

	/**
	 * Add the attribute to a block type that takes dark colors, unless the block defines it.
	 *
	 * @param array  $args The block type arguments.
	 * @param string $name The block name.
	 * @return array
	 */
	public static function register_attribute( $args, $name ) {
		$supports = $args['supports'] ?? [];
		if ( is_array( $args ) && self::takes_dark_colors( $name, is_array( $supports ) ? $supports : [] ) ) {
			$args['attributes']                      = $args['attributes'] ?? [];
			$args['attributes'][ self::ATTRIBUTE ] ??= [ 'type' => 'object' ];
		}

		return $args;
	}

	/**
	 * Whether a block type can have dark colors.
	 *
	 * A block that skips color serialization puts its colors on an inner
	 * element only it knows, so it is left out. Button is known to the theme,
	 * and so is a block that says it renders one.
	 *
	 * @param string $name     The block name.
	 * @param array  $supports The block supports.
	 * @return bool
	 */
	public static function takes_dark_colors( string $name, array $supports ): bool {
		$color = $supports['color'] ?? false;
		if ( 'core/cover' === $name || ( true !== $color && ! is_array( $color ) ) ) {
			return false;
		}
		if ( 'core/button' === $name || self::supports_button_colors( $supports ) || true === $color ) {
			return true;
		}
		foreach ( [ $color, $supports['background'] ?? [] ] as $support ) {
			$skipped = is_array( $support ) ? $support['__experimentalSkipSerialization'] ?? false : false;
			if ( is_array( $skipped ) ? array_intersect( [ 'text', 'background', 'gradient', 'gradients' ], $skipped ) : $skipped ) {
				return false;
			}
		}

		return false !== ( $color['text'] ?? true ) || false !== ( $color['background'] ?? true ) || ! empty( $color['gradients'] );
	}

	/**
	 * Whether block supports ask for dark colors as a button.
	 *
	 * @param mixed $supports The block supports.
	 * @return bool
	 */
	private static function supports_button_colors( $supports ): bool {
		return is_array( $supports ) && 'button' === ( $supports[ self::SUPPORT ] ?? null );
	}

	/**
	 * Mark a block that keeps its light colors, or write its dark ones on the wrapper.
	 *
	 * A block that renders a core button is left alone. That button went through this filter
	 * already, and marking the block around it as pinned would hide the button's dark colors.
	 *
	 * @param mixed $block_content The rendered markup.
	 * @param mixed $block         The parsed block.
	 * @return mixed The markup.
	 */
	public static function render_block( $block_content, $block ) {
		if ( ! is_string( $block_content ) || '' === $block_content || empty( $block['blockName'] ) || ! Dark_Mode::is_enabled() ) {
			return $block_content;
		}

		$name       = $block['blockName'];
		$block_type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
		if ( $block_type && self::supports_button_colors( $block_type->supports ) ) {
			return $block_content;
		}

		$attrs  = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : [];
		$colors = self::get_dark_colors( $name, $attrs );
		$pinned = self::is_pinned( $name, $attrs, $colors );
		if ( ! $pinned && ! $colors ) {
			return $block_content;
		}

		$processor = new \WP_HTML_Tag_Processor( $block_content );
		if ( $pinned ) {
			// A block that skips color serialization has its background on an inner element, so the
			// rest of it is on the dark page and follows that.
			$query = self::is_serialized_inside( $name ) ? [ 'class_name' => 'has-background' ] : null;
			if ( ! $processor->next_tag( $query ) ) {
				return $block_content;
			}
			$processor->add_class( self::PINNED_CLASS );
			if ( self::is_dark_surface_pin( $name, $attrs, $colors ) ) {
				$processor->add_class( self::DARK_SURFACE_CLASS );
			}

			return $processor->get_updated_html();
		}

		if ( ! $processor->next_tag() ) {
			return $block_content;
		}

		$declarations = '';
		foreach ( $colors as $property => $value ) {
			$processor->add_class( 'has-newspack-dark-' . $property );
			$declarations .= sprintf( '--newspack--dark--%s:%s;', $property, $value );
		}
		if ( 'core/button' === $name && isset( $colors['background'] ) ) {
			$declarations .= self::get_button_states( $attrs );
		}

		$style = $processor->get_attribute( 'style' );
		$style = is_string( $style ) ? rtrim( trim( $style ), ';' ) : '';
		$processor->set_attribute( 'style', ( '' === $style ? '' : $style . ';' ) . rtrim( $declarations, ';' ) );

		return $processor->get_updated_html();
	}

	/**
	 * The block's dark colors as CSS values.
	 *
	 * @param string $name  The block name.
	 * @param array  $attrs The block attributes.
	 * @return string[] Safe CSS values keyed by text, background and gradient. Values that are not colors are left out.
	 */
	private static function get_dark_colors( string $name, array $attrs ): array {
		$dark = $attrs[ self::ATTRIBUTE ] ?? null;
		if ( ! is_array( $dark ) || ( 'core/button' !== $name && self::is_serialized_inside( $name ) ) ) {
			return [];
		}

		return array_filter(
			[
				'text'       => self::to_css_color( $dark['text'] ?? null ),
				'background' => self::to_css_color( $dark['background'] ?? null ),
				'gradient'   => self::to_css_gradient( $dark['gradient'] ?? null ),
			]
		);
	}

	/**
	 * Whether a block keeps the light palette on a dark page.
	 *
	 * @param string   $name   The block name.
	 * @param array    $attrs  The block attributes.
	 * @param string[] $colors The block's dark colors.
	 * @return bool
	 */
	private static function is_pinned( string $name, array $attrs, array $colors ): bool {
		// A cover's photo stays the same, so its overlay and text do too.
		if ( 'core/cover' === $name ) {
			return true;
		}
		if ( isset( $colors['background'] ) || isset( $colors['gradient'] ) ) {
			return false;
		}

		$dark = $attrs[ self::ATTRIBUTE ] ?? null;

		return match ( self::get_light_background( $attrs ) ) {
			'custom'  => true,
			'palette' => ( is_array( $dark ) && true === ( $dark['keepLight'] ?? false ) ) || self::is_dark_surface( $attrs ),
			default   => false,
		};
	}

	/**
	 * Whether a block is pinned because it is a dark surface, and not for a color with no dark version.
	 *
	 * @param string   $name   The block name.
	 * @param array    $attrs  The block attributes.
	 * @param string[] $colors The block's dark colors.
	 * @return bool
	 */
	private static function is_dark_surface_pin( string $name, array $attrs, array $colors ): bool {
		return 'core/cover' !== $name
			&& ! isset( $colors['background'] )
			&& ! isset( $colors['gradient'] )
			&& 'palette' === self::get_light_background( $attrs )
			&& self::is_dark_surface( $attrs );
	}

	/**
	 * Whether a block has the footer class and a background that is a dark color of the light palette.
	 *
	 * Such a footer is dark on the light page already, so it keeps that palette on the dark page instead of turning light.
	 *
	 * @param array $attrs The block attributes.
	 * @return bool
	 */
	private static function is_dark_surface( array $attrs ): bool {
		$class_name = is_string( $attrs['className'] ?? null ) ? $attrs['className'] : '';
		if ( ! in_array( self::FOOTER_CLASS, preg_split( '/\s+/', $class_name ), true ) ) {
			return false;
		}

		$slug = $attrs['backgroundColor'] ?? '';
		if ( ! is_string( $slug ) || '' === $slug ) {
			$value = $attrs['style']['color']['background'] ?? '';
			$slug  = is_string( $value ) ? self::get_palette_slug( $value ) : '';
		}

		return '' !== $slug && in_array( $slug, self::get_dark_slugs( Dark_Mode::get_light_palette() ), true );
	}

	/**
	 * The slugs of a palette's colors that take white text.
	 *
	 * @param string[] $palette Colors keyed by slug.
	 * @return string[]
	 */
	public static function get_dark_slugs( array $palette ): array {
		$key = md5( (string) \wp_json_encode( $palette ) );
		if ( ! isset( self::$dark_slugs[ $key ] ) ) {
			$dark = [];
			foreach ( $palette as $slug => $color ) {
				$hex = Contrast::resolve_color( $color, $palette );
				if ( '' !== $hex && Status_Colors::is_dark( $hex ) ) {
					$dark[] = (string) $slug;
				}
			}
			self::$dark_slugs[ $key ] = $dark;
		}

		return self::$dark_slugs[ $key ];
	}

	/**
	 * What kind of background a block has.
	 *
	 * @param array $attrs The block attributes.
	 * @return string 'custom' when it looks the same in both schemes, 'palette' when it follows the palette, or an empty string for none.
	 */
	private static function get_light_background( array $attrs ): string {
		$style = is_array( $attrs['style'] ?? null ) ? $attrs['style'] : [];
		// A gradient clipped to the text is a text color.
		$has_gradient = ! empty( $style['background']['gradient'] ) && 'text' !== ( $style['background']['backgroundClip'] ?? '' );
		if ( $has_gradient || ! empty( $attrs['gradient'] ) || ! empty( $style['color']['gradient'] ) || ! empty( $style['background']['backgroundImage'] ) ) {
			return 'custom';
		}

		$slug = $attrs['backgroundColor'] ?? '';
		// Navigation has no color support and keeps its custom value in an attribute of its own.
		$value = $style['color']['background'] ?? $attrs['customBackgroundColor'] ?? '';
		if ( '' === $slug && is_string( $value ) ) {
			$slug = self::get_palette_slug( $value );
		}
		if ( is_string( $slug ) && '' !== $slug ) {
			return self::get_slug_background( $slug );
		}

		return is_string( $value ) && '' !== $value && ! self::is_see_through( $value ) ? 'custom' : '';
	}

	/**
	 * What kind of background a color slug gives.
	 *
	 * @param string $slug The slug.
	 * @return string As get_light_background().
	 */
	private static function get_slug_background( string $slug ): string {
		if ( isset( Dark_Palette::LIGHT[ $slug ] ) || in_array( $slug, self::LEGACY_SLUGS, true ) || isset( Dark_Mode::get_light_palette()[ $slug ] ) ) {
			return 'palette';
		}

		// Core still prints its default palette, which has no dark version, for posts that use it.
		return in_array( $slug, self::get_core_slugs(), true ) ? 'custom' : '';
	}

	/**
	 * The slugs of core's default palette.
	 *
	 * @return string[]
	 */
	private static function get_core_slugs(): array {
		return array_column( \wp_get_global_settings( [ 'color', 'palette' ] )['default'] ?? [], 'slug' );
	}

	/**
	 * Whether a color is so see-through that the page behind it decides how it looks.
	 *
	 * A custom property counts when it falls back to a see-through color, since its own value is unknown here.
	 *
	 * @param string $value The CSS color.
	 * @return bool
	 */
	private static function is_see_through( string $value ): bool {
		$value = strtolower( trim( $value ) );
		if ( preg_match( '/^var\(\s*--[\w-]+\s*,(.+)\)$/', $value, $matches ) ) {
			return self::is_see_through( $matches[1] );
		}
		if ( 'transparent' === $value ) {
			return true;
		}
		if ( preg_match( '/^#(?:[0-9a-f]{3}([0-9a-f])|[0-9a-f]{6}([0-9a-f]{2}))$/', $value, $matches ) ) {
			$alpha = isset( $matches[2] ) ? hexdec( $matches[2] ) / 255 : hexdec( $matches[1] ) / 15;

			return $alpha < 0.5;
		}
		if ( preg_match( '/^(?:rgba|hsla)\([^,]+,[^,]+,[^,]+,\s*([\d.]+)(%?)\s*\)$|\/\s*([\d.]+)(%?)\s*\)$/', $value, $matches ) ) {
			$alpha   = isset( $matches[3] ) ? (float) $matches[3] : (float) $matches[1];
			$percent = isset( $matches[4] ) ? $matches[4] : ( $matches[2] ?? '' );

			return ( '%' === $percent ? $alpha / 100 : $alpha ) < 0.5;
		}

		return false;
	}

	/**
	 * Whether a block type puts its background on an element inside its wrapper.
	 *
	 * @param string $name The block name.
	 * @return bool
	 */
	private static function is_serialized_inside( string $name ): bool {
		if ( in_array( $name, [ 'core/button', 'core/cover' ], true ) ) {
			return false;
		}
		$block_type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );

		return $block_type && \wp_should_skip_block_supports_serialization( $block_type, 'color', 'background' );
	}

	/**
	 * The hover and press fills of a button with a dark background.
	 *
	 * @param array $attrs The block attributes.
	 * @return string Declarations, or an empty string when the colors are not plain hex colors.
	 */
	private static function get_button_states( array $attrs ): string {
		$light = Dark_Mode::get_light_palette();
		$dark  = $attrs[ self::ATTRIBUTE ];
		$fill  = Contrast::resolve_color( $dark['background'] ?? '', $light );
		$text  = Contrast::resolve_color( $dark['text'] ?? '', $light );
		if ( '' === $fill ) {
			return '';
		}

		$states = Button_States::get_state_colors( $fill, '' === $text ? '#ffffff' : $text );

		return null === $states ? '' : sprintf( '--newspack--dark--background-hover:%s;--newspack--dark--background-pressed:%s;', $states['hover'], $states['pressed'] );
	}

	/**
	 * The slug of a preset reference.
	 *
	 * @param string $value A value such as var:preset|color|accent or var(--wp--preset--color--accent).
	 * @param string $type  The preset type, color or gradient.
	 * @return string The slug, or an empty string when the value is not a reference.
	 */
	private static function get_preset_slug( string $value, string $type ): string {
		$pattern = sprintf( '/^(?:var:preset\|%1$s\|([a-z0-9_-]+)|var\(\s*--wp--preset--%1$s--([a-z0-9_-]+)\s*\))$/i', $type );

		return preg_match( $pattern, trim( $value ), $matches ) ? end( $matches ) : '';
	}

	/**
	 * The slug of the palette color a value shows, with or without a fallback for other themes.
	 *
	 * When this site has no such color, the fallback is what shows, so that is read instead.
	 *
	 * @param string $value A value such as var:preset|color|base-2 or var(--wp--preset--color--base-2, #f0f0f0).
	 * @return string The slug, or an empty string when the value is not a palette color.
	 */
	private static function get_palette_slug( string $value ): string {
		$value = trim( $value );
		if ( preg_match( '/^var\(\s*--wp--preset--color--([a-z0-9_-]+)\s*,(.+)\)$/i', $value, $matches ) ) {
			// Contrast prints accent-contrast outside the palette.
			if ( 'accent-contrast' === $matches[1] || isset( Dark_Mode::get_light_palette()[ $matches[1] ] ) ) {
				return $matches[1];
			}

			// Core prints its default colors on every site, so their fallback never shows.
			return in_array( $matches[1], self::get_core_slugs(), true ) ? '' : self::get_palette_slug( $matches[2] );
		}

		return self::get_preset_slug( $value, 'color' );
	}

	/**
	 * Whether a value is a CSS color, and nothing that could end a declaration.
	 *
	 * @param mixed $value The value.
	 * @return bool
	 */
	public static function is_css_color( $value ): bool {
		return is_string( $value )
			&& 1 === preg_match( '/^(?:#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})|[a-z]+|(?:' . self::COLOR_FUNCTIONS . ')\([\w\s.,%\/+-]*\))$/i', trim( $value ) );
	}

	/**
	 * Turn a color attribute into a CSS value.
	 *
	 * @param mixed $value The attribute value.
	 * @return string The CSS value, or an empty string when it is not a color.
	 */
	private static function to_css_color( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}

		$slug = self::get_preset_slug( $value, 'color' );
		if ( '' !== $slug ) {
			return self::get_light_color( $slug );
		}

		return self::is_css_color( $value ) ? trim( $value ) : '';
	}

	/**
	 * The light palette's color for a slug, whatever the scheme.
	 *
	 * @param string $slug The slug.
	 * @return string
	 */
	private static function get_light_color( string $slug ): string {
		$name = \_wp_to_kebab_case( $slug );

		return sprintf( 'var(--newspack--light--%1$s,var(--wp--preset--color--%1$s))', $name );
	}

	/**
	 * Turn a gradient attribute into a CSS value.
	 *
	 * @param mixed $value The attribute value.
	 * @return string The CSS value, or an empty string when it is not a gradient.
	 */
	private static function to_css_gradient( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}

		$slug = self::get_preset_slug( $value, 'gradient' );
		if ( '' !== $slug ) {
			return sprintf( 'var(--wp--preset--gradient--%s)', \_wp_to_kebab_case( $slug ) );
		}

		// Reduce every color inside to a letter. What is left has to be one gradient function around plain stops.
		$value = trim( $value );
		$plain = preg_replace( '/(?:' . self::COLOR_FUNCTIONS . ')\([\w\s.,%\/+-]*\)|var\(\s*--wp--preset--color--[a-z0-9-]+\s*\)/i', 'c', $value );
		if ( 1 !== preg_match( '/^(?:repeating-)?(?:linear|radial|conic)-gradient\([\w\s.,%#+-]+\)$/i', $plain ) ) {
			return '';
		}

		return preg_replace_callback(
			'/var\(\s*--wp--preset--color--([a-z0-9-]+)\s*\)/i',
			fn( $matches ) => self::get_light_color( $matches[1] ),
			$value
		);
	}

	/**
	 * The rules that show the dark colors. Dark_Mode wraps them in the dark scope.
	 *
	 * They live in PHP and not in the theme's stylesheet because the editor
	 * loads that stylesheet too. There, a rule that answers to the device would
	 * turn the canvas dark on its own, and with dark mode off it would still apply.
	 *
	 * Inside a pinned block they do nothing, since everything there is as on the light page.
	 *
	 * @return string[] Declarations keyed by selector suffix.
	 */
	public static function get_rules(): array {
		$outside = ':not(.newspack-keep-light, .newspack-keep-light *)';
		$block   = $outside . ':not(.wp-block-button)';
		$button  = ' .wp-block-button%s' . $outside . ' .wp-block-button__link';
		$text    = 'color: var(--newspack--dark--text) !important;';
		$fill    = 'background-color: var(--newspack--dark--background) !important;';
		$image   = 'background-image: var(--newspack--dark--gradient) !important;';

		return [
			// Focus_Color writes the light text color inline, so the focus color needs !important as well.
			' .has-newspack-dark-text' . $block           => $text . ' --wp--custom--focus--color: var(--newspack--dark--text) !important;',
			' .has-newspack-dark-background' . $block     => $fill,
			// The light gradient lies over the background color.
			' .has-newspack-dark-background:is([class*="-gradient-background"], [style*="gradient("], [style*="background-image:var(--wp--preset--gradient--"]):not(.has-newspack-dark-gradient, [style*="background-clip:text"], [style*="background-clip: text"])' . $block => 'background-image: none !important;',
			' .has-newspack-dark-gradient' . $block       => $image,
			sprintf( $button, '.has-newspack-dark-text' ) => $text,
			sprintf( $button, '.has-newspack-dark-background' ) => $fill . ' background-image: none !important;',
			sprintf( $button, '.has-newspack-dark-gradient' ) => $image,
			sprintf( $button, '.has-newspack-dark-background' ) . ':active:not([contenteditable="true"])' => 'background-color: var(--newspack--dark--background-pressed, var(--newspack--dark--background)) !important;',
		];
	}

	/**
	 * The hover rules, for devices that can hover. Kept apart because a tap leaves :hover on.
	 *
	 * @return string[] Declarations keyed by selector suffix.
	 */
	public static function get_hover_rules(): array {
		return [
			' .wp-block-button.has-newspack-dark-background:not(.newspack-keep-light, .newspack-keep-light *) .wp-block-button__link:hover:not(:active, [contenteditable="true"])' => 'background-color: var(--newspack--dark--background-hover, var(--newspack--dark--background)) !important;',
		];
	}
}

Block_Dark_Colors::init();
