<?php
/**
 * Dark mode tests.
 *
 * @package Newspack_Block_Theme
 */

use Newspack_Block_Theme\Contrast;
use Newspack_Block_Theme\Dark_Mode;
use Newspack_Block_Theme\Dark_Mode_Admin_Bar;
use Newspack_Block_Theme\Dark_Palette;

/**
 * Tests the dark mode setting, palette, styles, endpoint and admin bar menu.
 */
class Test_Dark_Mode extends WP_UnitTestCase {
	/**
	 * The user-origin settings set by the current test.
	 *
	 * @var array
	 */
	private $settings = [];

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
	 * Drop the user-origin override and restore the styles queue.
	 */
	public function tear_down() {
		remove_filter( 'wp_theme_json_data_user', [ $this, 'set_user_data' ] );
		wp_clean_theme_json_cache();
		Contrast::reset_button_styles();
		$GLOBALS['wp_styles'] = $this->original_styles; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		parent::tear_down();
	}

	/**
	 * Override the user origin.
	 *
	 * @param WP_Theme_JSON_Data $theme_json The user theme.json data.
	 * @return WP_Theme_JSON_Data
	 */
	public function set_user_data( $theme_json ) {
		return $theme_json->update_with(
			[
				'version'  => 3,
				'settings' => $this->settings,
			]
		);
	}

	/**
	 * Use a palette and dark color picks in the user origin.
	 *
	 * @param string[] $colors    Palette colors keyed by slug.
	 * @param array    $overrides Dark colors keyed by slug.
	 */
	private function use_palette( $colors, $overrides = [] ) {
		$palette = [];
		foreach ( $colors as $slug => $color ) {
			$palette[] = [
				'slug'  => $slug,
				'color' => $color,
				'name'  => $slug,
			];
		}
		$this->settings = [
			'color'  => [ 'palette' => $palette ],
			'custom' => [ Dark_Mode::OVERRIDES_SETTING => $overrides ],
		];
		add_filter( 'wp_theme_json_data_user', [ $this, 'set_user_data' ] );
		wp_clean_theme_json_cache();
		Contrast::reset_button_styles();
	}

	/**
	 * What the front end prints for dark mode.
	 *
	 * @return string
	 */
	private function get_output() {
		Dark_Mode::enqueue_styles();
		ob_start();
		Dark_Mode::print_head_script();
		wp_styles()->do_items();

		return ob_get_clean();
	}

	/**
	 * Dark mode is on by default, and the theme says it supports it.
	 */
	public function test_on_by_default() {
		$this->assertTrue( current_theme_supports( 'newspack-dark-mode' ) );
		$this->assertTrue( Dark_Mode::is_enabled() );
	}

	/**
	 * The option turns it off and on.
	 */
	public function test_option_turns_dark_mode_off_and_on() {
		update_option( Dark_Mode::OPTION, false );
		$this->assertSame( '0', get_option( Dark_Mode::OPTION ) );
		$this->assertFalse( Dark_Mode::is_enabled() );

		update_option( Dark_Mode::OPTION, '1' );
		$this->assertTrue( Dark_Mode::is_enabled() );
	}

	/**
	 * A dark palette has nothing to switch to.
	 */
	public function test_off_on_dark_base() {
		$this->use_palette( [ 'base' => '#1e1e1e' ] );

		$this->assertFalse( Dark_Mode::is_light_base() );
		$this->assertFalse( Dark_Mode::is_enabled() );
	}

	/**
	 * A base whose lightness is unknown leaves dark mode off.
	 */
	public function test_off_on_unreadable_base() {
		$this->use_palette( [ 'base' => 'oklch(1 0 0)' ] );

		$this->assertFalse( Dark_Mode::is_enabled() );
	}

	/**
	 * The filter has the last word.
	 */
	public function test_enabled_filter() {
		add_filter( 'newspack_dark_mode_enabled', '__return_false' );

		$this->assertFalse( Dark_Mode::is_enabled() );
	}

	/**
	 * The publisher's palette goes over the theme's.
	 */
	public function test_light_palette_merges_origins() {
		$this->use_palette(
			[
				'accent' => '#b3261e',
				'brand'  => '#123456',
			]
		);
		$palette = Dark_Mode::get_light_palette();

		$this->assertSame( '#b3261e', $palette['accent'] );
		$this->assertSame( '#123456', $palette['brand'] );
		$this->assertSame( '#1E1E1E', $palette['contrast'] );
	}

