<?php
/**
 * Class Editor Bootstrap Test
 *
 * @package Newspack_Newsletters
 */

use Newspack\Newsletters\Email_Renderers\Editor_Bootstrap;

/**
 * Editor Bootstrap Test.
 *
 * Verifies that booting the WooCommerce Email Editor package registers the
 * wrapping block template for the newsletters CPT.
 */
class Test_Editor_Bootstrap extends WP_UnitTestCase {
	/**
	 * The wrapping block template is registered under the package's
	 * "{plugin_uri}//{slug}" identifier once the editor is bootstrapped.
	 */
	public function test_wrapping_template_is_registered() {
		$template_id = Editor_Bootstrap::TEMPLATE_NAMESPACE . '//' . Editor_Bootstrap::TEMPLATE_SLUG;
		$template    = get_block_template( $template_id );
		$this->assertNotNull( $template, 'Expected the Newspack newsletter wrapping template to be registered.' );
		$this->assertSame( Editor_Bootstrap::TEMPLATE_SLUG, $template->slug, 'Registered template slug should match the bootstrap slug.' );
	}

	/**
	 * The registered template opts the newsletters CPT in via its post_types.
	 */
	public function test_template_targets_newsletters_cpt() {
		$template_id = Editor_Bootstrap::TEMPLATE_NAMESPACE . '//' . Editor_Bootstrap::TEMPLATE_SLUG;
		$template    = get_block_template( $template_id );
		$this->assertNotNull( $template );
		$this->assertContains(
			\Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
			$template->post_types,
			'The wrapping template should be associated with the newsletters CPT.'
		);
	}

	/**
	 * The newsletter CPT remains public with its canonical labels after the package
	 * re-registers opted-in CPTs with email defaults — the `init:11` re-assertion must
	 * win over the package's `init:10` clobber.
	 *
	 * The re-assertion (and the package's clobber) only run when the flag is on, so force
	 * it on and drive the sequence directly: without the flag the package registers
	 * nothing at `init:10`, and this would pass trivially against the untouched Newspack
	 * registration rather than proving the guard works.
	 */
	public function test_canonical_cpt_args_remain_authoritative() {
		add_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );

		// Simulate the package's init:10 pass clobbering the CPT with email defaults
		// (public => false), then Newspack's flag-gated init:11 re-assertion restoring it.
		register_post_type( \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT, [ 'public' => false ] );
		Editor_Bootstrap::reassert_cpt_when_enabled();

		$post_type = get_post_type_object( \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT );
		$this->assertNotNull( $post_type, 'Newsletters CPT should be registered.' );
		$this->assertTrue( (bool) $post_type->public, 'Newsletters CPT should remain public after the package re-registers it.' );
		$expected_label = _x( 'Newsletters', 'post type general name', 'newspack-newsletters' );
		$this->assertSame( $expected_label, $post_type->labels->name, 'Newsletters CPT labels should remain authoritative after the package re-registers it.' );

