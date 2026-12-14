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
			$data[ $case['name'] ] = [ $case['widths'], $case['visibility'] ?? [], $case['spans'] ?? [] ];
		}
		return $data;
	}

	/**
	 * Spans match the cases shared with the editor.
	 *
	 * @dataProvider span_cases
	 *
	 * @param array $widths     The column widths.
	 * @param array $visibility Each column's blockVisibility, null when unset.
	 * @param array $spans      The expected spans, empty when off the grid.
	 */
	public function test_spans_match_the_shared_cases( array $widths, array $visibility, array $spans ) {
		$inner_blocks = [];
		foreach ( $widths as $index => $width ) {
			$attrs = [ 'width' => $width ];
			if ( null !== ( $visibility[ $index ] ?? null ) ) {
				$attrs['metadata'] = [ 'blockVisibility' => $visibility[ $index ] ];
			}
			$inner_blocks[] = [
				'blockName' => 'core/column',
				'attrs'     => $attrs,
			];
		}
		$this->assertSame( $spans, Columns_Grid::get_block_spans( [ 'innerBlocks' => $inner_blocks ] ) );
	}

	/**
	 * Block markup for a Columns block with one column per width.
	 *
	 * @param array  $widths     Each column's width, null for none.
	 * @param string $class      Extra classes for the Columns wrapper.
	 * @param array  $contents   Inner markup per column index.
	 * @param array  $visibility blockVisibility per column index.
	 * @return string
	 */
	private function columns_markup( array $widths, string $class = '', array $contents = [], array $visibility = [] ): string {
		$columns = '';
		foreach ( $widths as $index => $width ) {
			$attrs = null === $width ? [] : [ 'width' => $width ];
			if ( isset( $visibility[ $index ] ) ) {
				$attrs['metadata'] = [ 'blockVisibility' => $visibility[ $index ] ];
			}
			$attrs    = empty( $attrs ) ? '' : ' ' . wp_json_encode( $attrs );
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
	 * Render cases the render path decides: widths and expected outer span
	 * classes.
	 *
	 * @return array
	 */
	public function on_grid_render_cases(): array {
		return [
			'72/28'       => [ [ '72%', '28%' ], [ 9, 3 ] ],
			'three equal' => [ [ null, null, null ], [ 4, 4, 4 ] ],
		];
	}

	/**
	 * Columns that fit the grid get the grid class on the wrapper and a span
	 * class on each of their own columns.
	 *
	 * @dataProvider on_grid_render_cases
	 *
	 * @param array $widths The column widths.
	 * @param array $spans  The expected spans.
	 */
	public function test_render_adds_grid_and_span_classes_when_columns_fit( array $widths, array $spans ) {
		$html = do_blocks( $this->columns_markup( $widths ) );
		$grid = $this->elements_with_class( $html, 'wp-block-columns' );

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
	 * Render cases that stay off the grid: markup and the same markup rendered
	 * with the grid filters removed.
	 *
	 * @return array
	 */
	public function off_grid_render_cases(): array {
		return [
			'px width'             => [ [ '300px', null ], [] ],
			'hidden middle column' => [ [ '25%', '50%', '25%' ], [ 1 => false ] ],
		];
	}

	/**
	 * Columns that do not fit the grid render exactly as they would without
	 * the grid filters.
	 *
	 * @dataProvider off_grid_render_cases
	 *
	 * @param array $widths     The column widths.
	 * @param array $visibility blockVisibility per column index.
	 */
	public function test_render_leaves_markup_untouched_off_grid( array $widths, array $visibility ) {
		$markup = $this->columns_markup( $widths, '', [], $visibility );
		$html   = do_blocks( $markup );

		remove_filter( 'render_block_data', [ Columns_Grid::class, 'mark_columns' ] );
		remove_filter( 'render_block_core/columns', [ Columns_Grid::class, 'render_columns' ], 10 );
		remove_filter( 'render_block_core/column', [ Columns_Grid::class, 'render_column' ], 10 );
		$untouched = do_blocks( $markup );
		Columns_Grid::init();

		$this->assertSame( $untouched, $html );
		$this->assertStringNotContainsString( 'is-newspack-grid', $html );
		$this->assertStringNotContainsString( 'newspack-grid-span-', $html );
	}

	/**
	 * The span reaches each column's own render through the parsed block, and
	 * a span saved in the content is ignored.
	 */
	public function test_span_reaches_the_column_render() {
		$seen = [];
		$spy  = function ( $content, $block ) use ( &$seen ) {
			$seen[] = $block['attrs']['newspackGridSpan'] ?? null;
			return $content;
		};
		add_filter( 'render_block_core/column', $spy, 5, 2 );
		$markup = $this->columns_markup( [ '72%', '28%' ] );
		do_blocks( $markup );

		$forged = str_replace(
			[ '<!-- wp:columns -->', '<!-- wp:column {"width":"72%"}' ],
			[ '<!-- wp:columns {"newspackGrid":true} -->', '<!-- wp:column {"width":"72%","newspackGridSpan":1}' ],
			$this->columns_markup( [ '72%', '28px' ] )
		);
		$html   = do_blocks( $forged );
		remove_filter( 'render_block_core/column', $spy, 5 );

		$this->assertSame( [ 9, 3, null, null ], $seen );
		$this->assertStringNotContainsString( 'newspack-grid-span-', $html );
		$this->assertStringNotContainsString( 'is-newspack-grid', $html );
	}

	/**
	 * A site can opt out of snapping, and the block renders as flex.
	 */
	public function test_spans_filter_can_keep_columns_on_flex() {
		$markup = $this->columns_markup( [ '33.33%', '66.66%' ] );

		add_filter( 'newspack_block_theme_columns_grid_spans', '__return_empty_array' );
		$html = do_blocks( $markup );
		remove_filter( 'newspack_block_theme_columns_grid_spans', '__return_empty_array' );

		$this->assertStringNotContainsString( 'is-newspack-grid', $html );
		$this->assertStringNotContainsString( 'newspack-grid-span-', $html );
		$this->assertStringContainsString( 'newspack-grid-span-4', do_blocks( $markup ) );
	}

	/**
	 * A non-Column child keeps the block off the grid.
	 */
	public function test_non_column_child_stays_off_grid() {
		$block = [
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
	public function test_nested_columns_each_tag_only_their_own_columns() {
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
	 * A grid block inside an off-grid block still snaps from its own render.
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
