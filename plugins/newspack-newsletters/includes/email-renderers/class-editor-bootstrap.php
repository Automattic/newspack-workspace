<?php
/**
 * Boots the WooCommerce Email Editor package for the newsletters CPT.
 *
 * Initializes the email-editor package container, opts the newsletters CPT into
 * the editor, registers a wrapping block template, and keeps a web-restricted
 * newsletter off the package's front-end canvas.
 *
 * @package Newspack
 */

namespace Newspack\Newsletters\Email_Renderers;

use Automattic\WooCommerce\EmailEditor\Bootstrap;
use Automattic\WooCommerce\EmailEditor\Email_Editor_Container;
use Automattic\WooCommerce\EmailEditor\Engine\Logger\Email_Editor_Logger;
use Automattic\WooCommerce\EmailEditor\Engine\Templates\Template;
use Automattic\WooCommerce\EmailEditor\Engine\Templates\Templates_Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Bootstraps the WC email-editor package and registers the wrapping template.
 */
class Editor_Bootstrap {
	/**
	 * Plugin namespace prefixing the template id ("newspack//newspack-newsletter").
	 */
	const TEMPLATE_NAMESPACE = 'newspack';

	/**
	 * Slug of the wrapping block template.
	 */
	const TEMPLATE_SLUG = 'newspack-newsletter';

	/**
	 * Per-render memoization of the built WP_Theme_JSON, keyed by post ID.
	 *
	 * The merge_theme_json() filter fires several times per render, so the build
	 * is cached. The cache is process-global, so Renderer_Controller::render_wc() resets it
	 * before each render (see reset_theme_json_cache) — otherwise a second render
	 * of a post whose colors changed would reuse the stale theme, and in the test
	 * suite recycled post IDs would collide across tests.
	 *
	 * @var array<int,\WP_Theme_JSON>
	 */
	private static $theme_json_cache = [];

	/**
	 * Boot the package and register the editor hooks.
	 *
	 * @return void
	 */
	public static function init() {
		static $did_init = false;
		if ( $did_init ) {
			return;
		}
		if ( ! class_exists( Email_Editor_Container::class ) || ! class_exists( Bootstrap::class ) ) {
			return;
		}
		$did_init = true;

		// Loaded here rather than from the main plugin file because it extends a package class.
		require_once __DIR__ . '/class-editor-logger.php';

		$container = Email_Editor_Container::container();
		$container->get( Email_Editor_Logger::class )->set_logger( new Editor_Logger() );
		$container->get( Bootstrap::class )->init();

		add_filter( 'woocommerce_email_editor_post_types', [ __CLASS__, 'add_post_type' ] );
		add_filter( 'woocommerce_email_editor_register_templates', [ __CLASS__, 'register_template' ] );

		// The package re-registers opted-in post types on init:10, overwriting the
		// canonical CPT args with email defaults. Re-assert at priority 11 to keep
		// Newspack's registration authoritative — but only when the flag is on, since
		// that is the only time the package opts the CPT in (see add_post_type) and so
		// the only time there is anything to counter. With the flag off the package
		// registers nothing at init:10, and re-registering here would be pure duplicate
		// work every request (and would silently undo a remove_post_type_support() made
		// between init:10 and init:11).
		add_action( 'init', [ __CLASS__, 'reassert_cpt_when_enabled' ], 11 );

		// Close the public-status gate before the package decides what to render.
		// See enforce_public_status_gate() for why the package's takeover skips it.
		add_action( 'template_redirect', [ __CLASS__, 'enforce_public_status_gate' ], 0 );

		// Run the content gate for the newsletter the canvas will render, which the
		// gate's own hook misses. Hung off the core template filter the package's
		// takeover answers to. See stage_content_gate().
		add_filter( 'single_template', [ __CLASS__, 'stage_content_gate' ], 11 );

		// Inject per-newsletter theme colors at render time. See merge_theme_json().
		add_filter( 'woocommerce_email_editor_theme_json', [ __CLASS__, 'merge_theme_json' ] );

		// Override the package's per-block renderers (e.g. the columns
		// percentage-width fix) via block_type_metadata_settings at priority 11.
		Block_Renderer_Registry::init();

		// Delete a logo's plates when the logo attachment itself is deleted.
		Logo_Plate::init();

		// Inject Newspack fallback defaults at the theme.json default origin.
		Email_Defaults::init();
	}

