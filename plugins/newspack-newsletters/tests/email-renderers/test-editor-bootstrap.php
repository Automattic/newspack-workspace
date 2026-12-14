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
