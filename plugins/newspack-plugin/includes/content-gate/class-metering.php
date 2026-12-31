<?php
/**
 * WooCommerce Content Gate Metering.
 *
 * @package Newspack
 */

namespace Newspack;

/**
 * WooCommerce Content Gate Metering class.
 */
class Metering {

	const METERING_META_KEY = 'np_content_metering';

	/**
	 * ID of the element the allowance is printed into. A DOM contract: the frontend
	 * reads the payload from it (`src/content-gate/utils/metering-settings.js`), and
	 * a site's optimizer allowlist may name it, so renaming it breaks both.
	 */
	const SETTINGS_ELEMENT_ID = 'newspack-content-gate-metering-settings';

	/**
	 * Attribute for gated markup a template prints outside `.entry-content`. The meter
	 * removes every element carrying it when it locks the page. Keep in step with
	 * `src/content-gate/metering.ts`.
	 */
	const METERED_CONTENT_ATTRIBUTE = 'data-newspack-metered-content';

	/**
	 * Article view activity to be handled by frontend metering.
	 *
	 * @var array|null
	 */
	private static $article_view = null;

	/**
	 * Cache of the user's metering status for posts.
	 *
	 * @var boolean[] Map of post IDs to booleans.
	 */
	private static $logged_in_metering_cache = [];

