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
 * Hold the core REST routes for newsletters to the same rule the front end uses: a
 * newsletter has a web page only when its `is_public` flag is set.
 *
 * A sent newsletter sits at `publish` because that is what the ESP send runs on, and
 * the flag is what decides whether it also gets a page. The front end reconciles the
 * two in `Newspack_Newsletters::fix_public_status()`, which corrects an unflagged
 * newsletter to `private` on `the_post`.
 *
 * That correction does not cover a REST read, for a reason that is easy to miss:
 * `the_post` does fire there, because `WP_REST_Posts_Controller::prepare_item_for_response()`
 * calls `setup_postdata()`. But it fires while the response is being built from the
 * post object already in memory, so the row is corrected only after its content has
 * been rendered into the response. The first anonymous read of each unflagged
 * newsletter therefore returns the full `content.rendered` and then heals the row, and
 * a single collection request does it for every newsletter on the page at once. The
 * routes gated below instead refuse before the response is prepared, which is also why
 * they leave the row's status alone.
 *
 * Closing this by narrowing `show_in_rest` is not an option: the newsletter editor is
 * block-based and loads and saves this post type over those same routes.
 *
 * Three surfaces reach a newsletter at `publish`, so three hooks:
 *
 * - the post type's own item route, refused outright;
 * - its collection route, where the flag is required in SQL;
 * - the core search route, which runs one query across every public post type, so the
 *   rule goes in as a clause that only constrains newsletter rows;
 * - core's oEmbed endpoint, which answers for any publicly viewable post.
 *
 * Two surfaces are deliberately left alone. `/wp/v2/comments?post=<id>` answers for a
 * gated newsletter when `newspack_newsletters_support_comments` is on, returning each
 * comment's body, its author name, and a `link` holding the newsletter's slug, which is
 * drawn from the subject line. Gating that raises a question of its own about whether a
 * commenter still sees their own words, so it is left for a product decision. Note what
 * the gate does to it: refusing before `the_post` keeps the row at `publish`, so this
 * surface stays reachable, where the correction used to close it on the first read.
 * Feeds and archives run through the main query, where `fix_public_status()` already
 * applies.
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
	 * Register hooks.
	 */
	public static function init(): void {
		add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'restrict_item_reads' ], 10, 3 );
		add_filter( 'rest_' . \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT . '_query', [ __CLASS__, 'restrict_collection_reads' ], 10, 2 );
		add_filter( 'rest_post_search_query', [ __CLASS__, 'restrict_search_reads' ], 10, 2 );
		add_filter( 'is_post_embeddable', [ __CLASS__, 'restrict_embeds' ], 10, 2 );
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
	 * Refuse a read of a single newsletter that has no public page.
	 *
	 * The match is on the controller the request was dispatched to, since core matches
	 * route text case-insensitively.
	 *
	 * The parameters are deliberately untyped: this filter's later arguments are not
	 * guaranteed to be present, and the `instanceof` guard below is what handles that.
	 * A declared type would turn a pass-through into a TypeError.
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
		if ( ! is_array( $callback ) || ! ( $callback[0] instanceof \WP_REST_Posts_Controller ) ) {
			return $response;
		}

		// The guard matches the controller's class, which covers whichever instance the
		// post type object holds: `register_cpt()` runs again on a settings save and on
		// the editor bootstrap, and `get_rest_controller()` would hand back a fresh
		// instance if either ever landed after the routes registered. An identity check
		// would then stop matching with nothing to show for it. The post type check below
		// is what keeps this precise, and core's own `get_post()` 404s a posts controller
		// asked for another type's ID.
		//
		// Read the ID the way the controller will: `WP_REST_Request` resolves parameters
		// JSON, then POST, then GET, then the URL match, so a query string shadows the ID
		// in the path and `get_item()` reads the shadowing value too. Narrowing this to
		// `get_url_params()` would hand back the path's ID and let
		// `?id=<gated>` on a public newsletter's route through.
		$post_id = (int) $request->get_param( 'id' );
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

		// Posts carrying no `is_public` row fail the `meta_key` predicate, which is what
		// makes the absent-row case safe and keeps it independent of the join. That still
		// holds when another clause in the same request uses a negative compare and
		// `WP_Meta_Query` rewrites every join in the statement to a LEFT JOIN: the
		// all-NULL row that produces fails the `meta_key` predicate too.
		$public_only = [
			'key'     => 'is_public',
			'value'   => self::NOT_PUBLIC_VALUES,
			'compare' => 'NOT IN',
		];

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
	 * Refuse to embed a newsletter that has no public page.
	 *
	 * Core's oEmbed endpoint answers for any publicly viewable post and returns its
	 * title and author without going through `the_post`, so the flag has to be checked
	 * here. This also drops the oEmbed discovery link from the page's head.
	 *
	 * The `is_post_embeddable` filter arrived in WordPress 6.8. On anything older this
	 * does not run, and the endpoint behaves as it did before.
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
}
// Boot under the main plugin file, whose constant this checks. Reaching the class
// through another plugin's autoloader registers nothing.
if ( defined( 'NEWSPACK_NEWSLETTERS_PLUGIN_FILE' ) ) { // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing -- Internal path constant, set by the main plugin file.
	Public_Page_Access::init();
}
