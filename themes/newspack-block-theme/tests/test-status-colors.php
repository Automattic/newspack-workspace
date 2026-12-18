<?php
/**
 * Status color tests.
 *
 * @package Newspack_Block_Theme
 */

use Newspack_Block_Theme\Contrast;
use Newspack_Block_Theme\Field_Styles;
use Newspack_Block_Theme\Status_Colors;

/**
 * Tests the error, success and warning colors derived from the base.
 */
class Test_Status_Colors extends WP_UnitTestCase {
	/**
	 * The palette colors set by the current test.
	 *
	 * @var string[]
	 */
	private $colors = [];

	/**
	 * The user element styles set by the current test.
	 *
	 * @var array
	 */
	private $elements = [];

	/**
	 * The styles queue before the test ran.
	 *
	 * @var WP_Styles|null
	 */
	private $original_styles;

	/**
	 * Reset the styles queue.
	 */
	public function set_up() {
		parent::set_up();
		$this->original_styles = $GLOBALS['wp_styles'] ?? null;
		$GLOBALS['wp_styles']  = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * Drop the palette override and restore the styles queue.
	 */
	public function tear_down() {
		remove_filter( 'wp_theme_json_data_user', [ $this, 'set_palette' ] );
		wp_clean_theme_json_cache();
		Contrast::reset_button_styles();
		Field_Styles::reset();
		$GLOBALS['wp_styles'] = $this->original_styles; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		parent::tear_down();
	}

	/**
	 * Override palette colors in the user origin.
	 *
	 * @param WP_Theme_JSON_Data $theme_json The user theme.json data.
	 * @return WP_Theme_JSON_Data
	 */
	public function set_palette( $theme_json ) {
		$palette = [];
		foreach ( $this->colors as $slug => $color ) {
			$palette[] = [
				'slug'  => $slug,
				'color' => $color,
				'name'  => $slug,
			];
		}

		return $theme_json->update_with(
			[
				'version'  => 3,
				'settings' => [ 'color' => [ 'palette' => $palette ] ],
				'styles'   => [ 'elements' => $this->elements ],
			]
		);
	}

	/**
	 * Enqueue the status styles for a palette and return the inline CSS.
	 *
	 * @param string[] $colors Palette colors keyed by slug.
	 * @return string
	 */
	private function get_css( $colors ) {
		$GLOBALS['wp_styles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->colors         = $colors;
		add_filter( 'wp_theme_json_data_user', [ $this, 'set_palette' ] );
		wp_clean_theme_json_cache();
		Contrast::reset_button_styles();
		Field_Styles::reset();

		Status_Colors::enqueue_block_assets();

		$css = wp_styles()->get_data( 'newspack-block-theme-status-colors', 'after' );
		return is_array( $css ) ? implode( '', $css ) : '';
	}

	/**
	 * Absolute APCA Lc of text on a background.
	 *
	 * @param string $text       The text color.
	 * @param string $background The background color.
	 * @return float
	 */
	private function lc( $text, $background ) {
		return abs( Contrast::get_apca_contrast( Contrast::get_apca_luminance( $background ), Contrast::get_apca_luminance( $text ) ) );
	}

	/**
	 * The color of a custom property in inline CSS.
	 *
	 * @param string $css  The CSS.
	 * @param string $name The property name without the prefix.
	 * @return string|null
	 */
	private function get_property( $css, $name ) {
		return preg_match( '/--wp--custom--color--' . preg_quote( $name, '/' ) . ': (#[0-9a-f]{6});/', $css, $matches ) ? $matches[1] : null;
	}

	/**
	 * A dark base gives native controls the dark color scheme at runtime, over the theme's static light token.
	 */
	public function test_dark_base_prints_the_dark_color_scheme() {
		$this->assertStringContainsString( '--wp--custom--color-scheme: dark;', $this->get_css( [ 'base' => '#1e1e1e' ] ) );
		$this->assertStringNotContainsString( '--wp--custom--color-scheme', $this->get_css( [ 'base' => '#f2f0ea' ] ) );
	}

	/**
	 * A dark field background on a light base gives native controls the dark color scheme, and a light one on a dark base the light scheme.
	 */
	public function test_field_background_sets_the_color_scheme() {
		$this->elements = [
			'textInput' => [
				'color' => [
					'background' => '#2b2b2b',
					'text'       => '#ffffff',
				],
			],
		];
		$this->assertStringContainsString( '--wp--custom--color-scheme: dark;', $this->get_css( [ 'base' => '#ffffff' ] ) );

		$this->elements = [
			'textInput' => [
				'color' => [
					'background' => '#ffffff',
					'text'       => '#1e1e1e',
				],
			],
		];
		$this->assertStringNotContainsString( '--wp--custom--color-scheme', $this->get_css( [ 'base' => '#1e1e1e' ] ) );
		$this->assertSame( 'light', Status_Colors::color_scheme( '#1e1e1e' ) );
	}

	/**
	 * The dark palette's declarations carry the color schemes, so native controls turn dark with dark mode
	 * and back to light in a block that stays light. A field background typed in outside the palette keeps its scheme.
	 */
	public function test_palette_declarations_carry_the_color_scheme() {
		$this->get_css( [ 'base' => '#ffffff' ] );
		$dark = Status_Colors::get_declarations(
			[
				'base'     => '#1e1e1e',
				'contrast' => '#ffffff',
			]
		);
		$this->assertStringContainsString( '--wp--custom--color-scheme: dark;', $dark );
		$this->assertStringContainsString( '--wp--custom--surface-color-scheme: dark;', $dark );

		$light = Status_Colors::get_declarations(
			[
				'base'     => '#ffffff',
				'contrast' => '#1e1e1e',
			]
		);
		$this->assertStringContainsString( '--wp--custom--color-scheme: light;', $light );
		$this->assertStringContainsString( '--wp--custom--surface-color-scheme: light;', $light );

		$this->elements = [
			'textInput' => [
				'color' => [
					'background' => '#ffffff',
					'text'       => '#1e1e1e',
				],
			],
		];
		$this->get_css( [ 'base' => '#ffffff' ] );
		$kept = Status_Colors::get_declarations(
			[
				'base'     => '#1e1e1e',
				'contrast' => '#ffffff',
			]
		);
		$this->assertStringContainsString( '--wp--custom--color-scheme: light;', $kept );
		$this->assertStringContainsString( '--wp--custom--surface-color-scheme: dark;', $kept );
	}

	/**
	 * The range slider sits on the page, not in a field box, so it takes the base's color scheme and the contrast color even when the fields are dark on a light base.
	 */
	public function test_range_slider_follows_the_base() {
		$this->elements = [
			'textInput' => [
				'color' => [
					'background' => '#2b2b2b',
					'text'       => '#ffffff',
				],
			],
		];
		$colors         = [
			'base'     => '#ffffff',
			'contrast' => '#1e1e1e',
		];
		$css            = $this->get_css( $colors );
		$this->assertStringContainsString( '--wp--custom--color-scheme: dark;', $css );
		$this->assertSame( 'light', $this->resolve_range( 'color-scheme', $css, $colors ) );
		$this->assertSame( '#1e1e1e', $this->resolve_range( 'accent-color', $css, $colors ) );

		$this->elements = [];
		$colors         = [
			'base'     => '#1e1e1e',
			'contrast' => '#ffffff',
		];
		$css            = $this->get_css( $colors );
		$this->assertStringNotContainsString( '--wp--custom--surface-color-scheme', $css );
		$this->assertSame( 'dark', $this->resolve_range( 'color-scheme', $css, $colors ) );
		$this->assertSame( '#ffffff', $this->resolve_range( 'accent-color', $css, $colors ) );
	}

	/**
	 * Resolve a declaration of the theme's range slider rule against the custom properties printed at runtime.
	 *
	 * @param string   $property The CSS property.
	 * @param string   $css      The inline status CSS.
	 * @param string[] $colors   Palette colors keyed by slug.
	 * @return string
	 */
	private function resolve_range( $property, $css, $colors ) {
		$scss = dirname( __DIR__ ) . '/src/scss/';
		preg_match( '/^input\[type="range"\]:where\(:not\(\.newspack-ui \*\)\) \{\n(.*?)\n\}/ms', file_get_contents( $scss . '_forms.scss' ), $rule ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
		preg_match( '/^\t' . preg_quote( $property, '/' ) . ': (.+);$/m', $rule[1], $declaration );
		preg_match_all( '/^\$([\w-]+): (.+);$/m', file_get_contents( $scss . '_mixins.scss' ), $variables, PREG_SET_ORDER ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
		$sass = array_column( $variables, 2, 1 );

		$runtime = [ '--wp--custom--color-scheme' => (string) wp_get_global_settings( [ 'custom', 'color-scheme' ] ) ];
		foreach ( $colors as $slug => $color ) {
			$runtime[ '--wp--preset--color--' . $slug ] = $color;
		}
		preg_match_all( '/(--[\w-]+): ([^;]+);/', $css . Field_Styles::get_css(), $printed, PREG_SET_ORDER );
		$runtime = array_merge( $runtime, array_column( $printed, 2, 1 ) );

		$value = $declaration[1];
		do {
			$before = $value;
			$value  = preg_replace_callback( '/(?:mixins\.|#\{)?\$([\w-]+)\}?/', fn( $matches ) => $sass[ $matches[1] ], $value );
			$value  = preg_replace_callback( '/var\((--[\w-]+)(?:, ([^()]*))?\)/', fn( $matches ) => $runtime[ $matches[1] ] ?? $matches[2] ?? $matches[0], $value );
		} while ( $before !== $value );

		return $value;
	}

	/**
	 * Light bases and the brand the vectors use.
	 *
	 * @return array[]
	 */
	public function data_light_bases() {
		return [
			'neutral'    => [ '#ffffff', '#003da5' ],
			'cream'      => [ '#f7f3ea', '#003da5' ],
			'acid'       => [ '#ececec', '#003da5' ],
			'tabloid'    => [ '#ffffff', '#e10600' ],
			'gazette'    => [ '#f7f3ea', '#7a1f1f' ],
			'ledger'     => [ '#f2f0ea', '#003da5' ],
			'near white' => [ '#fdfdfd', '#003da5' ],
		];
	}

	/**
	 * Every base the vectors use.
	 *
	 * @return array[]
	 */
	public function data_bases() {
		return $this->data_light_bases() + [
			'nocturne'   => [ '#1e1e1e', '#003da5' ],
			'night red'  => [ '#1e1e1e', '#e10600' ],
			'charcoal'   => [ '#303030', '#003da5' ],
			'charcoal 2' => [ '#2b2b2b', '#003da5' ],
		];
	}

	/**
	 * Text steps reach Lc 60 on every base.
	 *
	 * @dataProvider data_bases
	 *
	 * @param string $base  The base.
	 * @param string $brand The brand.
	 */
	public function test_text_steps_meet_lc_60_on_base( $base, $brand ) {
		$steps = Status_Colors::steps( $base, $brand );

		foreach ( [ 'error', 'success', 'warning' ] as $role ) {
			$this->assertGreaterThanOrEqual( 60, $this->lc( $steps[ $role ]['text'], $base ), "$role text on $base" );
		}
	}

	/**
	 * A bright red brand pushes error darker on a light base.
	 */
	public function test_bright_red_brand_pushes_error_darker() {
		$steps = Status_Colors::steps( '#ffffff', '#e10600' );

		$this->assertGreaterThan( 0, array_search( $steps['error']['text'], Status_Colors::ERROR_TEXT_STEPS, true ) );
		$this->assertSame( $steps['error']['edge'], Status_Colors::ERROR_EDGE_STEPS[ array_search( $steps['error']['text'], Status_Colors::ERROR_TEXT_STEPS, true ) ] );
	}

	/**
	 * On a dark base a red brand moves error lighter and away from its lightness.
	 */
	public function test_dark_base_red_brand_moves_error_lighter() {
		$red  = Status_Colors::steps( '#1e1e1e', '#e10600' );
		$blue = Status_Colors::steps( '#1e1e1e', '#003da5' );

		$this->assertGreaterThan( Status_Colors::oklab_lightness( $blue['error']['text'] ), Status_Colors::oklab_lightness( $red['error']['text'] ) );
		$this->assertGreaterThanOrEqual( 0.08, abs( Status_Colors::oklab_lightness( $red['error']['text'] ) - Status_Colors::oklab_lightness( '#e10600' ) ) );
		$this->assertGreaterThanOrEqual( 60, $this->lc( $red['error']['text'], '#1e1e1e' ) );
	}

	/**
	 * A green brand pushes success darker on a light base and leaves error alone.
	 */
	public function test_green_brand_pushes_success_darker() {
		$steps = Status_Colors::steps( '#ffffff', '#00a32a' );
		$index = array_search( $steps['success']['text'], Status_Colors::SUCCESS_TEXT_STEPS, true );

		$this->assertGreaterThan( 0, $index );
		$this->assertSame( $steps['success']['mark'], Status_Colors::SUCCESS_MARK_STEPS[ $index ] );
		$this->assertGreaterThanOrEqual( 0.08, abs( Status_Colors::oklab_lightness( $steps['success']['text'] ) - Status_Colors::oklab_lightness( '#00a32a' ) ) );
		$this->assertSame( '#b32d2e', $steps['error']['text'] );
	}

	/**
	 * A green brand already darker than the success step leaves success alone.
	 */
	public function test_dark_green_brand_leaves_success() {
		$this->assertSame( '#007017', Status_Colors::steps( '#ffffff', '#004d1a' )['success']['text'] );
	}

	/**
	 * On a dark base a green brand moves success lighter.
	 */
	public function test_dark_base_green_brand_moves_success_lighter() {
		$green = Status_Colors::steps( '#1e1e1e', '#00a32a' );
		$blue  = Status_Colors::steps( '#1e1e1e', '#003da5' );

		$this->assertGreaterThan( Status_Colors::oklab_lightness( $blue['success']['text'] ), Status_Colors::oklab_lightness( $green['success']['text'] ) );
		$this->assertGreaterThanOrEqual( 60, $this->lc( $green['success']['text'], '#1e1e1e' ) );
	}

	/**
	 * Light bases with a tint, where Neutral's success text falls short.
	 *
	 * @return array[]
	 */
	public function data_tinted_bases() {
		return [
			'cream'     => [ '#f5f0e6' ],
			'parchment' => [ '#e6d8bd' ],
			'mid grey'  => [ '#cccccc' ],
		];
	}

	/**
	 * Success text reaches Lc 60 and its mark Lc 25 on a tinted light base.
	 *
	 * @dataProvider data_tinted_bases
	 *
	 * @param string $base The base.
	 */
	public function test_success_meets_lc_60_on_tinted_base( $base ) {
		$steps = Status_Colors::steps( $base, '#003da5' );

		$this->assertGreaterThanOrEqual( 60, $this->lc( $steps['success']['text'], $base ) );
		$this->assertGreaterThanOrEqual( 25, $this->lc( $steps['success']['mark'], $base ) );
	}

	/**
	 * The error edge reaches APCA Lc 25 on every base.
	 *
	 * @dataProvider data_bases
	 *
	 * @param string $base  The base.
	 * @param string $brand The brand.
	 */
	public function test_error_edge_meets_lc_25( $base, $brand ) {
		$steps = Status_Colors::steps( $base, $brand );
		$this->assertGreaterThanOrEqual( 25, $this->lc( $steps['error']['edge'], $base ) );
	}

	/**
	 * A 3-digit hex input is normalized.
	 */
	public function test_short_hex_is_normalized() {
		$this->assertSame( Status_Colors::steps( '#ffffff', '#003da5' ), Status_Colors::steps( '#FFF', '#003DA5' ) );
	}

	/**
	 * A dark base picks light steps.
	 */
	public function test_dark_base_picks_light_steps() {
		$steps = Status_Colors::steps( '#1e1e1e', '#003da5' );

		$this->assertGreaterThanOrEqual( 60, $this->lc( $steps['error']['text'], '#1e1e1e' ) );
		$this->assertGreaterThan( Status_Colors::oklab_lightness( '#b32d2e' ), Status_Colors::oklab_lightness( $steps['error']['text'] ) );
	}

	/**
	 * The shared vectors: the exact values both implementations must give.
	 *
	 * @dataProvider data_vectors
	 *
	 * @param string $base     The base.
	 * @param string $brand    The brand.
	 * @param string $contrast The text color.
	 * @param array  $expected The expected steps.
	 */
	public function test_vectors( $base, $brand, $contrast, $expected ) {
		$this->assertSame( $expected, Status_Colors::steps( $base, $brand, $contrast ) );
	}

	/**
	 * The shared vectors.
	 *
	 * @return array[]
	 */
	public function data_vectors() {
		return [
			'neutral'    => [
				'#ffffff',
				'#003da5',
				'#1e1e1e',
				[
					'error'   => [
						'text' => '#b32d2e',
						'edge' => '#d63638',
						'tint' => '#fcf0f1',
					],
					'success' => [
						'text' => '#007017',
						'mark' => '#008a20',
						'tint' => '#edfaef',
					],
					'warning' => [
						'text' => '#755100',
						'mark' => '#bd8600',
						'tint' => '#fcf9e8',
					],
					'notice'  => [ 'tint' => '#f7f7f7' ],
				],
			],
			'cream'      => [
				'#f7f3ea',
				'#003da5',
				'#1e1e1e',
				[
					'error'   => [
						'text' => '#b32d2e',
						'edge' => '#d63638',
						'tint' => '#f4e5dd',
					],
					'success' => [
						'text' => '#007017',
						'mark' => '#008a20',
						'tint' => '#e6eedb',
					],
					'warning' => [
						'text' => '#755100',
						'mark' => '#bd8600',
						'tint' => '#f4edd5',
					],
					'notice'  => [ 'tint' => '#efebe3' ],
				],
			],
			'nocturne'   => [
				'#1e1e1e',
				'#003da5',
				'#ffffff',
				[
					'error'   => [
						'text' => '#facfd2',
						'edge' => '#d63638',
						'tint' => '#332422',
					],
					'success' => [
						'text' => '#b8e6bf',
						'mark' => '#008a20',
						'tint' => '#212a21',
					],
					'warning' => [
						'text' => '#fcf9e8',
						'mark' => '#dba617',
						'tint' => '#312d23',
					],
					'notice'  => [ 'tint' => '#252525' ],
				],
			],
			'night-red'  => [
				'#1e1e1e',
				'#e10600',
				'#ffffff',
				[
					'error'   => [
						'text' => '#fcf0f1',
						'edge' => '#facfd2',
						'tint' => '#343030',
					],
					'success' => [
						'text' => '#b8e6bf',
						'mark' => '#008a20',
						'tint' => '#212a21',
					],
					'warning' => [
						'text' => '#fcf9e8',
						'mark' => '#dba617',
						'tint' => '#312d23',
					],
					'notice'  => [ 'tint' => '#252525' ],
				],
			],
			'tabloid'    => [
				'#ffffff',
				'#e10600',
				'#1e1e1e',
				[
					'error'   => [
						'text' => '#691c1c',
						'edge' => '#8a2424',
						'tint' => '#fcf0f1',
					],
					'success' => [
						'text' => '#007017',
						'mark' => '#008a20',
						'tint' => '#edfaef',
					],
					'warning' => [
						'text' => '#755100',
						'mark' => '#bd8600',
						'tint' => '#fcf9e8',
					],
					'notice'  => [ 'tint' => '#f7f7f7' ],
				],
			],
			'gazette'    => [
				'#f7f3ea',
				'#7a1f1f',
				'#1e1e1e',
				[
					'error'   => [
						'text' => '#b32d2e',
						'edge' => '#d63638',
						'tint' => '#f4e5dd',
					],
					'success' => [
						'text' => '#007017',
						'mark' => '#008a20',
						'tint' => '#e6eedb',
					],
					'warning' => [
						'text' => '#755100',
						'mark' => '#bd8600',
						'tint' => '#f4edd5',
					],
					'notice'  => [ 'tint' => '#efebe3' ],
				],
			],
			'acid'       => [
				'#ececec',
				'#003da5',
				'#1e1e1e',
				[
					'error'   => [
						'text' => '#b32d2e',
						'edge' => '#d63638',
						'tint' => '#e9dedf',
					],
					'success' => [
						'text' => '#007017',
						'mark' => '#008a20',
						'tint' => '#dbe7dd',
					],
					'warning' => [
						'text' => '#755100',
						'mark' => '#bd8600',
						'tint' => '#e9e6d7',
					],
					'notice'  => [ 'tint' => '#e5e5e5' ],
				],
			],
			'ledger'     => [
				'#f2f0ea',
				'#003da5',
				'#1e1e1e',
				[
					'error'   => [
						'text' => '#b32d2e',
						'edge' => '#d63638',
						'tint' => '#efe2dd',
					],
					'success' => [
						'text' => '#007017',
						'mark' => '#008a20',
						'tint' => '#e1ebdb',
					],
					'warning' => [
						'text' => '#755100',
						'mark' => '#bd8600',
						'tint' => '#efead5',
					],
					'notice'  => [ 'tint' => '#eae8e3' ],
				],
			],
			'near-white' => [
				'#fdfdfd',
				'#003da5',
				'#1e1e1e',
				[
					'error'   => [
						'text' => '#b32d2e',
						'edge' => '#d63638',
						'tint' => '#faeeef',
					],
					'success' => [
						'text' => '#007017',
						'mark' => '#008a20',
						'tint' => '#ebf8ed',
					],
					'warning' => [
						'text' => '#755100',
						'mark' => '#bd8600',
						'tint' => '#faf7e6',
					],
					'notice'  => [ 'tint' => '#f5f5f5' ],
				],
			],
			'charcoal'   => [
				'#303030',
				'#003da5',
				'#ffffff',
				[
					'error'   => [
						'text' => '#facfd2',
						'edge' => '#d63638',
						'tint' => '#443432',
					],
					'success' => [
						'text' => '#b8e6bf',
						'mark' => '#008a20',
						'tint' => '#313a31',
					],
					'warning' => [
						'text' => '#fcf9e8',
						'mark' => '#dba617',
						'tint' => '#423d33',
					],
					'notice'  => [ 'tint' => '#373737' ],
				],
			],
			'charcoal2'  => [
				'#2b2b2b',
				'#003da5',
				'#ffffff',
				[
					'error'   => [
						'text' => '#facfd2',
						'edge' => '#d63638',
						'tint' => '#3f2f2e',
					],
					'success' => [
						'text' => '#b8e6bf',
						'mark' => '#008a20',
						'tint' => '#2d362c',
					],
					'warning' => [
						'text' => '#fcf9e8',
						'mark' => '#dba617',
						'tint' => '#3e392f',
					],
					'notice'  => [ 'tint' => '#323232' ],
				],
			],
			'grass'      => [
				'#ffffff',
				'#00a32a',
				'#1e1e1e',
				[
					'error'   => [
						'text' => '#b32d2e',
						'edge' => '#d63638',
						'tint' => '#fcf0f1',
					],
					'success' => [
						'text' => '#00450c',
						'mark' => '#005c12',
						'tint' => '#edfaef',
					],
					'warning' => [
						'text' => '#755100',
						'mark' => '#bd8600',
						'tint' => '#fcf9e8',
					],
					'notice'  => [ 'tint' => '#f7f7f7' ],
				],
			],
			'grass-dark' => [
				'#1e1e1e',
				'#00a32a',
				'#ffffff',
				[
					'error'   => [
						'text' => '#facfd2',
						'edge' => '#d63638',
						'tint' => '#332422',
					],
					'success' => [
						'text' => '#edfaef',
						'mark' => '#b8e6bf',
						'tint' => '#2e322f',
					],
					'warning' => [
						'text' => '#fcf9e8',
						'mark' => '#dba617',
						'tint' => '#312d23',
					],
					'notice'  => [ 'tint' => '#252525' ],
				],
			],
			'parchment'  => [
				'#e6d8bd',
				'#003da5',
				'#1e1e1e',
				[
					'error'   => [
						'text' => '#8a2424',
						'edge' => '#b32d2e',
						'tint' => '#e3cbb3',
					],
					'success' => [
						'text' => '#005c12',
						'mark' => '#007017',
						'tint' => '#d6d4b1',
					],
					'warning' => [
						'text' => '#755100',
						'mark' => '#bd8600',
						'tint' => '#e3d3ac',
					],
					'notice'  => [ 'tint' => '#dfd1b7' ],
				],
			],
		];
	}

	/**
	 * The default style emits nothing.
	 */
	public function test_default_style_emits_nothing() {
		$css = $this->get_css(
			[
				'base'     => '#ffffff',
				'contrast' => '#1e1e1e',
				'accent'   => '#003da5',
			]
		);

		$this->assertSame( '', $css );
	}

	/**
	 * Nocturne gets light steps and dark tints.
	 */
	public function test_nocturne_emits_light_steps() {
		$css = $this->get_css(
			[
				'base'     => '#1E1E1E',
				'contrast' => '#ffffff',
				'accent'   => '#0099cc',
			]
		);

		$text = $this->get_property( $css, 'error-text' );
		$this->assertNotNull( $text );
		$this->assertGreaterThanOrEqual( 60, $this->lc( $text, '#1E1E1E' ) );
		$tint = $this->get_property( $css, 'error-tint' );
		$this->assertNotNull( $tint );
		$this->assertLessThan( 0.4, Status_Colors::oklab_lightness( $tint ) );
	}

	/**
	 * The declarations outrank core's global styles declared on the root.
	 */
	public function test_selector_outranks_global_styles() {
		$css = $this->get_css(
			[
				'base'     => '#1E1E1E',
				'contrast' => '#ffffff',
				'accent'   => '#0099cc',
			]
		);

		$this->assertStringStartsWith( ':root:root, :root .editor-styles-wrapper {', $css );
	}

	/**
	 * Every emitted value is a plain hex color.
	 */
	public function test_values_are_plain_hex() {
		$css = $this->get_css(
			[
				'base'     => '#f7f3ea',
				'contrast' => '#1e1e1e',
				'accent'   => '#e10600',
			]
		);

		$this->assertNotSame( '', $css );
		preg_match_all( '/--wp--custom--color--[a-z-]+: ([^;]+);/', $css, $matches );
		$this->assertNotEmpty( $matches[1] );
		foreach ( $matches[1] as $value ) {
			$this->assertMatchesRegularExpression( '/^#[0-9a-f]{6}$/', $value );
		}
	}

	/**
	 * A base that is not a plain hex emits nothing.
	 */
	public function test_non_hex_base_emits_nothing() {
		$css = $this->get_css(
			[
				'base'     => 'oklch(0.2 0 0)',
				'contrast' => '#ffffff',
				'accent'   => '#e10600',
			]
		);

		$this->assertSame( '', $css );
	}

	/**
	 * The stylesheets read roles through newspack-ui's tokens, never numbered steps. A field property printed from
	 * theme.json may fall back to the theme role it mirrors, since the theme and newspack-ui solve the role alike.
	 */
	public function test_scss_reads_roles_not_steps() {
		$files    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__ ) . '/src/scss' ) );
		$map      = [ 'notice-tint' => 'surface-subtle' ];
		$checked  = 0;
		$leftover = [];

		foreach ( $files as $file ) {
			if ( 'scss' !== $file->getExtension() ) {
				continue;
			}
			$source = file_get_contents( $file->getPathname() ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
			$source = preg_replace_callback(
				'/var\(--newspack-ui-color-([a-z-]+), var\(--wp--custom--color--([a-z-]+)\)\)/',
				function ( $matches ) use ( $map, &$checked ) {
					$role = $matches[2];
					if ( ( $map[ $role ] ?? $role ) === $matches[1] ) {
						++$checked;
						return '';
					}
					return $matches[0];
				},
				$source
			);
			$source = preg_replace( '/var\(--newspack-block-theme-field-[a-z-]+, var\(--wp--custom--color--(?:error|success|warning)(?:-text|-tint)?\)\)/', '', $source );
			if ( preg_match_all( '/--wp--custom--color--(?:error|success|warning|notice)[a-z-]*(?:-\d+)?|--newspack-ui-color-(?:error|success|warning)[a-z0-9-]*/', $source, $matches ) ) {
				$leftover = array_merge( $leftover, $matches[0] );
			}
		}

		$this->assertSame( [], $leftover );
		$this->assertGreaterThan( 0, $checked );
	}
}
