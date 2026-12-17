<?php
/**
 * Class Social Links Block Renderer Test
 *
 * @package Newspack_Newsletters
 */

use Newspack\Newsletters\Email_Renderers\Editor_Bootstrap;
use Newspack\Newsletters\Email_Renderers\Renderer_Controller;

/**
 * Social links block (core/social-links) email render tests.
 *
 * Key audit finding: vanilla WP emits inline `<svg>` icons that Gmail/Outlook strip,
 * leaving empty links — the package emits hosted PNG `<img>` icons instead. The
 * Newspack override adds inter-icon spacing and maps `justifyContent` to alignment.
 */
class Test_Social_Links extends WP_UnitTestCase {
	/**
	 * Boot the WC editor package so render_wc() can render newsletters.
	 */
	public function set_up() {
		parent::set_up();
		Editor_Bootstrap::init();
	}

	/**
	 * Render newsletter content through the WC engine.
	 *
	 * @param string $content Block markup for the newsletter body.
	 * @return string Rendered email HTML.
	 */
	private function render_newsletter( string $content ): string {
		$post_id = self::factory()->post->create(
			[
				'post_type'    => \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
				'post_status'  => 'draft',
				'post_title'   => 'Social links test newsletter',
				'post_content' => $content,
			]
		);
		return Renderer_Controller::render_wc( get_post( $post_id ) );
	}

	/**
	 * Social links render as hosted PNG icons, not inline SVG — Gmail and Outlook strip inline SVG,
	 * leaving empty links. The package emits `<img>` PNG icons instead, which is correct for email.
	 */
	public function test_social_links_render_png_icons_not_svg() {
		$content = '<!-- wp:social-links --><ul class="wp-block-social-links"><!-- wp:social-link {"url":"https://twitter.com/x","service":"twitter"} /--><!-- wp:social-link {"url":"https://facebook.com/x","service":"facebook"} /--></ul><!-- /wp:social-links -->';
		$html    = $this->render_newsletter( $content );

		$this->assertStringNotContainsString( '<svg', $html, 'Expected social icons to render as <img>, never stripped-by-email <svg>.' );
		$this->assertMatchesRegularExpression( '#<img[^>]+src="[^"]*/icons/twitter/twitter-white\.png"#', $html, 'Expected a hosted Twitter PNG icon.' );
		$this->assertMatchesRegularExpression( '#<img[^>]+src="[^"]*/icons/facebook/facebook-white\.png"#', $html, 'Expected a hosted Facebook PNG icon.' );
		// process_links() appends UTM params (parity with MJML), so hrefs carry the
		// destination plus query params rather than the bare URL.
		$this->assertMatchesRegularExpression( '#href="https://twitter\.com/x[^"]*"#', $html, 'Expected the Twitter link href to survive.' );
		$this->assertMatchesRegularExpression( '#href="https://facebook\.com/x[^"]*"#', $html, 'Expected the Facebook link href to survive.' );
	}

	/**
	 * Social links render service labels when showLabels is enabled. No override needed.
	 */
	public function test_social_links_render_labels_when_enabled() {
		$content = '<!-- wp:social-links {"showLabels":true} --><ul class="wp-block-social-links has-visible-labels"><!-- wp:social-link {"url":"https://twitter.com/x","service":"twitter","label":"Follow us"} /--></ul><!-- /wp:social-links -->';
		$html    = $this->render_newsletter( $content );
		$this->assertStringContainsString( 'Follow us', $html, 'Expected the custom social link label to render.' );
	}

	/**
	 * The Newspack override adds its horizontal margin to each social icon pill.
	 */
	public function test_social_links_icons_are_spaced() {
		$html  = $this->render_newsletter( $this->two_icons() );
		$pills = $this->pill_styles( $html );

		$this->assertCount( 2, $pills, 'The newsletter rendered both icon pills: ' . $html );
		foreach ( $pills as $index => $pill ) {
			$this->assertMatchesRegularExpression(
				'/margin-left:\s*6px;\s*margin-right:\s*6px;/',
				$pill,
				'Icon ' . ( $index + 1 ) . ' carries 6px on each side, so adjacent icons sit 12px apart: ' . $pill
			);
			$this->assertPackageMarginIsGone( $pill, $index );
		}
	}

