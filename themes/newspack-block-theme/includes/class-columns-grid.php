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

	const GRID_ATTR = 'newspackGrid';

	const SPAN_ATTR = 'newspackGridSpan';

	/**
	 * Initializer.
	 */
	public static function init(): void {
		\add_filter( 'render_block_data', [ __CLASS__, 'mark_columns' ] );
		\add_filter( 'render_block_core/columns', [ __CLASS__, 'render_columns' ], 10, 2 );
		\add_filter( 'render_block_core/column', [ __CLASS__, 'render_column' ], 10, 2 );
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
	 * Whether a parsed block is hidden on any viewport.
	 *
	 * @param array $block The parsed block.
	 * @return bool
	 */
	private static function is_hidden( array $block ): bool {
		$visibility = $block['attrs']['metadata']['blockVisibility'] ?? null;
		return null !== $visibility && true !== $visibility;
	}

	/**
	 * The grid spans for a parsed Columns block, from its direct children. A
	 * hidden column keeps the block off the grid, since the remaining columns
	 * would no longer fill the row.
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
			if ( 'core/column' !== ( $inner_block['blockName'] ?? null ) || self::is_hidden( $inner_block ) ) {
				return [];
			}
			$widths[] = $inner_block['attrs']['width'] ?? null;
		}
		return self::get_spans( $widths );
	}

	/**
	 * Store the grid decision on a Columns block and each of its columns
	 * before they render, so each one tags only its own wrapper.
	 *
	 * These attributes exist only at render time and are never saved. Any
	 * copy already in the content is dropped first, so only this decision
	 * reaches the markup.
	 *
	 * @param array $parsed_block The parsed block.
	 * @return array
	 */
	public static function mark_columns( $parsed_block ) {
		if ( ! is_array( $parsed_block ) || 'core/columns' !== ( $parsed_block['blockName'] ?? null ) ) {
			return $parsed_block;
		}
		unset( $parsed_block['attrs'][ self::GRID_ATTR ] );
		foreach ( array_keys( $parsed_block['innerBlocks'] ?? [] ) as $index ) {
			unset( $parsed_block['innerBlocks'][ $index ]['attrs'][ self::SPAN_ATTR ] );
		}
		/**
		 * Filters the grid spans of a Columns block before it renders.
		 *
		 * Front end only: the editor preview does not apply this filter.
		 *
		 * @param int[] $spans        One span per column, in twelfths, or an
		 *                            empty array when the block stays on flex.
		 * @param array $parsed_block The parsed Columns block.
		 * @return int[] One span from 1 to 12 per column, or an empty array to
		 *               keep the block on flex. Any other value also keeps it
		 *               on flex.
		 */
		$spans = \apply_filters( 'newspack_block_theme_columns_grid_spans', self::get_block_spans( $parsed_block ), $parsed_block );
		if ( ! self::is_valid_spans( $spans, count( $parsed_block['innerBlocks'] ?? [] ) ) ) {
			return $parsed_block;
		}
		$parsed_block['attrs'][ self::GRID_ATTR ] = true;
		foreach ( $spans as $index => $span ) {
			$parsed_block['innerBlocks'][ $index ]['attrs'][ self::SPAN_ATTR ] = $span;
		}
		return $parsed_block;
	}

	/**
	 * Whether filtered spans can be applied: one span from 1 to 12 per column.
	 *
	 * @param mixed $spans The filtered spans.
	 * @param int   $count The number of columns.
	 * @return bool
	 */
	private static function is_valid_spans( $spans, int $count ): bool {
		if ( ! is_array( $spans ) || empty( $spans ) || count( $spans ) !== $count || ! array_is_list( $spans ) ) {
			return false;
		}
		foreach ( $spans as $span ) {
			if ( ! is_int( $span ) || $span < 1 || $span > self::COLUMNS ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Mark a rendered Columns block as a grid.
	 *
	 * @param string $block_content The rendered block.
	 * @param array  $block         The parsed block.
	 * @return string
	 */
	public static function render_columns( $block_content, $block ) {
		if ( true !== ( $block['attrs'][ self::GRID_ATTR ] ?? null ) ) {
			return $block_content;
		}
		return self::add_class( $block_content, 'wp-block-columns', self::GRID_CLASS );
	}

	/**
	 * Give a rendered Column block its grid span.
	 *
	 * @param string $block_content The rendered block.
	 * @param array  $block         The parsed block.
	 * @return string
	 */
	public static function render_column( $block_content, $block ) {
		$span = $block['attrs'][ self::SPAN_ATTR ] ?? null;
		if ( ! is_int( $span ) || $span < 1 || $span > self::COLUMNS ) {
			return $block_content;
		}
		return self::add_class( $block_content, 'wp-block-column', self::SPAN_CLASS_PREFIX . $span );
	}

	/**
	 * Add a class to the first tag of a block's markup when that tag is the
	 * block's wrapper.
	 *
	 * @param mixed  $html          The rendered block.
	 * @param string $wrapper_class The class that identifies the wrapper.
	 * @param string $class_name    The class to add.
	 * @return mixed
	 */
	private static function add_class( $html, string $wrapper_class, string $class_name ) {
		if ( ! is_string( $html ) || '' === $html ) {
			return $html;
		}
		$processor = new \WP_HTML_Tag_Processor( $html );
		if ( ! $processor->next_tag() || ! $processor->has_class( $wrapper_class ) ) {
			return $html;
		}
		$processor->add_class( $class_name );
		return $processor->get_updated_html();
	}
}

Columns_Grid::init();
