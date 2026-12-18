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
 * correction comes too late and these gates run first. A feed cannot take the refresh that
 * follows the correction, since leaving the request there would truncate the XML, so a feed
 * serves the copy it already loaded. Covered: the item, collection, search, media and
 * comments routes, the oEmbed response with its discovery links, every feed, the core
 * sitemap, and the Homepage Posts and Carousel blocks with their `articles` route. A gated
 * newsletter's own comment feed answers the way core answers one whose slug belongs to no
 * post, since the document names its subject line even with the comments withheld.
 *
 * `close_comments_on_gated_newsletter()` is the one gate here that governs a write rather
 * than a read, and the one that reaches a door outside REST: it closes comments, which
 * core checks in `wp_handle_comment_submission()` and in XML-RPC as well as on the REST
 * create route.
 *
 * `show_in_rest` stays on because the block editor loads and saves over these routes.
 */
class Public_Page_Access {
	/**
	 * Stored `is_public` values that mean "no public page". A missing row counts too.
	 *
	 * Read by `public_only_meta_clause()`. The three SQL clauses spell the same pair as a
	 * literal `NOT IN ( '', '0' )`, because they are prepared statements: add a value here
	 * and those three need it too.
	 *
	 * @var string[]
	 */
	const NOT_PUBLIC_VALUES = [ '', '0' ];

	/**
	 * Query-args key marking a query for `filter_marked_queries()`. Its value names the
	 * clause to add. A fixed value keeps the query cache key stable across requests, and the
	 * gates set it only for readers who cannot see every newsletter.
	 *
	 * A per-user clause needs nothing further here: `WP_Query::generate_cache_key()` hashes
	 * the assembled SQL along with the args, so two readers with different clauses land on
	 * different `post-queries` entries. The comments route has no such protection and
	 * partitions by `cache_domain` instead.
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
	 * Marker for a query that must stay strictly public, with no author exception: the
	 * front-end blocks and posts feeds, whose output a reader sees and where "mine" means
	 * nothing. Pinning the author id also keeps every unprivileged reader on one
	 * `post-queries` cache entry.
	 *
	 * @var string
	 */
	const MARKER_NEWSLETTER_ROWS_PUBLIC_ONLY = 'newsletter-rows-public-only';

	/**
	 * Query-vars key scoping this class's `comments_clauses` install.
	 *
	 * @var string
	 */
	const COMMENTS_TOKEN_KEY = '_newspack_nl_public_page_comments_token';

	/**
	 * Author id that matches no row, for a clause that should admit nobody's own
	 * newsletters. `post_author` is an unsigned column, so no row can hold it.
	 *
	 * @var int
	 */
	const NO_AUTHOR = -1;

	/**
	 * Suffix for the comments route's `cache_domain`. The comment-query cache key is an
	 * md5 of the registered query vars, so it ignores the token above and carries no SQL.
	 * Without this suffix an editor's cached read would be served to anyone.
	 *
	 * The clause also names the current user, so the domain carries the same author id
	 * the clause uses. See `restrict_comment_collection_reads()`.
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
		add_action( 'pre_get_posts', [ __CLASS__, 'restrict_feed_reads' ], PHP_INT_MAX );
		add_filter( 'comment_feed_where', [ __CLASS__, 'restrict_comment_feed_reads' ], 10, 1 );
		add_filter( 'comments_open', [ __CLASS__, 'close_comments_on_gated_newsletter' ], 10, 2 );
		// Priority 1: ahead of `redirect_canonical()` at 10, which this handler unhooks, and
		// behind `Editor_Bootstrap::enforce_public_status_gate()` at 0, which a test pins.
		add_action( 'template_redirect', [ __CLASS__, 'restrict_comment_feed_document' ], 1 );
		add_action( 'added_post_meta', [ __CLASS__, 'invalidate_comment_caches_on_flag_change' ], 10, 3 );
		add_action( 'updated_post_meta', [ __CLASS__, 'invalidate_comment_caches_on_flag_change' ], 10, 3 );
		add_action( 'deleted_post_meta', [ __CLASS__, 'invalidate_comment_caches_on_flag_change' ], 10, 3 );
	}

	/**
	 * Whether the current user may read every newsletter with no public page.
	 *
	 * Uses the post type's `edit_others_posts`, which stands in for the
	 * `read_private_posts` core asks for on a private post. This is the newsroom bar:
	 * `Newsletters_List_REST::build_user_post_scope_sql()` scopes the list screen's own
	 * filters by the same rule. Whoever falls below it reads their own newsletters through
	 * `can_read_newsletter()`.
	 *
	 * @return bool
	 */
	private static function can_read_every_newsletter(): bool {
		$post_type = get_post_type_object( \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT );
		if ( ! $post_type ) {
			return false;
		}

		/**
		 * Filters the capability that allows reading every newsletter with no public page.
		 *
		 * `edit_others_posts` stands in for the `read_private_posts` core would ask for on
		 * the `private` row this gate replaces. Whoever falls below it reads their own
		 * newsletters through `can_read_newsletter()` and the author exception the query
		 * clauses carry.
		 *
		 * @param string $capability Capability name.
		 */
		$capability = apply_filters( 'newspack_newsletters_non_public_read_capability', $post_type->cap->edit_others_posts );

		return current_user_can( $capability );
	}

