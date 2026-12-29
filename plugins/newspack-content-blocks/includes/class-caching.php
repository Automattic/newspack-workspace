<?php
/**
 * Newspack block caching layer
 *
 * @package Newspack_Content_Blocks
 */

namespace Newspack_Content_Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Cache dynamic blocks for improved performance.
 */
class Caching {

	const CACHE_GROUP = 'newspack_blocks';

	/**
	 * Store the cache status for all blocks for this request.
	 *
	 * @var bool
	 */
	private static $can_serve_all_blocks_from_cache = true;

	/**
	 * Track visited reusable block IDs to spot recursion.
	 *
	 * @var array<int, bool>
	 */
	private static $visited_reusable_blocks = [];

	/**
	 * Store the current block index. This will be incremented with each cache reading,
	 * in order to add specificity to the cache key. The cache key consists of the
	 * hashed block attributes – which may be duplicated on a page – and a unique index.
	 * With index only, replacing the block would *not* invalidate cache, which is undesired.
	 * With hashed block attributes only, duplicated block configurations would result in
	 * duplication of rendered posts.
	 *
	 * @var int
	 */
	private static $current_block_index = 0;

	/**
	 * Where Content Loop v2 is available: how many blocks with each cache signature this
	 * request has rendered, so identical blocks on one page get keys of their own.
	 *
	 * @var array<string, int>
	 */
	private static $occurrences = [];

	/**
	 * Where Content Loop v2 is available: blocks being rendered after a cache miss, by
	 * render ID, each with its key and what the request held before its render,
	 * so what it adds can be cached with it.
	 *
	 * @var array<int, array>
	 */
	private static $pending = [];

	/**
	 * Where Content Loop v2 is available: the block that just missed the cache, until core
	 * starts rendering it.
	 *
	 * @var array|null
	 */
	private static $missed = null;

	/**
	 * Where Content Loop v2 is available: the last render ID given out.
	 *
	 * @var int
	 */
	private static $render_id = 0;

	/**
	 * Key under which a block missing the cache carries its render ID while it renders.
	 */
	const RENDER_ID_KEY = 'newspackBlocksCacheRenderId';

	/**
	 * Class names whose styles a cached block can't bring back: those block
	 * supports number per request (element colours, sticky positions, block
	 * style variations, duotone filters), which another block can reuse on the
	 * page the entry is served to, and custom CSS, printed outside the style
	 * store. Markup carrying one is never cached.
	 */
	const PER_REQUEST_CLASSES = '/\bwp-elements-\d+\b|\bwp-container-\d+\b|\bis-style-[\w-]+--\d+\b|\bwp-duotone-|\bwp-custom-css-/';

	/**
	 * Add hooks and filters.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'setup_block_caching' ] );
	}

	/**
	 * Initialize block caching if needed.
	 */
	public static function setup_block_caching() {
		if ( ! is_user_logged_in() || ! current_user_can( 'edit_posts' ) ) {
			add_action( 'template_redirect', [ __CLASS__, 'check_all_blocks_cache_status' ] );
			add_filter( 'pre_render_block', [ __CLASS__, 'maybe_serve_cached_block' ], 10, 2 );
			add_filter( 'render_block_data', [ __CLASS__, 'tag_missed_block' ], PHP_INT_MAX, 2 );
			add_filter( 'render_block', [ __CLASS__, 'maybe_cache_block' ], 9999, 2 );
		}
	}

	/**
	 * Cache duration in seconds for Newspack blocks (Homepage Posts, etc.).
	 *
	 * Blocks are cached for non-logged-in users to improve performance. Publishers
	 * can set `NEWSPACK_BLOCKS_CACHE_BLOCKS_TIME` in wp-config.php; this plugin only
	 * reads it and never defines it. Set to 0 to disable caching.
	 *
	 * @constant NEWSPACK_BLOCKS_CACHE_BLOCKS_TIME
	 * @type     int
	 * @default  120 (two minutes)
	 * @status   draft
	 *
	 * @example define( 'NEWSPACK_BLOCKS_CACHE_BLOCKS_TIME', 300 );
	 *
	 * @return int Seconds.
	 */
	public static function get_cache_time() {
		return defined( 'NEWSPACK_BLOCKS_CACHE_BLOCKS_TIME' ) ? (int) NEWSPACK_BLOCKS_CACHE_BLOCKS_TIME : 120;
	}