	/**
	 * The publisher's dark picks replace generated colors. Unknown slugs and values that are not colors are ignored.
	 */
	public function test_overrides_replace_generated_colors_and_drop_invalid_entries() {
		$this->use_palette(
			[ 'brand' => '#123456' ],
			[
				'accent'   => '#ff00aa',
				'contrast' => 'red;} body { display: none',
				'missing'  => '#ffffff',
			]
		);
		$palette = Dark_Mode::get_palette();

		$this->assertSame( '#ff00aa', $palette['accent'] );
		$this->assertSame( Dark_Palette::DARK['contrast'], $palette['contrast'] );
		$this->assertArrayNotHasKey( 'missing', $palette );
	}

	/**
	 * The palette filter gets both palettes and changes the result.
	 */
	public function test_palette_filter() {
		$received = null;
		add_filter(
			'newspack_dark_mode_palette',
			function ( $dark, $light ) use ( &$received ) {
				$received       = $light;
				$dark['accent'] = '#00ff00';
				return $dark;
			},
			10,
			2
		);

		$this->assertSame( '#00ff00', Dark_Mode::get_palette()['accent'] );
		$this->assertSame( Dark_Mode::get_light_palette(), $received );
	}

	/**
	 * Declarations are written for a dark device and for the reader's choice.
	 */
	public function test_scope_css_covers_dark_device_and_reader_choice() {
		$css = Dark_Mode::scope_css( 'color: red;', ' .thing' );

		$this->assertStringContainsString( '@media screen and (prefers-color-scheme: dark) { :root:root:not([data-newspack-scheme="light"]) .thing { color: red; } }', $css );
		$this->assertStringContainsString( ':root:root[data-newspack-scheme="dark"] .thing { color: red; }', $css );
		$this->assertSame( '', Dark_Mode::scope_css( ' ', ' .thing' ) );
	}

	/**
	 * The front end prints the script, the frozen light palette and the dark tokens.
	 */
	public function test_front_end_output() {
		$output = $this->get_output();

		$this->assertStringContainsString( 'window.newspackDarkMode', $output );
		$this->assertStringContainsString( '--newspack--light--accent: #003DA5;', $output );
		$this->assertStringContainsString( '--wp--preset--color--accent: #95bdff;', $output );
		$this->assertStringContainsString( '--wp--preset--color--accent-contrast: #000000;', $output );
		$this->assertStringContainsString( '--wp--custom--elevation--strength: 2.5;', $output );
		$this->assertStringContainsString( '--wp--custom--color--error-text: #facfd2;', $output );
		$this->assertStringContainsString( 'color-scheme: dark;', $output );
	}

	/**
	 * A pinned block gets the light tokens back, with everything made from them.
	 */
	public function test_pinned_tokens() {
		$css = Dark_Mode::get_css( Dark_Mode::get_light_palette(), Dark_Mode::get_palette() );
		preg_match( '/\.newspack-keep-light \{([^}]+)\}/', $css, $matches );

		$this->assertStringContainsString( 'color-scheme: light;', $matches[1] );
		$this->assertStringContainsString( '--wp--preset--color--accent: var(--newspack--light--accent);', $matches[1] );
		$this->assertStringContainsString( '--wp--preset--color--accent-contrast: #ffffff;', $matches[1] );
		$this->assertStringContainsString( '--wp--custom--color--error-text: #b32d2e;', $matches[1] );
		$this->assertStringContainsString( '--wp--custom--elevation--strength: 1;', $matches[1] );
		$this->assertStringContainsString( '--wp--preset--shadow--elevation-2:', $matches[1] );
		$this->assertStringContainsString( '--newspack-block-theme-field-background: var(--wp--preset--color--base);', $matches[1] );
		$this->assertStringContainsString( '--newspack-block-theme-field-invalid-border-color: var(--wp--custom--color--error);', $matches[1] );
		$this->assertStringNotContainsString( '--newspack-block-theme-field-border-width:', $matches[1] );
	}

