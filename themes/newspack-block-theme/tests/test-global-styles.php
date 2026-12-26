<?php
/**
 * Global styles tests.
 *
 * @package Newspack_Block_Theme
 */

/**
 * Guards the shape of the theme's global styles and how core resolves them.
 */
class Test_Global_Styles extends WP_UnitTestCase {
	/**
	 * The resolved global styles, with every CSS variable replaced by its value.
	 *
	 * @return array
	 */
	private function resolved_styles(): array {
		return wp_get_global_styles( [], [ 'transforms' => [ 'resolve-variables' ] ] );
	}

	/**
	 * The theme's styles merged with one style variation, with every CSS variable replaced by its value.
	 *
	 * @param string $file Path of the variation file inside `styles/`.
	 * @return array
	 */
	private function resolved_variation_styles( string $file ): array {
		$theme = WP_Theme_JSON_Resolver::get_theme_data();
		$theme->merge( new WP_Theme_JSON( wp_json_file_decode( dirname( __DIR__ ) . '/' . $file, [ 'associative' => true ] ), 'theme' ) );
		$data = WP_Theme_JSON::resolve_variables( $theme )->get_raw_data();
		return $data['styles'] ?? [];
	}

	/**
	 * Every JSON file that defines global styles, relative to the theme root.
	 *
	 * @return array
	 */
	public function style_files(): array {
		$files = [ 'theme.json' => [ 'theme.json' ] ];
		foreach ( glob( dirname( __DIR__ ) . '/styles/*.json' ) as $path ) {
			$files[ 'styles/' . basename( $path ) ] = [ 'styles/' . basename( $path ) ];
		}
		return $files;
	}

	/**
	 * Every JSON file that defines global styles, partials and block styles included.
	 *
	 * @return array
	 */
	public function all_style_files(): array {
		$files = $this->style_files();
		foreach ( glob( dirname( __DIR__ ) . '/styles/*/*.json' ) as $path ) {
			$relative           = 'styles/' . basename( dirname( $path ) ) . '/' . basename( $path );
			$files[ $relative ] = [ $relative ];
		}
		return $files;
	}

	/**
	 * Spaces inside var() stop core's resolver from matching the reference.
	 *
	 * @dataProvider all_style_files
	 *
	 * @param string $file Path relative to the theme root.
	 */
	public function test_no_spaced_var_references( $file ) {
		$this->assertDoesNotMatchRegularExpression( '/var\(\s|var\([^()]*\s\)/', file_get_contents( dirname( __DIR__ ) . '/' . $file ) );
	}

	/**
	 * A resolver that eats a closing parenthesis leaves unbalanced values behind.
	 *
	 * @dataProvider style_files
	 *
	 * @param string $file Path relative to the theme root.
	 */
	public function test_resolved_values_have_balanced_parentheses( $file ) {
		$styles = $this->styles_for( $file );
		$this->assertNotEmpty( $styles );
		$bad = [];
		array_walk_recursive(
			$styles,
			function ( $value, $key ) use ( &$bad ) {
				if ( is_string( $value ) && substr_count( $value, '(' ) !== substr_count( $value, ')' ) ) {
					$bad[] = $key . ': ' . $value;
				}
			}
		);
		$this->assertSame( [], $bad );
	}

	/**
	 * The button element resolves to literal values newspack-ui can read.
	 */
	public function test_button_element_resolves_to_literals() {
		$button = $this->resolved_styles()['elements']['button'];

		$this->assertSame( $this->palette()['accent'], strtolower( $button['color']['background'] ) );
		$this->assertSame( '0.5rem', $button['border']['radius'] );
		$this->assertStringNotContainsString( 'var(', $button['typography']['fontFamily'] );
		$this->assertStringNotContainsString( 'var(', $button['typography']['fontSize'] );
		$this->assertStringNotContainsString( 'var( ', $button['color']['text'] );
		$this->assertStringContainsString( 'accent-contrast, ' . $this->palette()['base'], strtolower( $button['color']['text'] ) );
	}

	/**
	 * The theme palette keyed by slug, lowercased.
	 *
	 * @return array
	 */
	private function palette(): array {
		return array_map( 'strtolower', wp_list_pluck( wp_get_global_settings( [ 'color', 'palette', 'theme' ] ), 'color', 'slug' ) );
	}

