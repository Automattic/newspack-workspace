<?php
/**
 * Content Loop v2: a Content Loop whose items are built from child blocks.
 *
 * @package Newspack_Content_Blocks
 */

namespace Newspack_Content_Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and renders the Content Loop v2 parent and item template blocks.
 */
final class Content_Loop {
	const PARENT_BLOCK = 'newspack-blocks/content-loop';

	const ITEM_BLOCK = 'newspack-blocks/content-loop-item';

	const LOOP_POST_IDS_CONTEXT = 'newspack-blocks/loopPostIds';

	/**
	 * Add hooks.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'register_blocks' ] );
		add_filter( 'block_type_metadata', [ __CLASS__, 'filter_block_metadata' ] );
	}

	/**
	 * Whether Content Loop v2 is turned on for this site.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		/**
		 * Turns on the Content Loop v2 blocks.
		 *
		 * @constant NEWSPACK_CONTENT_LOOP_V2
		 * @type bool
		 * @default false
		 * @status draft
		 * @example define( 'NEWSPACK_CONTENT_LOOP_V2', true );
		 */
		return defined( 'NEWSPACK_CONTENT_LOOP_V2' ) && NEWSPACK_CONTENT_LOOP_V2;
	}

	/**
	 * Register both blocks. They are registered with the flag off too, so saved
	 * content keeps a render callback that prints nothing.
	 */
	public static function register_blocks() {
		register_block_type(
			NEWSPACK_CONTENT_BLOCKS_PLUGIN_DIR . 'src/blocks/content-loop',
			[
				'render_callback'   => [ __CLASS__, 'render_parent' ],
				'skip_inner_blocks' => true,
			]
		);
		register_block_type(
			NEWSPACK_CONTENT_BLOCKS_PLUGIN_DIR . 'src/blocks/content-loop-item',
			[
				'render_callback'   => [ __CLASS__, 'render_item' ],
				'skip_inner_blocks' => true,
			]
		);
	}

	/**
	 * Blocks an item template may hold, at any depth. Blocks that aren't
	 * registered, such as the Newspack people blocks without newspack-plugin,
	 * are left out.
	 *
	 * @return string[]
	 */
	public static function get_allowed_child_blocks() {
		$blocks = [
			'core/post-title',
			'core/post-featured-image',
			'core/post-excerpt',
			'core/post-date',
			'core/post-terms',
			'core/read-more',
			'core/group',
			'core/columns',
			'core/column',
			'core/cover',
			'core/separator',
			'core/spacer',
			'core/paragraph',
			'core/heading',
			'newspack/byline',
			'newspack/avatar',
			'newspack/featured-image-caption',
			'newspack-block-theme/article-subtitle',
		];

		/**
		 * Filters the blocks a Content Loop v2 item template may hold.
		 *
		 * @param string[] $blocks Block names.
		 */
		$blocks   = (array) apply_filters( 'newspack_content_blocks_loop_allowed_blocks', $blocks );
		$registry = \WP_Block_Type_Registry::get_instance();
		return array_values(
			array_unique(
				array_filter(
					$blocks,
					function ( $name ) use ( $registry ) {
						return is_string( $name ) && $registry->is_registered( $name );
					}
				)
			)
		);
	}

	/**
	 * Hide both blocks from the inserter while the flag is off. Done on the
	 * metadata, because `supports` passed to `register_block_type` would replace
	 * the whole block.json `supports`.
	 *
	 * @param array $metadata Block metadata from block.json.
	 * @return array
	 */
	public static function filter_block_metadata( $metadata ) {
		if ( ! isset( $metadata['name'] ) || ! in_array( $metadata['name'], [ self::PARENT_BLOCK, self::ITEM_BLOCK ], true ) ) {
			return $metadata;
		}
		if ( ! self::is_enabled() ) {
			$metadata['supports']             = $metadata['supports'] ?? [];
			$metadata['supports']['inserter'] = false;
		}
		return $metadata;
	}

	/**
	 * Render the parent block: run the query, then render the item template with
	 * the IDs of the posts it found.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Saved inner content, unused.
	 * @param \WP_Block $block      Block instance.
	 * @return string
	 */
	public static function render_parent( $attributes, $content, $block ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		if ( ! self::is_enabled() || is_feed() || Blocks::is_rest_revision_or_autosave_render() ) {
			return '';
		}
		if ( Contextual_Query::hides_on_paged( $attributes ) && Contextual_Query::is_paged_view() ) {
			return '';
		}

		$inner_blocks = $block->parsed_block['innerBlocks'] ?? [];
		if ( ! in_array( self::ITEM_BLOCK, array_column( $inner_blocks, 'blockName' ), true ) ) {
			return '';
		}

		$is_contextual = Contextual_Query::is_contextual( $attributes );
		if ( $is_contextual ) {
			$attributes = Contextual_Query::with_stack_order( $attributes );
			Contextual_Query::get_block_paging( $attributes );
		}
		$query = new \WP_Query( Blocks::build_articles_query( $attributes, self::PARENT_BLOCK ) );
		if ( $is_contextual ) {
			Contextual_Query::mark_rendered( $attributes );
		}
		if ( ! $query->have_posts() ) {
			if ( $is_contextual && Contextual_Query::claim_no_results_message() ) {
				return sprintf(
					'<div %1$s><p class="wpnbha__no-results">%2$s</p></div>',
					get_block_wrapper_attributes( [ 'class' => 'is-empty' ] ),
					esc_html__( 'Nothing matched your search. Try different or fewer words.', 'newspack-content-blocks' )
				);
			}
			return '';
		}
		if ( $is_contextual ) {
			Contextual_Query::mark_results_shown();
		}

		$post_ids = array_map( 'intval', wp_list_pluck( $query->posts, 'ID' ) );

		if ( Blocks::should_deduplicate_block( $attributes ) ) {
			global $newspack_blocks_post_id;
			foreach ( $post_ids as $post_id ) {
				$newspack_blocks_post_id[ $post_id ] = $is_contextual ? Contextual_Query::DEDUP_MARKER : true;
			}
		}

		if ( self::uses_featured_image( $inner_blocks ) ) {
			update_post_thumbnail_cache( $query );
		}

		$context = array_merge( $block->context, [ self::LOOP_POST_IDS_CONTEXT => $post_ids ] );
		$items   = '';
		foreach ( $inner_blocks as $inner_block ) {
			$items .= ( new \WP_Block( $inner_block, $context ) )->render();
		}

		return sprintf(
			'<div %1$s><div data-posts data-current-post-id="%2$d">%3$s</div></div>',
			get_block_wrapper_attributes(),
			is_singular() ? get_the_ID() : 0,
			$items
		);
	}

	/**
	 * Render the item template block once per post, with each post's ID and type
	 * as block context, the way core's Post Template does.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Saved inner content, unused.
	 * @param \WP_Block $block      Block instance.
	 * @return string
	 */
	public static function render_item( $attributes, $content, $block ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		$post_ids = $block->context[ self::LOOP_POST_IDS_CONTEXT ] ?? [];
		if ( ! self::is_enabled() || empty( $post_ids ) || ! is_array( $post_ids ) ) {
			return '';
		}

		$template = $block->parsed_block;

		// A name with no block type renders no block supports for the copies.
		$template['blockName'] = 'core/null';

		// Only the child blocks repeat per post, never markup saved between them.
		$template['innerContent'] = array_fill( 0, count( $template['innerBlocks'] ), null );

		$previous_post = $GLOBALS['post'] ?? null;
		$items         = '';
		foreach ( $post_ids as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post ) {
				continue;
			}
			$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			setup_postdata( $post );

			$post_type      = $post->post_type;
			$filter_context = static function ( $context ) use ( $post_id, $post_type ) {
				$context['postType'] = $post_type;
				$context['postId']   = $post_id;
				return $context;
			};

			add_filter( 'render_block_context', $filter_context, 1 );
			$item_content = ( new \WP_Block( $template ) )->render( [ 'dynamic' => false ] );
			remove_filter( 'render_block_context', $filter_context, 1 );

			$items .= sprintf(
				'<article data-post-id="%1$d" class="%2$s">%3$s</article>',
				$post_id,
				esc_attr( implode( ' ', get_post_class( 'newspack-content-loop__item', $post ) ) ),
				$item_content
			);
		}

		$GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		if ( $previous_post ) {
			setup_postdata( $previous_post );
		}

		return sprintf( '<div %1$s>%2$s</div>', get_block_wrapper_attributes(), $items );
	}

	/**
	 * Whether any block in the tree shows the featured image, so its thumbnails
	 * can be loaded in one query. Mirrors core's Post Template check.
	 *
	 * @param array[] $parsed_blocks Parsed blocks.
	 * @return bool
	 */
	private static function uses_featured_image( array $parsed_blocks ) {
		foreach ( $parsed_blocks as $parsed_block ) {
			if ( 'core/post-featured-image' === $parsed_block['blockName'] ) {
				return true;
			}
			if ( 'core/cover' === $parsed_block['blockName'] && ! empty( $parsed_block['attrs']['useFeaturedImage'] ) ) {
				return true;
			}
			if ( ! empty( $parsed_block['innerBlocks'] ) && self::uses_featured_image( $parsed_block['innerBlocks'] ) ) {
				return true;
			}
		}
		return false;
	}
}