	/**
	 * The gap Outlook reads matches the gap every other client reads.
	 *
	 * Outlook's Word engine applies no margin to the pill, so the package puts the gap on an
	 * Outlook-only table cell as padding and sets it to 16px, where the pill margins add up
	 * to 12px. Reading the margins alone would miss this, which is how the old assertion
	 * passed while the icons sat 22px apart in every client.
	 */
	public function test_social_links_outlook_gap_matches_the_margins() {
		$html = $this->render_newsletter( $this->two_icons() );

		$this->assertStringContainsString(
			'<!--[if mso | IE]><td style="padding-left: 12px;"><![endif]-->',
			$html,
			'The Outlook gap cell carries the same 12px the pill margins add up to.'
		);
		$this->assertDoesNotMatchRegularExpression(
			'/<!--\[if mso \| IE\]><td\b[^>]*padding-(?:left|right):\s*(?!12px)\d+px;/',
			$html,
			'No Outlook gap cell carries a padding other than ours: ' . $html
		);
	}


	/**
	 * A right-to-left newsletter carries the gap on the right, on both surfaces.
	 *
	 * The package picks the side from the rendering context, so both the pill margin and the
	 * Outlook cell switch to `right`. Both replacements carry the side through from what they
	 * matched, and a regression that hardcoded `left` would pass every other test here.
	 */
	public function test_social_links_gap_follows_the_text_direction() {
		$to_rtl = static function () {
			return 'he_IL';
		};
		add_filter( 'locale', $to_rtl );
		$GLOBALS['wp_locale']->text_direction = 'rtl';

		try {
			$html = $this->render_newsletter( $this->two_icons() );
		} finally {
			$GLOBALS['wp_locale']->text_direction = 'ltr';
			remove_filter( 'locale', $to_rtl );
		}

		$this->assertStringContainsString(
			'<!--[if mso | IE]><td style="padding-right: 12px;"><![endif]-->',
			$html,
			'The Outlook gap cell carries 12px on the right: ' . $html
		);
		foreach ( $this->pill_styles( $html ) as $index => $pill ) {
			$this->assertPackageMarginIsGone( $pill, $index );
		}
	}

	/**
	 * Two social icons, enough for one gap between them.
	 *
	 * @return string Block markup.
	 */
	private function two_icons(): string {
		return '<!-- wp:social-links --><ul class="wp-block-social-links"><!-- wp:social-link {"url":"https://twitter.com/x","service":"twitter"} /--><!-- wp:social-link {"url":"https://facebook.com/x","service":"facebook"} /--></ul><!-- /wp:social-links -->';
	}

	/**
	 * The style attribute of each icon pill in a rendered email.
	 *
	 * @param string $html Rendered email HTML.
	 * @return string[] One style attribute per pill, in document order.
	 */
	private function pill_styles( string $html ): array {
		preg_match_all( '/style="([^"]*display:\s*inline-table[^"]*)"/', $html, $matches );

		return $matches[1];
	}

	/**
	 * Assert the package's own gap margin is gone from a pill.
	 *
	 * A pill used to carry two declarations of one property, ours and the package's 16px,
	 * and only the package's survived into the shipped email, which is how the icons came to
	 * sit 22px apart. Asserting our own value is present passes either way; asserting the
	 * package's is absent is what catches it.
	 *
	 * @param string $pill  The pill's style attribute.
	 * @param int    $index The pill's position, for the failure message.
	 */
	private function assertPackageMarginIsGone( string $pill, int $index ) {
		$this->assertDoesNotMatchRegularExpression(
			'/margin-(?:left|right):\s*(?!6px)\d+px;/',
			$pill,
			'Icon ' . ( $index + 1 ) . ' carries no horizontal margin other than ours: ' . $pill
		);
	}

	/**
	 * A centered social-links row carries text-align:center — the override maps justifyContent to
	 * textAlign since the package only reads textAlign/align for alignment.
	 */
	public function test_social_links_center_justification_is_applied() {
		$content = '<!-- wp:social-links {"layout":{"type":"flex","justifyContent":"center"}} --><ul class="wp-block-social-links"><!-- wp:social-link {"url":"https://twitter.com/x","service":"twitter"} /--></ul><!-- /wp:social-links -->';
		$html    = $this->render_newsletter( $content );
		$this->assertMatchesRegularExpression( '/text-align:\s*center/', $html, 'Expected the centered social row to carry text-align:center.' );
	}

