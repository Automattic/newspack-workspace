<?php
/**
 * Newspack Block Theme Columns grid.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Snaps Columns blocks whose column widths map onto whole twelfths to the
 * theme's 12-column grid.
 *
 * The span rule is mirrored in src/js/editor/columns-grid/spans.ts so the
 * editor canvas shows the same layout; both sides share the same test cases.
 */
final class Columns_Grid {
	const COLUMNS = 12;

	const GRID_CLASS = 'is-newspack-grid';

	const SPAN_CLASS_PREFIX = 'newspack-grid-span-';

	/**
	 * Initializer.
	 */
	public static function init(): void {
		\add_filter( 'render_block_core/columns', [ __CLASS__, 'render_columns' ], 10, 2 );
	}

	/**
	 * The grid span of each column, or an empty array when the columns do not
	 * fit the grid.
	 *
	 * A percentage width spans its nearest whole number of twelfths. Columns
	 * without a width share the remaining span, which must divide evenly
	 * between them. Any other width unit keeps the block off the grid, as do
	 * spans that would be zero or that do not add up to twelve.
	 *
	 * @param array $widths Each column's width attribute, null when unset.
	 * @return int[] One span per column, or an empty array.
	 */
	public static function get_spans( array $widths ): array {
		if ( empty( $widths ) ) {
			return [];
		}

		$spans = [];
		$auto  = 0;
		$total = 0;
		foreach ( $widths as $width ) {
			$percent = self::parse_percent( $width );
			if ( false === $percent ) {
				return [];
			}
			if ( null === $percent ) {
				$spans[] = null;
				++$auto;
				continue;
			}
			$span = (int) round( $percent * self::COLUMNS / 100 );
			if ( $span < 1 ) {
				return [];
			}
			$spans[] = $span;
			$total  += $span;
		}

		if ( $auto > 0 ) {
			$remaining = self::COLUMNS - $total;
			if ( $remaining < $auto || 0 !== $remaining % $auto ) {
				return [];
			}
			$share = intdiv( $remaining, $auto );
			$spans = array_map(
				function ( $span ) use ( $share ) {
					return null === $span ? $share : $span;
				},
				$spans
			);
			$total = self::COLUMNS;
		}

		return self::COLUMNS === $total ? $spans : [];
	}

	/**
	 * A column width as a percentage.
	 *
	 * @param mixed $width The column's width attribute.
	 * @return float|null|false The percentage, null when the column has no
	 *                          width, false when the width is not a percentage.
	 */
	private static function parse_percent( $width ) {
		if ( null === $width ) {
			return null;
		}
		if ( is_int( $width ) || is_float( $width ) ) {
			return (float) $width;
		}
		if ( ! is_string( $width ) ) {
			return false;
		}
		$width = trim( $width );
		if ( '' === $width ) {
			return null;
		}
		if ( preg_match( '/^(\d+(?:\.\d+)?|\.\d+)%$/', $width, $matches ) ) {
			return (float) $matches[1];
		}
		return false;
	}

	/**
	 * The grid spans for a parsed Columns block, from its direct children.
	 *
	 * @param array $block The parsed block.
	 * @return int[] One span per column, or an empty array.
	 */
	public static function get_block_spans( array $block ): array {
		$inner_blocks = $block['innerBlocks'] ?? [];
		if ( empty( $inner_blocks ) ) {
			return [];
		}
		$widths = [];
		foreach ( $inner_blocks as $inner_block ) {
			if ( 'core/column' !== ( $inner_block['blockName'] ?? null ) ) {
				return [];
			}
			$widths[] = $inner_block['attrs']['width'] ?? null;
		}
		return self::get_spans( $widths );
	}

	/**
	 * Add the grid classes to a rendered Columns block.
	 *
	 * @param string $block_content The rendered block.
	 * @param array  $block         The parsed block.
	 * @return string
	 */
	public static function render_columns( $block_content, $block ) {
		if ( ! is_string( $block_content ) || '' === $block_content || ! is_array( $block ) ) {
			return $block_content;
		}
		$spans = self::get_block_spans( $block );
		if ( empty( $spans ) ) {
			return $block_content;
		}
		return self::add_classes( $block_content, $spans );
	}

	/**
	 * Mark the Columns wrapper as a grid and give each direct child column its
	 * span. Nested Columns blocks are left alone: each one runs through this
	 * filter with its own columns.
	 *
	 * @param string $html  The rendered Columns block.
	 * @param int[]  $spans One span per column.
	 * @return string The updated markup, or the original when the columns
	 *                cannot all be found.
	 */
	private static function add_classes( string $html, array $spans ): string {
		$processor = \WP_HTML_Processor::create_fragment( $html );
		if ( ! $processor || ! $processor->next_tag() || ! $processor->has_class( 'wp-block-columns' ) ) {
			return $html;
		}
		$processor->add_class( self::GRID_CLASS );
		$depth = $processor->get_current_depth();

		$count = count( $spans );
		$index = 0;
		while ( $index < $count && $processor->next_tag() ) {
			$current_depth = $processor->get_current_depth();
			if ( $current_depth <= $depth ) {
				break;
			}
			if ( $depth + 1 === $current_depth && $processor->has_class( 'wp-block-column' ) ) {
				$processor->add_class( self::SPAN_CLASS_PREFIX . $spans[ $index ] );
				++$index;
			}
		}

		return $index === $count ? $processor->get_updated_html() : $html;
	}
}

Columns_Grid::init();
