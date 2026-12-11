<?php
/**
 * Field style custom property tests.
 *
 * @package Newspack_Block_Theme
 */

use Newspack_Block_Theme\Field_Styles;

/**
 * Tests the custom properties that carry the text input and label global
 * styles to the controls theme.json has no element for.
 */
class Test_Field_Styles extends WP_UnitTestCase {
	/**
	 * The user origin styles set by the current test.
	 *
	 * @var array
	 */
	private $user_styles = [];

	/**
	 * Element keys removed from the theme origin by the current test.
	 *
	 * @var array
	 */
	private $removed = [];

	/**
	 * The styles queue before the test ran.
	 *
	 * @var WP_Styles|null
	 */
	private $original_styles;

	/**
	 * Reset the styles queue and the memoized properties.
	 */
	public function set_up() {
		parent::set_up();
		$this->original_styles = $GLOBALS['wp_styles'] ?? null;
		$GLOBALS['wp_styles']  = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		Field_Styles::reset();
	}

	/**
	 * Drop the overrides and restore the styles queue.
	 */
	public function tear_down() {
		remove_filter( 'wp_theme_json_data_user', [ $this, 'set_user_styles' ] );
		remove_filter( 'wp_theme_json_data_theme', [ $this, 'remove_theme_styles' ] );
		wp_clean_theme_json_cache();
		Field_Styles::reset();
		set_current_screen( 'front' );
		$GLOBALS['wp_styles'] = $this->original_styles; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		parent::tear_down();
	}

	/**
	 * Add element styles to the user origin, as a Global Styles edit does.
	 *
	 * @param WP_Theme_JSON_Data $theme_json The user theme.json data.
	 * @return WP_Theme_JSON_Data
	 */
	public function set_user_styles( $theme_json ) {
		return $theme_json->update_with(
			[
				'version' => 3,
				'styles'  => [ 'elements' => $this->user_styles ],
			]
		);
	}

	/**
	 * Remove style paths from the theme origin.
	 *
	 * @param WP_Theme_JSON_Data $theme_json The theme theme.json data.
	 * @return WP_Theme_JSON_Data
	 */
	public function remove_theme_styles( $theme_json ) {
		$data = $theme_json->get_data();
		foreach ( $this->removed as $path ) {
			$parent = &$data['styles']['elements'];
			$last   = array_pop( $path );
			foreach ( $path as $key ) {
				$parent = &$parent[ $key ];
			}
			unset( $parent[ $last ] );
			unset( $parent );
		}

		return new WP_Theme_JSON_Data( $data, 'theme' );
	}

	/**
	 * Apply user styles and return the properties.
	 *
	 * @param array $styles Element styles keyed by element.
	 * @return array
	 */
	private function get_properties_with_user_styles( $styles ) {
		$this->user_styles = $styles;
		add_filter( 'wp_theme_json_data_user', [ $this, 'set_user_styles' ] );
		wp_clean_theme_json_cache();
		Field_Styles::reset();

		return Field_Styles::get_properties();
	}

	/**
	 * The default theme.json values resolve to the palette and custom values.
	 */
	public function test_default_values_are_printed() {
		$properties = Field_Styles::get_properties();

		$this->assertSame( '1px', $properties['field-border-width'] );
		$this->assertSame( 'solid', $properties['field-border-style'] );
		$this->assertSame( '#949494', strtolower( $properties['field-border-color'] ) );
		$this->assertSame( '#ffffff', strtolower( $properties['field-background'] ) );
		$this->assertSame( '#1e1e1e', strtolower( $properties['field-color'] ) );
		$this->assertSame( '#1e1e1e', strtolower( $properties['field-focus-border-color'] ) );
		$this->assertSame( '#6c6c6c', strtolower( $properties['field-placeholder-color'] ) );
		$this->assertSame( '#1e1e1e', strtolower( $properties['label-color'] ) );
		foreach ( [ 'field-radius', 'field-min-height', 'field-font-family', 'field-font-size', 'field-line-height', 'field-padding-top', 'field-padding-right', 'field-padding-bottom', 'field-padding-left' ] as $name ) {
			$this->assertArrayHasKey( $name, $properties );
			$this->assertStringNotContainsString( 'var(', $properties[ $name ], $name );
		}
		$this->assertStringStartsWith( 'calc(', $properties['field-padding-top'] );
		$this->assertStringEndsWith( '- 1px)', $properties['field-padding-top'] );
		$this->assertStringEndsWith( '+ 1px)', $properties['field-padding-left'] );

		$css = Field_Styles::get_css();
		$this->assertStringStartsWith( ':root {', $css );
		$this->assertStringContainsString( '--newspack-block-theme-field-border-color: #949494;', strtolower( $css ) );
		$this->assertStringContainsString( '--newspack-block-theme-label-color: ', $css );
	}

	/**
	 * Values the global styles do not set are left out.
	 */
	public function test_unset_values_are_omitted() {
		$this->removed = [
			[ 'textInput', '::placeholder' ],
			[ 'textInput', 'spacing' ],
			[ 'textInput', 'border', 'style' ],
			[ 'label' ],
		];
		add_filter( 'wp_theme_json_data_theme', [ $this, 'remove_theme_styles' ] );
		wp_clean_theme_json_cache();
		Field_Styles::reset();

		$properties = Field_Styles::get_properties();
		$css        = Field_Styles::get_css();

		foreach ( [ 'field-placeholder-color', 'field-border-style', 'label-color', 'field-padding-top', 'field-padding-left' ] as $name ) {
			$this->assertArrayNotHasKey( $name, $properties );
			$this->assertStringNotContainsString( '--newspack-block-theme-' . $name . ':', $css );
		}
		$this->assertArrayHasKey( 'field-border-color', $properties );
	}

