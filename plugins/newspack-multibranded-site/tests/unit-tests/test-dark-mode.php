<?php
/**
 * Class TestDarkMode
 *
 * @package Newspack_Multibranded_Site
 */

use Newspack_Multibranded_Site\Block_Theme\Colors;
use Newspack_Multibranded_Site\Block_Theme\Dark_Mode;
use Newspack_Multibranded_Site\Meta\Block_Theme_Dark_Palette;
use Newspack_Multibranded_Site\Meta\Dark_Mode as Dark_Mode_Meta;
use Newspack_Multibranded_Site\Meta\Theme_Colors;
use Newspack_Multibranded_Site\Taxonomy;

/**
 * Brand dark mode on block themes, with the block theme's own palette generator.
 */
class TestDarkMode extends WP_UnitTestCase {

	const MAIN = [
		'accent'   => '#003da5',
		'base'     => '#ffffff',
		'contrast' => '#1e1e1e',
	];

	/**
	 * A brand.
	 *
	 * @var WP_Term
	 */
	private $brand;

	/**
	 * The main site's global styles settings.
	 *
	 * @var array
	 */
	private $main_settings;

	/**
	 * Load the theme's classes. They are not the active theme's here.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		$includes = dirname( __DIR__, 4 ) . '/themes/newspack-block-theme/includes/';
		foreach ( [ 'contrast', 'button-states', 'status-colors', 'elevation', 'button-hover-guard', 'outline-button-guard', 'dark-palette', 'block-dark-colors', 'dark-mode' ] as $file ) {
			if ( file_exists( $includes . "class-$file.php" ) ) {
				require_once $includes . "class-$file.php";
			}
		}
	}

	/**
	 * Set up a main site with a palette and a dark color of its own, and a brand.
	 */
	public function set_up() {
		parent::set_up();
		if ( ! Dark_Mode::is_supported() ) {
			$this->markTestSkipped( 'The block theme is not beside this plugin.' );
		}
		$this->brand         = $this->factory->term->create_and_get( [ 'taxonomy' => Taxonomy::SLUG ] );
		$this->main_settings = [
			'color'  => [ 'palette' => $this->as_palette( self::MAIN ) ],
			'custom' => [ 'newspackDarkPalette' => [ 'accent' => '#00e5ff' ] ],
		];
		add_filter( 'wp_theme_json_data_user', [ $this, 'add_main_settings' ], 5 );
		Colors::init();
		Dark_Mode::init();
	}

	/**
	 * Forget the palettes of this test.
	 */
	public function tear_down() {
		remove_filter( 'wp_theme_json_data_user', [ $this, 'add_main_settings' ], 5 );
		$this->go_to( home_url( '/' ) );
		wp_clean_theme_json_cache();
		parent::tear_down();
	}

	/**
	 * Stand in for the main site's saved global styles.
	 *
	 * @param WP_Theme_JSON_Data $data User theme.json data.
	 * @return WP_Theme_JSON_Data
	 */
	public function add_main_settings( $data ) {
		return $data->update_with(
			[
				'version'  => 3,
				'settings' => $this->main_settings,
			]
		);
	}

	/**
	 * Colors by slug as a theme.json palette.
	 *
	 * @param string[] $colors Colors keyed by slug.
	 * @return array[]
	 */
	private function as_palette( $colors ) {
		$palette = [];
		foreach ( $colors as $slug => $color ) {
			$palette[] = [
				'slug'  => $slug,
				'name'  => $slug,
				'color' => $color,
			];
		}
		return $palette;
	}

	/**
	 * Open the brand's page.
	 *
	 * @param string[] $colors Light colors the brand changed.
	 * @param string[] $dark   Dark colors the brand changed.
	 */
	private function go_to_brand( $colors = [], $dark = [] ) {
		$picks = [];
		foreach ( $colors as $slug => $color ) {
			$picks[] = [
				'name'  => Colors::PREFIX . $slug,
				'color' => $color,
			];
		}
		update_term_meta( $this->brand->term_id, Theme_Colors::get_key(), $picks );
		update_term_meta( $this->brand->term_id, Block_Theme_Dark_Palette::get_key(), $dark );
		$this->go_to( get_term_link( $this->brand ) );
		wp_clean_theme_json_cache();
	}

	/**
	 * The dark palette the theme ends up with.
	 *
	 * @return string[]
	 */
	private function get_dark_palette() {
		return array_intersect_key( \Newspack_Block_Theme\Dark_Mode::get_palette(), self::MAIN );
	}

	/**
	 * The main site has its own dark palette, with its picks.
	 */
	public function test_main_site_palette() {
		$this->go_to( home_url( '/' ) );
		wp_clean_theme_json_cache();
		$this->assertSame(
			[
				'accent'   => '#00e5ff',
				'base'     => '#1e1e1e',
				'contrast' => '#ffffff',
			],
			$this->get_dark_palette()
		);
	}

