<?php
/**
 * Dark palette tests.
 *
 * @package Newspack_Block_Theme
 */

use Newspack_Block_Theme\Button_States;
use Newspack_Block_Theme\Dark_Palette;
use Newspack_Block_Theme\Status_Colors;

/**
 * Tests the dark palette generator.
 */
class Test_Dark_Palette extends WP_UnitTestCase {
	/**
	 * The palette of a theme.json file.
	 *
	 * @param string $file The path in the theme.
	 * @return string[] Colors keyed by slug.
	 */
	private function read_palette( $file ) {
		$json = wp_json_file_decode( get_theme_file_path( $file ), [ 'associative' => true ] );

		return array_column( $json['settings']['color']['palette'], 'color', 'slug' );
	}

	/**
	 * Assert that two colors are within two units per channel.
	 *
	 * @param string $expected The expected color.
	 * @param string $actual   The color.
	 */
	private function assert_near( $expected, $actual ) {
		foreach ( Button_States::parse_hex( $expected ) as $i => $channel ) {
			$this->assertEqualsWithDelta( $channel, Button_States::parse_hex( $actual )[ $i ], 2, "$actual is not close to $expected" );
		}
	}

	/**
	 * The difference between two hues in degrees.
	 *
	 * @param string $a A color.
	 * @param string $b A color.
	 * @return float
	 */
	private function hue_distance( $a, $b ) {
		$distance = abs( Status_Colors::oklch_hue( $a ) - Status_Colors::oklch_hue( $b ) );

		return min( $distance, 360 - $distance );
	}

	/**
	 * The generator's light defaults are the ones in theme.json.
	 */
	public function test_light_defaults_match_theme_json() {
		$this->assertSame( Dark_Palette::LIGHT, array_map( 'strtolower', $this->read_palette( 'theme.json' ) ) );
	}

	/**
	 * The theme's default palette becomes the designed one, in the palette's order.
	 */
	public function test_default_palette_takes_the_table() {
		$this->assertSame( Dark_Palette::DARK, Dark_Palette::generate( $this->read_palette( 'theme.json' ) ) );
	}

	/**
	 * Changed colors keep their hue at the contrast of their role.
	 *
	 * @dataProvider data_changed_colors
	 *
	 * @param string $slug     The role.
	 * @param string $light    The light color.
	 * @param string $expected The dark color.
	 */
	public function test_changed_color( $slug, $light, $expected ) {
		$dark = Dark_Palette::generate( [ $slug => $light ] + Dark_Palette::LIGHT )[ $slug ];

		$this->assert_near( $expected, $dark );
		$this->assertEqualsWithDelta( Status_Colors::lc( Dark_Palette::DARK[ $slug ], '#1e1e1e' ), Status_Colors::lc( $dark, '#1e1e1e' ), 1 );
	}

	/**
	 * Changed colors and their dark versions. The first is the prototype's.
	 *
	 * @return array[]
	 */
	public function data_changed_colors() {
		return [
			'red accent'      => [ 'accent', '#b3261e', '#ffa496' ],
			'green accent'    => [ 'accent', '#375844', '#a0c5ad' ],
			'black text'      => [ 'contrast', '#000000', '#ffffff' ],
			'three digit hex' => [ 'contrast', '#222', '#ffffff' ],
		];
	}

	/**
	 * A neutral base takes the default dark base, whatever its lightness.
	 */
	public function test_neutral_base_stays_neutral() {
		$this->assertSame( '#1e1e1e', Dark_Palette::generate( [ 'base' => '#f4f4f4' ] )['base'] );
	}

	/**
	 * A tinted base keeps a little of its hue at the dark base's lightness.
	 */
	public function test_tinted_base_keeps_a_hint_of_hue() {
		$dark = Dark_Palette::generate( [ 'base' => '#fff1c9' ] )['base'];
		$lab  = Button_States::to_oklab( $dark );

		$this->assertNotSame( '#1e1e1e', $dark );
		$this->assertEqualsWithDelta( Status_Colors::oklab_lightness( '#1e1e1e' ), $lab[0], 0.01 );
		$this->assertLessThan( 0.02, hypot( $lab[1], $lab[2] ) );
		$this->assertLessThan( 15, $this->hue_distance( '#fff1c9', $dark ) );
	}