		remove_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
	}

	/**
	 * With the gate present, the styles reach the head and the footer markup and
	 * the scripts reach the body, in that order.
	 *
	 * The getters and `splice_before()` are each covered on their own, and this is
	 * the step that joins them: the filter has to be attached, and
	 * `add_gate_assets()` has to ask for all three and place each one. Without
	 * this, dropping the `add_filter()` on the restricted path, or reducing
	 * `add_gate_assets()` to `return $html`, left every test green while the gate
	 * reached the reader with no scripts, which on a site with a captcha refuses
	 * every submission.
	 *
	 * Order is the point of most of these assertions. In the head, the corrections
	 * follow the gate's own stylesheets, because they override declarations those
	 * sheets and the renderer's inlining have already made. In the body, the
	 * scripts follow the footer markup they act on.
	 *
	 * A process of its own, because the rest of this suite pins the no-op path and
	 * needs the gate absent.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_gates_assets_land_where_the_document_wants_them() {
		require_once __DIR__ . '/../mocks/class-content-gate.php';

		$document = '<html><head><!-- Forced Styles --></head><body>Newsletter</body></html>';

		$spliced = Editor_Bootstrap::add_gate_assets( $document );

		$this->assertStringContainsString( '<!--gate-styles-->', $spliced, 'the stylesheets belong in the head' );
		$this->assertStringContainsString(
			'<!--gate-styles--><style id="newspack-newsletters-canvas-gate-corrections">',
			$spliced,
			'the corrections follow the gate stylesheets, which is what lets them override'
		);
		$this->assertStringContainsString( '</style></head>', $spliced, 'and the head ends with them' );
		$this->assertStringContainsString( '<!--gate-footer--><!--gate-scripts--></body>', $spliced, 'the scripts act on the markup the footer carries, so they follow it' );

		// Placing the assets is only half of it: nothing calls `add_gate_assets()`
		// unless staging attaches it to the canvas's own filter, on the restricted
		// path, at a priority that sees the finished document.
		$newsletter_id = self::factory()->post->create(
			[
				'post_type'   => \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
				'post_status' => 'publish',
			]
		);
		$_GET['post']  = (string) $newsletter_id;

		add_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
		try {
			Editor_Bootstrap::stage_content_gate( '/vendor/Templates/' . Editor_Bootstrap::CANVAS_TEMPLATE );
		} finally {
			remove_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
			unset( $_GET['post'] );
		}

		$this->assertSame(
			11,
			has_filter( 'woocommerce_email_editor_preview_post_template_html', [ Editor_Bootstrap::class, 'add_gate_assets' ] ),
			'staging a restricted newsletter must attach the asset filter after the callback that renders the document'
		);
	}


	/**
	 * The corrections paint both elements a gate layout uses as a button.
	 *
	 * Core's button element is `.wp-element-button, .wp-block-button__link`, and a
	 * gate layout uses both halves: the stock `wp:button` puts `wp-element-button`
	 * on its anchor, while `newspack-blocks/checkout-button` renders a `<button>`
	 * carrying `wp-block-button__link` alone. Naming only the first shipped a
	 * checkout button with no styling at all, because the wrapper rule takes away
	 * the paint the renderer put on `.wp-block-button`. Review caught it on a site
	 * whose paywall had a checkout button; the fixture it was built against had
	 * none, so nothing here failed.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_corrections_reach_the_checkout_buttons_element() {
		require_once __DIR__ . '/../mocks/class-content-gate.php';

		$spliced = Editor_Bootstrap::add_gate_assets( '<html><head></head><body>Newsletter</body></html>' );

		$start = strpos( $spliced, '<style id="newspack-newsletters-canvas-gate-corrections">' );
		$this->assertNotFalse( $start, 'the corrections are in the document' );
		$corrections = substr( $spliced, $start, strpos( $spliced, '</style>', $start ) - $start );

		$this->assertStringContainsString(
			'.wp-block-button__link',
			$corrections,
			"the checkout button's element is painted; it carries no wp-element-button class"
		);

		// The wrapper reset is what makes the line above load-bearing: it strips the
		// renderer's paint off `.wp-block-button`, so anything the rules miss is left
		// with the browser's default button chrome.
		$this->assertStringContainsString(
			'.newspack-content-gate__gate .wp-block-button{',
			$corrections,
			'the wrapper is still reset, which is why the buttons have to be painted'
		);

		// The checkout button picks no color of its own, so it reads the site's. The
		// sign-in button beside it picks one, and keeps it through a preset class the
		// canvas would otherwise be missing.
		$this->assertMatchesRegularExpression(
			'/:not\(\.is-style-outline\) \.wp-block-button__link:not\(\.has-text-color\.has-background\)\{background-color:/',
			$corrections,
			"the button rule carries a background, or the checkout button renders as the browser's own"
		);
		$this->assertMatchesRegularExpression(
			'/\.newspack-content-gate__gate\{.*\.has-[a-z0-9-]+-background-color\{[^}]*!important/s',
			$corrections,
			'the preset color classes are present and important, so a layout keeps the color it picked'
		);

		// The renderer inlines `color:inherit` on the anchor, so only an important
		// color gives a button that picked none the site's.
		$this->assertMatchesRegularExpression(
			'/:not\(\.is-style-outline\) \.wp-block-button__link:not\(\.has-text-color\)\{color:[^}]+!important/',
			$corrections,
			"a button with no text color of its own takes the site's"
		);
		$this->assertMatchesRegularExpression(
			'/\.is-style-outline \.wp-block-button__link\{border:1px solid;background-color:transparent/',
			$corrections,
			'an outline button keeps its border and is not filled in'
		);

		// The tiered paywalls lay their columns, prices and buttons out with flex.
		$this->assertStringContainsString(
			'.is-layout-flex){display:flex;',
			$corrections,
			'a flex layout is laid out as one, without a theme to say so'
		);
	}

	/**
	 * The email template's group renders as a table, and core's callback would open the
	 * classic-theme inner container in a group nested inside it instead.
	 */
	public function test_inner_container_skips_a_group_rendered_as_a_table() {
		$block = [ 'attrs' => [] ];
		$table = "<table><tr><td>\n<div class=\"wp-block-group\"><p>Price</p></div>\n<ul></ul></div>\n</td></tr></table></div>";
		$this->assertSame( $table, Editor_Bootstrap::restore_group_inner_container( $table, $block ) );

		$group = '<div class="wp-block-group"><p>Price</p></div>';
		$this->assertSame(
			wp_restore_group_inner_container( $group, $block ),
			Editor_Bootstrap::restore_group_inner_container( $group, $block ),
			'a real group still goes through core'
		);
	}

	/**
	 * The gate's stylesheets and scripts come from newspack-plugin, which this
	 * plugin works without and which this suite runs without. So on the request
	 * shape that would otherwise carry them, the document comes back as it went
	 * in.
	 *
	 * What the tags themselves hold is pinned on the other side of that
	 * boundary, in newspack-plugin's Test_Gate_Asset_Tags.
	 */
	public function test_gate_assets_are_a_no_op_without_the_gate() {
		$document = '<html><head><!-- Forced Styles --></head><body>Newsletter</body></html>';

		$this->assertSame( $document, Editor_Bootstrap::add_gate_assets( $document ) );
	}

	/**
	 * The package applies this filter with the post it is about to render, and
	 * its own callback replaces that with the HTML. A callback that runs before
	 * that one, or on a canvas the package left alone, is handed the post.
	 */
	public function test_gate_assets_hand_back_what_is_not_a_document() {
		$post = self::factory()->post->create_and_get();

		$this->assertSame( $post, Editor_Bootstrap::add_gate_assets( $post ) );
		$this->assertSame( '', Editor_Bootstrap::add_gate_assets( '' ) );
	}

	/**
	 * The document's own `</head>` is the first one, which is the opposite of the
	 * answer for `</body>` below.
	 *
	 * A newsletter can hold a Custom HTML block, and a literal closing tag in the
	 * body copy falls after the real `</head>`. Taking the last would put the
	 * stylesheets in the middle of the document, where the `<!-- Forced Styles -->`
	 * marker the placement is reasoned about is nowhere near them.
	 */
	public function test_splice_targets_the_first_head_tag() {
		$document = '<html><head><title>N</title></head><body>Copy saying &lt;/head&gt; as text: </head></body></html>';

		$spliced = Editor_Bootstrap::splice_before( $document, '</head>', '<link rel="stylesheet">', true );

		$this->assertSame( '<html><head><title>N</title><link rel="stylesheet"></head><body>Copy saying &lt;/head&gt; as text: </head></body></html>', $spliced );
	}

	/**
	 * The markup goes in immediately before the closing tag.
	 *
	 * Where the tags land is the whole of what this plugin contributes, and the
	 * getters that produce them live in newspack-plugin, so the insertion is
	 * tested on its own here.
	 */
	public function test_splice_puts_the_markup_before_the_closing_tag() {
		$spliced = Editor_Bootstrap::splice_before( '<html><head><title>N</title></head><body>B</body></html>', '</head>', '<link rel="stylesheet">' );

		$this->assertSame( '<html><head><title>N</title><link rel="stylesheet"></head><body>B</body></html>', $spliced );
	}

	/**
	 * The markup arrives as it was written, dollars and backslashes included.
	 *
	 * The script tags carry JSON that the publisher's own strings reach, through
	 * the labels the reader activation library and the registration block
	 * localize. A regex replacement would read `$1` in those as a reference to a
	 * capture group and drop it, so a price would reach the reader with the
	 * figure missing.
	 */
	public function test_splice_keeps_the_markup_it_was_given() {
		$script = '<script>var c = {"cta":"Subscribe for $5/month","also":"$0 \\1 ${2}","path":"C:\\\\x"};</script>';

		$spliced = Editor_Bootstrap::splice_before( '<html><body>B</body></html>', '</body>', $script );

		$this->assertStringContainsString( $script, $spliced );
	}

	/**
	 * The last closing tag in the document.
	 *
	 * A newsletter can hold a Custom HTML block, and a literal closing body tag
	 * in the body copy would otherwise take the scripts into the middle of the
	 * document, where the elements they look for do not exist yet.
	 */
	public function test_splice_targets_the_last_closing_tag() {
		$document = '<html><body>Copy saying &lt;/body&gt; as text: </body><!-- more --></body></html>';

		$spliced = Editor_Bootstrap::splice_before( $document, '</body>', '<script></script>' );

		$this->assertSame( '<html><body>Copy saying &lt;/body&gt; as text: </body><!-- more --><script></script></body></html>', $spliced );
	}

	/**
	 * No closing tag at all: the markup still reaches the document.
	 *
	 * Dropping the scripts would leave the gate's form looking ready while its
	 * submissions are refused for a captcha token that no script was there to
	 * write, which is a failure nothing on the page or in the log would explain.
	 */
	public function test_splice_appends_when_the_closing_tag_is_missing() {
		$spliced = Editor_Bootstrap::splice_before( '<div>Gate</div>', '</body>', '<script></script>' );

		$this->assertSame( '<div>Gate</div><script></script>', $spliced );
	}
}