	/**
	 * No style file declares select styles, so core prints no theme select rule
	 * and selects follow the text input until a publisher styles them.
	 *
	 * @dataProvider style_files
	 *
	 * @param string $file Path relative to the theme root.
	 */
	public function test_no_select_element_styles( $file ) {
		$data = wp_json_file_decode( dirname( __DIR__ ) . '/' . $file, [ 'associative' => true ] );
		$this->assertArrayNotHasKey( 'select', $data['styles']['elements'] ?? [], $file );
	}

	/**
	 * The theme origin stylesheet has no rule for selects.
	 */
	public function test_theme_stylesheet_has_no_select_rule() {
		$css = WP_Theme_JSON_Resolver::get_theme_data()->get_stylesheet( [ 'styles' ] );

		$this->assertDoesNotMatchRegularExpression( '/(^|[{},\s])select\s*[:{,]/', $css );
	}

	/**
	 * The text input element resolves to literals newspack-ui can read.
	 */
	public function test_field_elements_resolve_to_literals() {
		$text_input = $this->resolved_styles()['elements']['textInput'];

		$this->assertStringNotContainsString( 'var(', $text_input['color']['background'] );
		$this->assertStringNotContainsString( 'var(', $text_input['border']['color'] );
		$this->assertStringNotContainsString( 'var(', $text_input['typography']['fontFamily'] );
	}

	/**
	 * The theme's settings merged with a style file.
	 *
	 * @param string $file Path relative to the theme root.
	 * @return array
	 */
	private function settings_for( string $file ): array {
		$theme = WP_Theme_JSON_Resolver::get_theme_data();
		if ( 'theme.json' !== $file ) {
			$theme->merge( new WP_Theme_JSON( wp_json_file_decode( dirname( __DIR__ ) . '/' . $file, [ 'associative' => true ] ), 'theme' ) );
		}
		$settings = $theme->get_settings();
		$palette  = wp_list_pluck( $settings['color']['palette']['theme'] ?? [], 'color', 'slug' );

		return [
			'base'    => strtolower( $palette['base'] ?? '' ),
			'custom'  => $settings['custom'] ?? [],
			'palette' => array_map( 'strtolower', $palette ),
		];
	}

	/**
	 * Native control glyphs match the base: a dark base asks for the dark color scheme.
	 *
	 * @dataProvider style_files
	 *
	 * @param string $file Path relative to the theme root.
	 */
	public function test_color_scheme_follows_the_base( $file ) {
		$settings = $this->settings_for( $file );

		$this->assertSame( Newspack_Block_Theme\Status_Colors::is_dark( $settings['base'] ) ? 'dark' : 'light', $settings['custom']['color-scheme'] ?? null, $file );
	}

	/**
	 * The status colors the theme solves at runtime for each shipped base reach their targets: text APCA Lc 60, edges Lc 25.
	 *
	 * @dataProvider style_files
	 *
	 * @param string $file Path relative to the theme root.
	 */
	public function test_runtime_error_colors_read_on_every_base( $file ) {
		$settings = $this->settings_for( $file );
		$steps    = Newspack_Block_Theme\Status_Colors::steps( $settings['base'], $settings['palette']['accent'] ?? '', $settings['palette']['contrast'] ?? '' );

		$this->assertNotEmpty( $settings['base'], $file . ' base' );
		$this->assertGreaterThanOrEqual( Newspack_Block_Theme\Status_Colors::TEXT_LC, Newspack_Block_Theme\Status_Colors::lc( $steps['error']['text'], $settings['base'] ), $file . ' error text' );
		$this->assertGreaterThanOrEqual( Newspack_Block_Theme\Status_Colors::MARK_LC, Newspack_Block_Theme\Status_Colors::lc( $steps['error']['edge'], $settings['base'] ), $file . ' error edge' );
	}

	/**
	 * Help text reads as muted text on every shipped base: APCA Lc 60.
	 *
	 * @dataProvider style_files
	 *
	 * @param string $file Path relative to the theme root.
	 */
	public function test_help_text_reads_on_every_base( $file ) {
		$settings = $this->settings_for( $file );
		$help     = $settings['custom']['field']['help']['color'] ?? '';
		$slug     = preg_match( '/^var\(--wp--preset--color--([a-z0-9-]+)\)$/', $help, $matches ) ? $matches[1] : '';
		$color    = $settings['palette'][ $slug ] ?? strtolower( $help );

		$this->assertMatchesRegularExpression( '/^#[0-9a-f]{6}$/', $color, $file . ' help color' );
		$this->assertGreaterThanOrEqual( Newspack_Block_Theme\Status_Colors::TEXT_LC, Newspack_Block_Theme\Status_Colors::lc( $color, $settings['base'] ), $file );
	}

