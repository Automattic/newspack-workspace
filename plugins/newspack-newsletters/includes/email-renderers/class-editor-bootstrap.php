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
use Automattic\WooCommerce\EmailEditor\Engine\Email_Editor;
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
	 * File name of the template the package's front-end takeover returns.
	 */
	const CANVAS_TEMPLATE = 'single-email-post-template.php';

	/**
	 * Option choosing the template a newsletter's web page renders in.
	 */
	const PUBLIC_TEMPLATE_OPTION = 'newspack_newsletters_public_template';

	/**
	 * Render in the theme's single template. The default.
	 */
	const PUBLIC_TEMPLATE_THEME = 'theme';

	/**
	 * Render the email alone, in the package's canvas.
	 */
	const PUBLIC_TEMPLATE_MINIMAL = 'minimal';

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

		// Keep newsletters in the theme's template, unless the site chose the canvas and
		// the newsletter isn't waiting for a password.
		// After the status gate, which can change what the reader may see.
		add_action( 'template_redirect', [ __CLASS__, 'maybe_use_theme_template' ], 0 );
		add_filter( 'preview_post_link', [ __CLASS__, 'restore_preview_nonce' ], 11, 2 );

		// Run the content gate for the newsletter the canvas renders, which the gate's
		// own hook misses. Last on `template_include`, once the template is final.
		// See stage_content_gate().
		add_filter( 'template_include', [ __CLASS__, 'stage_content_gate' ], PHP_INT_MAX );

		// Inject per-newsletter theme colors at render time. See merge_theme_json().
		add_filter( 'woocommerce_email_editor_theme_json', [ __CLASS__, 'merge_theme_json' ] );

		// Override the package's per-block renderers (e.g. the column
		// vertical alignment) via block_type_metadata_settings at priority 11.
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
	 * inside a loop. With the flag on and the `minimal` template, the package takes
	 * over `single_template` and returns a canvas
	 * (`Email_Editor::load_email_preview_template`) that echoes the rendered email and
	 * runs no loop, so `the_post` never fires and the gate never runs. The theme
	 * template does run the loop, but the gate runs here for both choices, so the
	 * status is settled before any output. Without it, the canvas would serve an
	 * Email-only newsletter left at `publish` in full to anonymous readers.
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
	 *    still reaches the template lookup, and the package's own guard permits the
	 *    canvas render, so an editor keeps seeing the newsletter. Both match the
	 *    flag-off path.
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
	 * Sanitize the public template choice. Anything unknown is the theme template.
	 *
	 * @param mixed $value Raw option value.
	 * @return string One of the PUBLIC_TEMPLATE_* values.
	 */
	public static function sanitize_public_template( $value ): string {
		return self::PUBLIC_TEMPLATE_MINIMAL === $value ? self::PUBLIC_TEMPLATE_MINIMAL : self::PUBLIC_TEMPLATE_THEME;
	}

	/**
	 * Whether the renderer is on and newsletters should render in the theme template.
	 *
	 * @return bool
	 */
	private static function uses_theme_template(): bool {
		return Feature_Flag::is_enabled()
			&& self::PUBLIC_TEMPLATE_THEME === self::sanitize_public_template( get_option( self::PUBLIC_TEMPLATE_OPTION ) );
	}

	/**
	 * Stop the package from replacing the theme's template for a newsletter.
	 *
	 * Applies to every viewer and status, drafts and previews included. Removed
	 * only when the request would render a newsletter, because WooCommerce can share
	 * this package instance and relies on the takeover for its own emails.
	 *
	 * A newsletter waiting for its password uses the theme template even when the site
	 * chose `minimal`: the canvas never checks the password and would show the newsletter.
	 *
	 * @return void
	 */
	public static function maybe_use_theme_template() {
		if ( ! is_singular() || ! Feature_Flag::is_enabled() ) {
			return;
		}
		$newsletter = self::get_canvas_newsletter();
		if ( ! $newsletter || ( ! self::uses_theme_template() && ! post_password_required( $newsletter ) ) ) {
			return;
		}
		$removed = remove_filter(
			'single_template',
			[ Email_Editor_Container::container()->get( Email_Editor::class ), 'load_email_preview_template' ]
		);
		if ( ! $removed ) {
			// A package update or a second copy of the package can register it differently.
			\Newspack_Newsletters_Logger::log( 'Could not remove the email editor\'s single_template filter, so this newsletter page may not use the theme template.' );
		}
		add_filter( 'single_template_hierarchy', [ __CLASS__, 'skip_email_templates' ] );
	}

	/**
	 * Leave the package's email templates out of a newsletter page's template lookup.
	 *
	 * The editor's Template control offers them for newsletters. On a block theme,
	 * one assigned that way would replace the theme's template and drop the site's
	 * header and footer. The sent email never reads that choice.
	 *
	 * @param string[] $templates Candidate templates, most specific first.
	 * @return string[]
	 */
	public static function skip_email_templates( $templates ) {
		$registry = Email_Editor_Container::container()->get( Templates_Registry::class );
		return array_values(
			array_filter( $templates, fn( $template ) => ! $registry->get_by_slug( $template ) )
		);
	}

	/**
	 * Put back the preview nonce the package strips from a newsletter's preview link.
	 *
	 * Core needs it to show unsaved changes to a published post. The canvas ignores
	 * it; the theme template doesn't. Core only adds a nonce alongside `preview_id`.
	 *
	 * @param string   $preview_link The preview link.
	 * @param \WP_Post $post         The post being previewed.
	 * @return string The preview link.
	 */
	public static function restore_preview_nonce( $preview_link, $post ) {
		if (
			! $post instanceof \WP_Post
			|| \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT !== $post->post_type
			|| ! str_contains( (string) $preview_link, 'preview_id=' )
			|| ! self::uses_theme_template()
		) {
			return $preview_link;
		}
		return add_query_arg( 'preview_nonce', wp_create_nonce( 'post_preview_' . $post->ID ), $preview_link );
	}

	/**
	 * The post ID the package's canvas resolves from the request's `post` argument.
	 *
	 * Mirrors `Email_Editor::get_current_post()`, which reads `$_GET['post']` before
	 * the global post: a string is `intval`ed, and anything else counts as 0. The
	 * package then calls `get_post()` on that ID, and core's `get_post()` returns the
	 * global post for an empty ID. So 0, from `?post=0`, `?post=`, `?post=abc` or
	 * `?post[]=1`, renders the queried post exactly as if the argument were absent,
	 * and only a negative ID makes the package decline.
	 *
	 * @return int|null The resolved ID, or null when the request has no `post` argument.
	 */
	private static function get_requested_post_id(): ?int {
		if ( ! isset( $_GET['post'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing decision on a public page view.
			return null;
		}
		if ( ! is_string( $_GET['post'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing decision on a public page view.
			return 0;
		}
		return intval( wp_unslash( $_GET['post'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing decision on a public page view.
	}

	/**
	 * The newsletter named by the request's `post` query argument, if there is one.
	 *
	 * Only a positive ID names a post. 0 falls back to the queried post and a
	 * negative ID renders nothing, so both are the caller's to handle. See
	 * get_requested_post_id().
	 *
	 * @return \WP_Post|null The newsletter, or null when the argument names anything else.
	 */
	private static function get_requested_newsletter(): ?\WP_Post {
		$post_id = self::get_requested_post_id();
		if ( null === $post_id || $post_id <= 0 ) {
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
	 * Staging claims the gate's once-per-request render lock, so it must happen only
	 * when the canvas really renders. A lock claimed on a request the canvas leaves
	 * alone disarms the gate for whatever the theme renders instead, which serves
	 * that post whole. So this runs last on `template_include`, after every
	 * `{type}_template` callback and every other `template_include` callback has
	 * had its say, and stages only when the template core is about to include is
	 * the package's canvas. That reads the decision rather than predicting it: a
	 * plugin or theme that swaps the template later, a caller of
	 * `get_single_template()` outside the template loader, or a second copy of the
	 * package (one vendored here, one inside WooCommerce core) all resolve
	 * correctly, because only the file actually included counts.
	 *
	 * Which newsletter the canvas renders still comes from get_canvas_newsletter(),
	 * since the template path doesn't say. That mirror of the package's lookup is
	 * the one remaining prediction; its tests pin each `post` argument shape.
	 *
	 * enforce_public_status_gate() stays on `template_redirect` because it has to
	 * correct a status before another handler can end the request.
	 *
	 * What the canvas does not print by itself is what the gate puts outside the
	 * content: its styles and scripts are enqueued for `wp_head` and `wp_footer`,
	 * which the canvas never calls. add_gate_assets() splices them into the
	 * rendered document, so the layout arrives with the stylesheets and the
	 * behavior it was written against. Every layout renders inline here, an
	 * overlay one included, so the reader always gets a call to action.
	 *
	 * No return type: the callback hands `$template` back as it found it, and an
	 * earlier callback that returned null would otherwise throw.
	 *
	 * @param string|null $template Path to the template core is about to include.
	 * @return string|null The same value, unchanged.
	 */
	public static function stage_content_gate( $template ) {
		if ( ! self::is_canvas_template( $template ) || ! Feature_Flag::is_enabled() ) {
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

		// The gate's overlay layout renders inline on this path, so the block-theme
		// injection that appends an overlay after `core/post-content` has to stand
		// down or a block theme would carry the layout twice. That injection does
		// run on this template: measured on a block theme, it reaches
		// Content_Gate::render_overlay_gate(), which today bails only because the
		// canvas leaves the queried object unset. That bail is incidental, so this
		// stands the injection down explicitly.
		\add_filter( 'newspack_can_render_overlay_gate', '__return_false' );

		if ( \Newspack\Content_Gate::restrict_rendered_post( $newsletter ) ) {
			// The canvas enqueues nothing, so the gate arrives with neither its
			// stylesheets nor its scripts. Both are spliced into the document once it
			// is rendered; see add_gate_assets().
			\add_filter( 'woocommerce_email_editor_preview_post_template_html', [ __CLASS__, 'add_gate_assets' ], 11 );

			\remove_filter( 'render_block_core/group', 'wp_restore_group_inner_container' );
			\add_filter( 'render_block_core/group', [ __CLASS__, 'restore_group_inner_container' ], 10, 2 );
		}

		return $template;
	}

	/**
	 * Add the classic-theme inner container only to a block that rendered as a group.
	 *
	 * The package renders the email template's own group as a table. Core's callback
	 * searches line by line, so it would skip that table, open the container in the
	 * first group inside the gate, and close it in the wrong place, which breaks the
	 * columns of a tiered paywall.
	 *
	 * @param string $block_content The rendered group block.
	 * @param array  $block         The parsed block.
	 * @return string
	 */
	public static function restore_group_inner_container( $block_content, $block ) {
		return preg_match( '/^\s*<\w+\b[^>]*\bwp-block-group\b/', (string) $block_content )
			? \wp_restore_group_inner_container( $block_content, $block )
			: $block_content;
	}

	/**
	 * Load the gate's stylesheets and scripts on the canvas page.
	 *
	 * The canvas calls no `wp_head` and no `wp_footer`, so the gate's own CSS, the
	 * reader registration block's and the newspack-ui design system the two read
	 * from are all absent, and so is every script the form runs on. The gate
	 * renders as unstyled markup under the newsletter's email styles, and on a
	 * site with a captcha configured its sign-up cannot be completed: the
	 * registration block verifies the token before it reads the email address, and
	 * the token is written into the form by a script. This puts the tags that load
	 * the stylesheets into the head, and the tags that load the scripts where a
	 * page would print its footer.
	 *
	 * This is the canvas's own filter: the package applies it in
	 * `single-email-post-template.php` and nowhere else, and
	 * `Email_Editor::load_email_preview_template()` attaches the callback that
	 * renders the HTML to it at priority 10. So a callback at 11 sees the finished
	 * document, on the one route that is a web page. The renderer itself cannot
	 * host this: `Renderer::render()` is also what sends a newsletter to
	 * subscribers, and the post the renderer is given does not say which it is
	 * doing. `Renderer_Controller::get_rendering_post()` tells an email render
	 * apart, but it returns null for the package's own preview-email route
	 * (`POST woocommerce-email-editor/v1/send_preview_email`, which renders
	 * through the same `Send_Preview_Email::render_html()` the canvas uses) as
	 * well as for the canvas, so gate styles keyed on it would reach a real
	 * email.
	 *
	 * The tags go in as markup, after the CSS inliner has run, which is the only
	 * way a stylesheet survives: the renderer collects CSS into one `<style>`
	 * block, inlines it onto the elements and drops the block. The package keeps
	 * a `<!-- Forced Styles -->` marker at the end of the canvas template's head
	 * for the same reason, and fills it in after inlining with the `a:hover` rule
	 * no inliner can express. Inserting before `</head>` lands in the same place
	 * whether or not that marker was spent on the hover rule.
	 *
	 * That marker is for CSS, so the scripts get their own answer: they go in
	 * before `</body>`, which is where the page they belong to would have printed
	 * its footer, and which is what the deferred handles they carry expect. Both
	 * insertions go through {@see self::splice_before()}.
	 *
	 * @param mixed $html The rendered canvas document.
	 * @return mixed The document with the gate's assets in it.
	 */
	public static function add_gate_assets( $html ) {
		if ( ! is_string( $html ) ) {
			return $html;
		}
		// The gate ships in newspack-plugin, which this plugin has to work without;
		// `::class` resolves without autoloading. All three getters arrived together,
		// so they are guarded as the one unit they are.
		if (
			! method_exists( \Newspack\Content_Gate::class, 'get_gate_style_tags' )
			|| ! method_exists( \Newspack\Content_Gate::class, 'get_gate_script_tags' )
			|| ! method_exists( \Newspack\Content_Gate::class, 'get_gate_footer_markup' )
		) {
			return $html;
		}

		// The footer markup comes first because asking for it runs two renderers: a
		// style either of them grows an enqueue for still reaches the register while
		// the styles below are being collected, and would miss a register already
		// printed.
		$footer  = \Newspack\Content_Gate::get_gate_footer_markup();
		$styles  = \Newspack\Content_Gate::get_gate_style_tags();
		$scripts = \Newspack\Content_Gate::get_gate_script_tags();

		if ( '' !== trim( $styles ) ) {
			$html = self::splice_before(
				$html,
				'</head>',
				self::get_global_style_variables() . $styles . self::get_canvas_gate_corrections(),
				true
			);
		}

		// Where the page would have run `wp_footer`: the markup the gate's render
		// left for it, then the scripts that act on that markup.
		if ( '' !== trim( $footer . $scripts ) ) {
			$html = self::splice_before( $html, '</body>', $footer . $scripts );
		}

		return $html;
	}

	/**
	 * Insert markup into a document, before a closing tag.
	 *
	 * `substr_replace()`, because in a `preg_replace()` replacement string PCRE
	 * reads `$1` and `\1` as references to a capture group and drops them when the
	 * pattern has none. The markup here carries JSON that the publisher's own
	 * strings reach, through the labels the reader activation library and the
	 * registration block localize, so a price or a translation holding one of
	 * those sequences would come out of a regex replacement missing it, with
	 * nothing to say so.
	 *
	 * Which occurrence to take depends on the tag, so the caller says. A newsletter
	 * can hold a Custom HTML block, and a literal closing tag in the body copy falls
	 * after the document's real `</head>` and before its real `</body>`. The last
	 * `</body>` is therefore the document's own, and the first `</head>` is; either
	 * other choice drops the markup into the middle of the document.
	 *
	 * A document with no such tag gets the markup at the end. For the scripts that
	 * is the difference between a form a reader can submit and one whose
	 * submissions are refused for a captcha token that no script was there to
	 * write.
	 *
	 * @param string $html   The document.
	 * @param string $needle The closing tag to insert before.
	 * @param string $insert The markup to insert.
	 * @param bool   $first  Take the first occurrence; default the last.
	 *
	 * @return string The document, with the markup in it.
	 */
	public static function splice_before( string $html, string $needle, string $insert, bool $first = false ): string {
		if ( '' === $insert ) {
			return $html;
		}
		$at = $first ? stripos( $html, $needle ) : strripos( $html, $needle );
		if ( false === $at ) {
			return $html . $insert;
		}
		return substr_replace( $html, $insert, $at, 0 );
	}

	/**
	 * The site's global style custom properties, for the canvas document.
	 *
	 * A page WordPress serves carries these in its head, printed from the global
	 * stylesheet. This document is assembled without `wp_head`, so every
	 * `var( --wp--* )` in it resolves to nothing: the gate's buttons read the
	 * theme's accent color through one (see `Newspack_UI::colors_css_wrap()`), and
	 * a property that resolves to nothing takes the declaration using it down with
	 * it, leaving a button with no background at all.
	 *
	 * The variables alone. The rules the global stylesheet also holds would compete
	 * with the styles the renderer has inlined onto the newsletter's own elements,
	 * which are what an email reads. The variables also give values
	 * to the handful of references the renderer leaves behind in those inline
	 * styles, which it replaces only for variables the email's own theme.json
	 * declares (see the package's Variables_Postprocessor); on this page a browser
	 * can resolve the rest.
	 *
	 * @return string A style element, or '' when the theme has no global styles.
	 */
	private static function get_global_style_variables(): string {
		$variables = trim( (string) \wp_get_global_stylesheet( [ 'variables' ] ) );
		if ( '' === $variables ) {
			return '';
		}
		// The same string core's wp_add_inline_style() refuses, for the same reason:
		// this goes into the document as markup, and a closing tag inside it would end
		// the element early and spill the rest of the stylesheet onto the page as
		// text. A theme's own files feed this, so the content is a publisher's to
		// shape.
		if ( false !== stripos( $variables, '</style' ) ) {
			return '';
		}
		return '<style id="newspack-newsletters-canvas-variables">' . $variables . '</style>';
	}

	/**
	 * Corrections for markup the canvas styles as an email but a reader reads as a page.
	 *
	 * Two things a theme does for the gate on an ordinary page, which this
	 * document has no theme to do.
	 *
	 * The first is a box-sizing reset. newspack-ui sets `width: 100%` on a wide
	 * button and pads it on both sides, and reads the reset from the theme: both
	 * Newspack themes supply one, the block theme on `html` and every element
	 * under it, the classic theme on `button` itself. Content-box is the initial
	 * value, so without a reset a wide button in the reader-auth modals is its
	 * container's width plus its own padding, and runs past the dialog's edge.
	 *
	 * The second is which element the button styles belong on. The renderer puts
	 * the email theme's button styles on `.wp-block-button`, the wrapper, because
	 * in an email that element is the button (see the package's
	 * Theme_Controller::get_styles()). A gate layout's button block holds an
	 * anchor inside that wrapper, and the anchor carries the colors the layout
	 * asked for, so the wrapper arrives painted as a second button around the
	 * real one, and the anchor's color resolves to the wrapper's white. Taking the
	 * paint off the wrapper settles both: the anchor then inherits the gate's own
	 * text color.
	 *
	 * A layout's own colors win. The stock paywall's sign-in button is deliberately
	 * the inverse of the checkout button above it, so the site's button color is
	 * laid down under both the preset color classes and the renderer's inline
	 * styles, and a button that picked a color keeps it. One that picked none, like
	 * the checkout button, is the primary call to action and takes the site's.
	 *
	 * `!important` throughout, because the renderer has already inlined those
	 * styles onto the elements by the time this is spliced in, and an inline
	 * declaration is what an author stylesheet can otherwise not reach. This CSS
	 * reaches the canvas page alone; no email carries it.
	 *
	 * @return string A style element, or '' when it would carry nothing.
	 */
	private static function get_canvas_gate_corrections(): string {
		$css = '.newspack-ui,.newspack-ui *,.newspack-ui *::before,.newspack-ui *::after{box-sizing:border-box}';

		$css .= '.newspack-content-gate__gate .wp-block-button{'
			. 'background-color:transparent !important;'
			. 'border-radius:0 !important;'
			. 'border-width:0 !important;'
			. 'color:inherit !important;'
			. 'padding:0 !important}';

		// Shape for every button; color only where the layout picked none. The classic
		// theme keeps the publisher's button color on the block, not the element.
		$button = \wp_get_global_styles( [ 'elements', 'button' ] );
		$block  = \wp_get_global_styles()['blocks']['core/button']['color'] ?? [];
		$fill   = $block['background'] ?? $button['color']['background'] ?? '';
		$text   = $block['text'] ?? $button['color']['text'] ?? '';
		unset( $button['color'], $button['border']['width'] );
		$gate    = '.newspack-content-gate__gate';
		$link    = '.wp-block-button__link';
		$solid   = "$gate .wp-block-button:not(.is-style-outline) $link";
		$outline = "$gate .is-style-outline $link";

		// The classic theme sets its corner radius in its own stylesheet, not theme.json.
		$css .= "$gate $link{border-radius:5px}";
		$css .= \wp_style_engine_get_styles( $button, [ 'selector' => "$gate $link" ] )['css'] ?? '';
		$css .= "$gate $link{text-decoration:none !important}$solid{border:0}$outline{border:1px solid;background-color:transparent}";
		if ( $fill && $text ) {
			$css .= "$solid:not(.has-text-color.has-background){background-color:$fill}"
				. "$solid:not(.has-text-color){color:$text !important}"
				. "$outline:not(.has-text-color){color:$fill !important}";
		}

		// The layout a theme gives these blocks. `:where()` leaves a block's own gap
		// or margin in charge. The renderer inlines `display:block` on the badge.
		$space = 'var(--wp--preset--spacing--50,24px)';
		$css  .= "body :where($gate .is-layout-flex){display:flex;flex-wrap:wrap;align-items:center;gap:$space}"
			. "body :where($gate .is-layout-flex>*){margin:0}"
			. "body :where($gate>*+*,$gate :is(.is-layout-constrained,.is-layout-flow)>*+*){margin-block-start:$space}"
			// Matches the divider that block_styles.css draws 32px outside each column.
			. "$gate .wp-block-columns.is-style-borders{gap:64px}"
			. "$gate .align-items--baseline{align-items:baseline}"
			. "$gate .is-style-checked{list-style-type:'\\2713\\a0\\a0'}"
			. "$gate .newspack-ui__badge{display:inline-flex !important}";

		// Core's palette and gradient classes, nested so they reach only the gate.
		$css .= "$gate{" . \wp_get_global_stylesheet( [ 'presets' ] ) . '}';

		// A publisher's theme.json feeds the rules above, so the same guard as
		// get_global_style_variables(): a closing tag inside this would end the
		// element early and spill the rest onto the page as text.
		if ( false !== stripos( $css, '</style' ) ) {
			return '';
		}

		return '<style id="newspack-newsletters-canvas-gate-corrections">' . $css . '</style>';
	}

	/**
	 * Whether a template path is the package's front-end canvas.
	 *
	 * Matched on the file name so a copy of the package inside WooCommerce core,
	 * which lives at another path, counts too.
	 *
	 * @param mixed $template Template path.
	 * @return bool
	 */
	private static function is_canvas_template( $template ): bool {
		return is_string( $template ) && self::CANVAS_TEMPLATE === basename( $template );
	}

	/**
	 * The newsletter the package's canvas will render on this request, if any.
	 *
	 * Mirrors `Email_Editor::get_current_post()`, which reads `$_GET['post']`
	 * before the global post and takes the global when that argument is absent or
	 * resolves to 0 (see get_requested_post_id()), and then the package's own
	 * authorization check,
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
		$post_id    = self::get_requested_post_id();
		$newsletter = self::get_requested_newsletter();
		if ( ! $post_id && is_singular( \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT ) ) {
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
	 * behavior) instead of the package's bare email-preview template. With the flag on,
	 * maybe_use_theme_template() decides between the two. See the README (`Editor_Bootstrap`)
	 * for the full rationale.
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