	/**
	 * With dark mode off the front end prints nothing.
	 */
	public function test_no_output_when_off() {
		update_option( Dark_Mode::OPTION, '0' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		add_filter( 'show_admin_bar', '__return_true' );
		$admin_bar = $this->get_admin_bar();

		$this->assertSame( '', $this->get_output() );
		$this->assertNull( $admin_bar->get_node( Dark_Mode_Admin_Bar::NODE ) );
		$this->assertSame( '', Dark_Mode::get_editor_data()['css'] );
		$this->assertFalse( Dark_Mode::get_editor_data()['enabled'] );
	}

	/**
	 * The editor script loads after the packages its bundle uses, with or without a build.
	 */
	public function test_editor_script_dependencies() {
		$original              = $GLOBALS['wp_scripts'] ?? null;
		$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		add_filter( 'should_load_block_editor_scripts_and_styles', '__return_true' );
		\Newspack_Block_Theme\Core::enqueue_block_assets();
		$script                = wp_scripts()->registered['editor-script'];
		$GLOBALS['wp_scripts'] = $original; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$file  = get_parent_theme_file_path( 'dist/editor.asset.php' );
		$asset = is_readable( $file ) ? require $file : [];
		$this->assertSame( [], array_diff( array_merge( [ 'wp-blocks', 'wp-dom' ], $asset['dependencies'] ?? [] ), $script->deps ) );
		$this->assertSame( $asset['version'] ?? wp_get_theme( get_template() )->get( 'Version' ), $script->ver );
	}

	/**
	 * Without a build the editor script keeps its base dependencies and the theme's version.
	 */
	public function test_editor_script_without_a_build() {
		$original              = $GLOBALS['wp_scripts'] ?? null;
		$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		add_filter( 'should_load_block_editor_scripts_and_styles', '__return_true' );
		add_filter( 'parent_theme_file_path', fn( $path, $file ) => 'dist/editor.asset.php' === $file ? $path . '.missing' : $path, 10, 2 );
		\Newspack_Block_Theme\Core::enqueue_block_assets();
		\Newspack_Block_Theme\Core::enqueue_block_editor_assets();
		$script                = wp_scripts()->registered['editor-script'];
		$GLOBALS['wp_scripts'] = $original; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$version               = wp_get_theme( get_template() )->get( 'Version' );

		// Core adds wp-i18n for the translations.
		$this->assertSame( [ 'wp-blocks', 'wp-dom', 'wp-i18n' ], $script->deps );
		$this->assertSame( 'newspack-block-theme', $script->textdomain );
		$this->assertSame( $version, $script->ver );
		$this->assertSame( $version, wp_styles()->registered['newspack-block-theme-editor']->ver );
	}

	/**
	 * Save a post as a user with a role, with the content filters that user gets.
	 *
	 * @param string $role    The role.
	 * @param string $content The post content.
	 * @param string $type    The post type.
	 * @return string The saved content.
	 */
	private function save_as( $role, $content, $type = 'wp_global_styles' ) {
		wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );
		kses_init();
		$id = wp_insert_post(
			wp_slash(
				[
					'post_type'    => $type,
					'post_status'  => 'publish',
					'post_title'   => 'Saved',
					'post_content' => $content,
				]
			)
		);

		return get_post( $id )->post_content;
	}

	/**
	 * User global styles with dark colors, good and bad.
	 *
	 * @return string JSON.
	 */
	private function get_styles_json() {
		return wp_json_encode(
			[
				'version'                     => 3,
				'isGlobalStylesUserThemeJSON' => true,
				'settings'                    => [
					'color'  => [
						'palette' => [
							'custom' => [
								[
									'slug'  => 'river',
									'color' => '#123456',
									'name'  => 'Rivière',
								],
							],
						],
					],
					'custom' => [
						Dark_Mode::OVERRIDES_SETTING => [
							'accent'   => '#FFA496',
							'river'    => '#abcdef',
							'contrast' => 'red;} body { display: none',
							'base'     => "#111111\n",
							'base-2'   => [ '#222222' ],
							'missing'  => '#ffffff',
						],
						'other'                      => 'value',
					],
				],
			]
		);
	}

	/**
	 * A user without unfiltered_html keeps safe dark colors and nothing else in settings.custom.
	 */
	public function test_saved_overrides_survive_kses() {
		$data = json_decode( $this->save_as( 'author', $this->get_styles_json() ), true );

		$this->assertFalse( current_user_can( 'unfiltered_html' ) );
		$this->assertSame(
			[
				Dark_Mode::OVERRIDES_SETTING => [
					'accent' => '#FFA496',
					'river'  => '#abcdef',
				],
			],
			$data['settings']['custom']
		);
		$this->assertSame( 'Rivière', $data['settings']['color']['palette']['custom'][0]['name'] );
		$this->assertTrue( $data['isGlobalStylesUserThemeJSON'] );
	}

