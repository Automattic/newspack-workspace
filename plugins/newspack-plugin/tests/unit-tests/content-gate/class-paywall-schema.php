<?php
/**
 * Tests for the paywall structured data (NPPD-2336).
 *
 * @package Newspack
 */

use Newspack\Content_Gate;
use Newspack\Paywall_Schema;

/**
 * A post or page that a gate covers is marked as not free in its schema
 * markup, with the post body named as the gated section, for every viewer
 * alike. Google reads this to tell a paywall apart from cloaking. Each gated
 * view gets the properties exactly once: on Yoast's Article piece, on Yoast's
 * WebPage piece when the view has no Article, or in a standalone node when
 * Yoast built no graph. Views no gate covers keep their markup untouched.
 *
 * @group Content_Gate_Paywall_Schema
 */
class Test_Paywall_Schema extends WP_UnitTestCase {

	/**
	 * The properties a gated view gets with the default selector.
	 */
	private const PAYWALL_PROPERTIES = [
		'isAccessibleForFree' => false,
		'hasPart'             => [
			[
				'@type'               => 'WebPageElement',
				'isAccessibleForFree' => false,
				'cssSelector'         => '.entry-content',
			],
		],
	];

	/**
	 * Gate covering pages and posts in the "premium" category.
	 *
	 * @var int
	 */
	private int $gate_id;

	/**
	 * A post the gate covers.
	 *
	 * @var int
	 */
	private int $gated_post_id;

	/**
	 * A page the gate covers.
	 *
	 * @var int
	 */
	private int $gated_page_id;

	/**
	 * A post no gate covers.
	 *
	 * @var int
	 */
	private int $free_post_id;

	/**
	 * Setup.
	 */
	public function set_up() {
		parent::set_up();
		add_filter( 'newspack_reader_activation_enabled', '__return_true' );

		$premium_id          = self::factory()->category->create( [ 'slug' => 'premium' ] );
		$this->gated_post_id = self::factory()->post->create( [ 'post_category' => [ $premium_id ] ] );
		$this->gated_page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$this->free_post_id  = self::factory()->post->create();

		$this->gate_id = Content_Gate::create_gate( [ 'title' => 'Premium' ] );
		Content_Gate::update_gate_settings(
			$this->gate_id,
			[
				'status'              => 'publish',
				'content_rules'       => [
					[
						'slug'  => 'category',
						'value' => [ $premium_id ],
					],
					[
						'slug'  => 'post_types',
						'value' => [ 'page' ],
					],
				],
				'content_rules_match' => 'any',
				'registration'        => [ 'active' => true ],
			]
		);
		Content_Gate::flush_gates_cache();
	}