	/**
	 * Traverse all blocks on a page to check their cache status.
	 * This has to happen before any blocks are rendered.
	 */
	public static function check_all_blocks_cache_status() {
		if ( Content_Loop::is_available() ) {
			return;
		}
		if ( is_singular() ) {
			$post = get_post();
			if ( $post && property_exists( $post, 'post_content' ) ) {
				self::$visited_reusable_blocks = [];
				self::check_block_cache_status( parse_blocks( $post->post_content ) );
				// Reset the index after initial checks.
				self::$current_block_index = 0;
			}
		}
	}

	/**
	 * Check if a block can be cached, recursively.
	 *
	 * @param array $blocks Array of block data.
	 */
	private static function check_block_cache_status( $blocks ) {
		$cacheable_block_names = self::get_cacheable_blocks_names();
		foreach ( $blocks as $block_data ) {
			// Special treatment for reusable blocks, which are blocks stored in the posts table.
			if ( $block_data['blockName'] === 'core/block' && ! empty( $block_data['attrs']['ref'] ) ) {
				$ref = $block_data['attrs']['ref'];
				// Skip blocks we've seen before to avoid infinite recursion.
				// Based on core's render_block_core_block().
				if ( isset( self::$visited_reusable_blocks[ $ref ] ) ) {
					continue;
				}
				self::$visited_reusable_blocks[ $ref ] = true;
				$reusable_block_post = get_post( $ref );
				if ( $reusable_block_post && property_exists( $reusable_block_post, 'post_content' ) ) {
					self::check_block_cache_status( parse_blocks( $reusable_block_post->post_content ) );
				}
				unset( self::$visited_reusable_blocks[ $ref ] );
			}
			// This cache does not replay the posts a cached block showed, so a v2 block below one would repeat them.
			if ( Content_Loop::PARENT_BLOCK === $block_data['blockName'] ) {
				self::$can_serve_all_blocks_from_cache = false;
			}
			if ( in_array( $block_data['blockName'], $cacheable_block_names, true ) ) {
				if ( ! self::get_cached_block_data( $block_data ) ) {
					self::$can_serve_all_blocks_from_cache = false;
				}
			}
			if ( ! empty( $block_data['innerBlocks'] ) ) {
				self::check_block_cache_status( $block_data['innerBlocks'] );
			}
		}
	}

	/**
	 * Get cacheable blocks' names.
	 */
	public static function get_cacheable_blocks_names() {
		$cacheable_blocks = [
			'newspack-blocks/homepage-articles',
			'newspack-blocks/carousel',
		];
		if ( Content_Loop::is_available() ) {
			$cacheable_blocks[] = Content_Loop::PARENT_BLOCK;
		}
		return apply_filters( 'newspack_blocks_cacheable_blocks', $cacheable_blocks );
	}

	/**
	 * Determine whether a block should be cached.
	 *
	 * @param array $block_data Parsed block data.
	 * @return bool True if block should be cached. False otherwise.
	 */
	protected static function should_cache_block( $block_data ) {
		$attributes = $block_data['attrs'] ?? [];
		// The cache is keyed by attributes alone, but these blocks change with the page being viewed.
		if ( Contextual_Query::is_contextual( $attributes ) || Contextual_Query::hides_on_paged( $attributes ) ) {
			return false;
		}
		// Posts excluded after a contextual block depend on the archive and page too.
		if ( Blocks::should_deduplicate_block( $attributes ) && Contextual_Query::has_shown_contextual_posts() ) {
			return false;
		}
		return in_array( $block_data['blockName'], self::get_cacheable_blocks_names(), true ) && ! self::varies_by_reader( $block_data );
	}

