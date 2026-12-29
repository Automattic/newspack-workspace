<?php
/**
 * Newspack Block Theme archive prompts.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the inline prompts of Newspack Campaigns to the contextual Content Loops of an archive.
 * Campaigns adds them itself to core's Post Template block only.
 *
 * The loops stacked in a template share one count, so a prompt's position is a position on the
 * page. A prompt goes after the row its story is in. A side rail counts its stories, and leaves
 * their prompts to the next loop outside it, or to the end of the Columns block it is in.
 *
 * A prompt whose position is past the last story shows at the end of the last loop. When that
 * loop never renders, such as one another plugin removes, the prompt doesn't show.
 */
final class Archive_Prompts {
	const CLASS_NAME = 'newspack-archive-loop__prompt';

	/**
	 * Pixels in each unit a column's width can have, in a row about as wide as the site's wide
	 * size. Columns are only compared with each other, so it needn't be exact.
	 */
	const UNITS = [
		''    => 12,
		'%'   => 12,
		'vw'  => 12,
		'px'  => 1,
		'em'  => 16,
		'rem' => 16,
	];

	const ROW_WIDTH = 1200;

	/**
	 * The page being rendered: its main `query`, its `prompts`, how many `loops` rendered, how
	 * many `stories` they list, how many of those are `settled`, with the prompts due up to
	 * there added, the position each prompt was last `placed` at, and whether a rail `waits` for
	 * its Columns block to end.
	 *
	 * @var array
	 */
	private static $page = [ 'query' => null ];

	/**
	 * Columns being rendered, outermost first, and whether each is a side rail.
	 *
	 * @var bool[]
	 */
	private static $columns = [];

	/**
	 * Whether a prompt is being added.
	 *
	 * @var bool
	 */
	private static $is_adding = false;

	/**
	 * Initializer.
	 */
	public static function init(): void {
		\add_filter( 'render_block_data', [ __CLASS__, 'enter_column' ], 10, 3 );
		\add_filter( 'render_block_core/column', [ __CLASS__, 'leave_column' ] );
		\add_filter( 'render_block_core/columns', [ __CLASS__, 'add_after_columns' ], 10, 2 );
		// After Archive_Loop, which can empty the loop.
		\add_filter( 'render_block_' . Archive_Loop::BLOCK, [ __CLASS__, 'add_to_loop' ], 20, 2 );
		\add_filter( 'render_block_' . Archive_Loop::V1_BLOCK, [ __CLASS__, 'add_to_loop' ], 20, 2 );
	}

	/**
	 * Note whether a column that starts rendering is a side rail.
	 *
	 * @param array          $parsed_block Parsed block.
	 * @param array          $source_block Unmodified parsed block.
	 * @param \WP_Block|null $parent_block Block that holds it.
	 * @return array
	 */
	public static function enter_column( $parsed_block, $source_block = [], $parent_block = null ) {
		if ( 'core/column' === ( $parsed_block['blockName'] ?? '' ) ) {
			self::$columns[] = self::is_rail( $parsed_block, $parent_block->parsed_block['innerBlocks'] ?? [] );
		}
		return $parsed_block;
	}

	/**
	 * Forget a column that finished rendering.
	 *
	 * @param string $content Rendered block.
	 * @return string
	 */
	public static function leave_column( $content ) {
		array_pop( self::$columns );
		return $content;
	}

	/**
	 * Whether a column is a side rail: narrower than two thirds of the widest one in its row.
	 * Columns without a width, or with one that can't be read, share what the others leave.
	 *
	 * @param array   $column  Parsed column.
	 * @param array[] $columns All the columns of the row.
	 * @return bool
	 */
	private static function is_rail( array $column, array $columns ): bool {
		$widths = [];
		foreach ( [ $column, ...$columns ] as $item ) {
			$is_readable = preg_match( '/^([\d.]+)(%|vw|px|r?em|)$/', (string) ( $item['attrs']['width'] ?? '' ), $matches );
			$widths[]    = $is_readable ? (float) $matches[1] * self::UNITS[ $matches[2] ] : null;
		}
		$row    = array_slice( $widths, 1 );
		$shared = count( $row ) - count( array_filter( $row, 'is_float' ) );
		$rest   = max( 0, self::ROW_WIDTH - array_sum( $row ) ) / max( 1, $shared );
		$widths = array_map( fn( $width ) => $width ?? $rest, $widths );
		return $widths[0] * 3 < max( $widths ) * 2;
	}