	/**
	 * A user Global Styles edit reaches the properties, preset references included.
	 */
	public function test_user_edit_flows_through() {
		$properties = $this->get_properties_with_user_styles(
			[
				'textInput' => [
					'border'         => [
						'color'  => 'var:preset|color|accent',
						'radius' => '0px',
					],
					'color'          => [ 'background' => '#fafafa' ],
					':focus-visible' => [ 'border' => [ 'color' => '#003da5' ] ],
					'::placeholder'  => [ 'color' => [ 'text' => 'var(--wp--preset--color--contrast-2)' ] ],
				],
				'label'     => [ 'color' => [ 'text' => '#5d5d5d' ] ],
			]
		);

		$accent = wp_list_pluck( wp_get_global_settings( [ 'color', 'palette', 'theme' ] ), 'color', 'slug' )['accent'];
		$this->assertSame( strtolower( $accent ), strtolower( $properties['field-border-color'] ) );
		$this->assertSame( '0px', $properties['field-radius'] );
		$this->assertSame( '#fafafa', $properties['field-background'] );
		$this->assertSame( '#003da5', $properties['field-focus-border-color'] );
		$this->assertSame( '#5d5d5d', strtolower( $properties['field-placeholder-color'] ) );
		$this->assertSame( '#5d5d5d', $properties['label-color'] );
	}

	/**
	 * Unsafe values in the global styles never reach the stylesheet.
	 */
	public function test_unsafe_user_values_are_rejected() {
		$properties = $this->get_properties_with_user_styles(
			[
				'textInput' => [
					'border' => [ 'color' => 'red; } body { display: none' ],
					'color'  => [ 'background' => 'url(https://example.test/x.png)' ],
				],
				'label'     => [ 'color' => [ 'text' => '</style><script>alert(1)</script>' ] ],
			]
		);

		$this->assertArrayNotHasKey( 'field-border-color', $properties );
		$this->assertArrayNotHasKey( 'field-background', $properties );
		$this->assertArrayNotHasKey( 'label-color', $properties );

		$css = Field_Styles::get_css();
		$this->assertStringNotContainsString( 'display: none', $css );
		$this->assertStringNotContainsString( '<', $css );
		$this->assertStringNotContainsString( 'url(', $css );
	}

	/**
	 * Values the sanitizer accepts or rejects.
	 *
	 * @return array[]
	 */
	public function data_values() {
		return [
			'hex'                  => [ '#1e1e1e', '#1e1e1e' ],
			'calc'                 => [ 'calc(0.5rem - 1px)', 'calc(0.5rem - 1px)' ],
			'color-mix'            => [ 'color-mix( in oklab, #000 50%, #fff )', 'color-mix( in oklab, #000 50%, #fff )' ],
			'font stack'           => [ '"Inter", sans-serif', '"Inter", sans-serif' ],
			'preset reference'     => [ 'var:preset|color|base-5', 'var(--wp--preset--color--base-5)' ],
			'number'               => [ 2, '2' ],
			'padded'               => [ '  1px ', '1px' ],
			'empty'                => [ '', null ],
			'array'                => [ [ 'top' => '1px' ], null ],
			'null'                 => [ null, null ],
			'semicolon'            => [ 'red;color:blue', null ],
			'brace'                => [ 'red}body{color:blue', null ],
			'angle bracket'        => [ '</style>', null ],
			'backslash'            => [ '\\7d', null ],
			'comment'              => [ 'red/**/', null ],
			'url'                  => [ 'url(x.png)', null ],
			'important'            => [ 'red !important', null ],
			'unbalanced paren'     => [ 'calc(1px', null ],
			'stray close paren'    => [ '1px)', null ],
			'unbalanced quote'     => [ '"Inter, sans-serif', null ],
			'newline'              => [ "red\ncolor", null ],
			'bad preset reference' => [ 'var:preset|color|a b', null ],
			'too long'             => [ str_repeat( 'a', 201 ), null ],
		];
	}

	/**
	 * Sanitize a single value.
	 *
	 * @dataProvider data_values
	 *
	 * @param mixed       $value    The raw value.
	 * @param string|null $expected The sanitized value, or null when rejected.
	 */
	public function test_sanitize_value( $value, $expected ) {
		$this->assertSame( $expected, Field_Styles::sanitize_value( $value ) );
	}

	/**
	 * The front end gets the properties on the theme stylesheet.
	 */
	public function test_front_end_attaches_to_theme_stylesheet() {
		\Newspack_Block_Theme\Core::theme_styles();
		Field_Styles::enqueue_front_end();

		$css = wp_styles()->get_data( Field_Styles::STYLESHEET_HANDLE, 'after' );
		$this->assertIsArray( $css );
		$this->assertStringContainsString( '--newspack-block-theme-field-border-color:', implode( '', $css ) );
	}

	/**
	 * The editor gets the properties on its own handle, and only in the admin.
	 */
	public function test_editor_prints_properties_in_admin_only() {
		Field_Styles::enqueue_editor();
		$this->assertFalse( wp_style_is( Field_Styles::EDITOR_HANDLE, 'enqueued' ) );

		set_current_screen( 'edit' );
		Field_Styles::enqueue_editor();

		$this->assertTrue( wp_style_is( Field_Styles::EDITOR_HANDLE, 'enqueued' ) );
		$css = wp_styles()->get_data( Field_Styles::EDITOR_HANDLE, 'after' );
		$this->assertStringContainsString( '--newspack-block-theme-label-color:', implode( '', $css ) );
	}
}
