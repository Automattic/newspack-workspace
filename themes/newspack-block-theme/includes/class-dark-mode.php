<?php
/**
 * Newspack Block Theme dark mode.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the site in a dark palette when the reader's device, or the reader, asks for it.
 *
 * Pages are edge cached, so PHP prints the same page for everyone. The page
 * carries both palettes, and a script in the head marks the html element when
 * the reader picked a scheme in this browser.
 */
final class Dark_Mode {
	const THEME_SUPPORT = 'newspack-dark-mode';

	const OPTION = 'newspack_dark_mode';

	/**
	 * The key in settings.custom of the user global styles that holds the dark colors the publisher picked.
	 */
	const OVERRIDES_SETTING = 'newspackDarkPalette';

	const REST_NAMESPACE = 'newspack-block-theme/v1';

	const HANDLE = 'newspack-block-theme-dark-mode';

	/**
	 * The html element of a page that follows a dark device, and of one the reader switched to dark.
	 *
	 * :root is repeated to outrank the light tokens, which the theme prints at :root:root.
	 */
	const FOLLOWING = ':root:root:not([data-newspack-scheme="light"])';

	const CHOSEN = ':root:root[data-newspack-scheme="dark"]';

	/**
	 * Dark colors of the global styles being saved, the innermost save last.
	 *
	 * @var array[]
	 */
	private static $captured_overrides = [];

	/**
	 * Generated dark palettes of this request, keyed by a hash of their inputs.
	 *
	 * @var array[]
	 */
	private static $generated = [];

	/**
	 * Initializer.
	 */
	public static function init(): void {
		\add_action( 'after_setup_theme', [ __CLASS__, 'theme_support' ] );
		\add_action( 'init', [ __CLASS__, 'register_setting' ] );
		\add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
		// Ahead of every stylesheet, so the first paint is already in the right scheme.
		\add_action( 'wp_head', [ __CLASS__, 'print_head_script' ], -100 );
		\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_styles' ], 20 );
		// After Core::enqueue_block_assets(), which enqueues the editor script.
		\add_action( 'enqueue_block_assets', [ __CLASS__, 'add_editor_data' ], 20 );
		// Either side of wp_filter_global_styles_post(), which core runs at 9 for users without unfiltered_html.
		foreach ( [ 'content_save_pre', 'content_filtered_save_pre' ] as $hook ) {
			\add_filter( $hook, [ __CLASS__, 'capture_overrides' ], 8 );
			\add_filter( $hook, [ __CLASS__, 'restore_overrides' ], 10 );
		}
	}

	/**
	 * Declare theme support.
	 */
	public static function theme_support(): void {
		\add_theme_support( self::THEME_SUPPORT );
	}

	/**
	 * Register the option that turns dark mode off.
	 */
	public static function register_setting(): void {
		\register_setting(
			'newspack_block_theme',
			self::OPTION,
			[
				'type'              => 'boolean',
				'label'             => \__( 'Dark mode', 'newspack-block-theme' ),
				'description'       => \__( 'Whether readers can see the site in dark mode.', 'newspack-block-theme' ),
				'default'           => true,
				'show_in_rest'      => true,
				'sanitize_callback' => [ __CLASS__, 'sanitize_option' ],
			]
		);
	}

	/**
	 * Store the option as '1' or '0'.
	 *
	 * @param mixed $value The value.
	 * @return string
	 */
	public static function sanitize_option( $value ): string {
		return \rest_sanitize_boolean( $value ) ? '1' : '0';
	}

	/**
	 * Whether the site's own setting is on.
	 *
	 * @return bool
	 */
	private static function is_option_on(): bool {
		return (bool) \rest_sanitize_boolean( \get_option( self::OPTION, '1' ) );
	}