	/**
	 * Whether Campaigns is rendering a prompt. The loops in a prompt don't list the archive.
	 *
	 * @return bool
	 */
	private static function is_in_prompt(): bool {
		$get_prompt = [ '\Newspack_Popups_Model', 'get_current_popup' ];
		return self::$is_adding || ( is_callable( $get_prompt ) && call_user_func( $get_prompt ) );
	}

	/**
	 * Whether the block being rendered is in the content of a post, not in the template.
	 *
	 * @return bool
	 */
	private static function is_in_post_content(): bool {
		$get_location = [ '\Newspack_Content_Blocks\Content_Loop', 'get_location' ];
		return is_callable( $get_location ) && 'post' === call_user_func( $get_location )['source'];
	}

	/**
	 * The prompts for archives, from Campaigns.
	 *
	 * @return array[]
	 */
	private static function find_prompts(): array {
		$get_prompts       = [ '\Newspack_Popups_Inserter', 'popups_for_post' ];
		$is_archive_prompt = [ '\Newspack_Popups_Model', 'should_be_inserted_in_archive_pages' ];
		if ( ! is_callable( $get_prompts ) || ! is_callable( $is_archive_prompt ) || ! is_callable( [ '\Newspack_Popups_Inserter', 'get_inline_prompt_html_for_archive_pages' ] ) ) {
			return [];
		}
		return array_filter( (array) call_user_func( $get_prompts ), $is_archive_prompt );
	}

	/**
	 * Number of stories after which every row of a loop is full, on any screen. A grid whose
	 * number of columns depends on its width, or whose lead takes several cells, is only
	 * certain to be full at its end.
	 *
	 * @param array $block Parsed loop.
	 * @return int
	 */
	private static function get_row_size( array $block ): int {
		if ( Archive_Loop::V1_BLOCK === $block['blockName'] ) {
			return 'grid' === ( $block['attrs']['postLayout'] ?? '' ) ? PHP_INT_MAX : 1;
		}
		$item   = array_column( $block['innerBlocks'] ?? [], 'attrs', 'blockName' )[ Content_Loop_Fallback::ITEM_BLOCK ] ?? [];
		$layout = $item['layout'] ?? [];
		$type   = $layout['type'] ?? 'default';
		if ( 'grid' !== $type ) {
			return 'flex' === $type && 'vertical' !== ( $layout['orientation'] ?? 'horizontal' ) ? PHP_INT_MAX : 1;
		}
		$layouts = [ $layout, $item['style']['@tablet']['layout'] ?? [], $item['style']['@mobile']['layout'] ?? [] ];
		$counts  = array_filter( array_map( 'intval', array_column( $layouts, 'columnCount' ) ) );
		if ( empty( $layout['columnCount'] ) || array_filter( array_column( $layouts, 'minimumColumnWidth' ) ) || preg_match( '/\bis-style-(featured|mosaic)/', $block['attrs']['className'] ?? '' ) ) {
			return PHP_INT_MAX;
		}
		$size = max( $counts );
		while ( array_filter( $counts, fn( $count ) => $size % $count ) ) {
			++$size;
		}
		return $size;
	}

