<?php
/**
 * Newspack Newsletters public page access.
 *
 * @package Newspack
 */

namespace Newspack\Newsletters;

use Newspack\Newsletters\Admin\Status_Filter_Builder;

defined( 'ABSPATH' ) || exit;

/**
 * Hold the core REST routes, and the other machine-readable surfaces, to the rule the
 * front end uses: a newsletter has a web page only when its `is_public` flag is set.
 *
 * A sent newsletter sits at `publish`, because that is the status the ESP send runs
 * on, and core reads `publish` as readable by anyone. The front end reconciles the two
 * in `Newspack_Newsletters::fix_public_status()` on `the_post`. A REST read fires
 * `the_post` only while it builds the response, after the content is already in it,
 * so these gates refuse or narrow before the response is prepared. That also leaves
 * the row at `publish`, which is why the feeds and the sitemap need gates of their own:
 * nothing on those paths corrects it.
 *
 * Narrowing `show_in_rest` is not an option: the newsletter editor is block-based and
 * loads and saves this post type over the same routes.
 *
 * What each surface would expose, and how it is closed:
 *
 * - the item route (content): refused before the callback;
 * - the collection route: the flag is required in SQL, so `X-WP-Total` and paging
 *   describe only what the caller may read;
 * - the core search route (title and permalink): a SQL clause that constrains only
 *   newsletter rows, since one query covers every public post type;
 * - oEmbed (title and author): refused through `is_post_embeddable`;
 * - media attached to a newsletter (a `link` built from its slug, which is its subject
 *   line): refused on the item route, left out of the collection in SQL;
 * - the comments routes and the comment feeds (comment text, and a `link` carrying the
 *   slug): refused when a request names a gated newsletter, otherwise left out in SQL;
 * - the core sitemap (the permalink): the flag is required in its query.
 *
 * The comments gate is wholesale. Core would let a signed-in commenter read their own
 * comment on any readable post; here they cannot, because a gated newsletter has no
 * page for the comment to belong to.
 *
 * Both comment surfaces cache what they read. `WP_Comment_Query` folds no SQL into its
 * cache key, so the comments route carries a marker in `cache_domain`; the feeds key on
 * their SQL, so the appended clause partitions them. Neither key is salted on anything a
 * flag write touches, so `invalidate_comment_caches_on_flag_change()` bumps the comment
 * group when `is_public` changes.
 *
 * Other comment queries, core's Recent Comments widget among them, stay out of scope:
 * they show comments on any post they are not told to exclude, which is core's own
 * behavior for a private post too.
 */
class Public_Page_Access {
	use Status_Filter_Builder;

	/**
	 * Meta values that count as "no public page". `update_post_meta()` stores a false
	 * flag as an empty string, and the registered meta is a boolean, so those are the
	 * values a flag-less newsletter can carry; `'0'` is here for any older row. A
	 * newsletter with no row at all carries none of them and is gated as well.
	 *
	 * The SQL that matches these is the authority for what counts as public, and the
	 * item route's `get_post_meta()` read agrees with it on every value a flag can
	 * hold today. Two things would part them: a filter on `is_public` in memory through
	 * `get_post_metadata`, which the SQL does not see; and a post carrying more than one
	 * row for the key, where the item route reads the first and the SQL matches if any
	 * qualifies. Every writer in this plugin uses `update_post_meta()`, which replaces
	 * all rows, so the second needs an import or a stray writer to arise.
	 *
	 * @var string[]
	 */
	const NOT_PUBLIC_VALUES = [ '', '0' ];

	/**
	 * Query-args key scoping this class's `posts_where` install.
	 *
	 * @var string
	 */
	const SEARCH_TOKEN_KEY = '_newspack_nl_public_page_token';

	/**
	 * Query-args key scoping this class's `posts_where` install on the media collection.
	 *
	 * @var string
	 */
	const ATTACHMENT_TOKEN_KEY = '_newspack_nl_public_page_attachment_token';

