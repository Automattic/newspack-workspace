<?php
/**
 * News page pattern tests.
 *
 * @package Newspack_Block_Theme
 */

use Newspack_Block_Theme\Patterns;

/**
 * Tests the full-page patterns that list a newsroom's own stories.
 */
class Test_News_Page_Patterns extends WP_UnitTestCase {
	const LOOP = 'newspack-blocks/content-loop';

	/**
	 * Each pattern, with the number of stories each of its lists shows.
	 *
	 * @return array[] Test arguments, keyed by file name.
	 */
	public function news_patterns() {
		return [
			'beat'       => [ 'beat', [ 1, 10 ] ],
			'front-page' => [ 'front-page', [ 1, 4, 1, 2, 3, 2, 2 ] ],
			'long-reads' => [ 'long-reads', [ 1, 2, 1, 4 ] ],
		];
	}

	/**
	 * All blocks of a pattern, inner blocks included.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return array[] Flat list of blocks.
	 */
	private function flatten( $blocks ) {
		$flat = [];
		foreach ( $blocks as $block ) {
			if ( $block['blockName'] ) {
				$flat = array_merge( $flat, [ $block ], $this->flatten( $block['innerBlocks'] ) );
			}
		}
		return $flat;
	}

	/**
	 * Parses a pattern file.
	 *
	 * @param string $name File name, without the extension.
	 * @return array[] Parsed blocks.
	 */
	private function get_blocks( $name ) {
		ob_start();
		require dirname( __DIR__ ) . '/patterns/pages/' . $name . '.php';
		return parse_blocks( ob_get_clean() );
	}

	/**
	 * The lists show the stories they promise, never repeat one, and say in List View what to choose.
	 *
	 * @dataProvider news_patterns
	 *
	 * @param string $name  File name, without the extension.
	 * @param int[]  $posts Stories per list.
	 */
	public function test_lists_never_repeat_a_story( $name, $posts ) {
		$loops = array_values( wp_list_filter( $this->flatten( $this->get_blocks( $name ) ), [ 'blockName' => self::LOOP ] ) );

		$this->assertSame( $posts, array_column( array_column( $loops, 'attrs' ), 'postsToShow' ) );
		foreach ( $loops as $loop ) {
			$this->assertNotFalse( $loop['attrs']['deduplicate'] ?? true );
			$this->assertNotEmpty( $loop['attrs']['metadata']['name'] ?? '' );
		}
	}

	/**
	 * A heading that names a list is part of that list, so both go when the list has no stories.
	 *
	 * @dataProvider news_patterns
	 *
	 * @param string $name File name, without the extension.
	 */
	public function test_section_headings_go_with_their_list( $name ) {
		$loops = wp_list_filter( $this->flatten( $this->get_blocks( $name ) ), [ 'blockName' => self::LOOP ] );
		foreach ( $loops as $loop ) {
			$has_heading  = in_array( 'core/heading', array_column( $loop['innerBlocks'], 'blockName' ), true );
			$title_levels = array_map(
				fn( $block ) => $block['attrs']['level'] ?? 2,
				wp_list_filter( $this->flatten( $loop['innerBlocks'] ), [ 'blockName' => 'core/post-title' ] )
			);
			$this->assertSame( [ $has_heading ? 3 : 2 ], array_values( array_unique( $title_levels ) ), $loop['attrs']['metadata']['name'] );
		}
	}

	/**
	 * The patterns use the site's own type and existing block styles, and need no CSS.
	 *
	 * @dataProvider news_patterns
	 *
	 * @param string $name File name, without the extension.
	 */
	public function test_uses_the_sites_own_type_and_styles( $name ) {
		foreach ( $this->flatten( $this->get_blocks( $name ) ) as $block ) {
			$this->assertArrayNotHasKey( 'typography', $block['attrs']['style'] ?? [], $block['blockName'] );
			$this->assertArrayNotHasKey( 'css', $block['attrs']['style'] ?? [], $block['blockName'] );
			foreach ( array_filter( explode( ' ', $block['attrs']['className'] ?? '' ) ) as $class ) {
				$this->assertStringStartsWith( 'is-style-', $class, $block['blockName'] );
			}
		}
	}

	/**
	 * Every pattern is hidden when Content Loop is missing.
	 *
	 * @dataProvider news_patterns
	 *
	 * @param string $name File name, without the extension.
	 */
	public function test_depends_on_content_loop( $name ) {
		$this->assertSame( self::LOOP, Patterns::PAGE_PATTERN_BLOCKS[ 'newspack-block-theme/page-' . $name ] ?? '' );
	}

	/**
	 * A pattern has several outer blocks. WordPress locks an inserted pattern with a single one
	 * to its content, which hides the settings of its lists behind Edit pattern.
	 *
	 * @dataProvider news_patterns
	 *
	 * @param string $name File name, without the extension.
	 */
	public function test_has_several_outer_blocks( $name ) {
		$this->assertGreaterThan( 1, count( array_filter( array_column( $this->get_blocks( $name ), 'blockName' ) ) ) );
	}

	/**
	 * The tip button prints nothing until the publisher gives it a label.
	 */
	public function test_tip_button_is_hidden_until_it_is_filled_in() {
		$buttons = array_values( wp_list_filter( $this->flatten( $this->get_blocks( 'beat' ) ), [ 'blockName' => 'core/button' ] ) );

		$this->assertNotEmpty( $buttons[0]['attrs']['placeholder'] );
		$this->assertSame( '', trim( render_block( $buttons[0] ) ) );
	}
}
