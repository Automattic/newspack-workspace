<?php
/**
 * Class Bootstrap Flag Gate Test
 *
 * @package Newspack_Newsletters
 */

use Newspack\Newsletters\Email_Renderers\Editor_Bootstrap;

/**
 * Guards that the newsletters CPT is opted into the WooCommerce Email Editor
 * package only when the WC renderer flag is on, so a flag-off site keeps the
 * legacy (MJML) front-end behavior for public newsletters.
 *
 * Regression (#564): the package boots unconditionally, and its opt-in used to be
 * unconditional too. Once the CPT is opted in, the package's `single_template`
 * filter (Email_Editor::load_email_preview_template) takes over the front end of a
 * *public* newsletter (one set for both email and web) — serving the package's bare
 * email-preview template (no theme header, footer or sidebar) instead of the theme's
 * standard single template. Gating the opt-in on `Feature_Flag::is_enabled()` (in
 * Editor_Bootstrap::add_post_type) closes that front-end path when the flag is off.
 *
 * Also guards the companion gate for the flag-*on* path. The package's canvas runs
 * no loop, so `fix_public_status()` never fires from `the_post` under it, and a
 * web-restricted newsletter left at `publish` served its body to anonymous readers.
 * `Editor_Bootstrap::enforce_public_status_gate()` runs that gate on
 * `template_redirect` ahead of the takeover.
 */
class Test_Bootstrap_Flag_Gate extends WP_UnitTestCase {

	/**
	 * The `add_post_type` filter is hooked inside init(); ensure the package is
	 * booted so `woocommerce_email_editor_post_types` reflects the opt-in.
	 */
	public function set_up() {
		parent::set_up();
		Editor_Bootstrap::init();
	}

	/**
	 * The newsletters CPT is present in `woocommerce_email_editor_post_types` only
	 * when the flag is on. The filter reads the flag lazily, so toggling it flips
	 * the opt-in without re-booting.
	 */
	public function test_cpt_opted_in_only_when_flag_on() {
		// Flag off (default): the CPT must not be opted in.
		$this->assertNotContains(
			\Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
			$this->opted_in_post_type_names(),
			'The newsletters CPT must not be opted into the WC email editor when the flag is off.'
		);

		// Flag on: the CPT is opted in, which is what engages the package's editor
		// and (for public newsletters) its front-end single_template takeover.
		add_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
		$this->assertContains(
			\Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
			$this->opted_in_post_type_names(),
			'The newsletters CPT must be opted into the WC email editor when the flag is on.'
		);
		remove_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
	}