	/**
	 * Query-vars key scoping this class's `comments_clauses` install.
	 *
	 * @var string
	 */
	const COMMENTS_TOKEN_KEY = '_newspack_nl_public_page_comments_token';

	/**
	 * Cache-domain marker partitioning the comments route's object-cache key.
	 *
	 * `WP_Comment_Query` builds that key from a slice of core's own query vars and folds
	 * in no SQL, so the token above is stripped out of it and the clause is invisible to
	 * it. Core's `$prepared_args` carry nothing user-dependent, so a caller holding the
	 * capability and a caller without it compute the same key for the same collection
	 * URL: whichever asked first decides what the other reads, and the cached value
	 * carries `found_comments` with it. `cache_domain` is in the slice and
	 * `WP_Comment_Query` reads it for nothing else, so it is where a marker changes the
	 * key. It stays constant, so each population keeps its own cache reuse, and it is
	 * appended to whatever domain is already set, which is what the name records.
	 *
	 * @var string
	 */
	const COMMENTS_CACHE_DOMAIN_SUFFIX = 'newspack-nl-gated';

	/**
	 * Register hooks.
	 *
	 * The query filters run last, so that a later filter replacing `meta_query` or the
	 * query args cannot drop the flag requirement.
	 */
	public static function init(): void {
		add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'restrict_item_reads' ], 10, 3 );
		add_filter( 'rest_' . \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT . '_query', [ __CLASS__, 'restrict_collection_reads' ], PHP_INT_MAX, 2 );
		add_filter( 'rest_post_search_query', [ __CLASS__, 'restrict_search_reads' ], PHP_INT_MAX, 2 );
		add_filter( 'rest_attachment_query', [ __CLASS__, 'restrict_attachment_collection_reads' ], PHP_INT_MAX, 2 );
		add_filter( 'wp_sitemaps_posts_query_args', [ __CLASS__, 'restrict_sitemap_entries' ], PHP_INT_MAX, 2 );
		add_filter( 'is_post_embeddable', [ __CLASS__, 'restrict_embeds' ], 10, 2 );
		add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'restrict_comment_reads' ], 10, 3 );
		add_filter( 'rest_comment_query', [ __CLASS__, 'restrict_comment_collection_reads' ], 10, 2 );
		add_filter( 'comment_feed_where', [ __CLASS__, 'restrict_comment_feed_reads' ], 10, 1 );
		add_action( 'added_post_meta', [ __CLASS__, 'invalidate_comment_caches_on_flag_change' ], 10, 3 );
		add_action( 'updated_post_meta', [ __CLASS__, 'invalidate_comment_caches_on_flag_change' ], 10, 3 );
		add_action( 'deleted_post_meta', [ __CLASS__, 'invalidate_comment_caches_on_flag_change' ], 10, 3 );
	}

	/**
	 * Whether the current user may read a newsletter that has no public page.
	 *
	 * The check is the post type's `edit_posts`, which is the capability the newsletters
	 * list screen and the editor already default to, so the newsroom keeps working and
	 * the gate lands on the anonymous read.
	 *
	 * Named as a decision, because it is looser than the row it stands in for. Once
	 * `fix_public_status()` has corrected a newsletter to `private`, core asks for
	 * `read_post`, which a Contributor fails on another author's newsletter; here a
	 * Contributor reads any of them, and the gate also stops those rows healing to
	 * `private`, so this stays the answer for as long as the newsletter exists. Holding the
	 * item route to core's analogue would part it from the collection route, which cannot
	 * express a per-post check without scoping by author. Whether a newsletter is
	 * newsroom-private or author-private is a product question, and both routes stay on
	 * `edit_posts` until it is settled.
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
		 * This is a security seam: a capability most users hold opens every unsent and
		 * email-only newsletter to them.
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
	 * Refuse a read of a single newsletter that has no public page, or of media attached
	 * to one.
	 *
	 * Only `get_item` is gated, so a collection route carrying an `id` argument is left to
	 * core, which ignores it there. The match is on the controller the request was
	 * dispatched to, since core matches route text case-insensitively.
	 *
	 * The parameters are untyped because other filters may hand on any value; the
	 * `instanceof` guards below pass anything unexpected through instead of raising a
	 * TypeError.
	 *
	 * @param mixed $response Earlier filter result; passed through if non-null.
	 * @param mixed $handler  Route handler details.
	 * @param mixed $request  Incoming REST request.
	 *
	 * @return mixed WP_Error when the newsletter has no public page and the current user
	 *               cannot edit newsletters, otherwise $response.
	 */
	public static function restrict_item_reads( $response, $handler, $request ) {
		if ( null !== $response || ! $request instanceof \WP_REST_Request ) {
			return $response;
		}

		if ( ! in_array( $request->get_method(), [ 'GET', 'HEAD' ], true ) ) {
			return $response;
		}

		$callback = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
		if ( ! is_array( $callback ) || ! ( $callback[0] instanceof \WP_REST_Posts_Controller ) || 'get_item' !== ( $callback[1] ?? '' ) ) {
			return $response;
		}

		// Gate only the newsletter and media routes. Another post type's route answers 404
		// for a newsletter's ID on its own, and a 401 there would tell the caller the ID
		// is a gated newsletter. The schema title is the post type the controller serves,
		// which still matches if the controller is rebuilt after the routes register.
		$served_type = $callback[0]->get_item_schema()['title'] ?? '';
		if ( ! in_array( $served_type, [ \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT, 'attachment' ], true ) ) {
			return $response;
		}

		// Read the ID the way `get_item()` will: a query-string `id` shadows the one in the
		// path, so reading only the URL params would let `?id=<gated>` through on a public
		// newsletter's route.
		$post_id = (int) $request->get_param( 'id' );

		// An attachment's `link` is built from its parent's permalink, which for a
		// newsletter carries the subject line.
		if ( $post_id && 'attachment' === $served_type ) {
			$post_id = (int) wp_get_post_parent_id( $post_id );
		}

		if ( ! $post_id || ! self::is_gated_newsletter( $post_id ) ) {
			return $response;
		}

		if ( self::can_read_every_newsletter() ) {
			return $response;
		}

		// `rest_cannot_read` is what core returns when this controller refuses a read, and
		// it tells a log apart from the `rest_forbidden` a route-level callback emits.
		return new \WP_Error(
			'rest_cannot_read',
			__( 'Sorry, you are not allowed to view this newsletter.', 'newspack-newsletters' ),
			[ 'status' => rest_authorization_required_code() ]
		);
	}

	/**
	 * Meta query clause requiring a public page.
	 *
	 * Posts carrying no `is_public` row fail the `meta_key` predicate, which is what makes
	 * the absent-row case safe and keeps it independent of the join. That still holds when
	 * another clause in the same query uses a negative compare and `WP_Meta_Query` rewrites
	 * every join in the statement to a LEFT JOIN: the all-NULL row that produces fails the
	 * `meta_key` predicate too.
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
	 * Leave newsletters that have no public page out of the collection route.
	 *
	 * Excluded in the query, so that `X-WP-Total` and the page links describe what the
	 * caller is allowed to see. Dropping each post after the query would leave the count
	 * and the paging describing rows the caller may not read, and core skips its own
	 * per-post read check altogether on a HEAD request.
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

		// Keep whatever the request already asked for, and require the flag on top of it.
		$args['meta_query'] = [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'relation' => 'AND',
			$args['meta_query'],
			$public_only,
		];

		return $args;
	}

	/**
	 * Leave newsletters that have no public page out of the core search route, which
	 * returns a post's title and permalink.
	 *
	 * `WP_REST_Post_Search_Handler` takes every public post type into its subtypes and
	 * searches them in one query, so a `meta_query` here would demand the flag of
	 * ordinary posts too and empty the results. The rule goes in as a SQL clause that
	 * constrains newsletter rows and passes everything else, which keeps public
	 * newsletters findable and leaves `found_posts` describing what was returned.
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

		global $wpdb;
		$clause = $wpdb->prepare(
			"( {$wpdb->posts}.post_type != %s OR EXISTS ( SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = {$wpdb->posts}.ID AND meta_key = %s AND meta_value NOT IN ( '', '0' ) ) )",
			$cpt,
			'is_public'
		);

		return self::install_bucket_filter( $args, [ $clause ], self::SEARCH_TOKEN_KEY );
	}

	/**
	 * Leave media attached to a newsletter with no public page out of the media
	 * collection, whose items carry a `link` built from the newsletter's slug.
	 *
	 * Applied as a SQL clause rather than a `post_parent__not_in` list, so the query does
	 * not grow with the number of gated newsletters, and `X-WP-Total` still describes what
	 * was returned.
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

		global $wpdb;
		$clause = $wpdb->prepare(
			"NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} nl WHERE nl.ID = {$wpdb->posts}.post_parent AND nl.post_type = %s AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} nlm WHERE nlm.post_id = nl.ID AND nlm.meta_key = %s AND nlm.meta_value NOT IN ( '', '0' ) ) )",
			\Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
			'is_public'
		);

		return self::install_bucket_filter( $args, [ $clause ], self::ATTACHMENT_TOKEN_KEY );
	}

	/**
	 * Leave newsletters that have no public page out of the core sitemap.
	 *
	 * The sitemap lists every `publish` post of a public post type, so without this a
	 * gated newsletter's permalink, and the subject line in its slug, would be listed for
	 * crawlers. It applies whoever is asking, because a sitemap is meant to be cached and
	 * shared.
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
	 * Refuse to embed a newsletter that has no public page.
	 *
	 * Core's oEmbed endpoint answers for any publicly viewable post and returns its
	 * title and author without going through `the_post`, so the flag has to be checked
	 * here. This also drops the oEmbed discovery link from the page's head.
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
	 * Refuse a comments read that names a newsletter with no public page.
	 *
	 * A comment on a gated newsletter carries the commenter's name, the comment body and
	 * a `link` built from the newsletter's slug, which is its subject line.
	 *
	 * Which parameter to read is decided by the controller method core is about to run,
	 * so that this asks what core asks: `get_items` checks the `post` parameter, and
	 * `get_item` resolves the comment named by `id`. Reading `id` on the collection route
	 * would refuse requests core would have served, since `id` is not a parameter there.
	 *
	 * The parameters are untyped for the same reason `restrict_item_reads()` gives: other
	 * filters may hand on any value.
	 *
	 * @param mixed $response Earlier filter result; passed through if non-null.
	 * @param mixed $handler  Route handler details.
	 * @param mixed $request  Incoming REST request.
	 *
	 * @return mixed WP_Error when a named newsletter has no public page and the current
	 *               user cannot edit newsletters, otherwise $response.
	 */
	public static function restrict_comment_reads( $response, $handler, $request ) {
		if ( null !== $response || ! $request instanceof \WP_REST_Request ) {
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

		// `rest_cannot_read_post` is the code this controller uses when the comment's post
		// is what fails the check. A refusal over the comment itself carries
		// `rest_cannot_read`, so a log tells the two apart.
		return new \WP_Error(
			'rest_cannot_read_post',
			__( 'Sorry, you are not allowed to read the post for this comment.', 'newspack-newsletters' ),
			[ 'status' => rest_authorization_required_code() ]
		);
	}

	/**
	 * Leave comments on newsletters that have no public page out of the comments route.
	 *
	 * A read that names a newsletter is refused above. This covers a bare
	 * `/wp/v2/comments`, which names none: core runs its per-comment check after the
	 * query, so dropping the rows there would leave `X-WP-Total` counting comments the
	 * caller may not read.
	 *
	 * The clause stays registered until this request's callback returns, because
	 * `get_items()` runs a second `WP_Comment_Query` for the total when the first page
	 * comes back empty, and that query has to see the same rule. The token is what keeps
	 * the clause off every other comment query, including the front end's own.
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

		// The token scopes the clause to this query; it cannot scope the cache entry,
		// because the key is built from a slice that drops it. See the constant.
		$cache_domain                  = $prepared_args['cache_domain'] ?? 'core';
		$prepared_args['cache_domain'] = $cache_domain . '-' . self::COMMENTS_CACHE_DOMAIN_SUFFIX;

		$clause = self::gated_comment_exclusion_sql();

		$callback = static function ( $clauses, $query ) use ( $token, $token_key, $clause ) {
			if ( ! is_object( $query ) || ( $query->query_vars[ $token_key ] ?? null ) !== $token ) {
				return $clauses;
			}
			// Core joins its own pieces with AND and prepends WHERE only when the result is
			// non-empty, so an empty clause has to stay empty. A leading AND would break the
			// statement.
			// Parenthesized because a clause another filter built may carry a top-level OR,
			// which an unwrapped AND would bind to its last branch alone. The feed clause
			// cannot be wrapped the same way, because core hands over its own leading WHERE.
			$clauses['where'] = empty( $clauses['where'] ) ? $clause : '( ' . $clauses['where'] . ' ) AND ' . $clause;
			return $clauses;
		};
		add_filter( 'comments_clauses', $callback, 10, 2 );

		// Removed once this request's callback returns, so a process that dispatches many
		// requests (WP-CLI, cron) does not collect one clause per request. A request that
		// never reaches `rest_request_after_callbacks` falls back to `shutdown`.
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
	 * SQL excluding comments whose post is a newsletter carrying no public page.
	 *
	 * Shared by the comments route and the comment feeds: they filter different clauses
	 * of different queries, and the rule has to read the same in both. The absent-row
	 * case is covered by the inner NOT EXISTS, which is false for a newsletter with no
	 * `is_public` row at all.
	 *
	 * @return string SQL predicate, carrying no leading boolean operator.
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
	 * Leave comments on newsletters that have no public page out of the comment feeds.
	 *
	 * `/comments/feed/` and a newsletter's own `feed/` are assembled by `WP_Query` as a
	 * comment query of its own, so the route gates above never see them and the clause
	 * they filter is a different one. Core composes this clause with its own leading
	 * `WHERE` and never leaves it empty, so the rule appends unconditionally here, where
	 * the `comments_clauses` case has to join conditionally.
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
	 * Bump the comment caches when a newsletter's public page flag changes.
	 *
	 * Both gated comment surfaces cache a comment ID list, and both salt the entry on the
	 * comment group's last-changed value: `WP_Comment_Query` at the comments route, and
	 * `WP_Query` at a newsletter's own feed. A write to `is_public` bumps the posts group
	 * and leaves the comment group alone, so a list cached while the newsletter had a page
	 * goes on being served once the page is taken away, until a comment somewhere on the
	 * site changes. The entry records nothing about the flag it was computed under, so the
	 * group's value is the lever available.
	 *
	 * A status transition does not cover this. The service provider moves a newsletter to
	 * `private` when the flag is written, and core's own per-comment check would refuse the
	 * row there; it returns early when the active provider is not its own, which leaves the
	 * newsletter at `publish` with the flag off. The sitewide feed escapes on its own,
	 * because its salt carries the posts group too.
	 *
	 * @param int|int[] $meta_id  Meta row ID, or IDs on a delete. Unused.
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
// Boot under the main plugin file, whose constant this checks. Reaching the class
// through another plugin's autoloader registers nothing.
if ( defined( 'NEWSPACK_NEWSLETTERS_PLUGIN_FILE' ) ) { // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing -- Internal path constant, set by the main plugin file.
	Public_Page_Access::init();
}
