<?php
/**
 * Content Loop and Carousel server-side functionality.
 *
 * @package Newspack_Content_Blocks
 */

namespace Newspack_Content_Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Query building, de-duplication, image sizes and rendering helpers for the
 * Content Loop (Homepage Posts) and Carousel blocks.
 */
class Blocks {

	/**
	 * Nesting depth of `the_content` filter applications. A depth of zero marks
	 * the start of a top-level render pass, where deduplication state is reset.
	 *
	 * @var int
	 */
	private static $content_render_depth = 0;

	/**
	 * Per-request memoization for self::asset_version().
	 *
	 * @var array<string, string>
	 */
	private static $asset_version_cache = [];

	/**
	 * Stack of routes for the REST requests currently being served, innermost
	 * last. Pushed on `rest_request_before_callbacks` and popped on
	 * `rest_request_after_callbacks`, which bracket the endpoint callback on every
	 * dispatch path (HTTP, `rest_do_request()`, batch, embeds, preload). Using a
	 * stack, rather than a single value cleared on `rest_post_dispatch`, keeps an
	 * in-process request from leaving its route set after it returns, and restores
	 * the outer route when a nested request completes.
	 *
	 * @var string[]
	 */
	private static $rest_route_stack = [];

	/**
	 * Closure for excerpt filtering that can be added and removed.
	 *
	 * @var Closure
	 */
	public static $newspack_blocks_excerpt_closure = null;

	/**
	 * Closure for excerpt length filtering that can be added and removed.
	 *
	 * @var Closure
	 * @deprecated
	 */
	public static $newspack_blocks_excerpt_length_closure = null;

	/**
	 * Gather dependencies and paths needed for script enqueuing.
	 *
	 * @param string $script_path Path to the script relative to plugin root.
	 *
	 * @return array Associative array including dependency array, version, and web path to the script. Returns false if script doesn't exist.
	 */
	public static function script_enqueue_helper( $script_path ) {
		$local_path = NEWSPACK_CONTENT_BLOCKS_PLUGIN_DIR . $script_path;
		if ( ! file_exists( $local_path ) ) {
			return false;
		}

		$path_info   = pathinfo( $local_path );
		$asset_path  = $path_info['dirname'] . '/' . $path_info['filename'] . '.asset.php';
		$script_data = file_exists( $asset_path )
			? require $asset_path
			: array(
				'dependencies' => [ 'wp-a11y', 'wp-escape-html', 'wp-i18n', 'wp-polyfill' ],
				'version'      => filemtime( $local_path ),
			);

		$script_data['script_path'] = plugins_url( $script_path, NEWSPACK_CONTENT_BLOCKS_PLUGIN_FILE );
		return $script_data;
	}

	/**
	 * Resolve the cache-busting version for a built dist asset.
	 *
	 * Reads the content hash the build writes to `dist/<name>.asset.php`, so an
	 * asset's URL changes when its file changes, and only then. The plugin
	 * version can't do that: it stays the same when a build is reinstalled
	 * without a version bump, so browsers keep the cached file. The hash covers
	 * every file in the entry, so an entry's `.css` can use the same name as
	 * its `.js`.
	 *
	 * A trimmed copy of `Newspack::asset_version()` in newspack-plugin, without
	 * its cache reset or logging. This plugin must work without newspack-plugin,
	 * so it can't call that one. newspack-ads, newspack-content-blocks,
	 * newspack-listings, newspack-newsletters and newspack-plugin's
	 * Newspack_Blocks class each carry this copy; a change to the name check
	 * belongs in all of them and in the original.
	 *
	 * @param string $name Asset path relative to `dist/`, without the extension.
	 *                     Examples: 'modal', 'carousel/view'.
	 * @return string The content hash, or NEWSPACK_CONTENT_BLOCKS_VERSION when the
	 *                `.asset.php` file is missing or malformed.
	 */
	public static function asset_version( string $name ): string {
		if ( isset( self::$asset_version_cache[ $name ] ) ) {
			return self::$asset_version_cache[ $name ];
		}
		$version = NEWSPACK_CONTENT_BLOCKS_VERSION;
		// Accept only entry-shaped names, so a caller can't include a file
		// outside dist/. The second pattern rejects `..` segments, which the
		// first pattern's character set would otherwise let through.
		if (
			preg_match( '#^[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)*$#', $name )
			&& ! preg_match( '#(^|/)\.\.(/|$)#', $name )
		) {
			/**
			 * Filters the directory asset_version() reads `.asset.php` files from.
			 * Tests point this at a temp dir instead of writing into dist/.
			 *
			 * @param string $dir  Absolute path with a trailing slash.
			 * @param string $name Asset name being resolved.
			 */
			$dist_dir = apply_filters( 'newspack_blocks_asset_dist_dir', NEWSPACK_CONTENT_BLOCKS_PLUGIN_DIR . 'dist/', $name );
			$path     = $dist_dir . $name . '.asset.php';
			$asset    = file_exists( $path ) ? include $path : null;
			if ( is_array( $asset ) && ! empty( $asset['version'] ) && is_string( $asset['version'] ) ) {
				$version = $asset['version'];
			}
		}
		self::$asset_version_cache[ $name ] = $version;
		return $version;
	}

	/**
	 * Gets the list of custom taxonomies that will be available for filtering in the blocks
	 *
	 * @return array Array of custom taxonomies where each taxonomy is an array with slug and label keys.
	 */
	public static function get_custom_taxonomies() {
		$custom_taxonomies = array_map(
			function( $tax ) {
				if ( ! empty( array_intersect( [ 'post', 'page' ], $tax->object_type ) ) ) {
					return [
						'slug'  => $tax->name,
						'label' => $tax->label,
					];
				}
			},
			get_taxonomies(
				[
					'public'       => true,
					'_builtin'     => false,
					'show_in_rest' => true,
				],
				'objects'
			)
		);
		$custom_taxonomies = array_values(
			array_filter(
				$custom_taxonomies,
				function( $tax ) {
					return ! empty( $tax );
				}
			)
		);

		/**
		 * Filters the custom taxonomies that will be available in the Home Page block.
		 *
		 * By default, on the top of category and tags, will display any public taxonomy applied to post or pages
		 *
		 * @param array $custom_taxonomies Array of custom taxonomies where each taxonomy is an array with slug and label keys.
		 */
		return apply_filters( 'newspack_blocks_home_page_block_custom_taxonomies', $custom_taxonomies );
	}

	/**
	 * Enqueue view scripts and styles for a single block.
	 *
	 * @param string      $type     The block's type.
	 * @param string|null $strategy Optional. Script loading strategy to apply to the
	 *                              view script ('defer' or 'async'). First write wins:
	 *                              ignored if a strategy is already set on the handle.
	 *                              Default null (no strategy).
	 */
	public static function enqueue_view_assets( $type, $strategy = null ) {
		$style_path = apply_filters(
			'newspack_blocks_enqueue_view_assets',
			'dist/' . $type . '/view.css',
			$type,
			is_rtl()
		);

		if ( file_exists( NEWSPACK_CONTENT_BLOCKS_PLUGIN_DIR . $style_path ) ) {
			$handle = "newspack-content-blocks-{$type}";
			wp_enqueue_style(
				$handle,
				plugins_url( $style_path, NEWSPACK_CONTENT_BLOCKS_PLUGIN_FILE ),
				array(),
				self::asset_version( $type . '/view' )
			);
			wp_style_add_data( $handle, 'rtl', 'replace' );
		}
		$script_data = static::script_enqueue_helper( 'dist/' . $type . '/view.js' );
		if ( $script_data ) {
			$handle = "newspack-content-blocks-{$type}";
			wp_enqueue_script(
				$handle,
				$script_data['script_path'],
				$script_data['dependencies'],
				$script_data['version'],
				true
			);
			if ( $strategy && ! wp_scripts()->get_data( $handle, 'strategy' ) ) {
				wp_script_add_data( $handle, 'strategy', $strategy );
			}
		}
	}

	/**
	 * Utility to assemble the class for a server-side rendered block.
	 *
	 * @param string $type The block type.
	 * @param array  $attributes Block attributes.
	 * @param array  $extra Additional classes to be added to the class list.
	 *
	 * @return string Class list separated by spaces.
	 */
	public static function block_classes( $type, $attributes = array(), $extra = array() ) {
		$classes = [ "wp-block-newspack-blocks-{$type}" ];

		if ( ! empty( $attributes['align'] ) ) {
			$classes[] = 'align' . $attributes['align'];
		}
		if ( ! empty( $attributes['hideControls'] ) ) {
			$classes[] = 'hide-controls';
		}
		if ( isset( $attributes['className'] ) ) {
			array_push( $classes, $attributes['className'] );
		}
		if ( is_array( $extra ) && ! empty( $extra ) ) {
			$classes = array_merge( $classes, $extra );
		}

		return implode( ' ', array_filter( $classes, 'strlen' ) );
	}

