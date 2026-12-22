<?php
/**
 * Newspack Block Theme archive loop.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Makes the Content Loop in the theme's archive, search and blog templates list the page's
 * main query, as a Query Loop that inherits the query does.
 *
 * The block's Contextual mode runs a query of its own, built from the page being viewed. It
 * pages by the block's number of posts, not the Reading setting, and misses what other code
 * changes in the main query. A loop with this class, as long as its settings still ask for
 * the same posts, takes the main query's posts and page count instead. Once a publisher
 * changes its number of posts, or adds another contextual loop, the block's own paging
 * takes over.
 */
final class Archive_Loop {
	const BLOCK = 'newspack-blocks/content-loop';

	const V1_BLOCK = 'newspack-blocks/homepage-articles';

	const CLASS_NAME = 'newspack-archive-loop';

	const QUERY_VAR = 'newspack_archive_loop';

	/**
	 * Core blocks that read the query of a Query Loop, and here stand outside one.
	 */
	const QUERY_BLOCKS = [
		'core/query-pagination',
		'core/query-pagination-previous',
		'core/query-pagination-numbers',
		'core/query-pagination-next',
		'core/query-no-results',
	];

	/**
	 * Main query whose page the counts below are for.
	 *
	 * @var \WP_Query|null
	 */
	private static $counted_query = null;

	/**
	 * Contextual loops rendered so far on the page.
	 *
	 * @var int
	 */
	private static $loops = 0;

	/**
	 * Stories those loops listed.
	 *
	 * @var int
	 */
	private static $stories = 0;

	/**
	 * Number of stories up to which the prompts due have been added.
	 *
	 * @var int
	 */
	private static $settled = 0;

	/**
	 * Position each prompt was last added at.
	 *
	 * @var int[]
	 */
	private static $placed = [];

	/**
	 * Columns being rendered, outermost first, and whether each is a side rail.
	 *
	 * @var bool[]
	 */
	private static $columns = [];

	/**
	 * Initializer.
	 */
	public static function init(): void {
		\add_filter( 'get_block_templates', [ __CLASS__, 'filter_templates' ] );
		\add_filter( 'get_block_file_template', [ __CLASS__, 'filter_template' ] );
		\add_filter( 'render_block_context', [ __CLASS__, 'add_query_context' ], 10, 2 );
		\add_filter( 'newspack_blocks_build_articles_query', [ __CLASS__, 'use_main_query' ], 10, 3 );
		\add_filter( 'posts_pre_query', [ __CLASS__, 'provide_posts' ], 10, 2 );
		\add_filter( 'render_block_data', [ __CLASS__, 'enter_loop' ] );
		\add_filter( 'render_block_' . self::BLOCK, [ __CLASS__, 'leave_loop' ], 10, 2 );
		\add_filter( 'render_block_data', [ __CLASS__, 'enter_column' ], 10, 3 );
		\add_filter( 'render_block_core/column', [ __CLASS__, 'leave_column' ] );
		\add_filter( 'render_block_' . self::BLOCK, [ __CLASS__, 'add_prompts' ], 20, 2 );
		\add_filter( 'render_block_' . self::V1_BLOCK, [ __CLASS__, 'add_prompts' ], 20, 2 );
		\add_filter( 'render_block_core/query-no-results', [ __CLASS__, 'hide_no_results_on_later_pages' ], 10, 3 );
	}

	/**
	 * Whether a block's attributes mark it as an archive loop.
	 *
	 * @param array $attributes Block attributes.
	 * @return bool
	 */
	public static function is_archive_loop( array $attributes ): bool {
		return ! empty( $attributes['contextualMode'] )
			&& empty( $attributes['specificMode'] )
			&& in_array( self::CLASS_NAME, explode( ' ', (string) ( $attributes['className'] ?? '' ) ), true );
	}