	/**
	 * A surface APCA cannot measure is placed by lightness.
	 */
	public function test_surface_is_placed_by_lightness() {
		$dark = Dark_Palette::generate( [ 'base-2' => '#e4f0ff' ] + Dark_Palette::LIGHT )['base-2'];

		$this->assertEqualsWithDelta( Status_Colors::oklab_lightness( '#292929' ), Status_Colors::oklab_lightness( $dark ), 0.01 );
		$this->assertLessThan( 15, $this->hue_distance( '#e4f0ff', $dark ) );
	}

	/**
	 * An unknown slug stands out from the dark base as it did from the light one.
	 */
	public function test_unknown_slug_reverses_its_contrast() {
		$dark = Dark_Palette::generate( [ 'brand' => '#2e7d32' ] + Dark_Palette::LIGHT )['brand'];

		$this->assertEqualsWithDelta( Status_Colors::lc( '#2e7d32', '#ffffff' ), Status_Colors::lc( $dark, '#1e1e1e' ), 1 );
		$this->assertLessThan( 5, $this->hue_distance( '#2e7d32', $dark ) );
	}

	/**
	 * An unknown pale tint becomes a deep one.
	 */
	public function test_unknown_pale_slug_mirrors_its_lightness() {
		$dark = Dark_Palette::generate( [ 'highlight' => '#fff9e0' ] + Dark_Palette::LIGHT )['highlight'];
		$step = 1 - Status_Colors::oklab_lightness( '#fff9e0' );

		$this->assertEqualsWithDelta( Status_Colors::oklab_lightness( '#1e1e1e' ) + $step, Status_Colors::oklab_lightness( $dark ), 0.01 );
	}

	/**
	 * Values that are not hex colors come back untouched.
	 */
	public function test_other_values_pass_through() {
		$palette = [
			'accent' => 'oklch(0.5 0.2 20)',
			'clear'  => 'transparent',
		] + Dark_Palette::LIGHT;
		$dark    = Dark_Palette::generate( $palette );

		$this->assertSame( 'oklch(0.5 0.2 20)', $dark['accent'] );
		$this->assertSame( 'transparent', $dark['clear'] );
		$this->assertSame( array_keys( $palette ), array_keys( $dark ) );
	}

	/**
	 * Reference colors are used as they are, and a reference base is the one the rest is measured on.
	 */
	public function test_reference_wins() {
		$dark = Dark_Palette::generate(
			Dark_Palette::LIGHT,
			[
				'base'     => '#000000',
				'accent-2' => '#ABCDEF',
			]
		);

		$this->assertSame( '#000000', $dark['base'] );
		$this->assertSame( '#abcdef', $dark['accent-2'] );
	}

	/**
	 * Every palette the theme ships.
	 *
	 * @return array[]
	 */
	public function data_theme_palettes() {
		$files = [ 'default' => [ 'theme.json' ] ];
		foreach ( glob( dirname( __DIR__ ) . '/styles/*.json' ) as $file ) {
			$files[ basename( $file, '.json' ) ] = [ 'styles/' . basename( $file ) ];
		}

		return $files;
	}

	/**
	 * Text and accent read on the dark base in every style variation.
	 *
	 * @dataProvider data_theme_palettes
	 *
	 * @param string $file The theme.json file.
	 */
	public function test_text_roles_read_in_every_variation( $file ) {
		$dark = Dark_Palette::generate( $this->read_palette( $file ) );

		$this->assertTrue( Status_Colors::is_dark( $dark['base'] ) );
		foreach ( [ 'accent', 'contrast', 'contrast-2', 'contrast-3' ] as $slug ) {
			$this->assertGreaterThanOrEqual( 60, Status_Colors::lc( $dark[ $slug ], $dark['base'] ), "$slug $dark[$slug]" );
		}
	}
}