	/**
	 * A user with unfiltered_html saves what was sent, byte for byte.
	 */
	public function test_save_with_unfiltered_html_is_untouched() {
		add_filter(
			'map_meta_cap',
			fn( $caps, $cap ) => 'unfiltered_html' === $cap ? [ 'exist' ] : $caps,
			10,
			2
		);
		$json = $this->get_styles_json();

		$this->assertSame( $json, $this->save_as( 'administrator', $json ) );
	}

	/**
	 * Other posts are left alone, and take no colors from an earlier save.
	 */
	public function test_ordinary_post_is_untouched() {
		$this->save_as( 'author', $this->get_styles_json() );
		$json = '{"settings":{"custom":{"newspackDarkPalette":{"accent":"#ffffff"}}}}';

		$this->assertSame( '<p>A "quoted" \\ line</p>', $this->save_as( 'author', '<p>A "quoted" \\ line</p>', 'post' ) );
		$this->assertSame( $json, $this->save_as( 'author', $json, 'post' ) );
		$this->assertStringNotContainsString( 'newspackDarkPalette', $this->save_as( 'author', '{"version":3,"isGlobalStylesUserThemeJSON":true}' ) );
	}

	/**
	 * A post saved while global styles are being saved does not take their colors.
	 */
	public function test_nested_save() {
		$inner = null;
		$nest  = function ( $content ) use ( &$inner, &$nest ) {
			remove_filter( 'content_save_pre', $nest, 9 );
			$inner = get_post( wp_insert_post( [ 'post_content' => wp_slash( '{"version":3,"isGlobalStylesUserThemeJSON":true}' ) ] ) )->post_content;
			return $content;
		};
		add_filter( 'content_save_pre', $nest, 9 );
		$outer = $this->save_as( 'author', $this->get_styles_json() );

		$this->assertStringNotContainsString( 'newspackDarkPalette', $inner );
		$this->assertStringContainsString( '"newspackDarkPalette":{"accent":"#FFA496","river":"#abcdef"}', $outer );
	}

	/**
	 * The editor canvas answers to the attribute and never to the device.
	 */
	public function test_canvas_css_ignores_the_device() {
		$css = Dark_Mode::get_canvas_css( Dark_Mode::get_light_palette(), Dark_Mode::get_palette() );

		$this->assertStringNotContainsString( 'prefers-color-scheme', $css );
		$this->assertStringContainsString( '.editor-styles-wrapper[data-newspack-scheme="dark"]', $css );
		$this->assertStringContainsString( '--newspack--light--accent: #003DA5;', $css );
	}

