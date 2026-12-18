<?php
/**
 * Tests dark mode: the helper, its setting, and the dark rules of the Newspack UI Theme style.
 *
 * @package Newspack\Tests
 */

use Newspack\Dark_Mode;
use Newspack\Newspack_UI;
use Newspack\Newspack_UI_Theme_Style;
use Newspack\Setup_Wizard;
use Newspack_Block_Theme\Dark_Mode as Theme_Dark_Mode;

require_once dirname( __DIR__ ) . '/mocks/dark-mode-theme-mock.php';

/**
 * Test dark mode.
 *
 * @group dark-mode
 */
class Newspack_Test_Dark_Mode extends WP_UnitTestCase {

	/**
	 * The styles registry before the test swapped it.
	 *
	 * @var WP_Styles|null
	 */
	private $original_styles = null;

	/**
	 * Start on a theme that has a dark mode.
	 */
	public function set_up(): void {
		global $wp_styles;
		parent::set_up();
		$this->original_styles = $wp_styles;
		$wp_styles             = new WP_Styles(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		add_theme_support( Dark_Mode::THEME_SUPPORT );
		add_theme_support( Newspack_UI_Theme_Style::THEME_SUPPORT );
		Newspack_UI_Theme_Style::reset_cache();
		set_theme_mod( 'header_color_hex', '#003da5' );
	}

	/**
	 * Reset what the tests changed.
	 */
	public function tear_down(): void {
		global $wp_styles;
		$wp_styles = $this->original_styles; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		remove_theme_support( Dark_Mode::THEME_SUPPORT );
		remove_theme_support( Newspack_UI_Theme_Style::THEME_SUPPORT );
		remove_theme_mod( 'header_color_hex' );
		delete_option( Dark_Mode::OPTION );
		set_current_screen( 'front' );
		WP_Theme_JSON_Resolver::clean_cached_data();
		Newspack_UI_Theme_Style::reset_cache();
		parent::tear_down();
	}

	/**
	 * Give the site a light palette, and styles that use it.
	 *
	 * @param array $button The button element's colors.
	 * @param array $field  The text input element's colors.
	 */
	private function set_site_styles(
		array $button = [
			'background' => 'var:preset|color|accent',
			'text'       => 'var:preset|color|base',
		],
		array $field = [
			'background' => 'var:preset|color|base',
			'text'       => 'var:preset|color|contrast',
		]
	): void {
		add_filter(
			'wp_theme_json_data_user',
			function ( $data ) use ( $button, $field ) {
				$palette = [];
				foreach ( Theme_Dark_Mode::LIGHT as $slug => $color ) {
					$palette[] = [
						'slug'  => $slug,
						'name'  => ucfirst( $slug ),
						'color' => $color,
					];
				}
				return $data->update_with(
					[
						'version'  => WP_Theme_JSON::LATEST_SCHEMA,
						'settings' => [ 'color' => [ 'palette' => $palette ] ],
						'styles'   => [
							'color'    => [
								'background' => 'var:preset|color|base',
								'text'       => 'var:preset|color|contrast',
							],
							'elements' => [
								'button'    => [
									'color'  => $button,
									'border' => [ 'radius' => '6px' ],
								],
								'textInput' => [
									'color' => $field,
								],
							],
						],
					]
				);
			}
		);
		WP_Theme_JSON_Resolver::clean_cached_data();
		Newspack_UI_Theme_Style::reset_cache();
	}

	/**
	 * A property only the dark rule sets falls back inside a block that stays light.
	 * A light field typed in outside the palette sits on a dark page only in dark mode.
	 */
	public function test_light_rule_resets_dark_only_properties(): void {
		$this->set_site_styles(
			[
				'background' => 'var:preset|color|accent',
				'text'       => 'var:preset|color|base',
			],
			[
				'background' => '#ffffff',
				'text'       => '#1e1e1e',
			]
		);
		$this->assertArrayNotHasKey( '--newspack-ui-surface-color-scheme', Newspack_UI_Theme_Style::get_site_properties() );
		$this->assertSame( 'dark', $this->dark_rule()['--newspack-ui-surface-color-scheme'] );
		$kept = $this->dark_rule( 'DARK .newspack-keep-light' );
		$this->assertSame( 'initial', $kept['--newspack-ui-surface-color-scheme'] ?? null );
		// The stylesheet restates its own light tokens in a block that stays light, such as elevation.
		$this->assertArrayNotHasKey( '--newspack-ui-elevation-ink', $kept );
	}

	/**
	 * The declarations of one rule of the dark stylesheet.
	 *
	 * @param string $selector The rule's selector.
	 * @return string[] Values by property.
	 */
	private function dark_rule( string $selector = 'DARK' ): array {
		$css = Newspack_UI_Theme_Style::get_site_dark_css();
		$this->assertSame( 1, preg_match( '/(?:^|\})' . preg_quote( $selector, '/' ) . '\{([^}]*)\}/', $css, $match ), $css );
		$rule = [];
		foreach ( array_filter( explode( ';', $match[1] ) ) as $declaration ) {
			list( $name, $value ) = explode( ':', $declaration, 2 );
			$rule[ $name ]        = $value;
		}
		return $rule;
	}

	/**
	 * A theme takes part only when it says so.
	 */
	public function test_needs_theme_support(): void {
		$this->assertTrue( Dark_Mode::is_supported() );
		$this->assertTrue( Dark_Mode::is_enabled() );
		$this->assertSame( Theme_Dark_Mode::DARK, Dark_Mode::get_palette() );
		$this->assertSame( Theme_Dark_Mode::LIGHT, Dark_Mode::get_light_palette() );

		remove_theme_support( Dark_Mode::THEME_SUPPORT );

		$this->assertFalse( Dark_Mode::is_supported() );
		$this->assertFalse( Dark_Mode::is_enabled() );
		$this->assertFalse( Dark_Mode::is_light_base() );
		$this->assertSame( [], Dark_Mode::get_palette() );
		$this->assertSame( [], Dark_Mode::get_light_palette() );
		$this->assertSame( '', Dark_Mode::scope_css( 'color:red' ) );
	}

	/**
	 * The theme's filter reaches the helper, so a brand can opt out.
	 */
	public function test_follows_the_theme_filter(): void {
		add_filter( 'newspack_dark_mode_enabled', '__return_false' );
		$this->assertTrue( Dark_Mode::is_supported() );
		$this->assertFalse( Dark_Mode::is_enabled() );
	}

	/**
	 * The setting is on until it is turned off, and survives a round trip through the wizard's filters.
	 */
	public function test_setting_round_trip(): void {
		$read = function () {
			return apply_filters( 'newspack_setup_wizard_settings', [] )[ Dark_Mode::OPTION ];
		};
		$this->assertTrue( $read() );

		$this->assertTrue( apply_filters( 'newspack_setup_wizard_update_setting', false, Dark_Mode::OPTION, false ) );
		$this->assertSame( '0', get_option( Dark_Mode::OPTION ) );
		$this->assertFalse( $read() );

		$this->assertTrue( apply_filters( 'newspack_setup_wizard_update_setting', false, Dark_Mode::OPTION, true ) );
		$this->assertSame( '1', get_option( Dark_Mode::OPTION ) );
		$this->assertTrue( $read() );
	}

	/**
	 * Other themes don't get the setting, and other settings are left alone.
	 */
	public function test_setting_stays_out_of_the_way(): void {
		$this->assertFalse( Dark_Mode::update_wizard_setting( false, 'footer_color', 'custom' ) );
		$this->assertTrue( Dark_Mode::update_wizard_setting( true, 'footer_color', 'custom' ) );

		remove_theme_support( Dark_Mode::THEME_SUPPORT );
		$this->assertArrayNotHasKey( Dark_Mode::OPTION, apply_filters( 'newspack_setup_wizard_settings', [] ) );
	}

	/**
	 * The theme endpoint returns the setting, and no block theme styles on a classic theme.
	 */
	public function test_wizard_response_on_a_classic_theme(): void {
		$data = ( new Setup_Wizard() )->api_retrieve_theme_and_set_defaults()->get_data();
		$this->assertTrue( $data['theme_mods'][ Dark_Mode::OPTION ] );
		$this->assertNull( $data['block_theme'] );
	}

	/**
	 * The dark rule carries the dark palette, and only what it changes.
	 */
	public function test_dark_rule_sets_what_differs(): void {
		$this->set_site_styles();
		$light = Newspack_UI_Theme_Style::get_site_properties();
		$rule  = $this->dark_rule();

		$this->assertSame( 'dark', $rule['color-scheme'] );
		$this->assertSame( '#1e1e1e', $rule['--newspack-ui-color-base'] );
		$this->assertSame( '#ffffff', $rule['--newspack-ui-color-contrast'] );
		$this->assertSame( '#95bdff', $rule['--newspack-ui-color-button-bg'] );
		$this->assertSame( 'dark', $rule['--newspack-ui-color-scheme'] );
		$this->assertSame( '#1e1e1e', strtolower( $rule['--newspack-ui-field-bg'] ) );
		$this->assertSame( '#ffffff', strtolower( $rule['--newspack-ui-field-ink'] ) );
		$this->assertArrayNotHasKey( '--newspack-ui-radius-button', $rule );
		$this->assertSame( [], array_intersect_assoc( $rule, $light ) );
		// A light property the dark palette has no value for would show through.
		$this->assertStringNotContainsString( 'initial', implode( ' ', $rule ) );
	}

	/**
	 * A block that stays light gets every light color back.
	 */
	public function test_light_rule_restates_the_light_colors(): void {
		$this->set_site_styles();
		$light = Newspack_UI_Theme_Style::get_site_properties();
		$rule  = $this->dark_rule( 'DARK .newspack-keep-light' );

		$this->assertSame( 'light', $rule['color-scheme'] );
		$this->assertSame( '#003da5', $rule['--newspack-ui-color-button-bg'] );
		$this->assertSame( $light['--newspack-ui-color-button-bg'], $rule['--newspack-ui-color-button-bg'] );
		$this->assertSame( 'var(--newspack-ui-field-caret-dark)', $rule['--newspack-ui-field-caret'] );
		$this->assertSame( 'light', $rule['--newspack-ui-color-scheme'] );
		$this->assertSame( $light['--newspack-ui-field-bg'], $rule['--newspack-ui-field-bg'] );
		$this->assertArrayNotHasKey( '--newspack-ui-radius-button', $rule );
	}

	/**
	 * A color the publisher typed in, outside the palette, is the same in both schemes.
	 */
	public function test_literal_colors_stay(): void {
		$this->set_site_styles(
			[
				'background' => '#b00020',
				'text'       => '#ffffff',
			]
		);

		$this->assertSame( '#b00020', strtolower( Newspack_UI_Theme_Style::get_site_properties()['--newspack-ui-color-button-bg'] ) );
		$this->assertArrayNotHasKey( '--newspack-ui-color-button-bg', $this->dark_rule() );
	}

	/**
	 * High contrast has its own dark rule.
	 */
	public function test_high_contrast(): void {
		$this->set_site_styles();
		$this->assertMatchesRegularExpression(
			'/@media \(prefers-contrast: more\)\{DARK\{--newspack-ui-color-input-border/',
			Newspack_UI_Theme_Style::get_site_dark_css()
		);
	}

	/**
	 * Dark mode adds a second inline style, once, and leaves the first one as it was.
	 */
	public function test_light_output_is_untouched(): void {
		$this->set_site_styles();
		add_filter( 'newspack_dark_mode_enabled', '__return_false' );
		Newspack_UI::enqueue_assets();
		Newspack_UI_Theme_Style::print_css();
		$without = array_filter( (array) wp_styles()->get_data( 'newspack-ui', 'after' ) );

		remove_all_filters( 'newspack_dark_mode_enabled' );
		Newspack_UI_Theme_Style::print_css();
		Newspack_UI_Theme_Style::print_css();
		$with = array_filter( (array) wp_styles()->get_data( 'newspack-ui', 'after' ) );

		$this->assertSame( array_values( array_merge( $without, [ Newspack_UI_Theme_Style::get_site_dark_css() ] ) ), array_values( $with ) );
	}

	/**
	 * No dark rules when dark mode is off, or when the document forces Neutral.
	 */
	public function test_no_dark_rules_when_off(): void {
		$this->set_site_styles();
		$this->assertNotSame( '', Newspack_UI_Theme_Style::get_site_dark_css() );

		add_filter( 'newspack_dark_mode_enabled', '__return_false' );
		$this->assertSame( '', Newspack_UI_Theme_Style::get_site_dark_css() );

		remove_all_filters( 'newspack_dark_mode_enabled' );
		add_filter( 'newspack_ui_theme_style_active', '__return_false' );
		Newspack_UI::enqueue_assets();
		Newspack_UI_Theme_Style::print_css();
		$this->assertStringNotContainsString( 'DARK', implode( '', (array) wp_styles()->get_data( 'newspack-ui', 'after' ) ) );
	}

	/**
	 * The admin's rules never follow the device: the editor has its own preview.
	 */
	public function test_admin_rules_follow_the_canvas(): void {
		$this->set_site_styles();
		set_current_screen( 'post' );
		$css = Newspack_UI_Theme_Style::get_site_dark_css();

		$this->assertStringNotContainsString( 'DARK', $css );
		$this->assertStringNotContainsString( 'prefers-color-scheme', $css );
		$this->assertStringContainsString( ':root:root[data-newspack-scheme="dark"]{color-scheme:dark;', $css );
		$this->assertStringContainsString( '.editor-styles-wrapper[data-newspack-scheme="dark"]{color-scheme:dark;', $css );
	}

	/**
	 * The Neutral style of Newspack UI has no dark colors, so the page stays light with it.
	 */
	public function test_off_with_the_neutral_style(): void {
		$this->assertTrue( Dark_Mode::is_enabled() );
		add_filter( 'newspack_ui_theme_style_active', '__return_false' );
		$this->assertFalse( Dark_Mode::is_enabled() );
	}
}
