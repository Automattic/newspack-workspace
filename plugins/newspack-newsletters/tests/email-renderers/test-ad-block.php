<?php
/**
 * Class Ad Block Renderer Test
 *
 * @package Newspack_Newsletters
 */

use Newspack\Newsletters\Email_Renderers\Editor_Bootstrap;
use Newspack\Newsletters\Email_Renderers\Renderer_Controller;
use Newspack_Newsletters\Ads;

/**
 * Ad block renderer tests.
 *
 * The `newspack-newsletters/ad` block has no save output, so without a custom renderer the WC
 * package silently drops ads. Covers manual ad blocks, auto-insertion via the
 * `newspack_newsletters_newsletter_content` filter, and guards (type check, expiry, cycle detection).
 */
class Test_Ad_Block extends WP_UnitTestCase {

	/**
	 * Title of the newsletter the tests render the ad inside.
	 *
	 * Shared so the assertions that the ad's own campaign is not the newsletter's cannot
	 * drift from the post that gets created.
	 */
	private const NEWSLETTER_TITLE = 'Ad block test newsletter';
	/**
	 * Boot the WC editor package so render_wc() can render newsletters.
	 */
	public function set_up() {
		parent::set_up();
		Editor_Bootstrap::init();
		// Pin the provider off. `Newspack_Newsletters::$provider` is a process-lifetime static
		// that other test files set and never clear, and the campaign name a link carries
		// depends on it, so leaving it as found makes these assertions depend on run order.
		\Newspack_Newsletters::set_service_provider( '' );
		// Same for the processed-links register, which these tests read as well as write: a
		// link another test tagged would make this one's first pass a second pass.
		\Newspack_Newsletters_Renderer::reset_processed_links();
	}

	/**
	 * Force the provider off, the state every test in this file starts from.
	 */
	public function tear_down() {
		\Newspack_Newsletters::set_service_provider( '' );
		delete_option( 'newspack_newsletters_service_provider' );
		parent::tear_down();
	}

	// ------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------

	/**
	 * Create a minimal ad CPT post with no date meta (so is_ad_active() returns true).
	 *
	 * @param string $ad_text Text in the ad paragraph.
	 * @return \WP_Post
	 */
	private function create_ad_post( string $ad_text ): \WP_Post {
		$post_id = self::factory()->post->create(
			[
				'post_type'    => Ads::CPT,
				'post_status'  => 'publish',
				'post_title'   => 'Test Ad',
				'post_content' => '<!-- wp:paragraph --><p>' . esc_html( $ad_text ) . '</p><!-- /wp:paragraph -->',
			]
		);
		return get_post( $post_id );
	}

	/**
	 * Create an ad whose link has a recognizable destination.
	 *
	 * @param string $title Ad title, which becomes the ad's `utm_campaign`.
	 * @return int The ad post ID.
	 */
	private function create_ad_with_link( string $title ): int {
		return self::factory()->post->create(
			[
				'post_type'    => Ads::CPT,
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => '<!-- wp:paragraph --><p><a href="https://example.com/advert-destination">Advertiser</a></p><!-- /wp:paragraph -->',
			]
		);
	}