	/**
	 * Hover and pressed fills mix the accent toward the base, as newspack-ui does.
	 */
	public function test_button_hover_and_pressed_mix_toward_base() {
		$button = $this->resolved_styles()['elements']['button'];
		$accent = $this->palette()['accent'];

		$this->assertSame( sprintf( 'color-mix( in oklab, %s 85%%, var(--wp--preset--color--base) )', $accent ), strtolower( $button[':hover']['color']['background'] ) );
		$this->assertSame( sprintf( 'color-mix( in oklab, %s 75%%, var(--wp--preset--color--base) )', $accent ), strtolower( $button[':active']['color']['background'] ) );
	}

	/**
	 * The status color roles in theme.json match the derivation's defaults.
	 */
	public function test_status_color_roles_match_defaults() {
		$colors = wp_get_global_settings( [ 'custom', 'color' ] );

		foreach ( Newspack_Block_Theme\Status_Colors::DEFAULTS as $role => $value ) {
			$this->assertArrayHasKey( $role, $colors );
			$this->assertSame( strtolower( $value ), strtolower( $colors[ $role ] ), $role );
		}
	}

	/**
	 * The button mix target defaults to the base preset.
	 */
	public function test_button_mix_target_defaults_to_base() {
		$this->assertSame( 'var(--wp--preset--color--base)', wp_get_global_settings( [ 'custom', 'button', 'mix' ] ) );
	}

	/**
	 * The button text colour does not change between states.
	 */
	public function test_button_text_is_the_same_in_every_state() {
		$button = $this->resolved_styles()['elements']['button'];

		$this->assertSame( $button['color']['text'], $button[':hover']['color']['text'] );
		$this->assertSame( $button['color']['text'], $button[':active']['color']['text'] );
	}

	/**
	 * The state shares match the newspack-ui hover and pressed mixes.
	 */
	public function test_state_shares_match_newspack_ui() {
		$state = wp_get_global_settings( [ 'custom', 'state' ] );

		$this->assertSame( '85%', $state['hover'] );
		$this->assertSame( '75%', $state['pressed'] );
	}

	/**
	 * The resolved state backgrounds keep their parentheses balanced.
	 */
	public function test_resolved_hover_background_is_not_broken() {
		$button = $this->resolved_styles()['elements']['button'];
		foreach ( [ ':hover', ':active' ] as $state ) {
			$value = $button[ $state ]['color']['background'];
			$this->assertSame( substr_count( $value, '(' ), substr_count( $value, ')' ), $value );
			$this->assertStringEndsWith( ')', $value );
		}
	}

	/**
	 * No style variation overrides the button states or inline padding.
	 */
	public function test_no_variation_overrides_button_states() {
		foreach ( glob( dirname( __DIR__ ) . '/styles/*.json' ) as $path ) {
			$button = wp_json_file_decode( $path, [ 'associative' => true ] )['styles']['elements']['button'] ?? [];
			$this->assertArrayNotHasKey( ':hover', $button, basename( $path ) );
			$this->assertArrayNotHasKey( ':active', $button, basename( $path ) );
			$this->assertArrayNotHasKey( 'padding', $button['spacing'] ?? [], basename( $path ) );
		}
	}

	/**
	 * Default buttons use the same inline padding as newspack-ui buttons.
	 */
	public function test_button_inline_padding_matches_newspack_ui() {
		$padding = $this->resolved_styles()['elements']['button']['spacing']['padding'];

		$this->assertSame( '1.25rem', $padding['left'] );
		$this->assertSame( '1.25rem', $padding['right'] );
	}

	/**
	 * The resolved styles for a theme.json or style variation file.
	 *
	 * @param string $file Path relative to the theme root.
	 * @return array
	 */
	private function styles_for( string $file ): array {
		return 'theme.json' === $file ? $this->resolved_styles() : $this->resolved_variation_styles( $file );
	}