	/**
	 * Add the prompts due in a rendered loop that lists the archive.
	 *
	 * @param string $content Rendered block.
	 * @param array  $block   Parsed block.
	 * @return string
	 */
	public static function add_to_loop( $content, $block ) {
		$attributes = $block['attrs'] ?? [];
		if (
			empty( $attributes['contextualMode'] )
			|| ! empty( $attributes['specificMode'] )
			|| Block_Fallbacks::is_stand_in( $block['blockName'] )
			|| ! Archive_Loop::is_listing_page()
			|| ! ( \is_archive() || \is_home() )
			|| self::is_in_prompt()
			|| self::is_in_post_content()
		) {
			return $content;
		}
		if ( self::$page['query'] !== $GLOBALS['wp_query'] ) {
			self::$page = [
				'query'   => $GLOBALS['wp_query'],
				'prompts' => self::find_prompts(),
				'loops'   => 0,
				'stories' => 0,
				'settled' => 0,
				'placed'  => [],
				'waits'   => false,
			];
		}
		if ( ! self::$page['prompts'] ) {
			return $content;
		}

		$content = (string) $content;
		$items   = preg_split( '#(?=<article data-post-id=)#', $content );
		$total   = count( $items ) - 1;
		$before  = self::$page['stories'];
		++self::$page['loops'];
		self::$page['stories'] += $total;
		if ( in_array( true, self::$columns, true ) ) {
			self::$page['waits'] = true;
			return $content;
		}
		if ( ! $total ) {
			return $content . ( self::is_last_loop() ? self::get_prompts( $before, $attributes ) : '' );
		}

		$row_size        = self::get_row_size( $block );
		$last            = (int) strripos( $items[ $total ], '</article>' ) + strlen( '</article>' );
		$after           = substr( $items[ $total ], $last );
		$items[ $total ] = substr( $items[ $total ], 0, $last );
		$output          = $items[0];
		for ( $i = 1; $i <= $total; $i++ ) {
			$output .= $items[ $i ];
			if ( $i === $total || 0 === $i % $row_size ) {
				$output .= self::get_prompts( $before + $i );
			}
		}
		return $output . $after;
	}

	/**
	 * Add the prompts a side rail left, once the outermost Columns block that holds it ends.
	 *
	 * @param string $content Rendered block.
	 * @param array  $block   Parsed block.
	 * @return string
	 */
	public static function add_after_columns( $content, $block ) {
		if ( empty( self::$page['waits'] ) || self::$columns || self::$page['query'] !== $GLOBALS['wp_query'] || self::is_in_prompt() ) {
			return $content;
		}
		self::$page['waits'] = false;
		return $content . self::get_prompts( self::$page['stories'], $block['attrs'] ?? [] );
	}

	/**
	 * Whether the template has no contextual loop left to render.
	 *
	 * @return bool
	 */
	private static function is_last_loop(): bool {
		$get_loops = [ '\Newspack_Content_Blocks\Contextual_Query', 'get_template_blocks' ];
		return ! is_callable( $get_loops ) || self::$page['loops'] >= count( call_user_func( $get_loops ) );
	}

	/**
	 * The prompts due since the last place that could show some, each of them once.
	 *
	 * @param int   $position   Number of stories so far on the page.
	 * @param array $attributes Attributes of the block the prompts stand beside, when they aren't in a loop.
	 * @return string
	 */
	private static function get_prompts( int $position, array $attributes = [] ): string {
		if ( ! $position ) {
			return '';
		}
		// Only the last loop knows how many stories the page has.
		$page_total = self::is_last_loop() ? self::$page['stories'] : PHP_INT_MAX;
		$class_name = self::CLASS_NAME . ( empty( $attributes['align'] ) ? '' : ' alignwide' );
		$columns    = self::$columns;
		$output     = '';

		self::$is_adding = true;
		try {
			foreach ( self::$page['prompts'] as $key => $prompt ) {
				$placed = self::$page['placed'][ $key ] ?? 0;
				if ( $placed && ( $placed === $position || empty( $prompt['options']['archive_insertion_is_repeating'] ) ) ) {
					continue;
				}
				for ( $story = min( self::$page['settled'] + 1, $position ); $story <= $position; $story++ ) {
					$html = \Newspack_Popups_Inserter::get_inline_prompt_html_for_archive_pages( $story, 'div', [ $prompt ], "class=\"$class_name\"", $page_total );
					if ( $html ) {
						$output                      .= $html;
						self::$page['placed'][ $key ] = $position;
						break;
					}
				}
			}
		} finally {
			self::$is_adding = false;
			self::$columns   = $columns;
		}
		self::$page['settled'] = $position;
		return $output;
	}
}

Archive_Prompts::init();
