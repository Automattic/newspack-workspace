<?php
/**
 * Newspack Content Gate.
 *
 * @package Newspack
 */

namespace Newspack;

use Newspack\Metering;

defined( 'ABSPATH' ) || exit;

/**
 * Main class.
 */
class Content_Gate {

	use Content_Gate_Layout;

	const GATE_CPT = 'np_content_gate';

	const GATE_LAYOUT_CPT = 'np_gate_layout';

	/**
	 * Values a premium newsletter gate's `auto_signup` setting can take: follow the
	 * site-wide newsletter sign-up setting, or override it to on or off for this gate.
	 */
	const AUTO_SIGNUP_MODES = [ 'default', 'on', 'off' ];

	/**
	 * Whether the gate has been rendered in this execution.
	 *
	 * @var boolean
	 */
	private static bool $gate_rendered = false;

	/**
	 * Whether the gate is being rendered.
	 *
	 * @var boolean
	 */
	private static bool $is_gated = false;

	/**
	 * Whether the queried post's content is locked for the current reader, i.e.
	 * fully gated with no access (the content has been replaced by a gate).
	 *
	 * Distinct from $is_gated, which only signals that gate markup is being
	 * rendered: that flag is also raised while building the metering excerpt
	 * and while rendering an overlay gate for a *metered* (still-readable) post.
	 * Comment gating must key off the access decision instead so it stays
	 * correct regardless of when gate markup happens to render. Set once, on the
	 * `the_post` action, before any content or comments are rendered.
	 *
	 * @var boolean
	 */
	private static bool $is_content_locked = false;

	/**
	 * Request-scoped cache of get_gates() results, keyed by its arguments.
	 *
	 * Each miss costs a get_posts() with a meta_query plus a get_gate() per gate,
	 * and callers hit it once per evaluated post (e.g. every item of an RSS feed),
	 * so the uncached cost scales with the number of posts on the page. Flushed
	 * whenever a post or post meta is written (see flush_gates_cache), which
	 * covers both wp_update_post and the bare update_post_meta() calls that gate
	 * settings are stored with.
	 *
	 * @var array<string,array>
	 */
	private static $gates_cache = [];

	/**
	 * Whether $gates_cache may be read from and written to.
	 *
	 * Null means "not resolved yet"; see is_gates_cache_enabled() for the default
	 * and set_gates_cache_enabled() for why it is overridable.
	 *
	 * @var bool|null
	 */
	private static $gates_cache_enabled = null;

	/**
	 * Valid gate post statuses.
	 *
	 * @var array
	 */
	public static array $valid_gate_post_statuses = [ 'publish', 'draft', 'pending', 'future', 'private', 'trash' ];

	/**
	 * Rendered pieces of each restricted post, keyed by post ID: the teaser and the
	 * gate HTML. Held separately so the teaser can be handed to the remaining
	 * 'the_content' filters without exposing the gate HTML to them.
	 *
	 * `source` records which render wrote the entry, and the two paths do not
	 * produce interchangeable strings: the article render answers to the reader
	 * making the request, a listing answers to the anonymous one and carries no
	 * gate. So an entry is only ever handed back to the render that matches it.
	 * {@see self::get_teaser_outside_article()} takes a listing's own entry alone,
	 * which keeps the article's reader-specific teaser out of a direct caller's
	 * hands and out of the shared teaser cache. The substitution filters resolve
	 * the render they are answering through
	 * {@see self::get_staged_restriction_for_render()}, which keeps it out of a
	 * card the block cache serves to whoever comes next. And a listing never
	 * overwrites an article entry, which carries the gate that page still has to
	 * render.
	 *
	 * @var array<int, array{teaser: string, gate: string, source: string}>
	 */
	private static array $restricted_content = [];

	/**
	 * Teasers built for posts appearing outside their own article page, keyed by
	 * post ID. Reader-independent by construction
	 * ({@see self::is_withheld_outside_article()}), so it needs no reader key.
	 *
	 * @var array<int, string>
	 */
	private static array $withheld_teasers = [];

	/**
	 * Listing teasers staged for individual WP_Post instances, keyed by the
	 * instance's object id and naming the post each one belongs to.
	 *
	 * A loop is handed its own WP_Post instance, so which instance is set up is
	 * what separates a card for a post from the article render of that same post.
	 * {@see self::get_staged_restriction_for_render()} is what reads that apart. The
	 * exception is a query that inherits the main one, which shares its objects
	 * rather than copying them; {@see self::withhold_post_in_loop()} keeps the
	 * article's own instance out of this map for that reason.
	 *
	 * @var array<int, array{post_id: int, teaser: string}>
	 */
	private static array $withheld_instances = [];

	/**
	 * Whether markup that is the same for every reader is being built right now:
	 * a listing teaser, an excerpt, or a listed post's full content.
	 *
	 * That markup is cached with no reader dimension and served to everyone, so
	 * every question asked while it is being built has to answer to the anonymous
	 * reader. Five places read this flag to do that:
	 *
	 * - {@see Block_Visibility::filter_render_block()} evaluates a block's
	 *   visibility as user 0 and skips the admin bypass.
	 * - {@see Block_Visibility::evaluation_cache_suffix()} keeps those evaluations
	 *   out of the entries the article page cached under the same user 0.
	 * - {@see Access_Rules::evaluate_anonymous_rules()} declines the anonymous
	 *   bypass, which the `institution` rule grants on an IP match.
	 * - {@see Content_Restriction_Control::get_gate_memo_key()} keeps the resolved
	 *   gate and layout out of the article page's memo slot, for the same reason.
	 * - {@see self::restrict_post()} leaves the article being read undecided.
	 *
	 * A caller that clears the flag mid-build gets all five back at once: the
	 * memo lands under the article page's key, and the institution bypass comes
	 * back on inside a string every visitor is then served — an on-campus
	 * visitor's view of the post published to the public.
	 *
	 * @var bool
	 */
	private static bool $is_listing_context = false;

	/**
	 * The post whose teaser has been substituted into an in-flight 'the_content'
	 * pass, and the gate that pass still owes, keyed by that pass's nesting depth.
	 *
	 * The gate is carried here rather than read back from
	 * self::$restricted_content, so that the pass appends the gate belonging to the
	 * render it substituted for: a card for the article being read is substituted
	 * from that article's entry and owes no gate.
	 *
	 * Keyed per pass rather than held as a single flag because 'the_content' nests:
	 * a callback registered after self::RESTRICTION_PRIORITY may run
	 * apply_filters( 'the_content', … ) itself, and core runs the whole callback
	 * list again for that inner pass. Sharing one slot, the inner pass would consume
	 * the outer pass's state, and the outer pass would then fall back to unfiltered
	 * markup, silently discarding the third-party filtering this substitution exists
	 * to preserve.
	 *
	 * Depth is also what keeps the bookkeeping self-cleaning. Neither filter is
	 * exception-safe — a callback throwing in between leaves the entry behind — but
	 * an entry can only ever be read by another pass at that exact depth, and
	 * {@see self::replace_restricted_content()} claims the slot on the way in, so a
	 * leftover is overwritten rather than mistaken for the pass now running.
	 *
	 * What depth cannot establish on its own is that the pass holding the entry is
	 * the one that substituted, so {@see self::handle_restricted_content()} pairs it
	 * with the substitution filter still being registered. That stands in for the
	 * substitution having run in every ordinary execution, since priorities run
	 * ascending and core does not revisit one it has passed. Defeating it takes four
	 * coincident manipulations of this class's own filters: the substitution filter
	 * removed before self::RESTRICTION_PRIORITY, then re-added by a callback above
	 * it, over a leftover entry at this same depth, on a restricted post. Short of
	 * all four the mismatch falls through to the stored teaser and gate, so the
	 * failure mode this guards against — publishing a restricted body — needs a
	 * plugin manipulating these filters deliberately rather than an integration
	 * merely filtering content.
	 *
	 * @var array<int, array{post_id: int, gate: string}>
	 */
	private static array $pending_gates = [];

	/**
	 * The post each in-flight 'the_content' pass is rendering, keyed by that pass's
	 * nesting depth.
	 *
	 * Recorded as the pass starts, because a callback may run a loop of its own and
	 * leave another post set up. The body in hand still belongs to this one.
	 *
	 * @var array<int, \WP_Post|null>
	 */
	private static array $content_posts = [];

	/**
	 * Priority at which a restricted post's content is swapped for its teaser.
	 *
	 * Woo Memberships restricted content at 999. Matching it keeps integrations
	 * built against Memberships working once a site moves to Access Control, which
	 * is the reason for substituting here rather than at the end of the chain.
	 *
	 * Note the boundary this draws: callbacks at or below this priority still
	 * receive the full restricted post and their output is still replaced. That is
	 * the behavior Memberships had, but it means an integration gating its own
	 * embeds at the default priority of 10 is not covered by this.
	 */
	const RESTRICTION_PRIORITY = 999;

	/**
	 * Object cache group holding the teasers built by
	 * {@see self::get_teaser_outside_article()}, and the excerpt texts
	 * {@see Content_Gate_Excerpt::get_free_excerpt_text()} cuts from them.
	 */
	const WITHHELD_TEASER_CACHE_GROUP = 'newspack_withheld_teasers';

	/**
	 * Origin of a {@see self::$restricted_content} entry written by the article
	 * render: a teaser and gate built for the reader making the request.
	 */
	private const STAGED_BY_ARTICLE = 'article';

	/**
	 * Origin of a {@see self::$restricted_content} entry written by a listing: a
	 * teaser built for the anonymous reader, and no gate.
	 */
	private const STAGED_BY_LISTING = 'listing';

	/**
	 * The globals WP_Query::setup_postdata() fills, and the post itself.
	 */
	private const POST_GLOBALS = [ 'post', 'id', 'authordata', 'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages' ];

	/**
	 * Whether the overlay gate markup has been output in this execution.
	 *
	 * @var boolean
	 */
	private static bool $overlay_gate_output = false;

	/**
	 * Whether the gate's assets have been staged in this execution.
	 *
	 * @var boolean
	 */
	private static bool $gate_assets_staged = false;

	/**
	 * What {@see self::restrict_post()} decided for the post being read, keyed
	 * by post ID: true when it restricted the post as the article, false when it
	 * decided not to (an entitled reader, or a view metering let through). A
	 * post it hasn't decided on has no entry. Read through
	 * {@see self::get_article_restriction()}.
	 *
	 * @var array<int, bool>
	 */
	private static array $article_restriction = [];

	/**
	 * Initialize hooks and filters.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'register_post_type' ] );
		add_action( 'admin_init', [ __CLASS__, 'redirect_cpt' ] );
		add_filter( 'get_edit_post_link', [ __CLASS__, 'filter_edit_post_link' ], 10, 2 );
		add_action( 'admin_init', [ __CLASS__, 'handle_edit_gate_layout' ] );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_scripts' ] );
		add_action( 'enqueue_block_editor_assets', [ __CLASS__, 'enqueue_block_editor_assets' ] );
		add_action( 'after_setup_theme', [ __CLASS__, 'register_overlay_gate_hooks' ] );
		add_action( 'before_delete_post', [ __CLASS__, 'delete_gate_layouts' ], 10, 2 );

		// Keep the get_gates() cache honest across writes (see $gates_cache).
		add_action( 'save_post', [ __CLASS__, 'flush_gates_cache' ] );
		add_action( 'deleted_post', [ __CLASS__, 'flush_gates_cache' ] );
		add_action( 'added_post_meta', [ __CLASS__, 'flush_gates_cache' ] );
		add_action( 'updated_post_meta', [ __CLASS__, 'flush_gates_cache' ] );
		add_action( 'deleted_post_meta', [ __CLASS__, 'flush_gates_cache' ] );
		add_filter( 'newspack_popups_assess_has_disabled_popups', [ __CLASS__, 'disable_popups' ], 10, 2 );
		add_filter( 'newspack_reader_activity_article_view', [ __CLASS__, 'suppress_article_view_activity' ], 100 );

		add_action( 'the_post', [ __CLASS__, 'restrict_post' ], 10, 2 );
		add_action( 'rest_api_init', [ __CLASS__, 'register_rest_filters' ] );
		add_filter( 'the_content', [ __CLASS__, 'record_content_post' ], PHP_INT_MIN );
		add_filter( 'the_content', [ __CLASS__, 'replace_restricted_content' ], self::RESTRICTION_PRIORITY );
		add_filter( 'the_content', [ __CLASS__, 'handle_restricted_content' ], PHP_INT_MAX );
		add_filter( 'comments_open', [ __CLASS__, 'filter_comments_open' ], 10, 2 );
		add_filter( 'comments_array', [ __CLASS__, 'filter_comments_array' ], 10, 2 );
		add_filter( 'rest_pre_insert_comment', [ __CLASS__, 'filter_rest_pre_insert_comment' ], 10, 2 );
		add_filter( 'get_comments_number', [ __CLASS__, 'filter_comments_number' ], 10, 2 );

		/** Add gate content filters to mimic 'the_content'. See 'wp-includes/default-filters.php' for reference. */
		add_filter( 'newspack_gate_content', 'capital_P_dangit', 11 );
		add_filter( 'newspack_gate_content', [ __CLASS__, 'do_blocks' ], 9 ); // Custom implementation of do_blocks().
		add_filter( 'newspack_gate_content', 'wptexturize' );
		add_filter( 'newspack_gate_content', 'convert_smilies', 20 );
		add_filter( 'newspack_gate_content', 'wpautop' );
		add_filter( 'newspack_gate_content', 'shortcode_unautop' );
		add_filter( 'newspack_gate_content', 'prepend_attachment' );
		add_filter( 'newspack_gate_content', 'wp_filter_content_tags' );
		add_filter( 'newspack_gate_content', 'wp_replace_insecure_home_url' );
		add_filter( 'newspack_gate_content', 'do_shortcode', 11 ); // AFTER wpautop().

		include __DIR__ . '/class-content-gate-api.php';
		include __DIR__ . '/class-content-gate-advanced-settings.php';
		include __DIR__ . '/class-content-gate-excerpt.php';
		include __DIR__ . '/class-access-rules.php';
		include __DIR__ . '/class-content-rules.php';
		include __DIR__ . '/class-content-restriction-control.php';
		include __DIR__ . '/class-member-body-class.php';
		include __DIR__ . '/class-block-patterns.php';
		include __DIR__ . '/class-site-meter.php';
		include __DIR__ . '/class-metering.php';
		include __DIR__ . '/class-content-banner-style.php';
		include __DIR__ . '/class-metering-countdown.php';
		include __DIR__ . '/content-gifting/class-content-gifting.php';
		include __DIR__ . '/class-ip-access-rule.php';
		include __DIR__ . '/class-institution-rest-controller.php';
		include __DIR__ . '/class-institution.php';
		include __DIR__ . '/class-newsletters-access.php';
		include __DIR__ . '/class-user-gate-access.php';
		include __DIR__ . '/class-premium-newsletters.php';
		include __DIR__ . '/class-gate-access-reader-data.php';
		include __DIR__ . '/class-block-visibility.php';
		include __DIR__ . '/class-gate-preview.php';
		include __DIR__ . '/class-email-verification-prompt.php';
		include __DIR__ . '/class-institutional-access-prompt.php';
		include __DIR__ . '/class-comment-restriction.php';