	/**
	 * Whether a block, or one inside it, is restricted by newspack-plugin's
	 * Access Control, so its markup depends on who is asking. Follows synced
	 * patterns, patterns and template parts.
	 *
	 * Posts a block lists don't count: their restricted blocks are left out for
	 * every reader. See Blocks::the_listing_content().
	 *
	 * @param array $block_data Parsed block data.
	 * @param int   $depth      Nesting depth of referenced content.
	 * @return bool
	 */
	public static function varies_by_reader( array $block_data, int $depth = 0 ): bool {
		if ( str_contains( (string) wp_json_encode( $block_data['attrs'] ?? [] ), '"newspackAccessControl' ) ) {
			return true;
		}
		$inner_blocks = $block_data['innerBlocks'] ?? [];
		$referenced   = $depth > 10 ? '' : Contextual_Query::get_referenced_content( $block_data );
		if ( '' !== $referenced ) {
			$inner_blocks = array_merge( $inner_blocks, parse_blocks( $referenced ) );
			++$depth;
		}
		foreach ( $inner_blocks as $inner_block ) {
			if ( self::varies_by_reader( $inner_block, $depth ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Get the cache key for a block's cache.
	 *
	 * @param array $block_data Parsed block data.
	 * @return string Cache key.
	 */
	protected static function get_cache_key( $block_data ) {
		$block_attributes = $block_data['attrs'];
		$cache_key        = 'np_cached_block_' . md5( wp_json_encode( $block_attributes ) ) . '_' . self::$current_block_index;
		self::$current_block_index++;
		return $cache_key;
	}

	/**
	 * Where Content Loop v2 is available, get the cache key for a block's cache. Call once
	 * per block render.
	 *
	 * The key holds the block's attributes, a v2 block's item layout, where a v2
	 * block with Load more lives, as its URL names it, and, for a deduplicating
	 * block, the posts shown above it and the single post being viewed, which
	 * it leaves out. So a cached block is only served when the
	 * blocks above it show what they showed when it was cached,
	 * and blocks keep their own cache wherever they sit: post content, templates,
	 * template parts or synced patterns. Identical blocks are told apart by how
	 * many came before them.
	 *
	 * @param array $block_data Parsed block data.
	 * @return string Cache key.
	 */
	private static function get_signature_cache_key( array $block_data ): string {
		$attributes = $block_data['attrs'] ?? [];
		$signature  = [ $attributes ];
		if ( Content_Loop::PARENT_BLOCK === $block_data['blockName'] ) {
			$signature[] = $block_data['innerBlocks'] ?? [];
			if ( ! empty( $attributes['moreButton'] ) ) {
				$signature[] = Content_Loop::get_location();
			}
		}
		if ( Blocks::should_deduplicate_block( $attributes ) ) {
			$shown = self::get_shown_posts();
			ksort( $shown );
			$signature[] = $shown;
			$signature[] = is_singular() ? get_queried_object_id() : 0;
		}
		$hash       = md5( wp_json_encode( $signature ) );
		$occurrence = self::$occurrences[ $hash ] ?? 0;

		self::$occurrences[ $hash ] = $occurrence + 1;
		return 'np_cached_block_' . $hash . '_' . $occurrence;
	}

	/**
	 * Posts the blocks rendered so far have recorded for deduplication.
	 *
	 * @return array<int, mixed> Post ID => marker.
	 */
	private static function get_shown_posts(): array {
		global $newspack_blocks_post_id;
		return is_array( $newspack_blocks_post_id ) ? $newspack_blocks_post_id : [];
	}

	/**
	 * What a block's render can add to the request, before it renders.
	 *
	 * @return array
	 */
	private static function get_request_state(): array {
		return [
			'posts'   => self::get_shown_posts(),
			'styles'  => wp_styles()->queue,
			'scripts' => wp_scripts()->queue,
			'rules'   => array_keys( \WP_Style_Engine_CSS_Rules_Store::get_store( 'block-supports' )->get_all_rules() ),
		];
	}

	/**
	 * What a block's render added to the request: posts it recorded for
	 * deduplication, stylesheets and scripts it enqueued, and the layout and
	 * other block support styles its markup uses. A cached block replays these.
	 *
	 * @param array  $before Request state before the render.
	 * @param string $html   Rendered markup of the block.
	 * @return array
	 */
	private static function get_rendered_additions( array $before, string $html ): array {
		$after = self::get_request_state();
		return [
			'post_ids' => array_diff_key( $after['posts'], $before['posts'] ),
			'styles'   => array_values( array_diff( $after['styles'], $before['styles'] ) ),
			'scripts'  => array_values( array_diff( $after['scripts'], $before['scripts'] ) ),
			'rules'    => self::get_block_support_rules( array_diff( $after['rules'], $before['rules'] ), $html ),
		];
	}

	/**
	 * Block support style rules a block's markup needs: those its render added,
	 * and those whose selector targets classes in its markup. Block supports name
	 * classes after what they style, so two blocks styled alike share a rule, and
	 * only the first to render adds it to the store.
	 *
	 * @param string[] $added Keys of the rules the render added.
	 * @param string   $html  Rendered markup of the block.
	 * @return array[] Rules, as the style engine takes them.
	 */
	private static function get_block_support_rules( array $added, string $html ): array {
		$classes   = [];
		$processor = new \WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag() ) {
			foreach ( $processor->class_list() ?? [] as $class_name ) {
				$classes[ $class_name ] = true;
			}
		}
		$rules = [];
		foreach ( \WP_Style_Engine_CSS_Rules_Store::get_store( 'block-supports' )->get_all_rules() as $key => $rule ) {
			if ( ! in_array( $key, $added, true ) && ! self::selector_targets( $rule->get_selector(), $classes ) ) {
				continue;
			}
			$rules[] = [
				'selector'     => $rule->get_selector(),
				'declarations' => $rule->get_declarations()->get_declarations(),
				'rules_group'  => $rule->get_rules_group(),
			];
		}
		return $rules;
	}

	/**
	 * Whether a selector targets elements with classes in a block's markup: the
	 * first compound selector of one of its parts has classes, all in the markup.
	 *
	 * @param string              $selector CSS selector.
	 * @param array<string, bool> $classes  Class names in the markup.
	 * @return bool
	 */
	private static function selector_targets( string $selector, array $classes ): bool {
		do {
			$previous = $selector;
			$selector = preg_replace( '/\([^()]*\)/', '', $selector );
		} while ( $selector !== $previous );
		foreach ( explode( ',', $selector ) as $part ) {
			if ( ! preg_match( '/^\s*([^\s>+~]+)/', $part, $compound ) || ! preg_match_all( '/\.(-?[_a-zA-Z][\w-]*)/', $compound[1], $matches ) ) {
				continue;
			}
			if ( empty( array_diff_key( array_flip( $matches[1] ), $classes ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Replay what a cached block's render added to the request.
	 *
	 * @param array $cached_data Cached block data.
	 */
	private static function replay_rendered_additions( array $cached_data ): void {
		global $newspack_blocks_post_id;
		if ( ! is_array( $newspack_blocks_post_id ) ) {
			$newspack_blocks_post_id = [];
		}
		foreach ( (array) ( $cached_data['post_ids'] ?? [] ) as $post_id => $marker ) {
			$newspack_blocks_post_id[ (int) $post_id ] = $marker;
		}
		foreach ( (array) ( $cached_data['styles'] ?? [] ) as $handle ) {
			if ( wp_style_is( $handle, 'registered' ) ) {
				wp_enqueue_style( $handle );
			}
		}
		foreach ( (array) ( $cached_data['scripts'] ?? [] ) as $handle ) {
			if ( wp_script_is( $handle, 'registered' ) ) {
				wp_enqueue_script( $handle );
			}
		}
		if ( ! empty( $cached_data['rules'] ) ) {
			wp_style_engine_get_stylesheet_from_css_rules( $cached_data['rules'], [ 'context' => 'block-supports' ] );
		}
	}

	/**
	 * Enqueue the stylesheets of every block in a tree, as rendering it would.
	 * A cached block's replayed additions miss any stylesheet a block above had
	 * already enqueued on the request that filled the cache.
	 *
	 * @param array[] $blocks Parsed blocks.
	 */
	private static function enqueue_block_styles( array $blocks ): void {
		$registry = \WP_Block_Type_Registry::get_instance();
		foreach ( $blocks as $block ) {
			$block_type = empty( $block['blockName'] ) ? null : $registry->get_registered( $block['blockName'] );
			foreach ( $block_type ? $block_type->style_handles : [] as $handle ) {
				if ( wp_style_is( $handle, 'registered' ) ) {
					wp_enqueue_style( $handle );
				}
			}
			self::enqueue_block_styles( $block['innerBlocks'] ?? [] );
		}
	}

	/**
	 * Get the cache group for cached data.
	 *
	 * We're using a heuristic here to increase the rate of cache hits with very limited downside.
	 * Pages should each have their own cache group, because they are likely a landing page with various article blocks.
	 * Posts and other publicly_queryable post types should all share a cache group, because 99% of the time article blocks
	 * are in the sidebar, below-content, or (if within content) fetching specific posts. We want an article block in
	 * the e.g. sidebar to be served from cache across all posts.
	 *
	 * The tradeoff is that occasionally the current post may show up in an article block on a post. This applies to
	 * deduplicating blocks cached through the legacy path; where v2 is available, the signature key includes the queried post.
	 * Archives should all use a global cache group, because there is nothing that would need de-duplication.
	 * Feeds have their own cache group because some blocks have (e.g. content loop) have different markup in feeds vs. site frontend.
	 *
	 * @return string Cache group.
	 */
	protected static function get_cache_group() {
		if ( is_singular() || is_front_page() ) {
			$post_type        = get_post_type();
			$post_type_object = get_post_type_object( $post_type );
			if ( ! $post_type_object->publicly_queryable ) {
				return sprintf( self::CACHE_GROUP . '-post-%d', get_the_ID() );
			}
			return self::CACHE_GROUP;
		} elseif ( is_feed() ) {
			return self::CACHE_GROUP . '-feed';
		} else {
			return self::CACHE_GROUP;
		}
	}

	/**
	 * Debug logging for observing cache behavior.
	 *
	 * @param string $message Message to log.
	 */
	protected static function debug_log( $message ) {
		if ( defined( 'NEWSPACK_LOG_LEVEL' ) && (int) NEWSPACK_LOG_LEVEL >= 4 && class_exists( 'Newspack\Logger' ) ) { // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing -- Documented in plugins/newspack-plugin/includes/class-logger.php.
			\Newspack\Logger::log( $message );
		}
	}

	/**
	 * Read an entry of the cache Content Loop v2 sites use. Callers only use it
	 * with a persistent object cache.
	 *
	 * @param string $key   Cache key.
	 * @param string $group Cache group.
	 * @return mixed False when missing.
	 */
	public static function get_entry( string $key, string $group ) {
		return wp_cache_get( $key, $group );
	}

	/**
	 * Store an entry of the cache Content Loop v2 sites use. Callers only use it
	 * with a persistent object cache.
	 *
	 * @param string $key   Cache key.
	 * @param mixed  $data  Data.
	 * @param string $group Cache group.
	 * @param int    $ttl   Seconds to keep it.
	 */
	public static function set_entry( string $key, $data, string $group, int $ttl ): void {
		wp_cache_set( $key, $data, $group, $ttl ); // phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined
	}

	/**
	 * Data cached under a key where Content Loop v2 is available, if it is
	 * still valid: not expired, and stored under the current cache generation.
	 *
	 * @param string $cache_key Cache key.
	 * @return array|false
	 */
	private static function get_signature_cached_data( string $cache_key ): array|false {
		$cache_group = self::get_cache_group();
		$cached_data = self::get_entry( $cache_key, $cache_group );
		if (
			! is_array( $cached_data )
			|| empty( $cached_data['cached_content'] )
			|| ( $cached_data['generation'] ?? null ) !== Cache_Generation::get()
			|| (int) ( $cached_data['timestamp_generated'] ?? 0 ) + self::get_cache_time() < time()
		) {
			self::debug_log( sprintf( 'Cached data not found or stale for item %s in group %s', $cache_key, $cache_group ) );
			return false;
		}
		self::debug_log( sprintf( 'Found cached block: item %s in group %s', $cache_key, $cache_group ) );
		return $cached_data;
	}

	/**
	 * Is the block available in the cache?
	 *
	 * @param array $block_data Parsed block data.
	 */
	public static function get_cached_block_data( $block_data ) {
		if ( ! self::should_cache_block( $block_data ) ) {
			return false;
		}
		return self::get_cached_data( self::get_cache_key( $block_data ) );
	}

	/**
	 * The cached data under a key, if it is still valid.
	 *
	 * @param string $cache_key Cache key.
	 * @return array|false
	 */
	private static function get_cached_data( string $cache_key ): array|false {
		$cache_group = self::get_cache_group();
		self::debug_log( sprintf( 'Checking cache for item %s in group %s', $cache_key, $cache_group ) );

		$cached_data = wp_cache_get( $cache_key, $cache_group );
		if ( ! is_array( $cached_data ) || ! isset( $cached_data['timestamp_generated'], $cached_data['cached_content'] ) || empty( $cached_data['cached_content'] ) ) {
			self::debug_log( sprintf( 'Cached data not found for item %s in group %s', $cache_key, $cache_group ) );
			return false;
		}

		// Double-check to make sure cached data is still valid.
		if ( $cached_data['timestamp_generated'] + self::get_cache_time() < time() ) {
			if ( class_exists( 'Newspack\Logger' ) ) {
				\Newspack\Logger::log( sprintf( 'Flushing cache for item %s in group %s because it expired', $cache_key, $cache_group ) );
			}
			wp_cache_delete( $cache_key, $cache_group );
			return false;
		}
		self::debug_log( sprintf( 'Found cached block: item %s in group %s', $cache_key, $cache_group ) );
		return $cached_data;
	}

	/**
	 * Serve a cached block if a valid one exists.
	 *
	 * @param string|null $block_html Block HTML. If you return something non-null here it will short-circuit block rendering.
	 * @param array       $block_data Parsed block data.
	 * @return string|null Block markup if served from cache. Default (usually null), otherwise.
	 */
	public static function maybe_serve_cached_block( $block_html, $block_data ) {
		if ( Content_Loop::is_available() ) {
			self::$missed = null;
			return self::serve_cached_block_by_signature( $block_html, $block_data );
		}
		if ( ! self::should_cache_block( $block_data ) ) {
			return $block_html;
		}

		// Equeue the styles needed to render the blocks.
		Homepage_Articles\enqueue_styles();

		if ( ! self::$can_serve_all_blocks_from_cache ) {
			return $block_html;
		}
		$cached_data = self::get_cached_block_data( $block_data );
		if ( ! $cached_data ) {
			return $block_html;
		}

		if ( 'newspack-blocks/homepage-articles' === $block_data['blockName'] ) {
			Blocks::enqueue_view_assets( 'homepage-articles', 'defer' );
		} elseif ( 'newspack-blocks/carousel' === $block_data['blockName'] ) {
			Blocks::enqueue_view_assets( 'carousel', 'defer' );
		}

		return $cached_data['cached_content'];
	}

	/**
	 * Save the block markup to cache. If we've reached this function, that means that the
	 * rendering wasn't short-circuited by a cached version, so we always cache here.
	 *
	 * @param string $block_html Block markup ready for rendering.
	 * @param array  $block_data Parsed block data.
	 * @return string Unmodified $block_html.
	 */
	public static function maybe_cache_block( $block_html, $block_data ) {
		if ( Content_Loop::is_available() ) {
			return self::cache_block_by_signature( $block_html, $block_data );
		}
		if ( ! self::should_cache_block( $block_data ) ) {
			return $block_html;
		}

		$cache_key   = self::get_cache_key( $block_data );
		$cache_group = self::get_cache_group();

		$cache_data = [
			'timestamp_generated' => time(),
			'cached_content'      => $block_html,
		];
		wp_cache_set( $cache_key, $cache_data, $cache_group, self::get_cache_time() ); // phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined

		self::debug_log( sprintf( 'Caching block: item %s in group %s', $cache_key, $cache_group ) );

		return $block_html;
	}

	/**
	 * Where Content Loop v2 is available, serve a cached block if a valid one exists, and
	 * replay what its render added to the request.
	 *
	 * @param string|null $block_html Block HTML. If you return something non-null here it will short-circuit block rendering.
	 * @param array       $block_data Parsed block data.
	 * @return string|null Block markup if served from cache. Default (usually null), otherwise.
	 */
	private static function serve_cached_block_by_signature( $block_html, $block_data ) {
		if ( null !== $block_html || self::get_cache_time() <= 0 || ! self::should_cache_block( $block_data ) ) {
			return $block_html;
		}

		$is_v2 = Content_Loop::PARENT_BLOCK === $block_data['blockName'];
		if ( ! $is_v2 ) {
			Homepage_Articles\enqueue_styles();
		}
		// Without a persistent object cache an entry lasts one request, and a transient fallback would let any page view write option rows.
		if ( ! wp_using_ext_object_cache() ) {
			return $block_html;
		}

		$cache_key   = self::get_signature_cache_key( $block_data );
		$cached_data = self::get_signature_cached_data( $cache_key );
		if ( ! $cached_data ) {
			self::$missed = [
				'block'      => $block_data,
				'key'        => $cache_key,
				'generation' => Cache_Generation::get(),
				'state'      => self::get_request_state(),
			];
			return $block_html;
		}

		self::replay_rendered_additions( $cached_data );
		self::enqueue_block_styles( [ $block_data ] );
		if ( 'newspack-blocks/homepage-articles' === $block_data['blockName'] ) {
			Blocks::enqueue_view_assets( 'homepage-articles', 'defer' );
		} elseif ( 'newspack-blocks/carousel' === $block_data['blockName'] ) {
			Blocks::enqueue_view_assets( 'carousel', 'defer' );
		} elseif ( $is_v2 ) {
			return Content_Loop::note_cached_render( $cached_data['cached_content'] );
		}

		return $cached_data['cached_content'];
	}

	/**
	 * Where Content Loop v2 is available, tag a block that missed the cache as core starts
	 * rendering it, so its render can be matched to its key. Core changes the
	 * parsed block between pre_render_block and render_block (parentLayout,
	 * class names from block supports), so the block itself can't be matched.
	 *
	 * @param array $parsed_block Parsed block data, as other filters left it.
	 * @param array $source_block Parsed block data, as pre_render_block saw it.
	 * @return array
	 */
	public static function tag_missed_block( array $parsed_block, array $source_block ): array {
		if ( null === self::$missed || self::$missed['block'] !== $source_block ) {
			return $parsed_block;
		}
		$id                                  = ++self::$render_id;
		self::$pending[ $id ]                = self::$missed;
		self::$missed                        = null;
		$parsed_block[ self::RENDER_ID_KEY ] = $id;
		return $parsed_block;
	}

	/**
	 * Where Content Loop v2 is available, save the markup of a block that missed the cache,
	 * with what its render added to the request.
	 *
	 * @param string $block_html Block markup ready for rendering.
	 * @param array  $block_data Parsed block data.
	 * @return string Unmodified $block_html.
	 */
	private static function cache_block_by_signature( $block_html, $block_data ) {
		$id = $block_data[ self::RENDER_ID_KEY ] ?? null;
		if ( null === $id || ! isset( self::$pending[ $id ] ) ) {
			return $block_html;
		}
		$pending = self::$pending[ $id ];
		unset( self::$pending[ $id ] );
		if ( preg_match( self::PER_REQUEST_CLASSES, $block_html ) ) {
			return $block_html;
		}

		$cache_key   = $pending['key'];
		$cache_group = self::get_cache_group();

		$cache_data = array_merge(
			[
				'timestamp_generated' => time(),
				'generation'          => $pending['generation'],
				'cached_content'      => $block_html,
			],
			self::get_rendered_additions( $pending['state'], $block_html )
		);
		self::set_entry( $cache_key, $cache_data, $cache_group, self::get_cache_time() );

		self::debug_log( sprintf( 'Caching block: item %s in group %s', $cache_key, $cache_group ) );

		return $block_html;
	}
}