	/**
	 * The caption element declares every value newspack-ui reads, as literals.
	 *
	 * @dataProvider style_files
	 *
	 * @param string $file Path relative to the theme root.
	 */
	public function test_caption_element_is_complete( $file ) {
		$caption = $this->styles_for( $file )['elements']['caption'] ?? [];

		foreach ( [ [ 'typography', 'fontFamily' ], [ 'typography', 'fontSize' ], [ 'typography', 'lineHeight' ], [ 'color', 'text' ] ] as $path ) {
			$value = $caption[ $path[0] ][ $path[1] ] ?? '';
			$this->assertNotEmpty( $value, $file . ' ' . implode( '.', $path ) );
			$this->assertStringNotContainsString( 'var(', $value, $file . ' ' . implode( '.', $path ) );
		}
	}

	/**
	 * Captions use the same font as the body in every variation.
	 *
	 * @dataProvider style_files
	 *
	 * @param string $file Path relative to the theme root.
	 */
	public function test_caption_font_follows_body_font( $file ) {
		$styles = $this->styles_for( $file );

		$this->assertSame( $styles['typography']['fontFamily'], $styles['elements']['caption']['typography']['fontFamily'], $file );
	}

	/**
	 * Links have a color and drop the underline on hover.
	 *
	 * @dataProvider style_files
	 *
	 * @param string $file Path relative to the theme root.
	 */
	public function test_link_element_is_complete( $file ) {
		$link = $this->styles_for( $file )['elements']['link'] ?? [];

		$this->assertNotEmpty( $link['color']['text'] ?? '', $file );
		$this->assertSame( 'none', $link[':hover']['typography']['textDecoration'] ?? '', $file );
	}

	/**
	 * Each colour and typography partial paired with the full style variation it is taken from.
	 *
	 * @return array
	 */
	public function partial_files(): array {
		$pairs = [];
		foreach ( glob( dirname( __DIR__ ) . '/styles/[0-9][0-9]-*.json' ) as $path ) {
			$name = preg_replace( '/^\d+-/', '', basename( $path, '.json' ) );
			$full = 'styles/' . basename( $path );
			$pairs[ 'colors/' . $name ]     = [ 'styles/colors/' . $name . '.json', $full, [ 'color', 'palette' ] ];
			$pairs[ 'typography/' . $name ] = [ 'styles/typography/' . $name . '.json', $full, [ 'typography', 'fontFamilies' ] ];
		}
		return $pairs;
	}

	/**
	 * A partial offers the same palette or fonts as its full style variation.
	 *
	 * @dataProvider partial_files
	 *
	 * @param string $partial Partial path relative to the theme root.
	 * @param string $full    Full variation path relative to the theme root.
	 * @param array  $path    Settings path to compare.
	 */
	public function test_partial_matches_its_variation( $partial, $full, $path ) {
		$this->assertFileExists( dirname( __DIR__ ) . '/' . $partial );
		$read = function ( $file ) use ( $path ) {
			$settings = wp_json_file_decode( dirname( __DIR__ ) . '/' . $file, [ 'associative' => true ] )['settings'] ?? [];
			return $settings[ $path[0] ][ $path[1] ] ?? null;
		};

		$this->assertNotEmpty( $read( $full ), $full );
		$this->assertSame( $read( $full ), $read( $partial ), $partial );
	}

	/**
	 * Radius and dimension presets are plain lengths, so newspack-ui and the
	 * editor's controls can read a preset picked in Global Styles.
	 */
	public function test_size_presets_are_literal_lengths() {
		$settings = wp_json_file_decode( dirname( __DIR__ ) . '/theme.json', [ 'associative' => true ] )['settings'];
		$presets  = array_merge( $settings['border']['radiusSizes'], $settings['dimensions']['dimensionSizes'] );

		$this->assertNotEmpty( $presets );
		foreach ( $presets as $preset ) {
			$this->assertMatchesRegularExpression( '/^\d+(\.\d+)?(px|rem)$/', $preset['size'], $preset['slug'] );
		}
	}

