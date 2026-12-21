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
	 * The front page template wins over any template assigned to the page, so its own
	 * layout decides the homepage width. A constrained layout would hold every block the
	 * homepage layouts leave unaligned to the content width.
	 */
	public function test_front_page_content_is_wide() {
		$markup = file_get_contents( dirname( __DIR__ ) . '/templates/front-page.html' ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
		$block  = $this->find_block( parse_blocks( $markup ), 'core/post-content' );
		$this->assertNotNull( $block );
		$this->assertSame( 'wide', $block['attrs']['align'] ?? null );
		$this->assertNotSame( 'constrained', $block['attrs']['layout']['type'] ?? null );
	}
}