	/**
	 * A brand that changed nothing looks like the main site, picks included.
	 */
	public function test_unchanged_brand_follows_main_site() {
		$this->go_to( home_url( '/' ) );
		wp_clean_theme_json_cache();
		$main = $this->get_dark_palette();

		$this->go_to_brand();
		$this->assertSame( $main, $this->get_dark_palette() );
	}

	/**
	 * A color the brand changed is worked out from the brand's own, and the main site's pick for it doesn't apply.
	 */
	public function test_changed_color_keeps_its_hue() {
		$this->go_to_brand( [ 'accent' => '#b3261e' ] );
		$dark = $this->get_dark_palette();

		$this->assertSame( \Newspack_Block_Theme\Dark_Palette::generate( [ 'accent' => '#b3261e' ] + self::MAIN )['accent'], $dark['accent'] );
		$this->assertNotSame( '#00e5ff', $dark['accent'] );
		$this->assertGreaterThan( hexdec( substr( $dark['accent'], 5, 2 ) ), hexdec( substr( $dark['accent'], 1, 2 ) ), 'A red accent stays red.' );
		$this->assertSame( '#1e1e1e', $dark['base'] );
	}

	/**
	 * The colors a brand left alone keep the main site's picks while another one changes.
	 */
	public function test_main_site_picks_reach_unchanged_colors_only() {
		$this->go_to_brand( [ 'base' => '#eaf3fb' ] );
		$dark = $this->get_dark_palette();

		$this->assertSame( '#00e5ff', $dark['accent'] );
		$this->assertNotSame( '#1e1e1e', $dark['base'], 'A changed base gives a dark base of its own hue.' );
		$this->assertGreaterThan( hexdec( substr( $dark['base'], 1, 2 ) ), hexdec( substr( $dark['base'], 5, 2 ) ), 'A blue base stays blue.' );
	}

	/**
	 * A base the main site picked doesn't replace the base of a brand with another one.
	 */
	public function test_main_site_base_pick_does_not_leak() {
		$this->main_settings['custom']['newspackDarkPalette']['base'] = '#000000';
		$this->go_to_brand( [ 'accent' => '#b3261e' ] );
		$this->assertSame( '#000000', $this->get_dark_palette()['base'] );

		$this->go_to_brand( [ 'base' => '#eaf3fb' ] );
		$this->assertNotSame( '#000000', $this->get_dark_palette()['base'] );
	}

	/**
	 * The brand's own dark colors win over the main site's and the generated ones.
	 */
	public function test_brand_picks_win() {
		$this->go_to_brand(
			[ 'accent' => '#b3261e' ],
			[
				'accent'   => '#ff00aa',
				'contrast' => '#fafafa',
				'unknown'  => '#123456',
			]
		);
		$dark = \Newspack_Block_Theme\Dark_Mode::get_palette();

		$this->assertSame( '#ff00aa', $dark['accent'] );
		$this->assertSame( '#fafafa', $dark['contrast'] );
		$this->assertArrayNotHasKey( 'unknown', $dark );
	}

	/**
	 * The theme's own check: a brand with a dark base has nothing to switch to.
	 */
	public function test_dark_base_has_no_dark_mode() {
		$this->go_to_brand();
		$this->assertTrue( \Newspack_Block_Theme\Dark_Mode::is_enabled() );

		$this->go_to_brand( [ 'base' => '#101418' ] );
		$this->assertFalse( \Newspack_Block_Theme\Dark_Mode::is_enabled() );
	}

	/**
	 * A brand that opted out has no dark mode, and the main site keeps its own.
	 */
	public function test_opt_out() {
		update_term_meta( $this->brand->term_id, Dark_Mode_Meta::get_key(), 'no' );

		$this->go_to_brand();
		$this->assertFalse( apply_filters( 'newspack_dark_mode_enabled', true ) );

		$this->go_to( home_url( '/' ) );
		$this->assertTrue( apply_filters( 'newspack_dark_mode_enabled', true ) );
	}

	/**
	 * A brand can't turn on what the site turned off.
	 */
	public function test_brand_cannot_turn_dark_mode_on() {
		update_term_meta( $this->brand->term_id, Dark_Mode_Meta::get_key(), 'yes' );
		$this->go_to_brand();

		$this->assertTrue( apply_filters( 'newspack_dark_mode_enabled', true ) );
		$this->assertFalse( apply_filters( 'newspack_dark_mode_enabled', false ) );
	}

	/**
	 * The brand screen gets the site's setting and the main site's dark palette.
	 */
	public function test_wizard_data() {
		$this->go_to( home_url( '/' ) );
		wp_clean_theme_json_cache();
		$data = Dark_Mode::get_wizard_data();
		$this->assertTrue( $data['enabled'] );
		$this->assertSame( '#00e5ff', $data['palette']->accent );

		update_option( 'newspack_dark_mode', '0' );
		$this->assertFalse( Dark_Mode::get_wizard_data()['enabled'] );
	}
}
