<?php
/**
 * Class Editor Bootstrap Test
 *
 * @package Newspack_Newsletters
 */

use Newspack\Newsletters\Email_Renderers\Editor_Bootstrap;
use Newspack\Newsletters\Email_Renderers\Renderer_Controller;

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
	 * Staging a gated newsletter attaches the assets, keeps the gate light, and stops
	 * core's group callback from editing the gate.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_staging_a_gated_newsletter_attaches_the_gates_assets() {
		require_once __DIR__ . '/../mocks/class-content-gate.php';

		$this->assertNotFalse( has_filter( 'render_block_core/group', 'wp_restore_group_inner_container' ), 'Pre-condition: core hooks its callback.' );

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
			'the assets go in after the package renders the page at 10'
		);
		$this->assertFalse( \Newspack\Content_Gate::$rendered_dark, 'dark mode is off before the gate renders' );
		$this->assertFalse( has_filter( 'render_block_core/group', 'wp_restore_group_inner_container' ), "core's callback breaks tiered paywalls" );
	}

	/**
	 * Styles go at the end of the head with the corrections last, so they can override.
	 * Dialogs and scripts go at the end of the body.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_gates_assets_land_in_the_head_and_body() {
		require_once __DIR__ . '/../mocks/class-content-gate.php';

		$spliced = Editor_Bootstrap::add_gate_assets( '<html><head></head><body>Newsletter</body></html>' );

		$this->assertStringContainsString( '<!--gate-head--><style id="newspack-newsletters-canvas-gate-corrections">', $spliced );
		$this->assertStringContainsString( '</style></head>', $spliced );
		$this->assertStringContainsString( '<!--gate-body--></body>', $spliced );
	}

	/**
	 * The corrections style every kind of button a gate uses.
	 *
	 * The checkout button only has the `wp-block-button__link` class, so the rules have
	 * to target that one.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_corrections_style_the_gates_buttons() {
		require_once __DIR__ . '/../mocks/class-content-gate.php';

		// A style set on the Button block, which wins over the button element's.
		add_filter(
			'wp_theme_json_data_theme',
			function ( $theme_json ) {
				return $theme_json->update_with(
					[
						'version' => 3,
						'styles'  => [ 'blocks' => [ 'core/button' => [ 'border' => [ 'radius' => '13px' ] ] ] ],
					]
				);
			}
		);
		wp_clean_theme_json_cache();

		$spliced     = Editor_Bootstrap::add_gate_assets( '<html><head></head><body>Newsletter</body></html>' );
		$start       = strpos( $spliced, '<style id="newspack-newsletters-canvas-gate-corrections">' );
		$corrections = substr( $spliced, $start, strpos( $spliced, '</style>', $start ) - $start );

		$this->assertStringContainsString( '.newspack-content-gate__gate .wp-block-button{', $corrections, "the wrapper's email styles are cleared" );
		$this->assertMatchesRegularExpression(
			'/:not\(\.is-style-outline\) \.wp-block-button__link:not\(\.has-text-color\.has-background\)\{background-color:/',
			$corrections,
			"a button with no color of its own takes the site's"
		);
		$this->assertMatchesRegularExpression(
			'/:not\(\.is-style-outline\) \.wp-block-button__link:not\(\.has-text-color\)\{color:[^}]+!important/',
			$corrections,
			"its text color beats the renderer's inline one"
		);
		$this->assertMatchesRegularExpression(
			'/\.newspack-content-gate__gate\{.*\.has-[a-z0-9-]+-background-color\{[^}]*!important/s',
			$corrections,
			'a button that picked a palette color keeps it'
		);
		$this->assertMatchesRegularExpression(
			'/\.is-style-outline \.wp-block-button__link\{border:1px solid;background-color:transparent/',
			$corrections,
			'an outline button is not filled in'
		);
		$this->assertStringContainsString( 'border-radius:13px', $corrections, "the Button block's own shape is used" );
		$this->assertStringContainsString( '.is-layout-flex){display:flex;', $corrections, 'tiered paywalls need flex to lay out' );
	}

	/**
	 * Text in a gate is spaced despite the margins the renderer inlines on it.
	 *
	 * The rule finds those margins by their exact text, so this renders some: a package
	 * update that writes them differently would leave the text touching.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_corrections_space_the_gates_text() {
		require_once __DIR__ . '/../mocks/class-content-gate.php';

		$newsletter = self::factory()->post->create_and_get(
			[
				'post_type'    => \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
				'post_content' => '<!-- wp:html --><h3>Heading</h3><ul><li>Item</li></ul><p>One</p><p>Two</p><pre>Code</pre><!-- /wp:html -->',
			]
		);
		$rendered   = Renderer_Controller::render_wc( $newsletter );
		$spliced    = Editor_Bootstrap::add_gate_assets( '<html><head></head><body></body></html>' );

		foreach ( [ 'h3', 'ul' ] as $tag ) {
			$this->assertMatchesRegularExpression( "/<$tag style=\"[^\"]*margin-top: 0;/", $rendered );
		}
		$this->assertMatchesRegularExpression( '/<p style="[^"]*margin-top: 12px[^"]*">Two/', $rendered );
		$this->assertMatchesRegularExpression( '/<p style="(?![^"]*margin-top)[^"]*margin: 0;[^"]*">One/', $rendered );
		$this->assertMatchesRegularExpression( '/<pre style="(?![^"]*margin-top)[^"]*margin: 0;[^"]*">Code/', $rendered );

		$this->assertStringContainsString(
			">*+:is(:is(p,pre):not([style*=margin-top]),p[style*='margin-top: 12px'],:is(h1,h2,h3,h4,h5,h6,ul,ol)[style*='margin-top: 0;']):not([style*=margin-block])"
				. '{margin-block-start:var(--wp--preset--spacing--50,24px) !important}',
			$spliced
		);
		$this->assertStringContainsString( ".is-layout-flex>p[style*='margin-top: 12px']{margin-top:0 !important}", $spliced, 'the flex gap is enough' );
	}

	/**
	 * Without newspack-plugin, the document comes back unchanged.
	 */
	public function test_gate_assets_are_a_no_op_without_the_gate() {
		$document = '<html><head><!-- Forced Styles --></head><body>Newsletter</body></html>';

		$this->assertSame( $document, Editor_Bootstrap::add_gate_assets( $document ) );
	}

	/**
	 * The package's filter starts out with the post, not HTML, so anything that isn't a
	 * string passes through.
	 */
	public function test_gate_assets_hand_back_what_is_not_a_document() {
		$post = self::factory()->post->create_and_get();

		$this->assertSame( $post, Editor_Bootstrap::add_gate_assets( $post ) );
	}

	/**
	 * Markup lands before the document's own closing tag, unchanged.
	 *
	 * @dataProvider splice_cases
	 *
	 * @param string $document The document.
	 * @param string $needle   The closing tag.
	 * @param bool   $first    Whether to take the first occurrence.
	 * @param string $expected The document with `[X]` where the markup should land.
	 */
	public function test_splice_before( $document, $needle, $first, $expected ) {
		// A regex replacement would drop the dollar amounts and backslashes.
		$markup = '<script>var c = {"cta":"Subscribe for $5/month","also":"$0 \\1 ${2}"};</script>';

		$this->assertSame(
			str_replace( '[X]', $markup, $expected ),
			Editor_Bootstrap::splice_before( $document, $needle, $markup, $first )
		);
	}

	/**
	 * Documents to splice into. Newsletter copy can hold a literal closing tag.
	 *
	 * @return array[]
	 */
	public function splice_cases() {
		return [
			'first head tag, not the one in the copy' => [ '<head></head><body></head></body>', '</head>', true, '<head>[X]</head><body></head></body>' ],
			'last body tag, not the one in the copy'  => [ '<body>Copy</body> more</body>', '</body>', false, '<body>Copy</body> more[X]</body>' ],
			'no closing tag'                          => [ '<div>Gate</div>', '</body>', false, '<div>Gate</div>[X]' ],
		];
	}
}
