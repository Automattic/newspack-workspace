<?php
/**
 * Tests for marking links in the body of sponsored posts as paid links.
 *
 * @package Newspack_Sponsors
 */

use Newspack_Sponsors\Core;
use Newspack_Sponsors\Settings;

/**
 * Outbound links in the body of a sponsored post.
 */
class Newspack_Sponsors_Test_Body_Links extends WP_UnitTestCase {
	/**
	 * An outbound link with no `rel`.
	 */
	const OUTBOUND_LINK = '<a href="https://sponsor.example.test/offer">Offer</a>';

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'newspack_sponsors_mark_body_links', 'on' );
	}

	/**
	 * Create a published sponsor.
	 *
	 * @param array $meta Sponsor meta.
	 * @return int Sponsor ID.
	 */
	private function create_sponsor( array $meta = [] ): int {
		return self::factory()->post->create(
			[
				'post_type'   => Core::NEWSPACK_SPONSORS_CPT,
				'post_status' => 'publish',
				'meta_input'  => $meta,
			]
		);
	}

	/**
	 * Create a post with the given body, sponsored directly.
	 *
	 * @param string   $content    Post body.
	 * @param array    $meta       Post meta.
	 * @param int|null $sponsor_id Sponsor ID. A new native sponsor by default.
	 * @param array    $args       More post arguments.
	 * @return int Post ID.
	 */
	private function create_sponsored_post( string $content = self::OUTBOUND_LINK, array $meta = [], ?int $sponsor_id = null, array $args = [] ): int {
		$sponsor_id = $sponsor_id ?? $this->create_sponsor();
		$post_id    = self::factory()->post->create(
			[
				'post_content' => $content,
				'meta_input'   => $meta,
			] + $args
		);
		wp_set_post_terms( $post_id, [ Core::get_shadow_term( get_post( $sponsor_id ) )->term_id ], Core::NEWSPACK_SPONSORS_TAX );
		return $post_id;
	}

	/**
	 * The body of a post as a reader sees it on the post's own page.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function view( int $post_id ): string {
		$this->go_to( get_permalink( $post_id ) );
		return $this->render_current_post();
	}

	/**
	 * The body of the first post in the current query.
	 *
	 * @return string
	 */
	private function render_current_post(): string {
		the_post();
		return get_echo( 'the_content' );
	}

	/**
	 * The `rel` values of each link in some markup, sorted, by the link's URL.
	 *
	 * @param string $html Markup.
	 * @return array<string, string[]>
	 */
	private function rels( string $html ): array {
		$rels = [];
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( 'A' ) ) {
			$rel = preg_split( '/\s+/', (string) $tags->get_attribute( 'rel' ), -1, PREG_SPLIT_NO_EMPTY );
			sort( $rel );
			$rels[ (string) $tags->get_attribute( 'href' ) ] = $rel;
		}
		return $rels;
	}

	/**
	 * The setting is off until a site turns it on.
	 */
	public function test_setting_is_off_by_default() {
		delete_option( 'newspack_sponsors_mark_body_links' );

		$this->assertFalse( Settings::get_settings()['mark_body_links'] );
		$this->assertStringContainsString( self::OUTBOUND_LINK, $this->view( $this->create_sponsored_post() ) );
	}

	/**
	 * Values a link's `rel` already has are kept, and none is repeated.
	 */
	public function test_existing_rel_values_are_kept() {
		$content = '<a href="https://a.example.test/" rel="noopener noreferrer">A</a> <a href="https://b.example.test/" rel="Sponsored">B</a>';
		$this->assertSame(
			[
				'https://a.example.test/' => [ 'nofollow', 'noopener', 'noreferrer', 'sponsored' ],
				'https://b.example.test/' => [ 'Sponsored', 'nofollow' ],
			],
			$this->rels( $this->view( $this->create_sponsored_post( $content ) ) )
		);
	}

	/**
	 * Which links count as outbound.
	 *
	 * @dataProvider hrefs
	 *
	 * @param string $href      Link URL.
	 * @param bool   $is_marked Whether the link is marked.
	 */
	public function test_only_outbound_links_are_marked( string $href, bool $is_marked ) {
		$rels = $this->rels( $this->view( $this->create_sponsored_post( '<a href="' . $href . '">Link</a>' ) ) );
		$this->assertCount( 1, $rels );
		$this->assertSame( $is_marked ? [ 'nofollow', 'sponsored' ] : [], reset( $rels ) );
	}

	/**
	 * Link URLs. The test site is at example.org.
	 *
	 * @return array[]
	 */
	public function hrefs(): array {
		return [
			'another site'            => [ 'https://sponsor.example.test/', true ],
			'another site, tracked'   => [ 'https://sponsor.example.test/?utm_source=a&amp;utm_medium=b&c=d', true ],
			'another site, no scheme' => [ '//sponsor.example.test/', true ],
			'this site'               => [ 'https://' . WP_TESTS_DOMAIN . '/about/', false ],
			'this site with www'      => [ 'https://www.' . WP_TESTS_DOMAIN . '/about/', false ],
			'this site, upper case'   => [ 'HTTPS://' . strtoupper( WP_TESTS_DOMAIN ) . '/about/', false ],
			'relative'                => [ '/about/', false ],
			'anchor'                  => [ '#section', false ],
			'email'                   => [ 'mailto:ads@sponsor.example.test', false ],
			'phone'                   => [ 'tel:+15555550100', false ],
		];
	}

	/**
	 * A link without a URL, such as a named anchor, is left alone.
	 */
	public function test_link_without_url_is_unchanged() {
		$anchor = '<a id="top">Top</a>';
		$this->assertStringContainsString( $anchor, $this->view( $this->create_sponsored_post( self::OUTBOUND_LINK . $anchor ) ) );
	}

	/**
	 * A post with no sponsor is left alone.
	 */
	public function test_unsponsored_post_is_unchanged() {
		$this->create_sponsor();
		$post_id = self::factory()->post->create( [ 'post_content' => self::OUTBOUND_LINK ] );
		$this->assertStringContainsString( self::OUTBOUND_LINK, $this->view( $post_id ) );
	}

	/**
	 * An underwritten post can be ordinary reporting, so its links are left
	 * alone. The post's own scope wins over the sponsor's.
	 */
	public function test_only_native_sponsorship_counts() {
		$scope       = 'newspack_sponsor_sponsorship_scope';
		$underwriter = $this->create_sponsor( [ $scope => 'underwritten' ] );

		$underwritten = $this->create_sponsored_post( self::OUTBOUND_LINK, [], $underwriter );
		$this->assertStringContainsString( self::OUTBOUND_LINK, $this->view( $underwritten ) );

		$set_to_underwritten = $this->create_sponsored_post( self::OUTBOUND_LINK, [ $scope => 'underwritten' ] );
		$this->assertStringContainsString( self::OUTBOUND_LINK, $this->view( $set_to_underwritten ) );

		$set_to_native = $this->create_sponsored_post( self::OUTBOUND_LINK, [ $scope => 'native' ], $underwriter );
		$this->assertStringNotContainsString( self::OUTBOUND_LINK, $this->view( $set_to_native ) );
	}

	/**
	 * A sponsor of the post's category doesn't make the post's links paid.
	 */
	public function test_category_sponsor_does_not_count() {
		$category = self::factory()->category->create();
		wp_set_post_terms( $this->create_sponsor(), [ $category ], 'category' );
		$post_id = self::factory()->post->create(
			[
				'post_content'  => self::OUTBOUND_LINK,
				'post_category' => [ $category ],
			]
		);

		$this->assertNotEmpty( Newspack_Sponsors\get_sponsors_for_post( $post_id ) );
		$this->assertStringContainsString( self::OUTBOUND_LINK, $this->view( $post_id ) );
	}

	/**
	 * Links other plugins add to the body, such as a prompt's, are left alone.
	 */
	public function test_links_added_by_other_plugins_are_unchanged() {
		$added  = '<a href="https://prompt.example.test/">Prompt</a>';
		$insert = fn( $content ) => $content . $added;
		add_filter( 'the_content', $insert, 1 );
		$html = $this->view( $this->create_sponsored_post() );
		remove_filter( 'the_content', $insert, 1 );

		$this->assertSame(
			[
				'https://sponsor.example.test/offer' => [ 'nofollow', 'sponsored' ],
				'https://prompt.example.test/'       => [],
			],
			$this->rels( $html )
		);
	}

	/**
	 * A link added to the body is a paid link only when it goes to the same place
	 * as one an editor typed. Case matters in a path or query, but not in a domain.
	 */
	public function test_letter_case_when_comparing_links() {
		$added  = '<a href="https://sponsor.example.test/Offer?code=Paid">Same</a> <a href="https://sponsor.example.test/offer?code=paid">Different</a>';
		$insert = fn( $content ) => $content . $added;
		add_filter( 'the_content', $insert, 1 );
		$html = $this->view( $this->create_sponsored_post( '<a href="https://Sponsor.example.test/Offer?code=Paid">Offer</a>' ) );
		remove_filter( 'the_content', $insert, 1 );

		$this->assertSame(
			[
				'https://Sponsor.example.test/Offer?code=Paid' => [ 'nofollow', 'sponsored' ],
				'https://sponsor.example.test/Offer?code=Paid' => [ 'nofollow', 'sponsored' ],
				'https://sponsor.example.test/offer?code=paid' => [],
			],
			$this->rels( $html )
		);
	}

	/**
	 * Plugins that add to the body still see it as it was saved. Newspack
	 * Campaigns shows no prompts in a body that differs from the saved post.
	 */
	public function test_other_plugins_see_the_saved_body() {
		$seen = null;
		$read = function ( $content ) use ( &$seen ) {
			$seen = $content;
			return $content;
		};
		add_filter( 'the_content', $read, 1 );
		$html = $this->view( $this->create_sponsored_post() );
		remove_filter( 'the_content', $read, 1 );

		$this->assertSame( self::OUTBOUND_LINK, $seen );
		$this->assertStringNotContainsString( self::OUTBOUND_LINK, $html );
	}

	/**
	 * Links are marked in the free part of a gated post, which is what a search
	 * engine sees. Newspack's content gate renders it into the post object, then
	 * swaps it in at priority 999. Links that blocks add as it renders are still
	 * left alone, and it makes no difference that the gate tidies URLs.
	 */
	public function test_free_part_of_gated_post_is_marked() {
		$free_part = '<p><a href="https://sponsor.example.test/Offer">Offer</a> <a href="https://social.example.test/">Social</a></p>';
		$render    = function ( $post ) use ( $free_part ) {
			$post->post_content = $free_part;
		};
		$gate      = fn() => $free_part;
		add_action( 'the_post', $render );
		add_filter( 'the_content', $gate, 999 );
		kses_remove_filters(); // Save as an editor, whose links are kept as typed.
		$html = $this->view( $this->create_sponsored_post( '<p><a href=" Https://sponsor.example.test/Offer ">Offer</a></p><p>For members.</p>' ) );
		remove_action( 'the_post', $render );
		remove_filter( 'the_content', $gate, 999 );

		$this->assertStringNotContainsString( 'For members.', $html );
		$this->assertSame(
			[
				'https://sponsor.example.test/Offer' => [ 'nofollow', 'sponsored' ],
				'https://social.example.test/'       => [],
			],
			$this->rels( $html )
		);
	}

	/**
	 * Links are marked when something in the body runs a loop and leaves its last
	 * post set up.
	 */
	public function test_loop_in_the_body_that_is_not_reset() {
		$other = self::factory()->post->create();
		$loop  = function ( $content ) use ( $other ) {
			( new WP_Query( [ 'p' => $other ] ) )->the_post();
			return $content;
		};
		add_filter( 'the_content', $loop );
		$html = $this->view( $this->create_sponsored_post() );
		remove_filter( 'the_content', $loop );

		$this->assertSame( $other, get_the_ID() );
		$this->assertSame( [ 'https://sponsor.example.test/offer' => [ 'nofollow', 'sponsored' ] ], $this->rels( $html ) );
		wp_reset_postdata();
	}

	/**
	 * Another post shown on a sponsored post's page keeps its own links as they
	 * are.
	 */
	public function test_other_post_on_the_page_is_unchanged() {
		$link  = '<a href="https://other.example.test/">Other</a>';
		$other = $this->create_sponsored_post( $link );
		$this->go_to( get_permalink( $this->create_sponsored_post() ) );
		the_post();

		$GLOBALS['post'] = get_post( $other ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );
		$html = get_echo( 'the_content' );
		wp_reset_postdata();

		$this->assertStringContainsString( $link, $html );
	}

	/**
	 * A sponsored post in an archive is left alone, even when the archive's
	 * category has the same ID as the post.
	 */
	public function test_archive_is_unchanged() {
		$category = self::factory()->category->create();
		$post_id  = $this->create_sponsored_post( self::OUTBOUND_LINK, [], null, [ 'import_id' => $category ] );
		wp_set_post_terms( $post_id, [ $category ], 'category' );
		$this->assertSame( $category, $post_id );

		$this->go_to( get_category_link( $category ) );
		$this->assertStringContainsString( self::OUTBOUND_LINK, $this->render_current_post() );
	}

	/**
	 * A sponsored post in its own feed is left alone.
	 */
	public function test_feed_is_unchanged() {
		$this->go_to( get_permalink( $this->create_sponsored_post() ) . '&feed=rss2&withoutcomments=1' );
		$this->assertTrue( is_feed() && is_singular() );
		$this->assertStringContainsString( self::OUTBOUND_LINK, $this->render_current_post() );
	}
}