	/**
	 * Re-assert Newspack's canonical CPT registration after the package's init:10
	 * pass — only when the WC renderer is on.
	 *
	 * The package overwrites the CPT args with email defaults only for opted-in post
	 * types (see add_post_type), so with the flag off there is nothing to counter and
	 * this is skipped, avoiding a redundant re-registration on every request. Reads the
	 * flag lazily at init:11, matching add_post_type's read at init:10.
	 *
	 * @return void
	 */
	public static function reassert_cpt_when_enabled() {
		if ( Feature_Flag::is_enabled() ) {
			\Newspack_Newsletters::register_cpt();
		}
	}

	/**
	 * Run the public-status gate before the package chooses a template.
	 *
	 * `Newspack_Newsletters::fix_public_status()` is hooked to `the_post`, so it runs
	 * inside a loop. With the flag on, the package takes over `single_template` and
	 * returns a canvas (`Email_Editor::load_email_preview_template`) that echoes the
	 * rendered email and runs no loop, so `the_post` never fires and the gate never
	 * runs. That leaves an Email-only newsletter at `publish` serving its full body
	 * to anonymous readers.
	 *
	 * A scheduled send is how a newsletter reaches that status: the `future` to
	 * `publish` transition goes through `wp_publish_post()`, and the handler on it
	 * only sends to the ESP, so nothing writes the status back to `private`.
	 *
	 * Two routes reach the canvas, and both are gated here, because
	 * `Email_Editor::get_current_post()` reads `$_GET['post']` before the global post
	 * and `single_template` is filtered on every singular request:
	 *
	 * 1. The newsletter's own permalink. Handled first, and with a refresh, because
	 *    this request's main query already holds the post at its old status; see the
	 *    `$refresh` parameter on `fix_public_status()` for why continuing in-request
	 *    would still render the body. Two readers then diverge on the refreshed
	 *    request. An anonymous reader 404s in the main query, so the hierarchy goes to
	 *    `get_404_template()` and `single_template` is never applied: the package is
	 *    not consulted at all. A reader who passes `current_user_can( 'read_post' )`
	 *    still reaches the package, whose own guard permits the render, so an editor
	 *    keeps seeing the newsletter. Both match the flag-off path.
	 * 2. Any other single post's URL with `?post=<newsletter-id>` appended, which the
	 *    main query cannot see (`post` is not a public query var). The queried post
	 *    here is something else and has to keep rendering, so the status is corrected
	 *    without a refresh. The package calls `get_post()` after this hook, past the
	 *    cache `wp_update_post()` cleared, so it reads `private` and declines.
	 *
	 * Covers the template path only. An anonymous core REST read of the CPT reaches
	 * neither `the_post` nor `template_redirect` and is untouched by this, with the
	 * flag on or off.
	 *
	 * @return void
	 */
	public static function enforce_public_status_gate() {
		// `single_template` is only filtered on a singular request, so nothing else
		// reaches the package's canvas. Checked ahead of the flag so a flag-off site
		// pays only a property read on $wp_query on every page view.
		if ( ! is_singular() ) {
			return;
		}
		if ( ! Feature_Flag::is_enabled() ) {
			return;
		}

		// Route 1 first: it can end the request, and it must, while route 2 must not.
		if ( is_singular( \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT ) ) {
			$queried = get_queried_object();
			if ( $queried instanceof \WP_Post ) {
				\Newspack_Newsletters::fix_public_status( $queried );
			}
		}

		// Route 2.
		$requested = self::get_requested_newsletter();
		if ( $requested instanceof \WP_Post ) {
			\Newspack_Newsletters::fix_public_status( $requested, false );
		}
	}