	/**
	 * Arc and Ledger replace every radius with their own, and their buttons and fields resolve to plain lengths newspack-ui can read.
	 *
	 * @dataProvider corner_styles
	 *
	 * @param string $file   Path relative to the theme root.
	 * @param string $button The button radius.
	 * @param string $field  The field radius.
	 */
	public function test_corner_styles_replace_every_radius( $file, $button, $field ) {
		$theme_radii = $this->radii( 'theme.json' );
		$style_radii = $this->radii( $file );
		$styles      = $this->resolved_variation_styles( $file );

		$this->assertSame( array_keys( $theme_radii ), array_keys( $style_radii ) );
		$this->assertSame( [], array_intersect_assoc( $theme_radii, $style_radii ), 'Radii left at the default size.' );
		$this->assertSame( $button, $styles['elements']['button']['border']['radius'] );
		$this->assertSame( $field, $styles['elements']['textInput']['border']['radius'] );
	}

	/**
	 * The styles with corners of their own.
	 *
	 * @return array
	 */
	public function corner_styles(): array {
		return [
			'Arc'    => [ 'styles/01-arc.json', '9999px', '1rem' ],
			'Ledger' => [ 'styles/04-ledger.json', '0px', '0px' ],
		];
	}

	/**
	 * Ledger is square, so every one of its radii is zero.
	 */
	public function test_ledger_has_no_rounding() {
		$this->assertSame( [ '0px' ], array_values( array_unique( $this->radii( 'styles/04-ledger.json' ) ) ) );
	}

	/**
	 * Arc rounds images, but full-width ones stay square and the Rounded image style stays a circle.
	 */
	public function test_arc_image_corners() {
		$theme = WP_Theme_JSON_Resolver::get_theme_data();
		$theme->merge( new WP_Theme_JSON( wp_json_file_decode( dirname( __DIR__ ) . '/styles/01-arc.json', [ 'associative' => true ] ), 'theme' ) );
		$css = $theme->get_stylesheet( [ 'styles' ], null, [ 'include_block_style_variations' => true ] );

		$this->assertSame( 1, preg_match( '/\.wp-block-image img[^{]*\{border-radius: var\(--wp--custom--border--radius-large\)/', $css ), 'Rule missing or changed.' );
		$this->assertSame( 1, preg_match( '/\.wp-block-image\.is-style-rounded[^{]*\{border-radius: 9999px/', $css ), 'Rule missing or changed.' );
		$this->assertSame( 1, preg_match( '/\.wp-block-image\.alignfull:not\(\.is-style-rounded\) img\s*\)\{\s*border-radius: 0/', $css ), 'Rule missing or changed.' );
	}

	/**
	 * In Arc, the corners of a Boxed section run parallel to those of an image inside it: the image's radius plus the section's padding.
	 * A box with a single paragraph uses the padding alone, one step down. A box inside another box keeps the image's radius, and a full-width box is square.
	 *
	 * @dataProvider boxed_blocks
	 *
	 * @param string $block The block's name.
	 */
	public function test_arc_boxed_corners_follow_padding( $block ) {
		$theme = WP_Theme_JSON_Resolver::get_theme_data();
		$theme->merge( new WP_Theme_JSON( wp_json_file_decode( dirname( __DIR__ ) . '/styles/01-arc.json', [ 'associative' => true ] ), 'theme' ) );
		$boxed = $theme->get_raw_data()['styles']['blocks'][ $block ]['variations']['section-boxed'];

		foreach ( [ $boxed, $boxed['@mobile'] ] as $styles ) {
			$padding = array_values( array_unique( $styles['spacing']['padding'] ) );
			$this->assertCount( 1, $padding );
			$this->assertStringContainsString( '--newspack--boxed-padding: ' . $padding[0] . ';', $styles['css'] );
		}

		$this->assertSame( 'var(--newspack--boxed-radius, var(--wp--custom--border--radius-large))', $boxed['border']['radius'] );
		$this->assertArrayNotHasKey( 'border', $boxed['@mobile'], 'A radius set in Global Styles would be lost on phones.' );
		$this->assertStringContainsString( '--newspack--boxed-radius: calc( var(--wp--custom--border--radius-large) + var(--newspack--boxed-padding) );', $boxed['css'] );
		$this->assertMatchesRegularExpression( '/&:has\(> p:first-child\).*\{ --newspack--boxed-radius: var\(--newspack--boxed-padding\); \}&:is\(\.is-style-section-boxed \*\) \{ --newspack--boxed-radius: initial; \}&\.alignfull \{ --newspack--boxed-radius: 0px; \}$/', $boxed['css'], 'The exceptions are missing or out of order.' );
	}