	/**
	 * Return the most appropriate thumbnail size to display.
	 *
	 * @param string $orientation The block's orientation settings: landscape|portrait|square.
	 *
	 * @return string Returns the thumbnail key to use.
	 */
	public static function image_size_for_orientation( $orientation = 'landscape' ) {
		$sizes = array(
			'landscape' => array(
				'large'        => array(
					1200,
					900,
				),
				'medium'       => array(
					800,
					600,
				),
				'intermediate' => array(
					600,
					450,
				),
				'small'        => array(
					400,
					300,
				),
				'tiny'         => array(
					200,
					150,
				),
			),
			'portrait'  => array(
				'large'        => array(
					900,
					1200,
				),
				'medium'       => array(
					600,
					800,
				),
				'intermediate' => array(
					450,
					600,
				),
				'small'        => array(
					300,
					400,
				),
				'tiny'         => array(
					150,
					200,
				),
			),
			'square'    => array(
				'large'        => array(
					1200,
					1200,
				),
				'medium'       => array(
					800,
					800,
				),
				'intermediate' => array(
					600,
					600,
				),
				'small'        => array(
					400,
					400,
				),
				'tiny'         => array(
					200,
					200,
				),
			),
		);

		if ( isset( $sizes[ $orientation ] ) ) {
			foreach ( $sizes[ $orientation ] as $key => $dimensions ) {
				$attachment = wp_get_attachment_image_src(
					get_post_thumbnail_id( get_the_ID() ),
					'newspack-article-block-' . $orientation . '-' . $key
				);
				if ( ! empty( $attachment ) && $dimensions[0] === $attachment[1] && $dimensions[1] === $attachment[2] ) {
					return 'newspack-article-block-' . $orientation . '-' . $key;
				}
			}
		}

		return 'large';
	}

	/**
	 * Registers image sizes required for Newspack Blocks.
	 */
	public static function add_image_sizes() {
		add_image_size( 'newspack-article-block-landscape-large', 1200, 900, true );
		add_image_size( 'newspack-article-block-portrait-large', 900, 1200, true );
		add_image_size( 'newspack-article-block-square-large', 1200, 1200, true );

		add_image_size( 'newspack-article-block-landscape-medium', 800, 600, true );
		add_image_size( 'newspack-article-block-portrait-medium', 600, 800, true );
		add_image_size( 'newspack-article-block-square-medium', 800, 800, true );

		add_image_size( 'newspack-article-block-landscape-intermediate', 600, 450, true );
		add_image_size( 'newspack-article-block-portrait-intermediate', 450, 600, true );
		add_image_size( 'newspack-article-block-square-intermediate', 600, 600, true );

		add_image_size( 'newspack-article-block-landscape-small', 400, 300, true );
		add_image_size( 'newspack-article-block-portrait-small', 300, 400, true );
		add_image_size( 'newspack-article-block-square-small', 400, 400, true );

		add_image_size( 'newspack-article-block-landscape-tiny', 200, 150, true );
		add_image_size( 'newspack-article-block-portrait-tiny', 150, 200, true );
		add_image_size( 'newspack-article-block-square-tiny', 200, 200, true );

		add_image_size( 'newspack-article-block-uncropped', 1200, 9999, false );
	}

	/**
	 * Skip generating the physical `newspack-article-block-*` sub-size files on upload.
	 *
	 * The sizes stay registered, so blocks still resolve correctly-cropped URLs;
	 * we only skip writing the files where an on-the-fly image CDN can reproduce them
	 * from the registered sizes. The prefix match removes every `newspack-article-block-*`
	 * sub-size, including `newspack-article-block-uncropped` (registered with
	 * `crop => false` — a plain downscale, not a crop); the CDN resizes as well as
	 * crops, so none of them need a physical file. This also makes the Image block
	 * (REST) and Media Library upload paths behave the same on wpcom, where they
	 * otherwise differ.
	 *
	 * @param array $sizes Image sub-sizes to generate, keyed by size name.
	 * @return array Filtered sizes.
	 */
	public static function maybe_skip_article_block_image_subsizes( array $sizes ): array {
		/**
		 * Filters whether to skip physical `newspack-article-block-*` sub-size generation.
		 * Defaults to true where an on-the-fly image CDN reproduces the sizes: WordPress.com
		 * Simple (always) and Atomic (only when the Jetpack Image CDN is active). Self-hosted
		 * sites can opt in, e.g. when fronting uploads with the Jetpack Image CDN.
		 *
		 * @param bool $skip Whether to skip physical sub-size generation.
		 */
		$skip = apply_filters( 'newspack_blocks_skip_article_image_subsizes', self::is_wpcom_image_cdn_active() );
		if ( ! $skip ) {
			return $sizes;
		}

		foreach ( array_keys( $sizes ) as $size_name ) {
			if ( is_string( $size_name ) && str_starts_with( $size_name, 'newspack-article-block-' ) ) {
				unset( $sizes[ $size_name ] );
			}
		}
		return $sizes;
	}

	/**
	 * Whether this site serves images through an on-the-fly image CDN that crops and
	 * resizes from the registered sizes, making the physical `newspack-article-block-*`
	 * files redundant.
	 *
	 * WordPress.com Simple always serves images through the platform image CDN. On
	 * Atomic the Jetpack Image CDN (Photon) can be toggled off, so it counts only when
	 * the module is active — otherwise the crops must still be generated. Self-hosted
	 * sites are not auto-detected here; they opt in via the filter above.
	 *
	 * @return bool
	 */
	private static function is_wpcom_image_cdn_active(): bool {
		if ( ! class_exists( '\Automattic\Jetpack\Status\Host' ) ) {
			return false;
		}
		$host = new \Automattic\Jetpack\Status\Host();
		if ( $host->is_wpcom_simple() ) {
			return true;
		}
		if ( $host->is_wpcom_platform() ) {
			// Atomic: only skip when the Image CDN (Photon) is actually active to crop on the fly.
			return class_exists( 'Jetpack' ) && \Jetpack::is_module_active( 'photon' );
		}
		return false;
	}

	/**
	 * Mark the start of a `the_content` render pass.
	 *
	 * Deduplication state accumulates in globals for the life of the request,
	 * which is right for a front-end page but wrong wherever one request renders
	 * the same content more than once (a REST save renders it up to three times)
	 * or renders several posts (a REST collection). There, every top-level pass
	 * starts from a clean slate so each returns the same posts. Nested passes
	 * (a Query Loop rendering Post Content, a synced pattern) keep the state of
	 * the pass they belong to.
	 *
	 * @param string $content Post content.
	 * @return string Unmodified post content.
	 */
	public static function start_content_render_pass( $content ) {
		if ( 0 === self::$content_render_depth && self::should_reset_deduplication_per_render_pass() ) {
			self::reset_deduplication();
		}
		self::$content_render_depth++;
		return $content;
	}

	/**
	 * Mark the end of a `the_content` render pass.
	 *
	 * @param string $content Post content.
	 * @return string Unmodified post content.
	 */
	public static function end_content_render_pass( $content ) {
		self::$content_render_depth = max( 0, self::$content_render_depth - 1 );
		return $content;
	}

	/**
	 * Whether deduplication state should be reset at the start of each top-level
	 * `the_content` pass.
	 *
	 * On the front end the state is kept for the whole request, because a block
	 * theme can render Content Loop blocks in the template before the post
	 * content, and those have to be excluded from the blocks inside it.
	 *
	 * @return bool
	 */
	public static function should_reset_deduplication_per_render_pass() {
		$is_front_end = ! is_admin()
			&& ! wp_doing_ajax()
			&& ! wp_doing_cron()
			&& ! ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			&& ! ( defined( 'WP_CLI' ) && WP_CLI );

		return ! $is_front_end;
	}

	/**
	 * Remember the route of the REST request whose callback is about to run.
	 *
	 * WordPress has no accessor for the request currently in flight, so track it
	 * around the endpoint callback. `rest_request_before_callbacks` fires on every
	 * dispatch path, including in-process `rest_do_request()` calls that never
	 * reach `rest_post_dispatch`, so pairing it with `rest_request_after_callbacks`
	 * keeps the route from leaking past the request. Passes the value through
	 * unchanged.
	 *
	 * @param mixed           $response Callback result to be replaced, unused here.
	 * @param array           $handler  Matched route handler, unused here.
	 * @param WP_REST_Request $request  The request being dispatched.
	 * @return mixed The unchanged $response.
	 */
	public static function push_rest_route( $response, $handler, $request ) {
		self::$rest_route_stack[] = $request->get_route();
		return $response;
	}

	/**
	 * Forget the route once its callback has run, so it never leaks into later work
	 * in a long-running process. `rest_request_after_callbacks` fires even when the
	 * permission check or callback returned an error, so it always balances the
	 * matching `push_rest_route()`.
	 *
	 * @param mixed           $response Callback result to be served, passed through.
	 * @param array           $handler  Matched route handler, unused here.
	 * @param WP_REST_Request $request  The request that was dispatched, unused here.
	 * @return mixed The unchanged $response.
	 */
	public static function pop_rest_route( $response, $handler, $request ) {
		array_pop( self::$rest_route_stack );
		return $response;
	}