	/**
	 * Whether the request carries a `post` argument at all, usable or not.
	 *
	 * `Email_Editor::get_current_post()` reads that argument first and falls back to
	 * the global post only when it is absent. With it set to something it cannot
	 * use, the package calls `get_post( 0 )`, gets null and declines to render. So
	 * an argument naming nothing renderable has to stop the fallback on this side
	 * too, or the staging would claim the gate's render lock for a canvas that never
	 * runs and leave whatever the theme does render ungated.
	 *
	 * @return bool
	 */
	private static function has_post_argument(): bool {
		return isset( $_GET['post'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing decision on a public page view.
	}

	/**
	 * The newsletter named by the request's `post` query argument, if there is one.
	 *
	 * Mirrors how `Email_Editor::get_current_post()` picks what to render: it reads
	 * `$_GET['post']` and only falls back to the global post when that is absent.
	 * `intval` with a positive check keeps the mirror exact: the package resolves a
	 * negative id to `get_post( -5 )`, which is null, so it declines. A non-scalar
	 * value is ignored for the same reason, since the package leaves it at post ID
	 * 0 and `get_post( 0 )` is null too. What an unusable argument means is the
	 * caller's to decide, because the package takes the global post only when the
	 * argument is absent. See has_post_argument().
	 *
	 * @return \WP_Post|null The newsletter, or null when the argument names anything else.
	 */
	private static function get_requested_newsletter(): ?\WP_Post {
		if ( ! isset( $_GET['post'] ) || ! is_scalar( $_GET['post'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing decision on a public page view.
			return null;
		}
		$post_id = intval( wp_unslash( $_GET['post'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing decision on a public page view.
		if ( $post_id <= 0 ) {
			return null;
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT !== $post->post_type ) {
			return null;
		}
		return $post;
	}

	/**
	 * Run the content gate for the newsletter the canvas is about to render.
	 *
	 * Newspack's content gate stages a restricted post's teaser and gate markup on
	 * `the_post`, which the canvas never fires, so a gated public newsletter was
	 * served its whole body to anonymous readers (NPPD-2754).
	 * `Content_Gate::restrict_rendered_post()` stages the same pieces for a render
	 * that runs no loop, and the canvas's own `the_content` pass then picks them up
	 * through the gate's existing filters.
	 *
	 * Hooked to `single_template`, the core filter the package's takeover answers
	 * to, because staging claims the gate's once-per-request render lock. A lock
	 * claimed on a request the canvas leaves alone disarms the gate for the post
	 * the theme goes on to render, which is the same whole-body exposure this
	 * closes, reached by appending the query argument to a gated page's URL. Core
	 * applies `single_template` from `get_single_template()` alone, so hooking it
	 * is close to that condition itself. The request shape does not predict it.
	 * `is_singular()` admits a page, which core sends to `get_page_template()`. An
	 * attachment request reaches `get_single_template()` whenever the theme ships
	 * no template for its mime type, since `locate_template()` has no
	 * `theme-compat` fallback for one, so the canvas can take a PDF's URL over. An
	 * embed request never gets there, because `theme-compat/embed.php` always
	 * resolves and template-loader breaks at that branch first.
	 *
	 * Read the hook as core's resolution point, which is where the package is
	 * asked. It falls short of an identity in two ways: anyone calling
	 * `get_single_template()` applies the filter too, and a callback at a higher
	 * priority could replace the canvas the package returned. Neither happens
	 * anywhere in this workspace today, and both would hold the lock for a canvas
	 * that never renders. Priority 11 sits after the package's own callback at 10,
	 * which also covers a site carrying two copies of the package, one vendored
	 * here and one inside WooCommerce core, since both register at 10.
	 *
	 * enforce_public_status_gate() stays on `template_redirect` because it has to
	 * correct a status before another handler can end the request. Staging has no
	 * such deadline: core includes the template this filter resolves once every
	 * callback here has run, and a canonical redirect earlier in the request ends
	 * it before any of this work is done.
	 *
	 * What this does not restore is what the gate prints outside the content. Its
	 * styles and scripts are enqueued for `wp_head`, which the canvas never calls,
	 * so an inline layout renders without them. On a classic theme the overlay
	 * layout hangs off `get_footer`, which the canvas never calls either, so the
	 * body is trimmed with no call to action. On a block theme the gate injects the
	 * overlay from `render_block` after `core/post-content`, which the canvas does
	 * render, so that markup reaches the page without the styles or the dismissal
	 * script it needs. All of it belongs to the open half of NPPD-2150, which asks
	 * what a public newsletter's web page should contain.
	 *
	 * @param string $template Path to the template core resolved for this request.
	 * @return string The same path, unchanged.
	 */
	public static function stage_content_gate( $template ): string {
		if ( ! Feature_Flag::is_enabled() ) {
			return $template;
		}
		// The gate ships in newspack-plugin, which this plugin works without.
		// `::class` resolves without autoloading, so an absent gate stays absent.
		if ( ! method_exists( \Newspack\Content_Gate::class, 'restrict_rendered_post' ) ) {
			return $template;
		}

		$newsletter = self::get_canvas_newsletter();
		if ( ! $newsletter instanceof \WP_Post ) {
			return $template;
		}

		\Newspack\Content_Gate::restrict_rendered_post( $newsletter );

		return $template;
	}

	/**
	 * The newsletter the package's canvas will render on this request, if any.
	 *
	 * Mirrors `Email_Editor::get_current_post()`, which reads `$_GET['post']`
	 * before the global post and takes the global only when that argument is
	 * absent, and then the package's own authorization check,
	 * which renders a post that is publicly viewable or that this reader can read.
	 * Both routes are resolved here because the package reads that argument before
	 * the global post, so the canvas can take over a URL whose queried post is
	 * something else.
	 *
	 * Read after enforce_public_status_gate() has run, so a newsletter it moved
	 * back to `private` is seen at that status and declined here as the package
	 * declines it.
	 *
	 * @return \WP_Post|null The newsletter, or null when the canvas will not render one.
	 */
	private static function get_canvas_newsletter(): ?\WP_Post {
		$newsletter = self::get_requested_newsletter();
		if ( ! $newsletter instanceof \WP_Post && ! self::has_post_argument() && is_singular( \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT ) ) {
			$queried    = get_queried_object();
			$newsletter = $queried instanceof \WP_Post ? $queried : null;
		}
		if ( ! $newsletter instanceof \WP_Post ) {
			return null;
		}
		if ( ! is_post_publicly_viewable( $newsletter ) && ! current_user_can( 'read_post', $newsletter->ID ) ) {
			return null;
		}
		return $newsletter;
	}

	/**
	 * Merge per-newsletter theme colors into the editor theme at render time.
	 *
	 * The filter provides no post argument, so the render post is read from
	 * Renderer_Controller (set during render_wc), falling back to global $post.
	 * The WP_Theme_JSON result is memoized per post — this filter fires several
	 * times per render, and merge() never mutates its argument.
	 *
	 * @param \WP_Theme_JSON $theme The editor theme being assembled.
	 * @return \WP_Theme_JSON The theme with per-newsletter colors merged in.
	 */
	public static function merge_theme_json( $theme ) {
		$post = Renderer_Controller::get_rendering_post();
		if ( ! $post ) {
			$post = get_post();
		}
		if ( ! $post || \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT !== $post->post_type ) {
			return $theme;
		}

		if ( ! isset( self::$theme_json_cache[ $post->ID ] ) ) {
			self::$theme_json_cache[ $post->ID ] = new \WP_Theme_JSON( Theme_Json_Builder::build( $post ), 'default' );
		}

		$theme->merge( self::$theme_json_cache[ $post->ID ] );
		return $theme;
	}

	/**
	 * Clear the per-render theme.json memoization.
	 *
	 * Called at the start of each render so a repeated render of the same post ID
	 * rebuilds from current meta instead of returning a stale WP_Theme_JSON.
	 *
	 * @return void
	 */
	public static function reset_theme_json_cache() {
		self::$theme_json_cache = [];
	}

	/**
	 * Opt the newsletters CPT into the email editor — only when the WC renderer is on.
	 *
	 * The package keys its front-end `single_template` takeover
	 * (Email_Editor::load_email_preview_template) off this opt-in list, so gating it keeps a
	 * flag-off site's public newsletters in the theme's standard single template (legacy MJML
	 * behavior) instead of the package's bare email-preview template. See the README
	 * (`Editor_Bootstrap`) for the full rationale, including what the flag-on path still leaves
	 * open (tracked in NPPD-2150).
	 *
	 * The flag is read lazily here, so the option and constant (always set in time) and any
	 * `newspack_newsletters_use_woo_renderer` filter registered before `init:10` are honored —
	 * a filter added later half-engages, since register_email_post_types() reads this list once
	 * at init:10.
	 *
	 * The package expects `name` + `args` entries; empty args is fine.
	 *
	 * @param array $post_types List of email editor post types.
	 * @return array Modified list.
	 */
	public static function add_post_type( $post_types ) {
		if ( ! Feature_Flag::is_enabled() ) {
			return $post_types;
		}
		$post_types[] = [
			'name' => \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
			'args' => [],
		];
		return $post_types;
	}

	/**
	 * Register the wrapping block template with the package registry.
	 *
	 * @param Templates_Registry $registry The templates registry instance.
	 * @return Templates_Registry The templates registry instance.
	 */
	public static function register_template( $registry ) {
		$content = file_get_contents( __DIR__ . '/templates/newspack-newsletter.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a bundled plugin template file, not a remote resource.
		if ( false === $content ) {
			\Newspack_Newsletters_Logger::log( 'Email editor: could not read the wrapping template file; skipping template registration.' );
			return $registry;
		}

		$template = new Template(
			self::TEMPLATE_NAMESPACE,
			self::TEMPLATE_SLUG,
			__( 'Newsletter', 'newspack-newsletters' ),
			__( 'Newspack newsletter email template.', 'newspack-newsletters' ),
			$content,
			[ \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT ]
		);

		$registry->register( $template );

		return $registry;
	}
}