	/**
	 * A radius chosen for the Boxed style in Global Styles replaces Arc's on every screen size.
	 */
	public function test_arc_boxed_radius_from_global_styles_holds_on_phones() {
		$theme  = WP_Theme_JSON_Resolver::get_theme_data();
		$chosen = [
			'version' => 3,
			'styles'  => [ 'blocks' => [ 'core/group' => [ 'variations' => [ 'section-boxed' => [ 'border' => [ 'radius' => '8px' ] ] ] ] ] ],
		];
		$theme->merge( new WP_Theme_JSON( wp_json_file_decode( dirname( __DIR__ ) . '/styles/01-arc.json', [ 'associative' => true ] ), 'theme' ) );
		$theme->merge( new WP_Theme_JSON( $chosen, 'custom' ) );
		preg_match_all( '/\.wp-block-group\.is-style-section-boxed[^{]*\{[^}]*border-radius: ([^;}]+)/', $theme->get_stylesheet( [ 'styles' ], null, [ 'include_block_style_variations' => true ] ), $radii );

		$this->assertSame( [ '8px' ], $radii[1] );
	}

	/**
	 * WordPress drops the custom CSS when someone without the unfiltered_html capability saves Arc. Every box then keeps the image's radius.
	 */
	public function test_arc_boxed_corners_fall_back_without_custom_css() {
		WP_Theme_JSON_Resolver::get_theme_data();
		$saved = WP_Theme_JSON::remove_insecure_properties( wp_json_file_decode( dirname( __DIR__ ) . '/styles/01-arc.json', [ 'associative' => true ] ), 'custom' );
		$boxed = $saved['styles']['blocks']['core/group']['variations']['section-boxed'];

		$this->assertArrayNotHasKey( 'css', $boxed );
		$this->assertSame( 'var(--newspack--boxed-radius, var(--wp--custom--border--radius-large))', $boxed['border']['radius'] );
	}

	/**
	 * The blocks with the Boxed section style.
	 *
	 * @return array
	 */
	public function boxed_blocks(): array {
		return [
			'Group'   => [ 'core/group' ],
			'Columns' => [ 'core/columns' ],
			'Column'  => [ 'core/column' ],
		];
	}

	/**
	 * Arc turns pagination into circles, and into pills when a link to the next or previous page carries text.
	 * By default, page links can still shrink, so a story split into many pages fits a phone.
	 */
	public function test_only_arc_pagination_is_round() {
		$theme = WP_Theme_JSON_Resolver::get_theme_data();
		$this->assertSame( 1, preg_match( '/--wp--custom--pagination--min-width: auto;.*--wp--custom--pagination--wrap: nowrap;/', $theme->get_stylesheet( [ 'variables' ] ) ), 'Page links cannot shrink.' );
		$theme->merge( new WP_Theme_JSON( wp_json_file_decode( dirname( __DIR__ ) . '/styles/01-arc.json', [ 'associative' => true ] ), 'theme' ) );
		$css = $theme->get_stylesheet( [ 'variables', 'styles' ] );

		$this->assertSame( 1, preg_match( '/--wp--custom--pagination--radius: 9999px;.*--wp--custom--pagination--width: auto;/', $css ), 'Page numbers are not round.' );
		foreach ( [ 'next', 'previous' ] as $direction ) {
			$this->assertSame( 1, preg_match( '/\.wp-block-query-pagination-' . $direction . '\)\{\s*border-radius: 9999px/', $css ), $direction );
			$this->assertSame( 1, preg_match( '/\.wp-block-query-pagination-' . $direction . ':not\(\[aria-label\]\)\s*\)\{\s*padding: /', $css ), $direction );
			$this->assertSame( 1, preg_match( '/\.wp-block-comments-pagination-' . $direction . '\)\{\s*border-radius: 9999px;\s*padding: /', $css ), $direction );
		}
	}

	/**
	 * A style file's radius tokens and presets by name, without the "full" preset, which is always a pill.
	 *
	 * @param string $file Path relative to the theme root.
	 * @return array
	 */
	private function radii( string $file ): array {
		$settings = wp_json_file_decode( dirname( __DIR__ ) . '/' . $file, [ 'associative' => true ] )['settings'];
		$presets  = array_column( $settings['border']['radiusSizes'], 'size', 'slug' );
		unset( $presets['full'] );
		return array_merge( $settings['custom']['border'], $presets );
	}
}