	/**
	 * Largest postsToShow a Content Loop block uses, on first render and through the
	 * public articles route. The route also limits a specific-posts list to this many.
	 *
	 * In its normal query mode the editor caps a block at 30 posts, but before 2025 it
	 * allowed up to 100, so saved blocks can ask for that many. The first render, Load More
	 * and the contextual page math all apply the same cap, so a block's pages line up.
	 * Site code can still raise it, since newspack_blocks_build_articles_query runs after
	 * the cap and may change posts_per_page.
	 */
	const MAX_POSTS_TO_SHOW = 100;

	/**
	 * Bound a postsToShow value to 1 through MAX_POSTS_TO_SHOW.
	 *
	 * @param mixed $posts_to_show Requested number of posts.
	 * @return int
	 */
	public static function cap_posts_to_show( $posts_to_show ) {
		return min( self::MAX_POSTS_TO_SHOW, max( 1, (int) $posts_to_show ) );
	}

	/**
	 * Whether the current render is happening while a revision or autosave is being
	 * prepared for the REST API.
	 *
	 * The revisions and autosaves endpoints render a revision's `content.rendered`
	 * through `the_content`, which runs every dynamic block's render callback. That
	 * output is never displayed, so a Content Loop or Carousel block can skip its
	 * query entirely, which matters on sites where the editor autosaves against a
	 * large post set. Checks the innermost in-flight route so a nested request is
	 * judged on its own endpoint, not an outer one.
	 *
	 * @return bool
	 */
	public static function is_rest_revision_or_autosave_render() {
		$route = end( self::$rest_route_stack );
		return ! empty( $route )
			&& (bool) preg_match( '#/(?:revisions|autosaves)(?:/\d+)?$#', $route );
	}

	/**
	 * Forget which posts have been rendered so far, so the next Content Loop or
	 * Carousel block starts deduplicating from scratch.
	 *
	 * The list of posts picked by specific-posts blocks is left alone: it is
	 * derived from the current post, which `wp_reset_postdata()` cannot restore
	 * inside a REST request once a block's loop has moved it, so recomputing it
	 * per pass would give each pass a different exclusion list.
	 */
	public static function reset_deduplication() {
		global $newspack_blocks_post_id;
		$newspack_blocks_post_id = [];
		Contextual_Query::reset();
	}

	/**
	 * Whether the block should be included in the deduplication logic.
	 *
	 * @param array $attributes Block attributes.
	 *
	 * @return bool
	 */
	public static function should_deduplicate_block( $attributes ) {
		/**
		 * Filters whether to use deduplication while rendering the given block.
		 *
		 * @param bool   $deduplicate Whether to deduplicate.
		 * @param array  $attributes  The block attributes.
		 */
		return apply_filters( 'newspack_blocks_should_deduplicate', $attributes['deduplicate'] ?? true, $attributes );
	}

	/**
	 * Names of the Content Loop blocks the query engine serves: v1 and v2. They
	 * share deduplication, contextual stacks and paging.
	 *
	 * @return string[]
	 */
	public static function get_query_block_names() {
		return [ apply_filters( 'newspack_blocks_block_name', 'newspack-blocks/homepage-articles' ), Content_Loop::PARENT_BLOCK ];
	}

	/**
	 * Names of the blocks whose deduplicating Static picks other blocks skip:
	 * the Content Loop blocks and the Carousel.
	 *
	 * @return string[]
	 */
	public static function get_specific_posts_block_names(): array {
		return array_merge( self::get_query_block_names(), [ apply_filters( 'newspack_blocks_block_name', 'newspack-blocks/carousel' ) ] );
	}

	/**
	 * Get all "specificPosts" ids from given blocks.
	 *
	 * @param array    $blocks      An array of blocks.
	 * @param string[] $block_names Names of the blocks whose picks count.
	 *
	 * @return array All "specificPosts" ids from all eligible blocks.
	 */
	private static function get_specific_posts_from_blocks( $blocks, $block_names ) {
		$specific_posts = [];
		foreach ( $blocks as $block ) {
			if (
				in_array( $block['blockName'], $block_names, true ) &&
				self::should_deduplicate_block( $block['attrs'] ) &&
				! empty( $block['attrs']['specificMode'] ) &&
				! empty( $block['attrs']['specificPosts'] )
			) {
				$specific_posts = array_merge(
					$specific_posts,
					$block['attrs']['specificPosts']
				);
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$specific_posts = array_merge(
					$specific_posts,
					self::get_specific_posts_from_blocks( $block['innerBlocks'], $block_names )
				);
			}
		}
		return $specific_posts;
	}

	/**
	 * Restrict a list of post types to those a Homepage Posts or Carousel query may
	 * read: publicly-viewable types, plus any explicitly allow-listed via the
	 * `newspack_blocks_articles_allowed_post_types` filter.
	 *
	 * Every query those blocks build goes through this, so the front end, the editor
	 * routes (open to anyone who can edit posts, Contributors included) and the
	 * public articles route all serve the same post types. Disallowed types are
	 * dropped; the returned list may be empty when none qualify (the caller then
	 * returns no results).
	 *
	 * An empty request means `post`: blocks saved before the post type picker required
	 * a selection carry `"postType":[]`. WP_Query's own default widened to every type
	 * sharing a queried custom taxonomy, which this deliberately does not.
	 *
	 * @param array|string $post_types Requested post type(s).
	 * @return array Allowed post types (may be empty).
	 */
	public static function filter_viewable_post_types( $post_types ) {
		if ( empty( $post_types ) ) {
			$post_types = [ 'post' ];
		}
		/**
		 * Post types Homepage Posts and Carousel blocks may query in addition to the
		 * publicly-viewable ones. Each entry is an explicit, per-CPT decision to
		 * expose that type's published posts to unauthenticated callers, including
		 * through the public articles REST route — do not add types whose published
		 * content should stay off it. A non-viewable type that declares `newspack_blocks`
		 * support but is left off this list can still be picked in the block's post
		 * type panel, but its blocks render empty.
		 *
		 * @param string[] $allowed Post type slugs to allow. Default empty.
		 */
		$allowed = (array) apply_filters( 'newspack_blocks_articles_allowed_post_types', [] );
		return array_values(
			array_filter(
				(array) $post_types,
				function ( $type ) use ( $allowed ) {
					return is_string( $type ) && ( is_post_type_viewable( $type ) || in_array( $type, $allowed, true ) );
				}
			)
		);
	}

