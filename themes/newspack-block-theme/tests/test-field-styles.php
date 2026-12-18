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
	 * The default theme.json values keep their references, so Site Editor previews of other palettes reach them.
	 */
	public function test_default_values_keep_references() {
		$properties = Field_Styles::get_properties();

		$expected = [
			'field-border-width'         => '1px',
			'field-border-style'         => 'solid',
			'field-border-color'         => 'var(--wp--preset--color--base-5)',
			'field-radius'               => 'var(--wp--custom--border--radius-large)',
			'field-background'           => 'var(--wp--preset--color--base)',
			'field-color'                => 'var(--wp--preset--color--contrast)',
			'field-min-height'           => 'var(--wp--custom--spacing--75)',
			'field-font-family'          => 'var(--wp--preset--font-family--inter)',
			'field-font-size'            => 'var(--wp--preset--font-size--small)',
			'field-line-height'          => 'var(--wp--custom--line-height--small)',
			'field-focus-border-color'   => 'var(--wp--preset--color--contrast)',
			'field-placeholder-color'    => 'var(--wp--preset--color--contrast-3)',
			'field-padding-top'          => 'calc(var(--wp--custom--spacing--25) - 1px)',
			'field-padding-left'         => 'calc(var(--wp--custom--spacing--25) + 1px)',
			'field-invalid-border-color' => 'var(--wp--custom--color--error)',
			'label-color'                => 'var(--wp--preset--color--contrast)',
			'label-font-family'          => 'var(--wp--preset--font-family--inter)',
			'label-font-size'            => 'var(--wp--preset--font-size--small)',
			'label-font-weight'          => '500',
			'label-line-height'          => 'var(--wp--custom--line-height--small)',
		];
		foreach ( $expected as $name => $value ) {
			$this->assertSame( $value, $properties[ $name ] ?? null, $name );
		}

		$this->assertSame( [], preg_grep( '/^select-/', array_keys( $properties ) ), 'Selects fall back to the text input properties.' );

		$css = Field_Styles::get_css();
		$this->assertStringStartsWith( ':root {', $css );
		$this->assertStringContainsString( '--newspack-block-theme-field-border-color: var(--wp--preset--color--base-5);', $css );
		$this->assertStringContainsString( '--newspack-block-theme-label-font-weight: 500;', $css );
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

		$this->assertSame( 'var(--wp--preset--color--accent)', $properties['field-border-color'] );
		$this->assertSame( '0px', $properties['field-radius'] );
		$this->assertSame( '#fafafa', $properties['field-background'] );
		$this->assertSame( '#003da5', $properties['field-focus-border-color'] );
		$this->assertSame( 'var(--wp--preset--color--contrast-2)', $properties['field-placeholder-color'] );
		$this->assertSame( '#5d5d5d', $properties['label-color'] );
	}

	/**
	 * The invalid state colour follows a user edit of the text input's :user-invalid border.
	 */
	public function test_user_invalid_border_flows_through() {
		$properties = $this->get_properties_with_user_styles(
			[
				'textInput' => [ ':user-invalid' => [ 'border' => [ 'color' => 'var:preset|color|accent' ] ] ],
			]
		);

		$this->assertSame( 'var(--wp--preset--color--accent)', $properties['field-invalid-border-color'] );
	}

	/**
	 * Literal font sizes become fluid as core's element output does; references stay as they are.
	 */
	public function test_literal_font_sizes_are_fluid() {
		$properties = $this->get_properties_with_user_styles(
			[
				'textInput' => [ 'typography' => [ 'fontSize' => '20px' ] ],
				'label'     => [ 'typography' => [ 'fontSize' => '1.5rem' ] ],
			]
		);

		$this->assertStringStartsWith( 'clamp(', $properties['field-font-size'] );
		$this->assertSame( wp_get_typography_font_size_value( [ 'size' => '20px' ] ), $properties['field-font-size'] );
		$this->assertStringStartsWith( 'clamp(', $properties['label-font-size'] );
		$this->assertSame( wp_get_typography_font_size_value( [ 'size' => '1.5rem' ] ), $properties['label-font-size'] );

		$properties = $this->get_properties_with_user_styles(
			[
				'label' => [ 'typography' => [ 'fontSize' => 'var:preset|font-size|large' ] ],
			]
		);
		$this->assertSame( 'var(--wp--preset--font-size--large)', $properties['label-font-size'] );
		$this->assertSame( 'var(--wp--preset--font-size--small)', $properties['field-font-size'] );
	}

	/**
	 * Four identical sides or corners count as one value.
	 */
	public function test_identical_sides_and_corners_count_as_one() {
		$side       = [
			'color' => 'var:preset|color|accent',
			'width' => '2px',
			'style' => 'dashed',
		];
		$properties = $this->get_properties_with_user_styles(
			[
				'textInput' => [
					'border'         => [
						'top'    => $side,
						'right'  => $side,
						'bottom' => $side,
						'left'   => $side,
						'radius' => [
							'topLeft'     => '4px',
							'topRight'    => '4px',
							'bottomRight' => '4px',
							'bottomLeft'  => '4px',
						],
					],
					':focus-visible' => [
						'border' => [
							'top'    => [ 'color' => '#003da5' ],
							'right'  => [ 'color' => '#003da5' ],
							'bottom' => [ 'color' => '#003da5' ],
							'left'   => [ 'color' => '#003da5' ],
						],
					],
				],
			]
		);

		$this->assertSame( 'var(--wp--preset--color--accent)', $properties['field-border-color'] );
		$this->assertSame( '2px', $properties['field-border-width'] );
		$this->assertSame( 'dashed', $properties['field-border-style'] );
		$this->assertSame( '4px', $properties['field-radius'] );
		$this->assertSame( '#003da5', $properties['field-focus-border-color'] );
	}

	/**
	 * Differing sides or corners give no value, so the stylesheet fallbacks apply.
	 */
	public function test_differing_sides_and_corners_are_omitted() {
		$properties = $this->get_properties_with_user_styles(
			[
				'textInput' => [
					'border' => [
						'top'    => [ 'color' => '#111111' ],
						'right'  => [ 'color' => '#111111' ],
						'bottom' => [ 'color' => '#222222' ],
						'left'   => [ 'color' => '#111111' ],
						'radius' => [
							'topLeft'     => '4px',
							'topRight'    => '0px',
							'bottomRight' => '4px',
							'bottomLeft'  => '4px',
						],
					],
				],
			]
		);

		$this->assertArrayNotHasKey( 'field-border-color', $properties );
		$this->assertArrayNotHasKey( 'field-radius', $properties );
		$this->assertSame( '1px', $properties['field-border-width'] );
	}

	/**
	 * Select styles feed their own properties and leave the text input ones alone.
	 */
	public function test_select_styles_are_read_separately() {
		$properties = $this->get_properties_with_user_styles(
			[
				'select' => [
					'border'         => [
						'color'  => '#aa0000',
						'radius' => '0px',
						'width'  => '2px',
						'style'  => 'dotted',
					],
					'color'          => [
						'background' => '#fafafa',
						'text'       => 'var:preset|color|accent',
					],
					':focus-visible' => [ 'border' => [ 'color' => '#003da5' ] ],
					'dimensions'     => [ 'minHeight' => '40px' ],
					'spacing'        => [
						'padding' => [
							'top'    => '6px',
							'right'  => '10px',
							'bottom' => '6px',
							'left'   => 'var:preset|spacing|20',
						],
					],
					'typography'     => [
						'fontFamily' => 'var:preset|font-family|inter',
						'fontSize'   => '20px',
						'lineHeight' => '1.2',
					],
				],
			]
		);

		$this->assertSame( '40px', $properties['select-min-height'] );
		$this->assertSame( '6px', $properties['select-padding-top'] );
		$this->assertSame( '10px', $properties['select-padding-right'] );
		$this->assertSame( 'var(--wp--preset--spacing--20)', $properties['select-padding-left'] );
		$this->assertSame( 'var(--wp--preset--font-family--inter)', $properties['select-font-family'] );
		$this->assertSame( wp_get_typography_font_size_value( [ 'size' => '20px' ] ), $properties['select-font-size'] );
		$this->assertSame( '1.2', $properties['select-line-height'] );
		$this->assertSame( 'calc(var(--wp--custom--spacing--25) + 1px)', $properties['field-padding-right'] );
		$this->assertSame( 'var(--wp--preset--font-size--small)', $properties['field-font-size'] );
		$this->assertSame( '#aa0000', $properties['select-border-color'] );
		$this->assertSame( '0px', $properties['select-radius'] );
		$this->assertSame( '2px', $properties['select-border-width'] );
		$this->assertSame( 'dotted', $properties['select-border-style'] );
		$this->assertSame( '#fafafa', $properties['select-background'] );
		$this->assertSame( 'var(--wp--preset--color--accent)', $properties['select-color'] );
		$this->assertSame( '#003da5', $properties['select-focus-border-color'] );
		$this->assertSame( 'var(--wp--preset--color--base-5)', $properties['field-border-color'] );
		$this->assertSame( 'var(--wp--preset--color--contrast)', $properties['field-focus-border-color'] );
	}

	/**
	 * Label typography reaches the properties the Jetpack form labels read.
	 */
	public function test_label_typography_flows_through() {
		$properties = $this->get_properties_with_user_styles(
			[
				'label' => [
					'typography' => [
						'fontFamily' => '"Georgia", serif',
						'fontWeight' => 700,
						'lineHeight' => '1.2',
					],
				],
			]
		);

		$this->assertSame( '"Georgia", serif', $properties['label-font-family'] );
		$this->assertSame( '700', $properties['label-font-weight'] );
		$this->assertSame( '1.2', $properties['label-line-height'] );
	}

	/**
	 * Saving global styles, switching theme and switching site drop the memoized properties.
	 *
	 * @dataProvider data_reset_hooks
	 *
	 * @param string $hook The action.
	 */
	public function test_reset_hooks( $hook ) {
		$this->assertSame( 10, has_action( $hook, [ Field_Styles::class, 'reset' ] ) );
	}

	/**
	 * A Global Styles save reaches the properties within the same request.
	 */
	public function test_global_styles_save_refreshes_properties() {
		$this->assertSame( 'var(--wp--preset--color--contrast)', Field_Styles::get_properties()['label-color'] );

		$this->user_styles = [ 'label' => [ 'color' => [ 'text' => '#5d5d5d' ] ] ];
		add_filter( 'wp_theme_json_data_user', [ $this, 'set_user_styles' ] );
		wp_clean_theme_json_cache();
		$this->assertSame( 'var(--wp--preset--color--contrast)', Field_Styles::get_properties()['label-color'] );

		do_action( 'save_post_wp_global_styles' );

		$this->assertSame( '#5d5d5d', Field_Styles::get_properties()['label-color'] );
	}

	/**
	 * The actions that drop the memoized properties.
	 *
	 * @return array[]
	 */
	public function data_reset_hooks() {
		return [
			'theme switched' => [ 'switch_theme' ],
			'site switched'  => [ 'switch_blog' ],
		];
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
			'image-set'            => [ 'image-set("x.png" 1x)', null ],
			'uppercase image-set'  => [ 'IMAGE-SET("x.png" 1x)', null ],
			'cross-fade'           => [ 'cross-fade(red, blue 50%)', null ],
			'src'                  => [ 'src("x.png")', null ],
			'important'            => [ 'red !important', null ],
			'unbalanced paren'     => [ 'calc(1px', null ],
			'stray close paren'    => [ '1px)', null ],
			'unbalanced quote'     => [ '"Inter, sans-serif', null ],
			'newline'              => [ "red\ncolor", null ],
			'bad preset reference' => [ 'var:preset|color|a b', null ],
			'long font stack'      => [ str_repeat( 'a', 400 ), str_repeat( 'a', 400 ) ],
			'too long'             => [ str_repeat( 'a', 401 ), null ],
			'balanced brackets'    => [ 'repeat(2, [col] 1fr)', 'repeat(2, [col] 1fr)' ],
			'unbalanced bracket'   => [ 'a [b', null ],
			'stray close bracket'  => [ 'a]', null ],
			'crossed brackets'     => [ '([)]', null ],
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
	 * A theme stylesheet that is registered but not enqueued gets nothing.
	 */
	public function test_front_end_skips_unenqueued_stylesheet() {
		wp_register_style( Field_Styles::STYLESHEET_HANDLE, false, [], '1' );
		Field_Styles::enqueue_front_end();

		$this->assertFalse( wp_styles()->get_data( Field_Styles::STYLESHEET_HANDLE, 'after' ) );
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
		// A canvas that is not an iframe gets its dark palette on the wrapper, so the properties resolve there too.
		$this->assertStringStartsWith( ':root, :root .editor-styles-wrapper {', implode( '', $css ) );
	}
}
