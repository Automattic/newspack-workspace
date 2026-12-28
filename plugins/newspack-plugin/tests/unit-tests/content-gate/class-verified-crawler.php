<?php
/**
 * Tests for full text for verified crawlers (NPPD-2649).
 *
 * @package Newspack
 */

use Newspack\Content_Gate;
use Newspack\Verified_Crawler;

require_once dirname( __DIR__, 2 ) . '/mocks/class-verified-crawler-without-token.php';

/**
 * A request carrying the site's crawler token in the marker header reads a
 * gated post in full on the post's own page, and that page stays out of the
 * caches. Anything less gets the reader version.
 *
 * @group Content_Gate_Verified_Crawler
 */
class Test_Verified_Crawler extends WP_UnitTestCase {

	/**
	 * Token the edge rule sends, as wp-config.php would define it.
	 */
	private const TOKEN = 'testcrawlertoken4f1c';

	/**
	 * Gate covering the "premium" category.
	 *
	 * @var int
	 */
	private int $gate_id;

	/**
	 * Two posts the gate covers.
	 *
	 * @var int[]
	 */
	private array $gated_post_ids;

	/**
	 * A post no gate covers.
	 *
	 * @var int
	 */
	private int $free_post_id;

	/**
	 * Define the token once: constants outlive a test.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		if ( ! defined( 'NEWSPACK_VERIFIED_CRAWLER_TOKEN' ) ) {
			define( 'NEWSPACK_VERIFIED_CRAWLER_TOKEN', self::TOKEN );
		}
	}

	/**
	 * Setup.
	 */
	public function set_up() {
		parent::set_up();
		add_filter( 'newspack_reader_activation_enabled', '__return_true' );
		$premium_id           = self::factory()->category->create( [ 'slug' => 'premium' ] );
		$this->gated_post_ids = self::factory()->post->create_many(
			2,
			[
				'post_category' => [ $premium_id ],
				'post_content'  => str_repeat( '<!-- wp:paragraph --><p>Free paragraph.</p><!-- /wp:paragraph -->', 4 ) . '<!-- wp:paragraph --><p>Paid paragraph.</p><!-- /wp:paragraph -->',
			]
		);
		$this->free_post_id   = self::factory()->post->create();
		$this->gate_id        = Content_Gate::create_gate( [ 'title' => 'Premium' ] );
		Content_Gate::update_gate_settings(
			$this->gate_id,
			[
				'status'        => 'publish',
				'content_rules' => [
					[
						'slug'  => 'category',
						'value' => [ $premium_id ],
					],
				],
				'registration'  => [ 'active' => true ],
			]
		);
		Content_Gate::flush_gates_cache();
	}

	/**
	 * Teardown.
	 */
	public function tear_down() {
		unset( $_SERVER[ Verified_Crawler::SERVER_KEY ] );
		remove_filter( 'newspack_reader_activation_enabled', '__return_true' );
		wp_delete_post( $this->gate_id, true );
		Content_Gate::flush_gates_cache();
		Verified_Crawler::reset();
		parent::tear_down();
	}

	/**
	 * View a post's page as a request with the given marker header value.
	 *
	 * @param int         $post_id Post to view.
	 * @param string|null $marker  Header value, or null for no header.
	 */
	private function view_post_with_marker( int $post_id, ?string $marker ): void {
		if ( null === $marker ) {
			unset( $_SERVER[ Verified_Crawler::SERVER_KEY ] );
		} else {
			$_SERVER[ Verified_Crawler::SERVER_KEY ] = $marker;
		}
		Verified_Crawler::reset();
		$this->go_to( get_permalink( $post_id ) );
	}

	/**
	 * The crawler reads the post in full on its own page, which still counts
	 * as gated so its paywall markup stays. Other gated posts listed there,
	 * like any view without that markup, stay gated.
	 */
	public function test_verified_crawler_reads_gated_post_in_full_on_its_own_page() {
		[ $viewed_post_id, $listed_post_id ] = $this->gated_post_ids;

		$this->view_post_with_marker( $viewed_post_id, null );
		$this->assertNotEmpty( Content_Gate::is_post_restricted( $viewed_post_id ), 'A reader meets the gate.' );

		$this->view_post_with_marker( $viewed_post_id, self::TOKEN );
		$this->assertFalse( Content_Gate::is_post_restricted( $viewed_post_id ) );
		$this->assertTrue( Content_Gate::post_has_restrictions( $viewed_post_id ) );
		$this->assertNotEmpty( Content_Gate::is_post_restricted( $listed_post_id ), 'A gated post listed on the page stays gated.' );

		$this->view_post_with_marker( $this->free_post_id, self::TOKEN );
		$this->assertNotEmpty( Content_Gate::is_post_restricted( $viewed_post_id ), 'Off its own page, a gated post stays gated.' );

		$this->view_post_with_marker( $viewed_post_id, self::TOKEN );
		$response = rest_do_request( '/wp/v2/posts/' . $viewed_post_id );
		$this->assertStringNotContainsString( 'Paid paragraph.', $response->get_data()['content']['rendered'], 'A REST response rendered on its page stays gated.' );
	}

	/**
	 * Only the edge can send the token, because it strips the header from
	 * every other request, so a wrong value proves nothing.
	 */
	public function test_wrong_token_gets_the_reader_version() {
		$this->view_post_with_marker( $this->gated_post_ids[0], 'guessedtoken' );
		$this->assertNotEmpty( Content_Gate::is_post_restricted( $this->gated_post_ids[0] ) );
	}

	/**
	 * With no token configured, the empty header every reader sends must not
	 * count as a match.
	 */
	public function test_missing_token_trusts_no_one() {
		$_SERVER[ Verified_Crawler::SERVER_KEY ] = '';
		Verified_Crawler::reset();
		$this->assertFalse( Verified_Crawler_Without_Token::is_verified() );
	}

	/**
	 * The crawler's full-text page stays out of the caches. Reader pages, and
	 * crawler pages that show nothing extra, cache as usual.
	 */
	public function test_only_the_crawlers_full_text_page_skips_the_caches() {
		$this->assertSame( 10, has_action( 'template_redirect', [ Verified_Crawler::class, 'keep_out_of_page_cache' ] ) );

		$this->view_post_with_marker( $this->gated_post_ids[0], null );
		$this->assertFalse( Verified_Crawler::keep_out_of_page_cache(), 'A reader page is cached.' );

		$this->view_post_with_marker( $this->free_post_id, self::TOKEN );
		$this->assertFalse( Verified_Crawler::keep_out_of_page_cache(), 'A crawler page with no gated text is cached.' );

		$this->view_post_with_marker( $this->gated_post_ids[0], self::TOKEN );
		$this->assertTrue( Verified_Crawler::keep_out_of_page_cache() );
	}
}