	/**
	 * Builds and returns query args based on block attributes.
	 *
	 * @param array $attributes An array of block attributes.
	 * @param array $block_name Name of the block requesting the query.
	 *
	 * @return array
	 */
	public static function build_articles_query( $attributes, $block_name ) {
		global $newspack_blocks_post_id;
		if ( ! $newspack_blocks_post_id ) {
			$newspack_blocks_post_id = array();
		}

		// Get all blocks and gather specificPosts ids of all eligible blocks.
		global $newspack_blocks_all_specific_posts_ids;
		if ( ! is_array( $newspack_blocks_all_specific_posts_ids ) ) {
			$blocks                                 = parse_blocks( get_the_content() );
			$block_names                            = array_unique( array_merge( self::get_specific_posts_block_names(), [ $block_name ] ) );
			$newspack_blocks_all_specific_posts_ids = self::get_specific_posts_from_blocks( $blocks, $block_names );
			if ( is_singular() ) {
				$newspack_blocks_all_specific_posts_ids = array_values( array_unique( array_merge( $newspack_blocks_all_specific_posts_ids, Contextual_Query::get_template_specific_posts() ) ) );
			}
		}

		// Every block render goes through here, including core's block-renderer route and draft
		// previews, which are open to anyone who can edit posts. So the post type restriction
		// lives here rather than in each caller.
		$post_type              = self::filter_viewable_post_types( isset( $attributes['postType'] ) ? $attributes['postType'] : [ 'post' ] );
		$included_post_statuses = self::get_included_post_statuses( $attributes );
		$authors                    = isset( $attributes['authors'] ) ? $attributes['authors'] : array();
		$categories                 = isset( $attributes['categories'] ) ? $attributes['categories'] : array();
		$include_subcategories      = isset( $attributes['includeSubcategories'] ) ? intval( $attributes['includeSubcategories'] ) : false;
		$category_join              = isset( $attributes['categoryJoinType'] ) ? $attributes['categoryJoinType'] : 'or';
		$tags                       = isset( $attributes['tags'] ) ? $attributes['tags'] : array();
		$custom_taxonomies          = isset( $attributes['customTaxonomies'] ) ? $attributes['customTaxonomies'] : array();
		$tag_exclusions             = isset( $attributes['tagExclusions'] ) ? $attributes['tagExclusions'] : array();
		$category_exclusions        = isset( $attributes['categoryExclusions'] ) ? $attributes['categoryExclusions'] : array();
		$custom_taxonomy_exclusions = isset( $attributes['customTaxonomyExclusions'] ) ? $attributes['customTaxonomyExclusions'] : array();
		$specific_posts             = isset( $attributes['specificPosts'] ) ? $attributes['specificPosts'] : array();
		$posts_to_show              = intval( $attributes['postsToShow'] );
		$specific_mode              = isset( $attributes['specificMode'] ) ? intval( $attributes['specificMode'] ) : false;
		$args                       = array(
			'post_type'           => $post_type,
			'post_status'         => $included_post_statuses,
			'suppress_filters'    => false,
			'ignore_sticky_posts' => true,
			'has_password'        => false,
			'is_newspack_query'   => true,
			'tax_query'           => [], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			// The total is only needed to decide whether a More button has a next page.
			'no_found_rows'       => empty( $attributes['moreButton'] ),
		);
		if ( ! $specific_mode && Contextual_Query::is_contextual( $attributes ) ) {
			$has_context_param = isset( $attributes['contextualQuery'] );
			$context           = $has_context_param
				? Contextual_Query::sanitize_context( $attributes['contextualQuery'] )
				: Contextual_Query::get_request_context();
			$post_type         = self::filter_viewable_post_types( $context['post_type'] ?? [ 'post' ] );

			$args = array_merge( $args, Contextual_Query::query_args_from_context( $context ) );

			$args['post_type']      = $post_type;
			$args['post_status']    = [ 'publish' ];
			$args['posts_per_page'] = $posts_to_show;
			$args['no_found_rows']  = empty( $attributes['moreButton'] );

			// Exclusions must be the same on every page or offsets drift; only a single post's Static picks are.
			if ( ! $has_context_param && self::should_deduplicate_block( $attributes ) && is_singular() ) {
				$args['post__not_in'] = array_values( // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
					array_unique( array_merge( $args['post__not_in'] ?? [], $newspack_blocks_all_specific_posts_ids ) )
				);
			}

			if ( ! $has_context_param && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
				$args['offset'] = Contextual_Query::get_offset( $attributes );
			}
		} elseif ( $specific_mode && $specific_posts ) {
			$args['posts_per_page'] = count( $specific_posts );
			$args['post__in']       = $specific_posts;
			$args['orderby']        = 'post__in';
		} else {
			$args['posts_per_page'] = $posts_to_show;
			if ( self::should_deduplicate_block( $attributes ) ) {
				if ( count( $newspack_blocks_all_specific_posts_ids ) ) {
					$args['post__not_in'] = $newspack_blocks_all_specific_posts_ids; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
				}
				$current_post_id = (int) get_queried_object_id();
				$args['post__not_in'] = array_merge( // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
					$args['post__not_in'] ?? [],
					array_keys( $newspack_blocks_post_id ),
					is_singular() && $current_post_id ? [ $current_post_id ] : []
				);
			}
			if ( $categories && count( $categories ) ) {
				if ( 'or' === $category_join && 1 === $include_subcategories ) {
					$children = [];
					foreach ( $categories as $parent ) {
						$children = array_merge( $children, get_categories( [ 'child_of' => $parent ] ) );
						foreach ( $children as $child ) {
							$categories[] = $child->term_id;
						}
					}
				}
				if ( 'or' === $category_join ) {
					$args['category__in'] = $categories;
				} else {
					$args['category__and'] = $categories;
				}
			}
			if ( $tags && count( $tags ) ) {
				$args['tag__in'] = $tags;
			}
			if ( $tag_exclusions && count( $tag_exclusions ) ) {
				$args['tag__not_in'] = $tag_exclusions;
			}
			if ( $category_exclusions && count( $category_exclusions ) ) {
				$args['category__not_in'] = $category_exclusions;
			}
			if ( ! empty( $custom_taxonomies ) ) {
				foreach ( $custom_taxonomies as $taxonomy ) {
					if ( ! empty( $taxonomy['slug'] ) && ! empty( $taxonomy['terms'] ) ) {
						$args['tax_query'][] = [
							'taxonomy'         => $taxonomy['slug'],
							'field'            => 'term_id',
							'terms'            => $taxonomy['terms'],
							'include_children' => false,
						];
					}
				}
			}
			if ( $custom_taxonomy_exclusions && count( $custom_taxonomy_exclusions ) ) {
				foreach ( $custom_taxonomy_exclusions as $exclusion ) {
					$args['tax_query'][] = [
						'field'            => 'term_id',
						'include_children' => false,
						'operator'         => 'NOT IN',
						'taxonomy'         => $exclusion['slug'],
						'terms'            => $exclusion['terms'],
					];
				}
			}

			if ( $authors && count( $authors ) ) {
				global $coauthors_plus;
				$is_co_authors_plus_active = is_object( $coauthors_plus ) && method_exists( $coauthors_plus, 'get_coauthor_by' );

				if ( ! $is_co_authors_plus_active ) {
					$args['author__in'] = $authors;
				} else {
					/**
					 * When CoAuthors Plus is active, we ignore the 'author__in' parameter and search only by the author taxonomy.
					 *
					 * If CAP has been activated recently, the author taxonomy may not have been populated yet. You'll need to run
					 * wp co-authors-plus create-author-terms-for-posts to make sure all posts have the author terms in place.
					 */
					$authors_term_ids = [];
					foreach ( $authors as $author_id ) {
						$co_author = $coauthors_plus->get_coauthor_by( 'id', $author_id );
						if ( is_object( $co_author ) ) {
							$term = $coauthors_plus->get_author_term( $co_author );
							if ( $term ) {
								$authors_term_ids[] = $term->term_id;
							} else {
								// If the author term does not exist, force a non-match, otherwise all posts will be returned.
								// CAP's cli command to create author terms will only create terms for users that have authored posts.
								$authors_term_ids[] = -1;
							}

							// If it's a guest author, also check the linked author.
							if ( 'guest-author' === $co_author->type && ! empty( $co_author->wp_user ) && $co_author->wp_user instanceof \WP_User ) {
								$term = $coauthors_plus->get_author_term( $co_author->wp_user );
								if ( $term ) {
									$authors_term_ids[] = $term->term_id;
								}
							}

							// If it's a regular wp user, check and include any linked guest authors.
							if ( 'wpuser' === $co_author->type ) {
								$linked_guest_author_post = self::get_linked_guest_author( $co_author->user_login );
								if ( $linked_guest_author_post ) {
									$linked_guest_author_object = $coauthors_plus->get_coauthor_by( 'id', $author_id );
									if ( is_object( $linked_guest_author_object ) ) {
										$term = $coauthors_plus->get_author_term( $linked_guest_author_object );
										if ( $term ) {
											$authors_term_ids[] = $term->term_id;
										}
									}
								}
							}
						}
					}
					if ( count( $authors_term_ids ) ) {
						$args['tax_query'][] = [
							'taxonomy' => 'author',
							'field'    => 'term_id',
							'terms'    => $authors_term_ids,
						];
					}
				}
			}
		}

		if ( ! empty( $attributes['stickyFirst'] ) && empty( $args['post__in'] ) ) {
			$sticky_ids = array_values( array_filter( array_map( 'intval', (array) get_option( 'sticky_posts', [] ) ) ) );
			if ( ! empty( $sticky_ids ) ) {
				$args['newspack_sticky_first'] = $sticky_ids;
			}
		}

		if ( empty( $post_type ) ) {
			// Every requested post type was disallowed. Match nothing rather than let
			// WP_Query fall back to its default post type.
			$args['post__in'] = [ 0 ];
		}

		/**
		 * Customize the WP_Query arguments to fetch post articles before the actual query is executed.
		 *
		 * The filter is called after the build_articles_query() function is called by a Newspack block to
		 * build the WP_Query arguments based on the given attributes and block requesting the query.
		 * When no requested post type is allowed, `post__in` is `[ 0 ]` so the query matches nothing;
		 * allow a post type through `newspack_blocks_articles_allowed_post_types` rather than here.
		 *
		 * @param array     $args       WP_Query arguments as created by build_articles_query()
		 * @param array     $attributes The attributes initial passed to build_articles_query()
		 * @param string    $block_name The name of the requesting block to create the query args for
		 */
		return apply_filters( 'newspack_blocks_build_articles_query', $args, $attributes, $block_name );
	}