	/**
	 * The href of the ad's own link, from a rendered email.
	 *
	 * Click tracking proxies the link through the click endpoint and carries the destination
	 * in a query parameter, so the path survives either way.
	 *
	 * @param string $html Rendered email HTML.
	 * @return string The href, or an empty string when the ad link is missing.
	 */
	private function ad_link_href( string $html ): string {
		preg_match_all( '/href="([^"]*)"/', $html, $matches );
		foreach ( $matches[1] as $href ) {
			if ( false !== strpos( $href, 'advert-destination' ) ) {
				return $href;
			}
		}
		return '';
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
				'post_title'   => self::NEWSLETTER_TITLE,
				'post_content' => $content,
			]
		);
		return Renderer_Controller::render_wc( get_post( $post_id ) );
	}

	// ------------------------------------------------------------------
	// Manual ad blocks (adId set to a specific post ID)
	// ------------------------------------------------------------------

	/**
	 * A manually-placed ad block renders the ad post's content — without the override the WC package
	 * receives empty block content and silently drops the ad.
	 */
	public function test_manual_ad_block_renders_ad_content() {
		$ad_post    = $this->create_ad_post( 'BUY OUR PRODUCT' );
		$newsletter = '<!-- wp:newspack-newsletters/ad {"adId":"' . $ad_post->ID . '"} /-->';

		$html = $this->render_newsletter( $newsletter );

		$this->assertStringContainsString(
			'BUY OUR PRODUCT',
			$html,
			'Expected the ad post paragraph text to appear in the rendered newsletter HTML.'
		);
	}

	/**
	 * An ad block with an unresolvable post ID renders nothing (not fatal) — surrounding content is unaffected.
	 */
	public function test_ad_block_with_unknown_id_renders_empty() {
		$newsletter = '<!-- wp:paragraph --><p>Before ad.</p><!-- /wp:paragraph -->'
			. '<!-- wp:newspack-newsletters/ad {"adId":"9999999"} /-->'
			. '<!-- wp:paragraph --><p>After ad.</p><!-- /wp:paragraph -->';

		$html = $this->render_newsletter( $newsletter );

		// The surrounding paragraphs must render; the ad renders empty, not fatal.
		$this->assertStringContainsString( 'Before ad.', $html, 'Expected pre-ad paragraph to render.' );
		$this->assertStringContainsString( 'After ad.', $html, 'Expected post-ad paragraph to render.' );
		$this->assertStringNotContainsString( '9999999', $html, 'Expected the bad ad ID not to appear in the output.' );
	}

	/**
	 * Rendering an ad block marks it as inserted for impression tracking and de-duplication,
	 * mirroring what the MJML renderer does via Ads::mark_ad_inserted().
	 */
	public function test_manual_ad_block_marks_ad_as_inserted() {
		$ad_post = $this->create_ad_post( 'Marked Ad' );
		$newsletter_id = self::factory()->post->create(
			[
				'post_type'    => \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
				'post_status'  => 'draft',
				'post_title'   => 'Mark test newsletter',
				'post_content' => '<!-- wp:newspack-newsletters/ad {"adId":"' . $ad_post->ID . '"} /-->',
			]
		);

		Renderer_Controller::render_wc( get_post( $newsletter_id ) );

		$this->assertTrue(
			Ads::is_ad_inserted( $newsletter_id, $ad_post->ID ),
			'Expected the ad to be marked as inserted after rendering.'
		);
	}

	// ------------------------------------------------------------------
	// Auto-insertion via newspack_newsletters_newsletter_content filter
	// ------------------------------------------------------------------

	/**
	 * Auto-inserted ads appear in the WC-rendered email via the `newspack_newsletters_newsletter_content`
	 * filter — render_wc() must apply this filter before passing content to the WC renderer.
	 */
	public function test_auto_inserted_ad_renders_in_wc_output() {
		$ad_post = $this->create_ad_post( 'AUTO INSERTED AD TEXT' );

		// Newsletter with no manual ad block — auto-insertion should fire.
		$newsletter_id = self::factory()->post->create(
			[
				'post_type'    => \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
				'post_status'  => 'draft',
				'post_title'   => 'Auto-insert test newsletter',
				'post_content' => '<!-- wp:paragraph --><p>Article content.</p><!-- /wp:paragraph -->',
			]
		);

		$html = Renderer_Controller::render_wc( get_post( $newsletter_id ) );

		$this->assertStringContainsString(
			'AUTO INSERTED AD TEXT',
			$html,
			'Expected auto-inserted ad content to appear in the WC-rendered newsletter.'
		);
	}

	/**
	 * Auto-inserted ads render even with a cold post cache — guards the regression where the old
	 * cache-swap approach used wp_cache_replace(), which is a no-op on a missing key and silently dropped ads.
	 */
	public function test_auto_inserted_ad_renders_on_cold_post_cache() {
		$this->create_ad_post( 'COLD CACHE AD TEXT' );

		$newsletter_id = self::factory()->post->create(
			[
				'post_type'    => \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
				'post_status'  => 'draft',
				'post_title'   => 'Cold cache newsletter',
				'post_content' => '<!-- wp:paragraph --><p>Article content.</p><!-- /wp:paragraph -->',
			]
		);

		$newsletter = get_post( $newsletter_id );
		// Force the package's internal get_post() to miss the cache and read the
		// canonical (un-injected) content from the database.
		clean_post_cache( $newsletter_id );
		wp_cache_delete( $newsletter_id, 'posts' );

		$html = Renderer_Controller::render_wc( $newsletter );

		$this->assertStringContainsString(
			'COLD CACHE AD TEXT',
			$html,
			'Expected the auto-inserted ad to render even with a cold post cache.'
		);
	}

	// ------------------------------------------------------------------
	// Link tracking
	// ------------------------------------------------------------------

	/**
	 * Ad links are routed through click tracking — the WC ad renderer runs the ad's HTML
	 * through process_links() with the ad's own post context, so ad URLs are proxied through
	 * the click endpoint, mirroring the MJML ad path. Click tracking only proxies ad links.
	 */
	public function test_ad_links_are_click_tracked() {
		update_option( 'newspack_newsletters_use_click_tracking', '1' );
		$ad_id = self::factory()->post->create(
			[
				'post_type'    => Ads::CPT,
				'post_status'  => 'publish',
				'post_title'   => 'Tracked Ad',
				'post_content' => '<!-- wp:paragraph --><p><a href="https://example.com/deal">Advertiser</a></p><!-- /wp:paragraph -->',
			]
		);

		$html = $this->render_newsletter( '<!-- wp:newspack-newsletters/ad {"adId":"' . $ad_id . '"} /-->' );

		delete_option( 'newspack_newsletters_use_click_tracking' );
		$this->assertStringContainsString(
			'np_newsletters_click',
			$html,
			'Ad links must be proxied through the click endpoint for tracking.'
		);
	}

	/**
	 * An ad link carries the ad's UTM parameters and none of the newsletter's.
	 *
	 * The ad block tags its links with the ad post, and the newsletter's own pass runs later
	 * over the finished HTML. The second pass is meant to skip what the first already did,
	 * and the register holding that promise was keyed on the literal URL while the CSS
	 * inliner rewrote the separators in between, so every ad link was tagged twice. A tool
	 * reading the last `utm_campaign` then credits the newsletter for a click on the ad
	 * (NPPD-2806). Counting the parameter is what catches this: the ad's own value is present
	 * either way.
	 */
	public function test_an_ad_link_carries_only_the_ads_utm_parameters() {
		update_option( 'newspack_newsletters_use_click_tracking', '0' );
		$ad_id = $this->create_ad_with_link( 'Untracked Ad' );

		$html = $this->render_newsletter( '<!-- wp:newspack-newsletters/ad {"adId":"' . $ad_id . '"} /-->' );

		delete_option( 'newspack_newsletters_use_click_tracking' );
		$href = $this->ad_link_href( $html );
		$this->assertNotSame( '', $href, 'The newsletter rendered the ad link: ' . $html );
		$this->assertSame(
			1,
			substr_count( $href, 'utm_campaign=' ),
			'An ad link carries one campaign: ' . $href
		);
		$this->assertStringNotContainsString(
			rawurlencode( self::NEWSLETTER_TITLE ),
			$href,
			'The one campaign on an ad link is not the newsletter: ' . $href
		);
	}

	/**
	 * The same, on a site that has an ESP configured.
	 *
	 * With a provider set the first pass writes the ESP's `*|EMAIL|*` merge tag into the
	 * redirect address, and the second pass reads those pipes back percent-encoded. Keying
	 * the register on the written form let this link miss it on every site that sends, while
	 * the no-provider case above passed, so this is the shape that has to be pinned.
	 */
	public function test_a_click_tracked_ad_link_with_an_esp_carries_no_newsletter_campaign() {
		\Newspack_Newsletters::set_service_provider( 'mailchimp' );
		update_option( 'newspack_newsletters_use_click_tracking', '1' );
		$ad_id = $this->create_ad_with_link( 'Esp Ad' );

		$html = $this->render_newsletter( '<!-- wp:newspack-newsletters/ad {"adId":"' . $ad_id . '"} /-->' );

		delete_option( 'newspack_newsletters_use_click_tracking' );
		$href = $this->ad_link_href( $html );
		$this->assertNotSame( '', $href, 'The newsletter rendered the ad link: ' . $html );
		$this->assertStringContainsString( 'EMAIL', $href, 'The redirect carries the ESP merge tag: ' . $href );
		$this->assertSame(
			0,
			substr_count( $href, 'utm_campaign=' ),
			'The redirect address itself carries no campaign: ' . $href
		);
		$this->assertSame(
			1,
			substr_count( $href, 'utm_campaign%3D' ),
			'The ad tagged its own link exactly once, inside the redirect: ' . $href
		);
	}

	/**
	 * A click-tracked ad link carries nothing from the newsletter either.
	 *
	 * With click tracking on, the ad's destination rides inside the redirect address, so the
	 * newsletter's parameters landed on the redirect address, which leaves the destination
	 * correct. The reader still arrives where the ad points, and the redirect still named the
	 * newsletter's campaign.
	 */
	public function test_a_click_tracked_ad_link_carries_no_newsletter_campaign() {
		update_option( 'newspack_newsletters_use_click_tracking', '1' );
		$ad_id = $this->create_ad_with_link( 'Tracked Ad' );

		$html = $this->render_newsletter( '<!-- wp:newspack-newsletters/ad {"adId":"' . $ad_id . '"} /-->' );

		delete_option( 'newspack_newsletters_use_click_tracking' );
		$href = $this->ad_link_href( $html );
		$this->assertStringContainsString( 'np_newsletters_click', $href, 'The ad link is proxied: ' . $href );
		$this->assertSame(
			0,
			substr_count( $href, 'utm_campaign=' ),
			'The redirect address itself carries no campaign: ' . $href
		);
		$this->assertSame(
			1,
			substr_count( $href, 'utm_campaign%3D' ),
			'The ad tagged its own link exactly once, inside the redirect: ' . $href
		);
		$this->assertStringNotContainsString(
			rawurlencode( self::NEWSLETTER_TITLE ),
			$href,
			'Nothing from the newsletter reaches an ad link: ' . $href
		);
	}

	// ------------------------------------------------------------------
	// Direct-ID guards: only an active ad of the ads CPT may render
	// ------------------------------------------------------------------

	/**
	 * An ad block pointing at a non-ad post renders nothing — prevents arbitrary post content leaking into email.
	 */
	public function test_direct_id_non_ad_post_renders_empty() {
		$plain_id = self::factory()->post->create(
			[
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_title'   => 'Regular article',
				'post_content' => '<!-- wp:paragraph --><p>SECRET ARTICLE BODY</p><!-- /wp:paragraph -->',
			]
		);

		$html = $this->render_newsletter( '<!-- wp:newspack-newsletters/ad {"adId":"' . $plain_id . '"} /-->' );

		$this->assertStringNotContainsString(
			'SECRET ARTICLE BODY',
			$html,
			'Expected a non-ad post pointed at by adId to render nothing.'
		);
	}

	/**
	 * An ad block pointing at an expired ad renders nothing — the direct-ID path runs the same is_ad_active() check.
	 */
	public function test_direct_id_inactive_ad_renders_empty() {
		$ad_post = $this->create_ad_post( 'EXPIRED AD TEXT' );
		update_post_meta( $ad_post->ID, 'expiry_date', '2000-01-01' );

		$html = $this->render_newsletter( '<!-- wp:newspack-newsletters/ad {"adId":"' . $ad_post->ID . '"} /-->' );

		$this->assertStringNotContainsString(
			'EXPIRED AD TEXT',
			$html,
			'Expected an expired ad pointed at by adId to render nothing.'
		);
	}

	/**
	 * A self-referencing ad renders once — the render-stack cycle guard stops recursion without blanking the newsletter.
	 */
	public function test_cyclic_ad_reference_renders_without_blanking() {
		// Create the ad, then point its embedded ad block at its own ID.
		$ad_id = self::factory()->post->create(
			[
				'post_type'   => Ads::CPT,
				'post_status' => 'publish',
				'post_title'  => 'Self-referencing ad',
			]
		);
		wp_update_post(
			[
				'ID'           => $ad_id,
				'post_content' => '<!-- wp:paragraph --><p>CYCLE AD MARKER</p><!-- /wp:paragraph -->'
					. '<!-- wp:newspack-newsletters/ad {"adId":"' . $ad_id . '"} /-->',
			]
		);

		$html = $this->render_newsletter(
			'<!-- wp:paragraph --><p>Intro.</p><!-- /wp:paragraph -->'
			. '<!-- wp:newspack-newsletters/ad {"adId":"' . $ad_id . '"} /-->'
			. '<!-- wp:paragraph --><p>Outro.</p><!-- /wp:paragraph -->'
		);

		// The surrounding content renders, and the ad marker appears exactly once
		// (the nested self-reference is stopped by the cycle guard).
		$this->assertStringContainsString( 'Intro.', $html, 'Expected the intro paragraph to render.' );
		$this->assertStringContainsString( 'Outro.', $html, 'Expected the outro paragraph to render.' );
		$this->assertSame(
			1,
			substr_count( $html, 'CYCLE AD MARKER' ),
			'Expected the self-referencing ad to render its content exactly once.'
		);
	}

	/**
	 * A click-tracked ad link carries no newsletter campaign on a bracket-tag provider either.
	 *
	 * Each provider builds its email merge tag from different characters, and the register keys
	 * a link by decoding the ones the serializer re-encodes between the two passes. Mailchimp's
	 * tag exercises the pipe; Constant Contact's `[[emailAddress]]` exercises the brackets, and
	 * missed the register while only the pipe was decoded, so NPPD-2806 was still live for
	 * every publisher on that provider.
	 */
	public function test_a_click_tracked_ad_link_on_a_bracket_tag_provider_carries_no_newsletter_campaign() {
		\Newspack_Newsletters::set_service_provider( 'constant_contact' );
		update_option( 'newspack_newsletters_use_click_tracking', '1' );
		$ad_id = $this->create_ad_with_link( 'Bracket Ad' );

		$html = $this->render_newsletter( '<!-- wp:newspack-newsletters/ad {"adId":"' . $ad_id . '"} /-->' );

		delete_option( 'newspack_newsletters_use_click_tracking' );
		$href = $this->ad_link_href( $html );
		$this->assertNotSame( '', $href, 'The ad rendered a link: ' . $html );
		$this->assertStringContainsString( 'emailAddress', $href, 'The redirect carries the ESP merge tag: ' . $href );
		$this->assertSame(
			0,
			substr_count( $href, 'utm_campaign=' ),
			'The redirect address itself carries no campaign: ' . $href
		);
		$this->assertSame(
			1,
			substr_count( $href, 'utm_campaign%3D' ),
			'The ad tagged its own link exactly once, inside the redirect: ' . $href
		);
	}

	/**
	 * A newsletter does not inherit a link another newsletter tagged earlier in the request.
	 *
	 * The processed-links register is process-lifetime and matches a link across encodings, so
	 * without a per-render reset the second newsletter's pasted, already-tagged link matches
	 * the first newsletter's entry, is skipped, and ships crediting the wrong newsletter.
	 *
	 * The titles are single words on purpose, because the paste below spells the first
	 * newsletter's campaign literally. The register compares whole URLs, so a multi-word first
	 * title would make the pasted link a different link, and the test would pass with the reset
	 * removed. The campaign's own spaces are not the reason: `add_query_arg()` emits the args it
	 * is given verbatim, so a space reaches the href as `%20` in both passes alike.
	 */
	public function test_a_newsletter_does_not_inherit_another_newsletters_tagged_link() {
		$shared_link = 'https://example.com/shared/';

		$first = $this->render_tagged_newsletter( 'Alpha', $this->link_block( $shared_link ) );
		$this->assertStringContainsString( 'utm_campaign=Alpha', $first, 'The first newsletter tags its link: ' . $first );

		// The editor stores a pasted, already-tagged href with entity separators.
		$pasted = $shared_link . '?utm_medium=email&amp;amp;utm_campaign=Alpha';
		$second = $this->render_tagged_newsletter( 'Beta', $this->link_block( $pasted ) );
		$href   = $this->shared_link_href( $second, $shared_link );

		// The first newsletter's value stays in the string: `add_query_arg()` reads the pasted
		// `&amp;amp;utm_campaign` as a parameter of another name, so it appends beside it. That
		// single-pass duplication is out of this fix's reach; crediting the wrong newsletter is
		// not, and is what this pins.
		$this->assertStringContainsString(
			'utm_campaign=Beta',
			$href,
			'The second newsletter tags its own link: ' . $href
		);
	}

	/**
	 * A newsletter rendered from inside the content filter keeps its links tagged once.
	 *
	 * `render_wc()` clears the register before applying `newspack_newsletters_newsletter_content`.
	 * A consumer of that filter which renders another newsletter leaves that render's entries in
	 * the register, and the outer pass reads them and skips those links. Clearing after the
	 * filter instead would drop them, and the outer pass would tag each one a second time.
	 *
	 * The callback appends the inner render's own tagged href, which is what a consumer that
	 * embeds rendered output into the newsletter puts in front of the outer pass.
	 */
	public function test_a_newsletter_rendered_from_the_content_filter_keeps_its_links_tagged_once() {
		$shared_link = 'https://example.com/filter-rendered/';
		$inner_href  = '';

		$render_inner = function ( $content, $post ) use ( $shared_link, &$inner_href ) {
			if ( 'Outer' !== $post->post_title ) {
				return $content;
			}
			$inner      = $this->render_tagged_newsletter( 'Inner', $this->link_block( $shared_link ) );
			$inner_href = $this->shared_link_href( $inner, $shared_link );

			return $content . $this->link_block( htmlspecialchars( $inner_href, ENT_QUOTES ) );
		};
		add_filter( 'newspack_newsletters_newsletter_content', $render_inner, 10, 2 );

		try {
			$outer = $this->render_tagged_newsletter( 'Outer', '<!-- wp:paragraph --><p>Outer copy.</p><!-- /wp:paragraph -->' );
		} finally {
			remove_filter( 'newspack_newsletters_newsletter_content', $render_inner, 10 );
		}

		$this->assertNotSame( '', $inner_href, 'The inner render tagged the shared link: ' . $outer );
		$this->assertStringContainsString( 'utm_campaign=Inner', $inner_href, 'Tagged for the inner newsletter: ' . $inner_href );

		$href = $this->shared_link_href( $outer, $shared_link );
		$this->assertSame(
			1,
			substr_count( $href, 'utm_campaign=' ),
			'The outer pass left the inner render\'s tagged link alone: ' . $href
		);
	}

	/**
	 * A throwing content filter leaves the register as it found it, and the throw reaches the caller.
	 *
	 * `render_wc()` clears the register before applying the filter, so a callback that throws
	 * would otherwise strand it cleared and drop the saved copy. The throw itself belongs to the
	 * publisher who wrote the callback, so it propagates once the register is back.
	 */
	public function test_a_throwing_content_filter_leaves_the_register_as_it_found_it() {
		// A completed render leaves its own entries behind, which is what the next render saves.
		$this->render_tagged_newsletter( 'Seed', $this->link_block( 'https://example.com/guarded/' ) );
		$seeded = \Newspack_Newsletters_Renderer::reset_processed_links();
		\Newspack_Newsletters_Renderer::restore_processed_links( $seeded );
		$this->assertNotEmpty( $seeded, 'The completed render registered its link.' );

		$boom = static function () {
			throw new \RuntimeException( 'publisher callback failed' );
		};
		add_filter( 'newspack_newsletters_newsletter_content', $boom, 10, 2 );

		$thrown = null;
		try {
			$this->render_tagged_newsletter( 'Guarded', $this->link_block( 'https://example.com/guarded/' ) );
		} catch ( \Throwable $e ) {
			$thrown = $e;
		} finally {
			remove_filter( 'newspack_newsletters_newsletter_content', $boom, 10 );
		}

		$this->assertInstanceOf( \RuntimeException::class, $thrown, 'The callback\'s throw reaches the caller.' );

		$after = \Newspack_Newsletters_Renderer::reset_processed_links();
		\Newspack_Newsletters_Renderer::restore_processed_links( $after );
		$this->assertSame( $seeded, $after, 'The register came back as the failed render found it.' );
	}

	/**
	 * Paragraph block markup wrapping one link.
	 *
	 * @param string $href The link address.
	 * @return string Block markup.
	 */
	private function link_block( string $href ): string {
		return '<!-- wp:paragraph --><p><a href="' . $href . '">read</a></p><!-- /wp:paragraph -->';
	}

	/**
	 * The href of the one link in the rendered email pointing at a given address.
	 *
	 * Read from the link itself, so an unrelated campaign elsewhere in the email cannot
	 * answer for this one.
	 *
	 * @param string $html    Rendered email HTML.
	 * @param string $address The address the link points at.
	 * @return string The href, or '' when no link matches.
	 */
	private function shared_link_href( string $html, string $address ): string {
		preg_match( '/href="(' . preg_quote( $address, '/' ) . '[^"]*)"/', $html, $matches );

		return $matches[1] ?? '';
	}

	/**
	 * Render a newsletter with a given title, so two renders can be told apart by campaign.
	 *
	 * @param string $title   Newsletter title, which becomes the campaign name.
	 * @param string $content Block markup for the newsletter body.
	 * @return string Rendered email HTML.
	 */
	private function render_tagged_newsletter( string $title, string $content ): string {
		$post_id = self::factory()->post->create(
			[
				'post_type'    => \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
				'post_status'  => 'draft',
				'post_title'   => $title,
				'post_content' => $content,
			]
		);

		return Renderer_Controller::render_wc( get_post( $post_id ) );
	}
}
