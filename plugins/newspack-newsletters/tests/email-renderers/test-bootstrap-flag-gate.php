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
	 * The gate runs on `template_redirect` at priority 0, ahead of anything that
	 * could render or redirect. The priority is part of the contract: the package
	 * resolves its template later in the same request, so a gate registered after
	 * another handler that emits output would be too late.
	 */
	public function test_public_status_gate_is_hooked_before_the_template_takeover() {
		$this->assertSame(
			0,
			has_action( 'template_redirect', [ Editor_Bootstrap::class, 'enforce_public_status_gate' ] ),
			'The public-status gate must run on template_redirect at priority 0.'
		);
	}

	/**
	 * Flag on: a newsletter left at `publish` without `is_public` is corrected to
	 * `private`, so the package's takeover declines on the refreshed request and the
	 * post 404s for anonymous readers.
	 *
	 * A scheduled Email-only send is how a newsletter reaches that status: the
	 * `future` to `publish` transition goes through `wp_publish_post()` and only
	 * sends to the ESP, leaving the status at `publish`. With the flag on the
	 * package's canvas runs no loop, so the `the_post`-hooked gate never fired and
	 * the full body was served to anonymous readers.
	 *
	 * `fix_public_status()` ends a real page view with `header( 'Refresh:0' ); exit;`.
	 * The `wp_doing_ajax` filter takes this request out of that branch (see
	 * `Newspack_Newsletters::is_front_end_page_request()`) so the assertion can run;
	 * the correction itself is what this test is about.
	 */
	public function test_gate_corrects_a_web_restricted_newsletter_when_flag_on() {
		$post_id = $this->create_newsletter( [] );
		$this->go_to_newsletter( $post_id );

		add_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
		add_filter( 'wp_doing_ajax', '__return_true' );
		Editor_Bootstrap::enforce_public_status_gate();
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );

		$this->assertSame(
			'private',
			get_post_status( $post_id ),
			'Flag on: a publish newsletter with is_public unset must be corrected to private.'
		);
	}

	/**
	 * Flag on: a newsletter the author set for the web keeps its `publish` status.
	 * The gate closes the exposure without changing what a public newsletter does.
	 */
	public function test_gate_leaves_a_public_newsletter_published() {
		$post_id = $this->create_newsletter( [ 'is_public' => 1 ] );
		$this->go_to_newsletter( $post_id );

		add_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
		add_filter( 'wp_doing_ajax', '__return_true' );
		Editor_Bootstrap::enforce_public_status_gate();
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );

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

		add_filter( 'wp_doing_ajax', '__return_true' );
		Editor_Bootstrap::enforce_public_status_gate();
		remove_filter( 'wp_doing_ajax', '__return_true' );

		$this->assertSame(
			'publish',
			get_post_status( $post_id ),
			'Flag off: the template_redirect gate must not touch the post status.'
		);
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
	 * The names opted into the package's email post types via the filter.
	 *
	 * @return string[]
	 */
	private function opted_in_post_type_names(): array {
		$post_types = apply_filters( 'woocommerce_email_editor_post_types', [] );
		return is_array( $post_types ) ? array_column( $post_types, 'name' ) : [];
	}
}
