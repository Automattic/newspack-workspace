<?php
/**
 * Tests saving a block theme's palettes from Theme and Brand.
 *
 * @package Newspack\Tests
 */

use Newspack\Setup_Wizard;

/**
 * Test the palette save.
 *
 * @group dark-mode
 */
class Newspack_Test_Block_Theme_Palette extends WP_UnitTestCase {

	/**
	 * The theme's palette in these tests.
	 */
	const THEME_PALETTE = [
		[
			'slug'  => 'base',
			'name'  => 'Base',
			'color' => '#ffffff',
		],
		[
			'slug'  => 'accent',
			'name'  => 'Accent',
			'color' => '#003DA5',
		],
	];

	/**
	 * Give the theme a palette, and sign in as someone who can change it.
	 */
	public function set_up(): void {
		parent::set_up();
		add_filter(
			'wp_theme_json_data_theme',
			fn( $data ) => $data->update_with(
				[
					'version'  => WP_Theme_JSON::LATEST_SCHEMA,
					'settings' => [ 'color' => [ 'palette' => self::THEME_PALETTE ] ],
				]
			)
		);
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		wp_clean_theme_json_cache();
	}

	/**
	 * Reset what the tests changed.
	 */
	public function tear_down(): void {
		remove_all_filters( 'wp_theme_json_data_theme' );
		wp_clean_theme_json_cache();
		parent::tear_down();
	}

	/**
	 * The user global styles, as stored.
	 *
	 * @return array
	 */
	private function stored(): array {
		$post = WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme() );

		return json_decode( $post['post_content'] ?? '{}', true );
	}

	/**
	 * Store user global styles, as the Site Editor would.
	 *
	 * @param array $data The global styles.
	 */
	private function store( array $data ): void {
		$post = WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), true );
		wp_update_post(
			wp_slash(
				[
					'ID'           => $post['ID'],
					'post_content' => wp_json_encode( $data + [ 'isGlobalStylesUserThemeJSON' => true ] ),
				]
			)
		);
		wp_clean_theme_json_cache();
	}

	/**
	 * A palette from someone who cannot change the site's colors is refused before anything is saved.
	 */
	public function test_palette_without_the_capability_saves_nothing(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'theme_mods', [ 'header_color_hex' => '#123456' ] );
		$request->set_param( 'palette', [ 'light' => [ 'accent' => '#b3261e' ] ] );

		$result = ( new Setup_Wizard() )->api_update_theme_with_mods( $request );

		$this->assertWPError( $result );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertFalse( get_theme_mod( 'header_color_hex' ) );
	}

	/**
	 * A changed light color and a dark pick land where Styles keeps them, next to everything else.
	 */
	public function test_saves_beside_other_styles(): void {
		$this->store(
			[
				'version'  => WP_Theme_JSON::LATEST_SCHEMA,
				'settings' => [ 'custom' => [ 'spacing' => [ 'gutter' => '2rem' ] ] ],
				'styles'   => [ 'typography' => [ 'fontFamily' => 'var(--wp--preset--font-family--inter)' ] ],
			]
		);

		$this->assertTrue(
			Setup_Wizard::update_block_theme_palette(
				[
					'light' => [
						'base'   => '#ffffff',
						'accent' => '#b3261e',
					],
					'dark'  => [
						'base'    => '#101010',
						'missing' => '#222222',
						'accent'  => 'red; }',
					],
				]
			)
		);

		$data = $this->stored();
		$this->assertSame( [ 'gutter' => '2rem' ], $data['settings']['custom']['spacing'] );
		$this->assertSame( [ 'base' => '#101010' ], $data['settings']['custom']['newspackDarkPalette'] );
		$this->assertSame( 'var(--wp--preset--font-family--inter)', $data['styles']['typography']['fontFamily'] );
		$this->assertSame( [ '#ffffff', '#b3261e' ], array_column( $data['settings']['color']['palette']['theme'], 'color' ) );
		$this->assertSame( [ 'Base', 'Accent' ], array_column( $data['settings']['color']['palette']['theme'], 'name' ) );

		$palette = array_column( wp_get_global_settings( [ 'color', 'palette', 'theme' ] ), 'color', 'slug' );
		$this->assertSame( '#b3261e', $palette['accent'] );
	}

	/**
	 * Going back to the theme's colors, with no dark picks, leaves nothing behind but the rest.
	 */
	public function test_reset_removes_the_palette(): void {
		$this->store(
			[
				'version'  => WP_Theme_JSON::LATEST_SCHEMA,
				'settings' => [
					'color'  => [
						'palette' => [
							'theme' => [
								[
									'slug'  => 'base',
									'name'  => 'Base',
									'color' => '#ffffff',
								],
								[
									'slug'  => 'accent',
									'name'  => 'Accent',
									'color' => '#b3261e',
								],
							],
						],
					],
					'custom' => [ 'newspackDarkPalette' => [ 'base' => '#101010' ] ],
				],
				'styles'   => [ 'color' => [ 'text' => 'var:preset|color|accent' ] ],
			]
		);

		$this->assertTrue(
			Setup_Wizard::update_block_theme_palette(
				[
					'light' => [ 'accent' => '#003da5' ],
					'dark'  => [],
				]
			)
		);

		$data = $this->stored();
		$this->assertArrayNotHasKey( 'settings', $data );
		$this->assertSame( 'var:preset|color|accent', $data['styles']['color']['text'] );
	}

	/**
	 * A color the site added in Styles is changed where it is stored, and the theme's are left alone.
	 */
	public function test_changes_a_custom_color_in_place(): void {
		$custom = [
			[
				'slug'  => 'river',
				'name'  => 'River',
				'color' => '#0a7cff',
			],
		];
		$this->store(
			[
				'version'  => WP_Theme_JSON::LATEST_SCHEMA,
				'settings' => [ 'color' => [ 'palette' => [ 'custom' => $custom ] ] ],
			]
		);

		Setup_Wizard::update_block_theme_palette( [ 'light' => [ 'river' => '#abcdef' ] ] );

		$palette = $this->stored()['settings']['color']['palette'];
		$this->assertArrayNotHasKey( 'theme', $palette );
		$this->assertSame( '#abcdef', $palette['custom'][0]['color'] );
	}
}