	/**
	 * Whether the request is a page whose main query lists posts.
	 *
	 * @return bool
	 */
	public static function is_listing_page(): bool {
		global $wp_query;
		if ( ! $wp_query instanceof \WP_Query || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		return $wp_query->is_archive() || $wp_query->is_home() || $wp_query->is_search();
	}

	/**
	 * Posts per page of the main query, or of the Reading setting away from a listing page.
	 *
	 * @return int
	 */
	private static function get_posts_per_page(): int {
		global $wp_query;
		$per_page = (int) ( self::is_listing_page() ? $wp_query->get( 'posts_per_page' ) : \get_option( 'posts_per_page' ) );
		if ( $per_page < 1 && self::is_listing_page() ) {
			$per_page = (int) $wp_query->post_count;
		}
		return max( 1, $per_page );
	}

	/**
	 * Give the archive loops in some markup as many posts as the site shows per page.
	 *
	 * @param string $content Block markup.
	 * @return string
	 */
	public static function set_posts_per_page( string $content ): string {
		if ( ! str_contains( $content, self::CLASS_NAME ) ) {
			return $content;
		}
		return (string) preg_replace_callback(
			'#<!-- wp:' . self::BLOCK . ' (\{[^\n]*?\}) -->#',
			function ( $matches ) {
				$attributes = json_decode( $matches[1], true );
				if ( ! is_array( $attributes ) || ! self::is_archive_loop( $attributes ) ) {
					return $matches[0];
				}
				$attributes['postsToShow'] = self::get_posts_per_page();
				return '<!-- wp:' . self::BLOCK . ' ' . \serialize_block_attributes( $attributes ) . ' -->';
			},
			$content
		);
	}

	/**
	 * Set the number of posts in the theme's own copy of a template. A customized template
	 * keeps the number it was saved with.
	 *
	 * @param \WP_Block_Template|null $template Template.
	 * @return \WP_Block_Template|null
	 */
	public static function filter_template( $template ) {
		if ( $template instanceof \WP_Block_Template && 'theme' === $template->source && 'wp_template' === $template->type ) {
			$template->content = self::set_posts_per_page( (string) $template->content );
		}
		return $template;
	}

	/**
	 * Set the number of posts in the theme's own copies of a list of templates.
	 *
	 * @param \WP_Block_Template[] $templates Templates.
	 * @return \WP_Block_Template[]
	 */
	public static function filter_templates( $templates ) {
		return is_array( $templates ) ? array_map( [ __CLASS__, 'filter_template' ], $templates ) : $templates;
	}

	/**
	 * Give core's pagination and no-results blocks the main query when they stand outside a
	 * Query Loop, whether or not the plugin that provides the Content Loop is active.
	 *
	 * @param array $context      Block context.
	 * @param array $parsed_block Parsed block.
	 * @return array
	 */
	public static function add_query_context( $context, $parsed_block ) {
		if ( is_array( $context ) && ! isset( $context['query'] ) && in_array( $parsed_block['blockName'] ?? '', self::QUERY_BLOCKS, true ) ) {
			$context['query'] = [ 'inherit' => true ];
		}
		return $context;
	}

	/**
	 * Apply the plugin's limit to a number of posts. A block never gets more than that many,
	 * while the Reading setting may be higher.
	 *
	 * @param int $number Number of posts.
	 * @return int
	 */
	private static function limit_posts( int $number ): int {
		$limit = [ '\Newspack_Content_Blocks\Blocks', 'cap_posts_to_show' ];
		return is_callable( $limit ) ? (int) call_user_func( $limit, $number ) : $number;
	}

	/**
	 * Hide a no-results block outside a Query Loop on page 2 and later. Those pages exist only
	 * while the loop has posts, but the main query runs out first when the loop shows fewer
	 * posts per page.
	 *
	 * @param string    $content  Rendered block.
	 * @param array     $block    Parsed block.
	 * @param \WP_Block $instance Block instance.
	 * @return string
	 */
	public static function hide_no_results_on_later_pages( $content, $block, $instance ) {
		return \is_paged() && self::is_listing_page() && ! isset( $instance->context['queryId'] ) ? '' : $content;
	}

	/**
	 * Whether an archive loop's settings ask for the posts the main query lists.
	 *
	 * @param array $attributes Block attributes.
	 * @return bool
	 */
	private static function matches_main_query( array $attributes ): bool {
		if ( ! self::is_archive_loop( $attributes ) || ! self::is_listing_page() || ! empty( $attributes['hideOnPaged'] ) || ! empty( $attributes['moreButton'] ) ) {
			return false;
		}
		if ( self::limit_posts( self::get_posts_per_page() ) !== self::limit_posts( (int) ( $attributes['postsToShow'] ?? 0 ) ) ) {
			return false;
		}
		// Core puts sticky posts first on the blog page only.
		if ( \is_home() !== ! empty( $attributes['stickyFirst'] ) && \get_option( 'sticky_posts' ) ) {
			return false;
		}
		$get_loops = [ '\Newspack_Content_Blocks\Contextual_Query', 'get_template_blocks' ];
		return ! is_callable( $get_loops ) || count( call_user_func( $get_loops ) ) < 2;
	}

	/**
	 * Mark the query of an archive loop, so it gets the main query's posts.
	 *
	 * @param array  $args       WP_Query arguments.
	 * @param array  $attributes Block attributes.
	 * @param string $block_name Block name.
	 * @return array
	 */
	public static function use_main_query( $args, $attributes, $block_name ) {
		if ( ! in_array( $block_name, [ self::BLOCK, self::V1_BLOCK ], true ) || ! self::matches_main_query( (array) $attributes ) ) {
			return $args;
		}
		return [
			self::QUERY_VAR       => true,
			'post_type'           => $args['post_type'] ?? 'post',
			'posts_per_page'      => max( 1, (int) $GLOBALS['wp_query']->post_count ),
			'ignore_sticky_posts' => true,
			'no_found_rows'       => true,
			// The posts went through these filters in the main query, and this query never reaches the database.
			'suppress_filters'    => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters
		];
	}

	/**
	 * Answer a marked query with the main query's posts. The plugin also counts the posts, with
	 * a query for IDs, to work out the number of pages; that one gets the main query's total.
	 *
	 * @param \WP_Post[]|int[]|null $posts Posts, or null to run the query.
	 * @param \WP_Query             $query The query.
	 * @return \WP_Post[]|int[]|null
	 */
	public static function provide_posts( $posts, $query ) {
		if ( ! $query->get( self::QUERY_VAR ) ) {
			return $posts;
		}
		global $wp_query;
		if ( 'ids' !== $query->get( 'fields' ) ) {
			return array_values( array_filter( array_map( 'get_post', (array) $wp_query->posts ) ) );
		}
		$per_page = self::get_posts_per_page();
		$found    = (int) $wp_query->found_posts;
		if ( ! $found && $wp_query->post_count ) {
			// A main query that doesn't count its posts still has the ones up to this page.
			$found = ( max( 1, (int) $wp_query->get( 'paged' ) ) - 1 ) * $per_page + $wp_query->post_count;
		}
		// The plugin divides the total by its limited number of posts, so a higher Reading setting needs a total that gives the main query's pages.
		$limited            = self::limit_posts( $per_page );
		$query->found_posts = $limited < $per_page ? (int) ceil( $found / $per_page ) * $limited : $found;
		return [];
	}

	/**
	 * Run an archive loop inside the main query's loop, as a Query Loop that inherits the query
	 * does. Code that hides private tags or lazy loads images checks for it.
	 *
	 * @param array $parsed_block Parsed block.
	 * @return array
	 */
	public static function enter_loop( $parsed_block ) {
		if ( self::BLOCK === ( $parsed_block['blockName'] ?? '' ) && ! Block_Fallbacks::is_stand_in( self::BLOCK ) && self::is_archive_loop( $parsed_block['attrs'] ?? [] ) && self::is_listing_page() ) {
			$GLOBALS['wp_query']->in_the_loop = true;
		}
		return $parsed_block;
	}

	/**
	 * Leave the main query's loop, and drop the block's own message when a search finds nothing,
	 * as the template has one. Page 2 and later keep the block, which may have posts there when
	 * the main query has none.
	 *
	 * @param string $content Rendered block.
	 * @param array  $block   Parsed block.
	 * @return string
	 */
	public static function leave_loop( $content, $block ) {
		if ( Block_Fallbacks::is_stand_in( self::BLOCK ) || ! self::is_archive_loop( $block['attrs'] ?? [] ) || ! self::is_listing_page() ) {
			return $content;
		}
		global $wp_query;
		$wp_query->in_the_loop = false;
		if ( ! $wp_query->post_count && ! \is_paged() ) {
			return '';
		}
		return $content;
	}

	/**
	 * Note whether a column that starts rendering is too narrow for a prompt.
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
	 * Whether a column is a side rail: narrower than half of its row, or of a fixed width.
	 *
	 * @param array   $column  Parsed column.
	 * @param array[] $columns All the columns of the row.
	 * @return bool
	 */
	private static function is_rail( array $column, array $columns ): bool {
		$width = (string) ( $column['attrs']['width'] ?? '' );
		if ( '' !== $width ) {
			return ! str_ends_with( $width, '%' ) || (float) $width < 50;
		}
		$free   = 100;
		$shared = 0;
		foreach ( $columns as $sibling ) {
			$sibling_width = (string) ( $sibling['attrs']['width'] ?? '' );
			$free         -= str_ends_with( $sibling_width, '%' ) ? (float) $sibling_width : 0;
			$shared       += '' === $sibling_width ? 1 : 0;
		}
		return $free / max( 1, $shared ) < 50;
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
		if ( self::V1_BLOCK === $block['blockName'] ) {
			return 'grid' === ( $block['attrs']['postLayout'] ?? '' ) ? PHP_INT_MAX : 1;
		}
		$item    = array_column( $block['innerBlocks'] ?? [], 'attrs', 'blockName' )[ Content_Loop_Fallback::ITEM_BLOCK ] ?? [];
		$layouts = array_filter( [ $item['layout'] ?? [], $item['style']['@tablet']['layout'] ?? [], $item['style']['@mobile']['layout'] ?? [] ] );
		$type    = $item['layout']['type'] ?? 'default';
		if ( 'grid' !== $type ) {
			return 'flex' === $type && 'vertical' !== ( $item['layout']['orientation'] ?? 'horizontal' ) ? PHP_INT_MAX : 1;
		}
		$counts = array_map( 'intval', array_column( $layouts, 'columnCount' ) );
		if ( empty( $item['layout']['columnCount'] ) || min( $counts ) < 1 || array_filter( array_column( $layouts, 'minimumColumnWidth' ) ) || preg_match( '/\bis-style-(featured|mosaic)/', $block['attrs']['className'] ?? '' ) ) {
			return PHP_INT_MAX;
		}
		$size = max( $counts );
		while ( array_filter( $counts, fn( $count ) => $size % $count ) ) {
			++$size;
		}
		return $size;
	}

	/**
	 * Add the inline prompts of Newspack Campaigns to a rendered loop that lists the archive.
	 * Campaigns adds them itself to core's Post Template block only.
	 *
	 * The loops stacked in a template share one count, so a prompt's position is a position on
	 * the page. A prompt goes after the row its story is in. A side rail counts its stories,
	 * and leaves their prompts to the next loop outside it.
	 *
	 * @param string $content Rendered block.
	 * @param array  $block   Parsed block.
	 * @return string
	 */
	public static function add_prompts( $content, $block ) {
		$attributes = $block['attrs'] ?? [];
		if ( empty( $attributes['contextualMode'] ) || ! empty( $attributes['specificMode'] ) || Block_Fallbacks::is_stand_in( $block['blockName'] ) ) {
			return $content;
		}
		if ( ! self::is_listing_page() || ! ( \is_archive() || \is_home() ) || self::is_in_post_content() ) {
			return $content;
		}
		$get_prompts       = [ '\Newspack_Popups_Inserter', 'popups_for_post' ];
		$is_archive_prompt = [ '\Newspack_Popups_Model', 'should_be_inserted_in_archive_pages' ];
		if ( ! is_callable( $get_prompts ) || ! is_callable( [ '\Newspack_Popups_Inserter', 'get_inline_prompt_html_for_archive_pages' ] ) || ! is_callable( $is_archive_prompt ) ) {
			return $content;
		}
		$prompts = array_filter( (array) call_user_func( $get_prompts ), $is_archive_prompt );
		if ( ! $prompts ) {
			return $content;
		}

		if ( self::$counted_query !== $GLOBALS['wp_query'] ) {
			self::$counted_query = $GLOBALS['wp_query'];
			self::$loops         = 0;
			self::$stories       = 0;
			self::$settled       = 0;
			self::$placed        = [];
		}
		$get_loops = [ '\Newspack_Content_Blocks\Contextual_Query', 'get_template_blocks' ];
		$is_last   = ++self::$loops >= ( is_callable( $get_loops ) ? count( call_user_func( $get_loops ) ) : 1 );

		$content        = (string) $content;
		$items          = preg_split( '#(?=<article data-post-id=)#', $content );
		$total          = count( $items ) - 1;
		$before         = self::$stories;
		self::$stories += $total;
		if ( in_array( true, self::$columns, true ) ) {
			return $content;
		}
		// Only the last loop knows how many stories the page has.
		$page_total = $is_last ? self::$stories : PHP_INT_MAX;
		if ( $total < 1 ) {
			return $is_last && self::$stories ? $content . self::get_prompts( $prompts, self::$stories, $page_total ) : $content;
		}

		$row_size        = self::get_row_size( $block );
		$last            = (int) strripos( $items[ $total ], '</article>' ) + strlen( '</article>' );
		$after           = substr( $items[ $total ], $last );
		$items[ $total ] = substr( $items[ $total ], 0, $last );
		$output          = $items[0];
		for ( $i = 1; $i <= $total; $i++ ) {
			$output .= $items[ $i ];
			if ( $i === $total || 0 === $i % $row_size ) {
				$output .= self::get_prompts( $prompts, $before + $i, $page_total );
			}
		}
		return $output . $after;
	}

	/**
	 * The prompts due since the last place that could show some, each of them once.
	 *
	 * @param array $prompts    Prompts for archives.
	 * @param int   $position   Number of stories so far on the page.
	 * @param int   $page_total Number of stories on the page.
	 * @return string
	 */
	private static function get_prompts( array $prompts, int $position, int $page_total ): string {
		$output = '';
		foreach ( $prompts as $key => $prompt ) {
			if ( ( self::$placed[ $key ] ?? 0 ) === $position ) {
				continue;
			}
			for ( $story = min( self::$settled + 1, $position ); $story <= $position; $story++ ) {
				$html = \Newspack_Popups_Inserter::get_inline_prompt_html_for_archive_pages( $story, 'div', [ $prompt ], 'class="newspack-archive-loop__prompt"', $page_total );
				if ( $html ) {
					$output              .= $html;
					self::$placed[ $key ] = $position;
					break;
				}
			}
		}
		self::$settled = $position;
		return $output;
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
}

Archive_Loop::init();
