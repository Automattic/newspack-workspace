<?php
/**
 * Stand-in for the Content Loop block.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a Content Loop's list of posts when the block isn't available, so an archive never
 * comes out empty: with the first version of the block where a plugin provides it, or else
 * with core's Post Template, around the blocks saved in the item.
 */
final class Content_Loop_Fallback {
	const ITEM_BLOCK = 'newspack-blocks/content-loop-item';

	/**
	 * The first version's type scale for each font size preset.
	 */
	const TYPE_SCALES = [
		'x-small'      => 1,
		'small'        => 2,
		'medium'       => 3,
		'large'        => 4,
		'x-large'      => 5,
		'xx-large'     => 6,
		'xxx-large'    => 7,
		'xxxx-large'   => 8,
		'xxxxx-large'  => 9,
		'xxxxxx-large' => 10,
	];

	/**
	 * IDs of the posts the loops of this page have listed.
	 *
	 * @var int[]
	 */
	private static $listed = [];

	/**
	 * The main query of the page view those posts were listed in.
	 *
	 * @var \WP_Query|null
	 */
	private static $page_query = null;

	/**
	 * How many `the_content` passes are running, one inside the other.
	 *
	 * @var int
	 */
	private static $content_depth = 0;

	/**
	 * Forgets the listed posts before content renders outside a page view, where one request can render
	 * the same content twice, or several posts. A page keeps them, as its template can hold loops too,
	 * and so does content inside other content: an automatic excerpt in a list renders its post's content.
	 *
	 * @param string $content Post content.
	 * @return string The content, unchanged.
	 */
	public static function start_content( $content ) {
		$is_page_view = ! \is_admin() && ! \wp_doing_ajax() && ! \wp_doing_cron() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && ! ( defined( 'WP_CLI' ) && WP_CLI );
		if ( ! $is_page_view && 0 === self::$content_depth ) {
			self::$listed = [];
		}
		++self::$content_depth;
		return $content;
	}

	/**
	 * Marks the end of a `the_content` pass.
	 *
	 * @param string $content Post content.
	 * @return string The content, unchanged.
	 */
	public static function end_content( $content ) {
		self::$content_depth = max( 0, self::$content_depth - 1 );
		return $content;
	}

	/**
	 * Render callback for the Content Loop.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Block content.
	 * @param \WP_Block $block      Block instance.
	 * @return string Rendered block.
	 */
	public static function render( $attributes, $content, $block ) {
		if ( \is_feed() || ( ! empty( $attributes['hideOnPaged'] ) && \is_paged() ) ) {
			return '';
		}

		if ( $GLOBALS['wp_the_query'] !== self::$page_query ) {
			self::$page_query = $GLOBALS['wp_the_query'];
			self::$listed     = [];
		}

		$inner_blocks = $block->parsed_block['innerBlocks'] ?? [];
		$position     = array_search( self::ITEM_BLOCK, array_column( $inner_blocks, 'blockName' ), true );
		if ( false === $position ) {
			return '';
		}

		$is_contextual   = ! empty( $attributes['contextualMode'] ) && empty( $attributes['specificMode'] );
		$uses_main_query = $is_contextual && Archive_Loop::is_listing_page();
		if ( $uses_main_query && ! $GLOBALS['wp_query']->post_count && ! \is_paged() ) {
			return '';
		}

		$item = $inner_blocks[ $position ];
		$v1   = \WP_Block_Type_Registry::get_instance()->get_registered( Archive_Loop::V1_BLOCK );
		// Without Contextual mode, as in the retired Newspack Blocks plugin, v1 would list the latest posts on every archive.
		$can_use_v1 = $v1 && ! Block_Fallbacks::is_stand_in( Archive_Loop::V1_BLOCK ) && ( ! $is_contextual || isset( $v1->attributes['contextualMode'] ) );
		if ( $can_use_v1 ) {
			if ( $uses_main_query ) {
				$GLOBALS['wp_query']->in_the_loop = true;
			}
			$list = \render_block(
				[
					'blockName'    => Archive_Loop::V1_BLOCK,
					'attrs'        => self::get_v1_attributes( $attributes, $item, (array) $v1->attributes ),
					'innerBlocks'  => [],
					'innerHTML'    => '',
					'innerContent' => [],
				]
			);
			if ( $uses_main_query ) {
				$GLOBALS['wp_query']->in_the_loop = false;
			}
		} else {
			$list = self::render_post_template( $attributes, $item, $uses_main_query );
		}
		if ( '' === trim( $list ) ) {
			return '';
		}

		$output = '';
		foreach ( $inner_blocks as $index => $inner_block ) {
			if ( $index === $position ) {
				$output .= $list;
			} elseif ( 'newspack-blocks/content-loop-load-more' !== $inner_block['blockName'] ) {
				$output .= \render_block( $inner_block );
			}
		}

		if ( $can_use_v1 ) {
			return $output;
		}
		return sprintf( '<div %1$s>%2$s</div>', \get_block_wrapper_attributes( [ 'class' => 'wp-block-query' ] ), $output );
	}