	/**
	 * Run a Content Loop query that asks for sticky posts first.
	 *
	 * The posts are one ordered list: the matching sticky posts, newest first,
	 * then every other match in the query's own order. A small query finds the
	 * sticky posts and a second one reads the rest with the offset moved past
	 * them, so offsets and Load More page through sticky posts like any other
	 * post: they lead the first page and never repeat. Sorting the whole result
	 * by stickiness instead would sort every matched row. Both queries start
	 * from the query's current variables, so limits that `pre_get_posts`
	 * callbacks added carry over.
	 *
	 * @param array|null $posts Posts supplied by an earlier filter, or null.
	 * @param \WP_Query  $query The query.
	 * @return array|null
	 */
	public static function query_sticky_posts_first( $posts, $query ) {
		$sticky_ids = $query->get( 'newspack_sticky_first' );
		if ( null !== $posts || empty( $sticky_ids ) || ! is_array( $sticky_ids ) ) {
			return $posts;
		}

		$base     = (array) $query->query_vars;
		$per_page = max( 1, (int) $query->get( 'posts_per_page' ) );
		$offset   = '' !== $query->get( 'offset' ) ? max( 0, (int) $query->get( 'offset' ) ) : ( max( 1, (int) $query->get( 'paged' ) ) - 1 ) * $per_page;
		unset( $base['newspack_sticky_first'], $base['newspack_sticky_first_found'], $base['offset'], $base['paged'], $base['nopaging'] );
		// WP_Query fills these from the first queried term before posts_pre_query; passed back in, they would narrow the query to that term.
		foreach ( [ 'cat', 'category_name', 'tag_id', 'taxonomy', 'term', 'term_id' ] as $derived ) {
			if ( isset( $query->query[ $derived ] ) ) {
				$base[ $derived ] = $query->query[ $derived ];
			} else {
				unset( $base[ $derived ] );
			}
		}

		// WP_Query drops post__not_in once post__in is set, so both limits apply to the candidates here.
		$post__in   = array_map( 'intval', (array) $query->get( 'post__in' ) );
		$candidates = array_diff( array_map( 'intval', $sticky_ids ), array_map( 'intval', (array) $query->get( 'post__not_in' ) ) );
		if ( ! empty( $post__in ) ) {
			$candidates = array_intersect( $candidates, $post__in );
		}
		$candidates = array_values( array_filter( $candidates ) );
		$sticky     = [];
		if ( ! empty( $candidates ) ) {
			$sticky = ( new \WP_Query(
				array_merge(
					$base,
					[
						'post__in'       => $candidates,
						'posts_per_page' => count( $candidates ),
						'fields'         => 'ids',
						'no_found_rows'  => true,
					]
				)
			) )->posts;
			$sticky = array_map( 'intval', $sticky );
		}

		$shown     = array_slice( $sticky, $offset, $per_page );
		$remaining = $per_page - count( $shown );
		$rest_args = [
			'post__not_in'   => array_merge( array_map( 'intval', (array) $query->get( 'post__not_in' ) ), $sticky ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
			'offset'         => max( 0, $offset - count( $sticky ) ),
			'posts_per_page' => max( 1, $remaining ),
			'fields'         => 'ids',
		];
		if ( ! empty( $post__in ) ) {
			$rest_in               = array_values( array_diff( $post__in, $sticky ) );
			$rest_args['post__in'] = empty( $rest_in ) ? [ 0 ] : $rest_in;
		}
		$rest = new \WP_Query( array_merge( $base, $rest_args ) );
		$ids = array_merge( $shown, $remaining > 0 ? array_map( 'intval', $rest->posts ) : [] );

		$found = (int) $rest->found_posts + count( $sticky );
		$query->set( 'newspack_sticky_first_found', $found );
		$query->found_posts   = $found;
		$query->max_num_pages = (int) ceil( $found / $per_page );

		if ( 'ids' === $query->get( 'fields' ) ) {
			return $ids;
		}
		_prime_post_caches( $ids, $query->get( 'update_post_term_cache' ), $query->get( 'update_post_meta_cache' ) );
		return array_values( array_filter( array_map( 'get_post', $ids ) ) );
	}

	/**
	 * Keep the total a sticky-first query worked out, which WordPress would
	 * otherwise read from the last database query it ran.
	 *
	 * @param int       $found_posts Number of matched posts.
	 * @param \WP_Query $query       The query.
	 * @return int
	 */
	public static function sticky_first_found_posts( $found_posts, $query ) {
		$found = $query->get( 'newspack_sticky_first_found' );
		return '' === $found ? $found_posts : (int) $found;
	}

	/**
	 * Loads a template with given data in scope.
	 *
	 * @param string $template full Path to the template to be included.
	 * @param array  $data          Data to be passed into the template to be included.
	 * @return string
	 */
	public static function template_inc( $template, $data = array() ) { //phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( ! strpos( $template, '.php' ) ) {
			$template = $template . '.php';
		}
		if ( ! is_file( $template ) ) {
			return '';
		}
		ob_start();
		include $template;
		$contents = ob_get_contents();
		ob_end_clean();
		return $contents;
	}

	/**
	 * Prepare an array of authors, taking presence of CoAuthors Plus into account.
	 *
	 * @return object[] Array of user objects.
	 */
	public static function prepare_authors() {
		$authors = [];

		if ( function_exists( 'get_coauthors' ) ) {
			$authors = get_coauthors();
			foreach ( $authors as $author ) {
				$author->avatar = coauthors_get_avatar( $author, 48 );
				$author->url    = get_author_posts_url( $author->ID, $author->user_nicename );
			}
		}

		if ( empty( $authors ) ) {
			$id = get_the_author_meta( 'ID' );
			$authors = array(
				(object) array(
					'ID'            => $id,
					'avatar'        => get_avatar( $id, 48 ),
					'url'           => get_author_posts_url( $id ),
					'user_nicename' => get_the_author(),
					'display_name'  => get_the_author_meta( 'display_name' ),
				),
			);
		}

		/**
		 * Filters the authors array.
		 *
		 * @param object[] $authors Array of user objects.
		 */
		return apply_filters( 'newspack_blocks_post_authors', $authors );
	}

	/**
	 * Prepare a list of classes based on assigned tags, categories, post formats and types.
	 *
	 * @param string $post_id Post ID.
	 * @return string CSS classes.
	 */
	public static function get_term_classes( $post_id ) {
		$classes = [];

		$tags = get_the_terms( $post_id, 'post_tag' );
		if ( ! empty( $tags ) ) {
			foreach ( $tags as $tag ) {
				if ( ! empty( $tag->slug ) ) {
					$classes[] = 'tag-' . $tag->slug;
				}
			}
		}

		$categories = get_the_terms( $post_id, 'category' );
		if ( ! empty( $categories ) ) {
			foreach ( $categories as $cat ) {
				if ( ! empty( $cat->slug ) ) {
					$classes[] = 'category-' . $cat->slug;
				}
			}
		}

		foreach ( self::get_custom_taxonomies() as $tax ) {
			$terms = get_the_terms( $post_id, $tax['slug'] );
			if ( ! empty( $terms ) ) {
				foreach ( $terms as $term ) {
					if ( ! empty( $term->taxonomy ) && ! empty( $term->slug ) ) {
						$classes[] = $term->taxonomy . '-' . $term->slug;
					}
				}
			}
		}

		$post_type = get_post_type( $post_id );
		if ( false !== $post_type ) {
			$classes[] = 'type-' . $post_type;
		}

		/**
		 * Filter the array of class names before applying them to the HTML.
		 *
		 * @param array $classes Array of term class names.
		 *
		 * @return array Filtered array of term class names.
		 */
		$classes = apply_filters( 'newspack_blocks_term_classes', $classes );

		return implode( ' ', $classes );
	}

	/**
	 * Link to a post's category for a label: the Yoast SEO primary category when
	 * set, otherwise the post's first category.
	 *
	 * @param int $post_id Post ID.
	 * @return string Linked category name, or '' when the post has no category.
	 */
	public static function get_primary_category_link( $post_id ) {
		$category = false;
		if ( class_exists( 'WPSEO_Primary_Term' ) ) {
			$primary_term = new \WPSEO_Primary_Term( 'category', $post_id );
			$category_id  = $primary_term->get_primary_term();
			if ( $category_id ) {
				$category = get_term( $category_id );
			}
		}
		if ( ! $category ) {
			$categories_list = get_the_category( $post_id );
			if ( ! empty( $categories_list ) ) {
				$category = $categories_list[0];
			}
		}

		if ( ! is_a( $category, 'WP_Term' ) ) {
			return '';
		}

		$category_link      = get_category_link( $category->term_id );
		$category_formatted = esc_html( $category->name );

		if ( ! empty( $category_link ) ) {
			$category_formatted = '<a href="' . esc_url( $category_link ) . '">' . $category_formatted . '</a>';
		}

		return apply_filters( 'newspack_blocks_categories', $category_formatted );
	}

	/**
	 * Function to check if plugin is enabled, and if there are sponsors.
	 *
	 * @see https://github.com/Automattic/newspack-sponsors/blob/8ebf72ec4fe744bca405a1f6fe8cd5bce3a29e6a/includes/newspack-sponsors-theme-helpers.php#L35
	 *
	 * @param int|null    $id    ID of the post or archive term to get sponsors for.
	 *                           If not provided, we will try to guess based on context.
	 * @param string|null $scope Scope of the sponsors to get. Can be 'native' or
	 *                           'underwritten'. If provided, only sponsors with the
	 *                           matching scope will be returned. If not, all sponsors
	 *                           will be returned regardless of scope.
	 * @param string|null $type  Type of the $id given: 'post' or 'archive'. If not
	 *                           provided, we will try to guess based on context.
	 * @param array       $logo_options Optional array of logo options. Valid options:
	 *                                  maxwidth: max width of the logo image, in pixels.
	 *                                  maxheight: max height of the logo image, in pixels.
	 * @return array Array of sponsors.
	 */
	public static function get_all_sponsors( $id = null, $scope = 'native', $type = 'post', $logo_options = array(
		'maxwidth'  => 80,
		'maxheight' => 40,
	) ) {
		if ( 'post' === $type && $id && ! self::post_may_have_sponsors( (int) $id ) ) {
			return false;
		}
		if ( function_exists( '\Newspack_Sponsors\get_sponsors_for_post' ) ) {
			if ( is_singular() ) {
				$scope_override = get_post_meta( $id, 'newspack_sponsor_sponsorship_scope', true );

				// Scope override: if post is set to display as native-sponsored, return all sponsors.
				if ( 'native' === $scope_override ) {
					$scope = null;
				}

				// Scope override: if post is set to display as underwritten, return nothing.
				if ( 'underwritten' === $scope_override ) {
					return [];
				}
			}

			return \Newspack_Sponsors\get_all_sponsors( $id, $scope, $type, $logo_options ); // phpcs:ignore PHPCompatibility.LanguageConstructs.NewLanguageConstructs.t_ns_separatorFound
		}

		return false;
	}

