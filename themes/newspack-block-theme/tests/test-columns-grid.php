<?php
/**
 * Columns grid tests.
 *
 * @package Newspack_Block_Theme
 */

use Newspack_Block_Theme\Columns_Grid;

/**
 * Tests the 12-column grid snapping for Columns blocks.
 */
class Test_Columns_Grid extends WP_UnitTestCase {
	/**
	 * The span cases shared with the editor's Jest test.
	 *
	 * @return array
	 */
	public function span_cases(): array {
		$cases = json_decode( file_get_contents( __DIR__ . '/fixtures/columns-grid-spans.json' ), true ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
		$data  = [];
		foreach ( $cases as $case ) {
			$data[ $case['name'] ] = [ $case['widths'], $case['spans'] ?? [] ];
		}
		return $data;
	}

	/**
	 * Spans match the shared cases.
	 *
	 * @dataProvider span_cases
	 *
	 * @param array $widths The column widths.
	 * @param array $spans  The expected spans, empty when off the grid.
	 */
	public function test_get_spans( array $widths, array $spans ) {
		$this->assertSame( $spans, Columns_Grid::get_spans( $widths ) );
	}

	/**
	 * Block markup for a Columns block with one column per width.
	 *
	 * @param array  $widths    Each column's width, null for none.
	 * @param string $class     Extra classes for the Columns wrapper.
	 * @param array  $contents  Inner markup per column index.
	 * @return string
	 */
	private function columns_markup( array $widths, string $class = '', array $contents = [] ): string {
		$columns = '';
		foreach ( $widths as $index => $width ) {
			$attrs    = null === $width ? '' : ' ' . wp_json_encode( [ 'width' => $width ] );
			$style    = null === $width ? '' : sprintf( ' style="flex-basis:%s"', $width );
			$content  = $contents[ $index ] ?? '<!-- wp:paragraph --><p>Column ' . $index . '</p><!-- /wp:paragraph -->';
			$columns .= sprintf( '<!-- wp:column%s --><div class="wp-block-column"%s>%s</div><!-- /wp:column -->', $attrs, $style, $content );
		}
		$attrs = '' === $class ? '' : ' ' . wp_json_encode( [ 'className' => $class ] );
		return sprintf( '<!-- wp:columns%s --><div class="wp-block-columns%s">%s</div><!-- /wp:columns -->', $attrs, '' === $class ? '' : ' ' . $class, $columns );
	}

	/**
	 * The classes on each element matching a selector class, in document order.
	 *
	 * @param string $html  Rendered markup.
	 * @param string $class The class to find elements by.
	 * @return array[] Each element's class list and depth.
	 */
	private function elements_with_class( string $html, string $class ): array {
		$processor = WP_HTML_Processor::create_fragment( $html );
		$found     = [];
		while ( $processor->next_tag() ) {
			if ( $processor->has_class( $class ) ) {
				$found[] = [
					'classes' => iterator_to_array( $processor->class_list() ),
					'depth'   => $processor->get_current_depth(),
				];
			}
		}
		return $found;
	}

	/**
	 * Span classes on each column of the first (outermost) Columns block.
	 *
	 * @param string $html Rendered markup.
	 * @return array
	 */
	private function outer_spans( string $html ): array {
		$columns = $this->elements_with_class( $html, 'wp-block-column' );
		$depth   = min( array_column( $columns, 'depth' ) );
		$spans   = [];
		foreach ( $columns as $column ) {
			if ( $depth !== $column['depth'] ) {
				continue;
			}
			$span = array_values( preg_grep( '/^newspack-grid-span-/', $column['classes'] ) );
			$spans[] = $span[0] ?? null;
		}
		return $spans;
	}

	/**
	 * Render filter cases: widths, expected outer span classes or null.
	 *
	 * @return array
	 */
	public function render_cases(): array {
		return [
			'33.33/66.66' => [ [ '33.33%', '66.66%' ], [ 4, 8 ] ],
			'25/50/25'    => [ [ '25%', '50%', '25%' ], [ 3, 6, 3 ] ],
			'15/70/15'    => [ [ '15%', '70%', '15%' ], [ 2, 8, 2 ] ],
			'72/28'       => [ [ '72%', '28%' ], [ 9, 3 ] ],
			'24/52/24'    => [ [ '24%', '52%', '24%' ], [ 3, 6, 3 ] ],
			'three equal' => [ [ null, null, null ], [ 4, 4, 4 ] ],
			'50% + auto'  => [ [ '50%', null, null ], [ 6, 3, 3 ] ],
			'px width'    => [ [ '300px', null ], null ],
			'40/40'       => [ [ '40%', '40%' ], null ],
			'five equal'  => [ [ null, null, null, null, null ], null ],
		];
	}

	/**
	 * The render filter adds the grid class and span classes, or leaves the
	 * markup untouched.
	 *
	 * @dataProvider render_cases
	 *
	 * @param array      $widths The column widths.
	 * @param array|null $spans  The expected spans, null when off the grid.
	 */
	public function test_render( array $widths, $spans ) {
		$markup = $this->columns_markup( $widths );
		$html   = do_blocks( $markup );
		$grid   = $this->elements_with_class( $html, 'wp-block-columns' );

		if ( null === $spans ) {
			$this->assertNotContains( 'is-newspack-grid', $grid[0]['classes'] );
			$this->assertStringNotContainsString( 'newspack-grid-span-', $html );
			return;
		}

		$this->assertContains( 'is-newspack-grid', $grid[0]['classes'] );
		$this->assertSame(
			array_map(
				function ( $span ) {
					return 'newspack-grid-span-' . $span;
				},
				$spans
			),
			$this->outer_spans( $html )
		);
	}

	/**
	 * Unchanged markup when the block is off the grid.
	 */
	public function test_render_leaves_markup_untouched_off_grid() {
		$content = '<div class="wp-block-columns"><div class="wp-block-column" style="flex-basis:300px"></div></div>';
		$block   = [
			'blockName'   => 'core/columns',
			'innerBlocks' => [
				[
					'blockName' => 'core/column',
					'attrs'     => [ 'width' => '300px' ],
				],
			],
		];
		$this->assertSame( $content, Columns_Grid::render_columns( $content, $block ) );
	}

	/**
	 * A non-Column child keeps the block off the grid.
	 */
	public function test_non_column_child_stays_off_grid() {
		$block = [
			'blockName'   => 'core/columns',
			'innerBlocks' => [
				[
					'blockName' => 'core/column',
					'attrs'     => [ 'width' => '50%' ],
				],
				[
					'blockName' => 'core/paragraph',
					'attrs'     => [],
				],
			],
		];
		$this->assertSame( [], Columns_Grid::get_block_spans( $block ) );
	}

	/**
	 * Each nested Columns block decides for itself, and an outer block's span
	 * classes only go on its own columns.
	 */
	public function test_nested_columns() {
		$inner_grid = $this->columns_markup( [ '72%', '28%' ], 'inner-grid' );
		$inner_flex = $this->columns_markup( [ '40%', '40%' ], 'inner-flex' );
		$outer      = $this->columns_markup( [ '66.66%', '33.33%' ], 'outer', [ 0 => $inner_grid . $inner_flex ] );
		$html       = do_blocks( $outer );

		$this->assertSame( [ 'newspack-grid-span-8', 'newspack-grid-span-4' ], $this->outer_spans( $html ) );

		$inner_grid_wrapper = $this->elements_with_class( $html, 'inner-grid' );
		$this->assertContains( 'is-newspack-grid', $inner_grid_wrapper[0]['classes'] );

		$inner_flex_wrapper = $this->elements_with_class( $html, 'inner-flex' );
		$this->assertNotContains( 'is-newspack-grid', $inner_flex_wrapper[0]['classes'] );

		$columns = $this->elements_with_class( $html, 'wp-block-column' );
		$spans   = array_map(
			function ( $column ) {
				$span = array_values( preg_grep( '/^newspack-grid-span-/', $column['classes'] ) );
				return $span[0] ?? null;
			},
			$columns
		);
		$this->assertSame(
			[ 'newspack-grid-span-8', 'newspack-grid-span-9', 'newspack-grid-span-3', null, null, 'newspack-grid-span-4' ],
			$spans
		);
	}

	/**
	 * An off-grid outer block still lets a nested block snap.
	 */
	public function test_nested_grid_inside_off_grid_columns() {
		$inner = $this->columns_markup( [ '50%', '50%' ], 'inner' );
		$outer = $this->columns_markup( [ '400px', null ], 'outer', [ 1 => $inner ] );
		$html  = do_blocks( $outer );

		$outer_wrapper = $this->elements_with_class( $html, 'outer' );
		$this->assertNotContains( 'is-newspack-grid', $outer_wrapper[0]['classes'] );

		$inner_wrapper = $this->elements_with_class( $html, 'inner' );
		$this->assertContains( 'is-newspack-grid', $inner_wrapper[0]['classes'] );
		$this->assertSame( 2, substr_count( $html, 'newspack-grid-span-6' ) );
	}
}