	/**
	 * Whether the current user may read one newsletter with no public page.
	 *
	 * Core asks for `read_post` on a `private` row, which an author passes on their own
	 * post and fails on everyone else's. This is that check: the capability above,
	 * authorship of this newsletter, or the right to edit it.
	 *
	 * The collection and search clauses cannot follow the edit test. They run in SQL so
	 * `X-WP-Total` and paging stay accurate, and `edit_post` is a per-row capability call
	 * no clause can make, so they admit a newsletter on `post_author` alone. A co-author
	 * below `edit_others_posts` therefore opens their newsletter from its own route and
	 * is still left out of a listing. Closing that gap means teaching the clause how
	 * Co-Authors Plus records a co-author, which is its own change.
	 *
	 * @param int|\WP_Post $post Newsletter ID or object.
	 *
	 * @return bool Whether the current user may read it.
	 */
	private static function can_read_newsletter( $post ): bool {
		if ( self::can_read_every_newsletter() ) {
			return true;
		}

		$post = get_post( $post );
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}

		$user_id = get_current_user_id();
		if ( $user_id && (int) $post->post_author === $user_id ) {
			return true;
		}

		// A co-author below `edit_others_posts` passes neither test above. Co-Authors Plus
		// records them outside `post_author`, so the authorship test misses them, and the
		// capability is out of their reach, which left them a 403 on a newsletter they are
		// allowed to edit and no block editor to open it with. `edit_post` is the test that
		// answers for them, and for anyone else this site lets edit the newsletter. It sits
		// beside the authorship test and not in its place, because a contributor loses
		// `edit_post` on their own newsletter once it is published.
		return current_user_can( 'edit_post', $post->ID );
	}

	/**
	 * The current user id for an author comparison in a gate clause.
	 *
	 * Returns -1 for a logged-out request, which wrote nothing: no row carries that
	 * author, so the comparison never matches and the clause reduces to the public-flag
	 * test. A plain 0 would be wrong, because a row with `post_author` 0 would match it
	 * and read as the requester's own.
	 *
	 * Every clause below passes this as a placeholder, which keeps each one a single
	 * prepared statement.
	 *
	 * @return int User id, or -1 when logged out.
	 */
	private static function author_id_for_clause(): int {
		$user_id = (int) get_current_user_id();

		return $user_id ? $user_id : self::NO_AUTHOR;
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

		if ( self::can_read_newsletter( $post_id ) ) {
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

		// The clause has to say "public, or mine", and a meta query cannot: `post_author`
		// is not meta. `filter_marked_queries()` adds it in `posts_where` instead, which
		// also leaves the request's own meta query untouched.
		$args[ self::QUERY_MARKER_KEY ] = self::MARKER_NEWSLETTER_ROWS;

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
	 * @param int $author_id Author whose own newsletters the clause admits. Pass
	 *                       `self::NO_AUTHOR` for a clause that admits nobody's.
	 *
	 * @return string SQL predicate, with no leading boolean operator.
	 */
	private static function public_newsletter_rows_sql( int $author_id ): string {
		global $wpdb;
		return $wpdb->prepare(
			"( {$wpdb->posts}.post_type != %s OR EXISTS ( SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = {$wpdb->posts}.ID AND meta_key = %s AND meta_value NOT IN ( '', '0' ) ) OR {$wpdb->posts}.post_author = %d )",
			\Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
			'is_public',
			$author_id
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

		// Strictly public, with no author exception: a block renders on the front end, where
		// a reader has no reason to meet someone else's unsent newsletter and its author has
		// no reason to meet their own. The sitemap opts out of per-user variation for the
		// same reason, and this keeps the author out of the homepage query's cache key.
		$args[ self::QUERY_MARKER_KEY ] = self::MARKER_NEWSLETTER_ROWS_PUBLIC_ONLY;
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
		// `posts_where` is skipped when a query sets `suppress_filters`, and bypassed when
		// something answers `posts_pre_query` first, as a search offload does. The REST
		// controllers build plain `WP_Query` objects, so nothing here is affected today.
		if ( ! $query instanceof \WP_Query ) {
			return (string) $where;
		}

		switch ( $query->get( self::QUERY_MARKER_KEY ) ) {
			case self::MARKER_NEWSLETTER_ROWS:
				return $where . ' AND ' . self::public_newsletter_rows_sql( self::author_id_for_clause() );
			case self::MARKER_NEWSLETTER_ROWS_PUBLIC_ONLY:
				return $where . ' AND ' . self::public_newsletter_rows_sql( self::NO_AUTHOR );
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
		// The author test names the parent newsletter's author, so an author sees media
		// attached to their own gated newsletter whoever uploaded it. That matches
		// `restrict_item_reads()`, which walks an attachment to its parent and asks about
		// the parent.
		global $wpdb;
		return $wpdb->prepare(
			"NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} nl WHERE nl.ID = {$wpdb->posts}.post_parent AND nl.post_type = %s AND nl.post_author != %d AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} nlm WHERE nlm.post_id = nl.ID AND nlm.meta_key = %s AND nlm.meta_value NOT IN ( '', '0' ) ) )",
			\Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
			self::author_id_for_clause(),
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

		return self::can_read_newsletter( $post );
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

		$names_unreadable_newsletter = false;
		foreach ( $post_ids as $post_id ) {
			$post_id = (int) $post_id;
			if ( self::is_gated_newsletter( $post_id ) && ! self::can_read_newsletter( $post_id ) ) {
				$names_unreadable_newsletter = true;
				break;
			}
		}

		if ( ! $names_unreadable_newsletter ) {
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

		// The cache key ignores the token and holds no SQL, so partition it by domain. The
		// clause below names the current user, so the domain has to carry that id as well
		// as the capability: two callers below the bar build different SQL, and without the
		// id they would share one entry, handing an author's own newsletter to everyone and
		// taking it away again on the next anonymous read. Logged-out callers all collapse
		// onto the same sentinel and keep sharing one entry. See the constant.
		$cache_domain                  = $prepared_args['cache_domain'] ?? 'core';
		$prepared_args['cache_domain'] = $cache_domain . '-' . self::COMMENTS_CACHE_DOMAIN_SUFFIX . '-' . self::author_id_for_clause();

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
			"NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} nl WHERE nl.ID = {$wpdb->comments}.comment_post_ID AND nl.post_type = %s AND nl.post_author != %d AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} nlm WHERE nlm.post_id = nl.ID AND nlm.meta_key = %s AND nlm.meta_value NOT IN ( '', '0' ) ) )",
			\Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
			self::author_id_for_clause(),
			'is_public'
		);
	}

	/**
	 * Closes comments on a newsletter with no public page.
	 *
	 * Creation is what this closes, and it closes both doors that make a comment, because
	 * core consults `comments_open()` on each: `wp_handle_comment_submission()` refuses
	 * with `comment_closed`, and `WP_REST_Comments_Controller::create_item_permissions_check()`
	 * with `rest_comment_closed`. Gating the REST route alone would leave the form door
	 * open, and a comment made through either one carries a `link` built from the
	 * permalink, which holds the slug, which is the subject line.
	 *
	 * The setting that turns comments on reads "Allow comments to be enabled for public
	 * Newsletters", so closed comments on a newsletter with no public page is what
	 * publishers have already been told.
	 *
	 * @param bool $open    Whether the post is open for comments.
	 * @param int  $post_id Post ID.
	 *
	 * @return bool Whether the post is open for comments.
	 */
	public static function close_comments_on_gated_newsletter( $open, $post_id ): bool {
		// Already closed: there is nothing to take away, and this keeps the meta read off
		// every post in a loop.
		if ( ! $open ) {
			return (bool) $open;
		}

		$subject = get_post( $post_id );
		if ( ! $subject instanceof \WP_Post ) {
			return (bool) $open;
		}

		// An attachment's `link` is built from its parent's permalink, which is why
		// `restrict_item_reads()` walks the parent too. One hop: core does not nest
		// attachments, and nothing here creates such a chain.
		if ( 'attachment' === $subject->post_type ) {
			$parent_id = (int) wp_get_post_parent_id( $subject );
			if ( ! $parent_id ) {
				return (bool) $open;
			}
			$subject = get_post( $parent_id );
		}

		if ( ! $subject instanceof \WP_Post || ! self::is_gated_newsletter( $subject ) ) {
			return (bool) $open;
		}

		// Whoever may read this newsletter keeps its comments open, so an editor can still
		// moderate and reply, and so can its author.
		return self::can_read_newsletter( $subject ) ? (bool) $open : false;
	}

	/**
	 * Leave a newsletter with no public page out of a feed.
	 *
	 * A feed item carries the subject line, the permalink and the full body, so a gated
	 * newsletter in a feed is the whole newsletter. Signed-out requests reached one through
	 * the newsletter archive's feed, a search feed matching its words, the newsletter's own
	 * `/feed/?withoutcomments=1`, a tag, category or author feed, since
	 * `Newspack_Newsletters::display_newsletters_in_archives()` adds the post type to those
	 * queries, and `/<slug>/feed/rdf/`, which core renders from the posts template whatever
	 * `is_comment_feed` holds.
	 *
	 * Each one leaked once. `Newspack_Newsletters::fix_public_status()` moves such a
	 * newsletter to `private` when the front end asks for it, and a feed serves the copy it
	 * already held, because an exit there would truncate the XML mid-document. The
	 * protection arrived one request late, and the first reader to ask got the newsletter.
	 * This clause waits for no correction, which is how the REST, sitemap and block gates
	 * already read.
	 *
	 * One consequence worth naming: a newsletter whose only traffic is its feed now stays at
	 * `publish`, where before the first feed request corrected it. A surface this class does
	 * not cover was relying on that correction and now has nothing to rely on. The status was
	 * never a gate, so this is the right trade, and it narrows what the correction still
	 * covers.
	 *
	 * @param mixed $query Query about to run.
	 */
	public static function restrict_feed_reads( $query ): void {
		if ( ! $query instanceof \WP_Query || ! $query->is_feed() ) {
			return;
		}

		if ( self::can_read_every_newsletter() ) {
			return;
		}

		// Every feed, including one core marked as a comment feed. `is_comment_feed` says
		// nothing about which template renders: `parse_query()` sets it for any feed request
		// that is singular without `withoutcomments` or carries `withcomments`, while only
		// `do_feed_rss2()` and `do_feed_atom()` take the flag and answer with the comments
		// template. `do_feed_rdf()` and `do_feed_rss()` take no such argument and render the
		// posts loop whatever the flag holds, which is what left `/<slug>/feed/rdf/` serving
		// a whole newsletter.
		//
		// So the marker follows the slug core would dispatch on. A document that really is
		// comments answers one reader, as `restrict_comment_feed_reads()` does, so its author
		// keeps their own newsletter's comment feed. Anything rendered from the posts loop is
		// syndication and takes the public-only clause, which also pins one cache entry for
		// every unprivileged reader.
		//
		// One shape takes the marker and core then discards the clause it produces: a comment
		// feed that is neither singular nor an archive or search, where core builds the
		// comment query without the posts `WHERE`, then rebuilds the posts `WHERE` from the
		// comments that survived `comment_feed_where`, after `posts_where` has already run.
		// The sitewide `/comments/feed/` is that shape, governed by the comment clause,
		// which carries the author exception. An archive or search comment feed keeps the
		// posts `WHERE` in its comment query, so this clause does reach those.
		//
		// The sniff below guards against a callback reaching queries it did not mean to.
		// `is_feed()` has already narrowed this to feed queries, and an `is_main_query()` test
		// on this callback would add only a way for a later custom feed to slip the gate. The
		// guard of that name inside `renders_comments()` is a different question: it picks
		// which clause a marked query gets. Every marked query gets one.
		// phpcs:ignore WordPressVIPMinimum.Hooks.PreGetPosts.PreGetPosts -- Deliberate, per the reasoning above.
		$query->set(
			self::QUERY_MARKER_KEY,
			self::renders_comments( $query ) ? self::MARKER_NEWSLETTER_ROWS : self::MARKER_NEWSLETTER_ROWS_PUBLIC_ONLY
		);
	}

	/**
	 * Whether core will answer this feed request with the comments template.
	 *
	 * `is_comment_feed` alone does not decide it, so this resolves the feed slug the way
	 * `do_feed()` does, pad and default included, and lists the two slugs whose handlers take
	 * the flag. Core's other two render the posts loop; a slug registered with `add_feed()`
	 * runs its own callback, and an unregistered one never reaches a template.
	 *
	 * An allowlist on purpose: anything this does not recognize, a plugin's own slug
	 * included, takes the public-only clause. A denylist of `rdf` and `rss` would fail open
	 * on the next slug core or a plugin adds.
	 *
	 * Core renders a feed from the main query, so that is the only query this can model.
	 * A secondary feed-shaped query takes the strict clause.
	 *
	 * @param \WP_Query $query Feed query.
	 *
	 * @return bool
	 */
	private static function renders_comments( \WP_Query $query ): bool {
		if ( ! $query->is_comment_feed() || ! $query->is_main_query() ) {
			return false;
		}

		$feed = (string) preg_replace( '/^_+/', '', (string) $query->get( 'feed' ) );
		if ( '' === $feed || 'feed' === $feed ) {
			$feed = (string) get_default_feed();
		}

		return in_array( $feed, [ 'rss2', 'atom' ], true );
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
	 * Empty the comment feed of a newsletter with no public page.
	 *
	 * `restrict_comment_feed_reads()` empties that feed of comments, and the document still
	 * renders around them: its channel title is `Comments on: <subject line>` and its
	 * `<link>` is the permalink. `feed-rss2-comments.php` never calls `the_post()`, so this
	 * is the one comment surface the front end's `the_post` correction cannot reach.
	 *
	 * A slug or an ID reaches it. `?p=<id>` with the post type and `feed` resolves to the
	 * same document, which is the route these tests take, and IDs are sequential, so
	 * nothing about reaching it bounds the disclosure. The slug carries one of its own:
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
			// `restrict_feed_reads()` has already emptied this request, which leaves no queried
			// object to read the subject from. The document is answered, so the canonical
			// redirect below is all that is left to drop: it builds its URL from `p` and needs
			// no subject, and leaving it hooked would name the slug in a `Location` header.
			if ( $GLOBALS['wp_query'] instanceof \WP_Query && 0 === (int) $GLOBALS['wp_query']->post_count ) {
				remove_action( 'template_redirect', 'redirect_canonical' );
			}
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

		// `can_read_newsletter()`, because the subject is known here: this reads the same gate
		// as `restrict_item_reads()` and `close_comments_on_gated_newsletter()`, and an author
		// keeps the feed for their own newsletter. `restrict_comment_feed_reads()`
		// admits them too, through `post_author` in its clause; a clause cannot ask `edit_post`,
		// so a co-author gets the document here and no comments in it, which is the same split
		// those two surfaces already carry.
		if ( ! $subject instanceof \WP_Post || ! self::is_gated_newsletter( $subject ) || self::can_read_newsletter( $subject ) ) {
			return;
		}

		global $wp_query;

		// Core answers 200 here and this leaves that alone. `WP::handle_404()` exempts every
		// feed request from the 404 it sets for a query that found nothing, so a comment feed
		// whose slug belongs to no post answers 200 with an empty `Comments on: ` title. That
		// is the answer this request is made to match, so nothing below touches the status,
		// the 404 flag, `is_comment_feed` or `is_singular`: `do_feed()` reads the first to
		// stay on the comments template, and `feed-rss2-comments.php` reads the second to
		// take the singular channel title, which core's own answer takes and prints empty.
		// No `nocache_headers()` either, since core sends none here and a different
		// `Cache-Control` on this one URL would be its own tell.
		//
		// Emptying the loop is what empties the document.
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
		// holding the newsletter, and `get_the_title_rss()` reads that global for the channel
		// title.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Deliberate: the point is to drop the newsletter this response withholds, and core assigns this global itself inside the comment loop.
		$GLOBALS['post'] = null;

		// `redirect_canonical()` runs on this hook at priority 10 and would answer 301 before
		// any of this is read. On a feed request carrying `p` it builds
		// `get_post_comments_feed_link()`, the pretty feed URL naming the slug, and the post
		// is still there to build it from, so emptying the loop above does not stop it. A
		// request for a slug that belongs to no post draws no such redirect, so leaving this
		// hooked would single the gated newsletter out through the `Location` header.
		//
		// `wp_old_slug_redirect()` needs no handling, since it fires on `is_404()` and this
		// answer never sets it.
		remove_action( 'template_redirect', 'redirect_canonical' );
	}

	/**
	 * Bump the comment caches when a newsletter's `is_public` flag changes.
	 *
	 * Cached comment lists are salted on the comment group, which a meta write doesn't
	 * touch, so a list cached while the newsletter had a page would outlive the page. The
	 * posts group needs nothing here: core bumps it on these same three hooks.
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
