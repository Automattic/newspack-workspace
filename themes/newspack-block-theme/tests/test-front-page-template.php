<?php
/**
 * Front page template tests.
 *
 * @package Newspack_Block_Theme
 */

/**
 * Tests the layout of the template that renders the site's front page.
 */
class Test_Front_Page_Template extends WP_UnitTestCase {
	/**
	 * Find the first block of a type in a list of blocks, at any depth.
	 *
	 * @param array  $blocks     Parsed blocks.
	 * @param string $block_name Block name.
	 * @return array|null The block, or null when there is none.
	 */
	private function find_block( $blocks, $block_name ) {
		foreach ( $blocks as $block ) {
			if ( $block_name === $block['blockName'] ) {
				return $block;
			}
			$found = $this->find_block( $block['innerBlocks'], $block_name );
			if ( $found ) {
				return $found;
			}
		}
		return null;
	}

	/**
	 * Read the front page template's blocks.
	 *
	 * @return array Parsed blocks.
	 */
	private function get_front_page_blocks() {
		return parse_blocks( file_get_contents( dirname( __DIR__ ) . '/templates/front-page.html' ) ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
	}

	/**
	 * The front page template wins over any template assigned to the page, so its own
	 * layout decides the homepage width. Unaligned blocks sit at the wide width, and full
	 * width blocks reach the edges through the root padding aware alignments rather than
	 * a viewport width margin, which overflows next to a classic scrollbar.
	 */
	public function test_front_page_content_is_wide_with_full_width_breakout() {
		$block = $this->find_block( $this->get_front_page_blocks(), 'core/post-content' );
		$this->assertNotNull( $block );
		$this->assertSame(
			[
				'align'  => 'full',
				'layout' => [
					'type'        => 'constrained',
					'contentSize' => 'var(--wp--style--global--wide-size)',
				],
			],
			$block['attrs']
		);
	}

	/**
	 * Post Content only gets the root padding that full width blocks break out of when
	 * its parent lays it out as a constrained, full width child.
	 */
	public function test_front_page_content_sits_in_a_constrained_main_group() {
		$main = null;
		foreach ( $this->get_front_page_blocks() as $block ) {
			if ( 'core/group' === $block['blockName'] && 'main' === ( $block['attrs']['tagName'] ?? null ) ) {
				$main = $block;
			}
		}
		$this->assertNotNull( $main );
		$this->assertSame( 'constrained', $main['attrs']['layout']['type'] ?? null );
		$this->assertSame( 'core/post-content', $main['innerBlocks'][0]['blockName'] ?? null );
	}
}