	/**
	 * A right-justified social row carries text-align:right.
	 */
	public function test_social_links_right_justification_is_applied() {
		$content = '<!-- wp:social-links {"layout":{"type":"flex","justifyContent":"right"}} --><ul class="wp-block-social-links"><!-- wp:social-link {"url":"https://twitter.com/x","service":"twitter"} /--></ul><!-- /wp:social-links -->';
		$html    = $this->render_newsletter( $content );
		$this->assertMatchesRegularExpression( '/text-align:\s*right/', $html, 'Expected the right-justified social row to carry text-align:right.' );
	}

	/**
	 * An explicit textAlign is not overridden by justifyContent — the override only
	 * maps justifyContent when textAlign is unset.
	 */
	public function test_social_links_explicit_textalign_wins_over_justify() {
		$content = '<!-- wp:social-links {"textAlign":"right","layout":{"type":"flex","justifyContent":"center"}} --><ul class="wp-block-social-links"><!-- wp:social-link {"url":"https://twitter.com/x","service":"twitter"} /--></ul><!-- /wp:social-links -->';
		$html    = $this->render_newsletter( $content );
		$this->assertMatchesRegularExpression( '/text-align:\s*right/', $html, 'Expected the explicit textAlign=right to win over justifyContent=center.' );
	}

	/**
	 * Icon dimensions are bare integers, so Outlook sizes the icons.
	 *
	 * HTML `width`/`height` take a number of pixels, and the package emits a CSS
	 * length (`width="24px"`). Browsers read the leading number. Outlook's Word
	 * engine discards the value and draws the icon at its intrinsic size, which for
	 * the package's own PNGs is 96px, four times the intended 24px: what Outlook
	 * Windows (classic) showed in the NPPD-1975 review. The legacy MJML renderer
	 * emits `width="24"` and sizes correctly there.
	 */
	public function test_social_icon_dimensions_are_bare_integers() {
		$content = '<!-- wp:social-links --><ul class="wp-block-social-links"><!-- wp:social-link {"url":"https://twitter.com/x","service":"twitter"} /--></ul><!-- /wp:social-links -->';
		$icon    = $this->twitter_icon_tag( $this->render_newsletter( $content ) );

		$this->assertMatchesRegularExpression( '/\bwidth="24"/', $icon, 'Expected a bare integer width of 24 on the icon: ' . $icon );
		$this->assertMatchesRegularExpression( '/\bheight="24"/', $icon, 'Expected a bare integer height of 24 on the icon: ' . $icon );
	}

	/**
	 * Logos-only rows get bare integers too, although style_icons() returns early for them.
	 */
	public function test_social_icon_dimensions_are_bare_integers_for_logos_only() {
		$content = '<!-- wp:social-links {"className":"is-style-logos-only"} --><ul class="wp-block-social-links is-style-logos-only"><!-- wp:social-link {"url":"https://twitter.com/x","service":"twitter"} /--></ul><!-- /wp:social-links -->';
		$icon    = $this->twitter_icon_tag( $this->render_newsletter( $content ) );

		$this->assertMatchesRegularExpression( '/\bwidth="24"/', $icon, 'Expected a bare integer width of 24 on a logos-only icon: ' . $icon );
		$this->assertMatchesRegularExpression( '/\bheight="24"/', $icon, 'Expected a bare integer height of 24 on a logos-only icon: ' . $icon );
	}

	/**
	 * The Twitter icon's `<img>` tag from a rendered email.
	 *
	 * Anchored on the icon `src` so the open-tracking pixel, which every newsletter
	 * carries as `<img width="1" height="1">`, cannot satisfy the assertion.
	 *
	 * @param string $html Rendered email HTML.
	 * @return string The icon's `<img>` tag.
	 */
	private function twitter_icon_tag( string $html ): string {
		preg_match( '#<img\b[^>]*src="[^"]*/icons/twitter/[^"]*"[^>]*>#', $html, $matches );
		$icon = $matches[0] ?? '';
		$this->assertNotSame( '', $icon, 'No Twitter icon in the rendered email.' );
		return $icon;
	}
}