	/**
	 * Render the item with core's Post Template, in the context of a query.
	 *
	 * @param array $attributes      Content Loop attributes.
	 * @param array $item            Parsed item block.
	 * @param bool  $uses_main_query Whether to list the posts of the page's main query.
	 * @return string Rendered block.
	 */
	private static function render_post_template( $attributes, $item, $uses_main_query ) {
		$context     = [ 'inherit' => $uses_main_query ];
		$add_context = function ( $block_context, $parsed_block ) use ( $context ) {
			if ( 'core/post-template' === $parsed_block['blockName'] ) {
				$block_context['query'] = $context;
			}
			return $block_context;
		};
		if ( $uses_main_query ) {
			$post_ids = \wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' );
		} else {
			$query    = self::get_query_vars( $attributes );
			$post_ids = ( new \WP_Query( [ 'fields' => 'ids' ] + $query ) )->posts;
			if ( ! $post_ids ) {
				return '';
			}
			$query['post__in']       = $post_ids;
			$query['posts_per_page'] = count( $post_ids );
			$query['orderby']        = 'post__in';
			unset( $query['post__not_in'] );
		}
		if ( $attributes['deduplicate'] ?? true ) {
			self::$listed = array_merge( self::$listed, array_map( 'intval', $post_ids ) );
		}
		$set_query = function () use ( &$query ) {
			return $query;
		};

		$item['blockName'] = 'core/post-template';

		\add_filter( 'render_block_context', $add_context, 10, 2 );
		if ( ! $uses_main_query ) {
			\add_filter( 'query_loop_block_query_vars', $set_query );
		}
		try {
			return \render_block( $item );
		} finally {
			\remove_filter( 'render_block_context', $add_context );
			\remove_filter( 'query_loop_block_query_vars', $set_query );
		}
	}