	/**
	 * The package's front-end `single_template` takeover engages only when the flag is
	 * on. This asserts the exact thing the regression broke — the template resolved for a
	 * public newsletter — which the CPT-opt-in and block-visibility tests do not: a future
	 * package version that keyed its takeover off something other than
	 * `woocommerce_email_editor_post_types` would slip past them.
	 *
	 * `load_email_preview_template()` only registers a nested closure and returns a path
	 * (render_html() is not called at filter time), so the flag-on branch stays cheap.
	 */
	public function test_single_template_taken_over_only_when_flag_on() {
		$post_id = self::factory()->post->create(
			[
				'post_type'   => \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
				'post_status' => 'publish',
				'meta_input'  => [ 'is_public' => 1 ],
			]
		);
		// The package resolves the current post from the global; save/restore it.
		global $post;
		$previous_post = $post;
		$post          = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$theme_template = '/theme/single.php';

		// Flag off (default): the theme's single template is returned unchanged.
		$this->assertSame(
			$theme_template,
			apply_filters( 'single_template', $theme_template ),
			'Flag off: a public newsletter must keep the theme single template.'
		);

		// Flag on: the package's email-preview template takes over.
		add_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
		$resolved = apply_filters( 'single_template', $theme_template );
		remove_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
		$this->assertStringContainsString(
			'single-email-post-template.php',
			$resolved,
			'Flag on: the package email-preview template must take over the front end.'
		);

		$post = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * On the web front end (no active email render), `remove_visibility_hidden_block()`
	 * hides `email`-only blocks and keeps `web`-only and unmarked blocks.
	 *
	 * This is a characterization test of `remove_visibility_hidden_block()`, which the
	 * gate does not touch (the filter ran under the package template too, so email-only
	 * blocks were never the regression) — but it had no coverage anywhere before this PR,
	 * so it is worth pinning. The gate's actual behavior is asserted in
	 * test_single_template_taken_over_only_when_flag_on().
	 */
	public function test_email_only_blocks_hidden_on_web_front_end() {
		$post_id = self::factory()->post->create(
			[
				'post_type'   => \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
				'post_status' => 'publish',
			]
		);
		// remove_visibility_hidden_block() reads the CPT from the global post. Save
		// and restore it so the override doesn't leak into later tests.
		global $post;
		$previous_post = $post;
		$post          = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$email_block = [ 'attrs' => [ 'newsletterVisibility' => 'email' ] ];
		$web_block   = [ 'attrs' => [ 'newsletterVisibility' => 'web' ] ];
		$plain_block = [ 'attrs' => [] ];

		$this->assertSame(
			'',
			\Newspack_Newsletters::remove_visibility_hidden_block( 'EMAIL ONLY', $email_block ),
			'Email-only blocks must be hidden on the web front end.'
		);
		$this->assertSame(
			'WEB ONLY',
			\Newspack_Newsletters::remove_visibility_hidden_block( 'WEB ONLY', $web_block ),
			'Web-only blocks must render on the web front end.'
		);
		$this->assertSame(
			'UNMARKED',
			\Newspack_Newsletters::remove_visibility_hidden_block( 'UNMARKED', $plain_block ),
			'Unmarked blocks must render on the web front end.'
		);

		$post = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * The gate runs on `template_redirect` at priority 0.
	 *
	 * The package resolves its template after `template_redirect` has finished, so
	 * any priority would beat it. Priority 0 is about the other handlers on this
	 * hook: several in this tree redirect or buffer output (newspack-popups'
	 * `scrub_unsubstituted_donor_param` at 1, newspack-plugin's
	 * `Performance::process_output_html` at 10), and the gate has to decide before
	 * one of them ends the request.
	 */
	public function test_public_status_gate_is_hooked_before_other_handlers() {
		$this->assertSame(
			0,
			has_action( 'template_redirect', [ Editor_Bootstrap::class, 'enforce_public_status_gate' ] ),
			'The public-status gate must run on template_redirect at priority 0.'
		);
	}

	/**
	 * Content gate staging runs last on `template_include`, once the template core
	 * is about to include is final.
	 *
	 * Staging claims the gate's once-per-request render lock, so it has to read the
	 * template actually chosen. A callback that swaps the canvas out afterwards
	 * would otherwise leave the lock held while the theme serves a gated post whole.
	 */
	public function test_content_gate_staging_runs_last_on_template_include() {
		$this->assertSame(
			PHP_INT_MAX,
			has_filter( 'template_include', [ Editor_Bootstrap::class, 'stage_content_gate' ] ),
			'Content gate staging must run last on template_include.'
		);
		$this->assertFalse(
			has_filter( 'single_template', [ Editor_Bootstrap::class, 'stage_content_gate' ] ),
			'Staging must stay off single_template, which a later callback can still overrule.'
		);
		$this->assertFalse(
			has_action( 'template_redirect', [ Editor_Bootstrap::class, 'stage_content_gate' ] ),
			'Staging must stay off template_redirect, which fires for requests the canvas never renders.'
		);
	}

	/**
	 * Only the package's canvas template counts, wherever that copy of the package
	 * lives.
	 *
	 * @dataProvider canvas_template_paths
	 *
	 * @param mixed $template Template path.
	 * @param bool  $expected Whether it is the canvas.
	 */
	public function test_canvas_template_is_recognized_by_file_name( $template, bool $expected ) {
		$check = new \ReflectionMethod( Editor_Bootstrap::class, 'is_canvas_template' );
		$check->setAccessible( true );

		$this->assertSame( $expected, $check->invoke( null, $template ) );
	}

	/**
	 * Template paths and whether each is the canvas.
	 *
	 * @return array<string,array{0:mixed,1:bool}>
	 */
	public function canvas_template_paths(): array {
		return [
			'vendored package'     => [ '/plugins/newspack-newsletters/vendor/woocommerce/email-editor/src/Engine/Templates/single-email-post-template.php', true ],
			'copy in WooCommerce'  => [ '/plugins/woocommerce/packages/email-editor/src/Engine/Templates/single-email-post-template.php', true ],
			'theme single'         => [ '/themes/newspack-theme/single.php', false ],
			'theme newsletter'     => [ '/themes/newspack-theme/single-newspack_nl_cpt.php', false ],
			'similar name'         => [ '/themes/x/single-email-post-template.php.bak', false ],
			'null from a callback' => [ null, false ],
		];
	}

	/**
	 * Staging hands the resolved template back untouched.
	 *
	 * It is hooked to a filter for the side effect, so a return of anything else
	 * would decide the template for every single post on the site.
	 *
	 * This suite runs without newspack-plugin, so with the flag on the call still
	 * returns at the guard for an absent gate. The branch that reaches the gate
	 * returns the same variable, and nothing covers that return: this side has no
	 * gate to call, and the gate's own suite has no Editor_Bootstrap. Reading the
	 * four returns is what stands behind it.
	 */
	public function test_content_gate_staging_returns_the_template_unchanged() {
		add_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
		try {
			$this->assertSame(
				'/vendor/Templates/single-email-post-template.php',
				Editor_Bootstrap::stage_content_gate( '/vendor/Templates/single-email-post-template.php' ),
				'Staging must return the template path it was given.'
			);
		} finally {
			remove_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
		}
	}

	/**
	 * Route 1 holds when the `post` argument resolves to 0.
	 *
	 * The package turns a non-numeric or non-string argument into 0, and core's
	 * `get_post( 0 )` returns the global post, so the canvas renders the queried
	 * newsletter on each of these URLs. Its gate has to be staged there too, or
	 * appending one of them to a gated newsletter's permalink serves its whole body.
	 *
	 * @dataProvider post_arguments_that_resolve_to_zero
	 *
	 * @param mixed $argument The raw `post` argument.
	 */
	public function test_canvas_newsletter_falls_back_when_the_post_argument_resolves_to_zero( $argument ) {
		$post_id = $this->create_newsletter( [ 'is_public' => 1 ] );
		$this->go_to_newsletter( $post_id );
		$_GET['post'] = $argument;

		try {
			$this->assertSame( $post_id, $this->canvas_newsletter_id() );
		} finally {
			unset( $_GET['post'] );
		}
	}

	/**
	 * `post` arguments the package resolves to 0.
	 *
	 * @return array<string,array{0:mixed}>
	 */
	public function post_arguments_that_resolve_to_zero(): array {
		return [
			'zero'      => [ '0' ],
			'empty'     => [ '' ],
			'non-digit' => [ 'abc' ],
			'array'     => [ [ '1' ] ],
		];
	}

	/**
	 * Route 1 stands down for a negative `post` argument.
	 *
	 * `get_post()` returns null for a negative ID, so the package declines and the
	 * theme renders the newsletter. Staging there would claim the gate's
	 * once-per-request render lock for a canvas that never runs.
	 */
	public function test_canvas_newsletter_declines_a_negative_post_argument() {
		$post_id = $this->create_newsletter( [ 'is_public' => 1 ] );
		$this->go_to_newsletter( $post_id );
		$_GET['post'] = '-5';

		try {
			$this->assertNull( $this->canvas_newsletter_id() );
		} finally {
			unset( $_GET['post'] );
		}
	}

	/**
	 * Route 1: the newsletter handed to the gate is the queried one.
	 */
	public function test_canvas_newsletter_is_the_queried_newsletter() {
		$post_id = $this->create_newsletter( [ 'is_public' => 1 ] );
		$this->go_to_newsletter( $post_id );

		$this->assertSame( $post_id, $this->canvas_newsletter_id() );
	}

	/**
	 * Route 2: on another post's URL the newsletter handed to the gate is the one
	 * the `post` argument names, which the main query never sees.
	 */
	public function test_canvas_newsletter_is_the_one_named_by_the_query_argument() {
		$article_id    = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$newsletter_id = $this->create_newsletter( [ 'is_public' => 1 ] );
		$this->go_to( add_query_arg( 'p', $article_id, home_url( '/' ) ) );
		$_GET['post'] = (string) $newsletter_id;

		try {
			$this->assertSame( $newsletter_id, $this->canvas_newsletter_id() );
		} finally {
			unset( $_GET['post'] );
		}
	}

	/**
	 * A newsletter the package will decline is declined here too.
	 *
	 * This is the only authorization judgment in the file. The package renders a
	 * post that is publicly viewable or that this reader may read, so staging a
	 * gate for one it will not render would claim the render lock for nothing.
	 */
	public function test_canvas_newsletter_declines_one_the_reader_may_not_read() {
		$article_id    = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$newsletter_id = $this->create_newsletter( [ 'is_public' => 1 ] );
		wp_update_post(
			[
				'ID'          => $newsletter_id,
				'post_status' => 'draft',
			]
		);
		wp_set_current_user( 0 );
		$this->go_to( add_query_arg( 'p', $article_id, home_url( '/' ) ) );
		$_GET['post'] = (string) $newsletter_id;

		try {
			$this->assertNull( $this->canvas_newsletter_id() );
		} finally {
			unset( $_GET['post'] );
		}
	}

	/**
	 * The staging step stands down where Newspack's content gate is absent.
	 *
	 * This plugin works without newspack-plugin, which is where Content_Gate
	 * lives, and this suite runs without it. So the call has to be a no-op here,
	 * on the request shape that would otherwise reach the gate.
	 */
	public function test_content_gate_staging_is_a_no_op_without_the_gate() {
		$post_id = $this->create_newsletter( [ 'is_public' => 1 ] );
		$this->go_to_newsletter( $post_id );

		add_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
		try {
			Editor_Bootstrap::stage_content_gate( '/vendor/Templates/single-email-post-template.php' );
		} finally {
			remove_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
		}

		$this->assertSame(
			'publish',
			get_post_status( $post_id ),
			'Staging must leave the newsletter untouched when the content gate is not installed.'
		);
	}

	/**
	 * Flag on, newsletter's own permalink: a newsletter left at `publish` without
	 * `is_public` is corrected to `private`, so the package's takeover declines on the
	 * refreshed request and the post 404s for anonymous readers.
	 *
	 * A scheduled Email-only send is how a newsletter reaches that status: the
	 * `future` to `publish` transition goes through `wp_publish_post()` and only sends
	 * to the ESP, leaving the status at `publish`. With the flag on the package's
	 * canvas runs no loop, so the `the_post`-hooked gate never fired and the full body
	 * was served to anonymous readers.
	 */
	public function test_gate_corrects_a_web_restricted_newsletter_when_flag_on() {
		$post_id = $this->create_newsletter( [] );
		$this->go_to_newsletter( $post_id );

		$this->run_gate_without_exit( true );

		$this->assertSame(
			'private',
			get_post_status( $post_id ),
			'Flag on: a publish newsletter with is_public unset must be corrected to private.'
		);
	}

	/**
	 * Flag on, any other single post's URL with `?post=<newsletter-id>` appended: the
	 * newsletter is corrected, and the post the request asked for is left alone.
	 *
	 * Regression test for the route the first version of this gate missed.
	 * `Email_Editor::get_current_post()` reads `$_GET['post']` before the global post,
	 * and `post` is not a public query var, so the main query resolves the article and
	 * the package still renders the newsletter named in the query argument. Gating on
	 * the queried object alone left the exposure reachable by appending one parameter.
	 */
	public function test_gate_corrects_a_newsletter_named_by_the_post_query_argument() {
		$newsletter_id = $this->create_newsletter( [] );
		$article_id    = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		$this->go_to( add_query_arg( 'p', $article_id, home_url( '/' ) ) );
		$this->assertTrue( is_singular(), 'The main query must be on a single post.' );
		$_GET['post'] = (string) $newsletter_id;

		try {
			$this->run_gate_without_exit( true );
		} finally {
			unset( $_GET['post'] );
		}

		$this->assertSame(
			'private',
			get_post_status( $newsletter_id ),
			'Flag on: a newsletter named by ?post= must be corrected even from another post\'s URL.'
		);
		$this->assertSame(
			'publish',
			get_post_status( $article_id ),
			'The post the request asked for must be left alone.'
		);
	}

	/**
	 * A `?post=` argument reaches only the newsletter it names.
	 *
	 * Two web-restricted newsletters, one named by the argument: the named one is
	 * corrected and the other is left alone. That pins the post-type and id handling
	 * in `get_requested_newsletter()`, which asserting on a non-newsletter id cannot,
	 * since `fix_public_status()` re-validates the post type for itself.
	 */
	public function test_gate_reaches_only_the_newsletter_named_by_the_post_query_argument() {
		$named_id      = $this->create_newsletter( [] );
		$bystander_id  = $this->create_newsletter( [] );
		$article_id    = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		$this->go_to( add_query_arg( 'p', $article_id, home_url( '/' ) ) );
		$_GET['post'] = (string) $named_id;

		try {
			$this->run_gate_without_exit( true );
		} finally {
			unset( $_GET['post'] );
		}

		$this->assertSame(
			'private',
			get_post_status( $named_id ),
			'The newsletter named by ?post= must be corrected.'
		);
		$this->assertSame(
			'publish',
			get_post_status( $bystander_id ),
			'A newsletter the request did not name must be left alone.'
		);
	}

	/**
	 * Route 2 must not end the request: the reader asked for the article, so the
	 * newsletter is corrected and the request carries on.
	 *
	 * This is the one test that runs the gate WITHOUT the `wp_doing_cron` filter the
	 * others use, because suppressing the refresh is exactly what it has to assert.
	 * If route 2 ever passed `$refresh = true`, `fix_public_status()` would `exit`
	 * here and abort the PHPUnit run, the way `test-controlled-statuses.php` records
	 * for its own guard. The reader would then get a bodyless refresh in place of the
	 * article they asked for.
	 */
	public function test_gate_does_not_end_the_request_for_the_post_query_argument() {
		$newsletter_id = $this->create_newsletter( [] );
		$article_id    = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		$this->go_to( add_query_arg( 'p', $article_id, home_url( '/' ) ) );
		$_GET['post'] = (string) $newsletter_id;

		add_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
		try {
			Editor_Bootstrap::enforce_public_status_gate();
		} finally {
			remove_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
			unset( $_GET['post'] );
		}

		$this->assertSame(
			'private',
			get_post_status( $newsletter_id ),
			'Route 2 must correct the newsletter and let the request continue.'
		);
	}

	/**
	 * Flag on: a newsletter the author set for the web keeps its `publish` status. The
	 * gate closes the exposure without changing what a public newsletter does.
	 */
	public function test_gate_leaves_a_public_newsletter_published() {
		$post_id = $this->create_newsletter( [ 'is_public' => 1 ] );
		$this->go_to_newsletter( $post_id );

		$this->run_gate_without_exit( true );

		$this->assertSame(
			'publish',
			get_post_status( $post_id ),
			'Flag on: a newsletter marked public must stay published.'
		);
	}

	/**
	 * Flag off: the gate is a no-op. The package never takes the template over, the
	 * `the_post`-hooked gate runs inside the theme's loop as it always has, and this
	 * change adds nothing to a flag-off request.
	 */
	public function test_gate_is_a_no_op_when_flag_off() {
		$post_id = $this->create_newsletter( [] );
		$this->go_to_newsletter( $post_id );

		$this->run_gate_without_exit( false );

		$this->assertSame(
			'publish',
			get_post_status( $post_id ),
			'Flag off: the template_redirect gate must not touch the post status.'
		);
	}

	/**
	 * Run the gate with the refresh suppressed, so the assertion after it can run.
	 *
	 * `fix_public_status()` ends a genuine front-end page view with
	 * `header( 'Refresh:0' ); exit;`. Filtering `wp_doing_cron` takes the request out
	 * of that branch (see `Newspack_Newsletters::is_front_end_page_request()`), the
	 * same way `test-controlled-statuses.php` does. Note what this leaves uncovered:
	 * on the newsletter's own permalink the refresh is what protects the current
	 * request, while these tests assert only the status write.
	 *
	 * @param bool $flag_on Whether the WC renderer flag is on for this run.
	 * @return void
	 */
	private function run_gate_without_exit( bool $flag_on ) {
		if ( $flag_on ) {
			add_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
		}
		add_filter( 'wp_doing_cron', '__return_true' );
		try {
			Editor_Bootstrap::enforce_public_status_gate();
		} finally {
			remove_filter( 'wp_doing_cron', '__return_true' );
			if ( $flag_on ) {
				remove_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
			}
		}
	}

	/**
	 * A published newsletter, with whatever meta the caller needs.
	 *
	 * @param array $meta Meta to set on the post.
	 * @return int The post ID.
	 */
	private function create_newsletter( array $meta ): int {
		return self::factory()->post->create(
			[
				'post_type'   => \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
				'post_status' => 'publish',
				'meta_input'  => $meta,
			]
		);
	}

	/**
	 * Put the main query on a single newsletter, so `is_singular()` and
	 * `get_queried_object()` answer the way they do on a real front-end request.
	 *
	 * Queried by `post_type` + `p`. The test install's rewrite rules are not
	 * guaranteed to be flushed for the CPT, so a permalink lookup can 404.
	 *
	 * @param int $post_id The newsletter to query.
	 * @return void
	 */
	private function go_to_newsletter( int $post_id ) {
		$this->go_to(
			add_query_arg(
				[
					'post_type' => \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
					'p'         => $post_id,
				],
				home_url( '/' )
			)
		);
		$this->assertTrue(
			is_singular( \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT ),
			'The main query must be on a single newsletter for the gate to engage.'
		);
	}

	/**
	 * The ID of the newsletter staging would hand to the content gate.
	 *
	 * Read through reflection because this suite runs without newspack-plugin, so
	 * the public path stops at its own guard before it reaches the decision. The
	 * decision is the whole of what the newsletters side contributes.
	 *
	 * @return int|null The newsletter's ID, or null when the canvas renders none.
	 */
	private function canvas_newsletter_id(): ?int {
		$resolve = new \ReflectionMethod( Editor_Bootstrap::class, 'get_canvas_newsletter' );
		$resolve->setAccessible( true );
		$newsletter = $resolve->invoke( null );
		return $newsletter instanceof \WP_Post ? $newsletter->ID : null;
	}

	/**
	 * The names opted into the package's email post types via the filter.
	 *
	 * @return string[]
	 */
	private function opted_in_post_type_names(): array {
		$post_types = apply_filters( 'woocommerce_email_editor_post_types', [] );
		return is_array( $post_types ) ? array_column( $post_types, 'name' ) : [];
	}
}
