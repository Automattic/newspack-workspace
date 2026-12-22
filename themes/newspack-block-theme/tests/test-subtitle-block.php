<?php
/**
 * Article Subtitle block tests.
 *
 * @package Newspack_Block_Theme
 */

/**
 * Tests the Article Subtitle block.
 */
class Test_Subtitle_Block extends WP_UnitTestCase {
	const BLOCK_NAME = 'newspack-block-theme/article-subtitle';

	/**
	 * Reset the screen and the script queue.
	 */
	public function tear_down() {
		unset( $GLOBALS['current_screen'], $GLOBALS['wp_scripts'], $GLOBALS['wp_styles'] );
		parent::tear_down();
	}

	/**
	 * The script that registers the block loads outside the Site Editor too.
	 */
	public function test_block_script_is_enqueued() {
		$handles = WP_Block_Type_Registry::get_instance()->get_registered( self::BLOCK_NAME )->editor_script_handles;
		$this->assertNotEmpty( $handles );

		// An unbuilt checkout has no dist/, so the theme registers no script there.
		if ( ! wp_script_is( $handles[0], 'registered' ) ) {
			wp_register_script( $handles[0], 'https://example.com/editor.js', [], '1', true );
		}

		set_current_screen( 'page' );
		get_current_screen()->is_block_editor( true );
		wp_enqueue_registered_block_scripts_and_styles();

		$this->assertTrue( wp_script_is( $handles[0], 'enqueued' ) );
	}

	/**
	 * Posts have the "Rename subtitle" action and its script module, and pages don't.
	 */
	public function test_rename_subtitle_action_is_for_posts() {
		if ( ! function_exists( 'wp_get_registered_entity_actions' ) ) {
			$this->markTestSkipped( 'This WordPress version has no entity actions.' );
		}

		$actions = array_column( wp_get_registered_entity_actions( 'postType', 'post' ), null, 'id' );
		$this->assertArrayHasKey( 'newspack-rename-subtitle', $actions );
		$this->assertSame( 'Rename subtitle', $actions['newspack-rename-subtitle']['label'] );
		$this->assertContains(
			[
				'id'      => 'newspack-block-theme/subtitle-actions',
				'actions' => [ 'newspack-rename-subtitle' ],
			],
			wp_get_registered_entity_action_modules( 'postType', 'post' )
		);

		$this->assertNotContains( 'newspack-rename-subtitle', array_column( wp_get_registered_entity_actions( 'postType', 'page' ), 'id' ) );
	}

	/**
	 * Render the block for a post.
	 *
	 * @param array $attributes Block attributes.
	 * @param mixed $subtitle   The stored subtitle.
	 * @return string Block markup.
	 */
	private function render_subtitle( $attributes, $subtitle = 'A subtitle' ) {
		$post_id = self::factory()->post->create( [ 'meta_input' => [ 'newspack_post_subtitle' => $subtitle ] ] );
		$this->go_to( get_permalink( $post_id ) );
		the_post();
		return render_block(
			[
				'blockName'    => self::BLOCK_NAME,
				'attrs'        => $attributes,
				'innerBlocks'  => [],
				'innerHTML'    => '',
				'innerContent' => [],
			]
		);
	}

	/**
	 * Style settings, each with what it prints on the block.
	 *
	 * @return array[]
	 */
	public function data_style_settings() {
		$typography = function ( $styles ) {
			return [ 'style' => [ 'typography' => $styles ] ];
		};
		return [
			'centered text'      => [ $typography( [ 'textAlign' => 'center' ] ), 'has-text-align-center' ],
			'right-aligned text' => [ $typography( [ 'textAlign' => 'right' ] ), 'has-text-align-right' ],
			'width'              => [ [ 'align' => 'wide' ], 'alignwide' ],
			'anchor'             => [ [ 'anchor' => 'subtitle' ], 'id="subtitle"' ],
			'background image'   => [ [ 'style' => [ 'background' => [ 'backgroundImage' => [ 'url' => 'https://example.com/image.png' ] ] ] ], 'https://example.com/image.png' ],
			'gradient on text'   => [ [ 'style' => [ 'background' => [ 'backgroundClip' => 'text' ] ] ], 'background-clip:text' ],
			'border'             => [ [ 'style' => [ 'border' => [ 'width' => '3px' ] ] ], 'border-width:3px' ],
			'shadow'             => [ [ 'style' => [ 'shadow' => 'var:preset|shadow|elevation-2' ] ], 'box-shadow:var(--wp--preset--shadow--elevation-2)' ],
			'minimum height'     => [ [ 'style' => [ 'dimensions' => [ 'minHeight' => '90px' ] ] ], 'min-height:90px' ],
			'minimum width'      => [ [ 'style' => [ 'dimensions' => [ 'minWidth' => '90px' ] ] ], 'min-width:90px' ],
			'font family'        => [ [ 'fontFamily' => 'jost' ], 'has-jost-font-family' ],
			'font weight'        => [ $typography( [ 'fontWeight' => '800' ] ), 'font-weight:800' ],
			'font style'         => [ $typography( [ 'fontStyle' => 'italic' ] ), 'font-style:italic' ],
			'letter spacing'     => [ $typography( [ 'letterSpacing' => '5px' ] ), 'letter-spacing:5px' ],
			'letter case'        => [ $typography( [ 'textTransform' => 'uppercase' ] ), 'text-transform:uppercase' ],
			'decoration'         => [ $typography( [ 'textDecoration' => 'underline' ] ), 'text-decoration:underline' ],
			'orientation'        => [ $typography( [ 'writingMode' => 'vertical-rl' ] ), 'writing-mode:vertical-rl' ],
			'columns'            => [ $typography( [ 'textColumns' => '2' ] ), 'column-count:2' ],
			'line indent'        => [ $typography( [ 'textIndent' => '50px' ] ), 'text-indent:50px' ],
			'text shadow'        => [ $typography( [ 'textShadow' => 'var:preset|text-shadow|subtle' ] ), 'text-shadow' ],
		];
	}

	/**
	 * Each style setting reaches the block's markup.
	 *
	 * @dataProvider data_style_settings
	 *
	 * @param array  $attributes Block attributes.
	 * @param string $expected   Expected in the opening tag.
	 */
	public function test_style_settings_reach_the_markup( $attributes, $expected ) {
		$opening_tag = strtok( $this->render_subtitle( $attributes ), '>' );
		$this->assertStringContainsString( $expected, $opening_tag );
	}

	/**
	 * A block saved without settings keeps its markup.
	 */
	public function test_block_without_settings_is_unstyled() {
		$this->assertSame( '<p class="wp-block-newspack-block-theme-article-subtitle">A subtitle</p>', $this->render_subtitle( [] ) );
	}

	/**
	 * Subtitles with nothing to show.
	 *
	 * @return array[]
	 */
	public function data_empty_subtitles() {
		return [
			'no text'            => [ '' ],
			'spaces and newline' => [ " \n " ],
			'non-breaking space' => [ "\u{00A0}" ],
			'not a string'       => [ [ 'A subtitle' ] ],
		];
	}

	/**
	 * An empty subtitle prints nothing, so its styles leave no empty box or gap.
	 *
	 * @dataProvider data_empty_subtitles
	 *
	 * @param mixed $subtitle The stored subtitle.
	 */
	public function test_empty_subtitle_prints_nothing( $subtitle ) {
		$this->assertSame( '', $this->render_subtitle( [ 'backgroundColor' => 'accent' ], $subtitle ) );
	}
}