	/**
	 * Whether this request's page has a dark version.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		/**
		 * Filters whether this request's page has a dark version.
		 *
		 * @param bool $enabled True when the setting is on and the light palette has a light base.
		 */
		return self::are_plugins_ready() && (bool) \apply_filters( 'newspack_dark_mode_enabled', self::is_option_on() && self::is_light_base() );
	}

	/**
	 * Whether the active Newspack plugins know about dark mode. An older version of either prints light colors of its
	 * own on the page: newspack-plugin for My Account and forms, newspack-multibranded-site for a brand.
	 *
	 * @return bool True too for a plugin that is not active.
	 */
	private static function are_plugins_ready(): bool {
		$is_ready = static fn( string $plugin, string $dark_mode ): bool => ! class_exists( $plugin ) || class_exists( $dark_mode );

		return $is_ready( '\Newspack\Newspack', '\Newspack\Dark_Mode' )
			&& $is_ready( '\Newspack_Multibranded_Site\Block_Theme\Block_Theme', '\Newspack_Multibranded_Site\Block_Theme\Dark_Mode' );
	}

	/**
	 * Whether the palette's base is light. A palette that is dark already has nothing to switch to.
	 *
	 * @param string[]|null $palette Colors keyed by slug, or null for this request's palette.
	 * @return bool False too when the base is not a plain hex color, because its lightness is unknown.
	 */
	public static function is_light_base( ?array $palette = null ): bool {
		$base = Contrast::resolve_color( 'var:preset|color|base', $palette );

		return '' !== $base && ! Status_Colors::is_dark( $base );
	}

	/**
	 * The palette of this request, with the publisher's colors over the theme's.
	 *
	 * @return string[] Colors keyed by slug.
	 */
	public static function get_light_palette(): array {
		$origins = \wp_get_global_settings( [ 'color', 'palette' ] );
		$palette = [];
		foreach ( [ 'theme', 'custom' ] as $origin ) {
			foreach ( $origins[ $origin ] ?? [] as $entry ) {
				if ( isset( $entry['slug'], $entry['color'] ) ) {
					$palette[ $entry['slug'] ] = $entry['color'];
				}
			}
		}

		return self::sanitize_palette( $palette );
	}

	/**
	 * The dark palette of this request.
	 *
	 * @return string[] Colors keyed by slug.
	 */
	public static function get_palette(): array {
		return self::build_palette( self::get_light_palette(), self::get_overrides() );
	}

	/**
	 * The dark colors the publisher picked in Styles.
	 *
	 * @return string[] Hex colors keyed by slug.
	 */
	public static function get_overrides(): array {
		// Not read by path: for a missing path, core returns all the settings.
		$overrides = \wp_get_global_settings()['custom'][ self::OVERRIDES_SETTING ] ?? null;

		return is_array( $overrides ) ? self::sanitize_palette( $overrides ) : [];
	}

	/**
	 * Remember the dark colors in global styles that are being saved.
	 *
	 * @param mixed $content The slashed post content.
	 * @return mixed The same content.
	 */
	public static function capture_overrides( $content ) {
		$data      = self::decode_global_styles( $content );
		$overrides = $data['settings']['custom'][ self::OVERRIDES_SETTING ] ?? null;

		// One entry for every run, empty or not, so a save inside another save takes back its own.
		self::$captured_overrides[] = is_array( $overrides ) ? $overrides : [];

		return $content;
	}

	/**
	 * Put the dark colors back after core dropped them with the rest of settings.custom.
	 *
	 * Only hex colors for slugs in the palette return, since nothing checks them after this.
	 *
	 * @param mixed $content The slashed post content.
	 * @return mixed The content, changed only when core's filter removed dark colors.
	 */
	public static function restore_overrides( $content ) {
		$captured = array_pop( self::$captured_overrides );
		if ( ! $captured || false === \has_filter( \current_filter(), 'wp_filter_global_styles_post' ) ) {
			return $content;
		}
		$data = self::decode_global_styles( $content );
		if ( ! $data || isset( $data['settings']['custom'][ self::OVERRIDES_SETTING ] ) ) {
			return $content;
		}

		// A color added in this save is not in the site's palette yet.
		$slugs = self::get_light_palette();
		foreach ( [ 'theme', 'custom' ] as $origin ) {
			$slugs += array_column( $data['settings']['color']['palette'][ $origin ] ?? [], 'color', 'slug' );
		}
		$overrides = array_filter(
			array_intersect_key( $captured, $slugs ),
			fn( $color ) => is_string( $color ) && 1 === preg_match( '/^#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/iD', $color )
		);
		if ( ! $overrides ) {
			return $content;
		}
		$data['settings']['custom'][ self::OVERRIDES_SETTING ] = $overrides;

		// The flags core's filter uses.
		return \wp_slash( \wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP ) );
	}

	/**
	 * Read slashed post content as user global styles.
	 *
	 * @param mixed $content The slashed post content.
	 * @return array The decoded data, or an empty array when it is something else.
	 */
	private static function decode_global_styles( $content ): array {
		if ( ! is_string( $content ) || ! str_contains( $content, 'isGlobalStylesUserThemeJSON' ) ) {
			return [];
		}
		$data = json_decode( \wp_unslash( $content ), true );

		return is_array( $data ) && true === ( $data['isGlobalStylesUserThemeJSON'] ?? false ) ? $data : [];
	}

	/**
	 * Generate the dark palette, then apply the publisher's picks and the filter.
	 *
	 * @param string[] $light     Light colors keyed by slug.
	 * @param string[] $overrides Dark colors the publisher picked, keyed by slug.
	 * @return string[] Dark colors keyed by slug.
	 */
	private static function build_palette( array $light, array $overrides ): array {
		// The base first, so the other colors are measured on the one the page will have.
		$reference = array_intersect_key( $overrides, [ 'base' => true ] );
		$key       = md5( (string) \wp_json_encode( [ $light, $reference ] ) );
		if ( ! isset( self::$generated[ $key ] ) ) {
			self::$generated[ $key ] = Dark_Palette::generate( $light, $reference );
		}
		$dark = array_replace( self::$generated[ $key ], array_intersect_key( $overrides, $light ) );

		/**
		 * Filters the dark palette.
		 *
		 * @param string[] $dark  Dark colors keyed by slug.
		 * @param string[] $light Light colors keyed by slug.
		 */
		$filtered = \apply_filters( 'newspack_dark_mode_palette', $dark, $light );

		return is_array( $filtered ) ? self::sanitize_palette( $filtered ) : $dark;
	}

	/**
	 * Drop palette entries that cannot be printed in a stylesheet.
	 *
	 * @param array $palette Colors keyed by slug.
	 * @return string[]
	 */
	private static function sanitize_palette( array $palette ): array {
		return array_filter(
			$palette,
			fn( $color, $slug ) => 1 === preg_match( '/^[a-z0-9_-]+$/i', (string) $slug ) && Block_Dark_Colors::is_css_color( $color ),
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * Wrap declarations in both dark triggers: a dark device, and the reader's own choice.
	 *
	 * Only on screen. Browsers drop backgrounds in print, which would leave light text on white paper.
	 *
	 * @param string $declarations    CSS declarations.
	 * @param string $selector_suffix What follows ':root' in the selector, such as ' .my-class'. One selector, not a list.
	 * @return string The rules, or an empty string when there is nothing to declare.
	 */
	public static function scope_css( string $declarations, string $selector_suffix = '' ): string {
		$declarations = trim( $declarations );
		if ( '' === $declarations ) {
			return '';
		}

		return sprintf(
			'@media screen and (prefers-color-scheme: dark) { %1$s%3$s { %4$s } } @media screen { %2$s%3$s { %4$s } }',
			self::FOLLOWING,
			self::CHOSEN,
			$selector_suffix,
			$declarations
		) . "\n";
	}

	/**
	 * Wrap declarations for the editor canvas, where only the attribute counts.
	 *
	 * The attribute sits on the canvas document's html element, or on the
	 * styles wrapper when the canvas is not an iframe. The wrapper is listed
	 * for the first case too, because the editor prints the palette on it.
	 *
	 * @param string $declarations    CSS declarations.
	 * @param string $selector_suffix What follows the canvas root in the selector.
	 * @return string
	 */
	private static function scope_canvas_css( string $declarations, string $selector_suffix = '' ): string {
		$declarations = trim( $declarations );
		if ( '' === $declarations ) {
			return '';
		}

		$roots = [ self::CHOSEN . ' .editor-styles-wrapper', ':root:root .editor-styles-wrapper[data-newspack-scheme="dark"]' ];
		if ( '' === $selector_suffix ) {
			$roots[] = self::CHOSEN;
		}

		return sprintf( '%s { %s }', implode( ', ', array_map( fn( $root ) => $root . $selector_suffix, $roots ) ), $declarations ) . "\n";
	}

	/**
	 * The front end's dark mode stylesheet.
	 *
	 * @param string[] $light Light colors keyed by slug.
	 * @param string[] $dark  Dark colors keyed by slug.
	 * @return string
	 */
	public static function get_css( array $light, array $dark ): string {
		return self::build_css( $light, $dark, [ __CLASS__, 'scope_css' ] );
	}

	/**
	 * The editor canvas's dark mode stylesheet.
	 *
	 * @param string[] $light Light colors keyed by slug.
	 * @param string[] $dark  Dark colors keyed by slug.
	 * @return string
	 */
	public static function get_canvas_css( array $light, array $dark ): string {
		return self::build_css( $light, $dark, [ __CLASS__, 'scope_canvas_css' ] );
	}

	/**
	 * Build the stylesheet.
	 *
	 * @param string[] $light Light colors keyed by slug.
	 * @param string[] $dark  Dark colors keyed by slug.
	 * @param callable $scope Wraps declarations and a selector suffix in the dark scope.
	 * @return string
	 */
	private static function build_css( array $light, array $dark, callable $scope ): string {
		$frozen = '';
		$pinned = '';
		foreach ( $light as $slug => $color ) {
			$name    = \_wp_to_kebab_case( $slug );
			$frozen .= sprintf( ' --newspack--light--%s: %s;', $name, $color );
			$pinned .= sprintf( ' --wp--preset--color--%1$s: var(--newspack--light--%1$s);', $name );
		}

		$palette = '';
		foreach ( $dark as $slug => $color ) {
			$palette .= sprintf( ' --wp--preset--color--%s: %s;', \_wp_to_kebab_case( $slug ), $color );
		}

		$aliases = self::get_color_aliases();
		$focus   = $aliases['--wp--custom--focus--color'] ?? '';
		unset( $aliases['--wp--custom--focus--color'] );
		$light_tokens = self::get_tokens( $light );
		foreach ( $aliases as $name => $value ) {
			if ( ! str_contains( $light_tokens, $name . ':' ) ) {
				$pinned .= sprintf( ' %s: %s;', $name, $value );
			}
		}

		/*
		 * color-scheme makes scrollbars and form controls follow. It also decides
		 * how an iframe is painted: an ad or embed from another site that says
		 * nothing about color schemes is a light page, and the browser puts an
		 * opaque white canvas behind a light page in a dark one. That is kept on
		 * purpose. Those documents often have dark text and no background, and
		 * would be unreadable on the dark page.
		 */
		$css  = sprintf( ":root { %s }\n", trim( $frozen ) );
		$css .= $scope( 'color-scheme: dark; --newspack--shade: white;' . $palette . ' ' . self::get_tokens( $dark ) );

		// A custom property is resolved where it is declared, so everything made from the palette is declared again.
		$css .= $scope( 'color-scheme: light; --newspack--shade: black;' . $pinned . ' ' . $light_tokens, ' .newspack-keep-light' );

		// The text a block would have inherited from the light page. Cover's text color comes from its own stylesheet.
		$css .= $scope(
			'color: var(--wp--preset--color--contrast);' . ( '' === $focus ? '' : sprintf( ' --wp--custom--focus--color: %s;', $focus ) ),
			' .newspack-keep-light:not(.has-text-color, .wp-block-cover, .wp-block-cover-image, .newspack-keep-light *)'
		);

		// A button's focus ring is drawn on the page around it, which is dark.
		if ( isset( $dark['contrast'] ) ) {
			$css .= $scope(
				sprintf( '--wp--custom--focus--color: %s;', $dark['contrast'] ),
				' .wp-block-button.newspack-keep-light:not(.newspack-keep-light *)'
			);
		}

		foreach ( array_merge( Block_Dark_Colors::get_rules(), self::get_fixes() ) as $suffix => $declarations ) {
			$css .= $scope( $declarations, $suffix );
		}
		foreach ( Block_Dark_Colors::get_hover_rules() as $suffix => $declarations ) {
			$css .= '@media (hover: hover) and (pointer: fine) { ' . trim( $scope( $declarations, $suffix ) ) . " }\n";
		}

		return $css;
	}

	/**
	 * The tokens PHP works out from a palette.
	 *
	 * @param string[] $palette Colors keyed by slug.
	 * @return string The declarations.
	 */
	private static function get_tokens( array $palette ): string {
		return trim(
			Contrast::get_declarations( $palette )
			. Elevation::get_declarations( $palette )
			. Status_Colors::get_declarations( $palette )
			. Button_Hover_Guard::get_declarations( $palette )
			. Outline_Button_Guard::get_declarations( $palette )
		);
	}

	/**
	 * The custom properties from theme.json and Styles that are made from palette colors.
	 *
	 * @return string[] CSS values keyed by custom property.
	 */
	private static function get_color_aliases(): array {
		$settings = \wp_get_global_settings();
		$aliases  = [];

		$custom = $settings['custom'] ?? [];
		unset( $custom[ self::OVERRIDES_SETTING ] );
		// The elevation tokens are all needed, since the dark scope changes each of them.
		$elevation = self::flatten( $custom['elevation'] ?? [], '--wp--custom--elevation' );
		$aliases   = array_merge( $elevation, array_filter( self::flatten( $custom, '--wp--custom' ), [ __CLASS__, 'is_made_from_color' ] ) );

		// Field values can also point at the status colors, which the dark scope changes too.
		foreach ( Field_Styles::get_properties() as $name => $value ) {
			if ( self::is_made_from_color( $value ) || 1 === preg_match( '/var\(\s*--wp--custom--color--/', $value ) ) {
				$aliases[ Field_Styles::PREFIX . $name ] = $value;
			}
		}

		$presets = [
			'--wp--preset--shadow'   => [ $settings['shadow']['presets'] ?? [], 'shadow' ],
			'--wp--preset--gradient' => [ $settings['color']['gradients'] ?? [], 'gradient' ],
		];
		foreach ( $presets as $prefix => [ $origins, $key ] ) {
			foreach ( [ 'default', 'theme', 'custom' ] as $origin ) {
				foreach ( $origins[ $origin ] ?? [] as $preset ) {
					if ( isset( $preset['slug'], $preset[ $key ] ) && self::is_made_from_color( $preset[ $key ] ) ) {
						$aliases[ $prefix . '--' . \_wp_to_kebab_case( $preset['slug'] ) ] = $preset[ $key ];
					}
				}
			}
		}

		return $aliases;
	}

	/**
	 * Whether a CSS value refers to a token the dark scope changes.
	 *
	 * @param mixed $value The value.
	 * @return bool
	 */
	private static function is_made_from_color( $value ): bool {
		return is_string( $value )
			&& 1 === preg_match( '/var\(\s*--wp--(?:preset--color|custom--elevation)--/', $value )
			&& 1 !== preg_match( '/[{};<]/', $value );
	}

	/**
	 * Flatten settings.custom into custom properties, as core does.
	 *
	 * @param array  $settings The settings.
	 * @param string $prefix   The property name so far.
	 * @return array Values keyed by custom property.
	 */
	private static function flatten( array $settings, string $prefix ): array {
		$flat = [];
		foreach ( $settings as $key => $value ) {
			$name = $prefix . '--' . \_wp_to_kebab_case( (string) $key );
			if ( is_array( $value ) ) {
				$flat += self::flatten( $value, $name );
			} else {
				$flat[ $name ] = $value;
			}
		}

		return $flat;
	}

	/**
	 * Rules for other stylesheets that fix a light color where the palette cannot reach it.
	 *
	 * @return string[] Declarations keyed by selector suffix.
	 */
	private static function get_fixes(): array {
		$outside = ':not(.newspack-keep-light *)';
		// The theme's flattened vertical menus show their submenus in place, on the page.
		$menu = ' .wp-block-navigation:not(.is-style-flatten.is-vertical, .newspack-keep-light, .newspack-keep-light *)';
		// The brands whose own color is black or close to it.
		$dark_logos = ':is(.wp-social-link-codepen, .wp-social-link-fivehundredpx, .wp-social-link-github, .wp-social-link-goodreads, .wp-social-link-medium, .wp-social-link-patreon, .wp-social-link-threads, .wp-social-link-tiktok, .wp-social-link-tumblr, .wp-social-link-x)';

		return [
			// A dark surface matches the dark page, so it gets an edge unless it has a border of its own.
			' .' . Block_Dark_Colors::DARK_SURFACE_CLASS . '.' . Block_Dark_Colors::PINNED_CLASS . ':not(.has-border-color, [style*="border:"], [style*="border-width"], [style*="border-style"], [style*="border-color"], [style*="border-top:"], [style*="border-top-width"], [style*="border-top-style"], [style*="border-top-color"])' => 'border-top: 1px solid color-mix( in oklab, currentColor 14%, transparent );',
			// Core fixes submenus and the open menu at black on white.
			$menu . ':not(.has-background) .wp-block-navigation__submenu-container:not(.has-background)' => 'background-color: var(--wp--preset--color--base-2); border-color: var(--wp--preset--color--base-3);',
			$menu . ':not(.has-text-color) .wp-block-navigation__submenu-container:not(.has-text-color)' => 'color: var(--wp--preset--color--contrast);',
			$menu . ':not(.has-background) .wp-block-navigation__responsive-container.is-menu-open:not(.has-background)' => 'background-color: var(--wp--preset--color--base);',
			$menu . ':not(.has-text-color) .wp-block-navigation__responsive-container.is-menu-open:not(.has-text-color)' => 'color: var(--wp--preset--color--contrast);',
			' .wp-block-social-links.is-style-logos-only:not(.has-icon-color)' . $outside . ' ' . $dark_logos => 'color: var(--wp--preset--color--contrast);',
			' .wp-block-calendar table:not(.has-text-color)' . $outside => 'color: var(--wp--preset--color--contrast);',
			' .wp-block-calendar table:not(.has-text-color)' . $outside . ' :is(th, td)' => 'border-color: var(--wp--preset--color--base-3);',
			' .wp-block-calendar table:not(.has-background)' . $outside . ' th' => 'background: var(--wp--preset--color--base-2);',
			' body .jetpack-instant-search:not([class*="--dark"])' => '--jp--color--text: var(--wp--preset--color--contrast); --jp--color--text-light: var(--wp--preset--color--contrast-3); --jp--color--background: var(--wp--preset--color--base); --jp--color--background-light: var(--wp--preset--color--base-2); --jp--color--border: var(--wp--preset--color--base-3); --np--search--close-icon: var(--np--search--close-icon-white); --np--search--icon: var(--np--search--icon-white);',
		];
	}

	/**
	 * Print the script that applies the reader's choice and offers window.newspackDarkMode.
	 */
	public static function print_head_script(): void {
		if ( ! self::is_enabled() ) {
			return;
		}

		\wp_print_inline_script_tag( self::get_head_script(), [ 'id' => self::HANDLE . '-js' ] );
	}

	/**
	 * The head script.
	 *
	 * The choice is stored only while it differs from the device, so a browser
	 * that was switched back follows its device again.
	 *
	 * @return string
	 */
	private static function get_head_script(): string {
		return <<<'JS'
( function () {
	var KEY = 'newspack-color-scheme';
	var ATTRIBUTE = 'data-newspack-scheme';
	var root = document.documentElement;
	var device = window.matchMedia( '(prefers-color-scheme: dark)' );

	function system() {
		return device.matches ? 'dark' : 'light';
	}

	function get() {
		return root.getAttribute( ATTRIBUTE ) || system();
	}

	// Storage throws when the browser blocks it. The choice then lasts for this page, and there is nothing to read.
	function read() {
		try {
			var value = window.localStorage.getItem( KEY );
			return value === 'light' || value === 'dark' ? value : null;
		} catch ( error ) {
			return undefined;
		}
	}

	function write( scheme ) {
		try {
			if ( scheme ) {
				window.localStorage.setItem( KEY, scheme );
			} else {
				window.localStorage.removeItem( KEY );
			}
		} catch ( error ) {}
	}

	function apply( scheme ) {
		if ( scheme === undefined ) {
			return;
		}
		if ( scheme ) {
			root.setAttribute( ATTRIBUTE, scheme );
		} else {
			root.removeAttribute( ATTRIBUTE );
		}
	}

	function notify() {
		document.dispatchEvent( new CustomEvent( 'newspack-dark-mode-change', { detail: { scheme: get() } } ) );
	}

	apply( read() );

	window.newspackDarkMode = {
		get: get,
		system: system,
		set: function ( scheme ) {
			if ( scheme !== 'light' && scheme !== 'dark' ) {
				return;
			}
			var choice = scheme === system() ? null : scheme;
			write( choice );
			apply( choice );
			notify();
		},
	};

	device.addEventListener( 'change', notify );
	window.addEventListener( 'storage', function ( event ) {
		// The key is null when the other tab cleared all storage.
		if ( event.key === KEY || event.key === null ) {
			apply( read() );
			notify();
		}
	} );
	// A page restored from the back/forward cache missed what changed meanwhile.
	window.addEventListener( 'pageshow', function ( event ) {
		if ( event.persisted ) {
			apply( read() );
			notify();
		}
	} );
} )();
JS;
	}

	/**
	 * Print the dark mode stylesheet on the front end.
	 */
	public static function enqueue_styles(): void {
		if ( ! self::is_enabled() ) {
			return;
		}

		\wp_register_style( self::HANDLE, false, [], \wp_get_theme()->get( 'Version' ) );
		\wp_enqueue_style( self::HANDLE );
		\wp_add_inline_style( self::HANDLE, self::get_css( self::get_light_palette(), self::get_palette() ) );
	}

	/**
	 * Hand the dark mode data to the editor script.
	 */
	public static function add_editor_data(): void {
		if ( ! \wp_script_is( 'editor-script', 'enqueued' ) ) {
			return;
		}

		\wp_add_inline_script(
			'editor-script',
			'window.newspackBlockThemeDarkMode = ' . \wp_json_encode( self::get_editor_data(), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ) . ';',
			'before'
		);
	}

	/**
	 * The data the editor script reads.
	 *
	 * @return array
	 */
	public static function get_editor_data(): array {
		$enabled = self::is_enabled();
		$light   = self::get_light_palette();
		$dark    = self::get_palette();

		return [
			'enabled'       => $enabled,
			// Apart from enabled, so the Site Editor can tell when a new palette makes dark mode possible.
			'optionEnabled' => self::is_option_on(),
			'isDarkBase'    => ! self::is_light_base(),
			'palette'       => (object) $dark,
			'lightPalette'  => (object) $light,
			'darkSlugs'     => Block_Dark_Colors::get_dark_slugs( $light ),
			'css'           => $enabled ? self::get_canvas_css( $light, $dark ) : '',
			'settingsUrl'   => class_exists( 'Newspack\Newspack' ) ? \admin_url( 'admin.php?page=newspack-settings#/theme-and-brand' ) : '',
		];
	}

	/**
	 * Register the endpoint the Site Editor and the brand screen work out dark palettes with.
	 */
	public static function register_routes(): void {
		$colors = [
			'type'                 => 'object',
			'additionalProperties' => [ 'type' => 'string' ],
		];

		\register_rest_route(
			self::REST_NAMESPACE,
			'/dark-palette',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ __CLASS__, 'rest_get_palette' ],
				'permission_callback' => [ __CLASS__, 'rest_permission' ],
				'args'                => [
					'palette'   => $colors + [ 'required' => true ],
					'overrides' => $colors + [ 'default' => [] ],
				],
			]
		);
	}

	/**
	 * Whether the user may work out dark palettes.
	 *
	 * @return bool
	 */
	public static function rest_permission(): bool {
		return \current_user_can( 'edit_theme_options' );
	}

	/**
	 * Work out the dark version of a palette.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response
	 */
	public static function rest_get_palette( \WP_REST_Request $request ): \WP_REST_Response {
		$light    = self::sanitize_palette( (array) $request['palette'] );
		$dark     = self::build_palette( $light, self::sanitize_palette( (array) $request['overrides'] ) );
		$is_light = self::is_light_base( $light );

		return new \WP_REST_Response(
			[
				'palette'    => (object) $dark,
				'css'        => $is_light ? self::get_canvas_css( $light, $dark ) : '',
				'isDarkBase' => ! $is_light,
				'darkSlugs'  => Block_Dark_Colors::get_dark_slugs( $light ),
			]
		);
	}
}

Dark_Mode::init();
