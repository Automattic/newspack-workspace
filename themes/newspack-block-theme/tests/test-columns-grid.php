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
	 * The class list, inline style and depth of each element with a class,
	 * in document order.
	 *
	 * @param string $html  Rendered markup.
	 * @param string $class The class to find elements by.
	 * @return array[] Each element's class list, style and depth.
	 */
	private function elements_with_class( string $html, string $class ): array {
		$processor = WP_HTML_Processor::create_fragment( $html );
		$found     = [];
		while ( $processor->next_tag() ) {
			if ( $processor->has_class( $class ) ) {
				$style   = $processor->get_attribute( 'style' );
				$found[] = [
					'classes' => iterator_to_array( $processor->class_list() ),
					'style'   => is_string( $style ) ? $style : null,
					'depth'   => $processor->get_current_depth(),
				];
			}
		}
		return $found;
	}

	/**
	 * The grid span in an element's inline style, or null without one.
	 *
	 * @param array $element An element from elements_with_class().
	 * @return int|null
	 */
	private function span_of( array $element ) {
		return preg_match( '/grid-column:span (\d+)/', (string) $element['style'], $matches ) ? (int) $matches[1] : null;
	}

	/**
	 * Inline spans on each column of the first (outermost) Columns block.
	 *
	 * @param string $html Rendered markup.
	 * @return array
	 */
	private function outer_spans( string $html ): array {
		$columns = $this->elements_with_class( $html, 'wp-block-column' );
		$depth   = min( array_column( $columns, 'depth' ) );
		$spans   = [];
		foreach ( $columns as $column ) {
			if ( $depth === $column['depth'] ) {
				$spans[] = $this->span_of( $column );
			}
		}
		return $spans;
	}

	/**
	 * Render markup without the grid filters.
	 *
	 * @param string $markup Block markup.
	 * @return string
	 */
	private function render_untouched( string $markup ): string {
		remove_filter( 'render_block_data', [ Columns_Grid::class, 'mark_columns' ] );
		remove_filter( 'render_block_core/column', [ Columns_Grid::class, 'render_column' ], 10 );
		$html = do_blocks( $markup );
		add_filter( 'render_block_data', [ Columns_Grid::class, 'mark_columns' ] );
		add_filter( 'render_block_core/column', [ Columns_Grid::class, 'render_column' ], 10, 2 );
		return $html;
	}

	/**
	 * Render cases the render path decides: widths, expected outer spans and
	 * expected column styles.
	 *
	 * @return array
	 */
	public function on_grid_render_cases(): array {
		return [
			'72/28'       => [ [ '72%', '28%' ], [ 9, 3 ], [ 'flex-basis:72%;grid-column:span 9', 'flex-basis:28%;grid-column:span 3' ] ],
			'three equal' => [ [ null, null, null ], [ 4, 4, 4 ], [ 'grid-column:span 4', 'grid-column:span 4', 'grid-column:span 4' ] ],
		];
	}

	/**
	 * Columns that fit the grid get their span in each column's inline style,
	 * after any style already there, and no classes anywhere.
	 *
	 * @dataProvider on_grid_render_cases
	 *
	 * @param array $widths The column widths.
	 * @param array $spans  The expected spans.
	 * @param array $styles The expected column styles.
	 */
	public function test_render_adds_inline_span_when_columns_fit( array $widths, array $spans, array $styles ) {
		$markup    = $this->columns_markup( $widths );
		$html      = do_blocks( $markup );
		$untouched = $this->render_untouched( $markup );

		$this->assertSame( $spans, $this->outer_spans( $html ) );
		$this->assertSame( $styles, array_column( $this->elements_with_class( $html, 'wp-block-column' ), 'style' ) );
		$this->assertSame( $this->elements_with_class( $untouched, 'wp-block-columns' ), $this->elements_with_class( $html, 'wp-block-columns' ) );
		$this->assertSame(
			array_column( $this->elements_with_class( $untouched, 'wp-block-column' ), 'classes' ),
			array_column( $this->elements_with_class( $html, 'wp-block-column' ), 'classes' )
		);
	}

	/**
	 * A trailing semicolon in a column's style is not doubled.
	 */
	public function test_render_joins_an_existing_style_once() {
		$markup = str_replace( 'style="flex-basis:50%"', 'style="flex-basis:50%; "', $this->columns_markup( [ '50%', '50%' ] ) );
		$html   = do_blocks( $markup );

		$this->assertSame(
			[ 'flex-basis:50%;grid-column:span 6', 'flex-basis:50%;grid-column:span 6' ],
			array_column( $this->elements_with_class( $html, 'wp-block-column' ), 'style' )
		);
	}

	/**
	 * Render cases that stay off the grid.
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

		$this->assertSame( $this->render_untouched( $markup ), $html );
		$this->assertStringNotContainsString( 'grid-column', $html );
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
			'<!-- wp:column {"width":"72%"}',
			'<!-- wp:column {"width":"72%","newspackGridSpan":1}',
			$this->columns_markup( [ '72%', '28px' ] )
		);
		$html   = do_blocks( $forged );
		remove_filter( 'render_block_core/column', $spy, 5 );

		$this->assertSame( [ 9, 3, null, null ], $seen );
		$this->assertStringNotContainsString( 'grid-column', $html );
	}

	/**
	 * Emptying the spans filter keeps that Columns block on flex.
	 */
	public function test_spans_filter_can_keep_columns_on_flex() {
		$markup = $this->columns_markup( [ '33.33%', '66.66%' ] );

		add_filter( 'newspack_block_theme_columns_grid_spans', '__return_empty_array' );
		$html = do_blocks( $markup );
		remove_filter( 'newspack_block_theme_columns_grid_spans', '__return_empty_array' );

		$this->assertStringNotContainsString( 'grid-column', $html );
		$this->assertSame( [ 4, 8 ], $this->outer_spans( do_blocks( $markup ) ) );
	}

	/**
	 * Snapping is on unless the constant turns it off.
	 */
	public function test_snapping_is_enabled_by_default() {
		if ( defined( 'NEWSPACK_BLOCK_THEME_GRID_SNAP' ) ) {
			$this->markTestSkipped( 'NEWSPACK_BLOCK_THEME_GRID_SNAP is already defined.' );
		}
		$this->assertTrue( Columns_Grid::is_enabled() );
	}

	/**
	 * Defining the constant as false turns snapping off.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_constant_switches_snapping_off() {
		define( 'NEWSPACK_BLOCK_THEME_GRID_SNAP', false );

		$html = do_blocks( $this->columns_markup( [ '72%', '28%' ] ) );

		$this->assertFalse( Columns_Grid::is_enabled() );
		$this->assertStringNotContainsString( 'grid-column', $html );
	}

	/**
	 * With snapping off, no Columns block gets spans, a forged span is still
	 * dropped, and the spans filter is not consulted.
	 */
	public function test_switched_off_renders_untouched() {
		$markup  = $this->columns_markup( [ '72%', '28%' ] );
		$forged  = str_replace( '<!-- wp:column {"width":"72%"}', '<!-- wp:column {"width":"72%","newspackGridSpan":9}', $markup );
		$queried = 0;
		$count   = function ( $spans ) use ( &$queried ) {
			++$queried;
			return $spans;
		};

		add_filter( 'newspack_block_theme_columns_grid_enabled', '__return_false' );
		add_filter( 'newspack_block_theme_columns_grid_spans', $count );
		$html        = do_blocks( $markup );
		$forged_html = do_blocks( $forged );
		$enabled     = Columns_Grid::is_enabled();
		remove_filter( 'newspack_block_theme_columns_grid_spans', $count );
		remove_filter( 'newspack_block_theme_columns_grid_enabled', '__return_false' );

		$this->assertFalse( $enabled );
		$this->assertSame( 0, $queried );
		$this->assertSame( $this->render_untouched( $markup ), $html );
		$this->assertStringNotContainsString( 'grid-column', $forged_html );
	}

	/**
	 * With snapping off, the editor script is told not to snap.
	 */
	public function test_switched_off_flags_the_editor_script() {
		wp_register_script( 'editor-script', 'https://example.org/editor.js', [], '1', true );
		wp_enqueue_script( 'editor-script' );

		Columns_Grid::disable_in_editor();
		$on = wp_scripts()->get_inline_script_data( 'editor-script', 'before' );

		add_filter( 'newspack_block_theme_columns_grid_enabled', '__return_false' );
		Columns_Grid::disable_in_editor();
		remove_filter( 'newspack_block_theme_columns_grid_enabled', '__return_false' );
		$off = wp_scripts()->get_inline_script_data( 'editor-script', 'before' );

		wp_dequeue_script( 'editor-script' );
		wp_deregister_script( 'editor-script' );

		$this->assertSame( '', $on );
		$this->assertStringContainsString( 'window.newspackBlockThemeColumnsGrid = { enabled: false };', $off );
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
	 * Each nested Columns block decides for itself, and an outer block's spans
	 * only go on its own columns.
	 */
	public function test_nested_columns_each_set_only_their_own_columns() {
		$inner_grid = $this->columns_markup( [ '72%', '28%' ], 'inner-grid' );
		$inner_flex = $this->columns_markup( [ '40%', '40%' ], 'inner-flex' );
		$outer      = $this->columns_markup( [ '66.66%', '33.33%' ], 'outer', [ 0 => $inner_grid . $inner_flex ] );
		$html       = do_blocks( $outer );

		$this->assertSame( [ 8, 4 ], $this->outer_spans( $html ) );
		$this->assertSame(
			[ 8, 9, 3, null, null, 4 ],
			array_map( [ $this, 'span_of' ], $this->elements_with_class( $html, 'wp-block-column' ) )
		);
		$this->assertNull( $this->elements_with_class( $html, 'inner-grid' )[0]['style'] );
	}

	/**
	 * A grid block inside an off-grid block still snaps from its own render.
	 */
	public function test_nested_grid_inside_off_grid_columns() {
		$inner = $this->columns_markup( [ '50%', '50%' ], 'inner' );
		$outer = $this->columns_markup( [ '400px', null ], 'outer', [ 1 => $inner ] );
		$html  = do_blocks( $outer );

		$this->assertSame( [ null, null, 6, 6 ], array_map( [ $this, 'span_of' ], $this->elements_with_class( $html, 'wp-block-column' ) ) );
		$this->assertSame( 2, substr_count( $html, 'grid-column' ) );
	}
}
