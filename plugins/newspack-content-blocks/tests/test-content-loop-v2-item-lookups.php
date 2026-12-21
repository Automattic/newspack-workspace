<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class ContentLoopV2ItemLookupsTest
 *
 * @package Newspack_Content_Blocks
 */

/**
 * What loop items look up, and how often.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class ContentLoopV2ItemLookupsTest extends WP_UnitTestCase_Blocks { // phpcs:ignore

	/**
	 * Tear down.
	 */
	public function tear_down() {
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors           = null;
		\Newspack_Sponsors\Sponsors_Stub::$sponsors_for_post_calls = 0;
		parent::tear_down();
	}

	/**
	 * Sponsors are only looked up for posts that can have them: those with a
	 * sponsor of their own, or in a sponsored category or tag.
	 */
	public function test_sponsors_are_looked_up_only_for_posts_that_can_have_them() {
		require_once __DIR__ . '/stubs/class-newspack-sponsors-core-stub.php';
		register_post_type( 'newspack_spnsrs_cpt', [ 'public' => false ] );
		register_taxonomy( 'newspack_spnsrs_tax', [ 'post', 'newspack_spnsrs_cpt' ] );
		register_taxonomy_for_object_type( 'category', 'newspack_spnsrs_cpt' );
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [ [ 'sponsor_scope' => 'native' ] ];
		$sponsored_category = self::factory()->category->create();
		$sponsor            = self::factory()->post->create(
			[
				'post_type'   => 'newspack_spnsrs_cpt',
				'post_status' => 'publish',
			]
		);
		wp_set_object_terms( $sponsor, [ $sponsored_category ], 'category' );
		$direct_term = self::factory()->term->create( [ 'taxonomy' => 'newspack_spnsrs_tax' ] );
		list( $plain, $in_category, $direct ) = self::factory()->post->create_many( 3, [ 'post_status' => 'publish' ] );
		wp_set_object_terms( $in_category, [ $sponsored_category ], 'category' );
		wp_set_object_terms( $direct, [ $direct_term ], 'newspack_spnsrs_tax' );

		$looked_up = [];
		foreach ( [ 'plain' => $plain, 'in category' => $in_category, 'direct' => $direct ] as $label => $post_id ) {
			\Newspack_Sponsors\Sponsors_Stub::$sponsors_for_post_calls = 0;
			Newspack_Content_Blocks\Blocks::get_all_sponsors( $post_id );
			Newspack_Content_Blocks\Content_Loop_Sponsor_Byline::get_sponsors( $post_id );
			$looked_up[ $label ] = \Newspack_Sponsors\Sponsors_Stub::$sponsors_for_post_calls;
		}

		$this->assertSame(
			[
				'plain'       => 0,
				'in category' => 2,
				'direct'      => 2,
			],
			$looked_up
		);
	}

	/**
	 * With more sponsors than the lookup reads, the sponsored terms are looked
	 * up once a request, not once per post, until they're reset.
	 */
	public function test_too_many_sponsors_are_looked_up_once_per_request() {
		require_once __DIR__ . '/stubs/class-newspack-sponsors-core-stub.php';
		register_post_type( 'newspack_spnsrs_cpt', [ 'public' => false ] );
		register_taxonomy( 'newspack_spnsrs_tax', [ 'post', 'newspack_spnsrs_cpt' ] );
		$lookups = 0;
		$filter  = function ( $posts, $query ) use ( &$lookups ) {
			if ( 'newspack_spnsrs_cpt' !== $query->get( 'post_type' ) ) {
				return $posts;
			}
			++$lookups;
			return range( 1, Newspack_Content_Blocks\Blocks::MAX_SPONSORS_LOOKUP + 1 );
		};
		add_filter( 'posts_pre_query', $filter, 10, 2 );
		Newspack_Content_Blocks\Blocks::reset_sponsored_terms();
		list( $first, $second ) = self::factory()->post->create_many( 2, [ 'post_status' => 'publish' ] );

		$may_have = [
			Newspack_Content_Blocks\Blocks::post_may_have_sponsors( $first ),
			Newspack_Content_Blocks\Blocks::post_may_have_sponsors( $second ),
		];
		$before_reset = $lookups;
		Newspack_Content_Blocks\Blocks::reset_sponsored_terms();
		Newspack_Content_Blocks\Blocks::post_may_have_sponsors( $first );
		remove_filter( 'posts_pre_query', $filter, 10 );

		$this->assertSame( [ true, true ], $may_have );
		$this->assertSame( 1, $before_reset );
		$this->assertSame( 2, $lookups );
	}

	/**
	 * A loop loads its posts' authors in one query, not one per author.
	 */
	public function test_loop_loads_authors_in_one_query() {
		add_filter( 'newspack_content_blocks_content_loop_v2_available', '__return_true' );
		foreach ( self::factory()->user->create_many( 4, [ 'role' => 'author' ] ) as $i => $author ) {
			self::factory()->post->create(
				[
					'post_status' => 'publish',
					'post_author' => $author,
					'post_date'   => gmdate( 'Y-m-d H:i:s', time() - ( $i + 1 ) * HOUR_IN_SECONDS ),
				]
			);
		}
		wp_cache_flush();
		$user_queries = 0;
		$count        = function ( $query ) use ( &$user_queries ) {
			global $wpdb;
			if ( str_contains( $query, "FROM {$wpdb->users}" ) ) {
				++$user_queries;
			}
			return $query;
		};
		add_filter( 'query', $count );

		$html = do_blocks( '<!-- wp:newspack-blocks/content-loop {"postsToShow":4} --><!-- wp:newspack-blocks/content-loop-item --><!-- wp:post-title /--><!-- /wp:newspack-blocks/content-loop-item --><!-- /wp:newspack-blocks/content-loop -->' );
		remove_filter( 'query', $count );

		$this->assertSame( 4, substr_count( $html, '<article' ) );
		$this->assertSame( 1, $user_queries );
	}
}