	/**
	 * Whether a post can have sponsors: a sponsor is assigned to it, or to one
	 * of its categories or tags. newspack-sponsors runs two queries per post to
	 * find the sponsors of its categories and tags, which most posts don't
	 * have, so this answers from the post's cached terms and one lookup of the
	 * sponsored terms per request.
	 *
	 * @param int $post_id Post ID.
	 * @return bool False only when the post certainly has no sponsors.
	 */
	public static function post_may_have_sponsors( int $post_id ): bool {
		if ( ! class_exists( '\Newspack_Sponsors\Core' ) || ! defined( '\Newspack_Sponsors\Core::NEWSPACK_SPONSORS_TAX' ) ) {
			return true;
		}
		$direct = get_the_terms( $post_id, \Newspack_Sponsors\Core::NEWSPACK_SPONSORS_TAX );
		if ( is_wp_error( $direct ) || ! empty( $direct ) ) {
			return true;
		}
		$sponsored = self::get_sponsored_term_ids();
		if ( null === $sponsored ) {
			return true;
		}
		if ( empty( $sponsored ) ) {
			return false;
		}
		$terms = array_merge( (array) get_the_category( $post_id ), (array) get_the_tags( $post_id ) );
		foreach ( $terms as $term ) {
			if ( $term instanceof \WP_Term && isset( $sponsored[ $term->term_id ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Most published sponsors the sponsored terms lookup reads. Past it, every
	 * post is looked up in full.
	 */
	const MAX_SPONSORS_LOOKUP = 500;

	/**
	 * Categories and tags that published sponsors are assigned to, looked up
	 * this request: false when they can't all be read, null before the lookup.
	 *
	 * @var array<int, true>|false|null
	 */
	private static $sponsored_term_ids = null;

	/**
	 * IDs of the categories and tags published sponsors are assigned to.
	 *
	 * @return array<int, true>|null Term ID => true, or null if they can't all be read.
	 */
	private static function get_sponsored_term_ids(): ?array {
		if ( null !== self::$sponsored_term_ids ) {
			return false === self::$sponsored_term_ids ? null : self::$sponsored_term_ids;
		}
		$sponsor_ids = ( new \WP_Query(
			[
				'is_sponsors'    => 1,
				'post_type'      => \Newspack_Sponsors\Core::NEWSPACK_SPONSORS_CPT,
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'posts_per_page' => self::MAX_SPONSORS_LOOKUP + 1,
				'no_found_rows'  => true,
			]
		) )->posts;
		if ( count( $sponsor_ids ) > self::MAX_SPONSORS_LOOKUP ) {
			self::$sponsored_term_ids = false;
			return null;
		}
		$term_ids = empty( $sponsor_ids ) ? [] : get_terms(
			[
				'taxonomy'   => [ 'category', 'post_tag' ],
				'object_ids' => $sponsor_ids,
				'fields'     => 'ids',
				'hide_empty' => false,
			]
		);
		if ( is_wp_error( $term_ids ) ) {
			self::$sponsored_term_ids = false;
			return null;
		}
		self::$sponsored_term_ids = array_fill_keys( array_map( 'intval', $term_ids ), true );
		return self::$sponsored_term_ids;
	}

	/**
	 * Forget the sponsored terms looked up this request.
	 */
	public static function reset_sponsored_terms(): void {
		self::$sponsored_term_ids = null;
	}

	/**
	 * Function to return sponsor 'flag' from first sponsor.
	 *
	 * @param array  $sponsors Array of sponsors.
	 * @param string $id Post ID.
	 * @return string|boolean Sponsor flag label, or false if none found.
	 */
	public static function get_sponsor_label( $sponsors = null, $id = null ) {
		if ( null === $sponsors && ! empty( $id ) ) {
			$sponsors = self::get_all_sponsors( $id );
		}

		if ( ! empty( $sponsors ) ) {
			$sponsor_flag = $sponsors[0]['sponsor_flag'];
			return $sponsor_flag;
		}

		return false;
	}

	/**
	 * Outputs the sponsor byline markup for the theme.
	 *
	 * @param array  $sponsors Array of sponsors.
	 * @param string $id Post ID.
	 * @return array|boolean Array of Sponsor byline information, or false if none found.
	 */
	public static function get_sponsor_byline( $sponsors = null, $id = null ) {
		if ( null === $sponsors & ! empty( $id ) ) {
			$sponsors = self::get_all_sponsors( $id );
		}

		if ( ! empty( $sponsors ) ) {
			$sponsor_count = count( $sponsors );
			$i             = 1;
			$sponsor_list  = [];

			foreach ( $sponsors as $sponsor ) {
				$i++;
				if ( $sponsor_count === $i ) :
					/* translators: separates last two sponsor names; needs a space on either side. */
					$sep = esc_html__( ' and ', 'newspack-content-blocks' );
				elseif ( $sponsor_count > $i ) :
					/* translators: separates all but the last two sponsor names; needs a space at the end. */
					$sep = esc_html__( ', ', 'newspack-content-blocks' );
				else :
					$sep = '';
				endif;

				$sponsor_list[] = array(
					'byline' => $sponsor['sponsor_byline'],
					'url'    => $sponsor['sponsor_url'],
					'name'   => $sponsor['sponsor_name'],
					'sep'    => $sep,
				);
			}
			return $sponsor_list;
		}

		return false;
	}

	/**
	 * Outputs set of sponsor logos with links.
	 *
	 * @param array  $sponsors Array of sponsors.
	 * @param string $id Post ID.
	 * @return array Array of sponsor logo images, or false if none found.
	 */
	public static function get_sponsor_logos( $sponsors = null, $id = null ) {
		if ( null === $sponsors && ! empty( $id ) ) {
			$sponsors = self::get_all_sponsors(
				$id,
				'native',
				'post',
				array(
					'maxwidth'  => 80,
					'maxheight' => 40,
				)
			);
		}

		if ( ! empty( $sponsors ) ) {
			$sponsor_logos = [];
			foreach ( $sponsors as $sponsor ) {
				if ( ! empty( $sponsor['sponsor_logo'] ) ) :
					$sponsor_logos[] = array(
						'url'    => $sponsor['sponsor_url'],
						'src'    => esc_url( $sponsor['sponsor_logo']['src'] ),
						'alt'    => esc_attr( $sponsor['sponsor_name'] ),
						'width'  => esc_attr( $sponsor['sponsor_logo']['img_width'] ),
						'height' => esc_attr( $sponsor['sponsor_logo']['img_height'] ),
					);
				endif;
			}

			return $sponsor_logos;
		}

		return false;
	}

	/**
	 * If at least one native sponsor is set to display both sponsors and authors, show the authors.
	 *
	 * @param array $sponsors Array of sponsors.
	 *
	 * @return boolean True if we should display both sponsors and categories, false if we should display only sponsors.
	 */
	public static function newspack_display_sponsors_and_authors( $sponsors ) {
		if ( function_exists( '\Newspack_Sponsors\newspack_display_sponsors_and_authors' ) ) {
			return \Newspack_Sponsors\newspack_display_sponsors_and_authors( $sponsors );
		}
		return false;
	}

	/**
	 * If at least one native sponsor is set to display both sponsors and categories, show the categories.
	 *
	 * @param array $sponsors Array of sponsors.
	 *
	 * @return boolean True if we should display both sponsors and categories, false if we should display only sponsors.
	 */
	public static function newspack_display_sponsors_and_categories( $sponsors ) {
		if ( function_exists( '\Newspack_Sponsors\newspack_display_sponsors_and_categories' ) ) {
			return \Newspack_Sponsors\newspack_display_sponsors_and_categories( $sponsors );
		}
		return false;
	}

	/**
	 * Support for Tag Labels.
	 *
	 * @param int|WP_Post|null $post Post to retrieve tag labels for.
	 *
	 * @return array|null Tag labels, if any, for this post.
	 */
	public static function get_tag_labels( $post = null ) {
		if ( class_exists( '\Newspack\Tag_Labels' ) && method_exists( '\Newspack\Tag_Labels', 'get_labels_for_post' ) ) {
			return \Newspack\Tag_Labels::get_labels_for_post( $post );
		}

		return null;
	}

	/**
	 * Outputs HTML for given tag labels.
	 *
	 * @param array|null $labels Labels to display.
	 * @param bool       $links  Whether to include links to tag archives.
	 *
	 * @return void
	 */
	public static function display_tag_labels( $labels = null, $links = true ) {
		if ( class_exists( '\Newspack\Tag_Labels' ) && method_exists( '\Newspack\Tag_Labels', 'display' ) ) {
			\Newspack\Tag_Labels::display( $labels, $links, 'div' );
		}
	}

	/**
	 * Function to override WooCommerce Membership's Excerpt Length filter.
	 *
	 * @return string Current post's original excerpt.
	 */
	public static function remove_wc_memberships_excerpt_limit() {
		$excerpt = get_the_excerpt( get_the_id() );
		return $excerpt;
	}

	/**
	 * Filter for excerpt length.
	 *
	 * @param array $attributes The block's attributes.
	 */
	public static function filter_excerpt( $attributes ) {
		if ( empty( $attributes['excerptLength'] ) || ! $attributes['showExcerpt'] ) {
			return;
		}

		self::$newspack_blocks_excerpt_closure = function( $text = '', $post = null ) use ( $attributes ) {
			// If we have a manually entered excerpt, use that and allow some tags.
			if ( ! empty( $post->post_excerpt ) ) {
				$excerpt      = $post->post_excerpt;
				$allowed_tags = '<em>,<i>,<strong>,<b>,<u>,<ul>,<ol>,<li>,<h1>,<h2>,<h3>,<h4>,<h5>,<h6>,<img>,<a>,<p>';
			} else {
				// If we don't, built an excerpt but allow no tags.
				$excerpt      = $post->post_content;
				$allowed_tags = '';

				// Jetpack's paywall only applies to the_content, which this excerpt skips, so ensure
				// gated posts get the text above the Paywall block or nothing. Like Access Control,
				// this applies to every reader, not just those without access, so the block's render
				// cache stays safe to share.
				if (
					has_filter( 'the_content', 'Automattic\Jetpack\Extensions\Subscriptions\add_paywall' )
					&& method_exists( 'Jetpack_Memberships', 'get_post_access_level' )
					&& 'everybody' !== \Jetpack_Memberships::get_post_access_level( $post->ID )
				) {
					$paywall_block = '<!-- wp:jetpack/paywall /-->';
					$excerpt       = false !== strpos( $excerpt, $paywall_block ) ? strstr( $excerpt, $paywall_block, true ) : '';
				}
			}

			// Recreate logic from wp_trim_excerpt (https://developer.wordpress.org/reference/functions/wp_trim_excerpt/).
			$excerpt = strip_shortcodes( $excerpt );
			// Strip blocks the content gate withholds from the public before
			// excerpt_remove_blocks() flattens the block structure.
			if ( class_exists( 'Newspack\Block_Visibility' ) && method_exists( 'Newspack\Block_Visibility', 'strip_blocks_hidden_from_public' ) ) {
				$excerpt = \Newspack\Block_Visibility::strip_blocks_hidden_from_public( $excerpt );
			}
			$excerpt = excerpt_remove_blocks( $excerpt );
			$excerpt = wpautop( $excerpt );
			$excerpt = str_replace( ']]>', ']]&gt;', $excerpt );

			// Strip HTML tags except for the explicitly allowed tags.
			$excerpt = strip_tags( $excerpt, $allowed_tags ); // phpcs:ignore WordPressVIPMinimum.Functions.StripTags.StripTagsTwoParameters

			// Get excerpt length. If not provided a valid length, use the default excerpt length.
			if ( empty( $attributes['excerptLength'] ) || ! is_numeric( $attributes['excerptLength'] ) ) {
				$excerpt_length = 55;
			} else {
				$excerpt_length = $attributes['excerptLength'];
			}

			// Set excerpt length (https://core.trac.wordpress.org/ticket/29533#comment:3).
			$excerpt = force_balance_tags( html_entity_decode( wp_trim_words( htmlentities( $excerpt, ENT_COMPAT ), $excerpt_length, static::more_excerpt(), ENT_COMPAT ) ) );

			return $excerpt;
		};
		add_filter( 'get_the_excerpt', self::$newspack_blocks_excerpt_closure, 11, 2 );
	}

	/**
	 * Remove excerpt filter after Homepage Posts block loop.
	 */
	public static function remove_excerpt_filter() {
		if ( static::$newspack_blocks_excerpt_closure ) {
			remove_filter( 'get_the_excerpt', static::$newspack_blocks_excerpt_closure, 11 );
		}
	}

	/**
	 * Filter for excerpt length.
	 *
	 * @deprecated
	 * @param array $attributes The block's attributes.
	 */
	public static function filter_excerpt_length( $attributes ) {
		// If showing excerpt, filter the length using the block attribute.
		if ( isset( $attributes['excerptLength'] ) && $attributes['showExcerpt'] ) {
			self::$newspack_blocks_excerpt_length_closure = add_filter(
				'excerpt_length',
				function() use ( $attributes ) {
					if ( $attributes['excerptLength'] ) {
						return $attributes['excerptLength'];
					}
					return 55;
				},
				999
			);
			add_filter( 'wc_memberships_trimmed_restricted_excerpt', [ __CLASS__, 'remove_wc_memberships_excerpt_limit' ], 999 );
		}
	}

	/**
	 * Remove excerpt length filter after Homepage Posts block loop.
	 *
	 * @deprecated
	 */
	public static function remove_excerpt_length_filter() {
		if ( self::$newspack_blocks_excerpt_length_closure ) {
			remove_filter(
				'excerpt_length',
				self::$newspack_blocks_excerpt_length_closure,
				999
			);
			remove_filter( 'wc_memberships_trimmed_restricted_excerpt', [ __CLASS__, 'remove_wc_memberships_excerpt_limit' ] );
		}
	}

	/**
	 * Print the current post's content as every reader may see it.
	 *
	 * The block's markup is cached with no reader in the key, so blocks that
	 * Access Control restricts have to be left out for everyone, including a
	 * reader who has access. They see those blocks on the post's own page.
	 */
	public static function the_listing_content(): void {
		// Not method_exists(): the method is private in some newspack-plugin releases.
		if ( is_callable( [ 'Newspack\Content_Gate', 'in_listing_context' ] ) ) {
			\Newspack\Content_Gate::in_listing_context( 'the_content' );
			return;
		}
		the_content();
	}

	/**
	 * Return a excerpt more replacement when using the 'Read More' link.
	 */
	public static function more_excerpt() {
		return '…';
	}

	/**
	 * Filter for excerpt ellipsis.
	 *
	 * @deprecated
	 * @param array $attributes The block's attributes.
	 */
	public static function filter_excerpt_more( $attributes ) {
		// If showing the 'Read More' link, modify the ellipsis.
		if ( $attributes['showReadMore'] ) {
			add_filter( 'excerpt_more', [ __CLASS__, 'more_excerpt' ], 999 );
		}
	}

	/**
	 * Remove excerpt ellipsis filter after Homepage Posts block loop.
	 *
	 * @deprecated
	 */
	public static function remove_excerpt_more_filter() {
		remove_filter( 'excerpt_more', [ __CLASS__, 'more_excerpt' ], 999 );
	}

	/**
	 * Utility to get the link for the given post ID. If the post has an external URL meta value, use that.
	 * Otherwise, use the permalink. But if the post type doesn't have a public singular view, don't link.
	 *
	 * @param int $post_id Post ID for which to get the link. Will default to current post if none given.
	 * @return string|boolean The URL for the post, or false if it can't be linked to.
	 */
	public static function get_post_link( $post_id = null ) {
		if ( null === $post_id ) {
			$post_id = get_the_ID();
		}

		$post_type        = get_post_type( $post_id );
		$sponsor_url      = get_post_meta( $post_id, 'newspack_sponsor_url', true );
		$supporter_url    = get_post_meta( $post_id, 'newspack_supporter_url', true );
		$external_url     = ! empty( $sponsor_url ) ? $sponsor_url : $supporter_url;
		$post_type_info   = get_post_type_object( $post_type );
		$link             = ! empty( $external_url ) ? $external_url : get_permalink();
		$should_have_link = ! empty( $post_type_info->public ) || ! empty( $external_url ); // False if a sponsor or supporter without an external URL.

		return $should_have_link ? $link : false;
	}

	/**
	 * Get the post statuses a block query may use for the current user.
	 *
	 * @param array $attributes Block attributes, or request params carrying the same key.
	 * @return string[] Post statuses.
	 */
	public static function get_included_post_statuses( $attributes ) {
		if ( ! current_user_can( 'edit_others_posts' ) || empty( $attributes['includedPostStatuses'] ) ) {
			return [ 'publish' ];
		}
		// Only the statuses the block editor offers. Anything else (private, or core's request-*
		// statuses) would let the editor routes read content the block was never meant to show.
		// An empty list would let WP_Query choose, which adds private posts.
		$post_statuses = array_values( array_intersect( (array) $attributes['includedPostStatuses'], [ 'publish', 'draft', 'future' ] ) );
		return empty( $post_statuses ) ? [ 'publish' ] : $post_statuses;
	}

	/**
	 * Get post status label.
	 */
	public static function get_post_status_label() {
		$post_status          = get_post_status();
		$post_statuses_labels = [
			'draft'  => __( 'Draft', 'newspack-content-blocks' ),
			'future' => __( 'Scheduled', 'newspack-content-blocks' ),
		];
		if ( 'publish' !== $post_status ) {
			ob_start();
			?>
				<div class="newspack-preview-label"><?php echo esc_html( $post_statuses_labels[ $post_status ] ); ?></div>
			<?php
			return ob_get_clean();
		}
	}

	/**
	 * Get an array of allowed HTML attributes for sanitizing image markup.
	 * For use with wp_kses: https://developer.wordpress.org/reference/functions/wp_kses/
	 *
	 * @return array
	 */
	public static function get_sanitized_image_attributes() {
		return [
			'img'      => [
				'alt'      => true,
				'class'    => true,
				'data-*'   => true,
				'decoding' => true,
				'height'   => true,
				'loading'  => true,
				'sizes'    => true,
				'src'      => true,
				'srcset'   => true,
				'width'    => true,
			],
			'noscript' => [],
			'a'        => [
				'href' => true,
			],
		];
	}

	/**
	 * Get post date to be displayed.
	 *
	 * @param WP_Post $post Post object.
	 * @return string Date string.
	 */
	public static function get_displayed_post_date( $post = null ) {
		if ( $post === null ) {
			$post = get_post();
		}
		return apply_filters( 'newspack_blocks_displayed_post_date', mysql_to_rfc3339( $post->post_date ), $post );
	}

	/**
	 * Get post date in ISO-8601 format to be used in the datetime attribute.
	 *
	 * @param WP_Post $post Post object.
	 * @return string Date string in ISO-8601 format.
	 */
	public static function get_datetime_post_date( $post = null ) {
		if ( $post === null ) {
			$post = get_post();
		}
		/**
		 * Filters the post date used for the datetime attribute.
		 *
		 * @param string Date string in a format appropriate for datetime attributes.
		 */
		return apply_filters( 'newspack_blocks_displayed_post_date', get_post_datetime( $post )->format( 'c' ), $post );
	}

	/**
	 * Get post date to be displayed, formatted.
	 *
	 * @param WP_Post $post Post object.
	 * @return string Formatted date.
	 */
	public static function get_formatted_displayed_post_date( $post = null ) {
		if ( $post === null ) {
			$post = get_post();
		}
		$date           = self::get_displayed_post_date( $post );
		$date           = new \DateTime( $date );
		$date_format    = get_option( 'date_format' );
		$date_formatted = date_i18n( $date_format, $date->getTimestamp() );
		return apply_filters( 'newspack_blocks_formatted_displayed_post_date', $date_formatted, $post );
	}

	/**
	 * Whether a post's card shows when the post was last updated instead of
	 * when it was published.
	 *
	 * @param WP_Post $post Post object.
	 * @return bool
	 */
	public static function should_display_updated_date( $post = null ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return false;
		}
		/**
		 * Filters whether a post's card shows when the post was last updated
		 * instead of when it was published.
		 *
		 * With the Newspack plugin active, a card shows it only where the
		 * post's byline would too, so a plugin turning it on for a post may
		 * also need `newspack_updated_date_override`.
		 *
		 * @param bool    $display Whether to show the updated date. Default false.
		 * @param WP_Post $post    Post object.
		 */
		return (bool) apply_filters( 'newspack_blocks_display_updated_date', false, $post );
	}

	/**
	 * Get the post's updated date to be displayed, formatted.
	 *
	 * @param WP_Post $post Post object.
	 * @return string Formatted date.
	 */
	public static function get_formatted_displayed_updated_date( $post = null ) {
		$post = get_post( $post );
		/**
		 * Filters the formatted date a post's card shows as its updated date.
		 *
		 * @param string  $date_formatted Formatted date.
		 * @param WP_Post $post           Post object.
		 */
		return apply_filters( 'newspack_blocks_formatted_displayed_updated_date', get_the_modified_date( '', $post ), $post );
	}

	/**
	 * Get article meta footer.
	 *
	 * @param WP_Post $post Post object.
	 */
	public static function get_article_meta_footer( $post = null ) {
		if ( $post === null ) {
			$post = get_post();
		}
		$meta_footer = apply_filters( 'newspack_blocks_article_meta_footer', '', $post );
		if ( strlen( $meta_footer ) > 0 ) {
			return '<span style="margin: 0 6px;" class="newspack_blocks__article-meta-footer__separator">|</span>' . $meta_footer;
		}
	}

	/**
	 * Get an image caption, optionally with credit appended.
	 *
	 * @param int  $attachment_id Attachment ID of the image.
	 * @param bool $include_caption Whether to include the caption.
	 * @param bool $include_credit Whether to include the credit.
	 * @param int  $post_id ID of the post the image is featured on, if any.
	 *
	 * @return string
	 */
	public static function get_image_caption( $attachment_id = null, $include_caption = true, $include_credit = false, $post_id = null ) {
		if ( ! $attachment_id || ( ! $include_caption && ! $include_credit ) ) {
			return '';
		}

		$caption = '';
		if ( $include_caption ) {
			// A post's own featured image caption replaces the Media Library caption. Its
			// "Include image credit" toggle is not applied: the block's credit setting decides.
			// Filtered here because the editor preview prints this value as HTML, and under a
			// theme that doesn't register the field, nothing filters it when it is saved.
			if ( $post_id && get_post_meta( $post_id, 'newspack_post_featured_image_caption_enabled', true ) ) {
				$caption = trim( wp_kses_post( (string) get_post_meta( $post_id, 'newspack_post_featured_image_caption', true ) ) );
			}
			if ( '' === $caption ) {
				$caption = wp_get_attachment_caption( $attachment_id );
			}
		}
		$credit = '';

		if ( $include_credit && method_exists( 'Newspack\Newspack_Image_Credits', 'get_media_credit_string' ) ) {
			$credit = \Newspack\Newspack_Image_Credits::get_media_credit_string( $attachment_id );
		}

		$full_caption = trim( $caption . ' ' . $credit );
		if ( empty( $full_caption ) ) {
			return '';
		}

		$combined_caption = sprintf(
			'<figcaption%1$s>%2$s</figcaption>',
			! empty( $credit ) ? ' class="has-credit"' : '',
			$full_caption
		);

		return $combined_caption;
	}

	/**
	 * Inline tags this plugin allows in a post subtitle.
	 *
	 * The theme owns the subtitle and sanitizes it on write, but a value stored before
	 * that was in place is still raw, so the plugin filters it on the way out rather
	 * than trusting the meta.
	 *
	 * @return array Allowed tags in wp_kses() form.
	 */
	public static function get_post_subtitle_allowed_tags() {
		return array(
			'b'      => true,
			'strong' => true,
			'i'      => true,
			'em'     => true,
			'mark'   => true,
			'u'      => true,
			'small'  => true,
			'sub'    => true,
			'sup'    => true,
			'a'      => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
		);
	}

	/**
	 * Limit a post subtitle to the inline tags this plugin renders.
	 *
	 * @param string $subtitle Raw subtitle.
	 * @return string Sanitized subtitle.
	 */
	public static function sanitize_post_subtitle( $subtitle ) {
		return wp_kses( (string) $subtitle, self::get_post_subtitle_allowed_tags() );
	}

	/**
	 * Get the guest author linked to a WP user account (Co-Authors Plus).
	 *
	 * Same lookup as `WP_REST_Newspack_Authors_Controller::get_linked_guest_author()` in
	 * newspack-plugin, duplicated so this plugin doesn't depend on it. Also used by the
	 * authors REST endpoint.
	 *
	 * @param string $user_login The user's login.
	 * @return \WP_Post|false The guest author post, or false if none is linked.
	 */
	public static function get_linked_guest_author( $user_login ) {
		$linked_guest_authors = get_posts(
			[
				'post_type'      => 'guest-author',
				'posts_per_page' => 1,
				'meta_key'       => 'cap-linked_account', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $user_login, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			]
		);

		return 0 < count( $linked_guest_authors ) ? reset( $linked_guest_authors ) : false;
	}

	/**
	 * Add hooks and filters.
	 */
	public static function init() {
		add_action( 'after_setup_theme', [ __CLASS__, 'add_image_sizes' ] );
		add_filter( 'intermediate_image_sizes_advanced', [ __CLASS__, 'maybe_skip_article_block_image_subsizes' ] );
		add_post_type_support( 'post', 'newspack_blocks' );
		add_post_type_support( 'page', 'newspack_blocks' );
		add_filter( 'the_content', [ __CLASS__, 'start_content_render_pass' ], PHP_INT_MIN );
		add_filter( 'the_content', [ __CLASS__, 'end_content_render_pass' ], PHP_INT_MAX );
		add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'push_rest_route' ], 10, 3 );
		add_filter( 'rest_request_after_callbacks', [ __CLASS__, 'pop_rest_route' ], 10, 3 );
		add_filter( 'posts_pre_query', [ __CLASS__, 'query_sticky_posts_first' ], 10, 2 );
		add_filter( 'found_posts', [ __CLASS__, 'sticky_first_found_posts' ], 10, 2 );

		/**
		 * Disable NextGEN's `C_NextGen_Shortcode_Manager`.
		 *
		 * The way it currently parses `the_content` conflicts with the REST API
		 * request to save a post containing a Homepage Posts block. This is due to
		 * how it uses output buffering through `ob_start()` on REST requests.
		 *
		 * @link https://plugins.trac.wordpress.org/browser/nextgen-gallery/tags/3.23/non_pope/class.nextgen_shortcode_manager.php#L193.
		 */
		if ( ! defined( 'NGG_DISABLE_SHORTCODE_MANAGER' ) ) {
			define( 'NGG_DISABLE_SHORTCODE_MANAGER', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		}
	}
}
