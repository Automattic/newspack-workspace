<?php
/**
 * Newspack Newsletters public page access.
 *
 * @package Newspack
 */

namespace Newspack\Newsletters;

defined( 'ABSPATH' ) || exit;

/**
 * Holds REST and other machine-readable surfaces to the front end's rule: a newsletter
 * has a web page only when `is_public` is set.
 *
 * Sent newsletters sit at `publish`, which core treats as public. The front end corrects
 * that on `the_post`, but a REST response is built from the post already loaded, so the
 * correction comes too late and these gates run first. Covered: the item, collection,
 * search, oEmbed, media, comments and comment-feed routes, the core sitemap, and the
 * Homepage Posts and Carousel blocks with their `articles` route. A gated newsletter's own
 * comment feed answers 404 carrying an empty comment feed, since the document names its
 * subject line even with the comments withheld.
 *
 * `show_in_rest` stays on because the block editor loads and saves over these routes.
 */
class Public_Page_Access {
	/**
	 * Stored `is_public` values that mean "no public page". A missing row counts too.
	 *
	 * @var string[]
	 */
	const NOT_PUBLIC_VALUES = [ '', '0' ];

	/**
	 * Query-args key marking a query for `filter_marked_queries()`. Its value names the
	 * clause to add. A fixed value, not a per-call token, keeps the query cache key stable
	 * across requests, and the gates set it only for readers who cannot see every newsletter.
	 *
	 * @var string
	 */
	const QUERY_MARKER_KEY = '_newspack_nl_public_page_gate';

	/**
	 * Marker value for queries spanning several post types: newsletter rows need a public page.
	 *
	 * @var string
	 */
	const MARKER_NEWSLETTER_ROWS = 'newsletter-rows';

	/**
	 * Marker value for media queries: leave out media attached to a gated newsletter.
	 *
	 * @var string
	 */
	const MARKER_ATTACHMENTS = 'attachments';

	/**
	 * Query-vars key scoping this class's `comments_clauses` install.
	 *
	 * @var string
	 */
	const COMMENTS_TOKEN_KEY = '_newspack_nl_public_page_comments_token';

	/**
	 * Suffix for the comments route's `cache_domain`. The comment-query cache key ignores
	 * the token above, so without it an editor's cached read would be served to anyone.
	 *
	 * @var string
	 */
	const COMMENTS_CACHE_DOMAIN_SUFFIX = 'newspack-nl-gated';

