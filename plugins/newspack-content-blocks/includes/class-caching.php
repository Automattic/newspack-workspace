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
	 * How many blocks with each cache signature this request has rendered, so
	 * identical blocks on one page get keys of their own.
	 *
	 * @var array<string, int>
	 */
	private static $occurrences = [];

	/**
	 * Blocks being rendered after a cache miss, each with its key and what the
	 * request held before its render, so what it adds can be cached with it.
	 *
	 * @var array[]
	 */
	private static $pending = [];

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
			add_filter( 'pre_render_block', [ __CLASS__, 'maybe_serve_cached_block' ], 10, 2 );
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
	 * Get cacheable blocks' names.
	 */
	public static function get_cacheable_blocks_names() {
		$cacheable_blocks = [
			'newspack-blocks/homepage-articles',
			'newspack-blocks/carousel',
		];
		if ( Content_Loop::is_enabled() ) {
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
		return in_array( $block_data['blockName'], self::get_cacheable_blocks_names(), true );
	}

	/**
	 * Get the cache key for a block's cache. Call once per block render.
	 *
	 * The key holds the block's attributes, a v2 block's item layout, and, for a
	 * deduplicating block, the posts shown above it. So a cached block is only
	 * served when the blocks above it show what they showed when it was cached,
	 * and blocks keep their own cache wherever they sit: post content, templates,
	 * template parts or synced patterns. Identical blocks are told apart by how
	 * many came before them.
	 *
	 * @param array $block_data Parsed block data.
	 * @return string Cache key.
	 */
	protected static function get_cache_key( $block_data ) {
		$attributes = $block_data['attrs'] ?? [];
		$signature  = [ $attributes ];
		if ( Content_Loop::PARENT_BLOCK === $block_data['blockName'] ) {
			$signature[] = $block_data['innerBlocks'] ?? [];
		}
		if ( Blocks::should_deduplicate_block( $attributes ) ) {
			$shown = self::get_shown_posts();
			ksort( $shown );
			$signature[] = $shown;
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
	private static function get_shown_posts() {
		global $newspack_blocks_post_id;
		return is_array( $newspack_blocks_post_id ) ? $newspack_blocks_post_id : [];
	}

	/**
	 * What a block's render can add to the request, before it renders.
	 *
	 * @return array
	 */
	private static function get_request_state() {
		return [
			'posts'   => self::get_shown_posts(),
			'styles'  => wp_styles()->queue,
			'scripts' => wp_scripts()->queue,
			'rules'   => array_keys( \WP_Style_Engine_CSS_Rules_Store::get_store( 'block-supports' )->get_all_rules() ),
		];
	}

	/**
	 * What a block's render added to the request: posts it recorded for
	 * deduplication, stylesheets and scripts it enqueued, and layout and other
	 * block support styles it generated. A cached block replays these.
	 *
	 * @param array $before Request state before the render.
	 * @return array
	 */
	private static function get_rendered_additions( array $before ) {
		$after = self::get_request_state();
		$rules = [];
		$store = \WP_Style_Engine_CSS_Rules_Store::get_store( 'block-supports' )->get_all_rules();
		foreach ( array_diff( $after['rules'], $before['rules'] ) as $key ) {
			$rules[] = [
				'selector'     => $store[ $key ]->get_selector(),
				'declarations' => $store[ $key ]->get_declarations()->get_declarations(),
				'rules_group'  => $store[ $key ]->get_rules_group(),
			];
		}
		return [
			'post_ids' => array_diff_key( $after['posts'], $before['posts'] ),
			'styles'   => array_values( array_diff( $after['styles'], $before['styles'] ) ),
			'scripts'  => array_values( array_diff( $after['scripts'], $before['scripts'] ) ),
			'rules'    => $rules,
		];
	}

	/**
	 * Replay what a cached block's render added to the request.
	 *
	 * @param array $cached_data Cached block data.
	 */
	private static function replay_rendered_additions( array $cached_data ) {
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
	 * Get the cache group for cached data.
	 *
	 * We're using a heuristic here to increase the rate of cache hits with very limited downside.
	 * Pages should each have their own cache group, because they are likely a landing page with various article blocks.
	 * Posts and other publicly_queryable post types should all share a cache group, because 99% of the time article blocks
	 * are in the sidebar, below-content, or (if within content) fetching specific posts. We want an article block in
	 * the e.g. sidebar to be served from cache across all posts.
	 *
	 * The tradeoff is that occasionally the current post may show up in an article block on a post.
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
	 * The cached data under a key, if it is still valid.
	 *
	 * @param string $cache_key Cache key.
	 * @return array|false
	 */
	private static function get_cached_data( $cache_key ) {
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
		if ( null !== $block_html || ! self::should_cache_block( $block_data ) ) {
			return $block_html;
		}

		$is_v2 = Content_Loop::PARENT_BLOCK === $block_data['blockName'];
		if ( ! $is_v2 ) {
			// Equeue the styles needed to render the blocks.
			Homepage_Articles\enqueue_styles();
		}

		$cache_key   = self::get_cache_key( $block_data );
		$cached_data = self::get_cached_data( $cache_key );
		if ( ! $cached_data ) {
			self::$pending[] = [
				'block' => $block_data,
				'key'   => $cache_key,
				'state' => self::get_request_state(),
			];
			return $block_html;
		}

		self::replay_rendered_additions( $cached_data );
		if ( 'newspack-blocks/homepage-articles' === $block_data['blockName'] ) {
			Blocks::enqueue_view_assets( 'homepage-articles', 'defer' );
		} elseif ( 'newspack-blocks/carousel' === $block_data['blockName'] ) {
			Blocks::enqueue_view_assets( 'carousel', 'defer' );
		} elseif ( $is_v2 ) {
			Content_Loop::note_cached_render( $cached_data['cached_content'] );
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
		if ( ! self::should_cache_block( $block_data ) ) {
			return $block_html;
		}

		$pending = null;
		for ( $index = count( self::$pending ) - 1; $index >= 0; $index-- ) {
			if ( self::$pending[ $index ]['block'] === $block_data ) {
				$pending = self::$pending[ $index ];
				array_splice( self::$pending, $index, 1 );
				break;
			}
		}
		if ( ! $pending ) {
			return $block_html;
		}

		$cache_key   = $pending['key'];
		$cache_group = self::get_cache_group();

		$cache_data = array_merge(
			[
				'timestamp_generated' => time(),
				'cached_content'      => $block_html,
			],
			self::get_rendered_additions( $pending['state'] )
		);
		wp_cache_set( $cache_key, $cache_data, $cache_group, self::get_cache_time() ); // phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined

		self::debug_log( sprintf( 'Caching block: item %s in group %s', $cache_key, $cache_group ) );

		return $block_html;
	}
}