		Site_Meter::init();
		Content_Gate\Gate_Preview::init();
	}

	/**
	 * Whether Access Control is available. Always true: it runs on every site,
	 * and while WooCommerce Memberships is active, Memberships restricts content
	 * on the front end.
	 *
	 * Kept for callers outside this plugin (newspack-manager's Pugpig module).
	 * The checks against it inside this plugin change nothing; NPPD-2804
	 * removes them.
	 *
	 * @return bool
	 */
	public static function is_newspack_feature_enabled() {
		return true;
	}

	/**
	 * Whether gating actually enforces anything for readers right now.
	 *
	 * The predicate reader-facing enforcement asks, so that "gating is off" means
	 * the same thing on every surface. Surfaces that answer the question for
	 * themselves drift, which is what this exists to stop.
	 *
	 * Gating stands down when Audience Management (NPPD-1846) is off. Everything
	 * a gate hands the reader off to — registration, magic-link sign-in, account
	 * emails, session hydration, My Account — is gated on it, so a gate enforced
	 * without it locks readers out with no way in. Gates stay configured and go
	 * inert instead, which is what lets Audience Management be switched off
	 * without stranding a live restriction nobody can reach the screens to lift.
	 *
	 * Deliberately NOT the predicate for admin surfaces. The Access Control
	 * screens stay registered while gates are inert, so the dependency is
	 * explained rather than hidden: a publisher whose gates are inert can still
	 * open the screen and read why.
	 *
	 * @return bool
	 */
	public static function is_gating_active(): bool {
		// Cast: the value comes from a filter, and a callback that returns nothing
		// would otherwise make this throw on every page render.
		return (bool) Reader_Activation::is_enabled();
	}

	/**
	 * Whether Access Control should skip its checks for a user.
	 *
	 * By default that is staff: anyone who can edit other people's posts. Every
	 * other account is checked as a reader is, whatever its role is called, so an
	 * Author or Contributor meets the same gates and comment restrictions a
	 * subscriber does. A site can move the line in either direction with the filter.
	 *
	 * Verification walls are the exception: they hold readers only, since Reader
	 * Activation verifies no one else. An unverified account that isn't a reader,
	 * such as an Author or custom-role account added in wp-admin, passes one; an
	 * unverified subscriber is held ({@see self::is_email_verification_met()}).
	 *
	 * Gates, block visibility and comment restrictions also let through whoever
	 * can edit the post in hand, so an account can pass on its own post and still
	 * be checked elsewhere.
	 *
	 * The default asks `user_can()`, so a plugin that grants `edit_others_posts`
	 * for one request moves the answer for that request. Co-Authors Plus does
	 * this: while a co-author's own post is the current one, it grants them the
	 * capability, so on that page they skip access checks. A Contributor viewing
	 * their own published post sees the comment form, though posting is still
	 * refused, because the submission arrives without that post in view. Two
	 * effects outlast that page: a newsletter sign-up made there keeps any
	 * premium list it joined, and the paid-member body class can stay for as long
	 * as its cached answer lasts ({@see Member_Body_Class}). Both are left as is on
	 * purpose; they reach only the publisher's own writers.
	 *
	 * Two neighbouring questions are answered elsewhere. Who may change gate
	 * settings stays a capability check, so adding an account here grants it no
	 * say over them. Who gets reader account features is
	 * {@see Reader_Activation::is_user_reader()}.
	 *
	 * @param int|string|\WP_User|null $user User ID (an int or a string of digits) or object. Defaults to the current user.
	 *
	 * @return bool
	 */
	public static function should_skip_access_checks( $user = null ): bool {
		if ( null === $user ) {
			$user = \wp_get_current_user();
		} elseif ( ! $user instanceof \WP_User ) {
			// Only an int or a string of digits is an ID. Casting anything else would turn `true`, 1.5 or '1e0' into user 1.
			$is_id = is_int( $user ) || ( is_string( $user ) && ctype_digit( $user ) );
			$user  = $is_id ? \get_user_by( 'id', (int) $user ) : false;
		}
		if ( ! $user instanceof \WP_User || ! $user->exists() ) {
			return false;
		}

		$skips = \user_can( $user, 'edit_others_posts' );

		/**
		 * Filters whether Access Control skips its checks for a user.
		 *
		 * Returning true lifts every reader-facing restriction for that account:
		 * gates, restricted blocks, comment restrictions and newsletter-link
		 * checks. The account also gets the paid-member body class, can see and
		 * join premium newsletter lists, and, unless it is a reader, stops
		 * qualifying for a group subscription seat by default. In individual
		 * mode, the Teams migration gives it no comped subscription, and changing
		 * the filter later doesn't add one. Returning true grants no permission
		 * to change gate settings.
		 *
		 * Returning false applies the checks to an account that would skip them.
		 * Gates, blocks and comments still let that account through on any post
		 * it can edit.
		 *
		 * Runs several times per request, so keep callbacks cheap.
		 *
		 * @param bool $skips   Whether to skip the checks. Defaults to whether the user can edit other people's posts.
		 * @param int  $user_id The user ID.
		 */
		return (bool) \apply_filters( 'newspack_content_gate_should_skip_access_checks', $skips, $user->ID );
	}

	/**
	 * Whether a signed-in user meets a "verified email" requirement.
	 *
	 * Reader Activation verifies readers and no one else. An account that isn't a
	 * reader, such as an Author added in wp-admin, has no way to meet the
	 * requirement, so it is not held to one. A reader meets it once they have
	 * verified. An ID that matches no user does not meet it.
	 *
	 * This reads the verified flag itself instead of calling
	 * {@see Reader_Activation::is_reader_verified()}, which counts every reader as
	 * verified when NEWSPACK_ALLOW_MY_ACCOUNT_ACCESS_WITHOUT_VERIFICATION is set to
	 * true. That constant governs My Account and must not open verification walls.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool
	 */
	public static function is_email_verification_met( int $user_id ): bool {
		$user = \get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return false;
		}
		return ! Reader_Activation::is_user_reader( $user ) || (bool) \get_user_meta( $user->ID, Reader_Activation::EMAIL_VERIFIED, true );
	}

	/**
	 * The unfiltered half of {@see self::has_first_party_restriction_source()}.
	 *
	 * Separate so a caller that combines this with another restriction source
	 * can apply `newspack_content_gate_has_restriction_source` to the combined
	 * answer instead of to this half alone. Filtering the half and then OR-ing
	 * the other source in afterwards silently drops the filter's force-disable
	 * direction: a callback returning false is overridden by the source that
	 * was added after it. {@see Content_Gate_Advanced_Settings::has_restriction_source()}
	 * is the caller that needs this.
	 *
	 * Gates only count while gating is active — otherwise a site with inert
	 * gates pays this check's cost (a get_gates() query, on cache miss) to
	 * evaluate a restriction that is guaranteed to be a no-op everywhere this
	 * predicate gates work.
	 *
	 * @return bool
	 */
	public static function detect_first_party_restriction_source(): bool {
		return self::is_gating_active()
			&& ! empty( self::get_gates( self::GATE_CPT, 'publish', false ) );
	}

	/**
	 * Whether Newspack's own Content Restriction Control gates could restrict
	 * a post on this site — independent of WooCommerce Memberships, which is
	 * a separate restriction source callers combine in for themselves (see
	 * {@see Content_Gate_Advanced_Settings::has_restriction_source()} for the
	 * feed path, and {@see self::filter_rest_response()} for REST).
	 *
	 * The filtered form, and what a caller wants when this predicate is the
	 * whole answer — the REST path. A caller that ORs another restriction
	 * source in afterwards wants {@see self::detect_first_party_restriction_source()}
	 * instead, and applies the filter to the combined value itself.
	 *
	 * Not memoized: the gate lookup itself is cached by self::get_gates(), so
	 * a second memo here would only add a value that can go stale against the
	 * cache it was derived from.
	 *
	 * @return bool
	 */
	public static function has_first_party_restriction_source(): bool {
		$has_first_party_restriction_source = self::detect_first_party_restriction_source();

		/**
		 * Filters whether Newspack's own gate mechanism could restrict a post
		 * on this site.
		 *
		 * Every caller of this predicate short-circuits entirely when it's
		 * false, so code that answers `newspack_is_post_restricted` on its
		 * own — a publisher plugin restricting posts without publishing a
		 * gate — must return true here, or its restricted posts ship
		 * unrestricted through whichever path consulted this.
		 *
		 * @param bool $has_first_party_restriction_source Whether a first-party restriction source was detected.
		 */
		return (bool) apply_filters( 'newspack_content_gate_has_restriction_source', $has_first_party_restriction_source );
	}

	/**
	 * Whether the gate never applies to a post, by post ID alone.
	 *
	 * ID comparisons rather than the is_cart()/is_checkout() helpers, so the
	 * same list can be consulted outside a front-end query. restrict_post()
	 * keeps those helpers too: they are true in more situations than the page
	 * ID alone, and the only drift that produces is the front end being
	 * stricter than a REST read, which is the safe direction.
	 *
	 * @param int $post_id Post ID.
	 * @return bool Whether the post is excluded from gating.
	 */
	private static function is_excluded_from_gating( $post_id ) {
		$excluded = [
			(int) get_option( 'wp_page_for_privacy_policy' ),
			(int) Accessibility_Statement_Page::get_page_id(),
		];
		if ( function_exists( 'wc_terms_and_conditions_page_id' ) ) {
			$excluded[] = (int) wc_terms_and_conditions_page_id();
		}
		if ( function_exists( 'wc_get_page_id' ) ) {
			// wc_get_page_id() returns -1 when the page is not configured.
			$excluded[] = (int) wc_get_page_id( 'myaccount' );
			$excluded[] = (int) wc_get_page_id( 'cart' );
			$excluded[] = (int) wc_get_page_id( 'checkout' );
		}

		return in_array(
			(int) $post_id,
			array_filter(
				$excluded,
				static function ( $id ) {
					return $id > 0;
				}
			),
			true
		);
	}

	/**
	 * Whether $post is restricted for the current reader, independent of
	 * query context. Decision only — no rendering, and critically no
	 * mark_gate_as_rendered() side effect. See get_restriction_for_post()'s
	 * docblock for why that side effect must not live here.
	 *
	 * Holds the entitlement half of the restriction decision: the feature flag,
	 * the Memberships deferral, the page exclusions, and the restriction
	 * filters. The query-context guards stay in restrict_post(), which is what
	 * keeps the gate off archives and secondary loops on the front end.
	 *
	 * @param \WP_Post $post Post to evaluate.
	 * @return bool
	 */
	private static function should_restrict_post( $post ) {
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}
		if ( ! self::is_newspack_feature_enabled() ) {
			return false;
		}
		// Don't apply our restriction strategy if Woo Memberships is active.
		if ( Memberships::is_active() ) {
			return false;
		}
		if ( self::is_excluded_from_gating( $post->ID ) ) {
			return false;
		}
		if ( ! self::is_post_restricted( $post->ID ) ) {
			return false;
		}
		/**
		 * Filters whether to restrict the post.
		 *
		 * @param bool $restrict Whether to restrict the post.
		 * @param int $post_id Post ID.
		 */
		if ( ! apply_filters( 'newspack_content_gate_restrict_post', true, $post->ID ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Render the gate and teaser for a post already decided to be restricted
	 * — i.e. only ever call this after should_restrict_post( $post ) is true.
	 *
	 * Renders only. Does not call mark_gate_as_rendered(): that decision
	 * belongs to the caller (see get_restriction_for_post()'s docblock), not
	 * to the render step itself.
	 *
	 * @param \WP_Post $post         Post to build the restriction for.
	 * @param bool     $force_inline Render an overlay layout inline, for a
	 *                               render that has no other slot for it.
	 * @return array{teaser: string, gate: string}
	 */
	private static function build_restriction( $post, $force_inline = false ) {
		/**
		 * Filters whether a restricted post's inline gate uses its layout's fade.
		 *
		 * The fade applies to the element right above the gate. A page that prints
		 * the gate without the teaser can turn it off, or it fades whatever sits
		 * there instead.
		 *
		 * @param bool     $with_fade Whether to apply the fade. Default true.
		 * @param \WP_Post $post      The restricted post.
		 */
		$with_fade = (bool) apply_filters( 'newspack_content_gate_inline_fade', true, $post );
		// Pass the ID explicitly for the same reason self::get_restricted_post_excerpt()
		// does below: get_gate_layout_id()'s is_singular() fallback resolves to nothing
		// outside a singular main-query view, and outside that view get_post( false )
		// falls back to the global $post rather than "no post" — which, from a REST
		// callback, is the very restricted post being served, defeating the gate.
		return self::keep_current_post(
			static function () use ( $post, $with_fade, $force_inline ) {
				$gate   = self::get_inline_gate_html( $post->ID, $with_fade, $force_inline );
				$teaser = self::get_restricted_post_excerpt( $post );

				return [
					'teaser' => $teaser,
					'gate'   => $gate,
				];
			}
		);
	}

	/**
	 * Run a callback and leave the post that was set up as it was.
	 *
	 * Building a teaser renders a post's body, and code in that body can set up
	 * another post and leave it there. The builds run while a loop sets a post up,
	 * and the 'the_content' pass that follows is answered for the post it finds, so
	 * a build that moved it would leave the gated body in place.
	 *
	 * The globals are assigned directly: setup_postdata() fires 'the_post', which
	 * is where the builds start.
	 *
	 * @param callable $build Callback that may render a post's body.
	 * @return mixed The callback's return value.
	 */
	private static function keep_current_post( callable $build ): mixed {
		$previous = [];
		foreach ( self::POST_GLOBALS as $name ) {
			if ( isset( $GLOBALS[ $name ] ) ) {
				$previous[ $name ] = $GLOBALS[ $name ];
			}
		}
		try {
			return $build();
		} finally {
			// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring what the callback displaced.
			foreach ( self::POST_GLOBALS as $name ) {
				if ( isset( $previous[ $name ] ) ) {
					$GLOBALS[ $name ] = $previous[ $name ];
				} else {
					unset( $GLOBALS[ $name ] );
				}
			}
			// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	/**
	 * Resolve the gated substitute for a post, independent of query context.
	 *
	 * A thin should_restrict_post()-then-build_restriction() wrapper, kept as
	 * the one existing entry point so filter_rest_response() (and NPPM-3119's
	 * planned call site) are unaffected by the split below. Deliberately does
	 * NOT call mark_gate_as_rendered(): that flag is restrict_post()'s own
	 * front-end re-entrancy lock (see its docblock and has_rendered()'s), not
	 * a general "a gate was built" signal, and REST has no analogous
	 * re-entrancy hazard to guard against — the query-context guards that
	 * would need it (is_singular(), the main-query check) live in
	 * restrict_post(), never reached from a REST callback.
	 *
	 * Claiming the lock here instead would be unsound: `rest_prepare_{$post_type}`
	 * fires for an in-process REST dispatch as it does for an external request,
	 * and dispatchers exist that run during an ordinary front-end page render
	 * (co-authors-plus's block renderer, newspack-network's hub Woo store,
	 * newspack-community's moderation list table). A REST read part-way through
	 * such a render would claim the lock, and the render's own restrict_post()
	 * call would then see has_rendered() true and bail — serving that page's
	 * post ungated. test_in_process_rest_dispatch_during_page_render_does_not_disarm_front_end_gating()
	 * is what holds this.
	 *
	 * @param \WP_Post $post Post to evaluate.
	 * @return array|null Array with 'teaser' and 'gate' keys, or null when the
	 *                    post is not restricted for the current user.
	 */
	public static function get_restriction_for_post( $post ) {
		if ( ! self::should_restrict_post( $post ) ) {
			return null;
		}
		return self::build_restriction( $post );
	}

	/**
	 * Whether a REST request handler is running right now.
	 *
	 * Read from core's own dispatch bookkeeping rather than from REST_REQUEST:
	 * the constant is defined only for an HTTP request that reached
	 * rest_api_loaded(), so an in-process rest_do_request() — which plugins make
	 * during a page render — would not be recognised. It is still consulted as a
	 * fallback, for the window before the server object exists.
	 *
	 * Core is asked rather than counted alongside, so there is no second copy of
	 * the state to get stuck: a route callback that throws skips every `after`
	 * hook a plugin could hang a decrement on, and a counter left standing would
	 * make the excerpt filter stand down for the rest of the render. The server
	 * is read out of the global rather than through rest_get_server(), which
	 * would instantiate it and fire `rest_api_init` on a request that never
	 * asked for the API.
	 *
	 * @return bool
	 */
	public static function is_dispatching_rest(): bool {
		$server = $GLOBALS['wp_rest_server'] ?? null;
		if ( $server instanceof \WP_REST_Server && method_exists( $server, 'is_dispatching' ) ) {
			return $server->is_dispatching();
		}
		return defined( 'REST_REQUEST' ) && REST_REQUEST;
	}

	/**
	 * Register the REST response filter for every post type exposed in REST.
	 *
	 * The `rest_prepare_{$post_type}` hook fires from WP_REST_Posts_Controller.
	 * A post type declaring its own rest_controller_class never fires it, so the
	 * filter registered here is inert for such a type.
	 *
	 * `np_institution` is the one instance (Institution::register_post_type(),
	 * `rest_controller_class => Institution_REST_Controller`). Nothing is lost:
	 * it is `public => false` and its route is gated to an editing capability, so
	 * there is no reader entitlement for this filter to evaluate. Registering an
	 * inert filter for it costs nothing, which is why the loop stays a plain
	 * `show_in_rest` sweep rather than growing an exclusion list.
	 *
	 * A post type that both declares its own controller *and* serves reader-facing
	 * content would be a real gap. None does today; the check is to compare
	 * `rest_controller_class` registrations against this filter's coverage.
	 */
	public static function register_rest_filters() {
		foreach ( get_post_types( [ 'show_in_rest' => true ], 'names' ) as $post_type ) {
			add_filter( "rest_prepare_{$post_type}", [ __CLASS__, 'filter_rest_response' ], 10, 3 );
		}
	}

	/**
	 * Substitute a restricted post's body in a REST response.
	 *
	 * {@see self::restrict_post()} cannot serve this path: it is hooked on
	 * 'the_post' and returns early outside a singular main-query view, so
	 * nothing populates the substitution the content filters read.
	 *
	 * Each item decides independently. No state is shared between items and
	 * has_rendered()/mark_gate_as_rendered() are deliberately not consulted
	 * here: they mean "one gate per page render", and honoring them in a
	 * collection would gate the first item and serve the rest intact.
	 *
	 * @param \WP_REST_Response $response Response object.
	 * @param \WP_Post          $post     Post being prepared.
	 * @param \WP_REST_Request  $request  Request object.
	 * @return \WP_REST_Response The response, with a restricted body substituted.
	 */
	public static function filter_rest_response( $response, $post, $request ) {
		if ( ! self::is_newspack_feature_enabled() ) {
			return $response;
		}
		if ( ! $response instanceof \WP_REST_Response || ! $post instanceof \WP_Post ) {
			return $response;
		}
		// The block editor. Already gated behind an edit capability, and an
		// editor whose reader account lacks entitlement must still be able to
		// edit the post.
		if ( 'edit' === $request['context'] ) {
			return $response;
		}
		// Nothing this filter can restrict exists on this site unless a
		// first-party Content Gate is published and active.
		// has_first_party_restriction_source() is shared with the feed path's
		// equivalent guard (Content_Gate_Advanced_Settings::has_restriction_source()),
		// including the `newspack_content_gate_has_restriction_source` filter
		// seam, but Memberships is combined in differently here: that method
		// ORs in Memberships::is_active(), which is correct for the feed path
		// (it asks `newspack_is_post_restricted` directly, and Memberships
		// answers that filter on its own) but wrong for this REST path —
		// get_restriction_for_post() below defers to Memberships
		// unconditionally ("Don't apply our restriction strategy if Woo
		// Memberships is active") and always returns null while it is
		// active, so a Memberships-only site can never be restricted by this
		// filter regardless of gates. Reusing has_restriction_source()
		// (Memberships included) here would keep forcing the no-cache
		// opt-in below on every REST-exposed post type on such a site for
		// nothing — the exact waste this guard exists to avoid.
		//
		// Premium-newsletter gates are not counted as a restriction source here.
		// They gate `newspack_nl_list`, which registers `show_in_rest => false`
		// and so never reaches this hook; revisit if that changes.
		if ( Memberships::is_active() || ! self::has_first_party_restriction_source() ) {
			return $response;
		}
		// A password-protected body core withheld is the more restrictive
		// authority here: substituting would hand back the gate's teaser for a
		// post the same caller cannot read at all on the front end.
		//
		// post_password_required() cannot answer that on its own.
		// WP_REST_Posts_Controller::prepare_item_for_response() adds a
		// `post_password_required` override (check_password_required()) while it
		// builds content.rendered, then removes it before firing this hook, so by
		// the time we run the function reports true again even on a response
		// carrying the full body. $post->post_password is never touched.
		//
		// So ask the controller that built the response, using the predicate it
		// used. Reading content.rendered instead misjudges every response that
		// omits the field — context=embed, or a _fields list without it — where
		// core withheld nothing and the excerpt still carries the real body.
		//
		// Holding the password is not the gate's entitlement, so a caller who has
		// it still falls through to the restriction check below.
		//
		// Known gap, not fixed here: when core did withhold the body, this returns
		// early and none of the substitutions below run — including comment_status,
		// which stays whatever core reported rather than being forced to 'closed'.
		// No content is disclosed (there was none to disclose), just a
		// comment-status mismatch against the front end.
		if ( \post_password_required( $post ) && ! self::rest_caller_has_post_password( $post, $request ) ) {
			return $response;
		}

		// The restriction filter is not a pure predicate: metering records
		// consumption as a side effect of granting access. A collection read
		// would spend one view per item for articles the reader never opened,
		// so metering is short-circuited for the whole REST path.
		$short_circuit = static function () {
			return true;
		};
		add_filter( 'newspack_content_gate_metering_short_circuit', $short_circuit );
		try {
			$restriction = self::get_restriction_for_post( $post );
		} finally {
			// Required: without it a throw leaves metering disabled for the
			// remainder of the request.
			remove_filter( 'newspack_content_gate_metering_short_circuit', $short_circuit );
		}

		// Entitlement was evaluated, so this response depends on the reader
		// whatever the outcome — including when nothing was substituted, which
		// is the full-content response a shared cache must not hand to the next
		// anonymous caller. Core resolves this filter once per response in
		// WP_REST_Server::serve_request(), after dispatch, so adding it while
		// items are prepared is in time and covers collections, where per-item
		// response headers are discarded.
		//
		// Deliberately not removed, unlike the metering short-circuit above. It has
		// to outlive this callback to be read at serve_request() time, so there is
		// no scope to restore it to. The cost is that an in-process dispatch during
		// a front-end render (the co-authors-plus / newspack-network / community
		// cases named on get_restriction_for_post()) leaves the flag set for the
		// rest of that request. That only ever suppresses caching of a response
		// this filter has already judged reader-dependent, so erring on the side of
		// leaving it set is the safe direction.
		add_filter( 'rest_send_nocache_headers', '__return_true' );

		if ( null === $restriction ) {
			return $response;
		}

		// Replace only keys the response already carries. context=embed omits
		// content entirely, and writing it would fabricate a key core never
		// emits — changing the response shape for consumers that branch on key
		// presence. 'embed' is neither 'view' nor 'edit', so the context check
		// above does not cover it.
		$data = $response->get_data();
		if ( isset( $data['content']['rendered'] ) ) {
			$data['content']['rendered'] = $restriction['teaser'] . $restriction['gate'];
		}
		if ( isset( $data['excerpt']['rendered'] ) ) {
			// excerpt.rendered is a summary surface, like the feed <description>:
			// prefer the author's excerpt over the teaser. content.rendered above
			// stays the teaser — it is the body-substitute the front end renders.
			$data['excerpt']['rendered'] = self::get_withheld_summary( $post, $restriction['teaser'] );
		}
		if ( isset( $data['comment_status'] ) ) {
			$data['comment_status'] = 'closed';
		}
		$response->set_data( $data );

		return $response;
	}

	/**
	 * Whether the request carries what core needs to serve a password-protected body.
	 *
	 * Defers to the controller that prepared the response instead of re-deriving
	 * the comparison, so the edit-context exemption and the password check stay
	 * core's to define. A post type served by something other than a posts
	 * controller has no such predicate to consult and is reported as withheld,
	 * which leaves core's own output untouched.
	 *
	 * @param \WP_Post         $post    Post being prepared.
	 * @param \WP_REST_Request $request Request object.
	 * @return bool
	 */
	private static function rest_caller_has_post_password( $post, $request ) {
		if ( ! $request instanceof \WP_REST_Request ) {
			return false;
		}
		$post_type = get_post_type_object( $post->post_type );
		if ( ! $post_type instanceof \WP_Post_Type || ! method_exists( $post_type, 'get_rest_controller' ) ) {
			return false;
		}
		$controller = $post_type->get_rest_controller();
		if ( ! $controller instanceof \WP_REST_Posts_Controller ) {
			return false;
		}
		return (bool) $controller->can_access_password_content( $post, $request );
	}

	/**
	 * Stage a post's gated substitute for the rest of the request.
	 *
	 * Two paths. The article being read takes the full one: teaser, gate markup,
	 * and the once-per-request render lock. Every other post passing through a
	 * loop — a Query Loop, a listing block, a related-posts widget — takes the
	 * light one in {@see self::withhold_post_in_loop()}, which withholds the body
	 * and never renders a gate.
	 *
	 * @param \WP_Post  $post Post object.
	 * @param \WP_Query $query Query object.
	 */
	public static function restrict_post( $post, $query ) {
		// Don't apply our restriction strategy if Woo Memberships is active.
		if ( Memberships::is_active() ) {
			return;
		}
		// Never restrict posts for the person authoring them. Gated on that person
		// being able to author this post: is_admin() is true under admin-ajax, which
		// newspack-theme's Jetpack infinite scroll uses to fetch archive pages 2 and
		// up — a real loop, rendering the_content() for a reader with no entitlement.
		// Mirrors Block_Visibility::filter_render_block().
		if ( is_admin() && current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		// Feeds carry a restriction layer of their own
		// ({@see Content_Gate_Advanced_Settings}), which answers for the whole
		// feed on a filter of its own rather than per loop iteration.
		if ( is_feed() ) {
			return;
		}
		// Page-level guards: true for every post in the request rather than for
		// one post, which is why they sit ahead of the split below. Every
		// exclusion that can be decided from the post ID alone — Privacy Policy,
		// Terms and Conditions, Accessibility Statement, and the WooCommerce page
		// IDs — lives in is_excluded_from_gating(), which both paths run.
		// Never in My Account pages.
		if ( function_exists( 'is_account_page' ) && is_account_page() ) {
			return;
		}
		// Never in WooCommerce cart page.
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			return;
		}
		// Never in WooCommerce checkout page.
		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			return;
		}

		if ( ! $query->is_main_query() || ! is_singular() || get_queried_object_id() !== $post->ID ) {
			// `the_post` is not loop-only. WP_Query::setup_postdata() fires it too,
			// and WP_REST_Posts_Controller::prepare_item_for_response() calls that
			// for every item it serves — so without this test the light path would
			// answer REST reads, where entitlement is evaluated per requester by
			// self::filter_rest_response() instead. in_the_loop is what separates
			// the two: WP_Query::the_post() sets it before firing the action, and
			// a bare setup_postdata() leaves it as it found it.
			if ( ! empty( $query->in_the_loop ) ) {
				self::withhold_post_in_loop( $post );
			}
			return;
		}

		// The article is decided for the reader in front of it, never while markup
		// for the public is being built. A listing inside a listed post gets here: it
		// ends with wp_reset_postdata(), which sets the article up again mid-build.
		// The main loop sets the article up outside that context and decides it then.
		if ( self::is_listing_context() ) {
			return;
		}

		// Guards the gate render below, not the withholding above. Held inside
		// this branch so that a listing rendered before the article cannot claim
		// the lock and leave the article itself ungated.
		if ( self::has_rendered() ) {
			return;
		}

		// Not get_restriction_for_post(): the lock has to be claimed between the
		// decision and the renders below, and that wrapper never claims it.
		if ( ! self::should_restrict_post( $post ) ) {
			// A listing rendered above the main loop stages the anonymous teaser
			// for every restricted post it shows, this article included. This
			// reader is entitled to it, so the slot is the article's to clear:
			// replace_restricted_content() substitutes from it, and a teaser left
			// standing would hand a subscriber a stub of the post they paid for.
			// The restricted branch below overwrites the entry for the same reason.
			unset( self::$restricted_content[ $post->ID ] );
			self::$article_restriction[ $post->ID ] = false;
			return;
		}

		self::$is_gated          = true;
		self::$is_content_locked = true;

		// Mark before rendering: the renders below run the post content and
		// the gate layout through the block pipeline, and any block that runs
		// a secondary loop ends it with wp_reset_postdata(), which re-fires
		// `the_post` for the main post. The has_rendered() guard above must
		// already be set by then, or this method re-enters itself unboundedly
		// (#821). Marked here, before build_restriction() runs either render,
		// rather than inside build_restriction() itself: REST
		// (filter_rest_response(), via the thin get_restriction_for_post()
		// wrapper) calls build_restriction() too, indirectly, and must NOT
		// claim this lock — see get_restriction_for_post()'s docblock for the
		// in-process-REST-dispatch-during-a-page-render scenario that rules
		// out claiming it anywhere build_restriction() itself could reach.
		self::mark_gate_as_rendered();

		$restriction = self::build_restriction( $post );
		$content     = $restriction['teaser'];
		$gate_html   = $restriction['gate'];

		// Note that this does not feed the 'the_content' chain: core generates the
		// post's page data before firing 'the_post', so the chain is handed the
		// original body regardless. The assignment is for the other readers of the
		// global post object, and is why the filters below have to substitute the
		// teaser themselves.
		$post->post_content   = $content . $gate_html;
		$post->post_excerpt   = $content;
		$post->comment_status = 'closed';
		$post->comment_count  = 0;

		self::$restricted_content[ $post->ID ] = [
			'teaser' => $content,
			'gate'   => $gate_html,
			'source' => self::STAGED_BY_ARTICLE,
		];
		// Recorded with the staged entry rather than at the decision, so
		// did_restrict_post() never answers true before the teaser and gate it
		// promises exist. Until then the post reads as undecided.
		self::$article_restriction[ $post->ID ] = true;
	}

	/**
	 * Stage a restriction for a post whose page is produced without a loop.
	 *
	 * {@see self::restrict_post()} stages on `the_post`, which a template that
	 * renders the article by itself never fires. The WooCommerce email editor's
	 * front-end canvas is the case this exists for: it takes over `single_template`
	 * and echoes a rendered email, so a gated public newsletter was served its
	 * whole body (NPPD-2754). The canvas does apply `the_content`, so staging here
	 * is enough for the gate's own filters to substitute the teaser and append the
	 * gate.
	 *
	 * The caller asserts that $post is the post this request renders as the
	 * article. That is what the query-context guards in restrict_post() establish
	 * for a loop, and it is the one thing this method cannot check for itself: the
	 * queried object may be another post entirely, which is how the canvas is
	 * reached with `?post=<id>` on any singular URL.
	 *
	 * Claims the once-per-request render lock, so a loop that does run later in the
	 * same request finds the gate staged and adds nothing.
	 * The lock is request-wide, not per post. So a caller has to stage only when
	 * the loopless render is certain to follow: a lock claimed for one post leaves
	 * a different post that the theme renders later in the request ungated, served
	 * whole.
	 *
	 * The caller also has to set the post up as the global before it applies
	 * 'the_content', because the gate's filters resolve the staged entry from the
	 * post set up when that pass starts. The canvas does, which is what makes the
	 * `?post=<id>` route work while the queried object is another post.
	 *
	 * Does not assign $post->post_content, which restrict_post() does for the other
	 * readers of the global post object. A loopless renderer reads post_content as
	 * the source it hands to 'the_content', the email canvas included, so a teaser
	 * written there would go through the substitution a second time.
	 *
	 * @param \WP_Post $post The post being rendered as the article. Anything else
	 *                       returns false, so a caller in another plugin working
	 *                       from a stale signature cannot fatal a page view.
	 * @return bool Whether a restriction was staged.
	 */
	public static function restrict_rendered_post( $post ): bool {
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}
		// REST evaluates entitlement per requester in self::filter_rest_response()
		// and must never claim the render lock. See get_restriction_for_post().
		if ( self::is_dispatching_rest() ) {
			return false;
		}
		// Feeds answer to Content_Gate_Advanced_Settings, as in restrict_post().
		if ( is_feed() ) {
			return false;
		}
		// Never restrict a post for the person authoring it, as in restrict_post().
		if ( is_admin() && current_user_can( 'edit_post', $post->ID ) ) {
			return false;
		}
		if ( self::has_rendered() ) {
			return false;
		}

		if ( ! self::should_restrict_post( $post ) ) {
			// A caller that stages mid-render can find the anonymous teaser already
			// in the slot, left by a listing that showed this post. This reader is
			// entitled to the body, so the slot is this render's to clear, as in
			// restrict_post(). Nothing has rendered yet on the canvas path.
			unset( self::$restricted_content[ $post->ID ] );
			self::$article_restriction[ $post->ID ] = false;
			return false;
		}

		self::$is_gated          = true;
		self::$is_content_locked = true;

		// Claimed before the renders below, for the re-entrancy reason given in
		// restrict_post(): the gate layout runs through the block pipeline, and a
		// block ending a secondary loop re-fires `the_post` for the main post.
		self::mark_gate_as_rendered();

		// The canvas renders no header and no footer, so an overlay layout has no
		// slot of its own here and renders inline, which is the only slot this
		// render has. The block-theme injection that appends an overlay after
		// `core/post-content` does still run on this template, so the caller stands
		// it down; see Editor_Bootstrap::stage_content_gate().
		$restriction = self::build_restriction( $post, true );

		self::$restricted_content[ $post->ID ] = [
			'teaser' => $restriction['teaser'],
			'gate'   => $restriction['gate'],
			'source' => self::STAGED_BY_ARTICLE,
		];
		self::$article_restriction[ $post->ID ] = true;
		return true;
	}

	/**
	 * Withhold a restricted post's body everywhere but its own article page.
	 *
	 * The gate belongs to the article render alone, so this stages the teaser and
	 * no gate: a listing repeats the free opening, it does not repeat the call to
	 * action. {@see self::replace_restricted_content()} reads what is staged here.
	 *
	 * @param \WP_Post $post Post object.
	 */
	private static function withhold_post_in_loop( $post ) {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		// The queried post's own WP_Post instance belongs to the article path, and a
		// loop handing that object back is not showing a card. A Query Loop set to
		// inherit the main query is the case: render_block_core_post_template()
		// shallow-clones $wp_query while in the loop, so the clone's posts are the
		// very objects the main query holds and its the_post() sets up the article's
		// own instance. Recording it below would mark the article as a card, and
		// every later 'the_content' pass over it — the body pass, or a loop inside
		// the body, which do_blocks renders at priority 9 ahead of the substitution
		// at self::RESTRICTION_PRIORITY — would be answered as one: the anonymous
		// teaser and no gate, leaving a restricted reader the free opening and
		// nothing to act on. The mutation at the foot of this method would also
		// overwrite the teaser and gate restrict_post() wrote onto that object.
		//
		// Such a loop is answered from the article's entry instead, gate and all.
		// Two calls to action on one page is the cost of a loop that shares the
		// object, and it is the direction that keeps the call to action on the page.
		//
		// For a reader the gate lets through there is no entry to answer from:
		// restrict_post() clears the slot, and this return skips the teaser build
		// and the post_content write, so an inheriting card renders that reader the
		// whole body. It is the one listing surface where the "one string for every
		// reader" invariant {@see self::$restricted_content} states does not hold,
		// and it gives away nothing: the same reader has the body in the article one
		// block down, and nothing reader-blind caches a core Query Loop.
		//
		// The identity test alone is not enough, hence the request shape. An
		// archive's main loop hands back $wp_the_query->post too, and there that
		// object is a card: drop this half and the first card on every archive and
		// on the home page publishes the paid body. Asked of $wp_the_query rather
		// than the current query so both halves read one object; a legacy
		// query_posts() is what separates the two.
		$main_query = $GLOBALS['wp_the_query'] ?? null;
		if ( $main_query instanceof \WP_Query && $main_query->is_singular() && $post === $main_query->post ) {
			return;
		}

		// The queried post itself is not exempted, only that one instance. A listing
		// above the main loop reaches this method for the queried post too, is
		// handed its own instance for it, and the entry it leaves carries no gate,
		// so restrict_post() owns that slot on the article path: it overwrites the
		// entry with the gate for a restricted reader and clears it for an entitled
		// one. Deciding the withholding from the post and the request rather than
		// from whether staging has already happened is what covers a classic theme's
		// pre-loop widget areas, where the listing renders first.

		// Always the listing teaser, never whatever is staged. A listing below the
		// article lists the article too, and the entry standing there is then the
		// article render's, built for the reader making the request — handing it
		// back would repeat that reader's view of the post in a card the block
		// cache serves to whoever comes next.
		$teaser = self::get_teaser_outside_article( $post );
		if ( null === $teaser ) {
			return;
		}

		// Record the instance this teaser belongs to. A card for the article being
		// read and that article's own body pass share a post id, and the instance
		// set up is the one thing that separates them, so this is what the
		// substitution filters resolve the two apart by. See
		// self::get_staged_restriction_for_render().
		self::$withheld_instances[ spl_object_id( $post ) ] = [
			'post_id' => $post->ID,
			'teaser'  => $teaser,
		];

		// Substitute on every pass. One post can pass through several loops in a
		// request — a Query Loop and a sidebar listing over the same posts — and
		// every loop is handed its own WP_Post instance, bar the inheriting query
		// the guard above returns for, so leaving the later
		// instances to a staged entry would leave them carrying the full body. A
		// block that builds its own excerpt from post_content, as
		// newspack-content-blocks' Content Loop does, then publishes it.
		//
		// Staged here rather than in get_teaser_outside_article(): this map is what
		// replace_restricted_content() substitutes from, so writing it is a claim
		// that this post is being rendered. Asking for a post's teaser — which an
		// excerpt does — must not make that claim on its behalf. An article entry
		// already in the slot stands: it carries the gate that page still has to
		// render, on this pass and on any later one. A listing entry is rewritten
		// instead. A nested loop over this post can stage the empty slot
		// build_withheld_teaser() claims while that build is still running, and
		// rewriting is what replaces the empty string with the finished teaser.
		if ( self::STAGED_BY_ARTICLE !== ( self::$restricted_content[ $post->ID ]['source'] ?? '' ) ) {
			self::$restricted_content[ $post->ID ] = [
				'teaser' => $teaser,
				'gate'   => '',
				'source' => self::STAGED_BY_LISTING,
			];
		}

		// A hand-written excerpt (post_excerpt) is left alone: it is the author's
		// own words about a post they chose to gate. An auto-generated one stops
		// where the free part ends, so post_content carries the free part as
		// excerpt text, captions and the like already removed, for a block that
		// builds its own excerpt from it, as Homepage Posts does. The content passes
		// above substitute the full teaser from the staged entry.
		$text               = Content_Gate_Excerpt::get_free_excerpt_text( $post, $teaser );
		$post->post_content = '<p>' . $text
			. ( '' !== $text && Content_Gate_Excerpt::has_overlay_ellipsis( $teaser ) ? ' [&hellip;]' : '' ) . '</p>';
	}

	/**
	 * The teaser that stands in for a post's body outside its own article page,
	 * or null when the post is not withheld there.
	 *
	 * Public because a surface that builds its own excerpt never reaches the
	 * staged substitution: newspack-listings' REST controller assembles listing
	 * items from `post_content` outside any loop, so `the_post` never fires for
	 * them and nothing withholds the body.
	 *
	 * The result is shared: it is memoised for the request and written to a
	 * persistent object-cache group with an hour's expiry, under a key carrying no
	 * reader dimension. Two properties make that safe, and a caller changing either
	 * one breaks it for every reader on the site. The verdict is reader-independent
	 * ({@see self::is_withheld_outside_article()}), and so is the render: the body
	 * runs through the block pipeline with the anonymous reader in scope, so a
	 * members-only block in the free opening cannot reach the teaser whoever warms
	 * it. The key carries every input that shapes the string — the post's revision,
	 * the layout, and the layout settings the excerpt is sliced by — so an edit
	 * produces a new key rather than needing an invalidation hook.
	 *
	 * @param \WP_Post $post Post object.
	 * @return string|null
	 */
	public static function get_teaser_outside_article( $post ) {
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}

		// A password-protected post is core's to withhold: the_content() is handed
		// the password form, and substituting a teaser for it would publish the
		// free opening of a post core meant to show nothing of, and drop the form
		// with it. self::can_access_password_content() yields to core on the REST
		// path for the same reason. Guarded here rather than at each caller so that
		// a direct one — newspack-listings builds its listing excerpts from this —
		// cannot put the opening words of a protected post into the shared teaser
		// cache.
		if ( post_password_required( $post ) ) {
			return null;
		}

		// Only a listing's own entry. The article render writes this map too, and
		// its teaser answers to the reader that page was built for: a block that
		// varies by entitlement inside the free opening reaches it, and the cache
		// below has no reader dimension to keep it in.
		if ( self::STAGED_BY_LISTING === ( self::$restricted_content[ $post->ID ]['source'] ?? '' ) ) {
			return self::$restricted_content[ $post->ID ]['teaser'];
		}
		if ( isset( self::$withheld_teasers[ $post->ID ] ) ) {
			return self::$withheld_teasers[ $post->ID ];
		}
		if ( Memberships::is_active() ) {
			return null;
		}

		// The verdict, the layout it resolves and the render all run with the
		// listing reader in scope, so the three cannot answer to different readers
		// between them.
		return self::in_listing_context(
			function () use ( $post ) {
				return self::build_withheld_teaser( $post );
			}
		);
	}

	/**
	 * Build and cache a post's withheld teaser, or null when it is not withheld.
	 *
	 * Runs inside {@see self::in_listing_context()}; every reader-facing question
	 * it asks is answered for the anonymous reader on that basis.
	 *
	 * @param \WP_Post $post Post object.
	 * @return string|null
	 */
	private static function build_withheld_teaser( $post ) {
		if ( ! self::is_withheld_outside_article( $post ) ) {
			return null;
		}

		// The layout is resolved for the same anonymous reader the decision was
		// made for, so a gate's configured paragraph count still shapes the teaser
		// without making it vary per reader. A map read, not an evaluation:
		// is_withheld_outside_article() above is what populated it.
		$gate_layout_id = Content_Restriction_Control::get_gate_layout_id( $post->ID, 0 );

		// Every input the slicing reads is in the key. The post's revision covers
		// the body; the layout id covers a switch to another gate; the settings
		// cover an edit to the layout itself, which changes how much of the body is
		// free without touching the article's modified time. Building a teaser
		// costs a full body render — get_restricted_post_excerpt_for_gate() runs
		// the post through `newspack_gate_content` and slices the result — and a
		// listing pays it once per card, so the entry is worth keeping across
		// requests.
		$cache_key = md5(
			wp_json_encode(
				[
					$post->ID,
					$post->post_modified_gmt,
					$gate_layout_id,
					self::get_teaser_layout_settings( $gate_layout_id ),
				]
			)
		);
		$cached    = wp_cache_get( $cache_key, self::WITHHELD_TEASER_CACHE_GROUP );
		if ( is_string( $cached ) ) {
			self::$withheld_teasers[ $post->ID ] = $cached;
			return $cached;
		}

		// Claim the slot before building the teaser. The build runs the body
		// through the block pipeline, and a block that runs a secondary loop ends
		// it with wp_reset_postdata(), which re-fires `the_post` for this post and
		// re-enters this method — the same re-entrancy the article path holds off
		// with its render lock (#821).
		self::$withheld_teasers[ $post->ID ] = '';

		$teaser = self::get_restricted_post_excerpt_for_gate( $post, $gate_layout_id );

		self::$withheld_teasers[ $post->ID ] = $teaser;
		wp_cache_set( $cache_key, $teaser, self::WITHHELD_TEASER_CACHE_GROUP, HOUR_IN_SECONDS );

		return $teaser;
	}

	/**
	 * Whether a loop in this request has already staged a withheld body for a post.
	 *
	 * Writing this map is how {@see self::restrict_post()} records that a post is
	 * being rendered rather than read, so it is the one signal that separates the
	 * two inside a REST dispatch. `in_the_loop()` cannot: it reports on the main
	 * query, and a route running its own WP_Query never sets that flag.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function has_staged_restriction( $post_id ): bool {
		return isset( self::$restricted_content[ $post_id ] );
	}

	/**
	 * Whether markup that is the same for every reader is being built.
	 *
	 * See {@see self::$is_listing_context} for what reads this and for what a
	 * caller clearing it mid-build gives away.
	 *
	 * @return bool
	 */
	public static function is_listing_context(): bool {
		return self::$is_listing_context;
	}

	/**
	 * Run a build with the listing reader in scope. Use it for any markup that is
	 * stored or served without the reader in its key. newspack-content-blocks calls
	 * it too.
	 *
	 * Restores the previous value rather than clearing it: the block pipeline
	 * nests, and a block inside a teaser that lists another withheld post builds
	 * that post's teaser from inside this one.
	 *
	 * The post set up before the build is set up again after it.
	 *
	 * @param callable $build Callback producing the markup.
	 * @return mixed The callback's return value.
	 */
	public static function in_listing_context( callable $build ): mixed {
		$was_listing_context      = self::$is_listing_context;
		self::$is_listing_context = true;
		try {
			return self::keep_current_post( $build );
		} finally {
			self::$is_listing_context = $was_listing_context;
		}
	}

	/**
	 * Whether a post's body must be withheld outside its own article page.
	 *
	 * Answers for an anonymous reader, not for the one making the request, and
	 * that is the point rather than an approximation. Newspack's block cache keys
	 * rendered listing markup by block attributes and position with no reader
	 * dimension, so a listing that varied by entitlement would be handed to the
	 * next reader along. Everyone sees the teaser in a listing; a reader who is
	 * entitled to the post reads it in full on the article page.
	 *
	 * Deliberately not should_restrict_post(), which answers for the current
	 * reader and consults `newspack_content_gate_restrict_post` — whose callbacks
	 * hand out per-reader bypasses (a gift link, a metered view). This asks the
	 * first-party gates directly instead.
	 * {@see Block_Visibility::strip_blocks_hidden_from_public()} evaluates against
	 * the same reader, for the same reason.
	 *
	 * Going straight to Content_Restriction_Control also skips the
	 * `newspack_is_post_restricted` filter, so a restriction source that answers
	 * only through that filter — a publisher plugin gating posts without
	 * publishing a gate — is not withheld here, and its posts appear in full in
	 * listings. That is the price of the invariant: the filter takes no user
	 * argument, so consulting it would reintroduce exactly the per-request
	 * variance this method exists to avoid. The per-post exemption meta is the
	 * reader-independent opt-out, and it works on both paths.
	 *
	 * @param \WP_Post $post Post object.
	 * @return bool
	 */
	private static function is_withheld_outside_article( $post ): bool {
		if ( ! self::is_newspack_feature_enabled() ) {
			return false;
		}
		if ( self::is_excluded_from_gating( $post->ID ) ) {
			return false;
		}
		// Asked from inside the listing context, which is what switches off the
		// anonymous bypass and keeps the answer off the article page's memo slot.
		return (bool) Content_Restriction_Control::is_post_restricted( false, $post->ID, 0 );
	}

	/**
	 * The staged pieces a 'the_content' pass over a restricted post is answered
	 * from — the teaser to substitute, and the gate that pass owes — or null when
	 * nothing is staged for the post, the request is a feed, or the pass is the
	 * article's own and the gate let this reader through.
	 *
	 * One post can be both the article being read and a card in a listing on that
	 * same page, and the two are not answered alike. The article's entry holds a
	 * teaser built for the reader making the request and the gate that page still
	 * has to render; a card gets the anonymous teaser and no gate. Handing a card
	 * the article's entry would repeat that reader's view of the post in markup the
	 * block cache serves to whoever comes next, and repeat the call to action with
	 * it — the registration form, and its element ids, once per card.
	 *
	 * The WP_Post instance set up is what tells the two apart: every loop is handed
	 * its own, and {@see self::withhold_post_in_loop()} records the ones it
	 * withheld. The exception is a query inheriting the main one, which shares the
	 * article's instance rather than copying it and which that method deliberately
	 * leaves out of the map; its cards fall through to the staged entry below and
	 * are answered like the article, gate and all. The post id cannot tell the two
	 * apart, since both renders are of the same post, and neither can
	 * `in_the_loop()`, which reports on the main query and is true throughout a
	 * listing rendered from inside the main loop's template.
	 *
	 * @param \WP_Post|null $post Post being rendered.
	 * @return array{teaser: string, gate: string}|null
	 */
	private static function get_staged_restriction_for_render( ?\WP_Post $post ) {
		// Feeds answer to Content_Gate_Advanced_Settings, as in restrict_post().
		// Asked again here because staging can happen inside a feed request with
		// the feed flag off: newspack-manager's Pugpig homepage feed renders the
		// front page to learn which posts to list, and the teasers its listings
		// stage would otherwise replace those posts' feed items.
		if ( is_feed() ) {
			return null;
		}

		if ( ! $post || ! isset( self::$restricted_content[ $post->ID ] ) ) {
			return null;
		}

		$staged = self::$restricted_content[ $post->ID ];

		// Resolved against the instance, which is what tells a card for the article
		// from the article itself.
		if ( self::STAGED_BY_ARTICLE === $staged['source'] ) {
			$card_teaser = self::get_withheld_instance_teaser( $post );
			if ( null !== $card_teaser ) {
				return [
					'teaser' => $card_teaser,
					'gate'   => '',
				];
			}
		} elseif (
			! self::is_listing_context()
			&& false === self::get_article_restriction( $post->ID )
			&& null === self::get_withheld_instance_teaser( $post )
		) {
			// A loop inside the article's body listed the article and left its entry
			// behind. This pass is the article's own, and the gate let this reader
			// through.
			return null;
		}

		return [
			'teaser' => $staged['teaser'],
			'gate'   => $staged['gate'],
		];
	}

	/**
	 * The listing teaser staged for the given post object, or null when it is not
	 * one a loop withheld.
	 *
	 * The entry names its post as well as its instance, because an object id is
	 * reused once the instance holding it is freed. The instance the article render
	 * answers to is allocated before any listing on the page runs and outlives them
	 * all, so a freed listing instance's id cannot come back as the article's.
	 *
	 * @param \WP_Post $post Post being rendered.
	 * @return string|null
	 */
	private static function get_withheld_instance_teaser( \WP_Post $post ) {
		$withheld = self::$withheld_instances[ spl_object_id( $post ) ] ?? null;
		if ( null === $withheld || $withheld['post_id'] !== $post->ID ) {
			return null;
		}

		return $withheld['teaser'];
	}

	/**
	 * Record the post a 'the_content' pass is rendering, before any callback can
	 * set up another one.
	 *
	 * @param string $content Content.
	 * @return string The content, unchanged.
	 */
	public static function record_content_post( $content ) {
		$post = get_post();
		self::$content_posts[ self::get_content_filter_depth() ] = $post instanceof \WP_Post ? $post : null;
		return $content;
	}

	/**
	 * The post recorded for a 'the_content' pass, or the one set up now when the
	 * pass recorded nothing.
	 *
	 * @param int $depth Nesting depth of the pass.
	 * @return \WP_Post|null
	 */
	private static function get_content_post( int $depth ): ?\WP_Post {
		if ( array_key_exists( $depth, self::$content_posts ) ) {
			return self::$content_posts[ $depth ];
		}
		$post = get_post();
		return $post instanceof \WP_Post ? $post : null;
	}

	/**
	 * Substitute a restricted post's content for its teaser, early enough that the
	 * remaining 'the_content' filters still run over it.
	 *
	 * Third-party integrations gate their own embeds on 'the_content' – the Everlit
	 * audio player, which registers at priority 999999, is the known case. Handing
	 * them the teaser lets their gating compose with the paywall the way it did
	 * under Woo Memberships, whose restriction filter ran at 999. Returning the
	 * full post here and discarding the filtered result instead would leave those
	 * embeds ungated on restricted posts.
	 *
	 * The gate HTML is deliberately excluded; {@see self::handle_restricted_content()}
	 * appends it once every other filter has run, so neither a callback at a lower
	 * priority nor one registered at PHP_INT_MAX before this class hooks in can
	 * rewrite the gate markup itself. A PHP_INT_MAX callback registered afterwards
	 * does run last within that priority and does see the gate; nothing but
	 * registration order separates the two, so this is a boundary against ordinary
	 * integrations rather than against a plugin that means to reach the markup.
	 *
	 * @param string $content Content.
	 *
	 * @return string
	 */
	public static function replace_restricted_content( $content ) {
		$depth = self::get_content_filter_depth();
		$post  = self::get_content_post( $depth );

		// Claim this pass's slot before anything else, so an entry a previous pass
		// at this depth left behind – a callback between the two filters throwing,
		// with the exception caught upstream – cannot be read as if it belonged to
		// this pass.
		unset( self::$pending_gates[ $depth ] );

		$staged = self::get_staged_restriction_for_render( $post );
		if ( null === $staged ) {
			return $content;
		}

		self::$pending_gates[ $depth ] = [
			'post_id' => $post->ID,
			'gate'    => $staged['gate'],
		];
		return $staged['teaser'];
	}

	/**
	 * Append the gate to a restricted post after all other content filters have run.
	 *
	 * @param string $content Content, expected to be the teaser as returned by
	 *                        {@see self::replace_restricted_content()} and processed
	 *                        by any later 'the_content' filters.
	 *
	 * @return string
	 */
	public static function handle_restricted_content( $content ) {
		$depth = self::get_content_filter_depth();
		$post  = self::get_content_post( $depth );

		$pending = self::$pending_gates[ $depth ] ?? null;
		unset( self::$pending_gates[ $depth ], self::$content_posts[ $depth ] );

		// Close only a substitution this same pass opened, which the nesting depth
		// is what establishes. A later filter may run 'the_content' again – related
		// posts, summaries – and that inner pass gets a depth of its own, so it can
		// neither consume this pass's pending gate nor be handed it.
		//
		// The post is taken from the entry, which names the one whose teaser is in
		// hand; and the entry is trusted only while the substitution is still
		// registered, since short of that filter being removed and re-added mid-chain
		// no pass can have substituted, and the body in hand is the unrestricted
		// post. See self::$pending_gates for what that proxy does and does not
		// establish.
		if (
			null !== $pending
			&& isset( self::$restricted_content[ $pending['post_id'] ] )
			&& has_filter( 'the_content', [ __CLASS__, 'replace_restricted_content' ] )
		) {
			return $content . $pending['gate'];
		}

		$staged = self::get_staged_restriction_for_render( $post );
		if ( null === $staged ) {
			return $content;
		}

		// The teaser substitution did not run for this pass, most likely because
		// another plugin removed or short-circuited the filter. Core hands this
		// chain the unrestricted post body, so return the staged markup rather than
		// appending the gate to what is in hand, which would publish the restricted
		// post.
		//
		// A listing entry is answered from as well, and deliberately: it is the
		// only thing withholding the body once the substitution filter is gone,
		// because core builds the page data from the row before `the_post` fires
		// and hands this chain the full post whatever a loop did to its WP_Post.
		// The cost is a reader entitled to a post that a listing staged and that the
		// page then renders without restrict_post() deciding it: their body pass is
		// answered with the anonymous teaser. Serving the body in hand instead would
		// publish the gated post to everyone on the far more common path.
		return $staged['teaser'] . $staged['gate'];
	}

	/**
	 * Nesting depth of the 'the_content' pass currently running: 1 for an ordinary
	 * render, deeper when a callback runs the filter again from inside it.
	 *
	 * Core pushes the hook name onto $wp_current_filter for the duration of each
	 * pass, so counting the entries is the one reading of the depth that cannot
	 * disagree with the chain actually being run.
	 *
	 * @return int
	 */
	private static function get_content_filter_depth() {
		if ( empty( $GLOBALS['wp_current_filter'] ) || ! is_array( $GLOBALS['wp_current_filter'] ) ) {
			return 0;
		}
		return count( array_keys( $GLOBALS['wp_current_filter'], 'the_content', true ) );
	}

	/**
	 * Run a gated teaser through the 'the_content' callbacks registered above
	 * self::RESTRICTION_PRIORITY.
	 *
	 * The server-side path gets these for free: the teaser is substituted into a
	 * live 'the_content' pass at that priority, so every callback above it
	 * processes the teaser rather than the restricted body, which is what keeps an
	 * integration gating its own embeds composing with the gate. A teaser built
	 * outside such a pass — {@see Metering::get_metered_excerpt()}, the string the
	 * frontend metering strategy hands the browser — has to be given the same
	 * callbacks explicitly, or the markup that ends up in the DOM is the one piece
	 * of gated output no third-party gate ever sees.
	 *
	 * Applies the callbacks directly rather than running a nested
	 * apply_filters( 'the_content' ), which would also run everything at or below
	 * the priority — ad inserters, prompt injectors, related-post blocks — over a
	 * teaser that never sees them today. Everything else about the dispatch mirrors
	 * core: 'the_content' is pushed onto $wp_current_filter so current_filter() and
	 * doing_filter() answer as they would in a real pass — a callback that guards on
	 * either would otherwise decline to run, which for a gate means declining to
	 * gate — and each callback is passed the argument count it registered for.
	 *
	 * The result is cast on the way out rather than relied on to be a string. Core's
	 * 'the_content' is untyped and carries a callback's non-string return onward
	 * without fataling; a declared string return here would turn one misbehaving
	 * third-party callback into a TypeError at wp_footer, on exactly the callbacks
	 * this method exists to run.
	 *
	 * Two consequences of running a second time over content the request has already
	 * filtered once. A callback that guards against running twice will no-op here,
	 * and so will not gate the teaser; one with side effects — an enqueue, a counter,
	 * an analytics ping — fires again. Both are inherent to there being no server-side
	 * teaser on this path to filter in the first place.
	 *
	 * Boundary: a callback registered at exactly self::RESTRICTION_PRIORITY is
	 * excluded. Server-side such a callback sees the teaser or the full post
	 * depending on which registered first, so it has no settled behavior to
	 * reproduce; excluding it is the half that cannot leak restricted content.
	 *
	 * The callbacks are a snapshot: a callback that adds or removes a 'the_content'
	 * filter mid-loop does not change what this pass runs, where core would resort
	 * the live iteration.
	 *
	 * This class's own closing callback is skipped: it appends the gate to a teaser
	 * it has already substituted, and there is no substitution here to close. Matched
	 * by the unique id WP keys it under rather than by the shape of the callable, so
	 * the skip holds however it was registered.
	 *
	 * @param string $teaser Gated teaser markup.
	 *
	 * @return string
	 */
	public static function apply_late_content_filters( string $teaser ): string {
		$hook = $GLOBALS['wp_filter']['the_content'] ?? null;
		if ( ! $hook instanceof \WP_Hook ) {
			return $teaser;
		}

		$own_callback_id       = _wp_filter_build_unique_id( 'the_content', [ __CLASS__, 'handle_restricted_content' ], PHP_INT_MAX );
		$callbacks_by_priority = $hook->callbacks;
		ksort( $callbacks_by_priority, SORT_NUMERIC );

		$GLOBALS['wp_current_filter'][] = 'the_content'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Pushed and popped around the dispatch, as core's apply_filters() does.
		try {
			foreach ( $callbacks_by_priority as $priority => $callbacks ) {
				if ( $priority <= self::RESTRICTION_PRIORITY ) {
					continue;
				}
				foreach ( $callbacks as $callback_id => $callback ) {
					if ( $own_callback_id === $callback_id || ! is_callable( $callback['function'] ) ) {
						continue;
					}
					$teaser = call_user_func_array( $callback['function'], array_slice( [ $teaser ], 0, (int) $callback['accepted_args'] ) );
				}
			}
		} finally {
			array_pop( $GLOBALS['wp_current_filter'] );
		}

		return (string) $teaser;
	}

	/**
	 * Get whether the gate is being rendered.
	 *
	 * @return bool
	 */
	public static function is_gated() {
		return self::$is_gated;
	}

	/**
	 * Filter whether comments are open.
	 *
	 * Close comments only on fully locked posts, where the reader cannot access
	 * the content. Metered (currently-accessible) posts are left untouched so
	 * the site's Discussion Settings continue to govern commenting.
	 *
	 * @param bool $open    Whether comments are open.
	 * @param int  $post_id Post ID.
	 *
	 * @return bool
	 */
	public static function filter_comments_open( $open, $post_id ) {
		if ( self::$is_content_locked && (int) $post_id === (int) get_queried_object_id() ) {
			return false;
		}
		return $open;
	}

	/**
	 * Refuse a REST-created comment on a post the author cannot read.
	 *
	 * The comments_open() pair is front-end only: the render lock is set by
	 * restrict_post(), and get_queried_object_id() is 0 under a REST dispatch.
	 * WP_REST_Comments_Controller gates creation on comments_open(), so without
	 * this a reader with no entitlement can comment on a post whose own REST
	 * payload this plugin has just reported as comment_status: closed.
	 *
	 * Hooked here rather than on comments_open so the decision stays inside the
	 * comments endpoint. Widening comments_open() itself would reach the admin
	 * comment screens and every front-end call for a post that is not the one
	 * being rendered, which is a much larger surface than the mismatch.
	 *
	 * @param array|\WP_Error  $prepared_comment Prepared comment data.
	 * @param \WP_REST_Request $request          Request object.
	 * @return array|\WP_Error
	 */
	public static function filter_rest_pre_insert_comment( $prepared_comment, $request ) {
		if ( is_wp_error( $prepared_comment ) || ! self::is_newspack_feature_enabled() ) {
			return $prepared_comment;
		}
		$post_id = isset( $prepared_comment['comment_post_ID'] ) ? (int) $prepared_comment['comment_post_ID'] : 0;
		$post    = $post_id ? get_post( $post_id ) : null;
		if ( ! $post instanceof \WP_Post ) {
			return $prepared_comment;
		}
		if ( null === self::get_restriction_for_post( $post ) ) {
			return $prepared_comment;
		}
		return new \WP_Error(
			'rest_comment_closed',
			__( 'Sorry, comments are closed for this post.', 'newspack-plugin' ),
			[ 'status' => 403 ]
		);
	}

	/**
	 * Filter comments array.
	 *
	 * Hide all comments on fully locked posts.
	 *
	 * @param array $comments Array of comments.
	 * @param int   $post_id  Post ID.
	 *
	 * @return array
	 */
	public static function filter_comments_array( $comments, $post_id ) {
		if ( self::$is_content_locked && (int) $post_id === (int) get_queried_object_id() ) {
			return [];
		}
		return $comments;
	}

	/**
	 * Filter the comment count.
	 *
	 * Return 0 on fully locked posts.
	 *
	 * @param int $count   Comment count.
	 * @param int $post_id Post ID.
	 *
	 * @return int
	 */
	public static function filter_comments_number( $count, $post_id ) {
		if ( self::$is_content_locked && (int) $post_id === (int) get_queried_object_id() ) {
			return 0;
		}
		return $count;
	}

	/**
	 * Parses dynamic blocks out of `post_content` and re-renders them.
	 *
	 * This is a copy of `do_blocks()` from `wp-includes/blocks.php` but with
	 * a different filter name for the `wpautop` filter handling.
	 *
	 * @param string $content Post content.
	 *
	 * @return string Updated post content.
	 */
	public static function do_blocks( $content ) {
		$blocks = parse_blocks( $content );
		$output = '';

		foreach ( $blocks as $block ) {
			$output .= render_block( $block );
		}

		// If there are blocks in this content, we shouldn't run wpautop() on it later.
		$priority = has_filter( 'newspack_gate_content', 'wpautop' );
		if ( false !== $priority && doing_filter( 'newspack_gate_content' ) && has_blocks( $content ) ) {
			remove_filter( 'newspack_gate_content', 'wpautop', $priority );
			add_filter( 'newspack_gate_content', [ __CLASS__, 'restore_wpautop_hook' ], $priority + 1 );
		}

		return $output;
	}

	/**
	 * _restore_wpautop_hook filter, but for the newspack_gate_content filter instead of the_content
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public static function restore_wpautop_hook( $content ) {
		$current_priority = has_filter( 'newspack_gate_content', [ __CLASS__, 'restore_wpautop_hook' ] );

		add_filter( 'newspack_gate_content', 'wpautop', $current_priority - 1 );
		remove_filter( 'newspack_gate_content', [ __CLASS__, 'restore_wpautop_hook' ], $current_priority );

		return $content;
	}

	/**
	 * Get all gate post types.
	 *
	 * @return array Array of gate post types.
	 */
	public static function get_gate_post_types() {
		$cpts = [ self::GATE_CPT ];
		if ( Memberships::is_active() ) {
			$cpts[] = Memberships::GATE_CPT;
		}
		return $cpts;
	}

	/**
	 * Register post type for custom gate.
	 */
	public static function register_post_type() {
		// Register the main gate post type.
		\register_post_type(
			self::GATE_CPT,
			[
				'label'        => __( 'Content Gate', 'newspack-plugin' ),
				'labels'       => [
					'item_published'         => __( 'Content Gate published.', 'newspack-plugin' ),
					'item_reverted_to_draft' => __( 'Content Gate reverted to draft.', 'newspack-plugin' ),
					'item_updated'           => __( 'Content Gate updated.', 'newspack-plugin' ),
					'new_item'               => __( 'New Content Gate', 'newspack-plugin' ),
					'edit_item'              => __( 'Edit Content Gate', 'newspack-plugin' ),
					'view_item'              => __( 'View Content Gate', 'newspack-plugin' ),
				],
				'public'       => false,
				'show_ui'      => true,
				'show_in_menu' => false,
				'show_in_rest' => true,
				'supports'     => [ 'title', 'custom-fields', 'revisions' ],
			]
		);
		// Register the layout post type.
		self::register_layout_post_type( self::GATE_LAYOUT_CPT, __( 'Content Gate Layout', 'newspack-plugin' ) );
	}

	/**
	 * Filter the edit post link for gate CPTs to point to the access control wizard.
	 *
	 * @param string $link    The edit link.
	 * @param int    $post_id Post ID.
	 *
	 * @return string Filtered edit link.
	 */
	public static function filter_edit_post_link( $link, $post_id ) {
		if ( get_post_type( $post_id ) === self::GATE_CPT ) {
			return admin_url( 'admin.php?page=newspack-audience-access-control#/edit/' . $post_id );
		}
		return $link;
	}

	/**
	 * Redirect the custom gate CPT to the Content Gating wizard
	 */
	public static function redirect_cpt() {
		if ( ! self::is_newspack_feature_enabled() ) {
			return;
		}
		global $pagenow;
		if ( 'edit.php' === $pagenow && isset( $_GET['post_type'] ) && in_array( $_GET['post_type'], [ self::GATE_CPT, self::GATE_LAYOUT_CPT ], true ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$redirect = Memberships::is_active() ? \admin_url( 'admin.php?page=newspack-audience#/content-gating' ) : \admin_url( 'admin.php?page=newspack-audience-access-control#/' );
			\wp_safe_redirect( $redirect );
			exit;
		}
	}

	/**
	 * Enqueue content banner assets.
	 */
	public static function enqueue_content_banner_assets() {
		if ( Content_Gifting::should_enqueue_assets() || Metering_Countdown::is_enabled() ) {
			$asset = require dirname( NEWSPACK_PLUGIN_FILE ) . '/dist/content-banner.asset.php';

			// Order the banner after the meter so the meter has already locked or unlocked
			// the article by the time the banner reads the view count.
			if ( is_singular() && self::has_gate() && self::is_post_restricted() && Metering::is_frontend_metering() ) {
				$asset['dependencies'][] = 'newspack-content-gate-metering';
			}
			wp_enqueue_script(
				'newspack-content-banner',
				Newspack::plugin_url() . '/dist/content-banner.js',
				$asset['dependencies'],
				Newspack::asset_version( 'content-banner' ),
				[
					'in_footer' => true,
					'strategy'  => 'defer',
				]
			);
			wp_enqueue_style( 'newspack-content-banner', Newspack::plugin_url() . '/dist/content-banner.css', [], Newspack::asset_version( 'content-banner' ) );
		}
	}

	/**
	 * Enqueue block editor assets.
	 */
	public static function enqueue_block_editor_assets() {
		// With Audience Management off no gate applies to any reader, so this panel
		// would name gates that are doing nothing and offer an exemption toggle that
		// suppresses nothing. Mirrors the block visibility panel. The exempt post meta
		// stays registered either way, so a post's exemption survives the toggle
		// exactly as block attributes do.
		if ( ! self::is_gating_active() ) {
			return;
		}
		if ( ! in_array( get_post_type(), array_column( Content_Restriction_Control::get_available_post_types(), 'value' ), true ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			return;
		}
		if ( 0 === count( self::get_gates() ) ) {
			return;
		}
		$asset = require dirname( NEWSPACK_PLUGIN_FILE ) . '/dist/content-gate-post-settings.asset.php';
		wp_enqueue_script( 'newspack-content-gate-post-settings', Newspack::plugin_url() . '/dist/content-gate-post-settings.js', $asset['dependencies'], $asset['version'], true );
		wp_enqueue_style( 'newspack-content-gate-post-settings', Newspack::plugin_url() . '/dist/content-gate-post-settings.css', [], $asset['version'] );
		wp_style_add_data( 'newspack-content-gate-post-settings', 'rtl', 'replace' );

		// Localize active gates data for reactive matching in the editor.
		$gates      = self::get_gates( self::GATE_CPT, 'publish' );
		$gates_data = [];
		foreach ( $gates as $gate ) {
			if ( empty( $gate['registration']['active'] ) && empty( $gate['custom_access']['active'] ) ) {
				continue;
			}
			if ( empty( $gate['content_rules'] ) ) {
				continue;
			}
			$gates_data[] = [
				'id'                  => $gate['id'],
				'title'               => $gate['title'],
				'edit_url'            => get_edit_post_link( $gate['id'], 'raw' ),
				'content_rules'       => $gate['content_rules'],
				'content_rules_match' => $gate['content_rules_match'],
			];
		}

		// Build taxonomy slug to REST attribute name map.
		$taxonomy_map = [];
		foreach ( Content_Restriction_Control::get_available_taxonomies() as $tax ) {
			$taxonomy_obj = get_taxonomy( $tax['slug'] );
			if ( $taxonomy_obj && $taxonomy_obj->show_in_rest ) {
				$rest_base                    = ! empty( $taxonomy_obj->rest_base ) ? $taxonomy_obj->rest_base : $taxonomy_obj->name;
				$taxonomy_map[ $tax['slug'] ] = $rest_base;
			}
		}

		wp_localize_script(
			'newspack-content-gate-post-settings',
			'newspackContentGates',
			[
				'gates'        => $gates_data,
				'taxonomyMap'  => $taxonomy_map,
				'canEditGates' => current_user_can( Capabilities::MANAGE_ACCESS_CONTROL ),
			]
		);
	}

	/**
	 * Whether the gate's front-end script should load on this request, and why.
	 *
	 * The decision lives here, not just its payload, so it can be asserted without
	 * building assets: the script also has to load on a gate preview where no gate
	 * renders — archives, home, search — so the previewed params survive a click
	 * through one of those pages. Gate them out and the preview ends silently at
	 * the first non-singular view, which is not what the pre-7.1 editor-side
	 * handler did: it re-ran on every navigation inside the preview frame.
	 * Returning both inputs alongside the verdict saves the caller recomputing them.
	 *
	 * @return array{enqueue: bool, renders_gate: bool, is_preview: bool}
	 */
	public static function get_frontend_script_conditions() {
		// is_singular() first, matching enqueue_content_banner_assets(): during a
		// preview on an archive, has_gate() would otherwise scan the gate list and have
		// the result thrown away by the very next operand. A gated post type archive
		// renders a gate too, in place of its list.
		$renders_gate = ( is_singular() && self::has_gate() && self::is_post_restricted() )
			|| null !== Content_Restriction_Control::get_archive_gate();
		$is_preview   = Content_Gate\Gate_Preview::is_preview_request();
		return [
			'enqueue'      => $renders_gate || $is_preview,
			'renders_gate' => $renders_gate,
			'is_preview'   => $is_preview,
		];
	}

	/**
	 * Enqueue frontend scripts and styles for gated content.
	 */
	public static function enqueue_scripts() {
		self::enqueue_content_banner_assets();

		$context      = self::get_frontend_script_conditions();
		$renders_gate = $context['renders_gate'];
		$is_preview   = $context['is_preview'];

		if ( ! $context['enqueue'] ) {
			return;
		}

		self::enqueue_gate_script( $renders_gate, $is_preview );

		// Only a rendering gate needs the styles.
		if ( ! $renders_gate ) {
			return;
		}
		self::enqueue_gate_style();
	}

	/**
	 * Enqueue the gate's own front-end script.
	 *
	 * Split out of enqueue_scripts() so stage_gate_assets() enqueues it on the
	 * same handle, URL, version and payload, for a render that never fires
	 * `wp_enqueue_scripts`.
	 *
	 * The payload goes with the handle because gate.ts reads
	 * `newspack_content_gate.metadata` while the module evaluates: a handle
	 * printed without it throws before either of the script's `domReady`
	 * callbacks is registered.
	 *
	 * @param bool $renders_gate Whether a gate renders on this request.
	 * @param bool $is_preview   Whether this is a gate preview request.
	 *
	 * @return void
	 */
	private static function enqueue_gate_script( bool $renders_gate, bool $is_preview ) {
		$handle = 'newspack-content-gate';
		$path   = dirname( NEWSPACK_PLUGIN_FILE ) . '/dist/content-gate.js';
		\wp_enqueue_script(
			$handle,
			Newspack::plugin_url() . '/dist/content-gate.js',
			[],
			// The file's timestamp, with the same fallback as the stylesheet below.
			file_exists( $path ) ? filemtime( $path ) : NEWSPACK_PLUGIN_VERSION,
			true
		);
		\wp_script_add_data( $handle, 'async', true );
		\wp_localize_script( $handle, 'newspack_content_gate', self::get_frontend_script_data( $renders_gate, $is_preview ) );
	}

	/**
	 * Enqueue the gate's own stylesheet.
	 *
	 * Split out of enqueue_scripts() so get_gate_style_tags() enqueues it on the
	 * same handle, URL and version, for a render that never fires
	 * `wp_enqueue_scripts`.
	 *
	 * @return void
	 */
	private static function enqueue_gate_style() {
		$path = dirname( NEWSPACK_PLUGIN_FILE ) . '/dist/content-gate.css';
		\wp_enqueue_style(
			'newspack-content-gate',
			Newspack::plugin_url() . '/dist/content-gate.css',
			[],
			// The file's own timestamp, as before. Newspack::asset_version() reads
			// the version webpack writes for the entry's script, which a change to
			// this stylesheet alone need not move. A checkout with nothing built,
			// which is what the test suite runs against, falls back to the plugin
			// version, because filemtime() on an absent file warns and returns
			// false.
			file_exists( $path ) ? filemtime( $path ) : NEWSPACK_PLUGIN_VERSION
		);
	}

	/**
	 * Enqueue every asset a gate renders with.
	 *
	 * For a render that produces a whole document without firing
	 * `wp_enqueue_scripts`, so nothing here is on the register yet. Each asset is
	 * enqueued by the code that owns it, which keeps the handles, URLs and
	 * versions in step with the front end.
	 *
	 * @return void
	 */
	private static function stage_gate_assets() {
		if ( self::$gate_assets_staged ) {
			// Both getters stage, and some of this adds to what a handle already
			// carries: WP_Scripts::localize() puts another copy in front of the
			// handle's existing data, and colors_css_wrap() adds a second inline
			// block to newspack-ui. Staging once leaves one copy of each in the
			// document.
			return;
		}
		self::$gate_assets_staged = true;

		// Core's block stylesheet: a gate layout is block content a publisher
		// composes in the editor, and the classes core's blocks carry for alignment
		// and for hiding text visually are defined there. On a block theme this
		// handle is the common styles alone, and the per-block stylesheets arrive
		// as the layout's blocks render; printing the queue below takes those too.
		\wp_enqueue_style( 'wp-block-library' );
		// newspack-ui styles the layout's buttons, boxes and inputs, and carries the
		// `--newspack-ui-*` custom properties the rest read. Its theme-derived color
		// properties are an inline addition to that handle, so they print with it.
		Newspack_UI::enqueue_assets();
		// The theme-derived color properties on a block theme. These normally arrive on
		// `wp_enqueue_scripts` or `enqueue_block_assets`, and a canvas document fires
		// neither, which left the gate's buttons on newspack-ui's near-black default
		// where the same gate on a post carries the site's accent color. It tests theme
		// support itself and skips a rule already attached to the handle, so it needs no
		// condition here. `colors_css_wrap()` below returns early where this one answers,
		// so the two do not both supply the properties.
		Newspack_UI_Theme_Style::print_css();
		if ( \wp_theme_has_theme_json() ) {
			// Mirrors the condition Newspack_UI::init() hooks this on.
			Newspack_UI::colors_css_wrap();
		}
		self::enqueue_gate_style();
		// The column dividers and gaps the tiered paywalls use, normally enqueued on
		// `enqueue_block_assets`.
		if ( method_exists( '\Newspack_Blocks', 'enqueue_block_styles_assets' ) ) {
			\Newspack_Blocks::enqueue_block_styles_assets();
		}
		// A Responsive Container's show and hide rules. Printing the queue picks up what
		// blocks enqueue as they render, and these are enqueued on `wp_enqueue_scripts`,
		// so without this a layout holding that block shows its desktop and its mobile
		// content at once. Only layouts using the block are touched, and no stock gate
		// pattern uses one. `Blocks::init()` requires the class behind
		// `wp_is_block_theme()`, so on a classic theme it is never loaded and the block
		// cannot appear in a layout either.
		if ( class_exists( 'Newspack\\Blocks\\Responsive_Container\\Responsive_Container_Block' ) ) {
			Blocks\Responsive_Container\Responsive_Container_Block::enqueue_visibility_style();
		}
		// The gate patterns' own stylesheet, hooked the same way and missing for the same
		// reason. Most of its rules want a `.newspack-content-gate` ancestor the inline
		// gate has no equivalent of, so what this restores in practice is the badge style
		// under `.newspack-content-gate__gate`.
		Content_Gate\Block_Patterns::enqueue_styles();
		// The gate's own script, with the payload it reads as it evaluates. It
		// stamps the gate's post ID into the layout's forms, wires the email
		// verification prompt, and reloads the page once a reader registers so the
		// article behind the gate appears.
		self::enqueue_gate_script( true, Content_Gate\Gate_Preview::is_preview_request() );
		// Google's api.js, the client that puts a token in the form, and the badge's
		// stylesheet. Staged before the reader activation library, which names this
		// handle as a dependency when a captcha is configured. An unregistered
		// dependency makes WP_Dependencies refuse the whole chain, so this order
		// decides whether any script prints at all.
		Recaptcha::register_scripts();
		Reader_Activation::enqueue_scripts();
		// The library's second payload, which `Reader_Data` hooks separately on
		// `wp_enqueue_scripts`. Without it `store.ts` falls back to the prefix
		// `np_reader_` while every other page uses `np_reader_<blog id>_`, so this page
		// read and wrote reader data in its own set of keys. The short prefix is also a
		// prefix of the long one, and `clear()` removes every key that starts with it, so
		// this page could take the site's real data with it. It carries the API URL, the
		// session URL, the nonce and the read-only keys too, which is what syncs any of
		// it to the server. Staged after the library, whose handle it localizes onto.
		Reader_Data::config_script();
		Blocks\ReaderRegistration\enqueue_scripts();

		// The layout's block-support CSS: the padding, gaps and flex direction core
		// writes per container as the blocks render, which it collects in the style
		// engine's store, which is no register at all. `wp_enqueue_stored_styles()`
		// compiles that store into the `core-block-supports` handle and enqueues it, so
		// printing the queue takes it too. Staged last, once the layout has rendered,
		// because that is when the store holds the gate's rules; without it a columns
		// layout arrives carrying its `wp-container-*` class with no rule behind it
		// and the gate's columns stack. Core returns early from this only while
		// `wp_footer` runs on a block theme, or `wp_enqueue_scripts` on a classic
		// one, and a document assembled this way fires neither.
		\wp_enqueue_stored_styles();
	}

	/**
	 * Whether this request has already printed its assets the ordinary way.
	 *
	 * The getters below empty a register's `done` list to ask it for every handle,
	 * which holds only for a document that prints nothing else. On a request that
	 * fired `wp_head`, asking would print the head's handles a second time, and,
	 * because `do_items()` also drains `to_do`, leave the footer's to print twice
	 * after it: `wp_localize_script` payloads would arrive twice along with them.
	 * An empty string is the better answer than a document that declares
	 * `newspack_ras_config` twice.
	 *
	 * Admin requests are a related case left alone deliberately. Under
	 * `CONCATENATE_SCRIPTS` `do_items()` accumulates into the register's
	 * concatenation buffer and returns no tags at all, so a caller there gets ''
	 * and a drained register. No caller asks from admin today, and gating on
	 * `is_admin()` risks the canvas itself. So this names the hazard and leaves it
	 * unguarded.
	 *
	 * @return bool
	 */
	private static function has_printed_assets(): bool {
		return \did_action( 'wp_head' ) > 0;
	}

	/**
	 * Print handles from a register and hand back the tags.
	 *
	 * A handle the register already holds as done prints nothing, and the point
	 * here is to produce the tags whatever the rest of the request has printed.
	 * Emptying the register for the duration asks for all of them, and restoring
	 * it afterwards keeps this a question the caller can ask twice without the
	 * answer deciding what the rest of the request prints.
	 *
	 * `do_items()` prints the register's queue, and each handle's dependencies,
	 * without the `wp_print_styles` or `wp_print_scripts` action a page's head
	 * would fire. The queue is the right question to ask of it, because a gate
	 * layout is block content a publisher composes: its blocks enqueue their own
	 * assets as they render, which happens before this is asked for, so a list of
	 * handles written here would name none of them.
	 *
	 * The register and the buffer are put back whatever happens, because
	 * `do_items()` runs other people's `style_loader_tag` and `script_loader_tag`
	 * callbacks, and one of those throwing would otherwise leave the register
	 * holding an emptied `done` list and a buffer open for whatever still handles
	 * the exception.
	 *
	 * Those same callbacks are why the buffer is unwound before it is read. One
	 * that opens a buffer without closing it leaves this method's own buffer
	 * underneath it, where a bare `ob_get_clean()` would read the callback's and
	 * the restore would then discard the tags.
	 *
	 * @param \WP_Dependencies $register The style or script register.
	 *
	 * @return string The tags.
	 */
	private static function print_from_register( \WP_Dependencies $register ): string {
		$done           = $register->done;
		$register->done = [];
		$level          = ob_get_level();
		ob_start();
		try {
			$register->do_items( false );
			while ( ob_get_level() > $level + 1 ) {
				ob_end_clean();
			}
			// A callback that closed more buffers than it opened took this one with
			// it, and the tags with that; reading on would consume a buffer belonging
			// to whatever called this.
			return ob_get_level() === $level + 1 ? (string) ob_get_clean() : '';
		} finally {
			$register->done = $done;
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}
	}

	/**
	 * The gate's stylesheets, as the tags that load them.
	 *
	 * For a renderer that produces a whole document without firing `wp_head` or
	 * `wp_enqueue_scripts`, so the gate's markup arrives with none of its CSS. The
	 * WooCommerce email editor's front-end canvas is such a renderer: see
	 * `Editor_Bootstrap::stage_content_gate()` in newspack-newsletters, which
	 * stages the gate for that page and splices these tags into its head.
	 *
	 * Link tags, so the browser fetches the files themselves. It then caches them
	 * across page views, and they keep the container queries and custom properties
	 * the gate's layout reads. The newspack-ui stylesheet alone is around 90KB,
	 * which is a lot to repeat in every page's head.
	 *
	 * Everything the register holds, which on such a render is what the gate put
	 * there: the layout's own blocks, whose per-block stylesheets a block theme
	 * enqueues one at a time as they render, and the handles staged below.
	 *
	 * @return string The tags, or '' when gating enforces nothing.
	 */
	public static function get_gate_style_tags(): string {
		if ( ! self::is_gating_active() || self::has_printed_assets() ) {
			return '';
		}

		self::stage_gate_assets();

		return self::print_from_register( \wp_styles() );
	}

	/**
	 * The gate's scripts, as the tags that load them.
	 *
	 * The companion to get_gate_style_tags(), for the same documents, spliced in
	 * where a page would print its footer.
	 *
	 * Everything the register holds, for the same reason: a paywall layout's
	 * checkout button enqueues the modal checkout as it renders, and a list
	 * written here would leave that button with nothing behind it. The script is
	 * half of what that button needs; get_gate_footer_markup() carries the rest.
	 * What the gate stages carries a chain of its own: the registration block's
	 * script depends on the reader activation library, which depends on the shared
	 * modules and, where a site has a captcha configured, on the reCAPTCHA client.
	 *
	 * That captcha is why these travel with the gate. `process_form()` in the
	 * registration block verifies the token before it reads the email address, and
	 * `Recaptcha::verify_captcha()` fails the submission the moment the token is
	 * missing. The token is written into the form by a script. Without it the only
	 * call to action a gate has cannot be completed on a site that followed the
	 * reader activation setup, which lists reCAPTCHA among its prerequisites.
	 *
	 * @return string The tags, or '' when gating enforces nothing.
	 */
	public static function get_gate_script_tags(): string {
		if ( ! self::is_gating_active() || self::has_printed_assets() ) {
			return '';
		}

		self::stage_gate_assets();

		return self::print_from_register( \wp_scripts() );
	}

	/**
	 * The markup the gate's own render left for the page footer.
	 *
	 * The companion to get_gate_script_tags(), spliced into the same place and
	 * ahead of it. A paywall layout's checkout button enqueues the modal checkout
	 * as it renders, and `Modal_Checkout` prints the dialog that modal is built
	 * around on `wp_footer`. On a document assembled without that hook the script
	 * arrives, looks for the dialog, finds nothing and returns before it binds
	 * anything, which leaves the button's form to submit on its own: the form
	 * carries no `action` and no `method`, and the product id travels in a
	 * `data-checkout` attribute that only the script reads, so a press is a GET
	 * back to the page the reader is already on, and `process_checkout_request()`
	 * returns at its missing-product guard. The reader gets the gate again.
	 *
	 * Both renderers decide for themselves whether they have any markup to emit.
	 * `render_modal_markup()` returns unless a checkout button asked for the
	 * modal, and `render_variation_selection()` emits a dialog only for a product
	 * with variations to pick, so a gate holding no checkout produces ''.
	 *
	 * `render_variation_selection()` does add two WooCommerce price filters before
	 * it looks at whether it has products, so calling it here registers them on a
	 * document whose gate holds no checkout. That is the behavior of every page
	 * view already: `Modal_Checkout::init()` hooks both renderers to `wp_footer`
	 * unconditionally, so an ordinary article registers the same pair at the same
	 * point. Fixing that order belongs with that method, and
	 * `add_filter` is idempotent for one callback at one priority, so this adds no
	 * second copy.
	 *
	 * @return string The markup, or '' when the gate's render asked for none.
	 */
	public static function get_gate_footer_markup(): string {
		if ( ! self::is_gating_active() ) {
			return '';
		}

		$level = ob_get_level();
		ob_start();
		try {
			// The gate's own scripts open these, and they print on `wp_footer`, which a
			// canvas document never fires. Without them an existing reader who submits the
			// gate's form gets no dialog, no message and no way to carry on with a password,
			// while the same reader on an ordinary gated post is shown the sign-in modal.
			// They are what a `#signin_modal` link in the stock paywall patterns needs too,
			// and the page carries no site header to sign in from. Each one gates itself on
			// `should_render_auth_modal()`, so this costs nothing where reader activation is
			// off.
			Reader_Activation::render_auth_modal();
			Reader_Activation::render_verification_modal();
			Reader_Activation::render_confirmation_modal();
			Reader_Activation::render_newsletters_signup_modal();

			// Ships in another plugin, so the guard is about load order: this is called
			// from its filter, partway through a render. It guards the checkout markup
			// alone, because a registration gate needs the modals above whether or not a
			// checkout is reachable.
			if ( class_exists( 'Newspack_Blocks\Modal_Checkout' ) ) {
				\Newspack_Blocks\Modal_Checkout::render_modal_markup();
				\Newspack_Blocks\Modal_Checkout::render_variation_selection();
			}

			// Unwound before it is read, for the reason given on
			// print_from_register(): either renderer could grow a filter that leaves
			// a buffer open, and reading the innermost one would hand back that
			// buffer's contents while the restore discarded the markup.
			while ( ob_get_level() > $level + 1 ) {
				ob_end_clean();
			}
			return ob_get_level() === $level + 1 ? (string) ob_get_clean() : '';
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}
	}

	/**
	 * Data localized to the front-end gate script.
	 *
	 * Split out from enqueue_scripts() so the payload is assertable without
	 * touching the filesystem for asset versions. Whether the script loads at all
	 * is decided in get_frontend_script_conditions().
	 *
	 * The two keys are independently optional: gate.js reads `metadata`, and
	 * preview-links.js reads `preview_param_names`. A preview on a view where no
	 * gate renders carries only the second.
	 *
	 * @param bool $renders_gate Whether a gate renders on this request.
	 * @param bool $is_preview   Whether this is a gate preview request.
	 * @return array{metadata?: array, preview_param_names?: string[]}
	 */
	public static function get_frontend_script_data( $renders_gate, $is_preview ) {
		$script_data = [];

		if ( $renders_gate ) {
			$script_data['metadata'] = self::get_gate_metadata();
		}

		// On a gate preview the previewed document carries its own preview params
		// onto same-origin links, so the preview survives navigation. It needs the
		// param list to know which of its query params those are. Gate_Preview's
		// own check already requires the preview capability, so this does not ship
		// to ordinary readers.
		if ( $is_preview ) {
			$script_data['preview_param_names'] = array_merge(
				[ Content_Gate\Gate_Preview::PREVIEW_QUERY_PARAM ],
				array_values( Content_Gate\Gate_Preview::PREVIEW_QUERY_KEYS )
			);
		}

		return $script_data;
	}

	/**
	 * Get the post ID of the custom gate.
	 *
	 * @param int $post_id Post ID to find gate for.
	 *
	 * @return int|false Post ID or false if not set.
	 */
	public static function get_gate_post_id( $post_id = null ) {
		$gate_post_id = Memberships::is_active() ? Memberships::get_gate_post_id( $post_id ) : Content_Restriction_Control::get_gate_post_id( $post_id );

		/**
		 * Filters the gate post ID.
		 *
		 * @param int $gate_post_id Gate post ID.
		 * @param int $post_id      Post ID.
		 */
		return apply_filters( 'newspack_content_gate_post_id', $gate_post_id, $post_id );
	}

	/**
	 * Get the gate layout ID for the post.
	 *
	 * @param int $post_id Post ID. If not given, uses the current post ID.
	 *
	 * @return int|false
	 */
	public static function get_gate_layout_id( $post_id = null ) {
		$gate_layout_id = Memberships::is_active() ? Memberships::get_gate_post_id( $post_id ) : Content_Restriction_Control::get_gate_layout_id( $post_id );

		/**
		 * Filters the gate layout ID.
		 *
		 * @param int $gate_layout_id Gate layout ID.
		 * @param int $post_id      Post ID.
		 */
		return apply_filters( 'newspack_content_gate_layout_id', $gate_layout_id, $post_id );
	}

	/**
	 * Get gate metadata to be used for analytics purposes.
	 *
	 * @return array {
	 *   The gate metadata.
	 *
	 *   @type int    $gate_post_id The gate post ID.
	 *   @type array  $gate_blocks  Names of unique blocks in the gate post.
	 * }
	 */
	public static function get_gate_metadata() {
		// get_archive_gate() is null everywhere but a gated post type archive.
		$archive_gate = Content_Restriction_Control::get_archive_gate();
		$post_id      = $archive_gate ? $archive_gate['gate_id'] : self::get_gate_post_id();
		return [
			'gate_post_id' => $post_id,
			'logged_in'    => \is_user_logged_in() ? 'yes' : 'no',
		];
	}

	/**
	 * Whether the gate is available.
	 *
	 * @return bool
	 */
	public static function has_gate() {
		$post_id = self::get_gate_post_id();
		return $post_id && 'publish' === get_post_status( $post_id );
	}

	/**
	 * Public method for marking the gate render as claimed.
	 *
	 * Every render path sets this BEFORE producing output, so the flag acts as
	 * a once-per-request re-entrancy lock, not a signal that gate markup
	 * already exists.
	 */
	public static function mark_gate_as_rendered() {
		self::$gate_rendered = true;
	}

	/**
	 * Whether a gate render has been claimed for this request.
	 *
	 * True from the moment a render path commits to rendering (see
	 * mark_gate_as_rendered()), which may be before any markup is output.
	 */
	public static function has_rendered() {
		return self::$gate_rendered;
	}

	/**
	 * What {@see self::restrict_post()} decided for the post being read on this
	 * request.
	 *
	 * The decision already accounts for metering. Callers that need an answer
	 * before the loop has reached the post should treat null as "ask
	 * {@see self::is_post_restricted()}", so they fail closed.
	 *
	 * @param int $post_id Post ID.
	 * @return bool|null True if it restricted the post as the article, false if
	 *                   it decided not to (for example, a view metering let
	 *                   through), or null if it hasn't decided: the loop hasn't
	 *                   reached the post, or restrict_post() stopped first.
	 */
	public static function get_article_restriction( int $post_id ): ?bool {
		return self::$article_restriction[ $post_id ] ?? null;
	}

	/**
	 * Whether {@see self::restrict_post()} restricted this post as the article
	 * being read on this request, and staged its teaser and gate.
	 *
	 * A view metering lets through, and a post not decided yet, answer false.
	 * Not {@see self::has_staged_restriction()}, which also counts the teasers a
	 * listing stages for the posts it shows.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function did_restrict_post( int $post_id ): bool {
		return true === self::get_article_restriction( $post_id );
	}

	/**
	 * The gate {@see self::restrict_post()} staged for the article being read
	 * on this request.
	 *
	 * For a template that prints the gate itself instead of through
	 * 'the_content'. Printing this copy, rather than rendering the layout
	 * again, keeps its blocks from running twice: a block that skips posts
	 * already on the page, such as Homepage Posts, counts the first render's
	 * posts as shown.
	 *
	 * @param int $post_id Post ID.
	 * @return string The gate HTML. Empty when restrict_post() didn't restrict
	 *                the post, or when the layout is an overlay.
	 */
	public static function get_article_gate_html( int $post_id ): string {
		if ( ! self::did_restrict_post( $post_id ) ) {
			return '';
		}
		return self::$restricted_content[ $post_id ]['gate'] ?? '';
	}

	/**
	 * Whether the post has restrictions
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return bool
	 */
	public static function post_has_restrictions( $post_id = null ) {
		$post_id = $post_id ? $post_id : get_the_ID();

		/**
		 * Filters whether the post has restrictions.
		 *
		 * @param bool $has_restrictions Whether the post has restrictions.
		 * @param int  $post_id          Post ID.
		 */
		return apply_filters( 'newspack_post_has_restrictions', false, $post_id );
	}

	/**
	 * Whether the post is restricted for the current user.
	 *
	 * Callbacks on `newspack_is_post_restricted` may run inside a hypothetical replay
	 * asking what a reader would see if they verified their email address. A callback
	 * that branches on verification state, or that memoises anything derived from it,
	 * must check `Access_Rules::is_verification_assumed_for()` — the reader is not
	 * verified, and a value cached from that answer would be read back later as fact.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return int|bool Gate ID restricting the post, false if not restricted, or true if restricted by a Woo Memberships plan.
	 */
	public static function is_post_restricted( $post_id = null ) {
		$post_id = $post_id ? $post_id : get_the_ID();

		/**
		 * Filters whether the post is restricted for the current user.
		 *
		 * @param bool $restricted_by Whether the post is restricted.
		 * @param int  $post_id       Post ID.
		 */
		return apply_filters( 'newspack_is_post_restricted', false, $post_id );
	}

	/**
	 * Get the priority to give a new gate, placing it after the last gate of its own bucket.
	 *
	 * Content gates and premium newsletter gates are prioritized separately, so a gate is
	 * numbered against the others in its bucket. Derived from the highest priority in use
	 * rather than the gate count: priorities are positions, not a counter, so a count would
	 * collide with an existing gate as soon as one has been deleted from the middle of the
	 * list — and priority is what orders overlapping gates, so a tie leaves an arbitrary gate
	 * deciding what a reader sees.
	 *
	 * This reads the current max and returns max + 1, a check-then-act pair that isn't atomic:
	 * two concurrent creations could read the same max and both claim it. Gate creation is a
	 * one-at-a-time admin action, so that race can't realistically happen and no lock is warranted.
	 *
	 * Only the single highest-priority gate in the bucket is queried (its ID and priority meta),
	 * rather than hydrating every gate, since that top priority is all this needs.
	 *
	 * @param string $post_type     Post type whose bucket the new gate belongs to. Defaults to self::GATE_CPT.
	 * @param bool   $is_newsletter Whether the new gate is a premium newsletter gate.
	 *
	 * @return int
	 */
	public static function get_next_gate_priority( $post_type = self::GATE_CPT, $is_newsletter = false ) {
		$top_gate_ids = get_posts(
			[
				'post_type'      => $post_type,
				'post_status'    => self::get_post_statuses(),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'orderby'        => [ 'priority' => 'DESC' ],
				'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'relation' => 'AND',
					'priority' => [
						'key'  => 'gate_priority',
						'type' => 'NUMERIC',
					],
					[
						'key'     => 'is_newsletter',
						'compare' => $is_newsletter ? 'EXISTS' : 'NOT EXISTS',
					],
				],
			]
		);
		if ( empty( $top_gate_ids ) ) {
			return 0;
		}
		return (int) get_post_meta( $top_gate_ids[0], 'gate_priority', true ) + 1;
	}

	/**
	 * Create a new gate post.
	 *
	 * @param array  $gate Gate settings.
	 * @param string $post_type Optional post type. Defaults to self::GATE_CPT.
	 * @param bool   $is_newsletter Whether the gate is for a newsletter.
	 *
	 * @return int|\WP_Error The gate post ID or error if not created.
	 */
	public static function create_gate( $gate, $post_type = self::GATE_CPT, $is_newsletter = false ) {
		$args = [
			'post_title'   => $gate['title'] ?? __( 'Untitled Content Gate', 'newspack-plugin' ),
			'post_type'    => $post_type,
			'post_status'  => isset( $gate['status'] ) && in_array( $gate['status'], self::get_post_statuses(), true ) ? $gate['status'] : 'publish',
			'post_content' => '',
			'meta_input'   => [
				'gate_priority' => self::get_next_gate_priority( $post_type, $is_newsletter ),
			],
		];
		if ( $is_newsletter ) {
			$args['meta_input']['is_newsletter'] = true;
		}
		$gate_id = \wp_insert_post(
			$args,
			true // Return WP_Error on failure.
		);

		if ( is_wp_error( $gate_id ) ) {
			return $gate_id;
		}

		// Update content rules.
		if ( isset( $gate['content_rules'] ) ) {
			Content_Rules::update_gate_content_rules( $gate_id, $gate['content_rules'] );
		}

		// Update archive rules.
		if ( isset( $gate['archive_rules'] ) ) {
			Content_Rules::update_gate_archive_rules( $gate_id, $gate['archive_rules'] );
		}

		// Update rule-combination mode.
		if ( isset( $gate['content_rules_match'] ) ) {
			Content_Rules::update_gate_content_rules_match( $gate_id, $gate['content_rules_match'] );
		}

		// Update the premium newsletter list settings.
		if ( $is_newsletter ) {
			self::update_newsletter_gate_settings( $gate_id, $gate );
		}

		// Create default layouts for registration and custom_access modes.
		$layout_titles = self::get_gate_mode_layout_titles();

		$registration_settings  = $gate['registration'] ?? [];
		$registration_layout_id = $registration_settings['gate_layout_id'] ?? 0;
		$custom_access_settings  = $gate['custom_access'] ?? [];
		$custom_access_layout_id = $custom_access_settings['gate_layout_id'] ?? 0;

		if ( ! $registration_layout_id ) {
			$registration_content   = self::get_layout_default_content( $gate_id, 'registration', $registration_settings, $custom_access_settings );
			$registration_layout_id = self::create_gate_layout(
				$layout_titles['registration'],
				$registration_content
			);
		}
		if ( ! is_wp_error( $registration_layout_id ) ) {
			$registration_settings['gate_layout_id'] = $registration_layout_id;
		}
		self::update_registration_settings( $gate_id, $registration_settings );

		if ( ! $custom_access_layout_id ) {
			$custom_access_content   = self::get_layout_default_content( $gate_id, 'custom_access', $registration_settings, $custom_access_settings );
			$custom_access_layout_id = self::create_gate_layout(
				$layout_titles['custom_access'],
				$custom_access_content
			);
			if ( ! is_wp_error( $custom_access_layout_id ) ) {
				$custom_access_settings['gate_layout_id'] = $custom_access_layout_id;
			}
		}
		self::update_custom_access_settings( $gate_id, $custom_access_settings );

		return $gate_id;
	}

	/**
	 * The gate meta keys holding a mode's settings, mapped to the default title of that
	 * mode's layout post.
	 *
	 * @return array
	 */
	private static function get_gate_mode_layout_titles() {
		return [
			'registration'  => __( 'Registration Access Layout', 'newspack-plugin' ),
			'custom_access' => __( 'Paid Access Layout', 'newspack-plugin' ),
		];
	}

	/**
	 * Get a unique title for a copy of a gate.
	 *
	 * Appends a translatable " copy" suffix, numbering it (" copy 2", " copy 3", …)
	 * until it no longer collides with an existing gate in the same bucket.
	 *
	 * @param int        $gate_id       Gate ID being duplicated.
	 * @param array|null $bucket_gates  Optional gates of the source's bucket, to save re-fetching them.
	 *
	 * @return string
	 */
	public static function get_duplicate_gate_title( $gate_id, $bucket_gates = null ) {
		// Deliberately not get_the_title(): the 'the_title' filters texturize the title and
		// prefix drafts/private posts, so the copy's stored title would not be the source's
		// title plus a suffix, and would not compare against the raw titles below.
		$source       = get_post( $gate_id );
		$source_title = $source ? $source->post_title : '';

		if ( null === $bucket_gates ) {
			$is_newsletter = (bool) get_post_meta( $gate_id, 'is_newsletter', true );
			$bucket_gates  = self::get_gates( self::GATE_CPT, null, $is_newsletter );
		}
		$taken_titles = wp_list_pluck( $bucket_gates, 'title' );

		/* translators: %s: title of the gate being duplicated. */
		$title = sprintf( __( '%s copy', 'newspack-plugin' ), $source_title );

		$copy_number = 1;
		while ( in_array( $title, $taken_titles, true ) ) {
			++$copy_number;
			/* translators: 1: title of the gate being duplicated. 2: number of this copy. */
			$title = sprintf( __( '%1$s copy %2$d', 'newspack-plugin' ), $source_title, $copy_number );
		}

		return $title;
	}

	/**
	 * Copy a gate layout post, with the presentation settings stored as its meta.
	 *
	 * Those settings ('style', 'visible_paragraphs', …) decide how much of a restricted
	 * article a reader sees, so a copy that dropped them would not just look different —
	 * it would reveal a different amount of the gated content.
	 *
	 * @param \WP_Post $source_layout The layout post to copy.
	 *
	 * @return int|\WP_Error The new layout post ID or error if not created.
	 */
	private static function duplicate_gate_layout( $source_layout ) {
		// Deliberately not create_gate_layout(): it substitutes the default gate content for an
		// empty layout, which would give the copy a member message a deliberately blank source
		// layout doesn't show.
		$new_layout_id = \wp_insert_post(
			[
				'post_title'   => $source_layout->post_title,
				'post_type'    => self::GATE_LAYOUT_CPT,
				'post_content' => $source_layout->post_content,
				'post_status'  => $source_layout->post_status,
			],
			true // Return WP_Error on failure.
		);
		if ( is_wp_error( $new_layout_id ) ) {
			return $new_layout_id;
		}

		foreach ( \get_post_meta( $source_layout->ID ) as $key => $values ) {
			if ( str_starts_with( $key, '_' ) ) {
				continue;
			}
			foreach ( $values as $value ) {
				\add_post_meta( $new_layout_id, $key, \maybe_unserialize( $value ) );
			}
		}

		return $new_layout_id;
	}

	/**
	 * Duplicate a gate.
	 *
	 * The copy is always created inactive, regardless of the site's default status for
	 * new gates: a copy of a live gate silently going live would change the site's
	 * access behavior.
	 *
	 * @param int $gate_id Gate ID to duplicate.
	 *
	 * @return int|\WP_Error The new gate ID, or error if the source is not a gate or the copy could not be created.
	 */
	public static function duplicate_gate( $gate_id ) {
		$source = get_post( $gate_id );
		if ( ! $source || self::GATE_CPT !== $source->post_type ) {
			return new \WP_Error( 'newspack_content_gate_not_found', __( 'Gate not found.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}
		if ( ! in_array( $source->post_status, self::get_post_statuses(), true ) ) {
			return new \WP_Error( 'newspack_content_gate_invalid_status', __( 'This gate cannot be duplicated.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}

		$is_newsletter = (bool) get_post_meta( $gate_id, 'is_newsletter', true );

		// Content gates and premium newsletter gates are prioritized in separate buckets, so
		// the copy goes after the last gate of its own. Derived from the highest priority in
		// use rather than the gate count, which would collide with an existing gate whenever
		// one has been deleted from the middle of the list.
		$bucket_gates = self::get_gates( self::GATE_CPT, null, $is_newsletter );
		$priority     = $bucket_gates ? max( wp_list_pluck( $bucket_gates, 'priority' ) ) + 1 : 0;

		$new_gate_id = \wp_insert_post(
			[
				'post_title'   => self::get_duplicate_gate_title( $gate_id, $bucket_gates ),
				'post_type'    => self::GATE_CPT,
				'post_status'  => 'draft',
				'post_content' => '',
			],
			true // Return WP_Error on failure.
		);
		if ( is_wp_error( $new_gate_id ) ) {
			// A failed insert is a genuine server error, so give it an explicit 500 status
			// (matching the controlled codes on the validation branches above) rather than
			// leaving the REST layer to fall back on its generic 500. The underlying error
			// is preserved so a maintainer can see why the insert failed.
			$new_gate_id->add_data( [ 'status' => 500 ] );
			return $new_gate_id;
		}

		$layout_titles = self::get_gate_mode_layout_titles();

		// Copy the settings generically, so gate settings added later are carried over without
		// a list to maintain here.
		foreach ( \get_post_meta( $gate_id ) as $key => $values ) {
			if ( 'gate_priority' === $key || str_starts_with( $key, '_' ) ) {
				continue;
			}
			foreach ( $values as $value ) {
				$value = \maybe_unserialize( $value );
				// The source's layout IDs must never be persisted on the copy, not even
				// briefly: while they are, deleting the copy would delete the layouts the
				// source is still serving to readers. The copy's own layouts are wired in
				// below.
				if ( isset( $layout_titles[ $key ] ) && is_array( $value ) ) {
					unset( $value['gate_layout_id'] );
				}
				\add_post_meta( $new_gate_id, $key, $value );
			}
		}
		\update_post_meta( $new_gate_id, 'gate_priority', $priority );

		// Deep-copy the layouts. Sharing layout posts between two gates would let
		// delete_gate_layouts() destroy the surviving gate's reader-facing content.
		foreach ( $layout_titles as $gate_mode => $default_layout_title ) {
			$source_settings  = \get_post_meta( $gate_id, $gate_mode, true );
			$source_layout_id = is_array( $source_settings ) && ! empty( $source_settings['gate_layout_id'] ) ? $source_settings['gate_layout_id'] : 0;
			$source_layout    = $source_layout_id ? get_post( $source_layout_id ) : null;

			if ( $source_layout && self::GATE_LAYOUT_CPT === $source_layout->post_type ) {
				$new_layout_id = self::duplicate_gate_layout( $source_layout );
			} else {
				// Stale or missing layout ID: create a fresh default layout, as create_gate() does.
				$new_layout_id = self::create_gate_layout(
					$default_layout_title,
					self::get_layout_default_content(
						$new_gate_id,
						$gate_mode,
						self::get_registration_settings( $new_gate_id ),
						self::get_custom_access_settings( $new_gate_id )
					)
				);
			}

			if ( is_wp_error( $new_layout_id ) ) {
				// Discard the half-built copy rather than leave it in the publisher's list.
				// Its own layouts, if any, go with it via delete_gate_layouts().
				\wp_delete_post( $new_gate_id, true );
				return $new_layout_id;
			}

			$settings                   = \get_post_meta( $new_gate_id, $gate_mode, true );
			$settings                   = is_array( $settings ) ? $settings : [];
			$settings['gate_layout_id'] = $new_layout_id;
			\update_post_meta( $new_gate_id, $gate_mode, $settings );
		}

		return $new_gate_id;
	}

	/**
	 * Delete gate layouts when a gate is permanently deleted.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 */
	public static function delete_gate_layouts( $post_id, $post ) {
		if ( self::GATE_CPT !== $post->post_type ) {
			return;
		}

		$gate = self::get_gate( $post_id );
		if ( is_wp_error( $gate ) ) {
			return;
		}

		// Delete registration layout if it exists.
		if ( ! empty( $gate['registration']['gate_layout_id'] ) ) {
			\wp_delete_post( $gate['registration']['gate_layout_id'], true );
		}

		// Delete custom access layout if it exists.
		if ( ! empty( $gate['custom_access']['gate_layout_id'] ) ) {
			\wp_delete_post( $gate['custom_access']['gate_layout_id'], true );
		}
	}

	/**
	 * Create a new gate layout post.
	 *
	 * @param string $title   Optional gate layout title. Defaults to 'Content Gate Layout'.
	 * @param string $content Optional post content. Defaults to a simple paragraph.
	 *
	 * @return int|\WP_Error The gate layout post ID or error if not created.
	 */
	public static function create_gate_layout( $title = '', $content = '' ) {
		if ( empty( $title ) ) {
			$title = __( 'Content Gate Layout', 'newspack-plugin' );
		}
		if ( empty( $content ) ) {
			$content = self::get_default_gate_content();
		}
		return \wp_insert_post(
			[
				'post_title'   => $title,
				'post_type'    => self::GATE_LAYOUT_CPT,
				'post_content' => $content,
				'post_status'  => 'publish',
			],
			true // Return WP_Error on failure.
		);
	}

	/**
	 * Get block pattern content by slug.
	 *
	 * @param string $pattern_slug The pattern slug (e.g., 'registration-wall').
	 * @param array  $pattern_context Optional context available to pattern files as $pattern_context.
	 *
	 * @return string The pattern content, or empty string if not found.
	 */
	private static function get_block_pattern_content( $pattern_slug, $pattern_context = [] ) {
		$patterns_dir = realpath( __DIR__ . '/block-patterns' );
		if ( ! $patterns_dir ) {
			return '';
		}

		$path = realpath( $patterns_dir . '/' . $pattern_slug . '.php' );

		// Ensure the resolved path is within the block-patterns directory to prevent directory traversal.
		if ( ! $path || strpos( $path, $patterns_dir . DIRECTORY_SEPARATOR ) !== 0 ) {
			return '';
		}

		ob_start();
		require $path;
		return Content_Gate\Block_Patterns::strip_pattern_whitespace( ob_get_clean() );
	}

	/**
	 * Get the block pattern content for a gate layout.
	 *
	 * @param int    $gate_id                Gate ID.
	 * @param string $gate_mode              Gate mode.
	 * @param array  $registration_settings  Registration settings.
	 * @param array  $custom_access_settings Custom access settings.
	 *
	 * @return string
	 */
	private static function get_layout_default_content( $gate_id, $gate_mode, $registration_settings = [], $custom_access_settings = [] ) {
		if ( empty( $registration_settings ) ) {
			$registration_settings = self::get_registration_settings( $gate_id );
		}
		if ( empty( $custom_access_settings ) ) {
			$custom_access_settings = self::get_custom_access_settings( $gate_id );
		}

		$pattern_slug = '';
		if ( 'registration' === $gate_mode ) {
			$pattern_slug = 'registration-wall';
			// Upgrade to the metering layout only when the paid tier actually grants free
			// views. A tier that is active but meters 0 views gates every reader on their
			// first view, so its layout must not advertise "free articles" it never
			// delivers (NPPD-2056).
			$custom_access_metering = Metering::resolve_path_settings( $custom_access_settings, true );
			$custom_access_meters   = $custom_access_metering['enabled'] && $custom_access_metering['count'] > 0;
			if ( $custom_access_meters ) {
				$pattern_slug = 'pay-wall-one-tier-metering';
			}
		} elseif ( 'custom_access' === $gate_mode ) {
			$pattern_slug = 'pay-wall-one-tier';
		}

		if ( empty( $pattern_slug ) ) {
			return '<p>' . esc_html( __( 'This article is only available to members.', 'newspack-plugin' ) ) . '</p>';
		}
		return self::get_block_pattern_content(
			$pattern_slug,
			[
				'registration_settings'  => $registration_settings,
				'custom_access_settings' => $custom_access_settings,
			]
		);
	}

	/**
	 * Get edit gate layout URL.
	 *
	 * @param int|false    $gate_id   Gate ID or false if not set.
	 * @param string|false $gate_mode Gate mode or false if not set.
	 *
	 * @return string Edit gate layout URL.
	 */
	public static function get_edit_gate_layout_url( $gate_id = false, $gate_mode = false ) {
		$action = 'newspack_edit_gate_layout';
		$url    = add_query_arg( '_wpnonce', \wp_create_nonce( $action ), \admin_url( 'admin.php?action=' . $action ) );
		if ( $gate_id ) {
			$url = add_query_arg( 'gate_id', $gate_id, $url );
		}
		if ( $gate_mode ) {
			$url = add_query_arg( 'gate_mode', $gate_mode, $url );
		}
		return \wp_make_link_relative( $url );
	}

	/**
	 * Handle edit gate layout.
	 */
	public static function handle_edit_gate_layout() {
		if ( ! isset( $_GET['action'] ) || 'newspack_edit_gate_layout' !== $_GET['action'] ) {
			return;
		}
		if ( ! current_user_can( Capabilities::MANAGE_ACCESS_CONTROL ) ) {
			return;
		}
		check_admin_referer( 'newspack_edit_gate_layout' );

		// Access Control admits roles that can't edit posts, such as a custom store
		// role. Refuse them before a layout is created that they couldn't open.
		$layout_post_type = get_post_type_object( self::GATE_LAYOUT_CPT );
		if ( ! $layout_post_type || ! current_user_can( $layout_post_type->cap->edit_others_posts ) ) {
			\wp_die( esc_html__( 'You are not allowed to edit gate layouts.', 'newspack-plugin' ), '', [ 'response' => 403 ] );
		}

		$gate_id = isset( $_GET['gate_id'] ) ? \absint( $_GET['gate_id'] ) : false;
		if ( ! $gate_id ) {
			\wp_die( esc_html( __( 'Gate ID is required.', 'newspack-plugin' ) ) );
		}

		$gate_mode = isset( $_GET['gate_mode'] ) ? \sanitize_text_field( $_GET['gate_mode'] ) : false;
		if ( ! $gate_mode ) {
			\wp_die( esc_html( __( 'Gate mode is required.', 'newspack-plugin' ) ) );
		}

		$gate = self::get_gate( $gate_id );
		if ( ! $gate ) {
			\wp_die( esc_html( __( 'Gate not found.', 'newspack-plugin' ) ) );
		}

		$gate_layout_id            = 0;
		$gate_layout_default_title = __( 'Content Gate Layout', 'newspack-plugin' );

		if ( 'registration' === $gate_mode ) {
			$gate_layout_id = $gate['registration']['gate_layout_id'];
			$gate_layout_default_title = __( 'Registration Access Layout', 'newspack-plugin' );
		} elseif ( 'custom_access' === $gate_mode ) {
			$gate_layout_id = $gate['custom_access']['gate_layout_id'];
			$gate_layout_default_title = __( 'Paid Access Layout', 'newspack-plugin' );
		} else {
			\wp_die( esc_html( __( 'Invalid gate mode.', 'newspack-plugin' ) ) );
		}

		$gate_layout = get_post( $gate_layout_id );
		if ( $gate_layout ) {
			if ( 'trash' === get_post_status( $gate_layout_id ) ) {
				\wp_untrash_post( $gate_layout_id );
			}
			\wp_safe_redirect( \get_edit_post_link( $gate_layout_id, 'edit' ) );
			exit;
		} else {
			// Use registration pattern for registration mode, default content for custom_access.
			$gate_layout_content = self::get_layout_default_content( $gate_id, $gate_mode, $gate['registration'], $gate['custom_access'] );
			$gate_layout_id      = self::create_gate_layout( $gate_layout_default_title, $gate_layout_content );
			if ( is_wp_error( $gate_layout_id ) ) {
				\wp_die( esc_html( $gate_layout_id->get_error_message() ) );
			}
			$gate[ $gate_mode ]['gate_layout_id'] = $gate_layout_id;
			self::update_gate_settings( $gate_id, $gate );
			\wp_safe_redirect( \get_edit_post_link( $gate_layout_id, 'edit' ) );
			exit;
		}
	}

	/**
	 * Get the post excerpt to be displayed in the gate.
	 *
	 * @param \WP_Post $post Post object.
	 *
	 * @return string Rendered excerpt HTML. Already through the `newspack_gate_content`
	 *                pipeline: callers must not apply that filter again, or blocks get
	 *                re-rendered and shortcodes re-expanded over the rendered output.
	 */
	public static function get_restricted_post_excerpt( $post ) {
		self::$is_gated = true;
		// Pass the ID explicitly rather than relying on get_gate_layout_id()'s
		// own is_singular() fallback to the queried object. Callers:
		// restrict_post() and wc_memberships_excerpt() both guard on
		// $post->ID === get_queried_object_id(), so for them this resolves to
		// the same ID either way. Metering::enqueue_scripts() carries no such
		// guard and keys its restriction check on $post->ID too, so passing
		// it here keeps the layout lookup consistent with that decision
		// instead of risking a mismatched fallback and an empty gate.
		return self::get_restricted_post_excerpt_for_gate( $post, self::get_gate_layout_id( $post->ID ) );
	}

	/**
	 * Resolve the summary shown for a restricted post on syndication surfaces —
	 * RSS feeds and the REST `excerpt` field: the author's own excerpt when the
	 * post has one, otherwise the constructed gate teaser.
	 *
	 * Deliberately distinct from get_restricted_post_excerpt_for_gate(), which
	 * builds the on-page reveal from the gate layout's visible-paragraph count. A
	 * summary surface answers "what is this post about", and an authored excerpt
	 * is the best answer — this is the WooCommerce Memberships "show excerpts"
	 * behaviour a migrated site expects. The on-page gate answers a different
	 * question ("how much of the body may an anonymous reader see") and keeps its
	 * configured paragraph reveal, so the two are not merged.
	 *
	 * @param \WP_Post    $post     Restricted post.
	 * @param string|null $fallback Teaser the caller already built, if any. Passing
	 *                              it avoids rendering the post body a second time.
	 * @return string Authored excerpt, or the gate teaser as a fallback.
	 */
	public static function get_withheld_summary( $post, $fallback = null ) {
		/**
		 * Filters whether a restricted post's authored excerpt is preferred over
		 * the constructed teaser on syndication surfaces (feeds, REST excerpt).
		 *
		 * The seam a future "show written excerpt in feeds" setting hooks into:
		 * returning false falls back to the paragraph teaser everywhere this
		 * resolves, restoring the pre-parity behaviour without touching call sites.
		 *
		 * @param bool     $prefer_written_excerpt Whether to prefer the authored excerpt.
		 * @param \WP_Post $post                   The restricted post.
		 */
		$prefer_written_excerpt = apply_filters( 'newspack_content_gate_prefer_written_excerpt', true, $post );

		if ( $prefer_written_excerpt && '' !== trim( (string) $post->post_excerpt ) ) {
			return $post->post_excerpt;
		}

		if ( null !== $fallback ) {
			return $fallback;
		}
		return self::get_restricted_post_excerpt_for_gate( $post, self::get_gate_layout_id( $post->ID ) );
	}

	/**
	 * Render the overlay gate.
	 */
	public static function render_overlay_gate() {
		if ( ! self::has_gate() ) {
			return;
		}
		if (
			/**
			 * Filters whether the overlay gate can be rendered.
			 *
			 * @param bool $can_render Whether the overlay gate can be rendered.
			 */
			! apply_filters( 'newspack_can_render_overlay_gate', true )
		) {
			return;
		}
		// Only render overlay gate for a restricted singular content.
		if ( ! is_singular() || ! self::is_post_restricted() ) {
			return;
		}
		// Bail if metering allows rendering the content.
		if ( ! Metering::is_frontend_metering() && Metering::is_logged_in_metering_allowed() ) {
			return;
		}
		$gate_layout_id = self::get_gate_layout_id();
		$style          = \get_post_meta( $gate_layout_id, 'style', true );
		if ( 'overlay' !== $style ) {
			return;
		}
		self::$is_gated = true;

		global $post;
		$_post = $post;
		$post  = \get_post( $gate_layout_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $post );
		self::render_overlay_gate_html( $gate_layout_id );
		self::$overlay_gate_output = true;

		self::mark_gate_as_rendered();
		wp_reset_postdata();
		$post = $_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * Register overlay gate hooks after the theme has been set up.
	 *
	 * Deferred to after_setup_theme so that wp_is_block_theme() can be called safely,
	 * after theme directories have been registered.
	 */
	public static function register_overlay_gate_hooks() {
		if ( self::is_block_theme() ) {
			add_filter( 'render_block', [ __CLASS__, 'inject_overlay_gate_after_post_content_block' ], 10, 2 );
		} else {
			add_action( 'get_footer', [ __CLASS__, 'render_overlay_gate' ], 1 );
		}
	}

	/**
	 * Inject overlay gate markup right after the post content block.
	 *
	 * Used for block themes where there aren't hooks to use in time to get do_blocks() to run.
	 *
	 * @param string $block_content Block content.
	 * @param array  $block         Parsed block.
	 *
	 * @return string
	 */
	public static function inject_overlay_gate_after_post_content_block( $block_content, $block ) {
		static $injected = false;

		// $injected prevents re-entry even if render_overlay_gate() bails early (e.g. gate style is not "overlay").
		// $overlay_gate_output is only set when HTML is actually rendered. Both guards are needed.
		if ( $injected || self::$overlay_gate_output || ! is_singular() ) {
			return $block_content;
		}

		if ( 'core/post-content' !== ( $block['blockName'] ?? '' ) ) {
			return $block_content;
		}

		$injected = true;
		ob_start();
		self::render_overlay_gate();
		return $block_content . ob_get_clean();
	}

	/**
	 * Disable popups (Campaigns) on a restricted post or a gated archive, except
	 * the ones set to show on gated views.
	 *
	 * @param bool       $disabled Whether popups are disabled.
	 * @param array|null $popup    The prompt being assessed, or null for the page as a whole.
	 *
	 * @return bool
	 */
	public static function disable_popups( $disabled, $popup = null ) {
		if ( ! empty( $popup['options']['show_on_gated_views'] ) ) {
			return $disabled;
		}
		if ( Content_Restriction_Control::get_archive_gate() ) {
			return true;
		}
		if (
			is_singular() &&
			self::has_gate() &&
			self::is_post_restricted() &&
			! Metering::is_metering()
		) {
			return true;
		}
		return $disabled;
	}

	/**
	 * Suppress 'article_view' reader activity on locked posts.
	 *
	 * @param array $activity Activity.
	 */
	public static function suppress_article_view_activity( $activity ) {
		if ( Metering::is_frontend_metering() || ( self::is_post_restricted() && ! Metering::is_logged_in_metering_allowed() ) ) {
			return false;
		}
		return $activity;
	}

	/**
	 * Get the metering settings an audience path starts from.
	 *
	 * Both audience paths and the layout-copy resolver fill missing values from this,
	 * so drift between copies would let a gate advertise an allowance it does not serve.
	 *
	 * @return array{enabled: bool, count: int, period: string, scope: string} Default metering settings.
	 */
	public static function get_default_metering_settings(): array {
		return [
			'enabled' => false,
			'count'   => 1,
			'period'  => 'month',
			'scope'   => Site_Meter::SCOPE_SITE,
		];
	}

	/**
	 * Get registration settings for a gate.
	 *
	 * @param int $gate_id Gate ID.
	 *
	 * @return array Registration settings.
	 */
	public static function get_registration_settings( $gate_id ) {
		$registration = \get_post_meta( $gate_id, 'registration', true );
		if ( empty( $registration ) ) {
			$registration = [];
		}

		$default_metering = self::get_default_metering_settings();

		return [
			'active'               => isset( $registration['active'] ) ? (bool) $registration['active'] : false,
			'metering'             => isset( $registration['metering'] ) && is_array( $registration['metering'] ) ? wp_parse_args( $registration['metering'], $default_metering ) : $default_metering,
			'require_verification' => isset( $registration['require_verification'] ) ? (bool) $registration['require_verification'] : false,
			'gate_layout_id'       => isset( $registration['gate_layout_id'] ) ? (int) $registration['gate_layout_id'] : 0,
			// Conditions that let a visitor count as registered without an account.
			// Only rules that can judge a signed-out visitor belong here; today that
			// is `institution`. See Content_Restriction_Control::is_post_restricted().
			'access_rules'         => Access_Rules::normalize_rules( isset( $registration['access_rules'] ) && is_array( $registration['access_rules'] ) ? $registration['access_rules'] : [] ),
		];
	}

	/**
	 * Whether the gate requires account verification.
	 *
	 * @param int $gate_id Optional gate ID. Default is the current gate.
	 *
	 * @return bool Whether the gate requires account verification.
	 */
	public static function requires_account_verification( $gate_id = null ) {
		if ( ! $gate_id ) {
			$gate_id = self::get_gate_post_id();
			if ( ! $gate_id ) {
				return false;
			}
		}
		$registration = self::get_registration_settings( $gate_id );
		return $registration['require_verification'];
	}

	/**
	 * Update registration settings for a gate.
	 *
	 * @param int   $gate_id  Gate ID.
	 * @param array $settings Registration settings.
	 *
	 * @return void
	 */
	public static function update_registration_settings( $gate_id, $settings ) {
		$registration = get_post_meta( $gate_id, 'registration', true );
		if ( $registration ) {
			if ( isset( $settings['metering'], $registration['metering'] ) && is_array( $settings['metering'] ) && is_array( $registration['metering'] ) ) {
				$settings['metering'] = wp_parse_args( $settings['metering'], $registration['metering'] );
			}
			$settings = wp_parse_args( $settings, $registration );
		}
		\update_post_meta( $gate_id, 'registration', $settings );
	}

	/**
	 * Get custom access settings for a gate.
	 *
	 * @param int $gate_id Gate ID.
	 *
	 * @return array Custom access settings.
	 */
	public static function get_custom_access_settings( $gate_id ) {
		$custom_access = \get_post_meta( $gate_id, 'custom_access', true );
		if ( empty( $custom_access ) ) {
			$custom_access = [];
		}

		$access_rules = isset( $custom_access['access_rules'] ) ? $custom_access['access_rules'] : [];

		// Normalize legacy flat rules to grouped format.
		$access_rules = Access_Rules::normalize_rules( $access_rules );

		$default_metering = self::get_default_metering_settings();

		return [
			'active'                 => isset( $custom_access['active'] ) ? (bool) $custom_access['active'] : false,
			'metering'               => isset( $custom_access['metering'] ) && is_array( $custom_access['metering'] ) ? wp_parse_args( $custom_access['metering'], $default_metering ) : $default_metering,
			'access_rules'           => $access_rules,
			'gate_layout_id'         => isset( $custom_access['gate_layout_id'] ) ? (int) $custom_access['gate_layout_id'] : 0,
			// Defaults to ON so gates saved before the setting existed keep granting
			// access to readers whose subscription is in payment recovery.
			'payment_recovery_grace' => isset( $custom_access['payment_recovery_grace'] ) ? (bool) $custom_access['payment_recovery_grace'] : true,
		];
	}

	/**
	 * Update custom access settings for a gate.
	 *
	 * @param int   $gate_id  Gate ID.
	 * @param array $settings Custom access settings.
	 *
	 * @return void
	 */
	public static function update_custom_access_settings( $gate_id, $settings ) {
		$custom_access = get_post_meta( $gate_id, 'custom_access', true );
		if ( $custom_access ) {
			if ( isset( $settings['metering'], $custom_access['metering'] ) && is_array( $settings['metering'] ) && is_array( $custom_access['metering'] ) ) {
				$settings['metering'] = wp_parse_args( $settings['metering'], $custom_access['metering'] );
			}
			$settings = wp_parse_args( $settings, $custom_access );
		}
		\update_post_meta( $gate_id, 'custom_access', $settings );
	}

	/**
	 * Get the list settings of a premium newsletter gate.
	 *
	 * A gate saved before these settings existed has neither stored, and reads as
	 * following the site's sign-up setting with its lists shown, which is how it
	 * behaved then. A stored value outside the known modes reads the same way.
	 *
	 * @param int $id Gate ID.
	 *
	 * @return array {
	 *     @type string $auto_signup Whether readers are signed up automatically: one of
	 *                               self::AUTO_SIGNUP_MODES.
	 *     @type bool   $hide_lists  Whether the gate's lists are hidden from readers.
	 * }
	 */
	public static function get_newsletter_gate_settings( $id ) {
		$auto_signup = get_post_meta( $id, 'auto_signup', true );

		return [
			'auto_signup' => in_array( $auto_signup, self::AUTO_SIGNUP_MODES, true ) ? $auto_signup : 'default',
			'hide_lists'  => (bool) get_post_meta( $id, 'hide_lists', true ),
		];
	}

	/**
	 * Update the list settings of a premium newsletter gate.
	 *
	 * Only premium newsletter gates carry these settings, so a content gate is left
	 * untouched even when its payload names them. Like the other gate settings, a
	 * key the payload leaves out keeps its stored value, and an `auto_signup` outside
	 * self::AUTO_SIGNUP_MODES is ignored rather than stored, so a bad payload cannot
	 * leave the gate in a mode nothing reads.
	 *
	 * @param int   $id       Gate ID.
	 * @param array $settings Gate settings; only `auto_signup` and `hide_lists` are read.
	 *
	 * @return void
	 */
	public static function update_newsletter_gate_settings( $id, $settings ) {
		if ( ! get_post_meta( $id, 'is_newsletter', true ) ) {
			return;
		}

		if ( isset( $settings['auto_signup'] ) && in_array( $settings['auto_signup'], self::AUTO_SIGNUP_MODES, true ) ) {
			\update_post_meta( $id, 'auto_signup', $settings['auto_signup'] );
		}

		if ( isset( $settings['hide_lists'] ) ) {
			\update_post_meta( $id, 'hide_lists', (bool) $settings['hide_lists'] );
		}
	}

	/**
	 * Get gate.
	 *
	 * @param int $id Gate ID.
	 *
	 * @return array|\WP_Error The gate or error if not found.
	 */
	public static function get_gate( $id ) {
		$post = get_post( $id );
		if ( ! $post ) {
			return new \WP_Error( 'newspack_content_gate_not_found', __( 'Gate not found.', 'newspack-plugin' ) );
		}

		$gate = [
			'id'                  => $post->ID,
			'status'              => $post->post_status,
			'title'               => $post->post_title,
			'priority'            => (int) get_post_meta( $post->ID, 'gate_priority', true ),
			'content_rules'       => Content_Rules::get_gate_content_rules( $post->ID ),
			'content_rules_match' => Content_Rules::get_gate_content_rules_match( $post->ID ),
			'archive_rules'       => Content_Rules::get_gate_archive_rules( $post->ID ),
			'registration'        => self::get_registration_settings( $post->ID ),
			'custom_access'       => self::get_custom_access_settings( $post->ID ),
		];

		// The list settings mean nothing on a content gate, so they are left off its payload.
		if ( get_post_meta( $post->ID, 'is_newsletter', true ) ) {
			$gate = array_merge( $gate, self::get_newsletter_gate_settings( $post->ID ) );
		}

		return $gate;
	}

	/**
	 * Update single gate setting
	 *
	 * @param int    $id    Gate ID.
	 * @param string $key   Gate setting key.
	 * @param mixed  $value Gate setting value.
	 *
	 * @return array|\WP_Error
	 */
	public static function update_gate_setting( $id, $key, $value ) {
		$post = get_post( $id );
		if ( ! $post ) {
			return new \WP_Error( 'newspack_content_gate_not_found', __( 'Gate not found.', 'newspack-plugin' ) );
		}

		$update = [];

		if ( 'title' === $key ) {
			$update['post_title'] = $value;
		} elseif ( 'description' === $key ) {
			$update['post_excerpt'] = $value;
		} elseif ( 'gate_priority' === $key ) {
			$update['meta_input'] = [
				'gate_priority' => (int) $value,
			];
		} elseif ( 'content_rules' === $key ) {
			Content_Rules::update_gate_content_rules( $id, $value );
			return self::get_gate( $id );
		} elseif ( 'content_rules_match' === $key ) {
			Content_Rules::update_gate_content_rules_match( $id, $value );
			return self::get_gate( $id );
		} elseif ( 'registration' === $key ) {
			self::update_registration_settings( $id, $value );
			return self::get_gate( $id );
		} elseif ( 'custom_access' === $key ) {
			self::update_custom_access_settings( $id, $value );
			return self::get_gate( $id );
		} else {
			return new \WP_Error( 'newspack_content_gate_invalid_key', __( 'Invalid gate setting key.', 'newspack-plugin' ) );
		}

		// Update title and description.
		wp_update_post(
			array_merge(
				[
					'ID' => $id,
				],
				$update
			)
		);

		return self::get_gate( $id );
	}

	/**
	 * Update gate settings
	 *
	 * @param int   $id   Gate ID.
	 * @param array $gate Gate settings.
	 *
	 * @return array|\WP_Error
	 */
	public static function update_gate_settings( $id, $gate ) {
		$post = get_post( $id );
		if ( ! $post ) {
			return new \WP_Error( 'newspack_content_gate_not_found', __( 'Gate not found.', 'newspack-plugin' ) );
		}

		// Update title, priority, and status.
		$update_args = [
			'ID'          => $id,
			'post_status' => isset( $gate['status'] ) ? $gate['status'] : $post->post_status,
		];
		if ( isset( $gate['title'] ) ) {
			$update_args['post_title'] = $gate['title'];
		}
		if ( isset( $gate['priority'] ) ) {
			$update_args['meta_input'] = [
				'gate_priority' => $gate['priority'],
			];
		}
		wp_update_post( $update_args );

		// Update content rules.
		if ( isset( $gate['content_rules'] ) ) {
			Content_Rules::update_gate_content_rules( $id, $gate['content_rules'] );
		}

		// Update archive rules.
		if ( isset( $gate['archive_rules'] ) ) {
			Content_Rules::update_gate_archive_rules( $id, $gate['archive_rules'] );
		}

		// Update rule-combination mode.
		if ( isset( $gate['content_rules_match'] ) ) {
			Content_Rules::update_gate_content_rules_match( $id, $gate['content_rules_match'] );
		}

		// Update registration settings.
		if ( isset( $gate['registration'] ) ) {
			self::update_registration_settings( $id, $gate['registration'] );
		}

		// Update custom access settings.
		if ( isset( $gate['custom_access'] ) ) {
			self::update_custom_access_settings( $id, $gate['custom_access'] );
		}

		// Update the premium newsletter list settings.
		self::update_newsletter_gate_settings( $id, $gate );

		return self::get_gate( $id );
	}

	/**
	 * Get the valid gate post statuses.
	 *
	 * @return array
	 */
	public static function get_post_statuses() {
		/**
		 * Filters the valid post statuses for content gates.
		 *
		 * @param array $valid_post_statuses Valid gate post statuses.
		 */
		return apply_filters( 'newspack_content_gate_valid_post_statuses', self::$valid_gate_post_statuses );
	}

	/**
	 * Option name storing the default status applied to newly created gates.
	 */
	const DEFAULT_STATUS_OPTION = 'newspack_content_gate_default_status';

	/**
	 * Get the default status ('publish' or 'draft') for newly created gates.
	 *
	 * Defaults to 'draft' (inactive) so new gates are set up before going live.
	 * Only affects gates created going forward; existing gates keep their own
	 * status. Publishers can change this default in the Access control preferences.
	 *
	 * @return string
	 */
	public static function get_default_new_gate_status() {
		$value = get_option( self::DEFAULT_STATUS_OPTION, 'draft' );
		return in_array( $value, [ 'publish', 'draft' ], true ) ? $value : 'draft';
	}

	/**
	 * Set the default status for newly created gates.
	 *
	 * @param string $status Either 'publish' or 'draft'.
	 *
	 * @return string The stored status.
	 */
	public static function set_default_new_gate_status( $status ) {
		$status = in_array( $status, [ 'publish', 'draft' ], true ) ? $status : 'draft';
		update_option( self::DEFAULT_STATUS_OPTION, $status, false );
		return $status;
	}

	/**
	 * Fill in the site-wide default status on a new-gate payload when none was provided.
	 *
	 * For REST create endpoints only. Direct PHP callers of create_gate() (e.g. the
	 * WooCommerce Memberships auto-gate creators) rely on its 'publish' fallback,
	 * which must not be routed through this option.
	 *
	 * @param array $gate Gate payload.
	 *
	 * @return array The gate payload with a status.
	 */
	public static function with_default_new_gate_status( $gate ) {
		if ( is_array( $gate ) && ! isset( $gate['status'] ) ) {
			$gate['status'] = self::get_default_new_gate_status();
		}
		return $gate;
	}

	/**
	 * User meta key for the pre-save checklist preference.
	 */
	const PRESAVE_CHECKS_META_KEY = 'np_gate_presave_checks';

	/**
	 * Whether the current user should see the gate pre-save checklist panel.
	 *
	 * Defaults to enabled (true) when the user has never set the preference.
	 *
	 * @return bool
	 */
	public static function get_presave_checks_enabled() {
		$value = get_user_meta( get_current_user_id(), self::PRESAVE_CHECKS_META_KEY, true );
		return '' === $value ? true : '1' === $value;
	}

	/**
	 * Set the pre-save checklist preference for the current user.
	 *
	 * @param bool $enabled Whether the pre-save checklist is enabled.
	 *
	 * @return void
	 */
	public static function set_presave_checks_enabled( $enabled ) {
		update_user_meta( get_current_user_id(), self::PRESAVE_CHECKS_META_KEY, $enabled ? '1' : '0' );
	}

	/**
	 * Get all gates.
	 *
	 * @param string          $post_type Post type.
	 * @param string|string[] $post_status Post status or array of statuses to fetch.
	 * @param bool            $is_newsletter Whether to fetch premium newsletter gates.
	 *
	 * @return array Array of content gates.
	 */
	public static function get_gates( $post_type = self::GATE_CPT, $post_status = null, $is_newsletter = false ) {
		$is_cacheable = self::is_gates_cache_enabled();
		// Keyed by blog as well as by arguments: the cache is a plain static, so it
		// would otherwise outlive a switch_to_blog() and hand one site another
		// site's gates.
		$cache_key = wp_json_encode( [ get_current_blog_id(), $post_type, $post_status, $is_newsletter ] );
		if ( $is_cacheable && isset( self::$gates_cache[ $cache_key ] ) ) {
			return self::$gates_cache[ $cache_key ];
		}
		$posts = get_posts(
			[
				'post_type'      => $post_type,
				'post_status'    => $post_status ? $post_status : self::get_post_statuses(),
				'posts_per_page' => -1, // phpcs:ignore WordPressVIPMinimum.Performance.NoPaging -- Content-gate CPT; config-scale.
				'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'     => 'is_newsletter',
						'compare' => $is_newsletter ? 'EXISTS' : 'NOT EXISTS',
					],
				],
			]
		);
		$gates = array_map( [ __CLASS__, 'get_gate' ], wp_list_pluck( $posts, 'ID' ) );
		if ( $post_type === self::GATE_CPT ) {
			// The first gate matching a post decides access to it, so the order has
			// to be total. Equal priorities (a partial priority save, a direct meta
			// write) fall back to the older gate, matching where new gates go: after
			// every existing one. Left to the query's own order, a tie would go to
			// the newest gate.
			usort(
				$gates,
				function( $a, $b ) {
					return [ $a['priority'], $a['id'] ] <=> [ $b['priority'], $b['id'] ];
				}
			);
		}
		if ( $is_cacheable ) {
			self::$gates_cache[ $cache_key ] = $gates;
		}
		return $gates;
	}

	/**
	 * Whether get_gates() may serve from (and populate) its cache.
	 *
	 * Off by default under PHPUnit: tests are rolled back at the database level,
	 * which fires none of the write hooks the cache is invalidated by, so a gate
	 * created in one test would still be "visible" in the next.
	 *
	 * @return bool
	 */
	private static function is_gates_cache_enabled(): bool {
		if ( null === self::$gates_cache_enabled ) {
			self::$gates_cache_enabled = ! defined( 'IS_TEST_ENV' ) || ! IS_TEST_ENV;
		}
		return self::$gates_cache_enabled;
	}

	/**
	 * Turn the get_gates() cache on or off for the rest of the request.
	 *
	 * Exists so the cache is not merely untested under PHPUnit but untestable:
	 * with the test-env default (off) hard-coded into get_gates(), neither the
	 * cache read, the cache write nor any of the five invalidation hooks could be
	 * exercised at all. A test that covers them turns the cache on for its own
	 * duration and calls this with no argument to restore the default.
	 *
	 * @param bool|null $enabled True/false to force, null to restore the default.
	 */
	public static function set_gates_cache_enabled( ?bool $enabled = null ) {
		self::$gates_cache_enabled = $enabled;
		self::flush_gates_cache();
	}

	/**
	 * Flush the get_gates() cache.
	 *
	 * Hooked to every post and post-meta write rather than only to gate-CPT
	 * writes: gate settings are persisted with bare update_post_meta() calls, and
	 * the hooks that carry a post ID would each need a get_post_type() lookup to
	 * tell a gate write from any other. Flushing unconditionally is cheaper than
	 * that check and can only cost a re-query on requests that write posts.
	 */
	public static function flush_gates_cache() {
		self::$gates_cache = [];
	}

	/**
	 * Get the markup of a button that opens the modal checkout for a product.
	 *
	 * Enqueues what the modal checkout needs. Returns an empty string when the
	 * modal checkout or WooCommerce is unavailable.
	 *
	 * @param \WC_Product|null $product Product to check out.
	 * @param string           $label   Button label, as plain text.
	 * @param string           $classes Button classes.
	 * @param string           $icon    Optional icon markup to place after the label's last word.
	 *
	 * @return string
	 */
	public static function get_modal_checkout_button( ?\WC_Product $product, string $label, string $classes, string $icon = '' ): string {
		if ( ! $product || ! class_exists( 'Newspack_Blocks' ) || ! class_exists( 'Newspack_Blocks\Modal_Checkout' ) || ! class_exists( 'Newspack_Blocks\Modal_Checkout\Checkout_Data' ) ) {
			return '';
		}
		\Newspack_Blocks\Modal_Checkout::enqueue_modal( $product->get_id() );
		\Newspack_Blocks::enqueue_view_assets( 'checkout-button', 'defer' );
		return self::render_modal_checkout_button( $product->get_id(), (array) \Newspack_Blocks\Modal_Checkout\Checkout_Data::get_checkout_data( $product ), $label, $classes, $icon );
	}

	/**
	 * Render the form that the modal checkout script (`src/modal-checkout/modal.js`) opens in a modal.
	 *
	 * @param int    $product_id    Product ID.
	 * @param array  $checkout_data Checkout data from `Checkout_Data::get_checkout_data()`.
	 * @param string $label         Button label, as plain text.
	 * @param string $classes       Button classes.
	 * @param string $icon          Optional icon markup to place after the label's last word.
	 *
	 * @return string
	 */
	public static function render_modal_checkout_button( int $product_id, array $checkout_data, string $label, string $classes, string $icon = '' ): string {
		ob_start();
		?>
		<div class="wp-block-newspack-blocks-checkout-button">
			<form data-checkout="<?php echo esc_attr( wp_json_encode( $checkout_data ) ); ?>" target="newspack_modal_checkout_iframe">
				<input type="hidden" name="newspack_checkout" value="1" />
				<input type="hidden" name="modal_checkout" value="1" />
				<input type="hidden" name="product_id" value="<?php echo esc_attr( $product_id ); ?>" />
				<button type="submit" class="<?php echo esc_attr( $classes ); ?>"><?php echo self::get_label_with_icon( $label, $icon ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></button>
			</form>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Escape a label and, when there is an icon, wrap the last word with it so a
	 * wrapping label never leaves the icon alone on a line.
	 *
	 * @param string $label Label, as plain text.
	 * @param string $icon  Icon markup, or empty for none.
	 *
	 * @return string
	 */
	public static function get_label_with_icon( string $label, string $icon = '' ): string {
		if ( '' === $icon ) {
			return esc_html( $label );
		}
		$words = preg_split( '/\s+/u', trim( $label ) );
		$last  = array_pop( $words );
		return ( $words ? esc_html( implode( ' ', $words ) ) . ' ' : '' ) . '<span>' . esc_html( (string) $last ) . wp_kses( $icon, Newspack_UI_Icons::sanitize_svgs() ) . '</span>';
	}

	/**
	 * Get an array of tier-eligible subscription product options, formatted for select controls.
	 *
	 * @return array Array of subscription product options.
	 *              [
	 *                  'label' => Product Name,
	 *                  'value' => product_id,
	 *              ]
	 */
	public static function get_purchasable_product_options() {
		return array_map(
			function( $product ) {
				return [
					'label' => $product->get_name(),
					'value' => (int) $product->get_id(),
				];
			},
			Subscriptions_Tiers::get_tier_eligible_products( [ 'grouped','subscription', 'variable-subscription' ] )
		);
	}
}
Content_Gate::init();
