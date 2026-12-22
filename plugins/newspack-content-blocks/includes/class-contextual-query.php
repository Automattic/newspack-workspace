<?php
/**
 * Contextual query mode for the Content Loop block.
 *
 * @package Newspack_Content_Blocks
 */

namespace Newspack_Content_Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Builds Content Loop queries from the page being viewed, and keeps stacked
 * contextual blocks and the archive's /page/N/ URLs in step.
 */
class Contextual_Query {

	/**
	 * Most terms a context may carry.
	 */
	const MAX_TERMS = 50;

	/**
	 * Most characters kept from a search string.
	 */
	const MAX_SEARCH_LENGTH = 200;

	/**
	 * Most extra post IDs a context may leave out.
	 */
	const MAX_SKIP_IDS = 100;

	/**
	 * Value that marks a post shown by a contextual block in the deduplication list.
	 */
	const DEDUP_MARKER = 'contextual';

	/**
	 * Transient that caches whether the site may page contextual blocks with a Pagination block.
	 */
	const PAGINATION_FLAG = 'newspack_content_blocks_contextual_pagination';

	/**
	 * Blocks of core's Pagination block family.
	 */
	const PAGINATION_BLOCKS = [
		'core/query-pagination',
		'core/query-pagination-previous',
		'core/query-pagination-numbers',
		'core/query-pagination-next',
	];

	/**
	 * Whether a contextual block has shown posts in this request.
	 *
	 * @return bool
	 */
	public static function has_shown_contextual_posts(): bool {
		global $newspack_blocks_post_id;
		return is_array( $newspack_blocks_post_id ) && in_array( self::DEDUP_MARKER, $newspack_blocks_post_id, true );
	}

	/**
	 * Posts shown so far by deduplicating contextual blocks in this request.
	 *
	 * @var int
	 */
	private static int $rendered_count = 0;

	/**
	 * Whether a deduplicating contextual block that put sticky posts first has
	 * rendered in this request.
	 *
	 * @var bool
	 */
	private static bool $rendered_sticky_first = false;

	/**
	 * Scans of templates, keyed by a hash of their content: their contextual
	 * blocks, the posts their deduplicating Static blocks pick, and whether a
	 * Pagination block outside a Query Loop pages them.
	 *
	 * @var array<string, array{blocks: array[], specific_posts: int[], pagination: bool}>
	 */
	private static array $template_blocks_cache = [];

	/**
	 * Contextual blocks in the content of single posts, keyed by post ID and a
	 * hash of the content.
	 *
	 * @var array<string, array[]>
	 */
	private static array $content_blocks_cache = [];

	/**
	 * Add hooks.
	 */
	public static function init(): void {
		add_filter( 'pre_handle_404', [ __CLASS__, 'handle_404' ], 10, 2 );
		add_filter( 'render_block_context', [ __CLASS__, 'provide_pagination_context' ], 10, 2 );
		foreach ( [ 'save_post_wp_template', 'save_post_wp_template_part', 'save_post_wp_block', 'switch_theme', 'upgrader_process_complete' ] as $hook ) {
			add_action( $hook, [ __CLASS__, 'forget_pagination_flag' ] );
		}
		add_action( 'deleted_post', [ __CLASS__, 'forget_pagination_flag_on_delete' ], 10, 2 );
	}

	/**
	 * Give a Pagination block placed outside a Query Loop the context of the
	 * main query, so it pages the archive like one that inherits the query.
	 * The contextual blocks keep in step with the archive's pages, and
	 * self::handle_404() sets the main query's page count from them.
	 *
	 * @param array $context      Block context.
	 * @param array $parsed_block Parsed block.
	 * @return array
	 */
	public static function provide_pagination_context( $context, $parsed_block ) {
		if ( ! is_array( $context ) || ! in_array( $parsed_block['blockName'] ?? '', self::PAGINATION_BLOCKS, true ) || isset( $context['query'] ) ) {
			return $context;
		}
		$context['query'] = [ 'inherit' => true ];
		return $context;
	}