	/**
	 * Register hooks. Query filters run at PHP_INT_MAX, so earlier filters on the same hook
	 * can't drop the rule.
	 */
	public static function init(): void {
		add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'restrict_item_reads' ], 10, 3 );
		add_filter( 'rest_' . \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT . '_query', [ __CLASS__, 'restrict_collection_reads' ], PHP_INT_MAX, 2 );
		add_filter( 'rest_post_search_query', [ __CLASS__, 'restrict_search_reads' ], PHP_INT_MAX, 2 );
		add_filter( 'rest_attachment_query', [ __CLASS__, 'restrict_attachment_collection_reads' ], PHP_INT_MAX, 2 );
		add_filter( 'wp_sitemaps_posts_query_args', [ __CLASS__, 'restrict_sitemap_entries' ], PHP_INT_MAX, 2 );
		add_filter( 'newspack_blocks_build_articles_query', [ __CLASS__, 'restrict_block_articles' ], PHP_INT_MAX, 1 );
		add_filter( 'posts_where', [ __CLASS__, 'filter_marked_queries' ], PHP_INT_MAX, 2 );
		add_filter( 'is_post_embeddable', [ __CLASS__, 'restrict_embeds' ], 10, 2 );
		add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'restrict_comment_reads' ], 10, 3 );
		add_filter( 'rest_comment_query', [ __CLASS__, 'restrict_comment_collection_reads' ], 10, 2 );
		add_filter( 'comment_feed_where', [ __CLASS__, 'restrict_comment_feed_reads' ], 10, 1 );
		// Priority 1, behind `Editor_Bootstrap::enforce_public_status_gate()` at 0: this
		// handler clears `is_singular`, which that one guards on, and a test pins it to 0.
		add_action( 'template_redirect', [ __CLASS__, 'restrict_comment_feed_document' ], 1 );
		add_action( 'added_post_meta', [ __CLASS__, 'invalidate_comment_caches_on_flag_change' ], 10, 3 );
		add_action( 'updated_post_meta', [ __CLASS__, 'invalidate_comment_caches_on_flag_change' ], 10, 3 );
		add_action( 'deleted_post_meta', [ __CLASS__, 'invalidate_comment_caches_on_flag_change' ], 10, 3 );
	}

	/**
	 * Whether the current user may read a newsletter with no public page.
	 *
	 * Uses the post type's `edit_posts`, the bar the newsletters list and editor already
	 * use. It is looser than core's `read_post` on a private post; whether newsletters
	 * should be author-private is an open product question.
	 *
	 * @return bool
	 */
	private static function can_read_every_newsletter(): bool {
		$post_type = get_post_type_object( \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT );
		if ( ! $post_type ) {
			return false;
		}

		/**
		 * Filters the capability that allows reading a newsletter with no public page.
		 *
		 * @param string $capability Capability name.
		 */
		$capability = apply_filters( 'newspack_newsletters_non_public_read_capability', $post_type->cap->edit_posts );

		return current_user_can( $capability );
	}

	/**
	 * Whether a post is a newsletter that has no public page.
	 *
	 * @param int|\WP_Post|null $post Post ID or object.
	 *
	 * @return bool
	 */
	private static function is_gated_newsletter( $post ): bool {
		$post = get_post( $post );
		if ( ! $post || \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT !== $post->post_type ) {
			return false;
		}
		return ! get_post_meta( $post->ID, 'is_public', true );
	}

	/**
	 * Refuse a single-item read of a newsletter with no public page, or of media
	 * attached to one.
	 *
	 * Parameters are untyped because other filters may pass any value through.
	 *
	 * @param mixed $response Earlier filter result; passed through if non-null.
	 * @param mixed $handler  Route handler details.
	 * @param mixed $request  Incoming REST request.
	 *
	 * @return mixed WP_Error or $response.
	 */
	public static function restrict_item_reads( $response, $handler, $request ) {
		if ( is_wp_error( $response ) || ! $request instanceof \WP_REST_Request ) {
			return $response;
		}

		if ( ! in_array( $request->get_method(), [ 'GET', 'HEAD' ], true ) ) {
			return $response;
		}

		$callback = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
		if ( ! is_array( $callback ) || ! ( $callback[0] instanceof \WP_REST_Posts_Controller ) || 'get_item' !== ( $callback[1] ?? '' ) ) {
			return $response;
		}

		// Only the newsletter and media routes: elsewhere core already 404s a newsletter's
		// ID, and a 401 would reveal it is gated.
		$served_type = $callback[0]->get_item_schema()['title'] ?? '';
		if ( ! in_array( $served_type, [ \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT, 'attachment' ], true ) ) {
			return $response;
		}

		// Read the ID as `get_item()` does, which a query-string `id` can shadow, so the gate
		// checks the post that will be served.
		$post_id = (int) $request->get_param( 'id' );

		// An attachment's `link` is built from its parent's permalink.
		if ( $post_id && 'attachment' === $served_type ) {
			$post_id = (int) wp_get_post_parent_id( $post_id );
		}

		if ( ! $post_id || ! self::is_gated_newsletter( $post_id ) ) {
			return $response;
		}

		if ( self::can_read_every_newsletter() ) {
			return $response;
		}

		// Core's code when this controller refuses a read.
		return new \WP_Error(
			'rest_cannot_read',
			__( 'Sorry, you are not allowed to view this newsletter.', 'newspack-newsletters' ),
			[ 'status' => rest_authorization_required_code() ]
		);
	}

	/**
	 * Meta query clause requiring a public page. Posts with no `is_public` row fail it.
	 *
	 * @return array Meta query clause.
	 */
	private static function public_only_meta_clause(): array {
		return [
			'key'     => 'is_public',
			'value'   => self::NOT_PUBLIC_VALUES,
			'compare' => 'NOT IN',
		];
	}

	/**
	 * Leave newsletters with no public page out of the collection route, in SQL so
	 * `X-WP-Total` and paging stay accurate.
	 *
	 * @param array $args    WP_Query arguments.
	 * @param mixed $request Incoming REST request.
	 *
	 * @return array Filtered arguments.
	 */
	public static function restrict_collection_reads( $args, $request ): array {
		if ( self::can_read_every_newsletter() ) {
			return $args;
		}

		$public_only = self::public_only_meta_clause();

		if ( empty( $args['meta_query'] ) ) {
			$args['meta_query'] = [ $public_only ]; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			return $args;
		}

		// Keep the request's own meta query and require the flag on top.
		$args['meta_query'] = [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'relation' => 'AND',
			$args['meta_query'],
			$public_only,
		];

		return $args;
	}

	/**
	 * Leave newsletters with no public page out of the core search route.
	 *
	 * Search covers every public post type in one query, so the rule is a clause that
	 * constrains only newsletter rows rather than a `meta_query`.
	 *
	 * @param array $args    WP_Query arguments.
	 * @param mixed $request Incoming REST request.
	 *
	 * @return array Filtered arguments.
	 */
	public static function restrict_search_reads( $args, $request ): array {
		if ( self::can_read_every_newsletter() ) {
			return $args;
		}

		$cpt            = \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT;
		$searched_types = isset( $args['post_type'] ) ? (array) $args['post_type'] : [];
		if ( ! in_array( $cpt, $searched_types, true ) ) {
			return $args;
		}

		$args[ self::QUERY_MARKER_KEY ] = self::MARKER_NEWSLETTER_ROWS;
		return $args;
	}

	/**
	 * SQL keeping newsletter rows only when they have a public page, and leaving rows of
	 * other post types alone. For queries that span several post types.
	 *
	 * @return string SQL predicate, with no leading boolean operator.
	 */
	private static function public_newsletter_rows_sql(): string {
		global $wpdb;
		return $wpdb->prepare(
			"( {$wpdb->posts}.post_type != %s OR EXISTS ( SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = {$wpdb->posts}.ID AND meta_key = %s AND meta_value NOT IN ( '', '0' ) ) )",
			\Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
			'is_public'
		);
	}

	/**
	 * Leave newsletters with no public page out of the Homepage Posts and Carousel blocks,
	 * on the front end and on their public `articles` route.
	 *
	 * @param array $args WP_Query arguments.
	 *
	 * @return array Filtered arguments.
	 */
	public static function restrict_block_articles( $args ): array {
		$args = (array) $args;
		if ( self::can_read_every_newsletter() ) {
			return $args;
		}

		$types = isset( $args['post_type'] ) ? (array) $args['post_type'] : [];
		if ( ! in_array( \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT, $types, true ) ) {
			return $args;
		}

		$args[ self::QUERY_MARKER_KEY ] = self::MARKER_NEWSLETTER_ROWS;
		return $args;
	}

	/**
	 * Leave media attached to a newsletter with no public page out of the media
	 * collection. Each item's `link` carries the newsletter's slug.
	 *
	 * @param array $args    WP_Query arguments.
	 * @param mixed $request Incoming REST request.
	 *
	 * @return array Filtered arguments.
	 */
	public static function restrict_attachment_collection_reads( $args, $request ): array {
		if ( self::can_read_every_newsletter() ) {
			return $args;
		}

		// The marker travels with the args, so it also reaches the query core reruns to
		// count an out-of-range page.
		$args[ self::QUERY_MARKER_KEY ] = self::MARKER_ATTACHMENTS;
		return $args;
	}

	/**
	 * Add the clause a gate marked a query for.
	 *
	 * @param string $where WHERE fragment.
	 * @param mixed  $query The WP_Query being run.
	 *
	 * @return string Filtered WHERE fragment.
	 */
	public static function filter_marked_queries( $where, $query ): string {
		if ( ! $query instanceof \WP_Query ) {
			return (string) $where;
		}

		switch ( $query->get( self::QUERY_MARKER_KEY ) ) {
			case self::MARKER_NEWSLETTER_ROWS:
				return $where . ' AND ' . self::public_newsletter_rows_sql();
			case self::MARKER_ATTACHMENTS:
				return $where . ' AND ' . self::public_attachments_sql();
			default:
				return (string) $where;
		}
	}

	/**
	 * SQL leaving out media attached to a newsletter with no public page.
	 *
	 * @return string SQL predicate, with no leading boolean operator.
	 */
	private static function public_attachments_sql(): string {
		global $wpdb;
		return $wpdb->prepare(
			"NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} nl WHERE nl.ID = {$wpdb->posts}.post_parent AND nl.post_type = %s AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} nlm WHERE nlm.post_id = nl.ID AND nlm.meta_key = %s AND nlm.meta_value NOT IN ( '', '0' ) ) )",
			\Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
			'is_public'
		);
	}

	/**
	 * Leave newsletters with no public page out of the core sitemap, for every caller,
	 * since sitemaps are cached.
	 *
	 * @param array  $args      WP_Query arguments.
	 * @param string $post_type Post type the sitemap page lists.
	 *
	 * @return array Filtered arguments.
	 */
	public static function restrict_sitemap_entries( $args, $post_type ): array {
		if ( \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT !== $post_type ) {
			return $args;
		}

		$public_only = self::public_only_meta_clause();

		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$args['meta_query'] = empty( $args['meta_query'] ) ? [ $public_only ] : [
			'relation' => 'AND',
			$args['meta_query'],
			$public_only,
		];

		return $args;
	}

	/**
	 * Refuse to embed a newsletter with no public page. oEmbed returns its title and author.
	 *
	 * @param mixed $is_embeddable Whether the post is embeddable.
	 * @param mixed $post          Post object.
	 *
	 * @return bool
	 */
	public static function restrict_embeds( $is_embeddable, $post ): bool {
		if ( ! $is_embeddable ) {
			return false;
		}

		if ( ! self::is_gated_newsletter( $post ) ) {
			return (bool) $is_embeddable;
		}

		return self::can_read_every_newsletter();
	}

	/**
	 * Refuse a comments read that names a newsletter with no public page, by `post` on
	 * the collection or by comment `id` on the item route, as core checks them.
	 *
	 * @param mixed $response Earlier filter result; passed through if non-null.
	 * @param mixed $handler  Route handler details.
	 * @param mixed $request  Incoming REST request.
	 *
	 * @return mixed WP_Error or $response.
	 */
	public static function restrict_comment_reads( $response, $handler, $request ) {
		if ( is_wp_error( $response ) || ! $request instanceof \WP_REST_Request ) {
			return $response;
		}

		if ( ! in_array( $request->get_method(), [ 'GET', 'HEAD' ], true ) ) {
			return $response;
		}

		$callback = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
		if ( ! is_array( $callback ) || ! ( $callback[0] instanceof \WP_REST_Comments_Controller ) ) {
			return $response;
		}

		$post_ids = [];
		switch ( $callback[1] ?? '' ) {
			case 'get_items':
				$post_ids = (array) $request->get_param( 'post' );
				break;
			case 'get_item':
				$comment = get_comment( (int) $request->get_param( 'id' ) );
				if ( $comment ) {
					$post_ids = [ $comment->comment_post_ID ];
				}
				break;
		}

		$names_gated_newsletter = false;
		foreach ( $post_ids as $post_id ) {
			if ( self::is_gated_newsletter( (int) $post_id ) ) {
				$names_gated_newsletter = true;
				break;
			}
		}

		if ( ! $names_gated_newsletter ) {
			return $response;
		}

		if ( self::can_read_every_newsletter() ) {
			return $response;
		}

		// Core's code for a comment whose post fails the read check.
		return new \WP_Error(
			'rest_cannot_read_post',
			__( 'Sorry, you are not allowed to read the post for this comment.', 'newspack-newsletters' ),
			[ 'status' => rest_authorization_required_code() ]
		);
	}

	/**
	 * Leave comments on newsletters with no public page out of a bare comments
	 * collection, in SQL so `X-WP-Total` stays accurate.
	 *
	 * The clause lasts until the request's callback returns, because `get_items()` may run
	 * a second query for the total.
	 *
	 * @param array $prepared_args WP_Comment_Query arguments.
	 * @param mixed $request       Incoming REST request.
	 *
	 * @return array Filtered arguments.
	 */
	public static function restrict_comment_collection_reads( $prepared_args, $request ): array {
		if ( self::can_read_every_newsletter() ) {
			return $prepared_args;
		}

		$token_key                   = self::COMMENTS_TOKEN_KEY;
		$token                       = uniqid( $token_key . '_', true );
		$prepared_args[ $token_key ] = $token;

		// The cache key ignores the token, so partition it by domain. See the constant.
		$cache_domain                  = $prepared_args['cache_domain'] ?? 'core';
		$prepared_args['cache_domain'] = $cache_domain . '-' . self::COMMENTS_CACHE_DOMAIN_SUFFIX;

		$clause = self::gated_comment_exclusion_sql();

		$callback = static function ( $clauses, $query ) use ( $token, $token_key, $clause ) {
			if ( ! is_object( $query ) || ( $query->query_vars[ $token_key ] ?? null ) !== $token ) {
				return $clauses;
			}
			// Parenthesized in case another filter's clause has a top-level OR.
			$clauses['where'] = empty( $clauses['where'] ) ? $clause : '( ' . $clauses['where'] . ' ) AND ' . $clause;
			return $clauses;
		};
		add_filter( 'comments_clauses', $callback, 10, 2 );

		// Remove after this request, so long-running processes don't accumulate clauses.
		$remove = static function ( $response = null, $handler = null, $done_request = null ) use ( $callback, $request, &$remove ) {
			if ( null !== $done_request && $done_request !== $request ) {
				return $response;
			}
			remove_filter( 'comments_clauses', $callback, 10 );
			remove_filter( 'rest_request_after_callbacks', $remove, 10 );
			remove_action( 'shutdown', $remove, 0 );
			return $response;
		};
		add_filter( 'rest_request_after_callbacks', $remove, 10, 3 );
		add_action( 'shutdown', $remove, 0 );

		return $prepared_args;
	}

	/**
	 * SQL excluding comments on newsletters with no public page, shared by the comments
	 * route and the feeds. A newsletter with no `is_public` row is excluded too.
	 *
	 * @return string SQL predicate, with no leading boolean operator.
	 */
	private static function gated_comment_exclusion_sql(): string {
		global $wpdb;

		return $wpdb->prepare(
			"NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} nl WHERE nl.ID = {$wpdb->comments}.comment_post_ID AND nl.post_type = %s AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} nlm WHERE nlm.post_id = nl.ID AND nlm.meta_key = %s AND nlm.meta_value NOT IN ( '', '0' ) ) )",
			\Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
			'is_public'
		);
	}

	/**
	 * Leave comments on newsletters with no public page out of the comment feeds,
	 * which `WP_Query` builds as a separate comment query the route gates never see.
	 *
	 * @param string $cwhere WHERE clause of the comment feed query.
	 *
	 * @return string Filtered clause.
	 */
	public static function restrict_comment_feed_reads( $cwhere ): string {
		if ( self::can_read_every_newsletter() ) {
			return $cwhere;
		}

		return $cwhere . ' AND ' . self::gated_comment_exclusion_sql();
	}

	/**
	 * Answer 404 for the comment feed of a newsletter with no public page.
	 *
	 * `restrict_comment_feed_reads()` empties that feed of comments, and the document still
	 * renders around them: its channel title is `Comments on: <subject line>` and its
	 * `<link>` is the permalink. `feed-rss2-comments.php` never calls `the_post()`, so this
	 * is the one comment surface the front end's `the_post` correction cannot reach.
	 *
	 * Reaching it needs the slug, which bounds the disclosure. It does not close it:
	 * WordPress fixes `post_name` at first publish and leaves it alone when the title
	 * changes afterward, so a renamed newsletter has a slug naming its old subject and a
	 * feed naming its current one.
	 *
	 * This matches `restrict_embeds()`, which refuses oEmbed on the same ground, that a
	 * document can describe a post while withholding its contents.
	 *
	 * The sitewide comment feed is left as it is. Its queried object is no post, and
	 * `restrict_comment_feed_reads()` already keeps gated newsletters out of its comments.
	 *
	 * An attachment's own comment feed is covered through its parent, so a gated
	 * newsletter's image cannot answer with a document whose `<link>` carries the
	 * newsletter's slug.
	 */
	public static function restrict_comment_feed_document(): void {
		if ( ! is_comment_feed() || ! is_singular() ) {
			return;
		}

		// `get_queried_object()` is the authority here. `is_singular()` only reads a flag, and
		// `get_post()` falls back to the global post for a null or 0 argument, so neither can
		// stand in for it.
		$queried = get_queried_object();
		if ( ! $queried instanceof \WP_Post ) {
			return;
		}

		// An attachment's `link` is built from its parent's permalink, which is why
		// `restrict_item_reads()` walks the parent too. One hop: core does not nest
		// attachments, and nothing here creates such a chain.
		$subject = $queried;
		if ( 'attachment' === $queried->post_type ) {
			$parent_id = (int) wp_get_post_parent_id( $queried );
			if ( ! $parent_id ) {
				return;
			}
			$subject = get_post( $parent_id );
		}

		if ( ! $subject instanceof \WP_Post || ! self::is_gated_newsletter( $subject ) || self::can_read_every_newsletter() ) {
			return;
		}

		global $wp_query;

		// `set_404()` keeps `is_feed` and clears the rest, `is_comment_feed` among them, and
		// `template-loader.php` tests `is_feed()` ahead of the 404 hierarchy. Left cleared,
		// `do_feed()` would route this to the posts feed template, which loops the posts
		// `set_404()` does not empty and would print the subject line and the body. Putting
		// the flag back keeps core on the comments template, whose channel title falls to the
		// sitewide wording now that `is_singular` is clear, which is what core itself answers
		// for the comment feed of a post that does not exist.
		$wp_query->set_404();
		$wp_query->is_comment_feed = true;

		// `set_404()` leaves the loop loaded. Empty it, so the answer does not depend on a
		// template choosing to ignore rows that are still sitting there.
		$wp_query->posts             = [];
		$wp_query->post_count        = 0;
		$wp_query->post              = null;
		$wp_query->comments          = [];
		$wp_query->comment_count     = 0;
		$wp_query->queried_object    = null;
		$wp_query->queried_object_id = 0;
		$wp_query->found_posts       = 0;
		$wp_query->max_num_pages     = 0;

		// `WP::register_globals()` aliases `$GLOBALS['posts']` by reference and copies
		// `$GLOBALS['post']` by value, so emptying the query's own `post` leaves the global
		// holding the newsletter while `rss_tag_pre`, `rss2_comments_ns` and
		// `commentsrss2_head` fire.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Deliberate: the point is to drop the newsletter this response withholds, and core assigns this global itself inside the comment loop.
		$GLOBALS['post'] = null;

		// Setting `is_404` arms core's redirect handlers, which both run at priority 10, behind
		// this one, and both would answer 301 and discard the refusal.
		//
		// `redirect_canonical()` redirects to the permalink of whatever `p`, `page_id` or
		// `attachment_id` resolves to, and failing that guesses one from `post_name` through
		// `redirect_guess_404_permalink()`. Filtering `do_redirect_guess_404_permalink` would
		// only close the guess, and the first branch is the one an ID-bearing request takes.
		// Its publicly-viewable test does not exclude a gated newsletter, which is still at
		// `publish`.
		//
		// `wp_old_slug_redirect()` fires on `is_404()` with a non-empty `name`, which a pretty
		// permalink populates, and redirects to the post that shed this slug into
		// `_wp_old_slug`, naming that post's current slug.
		//
		// Either redirect tells a reader who guesses a slug that a post holds it, which is the
		// disclosure a 404 answer exists to prevent here. The answer below is fixed, so there
		// is nothing to canonicalize.
		remove_action( 'template_redirect', 'redirect_canonical' );
		remove_action( 'template_redirect', 'wp_old_slug_redirect' );

		status_header( 404 );
		nocache_headers();
	}

	/**
	 * Bump the comment caches when a newsletter's `is_public` flag changes.
	 *
	 * Cached comment lists are salted on the comment group, which a meta write doesn't
	 * touch, so a list cached while the newsletter had a page would outlive the page.
	 *
	 * @param int|int[] $meta_id  Meta row ID(s). Unused.
	 * @param int       $post_id  Post the meta belongs to.
	 * @param string    $meta_key Meta key written.
	 */
	public static function invalidate_comment_caches_on_flag_change( $meta_id, $post_id, $meta_key ): void {
		if ( 'is_public' !== $meta_key ) {
			return;
		}
		if ( \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT !== get_post_type( $post_id ) ) {
			return;
		}
		wp_cache_set_comments_last_changed();
	}
}
// Boot only under the main plugin file.
if ( defined( 'NEWSPACK_NEWSLETTERS_PLUGIN_FILE' ) ) { // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing -- Internal path constant, set by the main plugin file.
	Public_Page_Access::init();
}
