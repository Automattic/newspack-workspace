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

	const LOAD_MORE_BLOCK = 'newspack-blocks/content-loop-load-more';

	const LOOP_POST_IDS_CONTEXT = 'newspack-blocks/loopPostIds';

	const LOAD_MORE_URL_CONTEXT = 'newspack-blocks/loadMoreUrl';

	const INFINITE_SCROLL_CONTEXT = 'newspack-blocks/infiniteScroll';

	const REST_ROUTE = 'newspack-content-blocks/v1/content-loop';

	const PATTERN_CATEGORY = 'newspack-content-loop-v2';

	const PATTERNS_TRANSIENT = 'newspack_content_loop_v2_patterns';

	const REPLACEMENTS_TRANSIENT = 'newspack_content_loop_v2_replacements';

	const PATTERNS = [
		'featured-story-with-grid',
		'lead-story-beside-image',
		'lead-over-image',
		'grid',
		'mosaic',
		'lead-and-headlines',
		'alternating-image-and-text',
		'ruled-columns',
		'numbered-headlines',
		'compact-list-with-small-thumbnails',
		'featured-story-with-numbered-rail',
	];

	/**
	 * Whether a v2 block with posts has rendered in this request. The first one
	 * gets its first image loaded with high priority.
	 *
	 * @var bool
	 */
	private static $has_rendered_posts = false;

	/**
	 * How many Post Content blocks are rendering, so a v2 block knows whether it
	 * lives in the post's content or the block template.
	 *
	 * @var int
	 */
	private static $post_content_depth = 0;

	/**
	 * Add hooks.
	 */
	public static function init(): void {
		add_action( 'init', [ __CLASS__, 'register_blocks' ] );
		add_filter( 'block_type_metadata', [ __CLASS__, 'filter_block_metadata' ] );
		add_filter( 'render_block_data', [ __CLASS__, 'enter_post_content' ] );
		add_filter( 'render_block_core/post-content', [ __CLASS__, 'leave_post_content' ] );
		// Late, so blocks other plugins register on init count as available.
		add_action( 'init', [ __CLASS__, 'register_patterns' ], 100 );
	}

	/**
	 * Note that a Post Content block starts rendering.
	 *
	 * @param array $parsed_block Parsed block.
	 * @return array
	 */
	public static function enter_post_content( array $parsed_block ): array {
		if ( 'core/post-content' === ( $parsed_block['blockName'] ?? '' ) ) {
			++self::$post_content_depth;
		}
		return $parsed_block;
	}

	/**
	 * Note that a Post Content block finished rendering.
	 *
	 * @param string $block_content Rendered block.
	 * @return string
	 */
	public static function leave_post_content( $block_content ) {
		self::$post_content_depth = max( 0, self::$post_content_depth - 1 );
		return $block_content;
	}

	/**
	 * Where a v2 block rendering now lives: in the content of the post being
	 * viewed, or in the block template. A block in the template names no post,
	 * so its cached markup serves every post that template shows; contextual
	 * blocks, never cached, still name it for their place among the post's
	 * contextual blocks.
	 *
	 * @return array{source: string, post_id: int, template: string}
	 */
	public static function get_location(): array {
		global $_wp_current_template_id;
		$template = is_string( $_wp_current_template_id ) ? $_wp_current_template_id : '';
		$source   = '' === $template || self::$post_content_depth > 0 ? 'post' : 'template';
		return [
			'source'   => $source,
			'post_id'  => 'post' === $source && is_singular() ? (int) get_queried_object_id() : 0,
			'template' => $template,
		];
	}

	/**
	 * Register the Content Loop v2 patterns. The layout picker finds them in
	 * two ways: patterns that are one loop list the parent block in
	 * `blockTypes`, and patterns made of several loops reach it through the
	 * `newspack-content-loop-v2` category. A pattern that uses a block this
	 * site lacks is left out.
	 *
	 * Only where v2 is available: elsewhere the inserter does not offer them,
	 * and a Pattern block can only reference one from a block template, which
	 * belongs to the active theme, so to Newspack Block Theme or a child of it.
	 * Where available they are registered on every request, front end
	 * included, for those templates.
	 */
	public static function register_patterns(): void {
		if ( ! function_exists( 'register_block_pattern' ) || ! self::is_available() ) {
			return;
		}
		self::register_pattern_category();
		$block_types = \WP_Block_Type_Registry::get_instance();
		$patterns    = \WP_Block_Patterns_Registry::get_instance();
		$prepared    = self::get_prepared_patterns();
		foreach ( self::PATTERNS as $slug ) {
			$name = 'newspack/content-loop-v2-' . $slug;
			if ( $patterns->is_registered( $name ) || ! isset( $prepared[ $slug ] ) ) {
				continue;
			}
			foreach ( $prepared[ $slug ]['blocks'] as $block_name ) {
				if ( ! $block_types->is_registered( $block_name ) ) {
					continue 2;
				}
			}
			$pattern            = require NEWSPACK_CONTENT_BLOCKS_PLUGIN_DIR . 'src/block-patterns/content-loop-v2/' . $slug . '.php';
			$pattern['content'] = $prepared[ $slug ]['content'];
			register_block_pattern( $name, $pattern );
		}
	}

	/**
	 * The transient holding the prepared patterns for the current locale. Each
	 * locale keeps its own, as patterns carry translated text.
	 *
	 * @return string
	 */
	public static function get_patterns_transient(): string {
		return self::PATTERNS_TRANSIENT . '_' . determine_locale();
	}

	/**
	 * Register the pattern category of the Content Loop v2 patterns, which the
	 * Homepage Posts patterns join where v2 is available.
	 */
	public static function register_pattern_category(): void {
		register_block_pattern_category(
			self::PATTERN_CATEGORY,
			[ 'label' => __( 'Newspack Content Loop', 'newspack-content-blocks' ) ]
		);
	}

	/**
	 * Each pattern's markup, without the label blocks this site can't show, and
	 * the blocks it uses. Kept in a transient, as preparing them means parsing
	 * every pattern.
	 *
	 * @return array<string, array{content: string, blocks: string[]}> By pattern slug.
	 */
	private static function get_prepared_patterns(): array {
		$dir                = NEWSPACK_CONTENT_BLOCKS_PLUGIN_DIR . 'src/block-patterns/content-loop-v2/';
		$unavailable_labels = array_values( array_diff( Content_Loop_Labels::BLOCKS, Content_Loop_Labels::get_available_blocks() ) );
		$modified           = [];
		foreach ( self::PATTERNS as $slug ) {
			$modified[] = (int) filemtime( $dir . $slug . '.php' );
		}
		$hash   = md5( wp_json_encode( [ NEWSPACK_CONTENT_BLOCKS_VERSION, self::PATTERNS, $modified, $unavailable_labels ] ) );
		$cached = get_transient( self::get_patterns_transient() );
		if ( is_array( $cached ) && ( $cached['hash'] ?? '' ) === $hash && is_array( $cached['patterns'] ?? null ) ) {
			return $cached['patterns'];
		}

		$prepared = [];
		foreach ( self::PATTERNS as $slug ) {
			$pattern            = require $dir . $slug . '.php';
			$content            = Content_Loop_Labels::strip_blocks( $pattern['content'], $unavailable_labels );
			$prepared[ $slug ] = [
				'content' => $content,
				'blocks'  => self::get_block_names( parse_blocks( $content ) ),
			];
		}
		set_transient(
			self::get_patterns_transient(),
			[
				'hash'     => $hash,
				'patterns' => $prepared,
			],
			WEEK_IN_SECONDS
		);
		return $prepared;
	}

	/**
	 * Names of all blocks in a parsed block tree.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return string[]
	 */
	private static function get_block_names( array $blocks ) {
		$names = [];
		foreach ( $blocks as $block ) {
			if ( ! empty( $block['blockName'] ) ) {
				$names[ $block['blockName'] ] = true;
			}
			foreach ( self::get_block_names( $block['innerBlocks'] ?? [] ) as $name ) {
				$names[ $name ] = true;
			}
		}
		return array_keys( $names );
	}

	/**
	 * Pattern markup with its Content Loop v1 blocks swapped for v2 ones, where
	 * v2 is available, and without the label blocks this site can't show.
	 * Elsewhere the markup is returned as it is. The v2 block of each v1 block
	 * comes from the Homepage Posts patterns' replacements, plus the caller's
	 * own, which win where both have one.
	 *
	 * @param string $content      Pattern markup.
	 * @param string $replacements Path of a PHP file returning the caller's own replacements: the v2 markup of each v1 block, keyed by the v1 block markup.
	 * @return string
	 */
	public static function replace_v1_blocks( string $content, string $replacements = '' ): string {
		static $loaded = [];
		if ( ! self::is_available() ) {
			return $content;
		}
		$key = $replacements . '|' . determine_locale();
		if ( ! isset( $loaded[ $key ] ) ) {
			$loaded[ $key ] = self::get_prepared_replacements( NEWSPACK_CONTENT_BLOCKS_PLUGIN_DIR . 'src/block-patterns/homepage-posts-v2.php' );
			if ( '' !== $replacements ) {
				$loaded[ $key ] = self::get_prepared_replacements( $replacements ) + $loaded[ $key ];
			}
		}
		return strtr( $content, $loaded[ $key ] );
	}

	/**
	 * A replacements file's v2 blocks, without the label blocks this site can't
	 * show.
	 *
	 * @param string $file Path of the replacements file.
	 * @return array<string, string> v2 markup, by v1 block markup.
	 */
	private static function get_prepared_replacements( string $file ): array {
		return Content_Loop_Labels::strip_unavailable_blocks( require $file, self::REPLACEMENTS_TRANSIENT . '_' . md5( $file ) );
	}

	/**
	 * Whether this site offers Content Loop v2 in the inserter: it runs Newspack
	 * Block Theme or a child of it. Saved v2 blocks render and edit either way.
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		/**
		 * Filters whether the site offers Content Loop v2 in the inserter, with
		 * its patterns, in place of the Content Loop v1 block. It also selects
		 * the cache strategy. Saved v2 blocks render either way.
		 *
		 * @param bool $available Whether the active theme is Newspack Block Theme or a child of it.
		 */
		return (bool) apply_filters( 'newspack_content_blocks_content_loop_v2_available', 'newspack-block-theme' === get_template() );
	}

	/**
	 * Register the parent, item template and Load more blocks, on every site, so
	 * saved v2 content renders whatever the theme.
	 */
	public static function register_blocks(): void {
		wp_register_style(
			'newspack-content-blocks-content-loop',
			plugins_url( 'dist/content-loop/view.css', NEWSPACK_CONTENT_BLOCKS_PLUGIN_FILE ),
			[],
			Blocks::asset_version( 'content-loop/view' )
		);
		wp_style_add_data( 'newspack-content-blocks-content-loop', 'rtl', 'replace' );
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
		register_block_type(
			NEWSPACK_CONTENT_BLOCKS_PLUGIN_DIR . 'src/blocks/content-loop-load-more',
			[ 'render_callback' => [ __CLASS__, 'render_load_more' ] ]
		);
	}

	/**
	 * Blocks an item template may hold, at any depth. Blocks that aren't
	 * registered, such as the Newspack people blocks without newspack-plugin,
	 * are left out.
	 *
	 * @return string[]
	 */
	public static function get_allowed_child_blocks(): array {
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
		$blocks = array_merge( $blocks, Content_Loop_Labels::get_available_blocks() );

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
	 * Hide the v2 blocks from the inserter where v2 is not available. Done on the
	 * metadata, because `supports` passed to `register_block_type` would replace
	 * the whole block.json `supports`.
	 *
	 * @param array $metadata Block metadata from block.json.
	 * @return array
	 */
	public static function filter_block_metadata( array $metadata ): array {
		if ( ! isset( $metadata['name'] ) || ! in_array( $metadata['name'], array_merge( [ self::PARENT_BLOCK, self::ITEM_BLOCK ], Content_Loop_Labels::BLOCKS ), true ) ) {
			return $metadata;
		}
		if ( ! self::is_available() ) {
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
	public static function render_parent( array $attributes, string $content, \WP_Block $block ): string { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		if ( is_feed() || Blocks::is_rest_revision_or_autosave_render() ) {
			return '';
		}
		// Cap as Load More and the contextual page math do, so all three agree on the block's page size.
		$attributes['postsToShow'] = Blocks::cap_posts_to_show( $attributes['postsToShow'] ?? 3 );

		if ( Contextual_Query::hides_on_paged( $attributes ) && Contextual_Query::is_paged_view() ) {
			return '';
		}

		$inner_blocks = $block->parsed_block['innerBlocks'] ?? [];
		if ( ! in_array( self::ITEM_BLOCK, array_column( $inner_blocks, 'blockName' ), true ) ) {
			return '';
		}

		$is_contextual = Contextual_Query::is_contextual( $attributes );
		$paging        = null;
		if ( $is_contextual ) {
			$attributes = Contextual_Query::with_stack_order( $attributes );
			$paging     = Contextual_Query::get_block_paging( $attributes );
		}
		$query_args = Blocks::build_articles_query( $attributes, self::PARENT_BLOCK );
		$query      = new \WP_Query( $query_args );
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

		self::prime_items( $query, $inner_blocks );

		$prioritize_image = ! self::$has_rendered_posts && wp_high_priority_element_flag();
		self::$has_rendered_posts = true;
		if ( $prioritize_image ) {
			add_filter( 'wp_get_attachment_image_attributes', [ __CLASS__, 'prioritize_image' ], 20 );
		}

		$context   = array_merge( $block->context, [ self::LOOP_POST_IDS_CONTEXT => $post_ids ] );
		$before    = '';
		$items     = '';
		$after     = '';
		$is_item   = false;
		$load_more = null;
		foreach ( $inner_blocks as $inner_block ) {
			if ( self::LOAD_MORE_BLOCK === $inner_block['blockName'] ) {
				$load_more = $inner_block;
				continue;
			}
			$html = self::render_child( $inner_block, $context, $block );
			if ( self::ITEM_BLOCK === $inner_block['blockName'] ) {
				$items  .= $html;
				$is_item = true;
			} elseif ( ! $is_item ) {
				$before .= $html;
			} else {
				$after .= $html;
			}
		}

		remove_filter( 'wp_get_attachment_image_attributes', [ __CLASS__, 'prioritize_image' ], 20 );

		$next_url = $load_more ? self::get_load_more_url( $attributes, $query, $query_args, $paging ) : '';
		$button   = '';
		if ( $next_url ) {
			$load_more_context = array_merge(
				$block->context,
				[
					self::LOAD_MORE_URL_CONTEXT   => $next_url,
					self::INFINITE_SCROLL_CONTEXT => ! empty( $attributes['infiniteScroll'] ),
				]
			);
			$button = self::render_child( $load_more, $load_more_context, $block );
		}
		if ( $button ) {
			Blocks::enqueue_view_assets( 'content-loop', 'defer' );
		}

		return sprintf(
			'<div %1$s>%2$s<div data-posts data-current-post-id="%3$d">%4$s</div>%5$s%6$s</div>',
			get_block_wrapper_attributes( $button ? [ 'class' => 'has-more-button' ] : [] ),
			$before,
			is_singular() && Blocks::should_deduplicate_block( $attributes ) ? (int) get_queried_object_id() : 0,
			$items,
			$after,
			$button
		);
	}

	/**
	 * Render a child of the parent block the way core renders inner blocks,
	 * through the filters that let plugins skip, change or give context to it.
	 *
	 * @param array     $parsed_block Parsed child block.
	 * @param array     $context      Context available to the child.
	 * @param \WP_Block $parent_block Parent block instance.
	 * @return string
	 */
	private static function render_child( array $parsed_block, array $context, \WP_Block $parent_block ): string {
		$child = new \WP_Block( $parsed_block, $context );

		/** This filter is documented in wp-includes/blocks.php */
		$pre_render = apply_filters( 'pre_render_block', null, $child->parsed_block, $parent_block );
		if ( null !== $pre_render ) {
			return (string) $pre_render;
		}

		$source_block  = $child->parsed_block;
		$child_context = $child->context;

		/** This filter is documented in wp-includes/blocks.php */
		$child->parsed_block = apply_filters( 'render_block_data', $child->parsed_block, $source_block, $parent_block );

		/** This filter is documented in wp-includes/blocks.php */
		$child->context = apply_filters( 'render_block_context', $child->context, $child->parsed_block, $parent_block );

		if ( $child->context !== $child_context ) {
			$child->refresh_context_dependents();
		} elseif ( $child->parsed_block !== $source_block ) {
			$child->refresh_parsed_block_dependents();
		}
		return $child->render();
	}

	/**
	 * Render the Load more block: its Button block as a `<button>` that names the
	 * next posts' URL, with the loading spinner, an alert for failed loads and
	 * the live region the Load more script writes to. Nothing when the loop has
	 * no more posts, or its Button block has no text.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Rendered Buttons block.
	 * @param \WP_Block $block      Block instance.
	 * @return string
	 */
	public static function render_load_more( array $attributes, string $content, \WP_Block $block ): string { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		$url = $block->context[ self::LOAD_MORE_URL_CONTEXT ] ?? '';
		if ( ! is_string( $url ) || '' === $url ) {
			return '';
		}
		$processor = new \WP_HTML_Tag_Processor( $content );
		if ( ! $processor->next_tag( 'button' ) ) {
			return '';
		}
		$processor->set_attribute( 'type', 'button' );
		$processor->set_attribute( 'data-next', esc_url_raw( $url ) );
		if ( ! empty( $block->context[ self::INFINITE_SCROLL_CONTEXT ] ) ) {
			$processor->set_attribute( 'data-infinite-scroll', 'true' );
		}
		$html = preg_replace(
			'#(<button\b[^>]*>)(.*?)(</button>)#s',
			'$1<span class="label">$2</span><span class="loading"></span>$3',
			$processor->get_updated_html(),
			1
		);

		return sprintf(
			'<div %1$s>%2$s<p class="error" role="alert" data-message="%3$s"></p><p class="status" role="status" aria-live="polite" data-loading="%4$s" data-loaded="%5$s" data-end="%6$s" data-loaded-end="%7$s"></p></div>',
			get_block_wrapper_attributes(),
			$html,
			esc_attr__( "Couldn't load more. Try again.", 'newspack-content-blocks' ),
			esc_attr__( 'Loading more posts', 'newspack-content-blocks' ),
			esc_attr__( 'More posts loaded', 'newspack-content-blocks' ),
			esc_attr__( 'No more posts', 'newspack-content-blocks' ),
			esc_attr__( 'More posts loaded. No more posts.', 'newspack-content-blocks' )
		);
	}

	/**
	 * Account for a v2 block served from the block cache: it counts as a loop
	 * with posts, and if it has a Load more button, the button's script loads.
	 * The cached additions can miss that script when a block above had already
	 * enqueued it. Its image keeps the high fetch priority only while nothing
	 * else on the page has taken it; otherwise it loads lazily, as it would
	 * have rendered. The Separator block's stylesheet loads for the separators
	 * printed between posts, which aren't in the parsed block.
	 *
	 * @param string $html Cached block markup.
	 * @return string Markup to serve.
	 */
	public static function note_cached_render( string $html ): string {
		$is_first                 = ! self::$has_rendered_posts && wp_high_priority_element_flag();
		self::$has_rendered_posts = true;
		if ( str_contains( $html, ' data-next="' ) ) {
			Blocks::enqueue_view_assets( 'content-loop', 'defer' );
		}
		if ( str_contains( $html, 'wp-block-separator' ) && wp_style_is( 'wp-block-separator', 'registered' ) ) {
			wp_enqueue_style( 'wp-block-separator' );
		}
		if ( ! str_contains( $html, 'fetchpriority="high"' ) ) {
			return $html;
		}
		if ( $is_first ) {
			wp_high_priority_element_flag( false );
			return $html;
		}
		$processor = new \WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( 'img' ) ) {
			if ( 'high' === $processor->get_attribute( 'fetchpriority' ) ) {
				$processor->remove_attribute( 'fetchpriority' );
				$processor->set_attribute( 'loading', 'lazy' );
			}
		}
		return $processor->get_updated_html();
	}

	/**
	 * Load an image first: high fetch priority, no lazy loading. Used once, on
	 * the first image of the first v2 block, which is likely the page's lead.
	 *
	 * @param array $attr Image attributes.
	 * @return array
	 */
	public static function prioritize_image( array $attr ): array {
		remove_filter( 'wp_get_attachment_image_attributes', [ __CLASS__, 'prioritize_image' ], 20 );
		unset( $attr['loading'] );
		$attr['fetchpriority'] = 'high';
		if ( isset( $attr['sizes'] ) && is_string( $attr['sizes'] ) ) {
			$attr['sizes'] = preg_replace( '/^\s*auto\s*,\s*/i', '', $attr['sizes'] );
		}
		wp_high_priority_element_flag( false );
		return $attr;
	}

	/**
	 * URL of the block's first Load more request, or '' when it has no more posts
	 * to load. It names the block and where it lives, never its settings: the
	 * route reads those from saved content.
	 *
	 * @param array      $attributes Block attributes, with the stack order applied.
	 * @param \WP_Query  $query      The block's query.
	 * @param array      $query_args Arguments of the block's query.
	 * @param array|null $paging     Contextual paging of the block, if contextual.
	 * @return string
	 */
	private static function get_load_more_url( array $attributes, \WP_Query $query, array $query_args, ?array $paging ) {
		if ( empty( $attributes['moreButton'] ) || empty( $attributes['loopId'] ) || ! is_string( $attributes['loopId'] ) || -1 === (int) get_option( 'blog_public' ) ) {
			return '';
		}
		$location = self::get_location();
		$params   = [
			'loop_id'  => $attributes['loopId'],
			'post_id'  => null !== $paging && is_singular() ? (int) get_queried_object_id() : $location['post_id'],
			'template' => $location['template'],
			'source'   => $location['source'],
		];

		if ( null !== $paging ) {
			// The template's Pagination block pages contextual blocks, so a Load more button would repeat the next page's posts.
			if ( ! is_singular() && Contextual_Query::template_has_pagination() ) {
				return '';
			}
			$offset      = (int) ( $query_args['offset'] ?? 0 );
			$deduplicate = Blocks::should_deduplicate_block( $attributes );
			if ( (int) $query->found_posts <= max( $offset + $query->post_count, $paging['page_end'] ) ) {
				return '';
			}
			$params['contextualQuery'] = Contextual_Query::get_request_context();
			if ( $deduplicate && is_singular() ) {
				global $newspack_blocks_all_specific_posts_ids;
				$params['contextualQuery']['skip_ids'] = array_values( array_map( 'intval', (array) $newspack_blocks_all_specific_posts_ids ) );
			}
			$params['contextualOffset'] = $deduplicate ? $paging['page_start'] : $offset;
			if ( $params['contextualOffset'] > Load_More::MAX_CONTEXTUAL_OFFSET ) {
				return '';
			}
		} elseif ( $query->max_num_pages < 2 ) {
			return '';
		}

		if ( ! REST\Content_Loop_Controller::can_find_block( $params['post_id'], $params['template'], $params['source'], $params['loop_id'] ) ) {
			return '';
		}

		return add_query_arg( map_deep( $params, 'rawurlencode' ), rest_url( self::REST_ROUTE ) );
	}

	/**
	 * The Separator block printed between posts when the item template has the
	 * Borders style and stacks its posts, or '' when it doesn't. A grid or a row
	 * would give the separator a cell or a column of its own.
	 *
	 * @param array $item_block Parsed item template block.
	 * @return string
	 */
	public static function get_item_separator( array $item_block ): string {
		$attributes = $item_block['attrs'] ?? [];
		$classes    = preg_split( '/\s+/', is_string( $attributes['className'] ?? null ) ? $attributes['className'] : '' );
		if ( ! in_array( 'is-style-borders', $classes, true ) ) {
			return '';
		}
		$layout = $attributes['layout'] ?? null;
		if ( ! is_array( $layout ) ) {
			$block_type = \WP_Block_Type_Registry::get_instance()->get_registered( self::ITEM_BLOCK );
			$layout     = $block_type->supports['layout']['default'] ?? [];
		}
		$type   = $layout['type'] ?? 'default';
		$stacks = 'flex' === $type ? 'vertical' === ( $layout['orientation'] ?? 'horizontal' ) : in_array( $type, [ 'default', 'constrained' ], true );
		if ( ! $stacks ) {
			return '';
		}
		$separator = '<hr class="wp-block-separator has-alpha-channel-opacity is-style-wide"/>';
		return render_block(
			[
				'blockName'    => 'core/separator',
				'attrs'        => [ 'className' => 'is-style-wide' ],
				'innerBlocks'  => [],
				'innerHTML'    => $separator,
				'innerContent' => [ $separator ],
			]
		);
	}

	/**
	 * Render the item template once per post, each in an article carrying the
	 * post ID. Shared by the page and the Load more route, so both print the
	 * same markup. With the Borders style, a Separator block goes between posts.
	 *
	 * @param int[] $post_ids       Post IDs.
	 * @param array $item_block     Parsed item template block.
	 * @param bool  $follows_a_post Whether the posts follow one already shown, so the first gets a separator too.
	 * @return string
	 */
	public static function render_items( array $post_ids, array $item_block, bool $follows_a_post = false ): string {
		$template              = $item_block;
		$template['blockName'] = 'core/null';
		$inner_blocks          = $template['innerBlocks'] ?? [];

		// Only the child blocks repeat per post, never markup saved between them.
		$template['innerContent'] = array_fill( 0, count( $inner_blocks ), null );

		$separator     = self::get_item_separator( $item_block );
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
			try {
				$item_content = ( new \WP_Block( $template ) )->render( [ 'dynamic' => false ] );
			} finally {
				remove_filter( 'render_block_context', $filter_context, 1 );
			}

			if ( '' !== $items || $follows_a_post ) {
				$items .= $separator;
			}
			$items .= sprintf(
				'<article data-post-id="%1$d" class="%2$s">%3$s</article>',
				$post_id,
				esc_attr( implode( ' ', get_post_class( 'newspack-content-loop__item', $post ) ) ),
				self::hide_repeated_image_links( $item_content )
			);
		}

		$GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		if ( $previous_post ) {
			setup_postdata( $previous_post );
		}
		return $items;
	}

	/**
	 * Take a post's image link out of the tab order and away from screen
	 * readers when the title links to the same page, so they meet one link per
	 * post, not two. An image without such a title link stays the way in.
	 *
	 * @param string $html Rendered item.
	 * @return string
	 */
	private static function hide_repeated_image_links( string $html ): string {
		$title_links = array_column( self::find_links_in( $html, 'wp-block-post-title' ), 'href' );
		if ( ! $title_links ) {
			return $html;
		}
		$image_links = array_filter(
			self::find_links_in( $html, 'wp-block-post-featured-image' ),
			fn( array $link ): bool => in_array( $link['href'], $title_links, true )
		);
		$positions   = array_column( $image_links, 'position' );
		$tags        = new \WP_HTML_Tag_Processor( $html );
		$position    = 0;
		while ( $positions && $tags->next_tag( 'a' ) ) {
			if ( in_array( $position++, $positions, true ) ) {
				$tags->set_attribute( 'tabindex', '-1' );
				$tags->set_attribute( 'aria-hidden', 'true' );
			}
		}
		return $tags->get_updated_html();
	}

	/**
	 * The links inside elements with a class.
	 *
	 * @param string $html       Markup.
	 * @param string $class_name Class of the elements to look in.
	 * @return array[] Each link's href, and its position among all the links.
	 */
	private static function find_links_in( string $html, string $class_name ): array {
		$tags      = new \WP_HTML_Tag_Processor( $html );
		$container = null;
		$position  = 0;
		$links     = [];
		while ( $tags->next_tag( [ 'tag_closers' => 'visit' ] ) ) {
			$tag = $tags->get_tag();
			if ( $tags->is_tag_closer() ) {
				$container = $tag === $container ? null : $container;
				continue;
			}
			if ( null === $container && $tags->has_class( $class_name ) ) {
				$container = $tag;
			}
			if ( 'A' === $tag ) {
				if ( null !== $container ) {
					$links[] = [
						'href'     => $tags->get_attribute( 'href' ),
						'position' => $position,
					];
				}
				++$position;
			}
		}
		return $links;
	}

	/**
	 * Find a v2 block by its loop ID in parsed blocks, following template parts,
	 * synced patterns and patterns.
	 *
	 * @param array  $blocks  Parsed blocks.
	 * @param string $loop_id Loop ID.
	 * @param int    $depth   Nesting depth of referenced content.
	 * @return array|null Parsed block.
	 */
	public static function find_block( array $blocks, string $loop_id, int $depth = 0 ): ?array {
		if ( '' === $loop_id || $depth > 10 ) {
			return null;
		}
		foreach ( $blocks as $block ) {
			if ( self::PARENT_BLOCK === $block['blockName'] && ( $block['attrs']['loopId'] ?? '' ) === $loop_id ) {
				return $block;
			}
			$referenced = Contextual_Query::get_referenced_content( $block );
			$found      = '' === $referenced ? null : self::find_block( parse_blocks( $referenced ), $loop_id, $depth + 1 );
			if ( ! $found && ! empty( $block['innerBlocks'] ) ) {
				$found = self::find_block( $block['innerBlocks'], $loop_id, $depth );
			}
			if ( $found ) {
				return $found;
			}
		}
		return null;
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
	public static function render_item( array $attributes, string $content, \WP_Block $block ): string { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		$post_ids = $block->context[ self::LOOP_POST_IDS_CONTEXT ] ?? [];
		if ( empty( $post_ids ) || ! is_array( $post_ids ) ) {
			return '';
		}

		$items = self::render_items( $post_ids, $block->parsed_block );

		return sprintf( '<div %1$s>%2$s</div>', get_block_wrapper_attributes(), $items );
	}

	/**
	 * Load in bulk what the item template reads for each post, so items don't
	 * look it up one post at a time: authors, and featured images if shown.
	 * The query already loaded the posts' meta and terms.
	 *
	 * @param \WP_Query $query        Query of the posts.
	 * @param array[]   $inner_blocks Parsed blocks of the item template, or of the parent.
	 */
	public static function prime_items( \WP_Query $query, array $inner_blocks ): void {
		if ( empty( $query->posts ) ) {
			return;
		}
		update_post_author_caches( $query->posts );
		if ( self::uses_featured_image( $inner_blocks ) ) {
			update_post_thumbnail_cache( $query );
		}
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
