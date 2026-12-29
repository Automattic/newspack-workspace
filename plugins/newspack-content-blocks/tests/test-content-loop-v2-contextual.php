<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class ContentLoopV2ContextualTest
 *
 * @package Newspack_Content_Blocks
 */

use Newspack_Content_Blocks\Contextual_Query;

/**
 * Contextual mode of Content Loop v2, alone and stacked with v1, with v2
 * available.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class ContentLoopV2ContextualTest extends WP_UnitTestCase_Blocks { // phpcs:ignore

	const V1 = 'newspack-blocks/homepage-articles';

	const V2 = 'newspack-blocks/content-loop';

	const PAGINATION_MARKUP = '<!-- wp:query-pagination --><!-- wp:query-pagination-previous /--><!-- wp:query-pagination-numbers /--><!-- wp:query-pagination-next /--><!-- /wp:query-pagination -->';

	public function set_up() { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		parent::set_up();
		add_filter( 'newspack_content_blocks_content_loop_v2_available', '__return_true' );
		$this->set_permalink_structure( '/%postname%/' );
		$GLOBALS['coauthors_plus'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		self::reset_state();
	}

	public function tear_down() { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		self::reset_state();
		unset( $GLOBALS['_wp_current_template_content'] );
		wp_reset_postdata();
		parent::tear_down();
	}

	/**
	 * Clear request-scoped state.
	 */
	private static function reset_state() {
		unset( $GLOBALS['newspack_blocks_post_id'], $GLOBALS['newspack_blocks_all_specific_posts_ids'] );
		Contextual_Query::reset();
	}

	/**
	 * Published posts in a category, newest first.
	 *
	 * @param int $count       Number of posts.
	 * @param int $category_id Category ID.
	 * @return int[]
	 */
	private function create_posts_in_category( $count, $category_id ) {
		$ids = [];
		for ( $i = 0; $i < $count; $i++ ) {
			$ids[] = self::factory()->post->create(
				[
					'post_status'   => 'publish',
					'post_category' => [ $category_id ],
					'post_date'     => gmdate( 'Y-m-d H:i:s', strtotime( '2026-01-01' ) + $i * HOUR_IN_SECONDS ),
				]
			);
		}
		return array_reverse( $ids );
	}

	/**
	 * Markup of a contextual block of either version.
	 *
	 * @param string $name  Block name.
	 * @param array  $attrs Attributes besides contextualMode.
	 * @return string
	 */
	private static function block( $name, $attrs = [] ) {
		$json = wp_json_encode( array_merge( [ 'contextualMode' => true ], $attrs ) );
		if ( self::V1 === $name ) {
			return "<!-- wp:$name $json /-->";
		}
		return "<!-- wp:$name $json --><!-- wp:newspack-blocks/content-loop-item --><!-- wp:post-title /--><!-- /wp:newspack-blocks/content-loop-item --><!-- /wp:$name -->";
	}

	/**
	 * Render template markup as the current template.
	 *
	 * @param string $template Template markup.
	 * @return int[] Rendered post IDs in order.
	 */
	private static function render_template( $template ) {
		$GLOBALS['_wp_current_template_content'] = $template; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		preg_match_all( '/<article[^>]*data-post-id="(\d+)"/', do_blocks( $template ), $matches );
		return array_map( 'intval', $matches[1] );
	}

	/**
	 * Page two of two stacked v2 blocks reads the same posts as two stacked v1 blocks.
	 */
	public function test_v2_page_two_offsets_match_v1() {
		$category_id = self::factory()->category->create();
		$posts       = $this->create_posts_in_category( 14, $category_id );
		$this->go_to( add_query_arg( 'paged', 2, get_category_link( $category_id ) ) );

		$v1 = self::render_template( self::block( self::V1, [ 'postsToShow' => 3 ] ) . self::block( self::V1, [ 'postsToShow' => 4 ] ) );
		self::reset_state();
		$v2 = self::render_template( self::block( self::V2, [ 'postsToShow' => 3 ] ) . self::block( self::V2, [ 'postsToShow' => 4 ] ) );

		$this->assertSame( array_slice( $posts, 7, 7 ), $v1 );
		$this->assertSame( $v1, $v2 );
	}

	/**
	 * A v2 block hidden on later pages renders nothing on page two.
	 */
	public function test_v2_hide_on_paged_returns_empty_on_page_two() {
		$category_id = self::factory()->category->create();
		$this->create_posts_in_category( 6, $category_id );
		$this->go_to( add_query_arg( 'paged', 2, get_category_link( $category_id ) ) );

		$markup = self::block(
			self::V2,
			[
				'postsToShow' => 2,
				'hideOnPaged' => true,
			]
		);
		$GLOBALS['_wp_current_template_content'] = $markup; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertSame( '', trim( do_blocks( $markup ) ) );
	}

	/**
	 * A v2 block saved above the cap pages by the cap, so page two of two stacked
	 * blocks starts where page one ended, with no post repeated or skipped.
	 */
	public function test_v2_block_above_the_cap_pages_by_the_cap() {
		$category_id = self::factory()->category->create();
		$posts       = $this->create_posts_in_category( 210, $category_id );
		$this->go_to( add_query_arg( 'paged', 2, get_category_link( $category_id ) ) );

		$rendered = self::render_template( self::block( self::V2, [ 'postsToShow' => 150 ] ) . self::block( self::V2, [ 'postsToShow' => 3 ] ) );

		$this->assertSame( array_slice( $posts, 103, 103 ), $rendered );
	}

	/**
	 * v1 and v2 blocks stacked in one template split one sequence of posts.
	 */
	public function test_v1_and_v2_stacked_blocks_share_page_size() {
		$category_id = self::factory()->category->create();
		$posts       = $this->create_posts_in_category( 14, $category_id );
		$this->go_to( add_query_arg( 'paged', 2, get_category_link( $category_id ) ) );

		$ids = self::render_template( self::block( self::V1, [ 'postsToShow' => 3 ] ) . self::block( self::V2, [ 'postsToShow' => 4 ] ) );

		$this->assertSame( array_slice( $posts, 7, 7 ), $ids );
		$this->assertSame(
			[
				'first' => 7,
				'later' => 7,
			],
			Contextual_Query::get_page_shares()
		);
	}

	/**
	 * The template scan finds v2 blocks, with their names.
	 */
	public function test_v2_counted_by_template_scan() {
		$GLOBALS['_wp_current_template_content'] = '<!-- wp:group --><div class="wp-block-group">' . self::block( self::V2, [ 'postsToShow' => 5 ] ) . '</div><!-- /wp:group -->'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$blocks = Contextual_Query::get_template_blocks();

		$this->assertCount( 1, $blocks );
		$this->assertSame( 5, $blocks[0]['postsToShow'] );
		$this->assertSame( self::V2, $blocks[0]['blockName'] );
	}

	/**
	 * The post content scan of a single post finds v2 blocks.
	 */
	public function test_v2_counted_by_content_scan_on_singular() {
		$post_id = self::factory()->post->create(
			[
				'post_status'  => 'publish',
				'post_content' => self::block( self::V2, [ 'postsToShow' => 2 ] ),
			]
		);
		$this->go_to( get_permalink( $post_id ) );

		$this->assertCount( 1, Contextual_Query::get_content_blocks() );
	}

	/**
	 * A sticky-first block of either version puts sticky posts first for the
	 * whole stack.
	 */
	public function test_sticky_first_v2_block_orders_v1_stack_and_back() {
		$category_id = self::factory()->category->create();
		$posts       = $this->create_posts_in_category( 6, $category_id );
		$sticky_id   = $posts[5];
		stick_post( $sticky_id );
		$this->go_to( get_category_link( $category_id ) );

		$v1_lead = self::render_template(
			self::block( self::V1, [ 'postsToShow' => 1 ] ) . self::block(
				self::V2,
				[
					'postsToShow' => 2,
					'stickyFirst' => true,
				]
			)
		);
		self::reset_state();
		$v2_lead = self::render_template(
			self::block( self::V2, [ 'postsToShow' => 1 ] ) . self::block(
				self::V1,
				[
					'postsToShow' => 2,
					'stickyFirst' => true,
				]
			)
		);
		unstick_post( $sticky_id );

		$this->assertSame( [ $sticky_id, $posts[0], $posts[1] ], $v1_lead );
		$this->assertSame( [ $sticky_id, $posts[0], $posts[1] ], $v2_lead );
	}

	/**
	 * On a single post, Static picks of a v2 block in the template are kept out
	 * of contextual blocks.
	 */
	public function test_template_static_v2_picks_excluded_on_singular() {
		$picked = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$GLOBALS['_wp_current_template_content'] = sprintf( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			'<!-- wp:%1$s {"specificMode":true,"specificPosts":[%2$d]} --><!-- wp:newspack-blocks/content-loop-item --><!-- wp:post-title /--><!-- /wp:newspack-blocks/content-loop-item --><!-- /wp:%1$s -->',
			self::V2,
			$picked
		);

		$this->assertSame( [ $picked ], Contextual_Query::get_template_specific_posts() );
	}

	/**
	 * Posts a contextual v2 block shows count as contextual for deduplication,
	 * so later blocks skip the block cache.
	 */
	public function test_v2_contextual_posts_marked_contextual() {
		$category_id = self::factory()->category->create();
		$this->create_posts_in_category( 3, $category_id );
		$this->go_to( get_category_link( $category_id ) );

		self::render_template( self::block( self::V2, [ 'postsToShow' => 2 ] ) );

		$this->assertTrue( Contextual_Query::has_shown_contextual_posts() );
	}

	/**
	 * Visit a page of a category archive whose block template holds the given markup.
	 *
	 * @param string $template_content Template markup.
	 * @param int    $count            Number of posts in the category.
	 * @param int    $page             Page to visit.
	 * @return int[] Post IDs of the category, newest first.
	 */
	private function go_to_paged_category_with_template( $template_content, $count, $page ) {
		switch_theme( 'twentytwentyfive' );
		add_theme_support( 'block-templates' );
		$template_id = self::factory()->post->create(
			[
				'post_type'    => 'wp_template',
				'post_name'    => 'category',
				'post_title'   => 'Category',
				'post_status'  => 'publish',
				'post_content' => $template_content,
			]
		);
		wp_set_object_terms( $template_id, 'twentytwentyfive', 'wp_theme' );
		Contextual_Query::forget_pagination_flag();
		$category_id = self::factory()->category->create();
		$posts       = $this->create_posts_in_category( $count, $category_id );
		$this->go_to( add_query_arg( 'paged', $page, get_category_link( $category_id ) ) );
		return $posts;
	}

	/**
	 * A Pagination block outside a Query Loop pages a v2 archive: page two exists
	 * past the main query's pages and shows the next posts, and the page after
	 * the last is a 404.
	 */
	public function test_pagination_block_pages_a_v2_archive() {
		update_option( 'posts_per_page', 10 );
		$template = self::block( self::V2, [ 'postsToShow' => 2 ] ) . self::block( self::V1, [ 'postsToShow' => 1 ] ) . self::PAGINATION_MARKUP;
		$posts    = $this->go_to_paged_category_with_template( $template, 8, 2 );

		$this->assertFalse( is_404() );
		$this->assertSame( 3, $GLOBALS['wp_query']->max_num_pages );
		$this->assertSame( array_slice( $posts, 3, 3 ), self::render_template( $template ) );

		$category_link = get_category_link( get_queried_object_id() );
		self::reset_state();
		$this->go_to( add_query_arg( 'paged', 4, $category_link ) );
		$this->assertTrue( is_404() );
	}

	/**
	 * A synced pattern holding a v2 contextual block and a Pagination block is
	 * found however many paginated Query Loop patterns come before it.
	 */
	public function test_v2_synced_pattern_found_among_many_query_loop_patterns() {
		$query_loop = '<!-- wp:query {"query":{"inherit":true}} --><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template -->' . self::PAGINATION_MARKUP . '<!-- /wp:query -->';
		for ( $i = 0; $i < 101; $i++ ) {
			self::factory()->post->create(
				[
					'post_type'    => 'wp_block',
					'post_status'  => 'publish',
					'post_content' => $query_loop,
				]
			);
		}
		self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => self::block( self::V2, [ 'postsToShow' => 3 ] ) . self::PAGINATION_MARKUP,
			]
		);
		Contextual_Query::forget_pagination_flag();
		$found = Contextual_Query::site_has_contextual_pagination();
		Contextual_Query::forget_pagination_flag();

		$this->assertTrue( $found );
	}
}