	/**
	 * Teardown.
	 */
	public function tear_down() {
		remove_filter( 'newspack_reader_activation_enabled', '__return_true' );
		wp_delete_post( $this->gate_id, true );
		Content_Gate::flush_gates_cache();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Build Yoast's graph for a view the way Yoast does: the Article piece
	 * when the view has one, then the WebPage piece, then the graph filter,
	 * whose context names the WebPage's `@id`.
	 *
	 * @param int  $post_id     Post to view.
	 * @param bool $has_article Whether Yoast builds an Article piece for it.
	 * @return array{webpage: array, article: ?array} Nodes as Yoast would print them.
	 */
	private function yoast_graph_for( int $post_id, bool $has_article ): array {
		$this->go_to( get_permalink( $post_id ) );
		$webpage_id = 'https://example.test/page/';
		$graph      = [];
		if ( $has_article ) {
			$graph[] = apply_filters(
				'wpseo_schema_article',
				[
					'@type' => 'NewsArticle',
					'@id'   => $webpage_id . '#article',
				],
				null
			);
		}
		$graph[] = apply_filters(
			'wpseo_schema_webpage',
			[
				'@type' => 'WebPage',
				'@id'   => $webpage_id,
			],
			null
		);
		$graph   = apply_filters( 'wpseo_schema_graph', $graph, (object) [ 'main_schema_id' => $webpage_id ] );
		$by_type = array_column( $graph, null, '@type' );
		return [
			'webpage' => $by_type['WebPage'],
			'article' => $by_type['NewsArticle'] ?? null,
		];
	}

	/**
	 * A gated post's Article carries the properties and its WebPage does not;
	 * a gated page, which Yoast gives no Article, carries them on its WebPage.
	 */
	public function test_properties_go_on_the_article_or_else_the_webpage() {
		$gated_post_graph = $this->yoast_graph_for( $this->gated_post_id, true );
		$this->assertSame(
			[
				'@type' => 'NewsArticle',
				'@id'   => 'https://example.test/page/#article',
			] + self::PAYWALL_PROPERTIES,
			$gated_post_graph['article']
		);
		$this->assertArrayNotHasKey( 'isAccessibleForFree', $gated_post_graph['webpage'] );

		$gated_page_graph = $this->yoast_graph_for( $this->gated_page_id, false );
		$this->assertSame(
			[
				'@type' => 'WebPage',
				'@id'   => 'https://example.test/page/',
			] + self::PAYWALL_PROPERTIES,
			$gated_page_graph['webpage']
		);

		$free_post_graph = $this->yoast_graph_for( $this->free_post_id, true );
		$this->assertArrayNotHasKey( 'isAccessibleForFree', $free_post_graph['article'] );
		$this->assertArrayNotHasKey( 'isAccessibleForFree', $free_post_graph['webpage'] );

		// The gate's rules match every page, but gating never restricts the privacy policy.
		$privacy_page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		update_option( 'wp_page_for_privacy_policy', $privacy_page_id );
		$privacy_page_graph = $this->yoast_graph_for( $privacy_page_id, false );
		delete_option( 'wp_page_for_privacy_policy' );
		$this->assertArrayNotHasKey( 'isAccessibleForFree', $privacy_page_graph['webpage'] );
	}

	/**
	 * When a later filter drops the marked Article from Yoast's graph, the
	 * WebPage carries the properties instead, so the view never loses them.
	 */
	public function test_webpage_carries_the_properties_when_the_article_is_dropped() {
		$drop_articles = function ( $graph ) {
			return array_values(
				array_filter(
					$graph,
					function ( $node ) {
						return 'NewsArticle' !== $node['@type'];
					}
				)
			);
		};
		add_filter( 'wpseo_schema_graph', $drop_articles, 5 );
		$gated_post_graph = $this->yoast_graph_for( $this->gated_post_id, true );
		remove_filter( 'wpseo_schema_graph', $drop_articles, 5 );

		$this->assertNull( $gated_post_graph['article'] );
		$this->assertSame(
			[
				'@type' => 'WebPage',
				'@id'   => 'https://example.test/page/',
			] + self::PAYWALL_PROPERTIES,
			$gated_post_graph['webpage']
		);
	}

	/**
	 * The markup describes the post, not the viewer: a reader the gate lets
	 * through gets the same markup, so a cached copy is right for everyone.
	 */
	public function test_markup_is_the_same_for_a_reader_with_access() {
		$anonymous_graph = $this->yoast_graph_for( $this->gated_post_id, true );
		$this->assertTrue( Content_Gate::is_post_restricted(), 'The gate restricts a signed-out reader.' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$registered_graph = $this->yoast_graph_for( $this->gated_post_id, true );
		$this->assertFalse( Content_Gate::is_post_restricted(), 'The gate lets a registered reader through.' );

		$this->assertSame( $anonymous_graph, $registered_graph );
	}

	/**
	 * A `hasPart` another plugin put on the Article is kept, and a theme that
	 * wraps the body differently can point the selector at its own container.
	 */
	public function test_existing_parts_are_kept_and_selector_is_filterable() {
		$add_existing_part = function ( $data ) {
			$data['hasPart'] = [
				'@type'       => 'WebPageElement',
				'cssSelector' => '.sidebar',
			];
			return $data;
		};
		$selector_filter   = function () {
			return '.story-body';
		};
		add_filter( 'wpseo_schema_article', $add_existing_part, 5 );
		add_filter( 'newspack_paywall_schema_css_selector', $selector_filter );
		$article = $this->yoast_graph_for( $this->gated_post_id, true )['article'];
		remove_filter( 'wpseo_schema_article', $add_existing_part, 5 );
		remove_filter( 'newspack_paywall_schema_css_selector', $selector_filter );

		$this->assertSame( [ '.sidebar', '.story-body' ], array_column( $article['hasPart'], 'cssSelector' ) );
	}

	/**
	 * Where Yoast built no graph, a gated view gets a standalone node and a
	 * free one gets nothing; where it did, no standalone node duplicates it.
	 */
	public function test_standalone_node_only_without_a_yoast_graph() {
		$this->go_to( get_permalink( $this->gated_post_id ) );
		$standalone_output = get_echo( [ Paywall_Schema::class, 'print_standalone_schema' ] );
		$this->assertSame( 1, preg_match( '#^<script type="application/ld\+json" class="newspack-paywall-schema">(.+)</script>$#', trim( $standalone_output ), $json_match ) );
		$node = json_decode( $json_match[1], true );
		$this->assertSame( 'Article', $node['@type'] );
		$this->assertSame( get_permalink( $this->gated_post_id ), $node['url'] );
		$this->assertSame( self::PAYWALL_PROPERTIES['hasPart'], $node['hasPart'] );
		$this->assertFalse( $node['isAccessibleForFree'] );

		$this->go_to( get_permalink( $this->free_post_id ) );
		$this->assertSame( '', get_echo( [ Paywall_Schema::class, 'print_standalone_schema' ] ) );

		$this->yoast_graph_for( $this->gated_post_id, true );
		$this->assertSame( '', get_echo( [ Paywall_Schema::class, 'print_standalone_schema' ] ) );
	}
}