	/**
	 * Nesting depth of get_metered_excerpt().
	 *
	 * @var int
	 */
	private static $excerpt_build_depth = 0;

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_filter( 'newspack_content_gate_restrict_post', [ __CLASS__, 'restrict_post' ], 10, 2 );
		add_action( 'enqueue_block_editor_assets', [ __CLASS__, 'enqueue_block_editor_assets' ], 11 ); // Render after gate layout editor.
		add_action( 'init', [ __CLASS__, 'register_meta' ] );
		add_action( 'wp_footer', [ __CLASS__, 'enqueue_scripts' ] );
		add_action( 'wp_footer', [ __CLASS__, 'render_frontend_metering_gate' ] );
		add_filter( 'newspack_reader_activity_article_view', [ __CLASS__, 'get_article_view' ], 20 );
	}

	/**
	 * Whether to restrict the post.
	 *
	 * A metered view spends the reader's allowance on the article they opened, so
	 * it unlocks that article and nothing else. Every other restricted post that
	 * shares the page — a Query Loop, a listing block — is asked about by ID and
	 * stays restricted. Without the queried-object test the whole page would open
	 * on one metered read, since the predicates below answer for whichever post
	 * the loop has set up rather than for the one being asked about.
	 *
	 * @param bool     $restrict Whether to restrict the post.
	 * @param int|null $post_id  Post being asked about. Null when the caller has
	 *                           no post in hand, which keeps the current post's
	 *                           allowance as the answer.
	 *
	 * @return bool
	 */
	public static function restrict_post( $restrict, $post_id = null ) {
		// is_singular() first: on an archive get_queried_object_id() answers with a
		// term ID, and on an author archive a user ID. Those sequences are
		// independent of post IDs, so a bare comparison treats a listed post whose ID
		// happens to match the queried term as the article being read — and unlocks
		// its paid body in the listing.
		if ( null !== $post_id && ( ! is_singular() || (int) $post_id !== (int) get_queried_object_id() ) ) {
			return $restrict;
		}
		if ( $restrict && self::is_metering( $post_id ) ) {
			return false;
		}
		return $restrict;
	}

	/**
	 * Block editor assets for metering settings.
	 */
	public static function enqueue_block_editor_assets() {
		if ( ! in_array( get_post_type(), Content_Gate::get_gate_post_types(), true ) ) {
			return;
		}
		$asset = require dirname( NEWSPACK_PLUGIN_FILE ) . '/dist/content-gate-editor-metering.asset.php';
		wp_enqueue_script( 'newspack-content-gate-editor-metering', Newspack::plugin_url() . '/dist/content-gate-editor-metering.js', $asset['dependencies'], $asset['version'], true );
	}

	/**
	 * Render the frontend metering gate.
	 */
	public static function render_frontend_metering_gate() {
		if ( ! \is_singular() || ! Content_Gate::is_post_restricted() || ! self::is_frontend_metering() ) {
			return;
		}
		Content_Gate::mark_gate_as_rendered();
		echo '<div style="display:none">' . Content_Gate::get_inline_gate_html() . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Register gate meta.
	 */
	public static function register_meta() {
		$meta = [
			'metering'                  => [
				'type'    => 'boolean',
				'default' => false,
			],
			'metering_anonymous_count'  => [
				'type'    => 'integer',
				'default' => 0,
			],
			'metering_registered_count' => [
				'type'    => 'integer',
				'default' => 0,
			],
			'metering_period'           => [
				'type'    => 'string',
				'default' => 'week',
			],
		];
		foreach ( Content_Gate::get_gate_post_types() as $cpt ) {
			foreach ( $meta as $key => $config ) {
				\register_meta(
					'post',
					$key,
					[
						'object_subtype' => $cpt,
						'show_in_rest'   => true,
						'type'           => $config['type'],
						'default'        => $config['default'],
						'single'         => true,
					]
				);
			}
		}
	}

	/**
	 * Get metering settings for a gate.
	 *
	 * @param int $gate_id Gate ID.
	 *
	 * @return array Metering settings.
	 */
	public static function get_metering_settings( $gate_id ) {
		$anonymous_settings  = self::get_anonymous_settings( $gate_id );
		$registered_settings = self::get_registered_settings( $gate_id );
		return [
			'enabled'           => $anonymous_settings['enabled'] || $registered_settings['enabled'],
			'period'            => $anonymous_settings['period'], // Legacy property, equivalent to anonymous_period.
			'anonymous_count'   => $anonymous_settings['count'],
			'anonymous_period'  => $anonymous_settings['period'],
			'registered_count'  => $registered_settings['count'],
			'registered_period' => $registered_settings['period'],
		];
	}

	/**
	 * Get legacy metering settings for a gate.
	 *
	 * @param int $gate_id Gate ID.
	 *
	 * @return array Metering settings.
	 */
	protected static function get_legacy_metering_settings( $gate_id ) {
		return [
			'enabled'          => (bool) \get_post_meta( $gate_id, 'metering', true ),
			'anonymous_count'  => absint( \get_post_meta( $gate_id, 'metering_anonymous_count', true ) ),
			'registered_count' => absint( \get_post_meta( $gate_id, 'metering_registered_count', true ) ),
			'period'           => \get_post_meta( $gate_id, 'metering_period', true ),
		];
	}

	/**
	 * Get anonymous metering settings for a gate.
	 *
	 * @param int $gate_id Gate ID.
	 *
	 * @return array Anonymous metering settings.
	 */
	public static function get_anonymous_settings( $gate_id ) {
		if ( Memberships::is_active() ) {
			// Fetch from legacy metering settings.
			$metering = self::get_legacy_metering_settings( $gate_id );
			return [
				'enabled' => $metering['enabled'],
				'count'   => $metering['anonymous_count'],
				'period'  => $metering['period'],
			];
		}

		$registration = Content_Gate::get_registration_settings( $gate_id );
		return self::resolve_settings( $registration['active'], $registration['metering'], Site_Meter::AUDIENCE_ANONYMOUS );
	}

	/**
	 * Resolve an audience path's metering settings from an in-memory settings array.
	 *
	 * Gate layouts are generated from the settings being saved, before those settings
	 * reach the database, so the gate ID cannot be used to read them back. The layout
	 * copy still has to quote the allowance the reader will actually get, which is the
	 * shared one unless the path opted out.
	 *
	 * Access Control gates only. Every sibling resolver short-circuits to the legacy
	 * `metering` meta while Woo Memberships is active; this one takes a settings array
	 * rather than a gate, so it has no legacy meta to read and must not be used to
	 * describe a Memberships gate.
	 *
	 * @param array $path_settings One audience path's settings, as stored on the gate.
	 * @param bool  $is_logged_in  Whether to evaluate for a logged-in reader.
	 *
	 * @return array{enabled: bool, count: int, period: string} Metering settings.
	 */
	public static function resolve_path_settings( array $path_settings, bool $is_logged_in ): array {
		$metering = \wp_parse_args(
			$path_settings['metering'] ?? [],
			Content_Gate::get_default_metering_settings()
		);
		return self::resolve_settings(
			! empty( $path_settings['active'] ),
			$metering,
			Site_Meter::audience_for_reader( $is_logged_in )
		);
	}

	/**
	 * Resolve one audience path's metering settings against its scope.
	 *
	 * Enablement always comes from the gate, so a hard wall and a metered gate can
	 * coexist against the same pool. The allowance comes from the site meter unless
	 * the path opts out.
	 *
	 * Gates saved before the scope setting existed read as shared, so until adoption
	 * has seeded the site meter the shared allowance is still only its defaults. Serving
	 * those would change a publisher's configured allowance the moment the plugin
	 * updates, so the gate's own values stand until the seed is written.
	 *
	 * @param bool   $active   Whether the audience path is active on the gate.
	 * @param array  $metering The path's stored metering settings.
	 * @param string $audience Whose site meter allowance governs this reader, one of Site_Meter::AUDIENCES.
	 *
	 * @return array{enabled: bool, count: int, period: string} Metering settings.
	 */
	private static function resolve_settings( bool $active, array $metering, string $audience ): array {
		if ( ! $active ) {
			return [
				'enabled' => false,
				'count'   => 0,
				'period'  => 'month',
			];
		}
		// Callers read `count` to decide what a reader still gets, so a path that does not
		// meter reports no allowance rather than a stale or shared one.
		$enabled = (bool) $metering['enabled'];
		if ( Site_Meter::SCOPE_SITE === Site_Meter::sanitize_scope( $metering['scope'] ?? null ) && Site_Meter::has_adopted() ) {
			$site = Site_Meter::get_settings();
			return [
				'enabled' => $enabled,
				'count'   => $enabled ? absint( $site[ "{$audience}_count" ] ) : 0,
				'period'  => $site[ "{$audience}_period" ],
			];
		}
		return [
			'enabled' => $enabled,
			'count'   => $enabled ? absint( $metering['count'] ) : 0,
			'period'  => $metering['period'],
		];
	}

	/**
	 * Get registered metering settings for a gate.
	 *
	 * @param int $gate_id Gate ID.
	 *
	 * @return array Registered metering settings.
	 */
	public static function get_registered_settings( $gate_id ) {
		if ( Memberships::is_active() ) {
			// Fetch from legacy metering settings.
			$metering = self::get_legacy_metering_settings( $gate_id );
			return [
				'enabled' => $metering['enabled'],
				'count'   => $metering['registered_count'],
				'period'  => $metering['period'],
			];
		}

		$custom_access = Content_Gate::get_custom_access_settings( $gate_id );
		return self::resolve_settings( $custom_access['active'], $custom_access['metering'], Site_Meter::AUDIENCE_REGISTERED );
	}

	/**
	 * Get the counter key for the reader the given settings govern.
	 *
	 * A shared scope collapses every sharing gate onto one counter key, so the
	 * allowance, and the countdown that reports it, hold across the whole site.
	 *
	 * The shared key starts empty. Per-gate counters are not merged into it — a
	 * union of the posts already read can exceed the shared count and lock a reader
	 * out mid-period — so on the day adoption completes, every reader starts the
	 * shared counter with a full allowance, whatever they had spent under the
	 * per-gate keys. Pages cached before the switch still localize the old key, so
	 * a page-cache purge belongs in the same deploy.
	 *
	 * Legacy Woo Memberships gates keep their per-gate key: they predate the scope
	 * setting and read both meters from the shared `metering` meta.
	 *
	 * Gates keep their own counter until adoption has seeded the shared allowance, for
	 * the same reason they keep their own count: sharing one counter while the gates
	 * still grant different allowances lets one gate's views exhaust another's.
	 *
	 * Only the shared key carries a blog ID on multisite. The gate ID does not, and
	 * deliberately: post IDs are per-site, so gate 412 on two sites of a network share
	 * one `np_content_metering_412` row, but that key is what per-gate counters have
	 * always been written under. Qualifying it now would abandon every reader's live
	 * counter mid-period, gating readers who had views left. The shared key is new, so
	 * it can be network-safe from the start without costing anyone their allowance.
	 *
	 * `$gate_id` is deliberately untyped. It arrives from `Content_Gate::get_gate_post_id()`,
	 * which returns `false` when no gate applies and is itself filterable, so a declared
	 * `int` would turn a third party returning null into a fatal on a gated article. The
	 * falsy guard below is the contract instead.
	 *
	 * @param int|false $gate_id      Gate ID, or false when no gate applies.
	 * @param bool      $is_logged_in Whether to evaluate for a logged-in reader.
	 *
	 * @return string Counter key: the shared key, or the gate ID.
	 */
	public static function get_meter_key( $gate_id, bool $is_logged_in ): string {
		// Falling through would hand back the shared key and report another gate's views.
		// '0' rather than a cast, so PHP and the frontend name the same empty counter.
		if ( ! $gate_id ) {
			return '0';
		}
		if ( Memberships::is_active() ) {
			return (string) $gate_id;
		}
		$settings = self::is_gated_by_registration( $gate_id, $is_logged_in )
			? Content_Gate::get_registration_settings( $gate_id )
			: Content_Gate::get_custom_access_settings( $gate_id );
		$scope = Site_Meter::sanitize_scope( $settings['metering']['scope'] ?? null );
		if ( Site_Meter::SCOPE_SITE === $scope && Site_Meter::has_adopted() ) {
			return Site_Meter::get_shared_meter_key();
		}
		return (string) $gate_id;
	}

	/**
	 * Whether the registration wall is the rule that gates the current reader.
	 *
	 * Follows the same registration-vs-`custom_access` split as the gate-layout
	 * selection in `Content_Restriction_Control::is_post_restricted()`, which restricts
	 * with the registration layout - and skips the `custom_access` rules entirely - for
	 * both anonymous visitors and signed-in readers who have not verified their email on
	 * a wall that requires verification.
	 *
	 * This assumes the reader is already known to be restricted; it is a settings
	 * selector, not a restriction check. In particular it does not re-check the
	 * anonymous `supports_anonymous` bypass (e.g. institutional access) that
	 * `is_post_restricted()` applies before ever restricting an anonymous visitor - a
	 * bypassed reader is not restricted, so no metering surface consults this for them.
	 *
	 * @param int  $gate_id            Gate ID.
	 * @param bool $is_logged_in       Whether to evaluate for a logged-in reader.
	 * @param bool $for_current_reader Whether the question is about the visitor making
	 *                                 this request, rather than about the gate.
	 *
	 * @return bool Whether the registration wall governs the reader.
	 */
	private static function is_gated_by_registration( $gate_id, $is_logged_in, bool $for_current_reader = true ): bool {
		$registration = Content_Gate::get_registration_settings( $gate_id );
		if ( ! $registration['active'] ) {
			return false;
		}
		if ( ! $is_logged_in ) {
			return true;
		}
		if ( ! $registration['require_verification'] ) {
			return false;
		}
		// Only the current session knows whether its reader has verified, so a question
		// about anyone else assumes the verified reader the paywall is written for.
		// Matching the session alone is not enough: for a signed-in unverified visitor
		// the two coincide, and a site-wide question would answer differently for them.
		if ( ! $for_current_reader || \is_user_logged_in() !== $is_logged_in ) {
			return false;
		}
		// Exempt non-reader users (admins, editors). This reuses the reader/verified
		// checks from `is_logged_in_metering_allowed()`'s verification bail; note that
		// bail keys off `Content_Gate::requires_account_verification()`, which reads
		// `require_verification` without the `active` guard applied above, so the two
		// only fully agree while the wall is active.
		$user = \wp_get_current_user();
		return Reader_Activation::is_user_reader( $user ) && ! Reader_Activation::is_reader_verified( $user );
	}

	/**
	 * Get the metering settings that govern the current reader.
	 *
	 * Beware the two senses of "registered" in this class: `get_anonymous_settings()`
	 * reads the `registration` meta (the registration wall), while
	 * `get_registered_settings()` reads the `custom_access` meta (the paywall).
	 *
	 * A reader gated by the registration wall is metered by the wall's own settings -
	 * including when its metering is deliberately turned off, which means no metered
	 * views at all. Only readers who are past (or not subject to) the wall fall through
	 * to the paywall, and with it the `custom_access` metering settings.
	 *
	 * Legacy Woo Memberships gates are exempt: they have no `registration` meta at all
	 * and read both meters from the shared `metering` meta, so they keep the plain
	 * anonymous/registered split.
	 *
	 * The path decides whether the reader is metered and, when the gate keeps its own
	 * allowance, how many views it grants. A shared allowance is instead chosen by the
	 * reader, so one signed-out reader draws on one pool site-wide rather than on
	 * whichever pool the gate they landed on happens to name.
	 *
	 * @param int  $gate_id            Gate ID.
	 * @param bool $is_logged_in       Whether to evaluate for a logged-in reader.
	 * @param bool $for_current_reader Whether the question is about the visitor making
	 *                                 this request. Pass false for questions about the
	 *                                 gate itself, which must answer the same for
	 *                                 everyone.
	 *
	 * @return array{enabled: bool, count: int, period: string} Metering settings.
	 */
	private static function get_effective_settings( $gate_id, $is_logged_in, bool $for_current_reader = true ): array {
		if ( Memberships::is_active() ) {
			return $is_logged_in ? self::get_registered_settings( $gate_id ) : self::get_anonymous_settings( $gate_id );
		}
		$is_registration_path = self::is_gated_by_registration( $gate_id, $is_logged_in, $for_current_reader );
		$path                 = $is_registration_path
			? Content_Gate::get_registration_settings( $gate_id )
			: Content_Gate::get_custom_access_settings( $gate_id );
		// The wall's shared allowance is the signed-out one — the only one adoption
		// votes it into (see Site_Meter::get_path_audiences()). A signed-in unverified
		// reader held at the wall is therefore described by that allowance, not by a
		// signed-in one the wall never granted.
		$audience = $is_registration_path ? Site_Meter::AUDIENCE_ANONYMOUS : Site_Meter::audience_for_reader( $is_logged_in );
		return self::resolve_settings( $path['active'], $path['metering'], $audience );
	}

	/**
	 * Which audience the current reader belongs to in front of a gate.
	 *
	 * Follows the wall the reader is at rather than their login state: a signed-in reader
	 * held at a registration wall belongs to the signed-out audience, as in
	 * `get_effective_settings()`. This names the audience only; whether that reader has
	 * free views to count down is for `is_metering()` to say.
	 *
	 * @param int|false $gate_id Gate ID, or false when no gate applies.
	 *
	 * @return string One of Site_Meter::AUDIENCES.
	 */
	public static function get_current_audience( $gate_id ): string {
		$is_logged_in = \is_user_logged_in();
		if ( $gate_id && ! Memberships::is_active() && self::is_gated_by_registration( $gate_id, $is_logged_in ) ) {
			return Site_Meter::AUDIENCE_ANONYMOUS;
		}
		return Site_Meter::audience_for_reader( $is_logged_in );
	}

	/**
	 * Update metering settings for a gate.
	 *
	 * @param int   $gate_id  Gate ID.
	 * @param array $settings Metering settings.
	 *
	 * @return void
	 */
	public static function update_metering_settings( $gate_id, $settings ) {
		\update_post_meta( $gate_id, 'metering', $settings['enabled'] );
		\update_post_meta( $gate_id, 'metering_anonymous_count', $settings['anonymous_count'] );
		\update_post_meta( $gate_id, 'metering_registered_count', $settings['registered_count'] );
		\update_post_meta( $gate_id, 'metering_period', $settings['period'] );
	}

	/**
	 * Enqueue frontend scripts and styles for gated content.
	 */
	public static function enqueue_scripts() {
		if ( ! Content_Gate::has_gate() ) {
			return;
		}
		if ( ! \is_singular() || ! Content_Gate::is_post_restricted() || ! self::is_frontend_metering() ) {
			return;
		}
		$gate_layout_id = Content_Gate::get_gate_layout_id();
		$gate_post_id   = Content_Gate::get_gate_post_id();
		$handle         = 'newspack-content-gate-metering';
		// The queried post, not the global one: this runs at wp_footer, where a
		// widget or sidebar query that skipped wp_reset_postdata() has left the
		// global on its own last post. Everything else in the payload below —
		// the gate, the meter key, the count — is resolved against the queried
		// object, so the post the payload names has to be that post too.
		$metered_post = \get_post( \get_queried_object_id() );
		\wp_enqueue_script(
			$handle,
			Newspack::plugin_url() . '/dist/content-gate-metering.js',
			[],
			Newspack::asset_version( 'content-gate-metering' ),
			[
				'in_footer' => true,
				'strategy'  => 'defer',
			]
		);

		$settings   = self::get_effective_settings( $gate_post_id, false );
		$expiration = self::get_expiration_time( $settings['period'] );

		/*
		 * The tag must stay non-executable. Metering makes the server send the whole
		 * article, so the meter is the only thing withholding it, and a meter that cannot
		 * read its allowance hands every metered article to anonymous readers. An
		 * executable tag is one an optimizer may reorder or hold back; `application/json`
		 * is data the parser puts in the DOM.
		 *
		 * JSON_HEX_TAG because `excerpt` carries post HTML: a literal `<script` after an
		 * HTML comment opener would otherwise put the tokenizer into script-data-escaped
		 * state on cores whose `wp_get_inline_script_tag()` predates the HTML API.
		 */
		$payload = \wp_json_encode(
			[
				'visible_paragraphs' => \get_post_meta( $gate_layout_id, 'visible_paragraphs', true ),
				'use_more_tag'       => \get_post_meta( $gate_layout_id, 'use_more_tag', true ),
				'count'              => $settings['count'],
				'period'             => $settings['period'],
				'expiration'         => $expiration,
				// The reset after this one, for a page served from cache after `expiration` passed.
				'next_expiration'    => self::get_expiration_time( $settings['period'], $expiration ),
				'gate_id'            => $gate_post_id,
				'meter_key'          => self::get_meter_key( $gate_post_id, false ),
				'post_id'            => $metered_post->ID,
				'article_view'       => self::$article_view,
				'excerpt'            => self::get_metered_excerpt( $metered_post ),
				'other_settings'     => Content_Gate_Advanced_Settings::get_settings(),
			],
			JSON_HEX_TAG
		);

		// An unencodable payload (invalid UTF-8 in the post, most often) would print an
		// empty element, which reads to the frontend exactly like an unmetered page.
		if ( false === $payload ) {
			Logger::error( 'Could not encode metering settings for post ' . get_the_ID() . '; the meter will not run.', 'CONTENT-GATE-METERING' );
			return;
		}

		\wp_print_inline_script_tag(
			$payload,
			[
				'type' => 'application/json',
				'id'   => self::SETTINGS_ELEMENT_ID,
			]
		);
	}

	/**
	 * The content the frontend metering strategy swaps in once a reader's views are spent.
	 *
	 * Built as the locked view, to match the teaser the server-side path substitutes
	 * for a reader with no access. Several things follow from that and none is
	 * cosmetic, because for an anonymous reader this string is the only gated markup
	 * the site ever produces — the response itself carries the whole post, and the
	 * browser is what decides between them:
	 *
	 * - Metering is short-circuited off while it is built. is_metering() answers for
	 *   the request, where the frontend strategy's answer is "the browser will
	 *   decide"; an integration reading that as "this reader has access" leaves its
	 *   embed unlocked. The reader's own spent-or-not state is not knowable here and
	 *   is not the question: this excerpt is only ever rendered to a reader who is
	 *   out of views.
	 * - The 'the_content' callbacks above Content_Gate::RESTRICTION_PRIORITY are
	 *   applied, the ones the server-side teaser gets by being substituted into that
	 *   chain. Without them a third-party gate never sees this string at all.
	 * - The metered post is made the current post for the build. A per-post
	 *   integration keys its gating on get_the_ID() or the global post, and
	 *   server-side it reads them inside a real 'the_content' pass, where they are
	 *   the article. At wp_footer they are whatever the last query to skip
	 *   wp_reset_postdata() left behind, so a callback would decline to gate an
	 *   excerpt it believes belongs to another post.
	 * - The server-side restriction is declined for the duration
	 *   ({@see self::suppress_restriction_for_excerpt()}). Building a string is not
	 *   rendering a page, and the request must come out of it in the state it went
	 *   in.
	 *
	 * @param \WP_Post $metered_post Post being metered.
	 *
	 * @return string
	 */
	public static function get_metered_excerpt( \WP_Post $metered_post ): string {
		self::begin_excerpt_build();

		// The late callbacks below read get_the_ID() and the global post to decide
		// whose embed they are gating, so the metered post has to be the current one
		// for the build. Restored to whatever was there rather than reset to the main
		// query's post: this runs at wp_footer, inside whatever loop state the page
		// has reached, and changing that state is the drift this method works around.
		//
		// The global is assigned directly, never through setup_postdata(): that
		// function fires 'the_post', where Content_Gate::restrict_post() listens, and
		// dispatching it here restricts the post mid-build — which folds the gate into
		// the very string the browser swaps in, doubling the gate on a post short
		// enough that its teaser is the whole body. Any global only setup_postdata()
		// populates ($authordata, $pages) should be set explicitly here rather than by
		// dispatching the action.
		$previous_post   = $GLOBALS['post'] ?? null;
		$GLOBALS['post'] = $metered_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in the finally below.

		try {
			$excerpt = Content_Gate::get_restricted_post_excerpt( $metered_post );
			$excerpt = Content_Gate::apply_late_content_filters( $excerpt );

			/**
			 * Filters the teaser the browser shows above the gate once an anonymous
			 * reader's views are spent.
			 *
			 * @param string   $excerpt      The teaser HTML.
			 * @param \WP_Post $metered_post The post being metered.
			 */
			return (string) apply_filters( 'newspack_content_gate_metered_excerpt', $excerpt, $metered_post );
		} finally {
			$GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the global this method displaced.
			self::end_excerpt_build();
		}
	}

	/**
	 * Scope the filters an excerpt build needs to that build.
	 *
	 * Counted rather than added and removed outright, because apply_late_content_filters()
	 * hands the excerpt to third-party callbacks and one of those can call back into
	 * get_metered_excerpt(). An inner call unwinding first would take the filters off and
	 * leave the outer excerpt — the one actually served — composed with metering answering
	 * true again and the restriction live, which is the leak this pair exists to close.
	 */
	private static function begin_excerpt_build() {
		if ( 0 === self::$excerpt_build_depth++ ) {
			add_filter( 'newspack_content_gate_metering_short_circuit', [ __CLASS__, 'short_circuit_metering_for_excerpt' ] );
			add_filter( 'newspack_content_gate_restrict_post', [ __CLASS__, 'suppress_restriction_for_excerpt' ], PHP_INT_MAX );
		}
	}

	/**
	 * Release the filters {@see self::begin_excerpt_build()} took, once the outermost
	 * build has unwound.
	 */
	private static function end_excerpt_build() {
		if ( 0 === --self::$excerpt_build_depth ) {
			remove_filter( 'newspack_content_gate_metering_short_circuit', [ __CLASS__, 'short_circuit_metering_for_excerpt' ] );
			remove_filter( 'newspack_content_gate_restrict_post', [ __CLASS__, 'suppress_restriction_for_excerpt' ], PHP_INT_MAX );
		}
	}

	/**
	 * Decline the server-side restriction, for the duration of an excerpt build.
	 *
	 * Content_Gate::restrict_post() listens on 'the_post', and a late 'the_content'
	 * callback that runs a secondary loop ends it with wp_reset_postdata(), which
	 * re-fires that action for the main post. At wp_footer on a frontend-metered post
	 * none of restrict_post()'s own guards decline it — no gate render has been
	 * claimed, and the metered post is the main query's post — and the build's metering
	 * short-circuit removes the one that otherwise would. Without this the request
	 * comes out of the build with the post object rewritten, the gate claimed as
	 * rendered and Content_Gate's content-locked flag set, none of which is true of a
	 * reader who still has views.
	 *
	 * Last word, at PHP_INT_MAX: the build renders nothing a reader sees, so no
	 * third-party answer to this filter is about it.
	 *
	 * @param bool $restrict Whether to restrict the post.
	 *
	 * @return false
	 */
	public static function suppress_restriction_for_excerpt( $restrict ) {
		return false;
	}

	/**
	 * Report metering as not applying, for the duration of an excerpt build.
	 *
	 * A named callback rather than '__return_true' so that removing it cannot take
	 * another caller's identical callable off the filter with it. Named apart from
	 * {@see Content_Gifting::short_circuit_metering()} because the two answer for
	 * different reasons and only one of them is scoped to a single call.
	 *
	 * @param mixed $short_circuit Incoming short-circuit value.
	 *
	 * @return true
	 */
	public static function short_circuit_metering_for_excerpt( $short_circuit ) {
		return true;
	}

	/**
	 * When the current metering period ends, which is when a meter resets.
	 *
	 * Periods end at midnight on the site's calendar: its time zone, and for a week the
	 * day it starts on (Settings > General). The signed-out meter receives this timestamp
	 * in its payload, so it resets at the same moment as the server's count for its period.
	 *
	 * @param string|null $period Metering period. Default is null, which will use the gate's metering period.
	 * @param int|null    $now    Timestamp to compute from. Default is the current time.
	 *
	 * @return int Timestamp of the expiration time, or 0 for an unknown period.
	 */
	public static function get_expiration_time( ?string $period = null, ?int $now = null ): int {
		if ( ! $period ) {
			$settings = self::get_metering_settings( Content_Gate::get_gate_post_id() );
			$period = $settings['period'];
		}
		$today = ( new \DateTimeImmutable( '@' . ( $now ?? time() ) ) )->setTimezone( \wp_timezone() );
		switch ( $period ) {
			case 'day':
				$period_end = $today->modify( '+1 day' );
				break;
			case 'week':
				// 1-7 days ahead: on the first day of the week, the period runs to the next one.
				$days_to_week_start = 7 - ( ( (int) $today->format( 'w' ) - (int) \get_option( 'start_of_week', 1 ) + 7 ) % 7 );
				$period_end         = $today->modify( '+' . $days_to_week_start . ' days' );
				break;
			case 'month':
				$period_end = $today->modify( 'first day of next month' );
				break;
			default:
				return 0;
		}
		// Midnight is set on the end date itself: where DST starts at midnight, the clock
		// skips 00:00 on that day, and a time carried over from another day would land at 01:00.
		return $period_end->setTime( 0, 0 )->getTimestamp();
	}

	/**
	 * Whether a gate offers metering to a reader class, without consuming a view.
	 *
	 * `is_logged_in_metering_allowed()` answers a different question — has this
	 * reader still got an allowance left — and records the view as a side effect.
	 * Analytics code must never call it; this is the read-only alternative.
	 *
	 * @param int       $gate_id      Gate post ID.
	 * @param bool|null $is_logged_in Reader class. Defaults to the current reader.
	 * @return bool
	 */
	public static function offers_metering( $gate_id, $is_logged_in = null ) {
		// A named reader class is a hypothetical; only the default means "this visitor".
		$for_current_reader = null === $is_logged_in;
		$is_logged_in       = $for_current_reader ? \is_user_logged_in() : (bool) $is_logged_in;
		$settings           = self::get_effective_settings( $gate_id, $is_logged_in, $for_current_reader );
		return ! empty( $settings['enabled'] ) && 0 < $settings['count'];
	}

	/**
	 * Whether to use the frontend metering strategy.
	 *
	 * @return bool
	 */
	public static function is_frontend_metering() {
		// Checked before the filter, which takes a post ID: on an archive the queried
		// object is a term or a user.
		if ( ! \is_singular() ) {
			return false;
		}
		$article_id = get_queried_object_id();

		/**
		 * This filter documented in the `is_metering` method.
		 */
		$short_circuit = apply_filters( 'newspack_content_gate_metering_short_circuit', null, $article_id );
		if ( null !== $short_circuit ) {
			return false;
		}

		// Frontend metering strategy should only be applied for anonymous readers.
		if ( \is_user_logged_in() ) {
			return false;
		}

		// Bail if the post is not restricted or has no available gate.
		if ( ! Content_Gate::has_gate() || ! Content_Gate::is_post_restricted( $article_id ) ) {
			return false;
		}

		$gate_post_id         = Content_Gate::get_gate_post_id();
		$settings             = self::get_effective_settings( $gate_post_id, false );
		$is_frontend_metering = $settings['enabled'] && $settings['count'] > 0;

		/**
		 * Filters whether to use the frontend metering strategy.
		 *
		 * @param bool $is_frontend_metering Whether to use the frontend metering strategy.
		 */
		return apply_filters( 'newspack_content_gate_is_frontend_metering', $is_frontend_metering );
	}

	/**
	 * Whether to allow content rendering through metering for logged in users.
	 *
	 * @param int $post_id Optional post ID. Default is the current post.
	 *
	 * @return bool
	 */
	public static function is_logged_in_metering_allowed( $post_id = null ) {
		if ( ! $post_id ) {
			$post_id = get_the_ID();
		}

		/**
		 * This filter documented in the `is_metering` method.
		 */
		$short_circuit = apply_filters( 'newspack_content_gate_metering_short_circuit', null, (int) $post_id );
		if ( null !== $short_circuit ) {
			return false;
		}

		// Metering back-end strategy is only for logged-in users.
		if ( ! \is_user_logged_in() ) {
			return false;
		}

		// Bail if the gate requires account verification and the reader is not verified.
		// Non-reader users (admins, editors) are exempt - they have full access through other means.
		$user = \wp_get_current_user();
		if ( Content_Gate::requires_account_verification() && Reader_Activation::is_user_reader( $user ) && ! Reader_Activation::is_reader_verified( $user ) ) {
			return false;
		}

		// Not in checkout modals.
		if ( method_exists( 'Newspack_Blocks\Modal_Checkout', 'is_modal_checkout' ) && \Newspack_Blocks\Modal_Checkout::is_modal_checkout() ) {
			return false;
		}

		$gate_post_id = Content_Gate::get_gate_post_id();
		// Read through the same helper as every reporting surface, so the enablement
		// check here can never advertise a different allowance than they display. For
		// every state that reaches this line the reader is either verified, a
		// non-reader, or on a gate without a verification requirement - the verification
		// bail above has already returned for the one state where the registration wall
		// would govern - so this is behavior-identical to a direct paid-settings read.
		$settings = self::get_effective_settings( $gate_post_id, true );

		// Bail if metering is not enabled.
		if ( ! $settings['enabled'] || $settings['count'] <= 0 ) {
			return false;
		}

		// Return cached value if available.
		if ( isset( self::$logged_in_metering_cache[ $post_id ] ) ) {
			return self::$logged_in_metering_cache[ $post_id ];
		}

		$user_meta_key = self::METERING_META_KEY . '_' . self::get_meter_key( $gate_post_id, true );

		$updated_user_data  = false;
		$user_metering_data = \get_user_meta( get_current_user_id(), $user_meta_key, true );
		if ( ! is_array( $user_metering_data ) ) {
			$user_metering_data = [];
		}

		$user_expiration = (int) ( $user_metering_data['expiration'] ?? 0 );

		// Views clear only once the reset stored with them passes. A boundary that moved
		// earlier (a new week start, a shorter period) is adopted without clearing them.
		// An unknown period has no reset, so its views never clear.
		$current_expiration = self::get_expiration_time( $settings['period'] );
		$is_expired         = $current_expiration && $user_expiration <= time();
		if ( $is_expired ) {
			$user_metering_data['content'] = [];
		}
		if ( $is_expired || $current_expiration < $user_expiration ) {
			$user_metering_data['expiration'] = $current_expiration;
			$updated_user_data                = true;
		}

		$limited          = count( $user_metering_data['content'] ) >= $settings['count'];
		$accessed_content = in_array( $post_id, $user_metering_data['content'], true );
		if ( ! $limited && ! $accessed_content ) {
			$user_metering_data['content'][] = $post_id;
			$updated_user_data               = true;
		}

		if ( $updated_user_data ) {
			\update_user_meta( get_current_user_id(), $user_meta_key, $user_metering_data );
		}

		// Allowed if the content has been accessed or the metering limit has not been reached.
		$allowed = $accessed_content || ! $limited;

		/**
		 * Filters whether to allow content rendering through metering for logged in user.
		 *
		 * @param bool $is_logged_in_metering_allowed Whether to allow content rendering through metering for logged in user
		 * @param int  $post_id                       Post ID.
		 */
		self::$logged_in_metering_cache[ $post_id ] = apply_filters( 'newspack_content_gate_is_logged_in_metering_allowed', $allowed, $post_id );

		return self::$logged_in_metering_cache[ $post_id ];
	}

	/**
	 * Whether the content should be allowed to render. If it's frontend metered,
	 * it will be handled by the frontend metering strategy.
	 *
	 * @param int|null $post_id Post the allowance is being spent on. Defaults to
	 *                          the current post, which is only the same thing
	 *                          while the loop sits on the article being read.
	 *
	 * @return bool
	 */
	public static function is_metering( $post_id = null ) {
		/**
		 * Short-circuit the metering check. Anything other than null
		 * will prevent the metering logic from running.
		 *
		 * The `is_logged_in_metering_allowed` method also updates the user meta
		 * to track the content that's been allowed to access. This short-circuit
		 * prevents this from running if we want the entire metering feature to be
		 * skipped.
		 *
		 * @param mixed $short_circuit Short-circuit value. Default is null.
		 * @param int   $post_id       Post metering is being checked for, which may not be the
		 *                             article being viewed. 0 when there is no current post.
		 *                             The frontend strategy covers the whole page, so its check
		 *                             always names the article.
		 *
		 * @return mixed Short-circuit value.
		 */
		$short_circuit = apply_filters( 'newspack_content_gate_metering_short_circuit', null, (int) ( $post_id ? $post_id : get_the_ID() ) );
		if ( null !== $short_circuit ) {
			return false;
		}

		return self::is_frontend_metering() || self::is_logged_in_metering_allowed( $post_id );
	}

	/**
	 * Store the article view activity push for use in the frontend metering
	 * strategy.
	 *
	 * @param array $activity Activity data.
	 *
	 * @return array
	 */
	public static function get_article_view( $activity ) {
		self::$article_view = $activity;
		return $activity;
	}

	/**
	 * The reader-facing label for a metering reset period.
	 *
	 * Every surface that prints a period to a reader shares this, so the layout copy,
	 * the countdown banner and its preview cannot disagree. Interpolating the stored
	 * slug instead leaves the sentence in English whatever the site's locale.
	 *
	 * @param string $period Period slug, as stored on the gate.
	 *
	 * @return string Translated label.
	 */
	public static function get_period_label( string $period ): string {
		return match ( $period ) {
			'day'   => __( 'day', 'newspack-plugin' ),
			'week'  => __( 'week', 'newspack-plugin' ),
			default => __( 'month', 'newspack-plugin' ),
		};
	}

	/**
	 * Get the metering period for the current reader on a post.
	 *
	 * Resolves against the settings that govern the current reader, so the result is
	 * auth-state dependent (via `is_user_logged_in()`, and verification state for
	 * logged-in readers) - not a pure per-post value. Callers caching or comparing
	 * periods across readers should key on the reader as well as the post.
	 *
	 * @param int|null $post_id Post ID. Default is current post.
	 *
	 * @return string Metered period (day, week, month).
	 */
	public static function get_metering_period( $post_id = null ) {
		if ( ! $post_id ) {
			$post_id = get_the_ID();
		}
		$gate_post_id = Content_Gate::get_gate_post_id( $post_id );
		$settings     = self::get_effective_settings( $gate_post_id, \is_user_logged_in() );
		return $settings['period'];
	}

	/**
	 * Get number of metered views for the current user.
	 *
	 * @return int Number of metered views.
	 */
	public static function get_current_user_metered_views() {
		if ( ! is_user_logged_in() ) {
			return 0;
		}

		$gate_post_id  = Content_Gate::get_gate_post_id();
		$meta_key      = self::METERING_META_KEY . '_' . self::get_meter_key( $gate_post_id, true );
		$metering_data = \get_user_meta( get_current_user_id(), $meta_key, true );
		if ( ! is_array( $metering_data ) || ! isset( $metering_data['content'] ) ) {
			return 0;
		}
		return count( $metering_data['content'] );
	}

	/**
	 * Get total number of metered views for current post.
	 *
	 * @param boolean $is_logged_in Whether to check for logged-in or anonymous users. Default is false (anonymous).
	 *
	 * @return int|boolean Total number of metered views if metering is enabled, otherwise false.
	 */
	public static function get_total_metered_views( $is_logged_in = false ) {
		$gate_post_id = Content_Gate::get_gate_post_id();
		if ( ! $gate_post_id ) {
			return false;
		}
		$settings = self::get_effective_settings( $gate_post_id, $is_logged_in );
		if ( ! $settings['enabled'] ) {
			return false;
		}
		return $settings['count'];
	}
}
Metering::init();
