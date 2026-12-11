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
	 * Spaces inside var() stop core's resolver from matching the reference.
	 *
	 * @dataProvider style_files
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
	 * The raw element declarations of the theme.
	 *
	 * @return array
	 */
	private function raw_elements(): array {
		return WP_Theme_JSON_Resolver::get_theme_data()->get_raw_data()['styles']['elements'];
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
	 * A field the browser marks invalid looks like one marked aria-invalid: an edge in the error color.
	 */
	public function test_user_invalid_uses_the_error_edge() {
		$invalid = $this->raw_elements()['textInput'][':user-invalid'] ?? [];

		$this->assertSame( 'var(--wp--custom--color--error)', $invalid['border']['color'] ?? null );
		$this->assertSame( 'inset 0 0 0 1px var(--wp--custom--color--error)', $invalid['shadow'] ?? null );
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
			'base'   => strtolower( $palette['base'] ?? '' ),
			'custom' => $settings['custom'] ?? [],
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
	 * On a dark base, error text reaches APCA Lc 75 and the error edge Lc 60.
	 *
	 * @dataProvider style_files
	 *
	 * @param string $file Path relative to the theme root.
	 */
	public function test_error_colors_read_on_dark_bases( $file ) {
		$settings = $this->settings_for( $file );
		$colors   = $settings['custom']['color'];
		if ( ! Newspack_Block_Theme\Status_Colors::is_dark( $settings['base'] ) ) {
			$this->assertNotEmpty( $colors['error'] );
			return;
		}

		$this->assertGreaterThanOrEqual( 75, Newspack_Block_Theme\Status_Colors::lc( strtolower( $colors['error-text'] ), $settings['base'] ), $file . ' error-text' );
		$this->assertGreaterThanOrEqual( 60, Newspack_Block_Theme\Status_Colors::lc( strtolower( $colors['error'] ), $settings['base'] ), $file . ' error' );
	}

	/**
	 * Help text matches newspack-ui's helper text: small, muted and spaced from the field.
	 */
	public function test_help_text_token() {
		$this->assertSame(
			[
				'color'       => 'var(--wp--preset--color--contrast-2)',
				'font-size'   => 'var(--wp--preset--font-size--x-small)',
				'line-height' => 'var(--wp--custom--line-height--x-small)',
				'margin-top'  => 'var(--wp--preset--spacing--20)',
			],
			wp_get_global_settings( [ 'custom', 'field', 'help' ] )
		);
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
		$this->assertSame( '4%', $state['fill-subtle'] );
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
}