	/**
	 * Query variables for the posts a Content Loop with its own query lists.
	 *
	 * The theme's own templates need only the latest posts. The rest serves the loops a
	 * publisher built, so that they keep to the authors, categories, tags and posts chosen
	 * for them while the plugin is off, instead of listing the latest posts.
	 *
	 * @param array $attributes Content Loop attributes.
	 * @return array WP_Query arguments.
	 */
	private static function get_query_vars( $attributes ) {
		$post_types = array_values( array_filter( (array) ( $attributes['postType'] ?? [ 'post' ] ), 'is_post_type_viewable' ) );
		$post_id    = \is_singular() ? (int) \get_queried_object_id() : 0;
		$query      = [
			'post_type'           => $post_types ? $post_types : [ 'post' ],
			'post_status'         => 'publish',
			'posts_per_page'      => max( 1, (int) ( $attributes['postsToShow'] ?? 3 ) ),
			'ignore_sticky_posts' => true,
			'has_password'        => false,
			'no_found_rows'       => true,
			'post__not_in'        => $post_id ? [ $post_id ] : [], // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
			'tax_query'           => [], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		];
		if ( ! $post_types ) {
			$query['post__in'] = [ 0 ];
			return $query;
		}

		if ( ! empty( $attributes['specificMode'] ) && ! empty( $attributes['specificPosts'] ) ) {
			$query['post__in']       = array_map( 'intval', $attributes['specificPosts'] );
			$query['posts_per_page'] = count( $query['post__in'] );
			$query['orderby']        = 'post__in';
			unset( $query['post__not_in'] );
			return $query;
		}

		if ( ! empty( $attributes['contextualMode'] ) ) {
			$categories = $post_id && \is_object_in_taxonomy( \get_post_type( $post_id ), 'category' ) ? \wp_get_post_categories( $post_id ) : [];
			if ( $categories ) {
				$query['category__in'] = $categories;
			}
			return $query;
		}

		if ( $attributes['deduplicate'] ?? true ) {
			$query['post__not_in'] = array_merge( $query['post__not_in'], self::$listed, self::get_picked_posts( $post_id ) ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
		}

		if ( ! empty( $attributes['authors'] ) ) {
			$query['author__in'] = array_map( 'intval', $attributes['authors'] );
		}

		$terms = array_merge(
			[
				[
					'slug'     => 'category',
					'terms'    => $attributes['categories'] ?? [],
					'children' => ! empty( $attributes['includeSubcategories'] ),
					'operator' => 'all' === ( $attributes['categoryJoinType'] ?? 'or' ) ? 'AND' : 'IN',
				],
				[
					'slug'  => 'post_tag',
					'terms' => $attributes['tags'] ?? [],
				],
				[
					'slug'     => 'category',
					'terms'    => $attributes['categoryExclusions'] ?? [],
					'operator' => 'NOT IN',
				],
				[
					'slug'     => 'post_tag',
					'terms'    => $attributes['tagExclusions'] ?? [],
					'operator' => 'NOT IN',
				],
			],
			$attributes['customTaxonomies'] ?? [],
			array_map(
				function ( $exclusion ) {
					return array_merge( $exclusion, [ 'operator' => 'NOT IN' ] );
				},
				$attributes['customTaxonomyExclusions'] ?? []
			)
		);
		foreach ( $terms as $clause ) {
			if ( ! empty( $clause['slug'] ) && ! empty( $clause['terms'] ) ) {
				$operator             = $clause['operator'] ?? 'IN';
				$query['tax_query'][] = [
					'taxonomy'         => $clause['slug'],
					'terms'            => array_map( 'intval', $clause['terms'] ),
					'operator'         => $operator,
					'include_children' => 'IN' === $operator && ! empty( $clause['children'] ),
				];
			}
		}
		return $query;
	}

	/**
	 * IDs of the posts picked by hand in the lists of a page, which its other lists leave out.
	 *
	 * @param int $post_id Page ID, or 0.
	 * @return int[]
	 */
	private static function get_picked_posts( $post_id ) {
		$picked = [];
		$blocks = $post_id ? \parse_blocks( \get_post_field( 'post_content', $post_id, 'raw' ) ) : [];
		while ( $blocks ) {
			$block  = array_shift( $blocks );
			$attrs  = $block['attrs'];
			$blocks = array_merge( $blocks, $block['innerBlocks'] );
			if ( 'newspack-blocks/content-loop' === $block['blockName'] && ! empty( $attrs['specificMode'] ) && ( $attrs['deduplicate'] ?? true ) ) {
				$picked = array_merge( $picked, array_map( 'intval', $attrs['specificPosts'] ?? [] ) );
			}
		}
		return $picked;
	}

	/**
	 * The first version's attributes for a Content Loop: the query as is, and the display
	 * settings closest to the blocks in the item.
	 *
	 * @param array $attributes Content Loop attributes.
	 * @param array $item       Parsed item block.
	 * @param array $supported  Attributes the registered first version declares.
	 * @return array Block attributes.
	 */
	private static function get_v1_attributes( $attributes, $item, $supported ) {
		$blocks = self::get_item_blocks( $item['innerBlocks'] );
		$image  = $blocks['core/post-featured-image'] ?? null;
		$title  = $blocks['core/post-title']['attrs'] ?? [];
		$has    = function ( ...$names ) use ( $blocks ) {
			return (bool) array_intersect( $names, array_keys( $blocks ) );
		};

		$display = [
			'showImage'     => $has( 'core/post-featured-image', 'core/cover' ),
			'showCaption'   => $has( 'newspack/featured-image-caption' ),
			'showCategory'  => $has( 'newspack-blocks/content-loop-category' ) || 'category' === ( $blocks['core/post-terms']['attrs']['term'] ?? '' ),
			'showTagLabels' => $has( 'newspack-blocks/content-loop-tag-labels' ),
			'showSubtitle'  => $has( 'newspack-block-theme/article-subtitle' ),
			'showExcerpt'   => $has( 'core/post-excerpt' ),
			'excerptLength' => (int) ( $blocks['core/post-excerpt']['attrs']['excerptLength'] ?? 55 ),
			'showReadMore'  => $has( 'core/read-more' ),
			'showAuthor'    => $has( 'newspack/byline', 'core/post-author', 'core/post-author-name' ),
			'showAvatar'    => $has( 'newspack/avatar', 'core/avatar' ),
			'showDate'      => $has( 'core/post-date' ),
			'typeScale'     => self::TYPE_SCALES[ $title['fontSize'] ?? '' ] ?? max( 2, 8 - (int) ( $title['level'] ?? 2 ) ),
			'imageShape'    => self::get_image_shape( (string) ( $image['attrs']['aspectRatio'] ?? '' ) ),
		];
		if ( ! empty( $blocks['core/read-more']['attrs']['content'] ) ) {
			$display['readMoreLabel'] = $blocks['core/read-more']['attrs']['content'];
		}

		if ( ! $image && $has( 'core/cover' ) ) {
			$display['mediaPosition'] = 'behind';
		} elseif ( ! empty( $image['column'] ) ) {
			$width                    = $image['column']['width'];
			$display['mediaPosition'] = $image['column']['side'];
			$display['imageScale']    = $width <= 29 ? 1 : ( $width <= 41 ? 2 : ( $width <= 62 ? 3 : 4 ) );
			$display['mobileStack']   = $image['column']['stacks'];
		}

		$layout = $item['attrs']['layout'] ?? [];
		if ( 'grid' === ( $layout['type'] ?? '' ) ) {
			$gaps                  = [
				'var:preset|spacing|20' => 1,
				'var:preset|spacing|30' => 2,
			];
			$display['postLayout'] = 'grid';
			$display['columns']    = min( 6, max( 1, (int) ( $layout['columnCount'] ?? 3 ) ) );
			$display['colGap']     = $gaps[ $item['attrs']['style']['spacing']['blockGap'] ?? '' ] ?? 3;
		}

		$wrapper = array_intersect_key( $attributes, array_flip( [ 'align', 'className', 'textColor' ] ) );
		if ( in_array( 'is-style-borders', explode( ' ', $item['attrs']['className'] ?? '' ), true ) ) {
			$wrapper['className'] = trim( ( $wrapper['className'] ?? '' ) . ' is-style-borders' );
		}
		return $wrapper + array_intersect_key( $display + $attributes, $supported );
	}

	/**
	 * The first version's image shape for an aspect ratio.
	 *
	 * @param string $ratio Aspect ratio, such as 3/2.
	 * @return string
	 */
	private static function get_image_shape( $ratio ) {
		$parts = array_map( 'floatval', explode( '/', $ratio ) );
		$value = $parts[0] / ( empty( $parts[1] ) ? 1 : $parts[1] );
		if ( $value <= 0 ) {
			return 'uncropped';
		}
		if ( $value > 1 ) {
			return 'landscape';
		}
		return $value < 1 ? 'portrait' : 'square';
	}

	/**
	 * The first block of each type in the item, at any depth, with the column that holds it.
	 *
	 * @param array[]    $blocks Parsed blocks.
	 * @param array|null $column The column the blocks are in, if any.
	 * @return array[] Each with `attrs` and `column`, keyed by block name.
	 */
	private static function get_item_blocks( $blocks, $column = null ) {
		$found = [];
		foreach ( $blocks as $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue;
			}
			if ( 'core/pattern' === $block['blockName'] ) {
				$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( $block['attrs']['slug'] ?? '' );
				$found  += self::get_item_blocks( \parse_blocks( $pattern['content'] ?? '' ), $column );
				continue;
			}
			$found[ $block['blockName'] ] ??= [
				'attrs'  => $block['attrs'],
				'column' => $column,
			];
			if ( 'core/columns' !== $block['blockName'] ) {
				$found += self::get_item_blocks( $block['innerBlocks'], $column );
				continue;
			}
			$is_reversed = str_contains( $block['attrs']['className'] ?? '', 'is-style-first-col-to-second' );
			foreach ( $block['innerBlocks'] as $index => $inner_block ) {
				$found += self::get_item_blocks(
					[ $inner_block ],
					[
						'side'   => ( 0 === $index ) === $is_reversed ? 'right' : 'left',
						'width'  => (float) ( $inner_block['attrs']['width'] ?? 50 ),
						'stacks' => (bool) ( $block['attrs']['isStackedOnMobile'] ?? true ),
					]
				);
			}
		}
		return $found;
	}
}