	/**
	 * Send a request to the palette endpoint.
	 *
	 * @param array $params The body.
	 * @return WP_REST_Response
	 */
	private function request_palette( $params ) {
		$request = new WP_REST_Request( 'POST', '/newspack-block-theme/v1/dark-palette' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $params ) );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Only users who can edit the theme may use the endpoint.
	 */
	public function test_rest_permission() {
		$params = [ 'palette' => [ 'accent' => '#b3261e' ] ];

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->request_palette( $params )->get_status() );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( 403, $this->request_palette( $params )->get_status() );
	}

	/**
	 * The endpoint returns the dark palette and the canvas CSS for the colors it was sent.
	 */
	public function test_rest_response() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$response = $this->request_palette(
			[
				'palette'   => [
					'accent' => '#b3261e',
					'evil'   => 'red;}',
				] + Dark_Palette::LIGHT,
				'overrides' => [ 'accent-2' => '#abcdef' ],
			]
		);
		$data     = $response->get_data();
		$palette  = (array) $data['palette'];

		$this->assertSame( 200, $response->get_status() );
		$this->assertEqualsCanonicalizing( [ 'palette', 'css', 'isDarkBase', 'darkSlugs' ], array_keys( $data ) );
		$this->assertSame( '#ffa496', $palette['accent'] );
		$this->assertSame( '#abcdef', $palette['accent-2'] );
		$this->assertArrayNotHasKey( 'evil', $palette );
		$this->assertFalse( $data['isDarkBase'] );
		$this->assertStringContainsString( '--wp--preset--color--accent: #ffa496;', $data['css'] );
		$this->assertStringNotContainsString( 'prefers-color-scheme', $data['css'] );
		$this->assertSame( [ 'accent', 'accent-2', 'base-5', 'contrast', 'contrast-2', 'contrast-3' ], $data['darkSlugs'] );
	}

	/**
	 * The dark slugs come from the colors sent, so a Styles edit moves them before it is saved.
	 */
	public function test_rest_dark_slugs_follow_the_palette() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$data = $this->request_palette( [ 'palette' => [ 'accent' => '#ffe08a' ] + Dark_Palette::LIGHT ] )->get_data();

		$this->assertNotContains( 'accent', $data['darkSlugs'] );
		$this->assertContains( 'contrast', $data['darkSlugs'] );
	}

	/**
	 * A dark light palette gets no CSS from the endpoint.
	 */
	public function test_rest_dark_base() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$data = $this->request_palette( [ 'palette' => [ 'base' => '#1e1e1e' ] ] )->get_data();

		$this->assertTrue( $data['isDarkBase'] );
		$this->assertSame( '', $data['css'] );
	}

	/**
	 * Run the menu's callback on an empty admin bar.
	 *
	 * @return WP_Admin_Bar
	 */
	private function get_admin_bar() {
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
		$admin_bar = new WP_Admin_Bar();
		Dark_Mode_Admin_Bar::add_menu( $admin_bar );

		return $admin_bar;
	}

	/**
	 * Users who can write posts get the menu, and others do not.
	 */
	public function test_admin_bar_menu_visibility() {
		add_filter( 'show_admin_bar', '__return_true' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'contributor' ] ) );
		$node = $this->get_admin_bar()->get_node( Dark_Mode_Admin_Bar::NODE );
		$this->assertSame( '#', $node->href );
		$this->assertSame( 'Color scheme', $node->meta['menu_title'] );
		$this->assertStringContainsString( '<span class="screen-reader-text">Color scheme</span>', $node->title );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertSame( [], (array) $this->get_admin_bar()->get_nodes() );
	}

	/**
	 * The menu offers both schemes, each with its own check.
	 */
	public function test_admin_bar_menu_choices() {
		add_filter( 'show_admin_bar', '__return_true' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'contributor' ] ) );
		$admin_bar = $this->get_admin_bar();

		foreach (
			[
				'light' => 'Light',
				'dark'  => 'Dark',
			] as $scheme => $label
		) {
			$node = $admin_bar->get_node( Dark_Mode_Admin_Bar::NODE . '-' . $scheme );
			$this->assertSame( Dark_Mode_Admin_Bar::NODE, $node->parent );
			$this->assertSame( 0, $node->meta['tabindex'] );
			$this->assertStringStartsWith( $label . '<span class="newspack-dark-mode__check-' . $scheme . '">', $node->title );
		}
	}

	/**
	 * The sun and the light check show in light, the moon and the dark check in dark.
	 */
	public function test_admin_bar_menu_shows_the_scheme_on_screen() {
		add_filter( 'show_admin_bar', '__return_true' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'contributor' ] ) );
		$title = $this->get_admin_bar()->get_node( Dark_Mode_Admin_Bar::NODE )->title;

		$this->assertMatchesRegularExpression( '/__light"><svg[^>]*><path d="M3 12H6/', $title, 'The sun goes with light.' );
		$this->assertMatchesRegularExpression( '/__dark"><svg[^>]*><path d="M12 5\.75A6\.25/', $title, 'The moon goes with dark.' );

		wp_register_style( 'admin-bar', false, [], '1' );
		Dark_Mode_Admin_Bar::enqueue_assets();
		$css = implode( "\n", (array) wp_styles()->get_data( 'admin-bar', 'after' ) );

		$this->assertStringContainsString( '#wpadminbar .newspack-dark-mode__dark { display: none; }', $css );
		$this->assertStringContainsString( '#wpadminbar .newspack-dark-mode__check-dark { visibility: hidden; }', $css );
		$this->assertStringContainsString( Dark_Mode::scope_css( 'display: none;', ' #wpadminbar .newspack-dark-mode__light' ), $css );
		$this->assertStringContainsString( Dark_Mode::scope_css( 'display: inline;', ' #wpadminbar .newspack-dark-mode__dark' ), $css );
		$this->assertStringContainsString( Dark_Mode::scope_css( 'visibility: hidden;', ' #wpadminbar .newspack-dark-mode__check-light' ), $css );
		$this->assertStringContainsString( Dark_Mode::scope_css( 'visibility: visible;', ' #wpadminbar .newspack-dark-mode__check-dark' ), $css );
	}
}