	/**
	 * Whether the templates, template parts, synced patterns and registered
	 * patterns of the site hold both a contextual block and a Pagination
	 * block outside a Query Loop. A cheap check that lets archive requests
	 * skip resolving their template.
	 *
	 * The answer is cached against the active theme and its version, so a
	 * theme update starts afresh, and dropped whenever a template, template
	 * part or synced pattern is saved.
	 *
	 * @return bool
	 */
	public static function site_has_contextual_pagination(): bool {
		$theme     = wp_get_theme();
		$cache_key = implode(
			'|',
			[
				get_stylesheet(),
				get_template(),
				$theme->get( 'Version' ),
				$theme->parent() ? $theme->parent()->get( 'Version' ) : '',
				NEWSPACK_CONTENT_BLOCKS_VERSION,
				implode( ',', Blocks::get_query_block_names() ),
			]
		);
		$cached    = get_transient( self::PAGINATION_FLAG );
		if ( is_array( $cached ) && ( $cached['key'] ?? '' ) === $cache_key ) {
			return (bool) $cached['value'];
		}

		$contents = [];
		if ( function_exists( 'get_block_templates' ) ) {
			foreach ( [ 'wp_template', 'wp_template_part' ] as $type ) {
				foreach ( get_block_templates( [], $type ) as $template ) {
					$contents[] = (string) $template->content;
				}
			}
		}
		if ( class_exists( 'WP_Block_Patterns_Registry' ) ) {
			foreach ( \WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $pattern ) {
				$contents[] = (string) ( $pattern['content'] ?? '' );
			}
		}
		global $wpdb;
		$synced   = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT post_content FROM {$wpdb->posts} WHERE post_type = 'wp_block' AND post_status = 'publish' AND post_content LIKE %s",
				'%' . $wpdb->esc_like( 'contextualMode' ) . '%'
			)
		);
		$contents = array_merge( $contents, array_map( 'strval', $synced ) );

		$block_names    = Blocks::get_query_block_names();
		$has_contextual = false;
		$has_pagination = false;
		foreach ( $contents as $content ) {
			if ( false === strpos( $content, 'contextualMode' ) && false === strpos( $content, '<!-- wp:query-pagination' ) ) {
				continue;
			}
			$scan           = self::scan_blocks( parse_blocks( $content ), $block_names );
			$has_contextual = $has_contextual || ! empty( $scan['blocks'] );
			$has_pagination = $has_pagination || $scan['pagination'];
			if ( $has_contextual && $has_pagination ) {
				break;
			}
		}

		$last_id = 0;
		while ( $has_contextual && ! $has_pagination ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"SELECT ID, post_content FROM {$wpdb->posts} WHERE post_type = 'wp_block' AND post_status = 'publish' AND ID > %d AND post_content LIKE %s ORDER BY ID ASC LIMIT 100",
					$last_id,
					'%' . $wpdb->esc_like( '<!-- wp:query-pagination' ) . '%'
				)
			);
			if ( empty( $rows ) ) {
				break;
			}
			foreach ( $rows as $row ) {
				$last_id        = (int) $row->ID;
				$has_pagination = self::scan_blocks( parse_blocks( (string) $row->post_content ), $block_names )['pagination'];
				if ( $has_pagination ) {
					break;
				}
			}
		}
		$found = $has_contextual && $has_pagination;

		set_transient(
			self::PAGINATION_FLAG,
			[
				'key'   => $cache_key,
				'value' => $found,
			],
			DAY_IN_SECONDS
		);
		return $found;
	}

	/**
	 * Drop the cached answer of self::site_has_contextual_pagination().
	 */
	public static function forget_pagination_flag(): void {
		delete_transient( self::PAGINATION_FLAG );
	}

	/**
	 * Forget the cached answer when a template, template part or synced pattern
	 * is deleted. Other deletions, such as revisions pruned on every post save,
	 * leave it alone so archives don't rescan the site after each save.
	 *
	 * @param int           $post_id Deleted post ID.
	 * @param \WP_Post|null $post    Deleted post.
	 */
	public static function forget_pagination_flag_on_delete( $post_id, $post = null ): void {
		if ( $post instanceof \WP_Post && in_array( $post->post_type, [ 'wp_template', 'wp_template_part', 'wp_block' ], true ) ) {
			self::forget_pagination_flag();
		}
	}

	/**
	 * Whether the block attributes ask for contextual mode.
	 *
	 * @param array $attributes Block attributes.
	 * @return bool
	 */
	public static function is_contextual( array $attributes ): bool {
		return ! empty( $attributes['contextualMode'] ) && empty( $attributes['specificMode'] );
	}

	/**
	 * Whether the Co-Authors Plus author taxonomy can be queried.
	 *
	 * @return bool
	 */
	private static function is_co_authors_plus_active(): bool {
		global $coauthors_plus;
		return is_object( $coauthors_plus ) && method_exists( $coauthors_plus, 'get_author_term' ) && taxonomy_exists( 'author' );
	}

	/**
	 * Context of the current request, read from the main query.
	 *
	 * Archives and search results give their term, author, date, search string
	 * and post type. A single post or page gives the categories of that post and
	 * excludes it. Anything else, including REST requests, gives an empty
	 * context, which queries the latest posts.
	 *
	 * @return array Sanitized context, see self::sanitize_context().
	 */
	public static function get_request_context(): array {
		global $wp_query;
		if ( ! $wp_query instanceof \WP_Query || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return [];
		}

		$context = [];

		if ( $wp_query->is_singular() ) {
			$post = $wp_query->get_queried_object();
			if ( ! $post instanceof \WP_Post ) {
				return [];
			}
			$context['exclude_id'] = $post->ID;
			if ( is_object_in_taxonomy( $post->post_type, 'category' ) ) {
				$context['post_type'] = [ $post->post_type ];
				$categories           = wp_get_post_categories( $post->ID );
				if ( ! empty( $categories ) ) {
					$context['taxonomy'] = 'category';
					$context['terms']    = $categories;
				}
			}
			return self::sanitize_context( $context );
		}

		if ( ! $wp_query->is_archive() && ! $wp_query->is_search() && ! $wp_query->is_home() ) {
			return [];
		}

		if ( $wp_query->is_category() || $wp_query->is_tag() || $wp_query->is_tax() ) {
			$term = $wp_query->get_queried_object();
			if ( $term instanceof \WP_Term ) {
				$context['taxonomy']         = $term->taxonomy;
				$context['terms']            = [ $term->term_id ];
				$context['include_children'] = is_taxonomy_hierarchical( $term->taxonomy );
			}
		}

		if ( $wp_query->is_author() ) {
			$author = $wp_query->get_queried_object();
			if ( self::is_co_authors_plus_active() && is_object( $author ) ) {
				global $coauthors_plus;
				$term = $coauthors_plus->get_author_term( $author );
				if ( $term instanceof \WP_Term ) {
					$context['taxonomy'] = 'author';
					$context['terms']    = [ $term->term_id ];
				} elseif ( ! $author instanceof \WP_User ) {
					$context['match_none'] = true;
				}
			}
			if ( empty( $context['taxonomy'] ) && $author instanceof \WP_User ) {
				$context['author'] = $author->ID;
			}
		}

		if ( $wp_query->is_date() ) {
			foreach ( [ 'year', 'monthnum', 'day' ] as $var ) {
				$context[ $var ] = $wp_query->get( $var );
			}
			if ( ! empty( $wp_query->get( 'm' ) ) ) {
				$m                   = preg_replace( '|[^0-9]|', '', (string) $wp_query->get( 'm' ) );
				$context['year']     = substr( $m, 0, 4 );
				$context['monthnum'] = strlen( $m ) > 5 ? substr( $m, 4, 2 ) : 0;
				$context['day']      = strlen( $m ) > 7 ? substr( $m, 6, 2 ) : 0;
			}
		}

		if ( $wp_query->is_search() ) {
			$context['s'] = $wp_query->get( 's' );
		}

		$context['post_type'] = self::get_archive_post_types( $wp_query );

		return self::sanitize_context( $context );
	}

	/**
	 * Post types the main query of an archive lists.
	 *
	 * @param \WP_Query $wp_query Main query.
	 * @return string[]
	 */
	private static function get_archive_post_types( \WP_Query $wp_query ): array {
		$post_type = $wp_query->get( 'post_type' );
		if ( ! empty( $post_type ) && 'any' !== $post_type ) {
			return (array) $post_type;
		}
		if ( $wp_query->is_search() ) {
			return array_values( get_post_types( [ 'exclude_from_search' => false ] ) );
		}
		if ( $wp_query->is_tax() ) {
			$term     = $wp_query->get_queried_object();
			$taxonomy = $term instanceof \WP_Term ? get_taxonomy( $term->taxonomy ) : null;
			if ( $taxonomy ) {
				return (array) $taxonomy->object_type;
			}
		}
		return [ 'post' ];
	}

	/**
	 * Keep only the context values a Content Loop query may use.
	 *
	 * The context of a Load More request comes from its URL, so everything is
	 * cast and checked here: taxonomies must be publicly viewable (or the
	 * Co-Authors Plus author taxonomy), post types must exist, and every ID is
	 * a positive integer.
	 *
	 * @param mixed $context Raw context.
	 * @return array {
	 *     @type string   $taxonomy         Taxonomy of the terms.
	 *     @type int[]    $terms            Term IDs.
	 *     @type bool     $include_children Whether child terms match too.
	 *     @type int      $author           Author user ID.
	 *     @type int      $year             Year.
	 *     @type int      $monthnum         Month.
	 *     @type int      $day              Day.
	 *     @type string   $s                Search string.
	 *     @type string[] $post_type        Post types.
	 *     @type int      $exclude_id       Post ID to leave out.
	 *     @type int[]    $skip_ids         Further post IDs to leave out, such as those Static blocks pick.
	 *     @type bool     $match_none       Whether the page has no posts to match, such as a guest author with none.
	 * }
	 */
	public static function sanitize_context( mixed $context ): array {
		if ( ! is_array( $context ) ) {
			return [];
		}
		$clean = [];

		if ( ! empty( $context['match_none'] ) ) {
			$clean['match_none'] = true;
		}

		$taxonomy = isset( $context['taxonomy'] ) && is_string( $context['taxonomy'] ) ? sanitize_key( $context['taxonomy'] ) : '';
		if ( $taxonomy && taxonomy_exists( $taxonomy ) ) {
			$is_allowed = is_taxonomy_viewable( $taxonomy ) || ( 'author' === $taxonomy && self::is_co_authors_plus_active() );
			$terms      = self::int_list( $context['terms'] ?? [] );
			if ( $is_allowed && ! empty( $terms ) ) {
				$clean['taxonomy'] = $taxonomy;
				$clean['terms']    = array_slice( $terms, 0, self::MAX_TERMS );
				if ( ! empty( $context['include_children'] ) && is_taxonomy_hierarchical( $taxonomy ) ) {
					$clean['include_children'] = true;
				}
			}
		}

		$ranges = [
			'author'     => [ 1, PHP_INT_MAX ],
			'year'       => [ 1, 9999 ],
			'monthnum'   => [ 1, 12 ],
			'day'        => [ 1, 31 ],
			'exclude_id' => [ 1, PHP_INT_MAX ],
		];
		foreach ( $ranges as $key => $range ) {
			if ( ! isset( $context[ $key ] ) || ! is_scalar( $context[ $key ] ) ) {
				continue;
			}
			$value = intval( $context[ $key ] );
			if ( $value >= $range[0] && $value <= $range[1] ) {
				$clean[ $key ] = $value;
			}
		}

		$skip_ids = self::int_list( $context['skip_ids'] ?? [] );
		if ( ! empty( $skip_ids ) ) {
			$clean['skip_ids'] = array_slice( $skip_ids, 0, self::MAX_SKIP_IDS );
		}

		if ( isset( $context['s'] ) && is_scalar( $context['s'] ) ) {
			$search = trim( wp_strip_all_tags( (string) $context['s'] ) );
			if ( '' !== $search ) {
				$clean['s'] = mb_substr( $search, 0, self::MAX_SEARCH_LENGTH );
			}
		}

		if ( isset( $context['post_type'] ) ) {
			$post_types = is_string( $context['post_type'] ) ? explode( ',', $context['post_type'] ) : (array) $context['post_type'];
			$post_types = array_values(
				array_unique(
					array_filter(
						array_map(
							function ( $type ) {
								return is_string( $type ) ? sanitize_key( $type ) : '';
							},
							$post_types
						),
						'post_type_exists'
					)
				)
			);
			if ( ! empty( $post_types ) ) {
				$clean['post_type'] = $post_types;
			}
		}

		return $clean;
	}

	/**
	 * Cast a list of IDs, given as an array or a comma-separated string.
	 *
	 * @param mixed $value IDs.
	 * @return int[] Positive integers.
	 */
	private static function int_list( mixed $value ): array {
		if ( is_string( $value ) || is_int( $value ) ) {
			$value = explode( ',', (string) $value );
		}
		if ( ! is_array( $value ) ) {
			return [];
		}
		return array_values(
			array_unique(
				array_filter(
					array_map(
						function ( $id ) {
							return is_scalar( $id ) ? max( 0, intval( $id ) ) : 0;
						},
						$value
					)
				)
			)
		);
	}

	/**
	 * WP_Query arguments for a sanitized context.
	 *
	 * The post type is left to the caller, which restricts it to the types a
	 * Content Loop may read.
	 *
	 * @param array $context Sanitized context.
	 * @return array WP_Query arguments.
	 */
	public static function query_args_from_context( array $context ): array {
		$args = [
			'tax_query' => [], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		];
		if ( ! empty( $context['taxonomy'] ) && ! empty( $context['terms'] ) ) {
			$args['tax_query'][] = [
				'taxonomy'         => $context['taxonomy'],
				'field'            => 'term_id',
				'terms'            => $context['terms'],
				'include_children' => ! empty( $context['include_children'] ),
			];
		}
		if ( ! empty( $context['author'] ) ) {
			$args['author'] = $context['author'];
		}
		foreach ( [ 'year', 'monthnum', 'day' ] as $var ) {
			if ( ! empty( $context[ $var ] ) ) {
				$args[ $var ] = $context[ $var ];
			}
		}
		if ( ! empty( $context['s'] ) ) {
			$args['s'] = $context['s'];
		}
		if ( ! empty( $context['match_none'] ) ) {
			$args['post__in'] = [ 0 ];
		}
		$not_in = array_merge( empty( $context['exclude_id'] ) ? [] : [ $context['exclude_id'] ], $context['skip_ids'] ?? [] );
		if ( ! empty( $not_in ) ) {
			$args['post__not_in'] = array_values( array_unique( $not_in ) ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
		}
		return $args;
	}

	/**
	 * Page of the archive being viewed. A single post or page is always page one.
	 *
	 * @return int
	 */
	public static function get_current_page(): int {
		if ( is_singular() ) {
			return 1;
		}
		return max( 1, (int) get_query_var( 'paged' ) );
	}

	/**
	 * Whether the request is page 2 or later of an archive. A single post or
	 * page never is, as it has no page numbers either.
	 *
	 * @return bool
	 */
	public static function is_paged_view(): bool {
		return self::get_current_page() > 1;
	}

	/**
	 * Whether a block is left out of page 2 and later.
	 *
	 * @param array $attributes Block attributes.
	 * @return bool
	 */
	public static function hides_on_paged( array $attributes ): bool {
		return ! empty( $attributes['hideOnPaged'] );
	}

	/**
	 * Posts per page of the archive, for the first page and for later pages.
	 *
	 * Deduplicating contextual blocks split each page between them. A block
	 * hidden on later pages takes its share of the first page only. Read from
	 * the template being rendered, so it is known before the first block
	 * renders; a block outside the template (in post content, say) is still
	 * counted once it renders. Without deduplicating blocks, pages follow the
	 * largest block.
	 *
	 * @param array|null $attributes Attributes of the block being rendered, if any.
	 * @param array|null $blocks     Contextual blocks of the template; defaults to the current one.
	 * @return array{first: int, later: int}
	 */
	public static function get_page_shares( ?array $attributes = null, ?array $blocks = null ): array {
		$blocks = $blocks ?? self::get_template_blocks();
		$first  = 0;
		$later  = 0;
		foreach ( $blocks as $block ) {
			if ( $block['deduplicate'] ) {
				$first += $block['postsToShow'];
				if ( ! $block['hideOnPaged'] ) {
					$later += $block['postsToShow'];
				}
			}
		}

		if ( $attributes && Blocks::should_deduplicate_block( $attributes ) ) {
			$needed = self::$rendered_count + max( 1, (int) ( $attributes['postsToShow'] ?? 3 ) );
			if ( self::get_current_page() > 1 ) {
				$later = max( $later, $needed );
				$first = max( $first, $later );
			} else {
				$first = max( $first, $needed );
			}
		}

		if ( 0 === $first ) {
			foreach ( $blocks as $block ) {
				$first = max( $first, $block['postsToShow'] );
				if ( ! $block['hideOnPaged'] ) {
					$later = max( $later, $block['postsToShow'] );
				}
			}
		}

		return [
			'first' => $first,
			'later' => $later,
		];
	}

	/**
	 * Position of a page's first post in the sequence of posts the context matches.
	 *
	 * @param int   $page   Page number.
	 * @param array $shares Page shares, see self::get_page_shares().
	 * @return int
	 */
	public static function get_page_start( int $page, array $shares ): int {
		if ( $page <= 1 ) {
			return 0;
		}
		return $shares['first'] + ( $page - 2 ) * $shares['later'];
	}

	/**
	 * Number of pages the matched posts fill.
	 *
	 * @param int   $found  Number of matched posts.
	 * @param array $shares Page shares, see self::get_page_shares().
	 * @return int
	 */
	public static function count_pages( int $found, array $shares ): int {
		if ( $found <= 0 ) {
			return 0;
		}
		if ( $found <= $shares['first'] || $shares['later'] < 1 ) {
			return 1;
		}
		return 1 + (int) ceil( ( $found - $shares['first'] ) / $shares['later'] );
	}

	/**
	 * Page shares a contextual block pages by: those of every deduplicating
	 * contextual block, or its own number of posts when it allows duplicates.
	 *
	 * @param array      $attributes Block attributes.
	 * @param array|null $blocks     Contextual blocks of the template; defaults to the current one.
	 * @return array{first: int, later: int}
	 */
	public static function get_paging_shares( array $attributes, ?array $blocks = null ): array {
		if ( Blocks::should_deduplicate_block( $attributes ) ) {
			return self::get_page_shares( $attributes, $blocks );
		}
		$own = max( 1, (int) ( $attributes['postsToShow'] ?? 3 ) );
		return [
			'first' => $own,
			'later' => $own,
		];
	}

	/**
	 * Number of posts a contextual block's query matches, through the same
	 * query builder and filters as the block itself.
	 *
	 * @param array       $attributes Block attributes, with defaults.
	 * @param string|null $block_name Name of the block; defaults to v1.
	 * @return int
	 */
	public static function count_matching_posts( array $attributes, ?string $block_name = null ): int {
		global $newspack_blocks_all_specific_posts_ids;
		$specific_posts_ids = $newspack_blocks_all_specific_posts_ids;

		$block_name = $block_name ?? apply_filters( 'newspack_blocks_block_name', 'newspack-blocks/homepage-articles' );
		$args       = array_merge(
			Blocks::build_articles_query( $attributes, $block_name ),
			[
				'offset'         => 0,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => false,
			]
		);
		unset( $args['newspack_sticky_first'] );
		$count = new \WP_Query( $args );

		$newspack_blocks_all_specific_posts_ids = $specific_posts_ids; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		return (int) $count->found_posts;
	}

	/**
	 * Attributes of a parsed block, with the block's defaults filled in.
	 *
	 * @param array  $attributes Parsed attributes.
	 * @param string $block_name Name of the block.
	 * @return array
	 */
	private static function with_default_attributes( array $attributes, string $block_name ): array {
		$block_type = \WP_Block_Type_Registry::get_instance()->get_registered( $block_name );
		return $block_type ? $block_type->prepare_attributes_for_render( $attributes ) : $attributes;
	}

	/**
	 * Paging of a contextual block on the current page.
	 *
	 * A deduplicating block pages with the others; a block that allows
	 * duplicates pages through the posts on its own.
	 *
	 * @param array $attributes Block attributes.
	 * @return array{shares: array, page_start: int, page_end: int, offset: int}
	 */
	public static function get_block_paging( array $attributes ): array {
		$page   = self::get_current_page();
		$shares = self::get_paging_shares( $attributes );
		$start  = self::get_page_start( $page, $shares );
		$offset = $start + ( Blocks::should_deduplicate_block( $attributes ) ? self::$rendered_count : 0 );
		$end    = $start + ( $page > 1 ? $shares['later'] : $shares['first'] );
		return [
			'shares'     => $shares,
			'page_start' => $start,
			'page_end'   => $end,
			'offset'     => $offset,
		];
	}

	/**
	 * Offset of a contextual block's first post in the sequence of posts the
	 * context matches: after the earlier pages and the blocks before it on this page.
	 *
	 * @param array $attributes Block attributes.
	 * @return int
	 */
	public static function get_offset( array $attributes ): int {
		return self::get_block_paging( $attributes )['offset'];
	}

	/**
	 * Record that a contextual block has rendered, so the next one starts after it.
	 *
	 * @param array $attributes Block attributes.
	 */
	public static function mark_rendered( array $attributes ): void {
		if ( Blocks::should_deduplicate_block( $attributes ) ) {
			self::$rendered_count        += max( 1, (int) ( $attributes['postsToShow'] ?? 3 ) );
			self::$rendered_sticky_first = self::$rendered_sticky_first || ! empty( $attributes['stickyFirst'] );
		}
	}

	/**
	 * Attributes of a contextual block with the order of the stack it belongs to.
	 *
	 * Deduplicating contextual blocks split one sequence of posts by offset, so
	 * they must all read it in the same order. When any of them puts sticky
	 * posts first, they all do: sticky posts then lead the stack, whichever
	 * block asked for them, and no block repeats or skips a post. A block that
	 * allows duplicates keeps its own order.
	 *
	 * @param array      $attributes Block attributes.
	 * @param array|null $blocks     Contextual blocks of the stack; defaults to those of the
	 *                               current template and, on a single post, its content.
	 * @return array
	 */
	public static function with_stack_order( array $attributes, ?array $blocks = null ): array {
		if ( ! empty( $attributes['stickyFirst'] ) || ! Blocks::should_deduplicate_block( $attributes ) ) {
			return $attributes;
		}
		$sticky_first = self::$rendered_sticky_first;
		foreach ( $blocks ?? array_merge( self::get_template_blocks(), self::get_content_blocks() ) as $block ) {
			$sticky_first = $sticky_first || ( $block['deduplicate'] && ! empty( $block['attributes']['stickyFirst'] ) );
		}
		if ( $sticky_first ) {
			$attributes['stickyFirst'] = true;
		}
		return $attributes;
	}

	/**
	 * Whether a contextual block has already shown results, or said that a search
	 * found nothing, in this request.
	 *
	 * @var bool
	 */
	private static bool $no_results_shown = false;

	/**
	 * Record that a contextual block showed results, so a later block that runs out
	 * of results doesn't say the search found nothing.
	 */
	public static function mark_results_shown(): void {
		self::$no_results_shown = true;
	}

	/**
	 * Whether a contextual block with no posts should say that the search found
	 * nothing: on the first page of a search, once, and only when no contextual
	 * block has shown results.
	 *
	 * @return bool
	 */
	public static function claim_no_results_message(): bool {
		if ( self::$no_results_shown || ! is_search() || self::is_paged_view() ) {
			return false;
		}
		self::$no_results_shown = true;
		return true;
	}

	/**
	 * Forget the contextual blocks rendered so far.
	 */
	public static function reset(): void {
		self::$rendered_count        = 0;
		self::$rendered_sticky_first = false;
		self::$template_blocks_cache = [];
		self::$content_blocks_cache  = [];
		self::$no_results_shown      = false;
	}

	/**
	 * Contextual Content Loop blocks of the current block template, in document order.
	 *
	 * @return array[] Each with `postsToShow` (int), `deduplicate` (bool), `hideOnPaged` (bool)
	 *                 and the block's `attributes`.
	 */
	public static function get_template_blocks(): array {
		return self::scan_current_template()['blocks'];
	}

	/**
	 * Contextual Content Loop blocks in the content of the post a singular view
	 * shows, including those in the synced patterns it references, in document order.
	 *
	 * @return array[] See self::get_template_blocks().
	 */
	public static function get_content_blocks(): array {
		if ( ! is_singular() ) {
			return [];
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post || ! has_blocks( $post->post_content ) ) {
			return [];
		}
		$key = $post->ID . ':' . md5( $post->post_content );
		if ( ! isset( self::$content_blocks_cache[ $key ] ) ) {
			self::$content_blocks_cache[ $key ] = self::scan_blocks( parse_blocks( $post->post_content ), Blocks::get_query_block_names() )['blocks'];
		}
		return self::$content_blocks_cache[ $key ];
	}

	/**
	 * Whether the current block template holds a Pagination block outside a
	 * Query Loop, which pages its contextual blocks.
	 *
	 * @return bool
	 */
	public static function template_has_pagination(): bool {
		return self::scan_current_template()['pagination'];
	}

	/**
	 * Posts that deduplicating Static Content Loop blocks of the current block
	 * template pick, including those in the template parts and patterns it references.
	 *
	 * @return int[]
	 */
	public static function get_template_specific_posts(): array {
		return self::scan_current_template()['specific_posts'];
	}

	/**
	 * Contextual blocks and Pagination blocks of the current block template.
	 *
	 * @return array{blocks: array[], specific_posts: int[], pagination: bool}
	 */
	private static function scan_current_template(): array {
		global $_wp_current_template_content;
		if ( empty( $_wp_current_template_content ) || ! is_string( $_wp_current_template_content ) ) {
			return [
				'blocks'         => [],
				'specific_posts' => [],
				'pagination'     => false,
			];
		}
		$key = md5( $_wp_current_template_content );
		if ( ! isset( self::$template_blocks_cache[ $key ] ) ) {
			self::$template_blocks_cache[ $key ] = self::scan_blocks( parse_blocks( $_wp_current_template_content ), Blocks::get_query_block_names(), Blocks::get_specific_posts_block_names() );
		}
		return self::$template_blocks_cache[ $key ];
	}

	/**
	 * Contextual Content Loop blocks of some content, following the template
	 * parts, synced patterns and patterns it references, in document order.
	 *
	 * @param string $content Block markup.
	 * @return array[] See self::get_template_blocks().
	 */
	public static function get_contextual_blocks_in( string $content ): array {
		return self::scan_blocks( parse_blocks( $content ), Blocks::get_query_block_names() )['blocks'];
	}

	/**
	 * Walk blocks, following template parts, synced patterns and patterns, to
	 * find contextual Content Loop blocks, the posts deduplicating Static
	 * Content Loop blocks pick, and Pagination blocks outside a Query Loop.
	 *
	 * @param array    $blocks             Parsed blocks.
	 * @param string[] $block_names        Content Loop block names.
	 * @param string[] $picks_block_names  Names of the blocks whose Static picks count; the Content Loop blocks by default.
	 * @param int      $depth              Nesting depth of referenced content.
	 * @param bool     $in_query           Whether the blocks are inside a Query Loop.
	 * @return array{blocks: array[], specific_posts: int[], pagination: bool}
	 */
	private static function scan_blocks( array $blocks, array $block_names, array $picks_block_names = [], int $depth = 0, bool $in_query = false ): array {
		$found = [
			'blocks'         => [],
			'specific_posts' => [],
			'pagination'     => false,
		];
		if ( $depth > 10 ) {
			return $found;
		}
		$picks_block_names = $picks_block_names ? $picks_block_names : $block_names;
		foreach ( $blocks as $block ) {
			$attrs         = $block['attrs'] ?? [];
			$is_loop_block = in_array( $block['blockName'], $block_names, true );
			if ( $is_loop_block && self::is_contextual( $attrs ) ) {
				$found['blocks'][] = [
					'blockName'   => $block['blockName'],
					'postsToShow' => Blocks::cap_posts_to_show( $attrs['postsToShow'] ?? 3 ),
					'deduplicate' => (bool) Blocks::should_deduplicate_block( $attrs ),
					'hideOnPaged' => self::hides_on_paged( $attrs ),
					'attributes'  => $attrs,
				];
			}
			if ( in_array( $block['blockName'], $picks_block_names, true ) && ! empty( $attrs['specificMode'] ) && ! empty( $attrs['specificPosts'] ) && Blocks::should_deduplicate_block( $attrs ) ) {
				$found['specific_posts'] = array_merge( $found['specific_posts'], self::int_list( $attrs['specificPosts'] ) );
			}
			if ( 'core/query-pagination' === $block['blockName'] && ! $in_query ) {
				$found['pagination'] = true;
			}
			$inner_in_query = $in_query || 'core/query' === $block['blockName'];
			$nested         = [];
			$referenced     = self::get_referenced_content( $block );
			if ( '' !== $referenced ) {
				$nested[] = self::scan_blocks( parse_blocks( $referenced ), $block_names, $picks_block_names, $depth + 1, $inner_in_query );
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$nested[] = self::scan_blocks( $block['innerBlocks'], $block_names, $picks_block_names, $depth, $inner_in_query );
			}
			foreach ( $nested as $scan ) {
				$found['blocks']         = array_merge( $found['blocks'], $scan['blocks'] );
				$found['specific_posts'] = array_merge( $found['specific_posts'], $scan['specific_posts'] );
				$found['pagination']     = $found['pagination'] || $scan['pagination'];
			}
		}
		return $found;
	}

	/**
	 * Markup a template part, synced pattern or pattern block renders.
	 *
	 * @param array $block Parsed block.
	 * @return string
	 */
	public static function get_referenced_content( array $block ): string {
		$attrs = $block['attrs'] ?? [];
		switch ( $block['blockName'] ) {
			case 'core/template-part':
				if ( empty( $attrs['slug'] ) ) {
					return '';
				}
				$theme    = ! empty( $attrs['theme'] ) ? $attrs['theme'] : get_stylesheet();
				$template = get_block_template( $theme . '//' . $attrs['slug'], 'wp_template_part' );
				return $template && is_string( $template->content ) ? $template->content : '';
			case 'core/block':
				$post = empty( $attrs['ref'] ) ? null : get_post( (int) $attrs['ref'] );
				return $post && 'wp_block' === $post->post_type && 'publish' === $post->post_status ? $post->post_content : '';
			case 'core/pattern':
				if ( empty( $attrs['slug'] ) || ! class_exists( 'WP_Block_Patterns_Registry' ) ) {
					return '';
				}
				$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( $attrs['slug'] );
				return $pattern['content'] ?? '';
		}
		return '';
	}

	/**
	 * Load the block template the current request would render, without
	 * rendering it, so its contextual blocks can be read before the template
	 * loader runs.
	 *
	 * @return array{blocks: array[], specific_posts: int[], pagination: bool} See self::scan_current_template().
	 */
	private static function resolve_template(): array {
		if ( ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() ) {
			return [
				'blocks'         => [],
				'specific_posts' => [],
				'pagination'     => false,
			];
		}
		global $_wp_current_template_content, $_wp_current_template_id;
		$previous_content = $_wp_current_template_content;
		$previous_id      = $_wp_current_template_id;

		$tag_templates = [
			'is_search'            => 'get_search_template',
			'is_front_page'        => 'get_front_page_template',
			'is_home'              => 'get_home_template',
			'is_post_type_archive' => 'get_post_type_archive_template',
			'is_tax'               => 'get_taxonomy_template',
			'is_category'          => 'get_category_template',
			'is_tag'               => 'get_tag_template',
			'is_author'            => 'get_author_template',
			'is_date'              => 'get_date_template',
			'is_archive'           => 'get_archive_template',
		];
		$template      = false;
		foreach ( $tag_templates as $tag => $getter ) {
			if ( call_user_func( $tag ) ) {
				$template = call_user_func( $getter );
				if ( $template ) {
					break;
				}
			}
		}
		if ( ! $template ) {
			get_index_template();
		}

		$scan = self::scan_current_template();

		$_wp_current_template_content = $previous_content; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$_wp_current_template_id      = $previous_id; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		return $scan;
	}

	/**
	 * Decide whether a paged archive URL is a 404 from its contextual blocks.
	 *
	 * Core decides from the main query, which pages by the Reading setting. When
	 * the template holds contextual Content Loop blocks and a Pagination block
	 * outside a Query Loop, the archive's pages are made of the contextual
	 * blocks' posts instead: /page/N/ exists while they still have a page N,
	 * whatever the main query holds, and is a 404 once they run out. The main
	 * query's page count follows them too, on every page, so the Pagination
	 * block links the right pages. Any other template is left to core.
	 *
	 * Deduplicating contextual blocks share each page: all of them on the
	 * first page, those not hidden on later pages after it. Blocks that allow
	 * duplicates page through the posts on their own and only set the count
	 * when no block deduplicates, by the largest of them.
	 *
	 * @param bool      $preempt  Whether to short-circuit core's 404 handling.
	 * @param \WP_Query $wp_query Main query.
	 * @return bool
	 */
	public static function handle_404( $preempt, \WP_Query $wp_query ) {
		if (
			$preempt
			|| ! $wp_query->is_main_query()
			|| $wp_query->is_feed()
			|| $wp_query->is_singular()
			|| ! ( $wp_query->is_archive() || $wp_query->is_search() || $wp_query->is_home() )
		) {
			return $preempt;
		}

		if ( ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() || ! self::site_has_contextual_pagination() ) {
			return $preempt;
		}

		$scan   = self::resolve_template();
		$blocks = $scan['blocks'];
		if ( empty( $blocks ) || ! $scan['pagination'] ) {
			return $preempt;
		}

		$counted = $blocks[0];
		foreach ( $blocks as $block ) {
			if ( $block['deduplicate'] ) {
				$counted = $block;
				break;
			}
		}

		$attributes = self::with_default_attributes( $counted['attributes'], $counted['blockName'] );
		$page       = max( 1, (int) $wp_query->get( 'paged' ) );
		$pages      = self::count_pages( self::count_matching_posts( $attributes, $counted['blockName'] ), self::get_page_shares( null, $blocks ) );

		$wp_query->max_num_pages = $pages;
		if ( $page <= max( 1, $pages ) ) {
			return $wp_query->have_posts() || 1 === $page ? $preempt : true;
		}

		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
		return true;
	}
}
