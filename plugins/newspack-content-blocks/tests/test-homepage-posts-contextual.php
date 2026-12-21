<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class HomepagePostsContextualTest
 *
 * @package Newspack_Content_Blocks
 */

/**
 * Exposes the block cache's eligibility check.
 */
class Content_Blocks_Caching_Probe extends Newspack_Content_Blocks\Caching { // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	/**
	 * Whether the block cache would store a block.
	 *
	 * @param array $block_data Parsed block.
	 * @return bool
	 */
	public static function can_cache( $block_data ) {
		return self::should_cache_block( $block_data );
	}
}

/**
 * Contextual query mode of the Content Loop block.
 */
class HomepagePostsContextualTest extends WP_UnitTestCase_Blocks { // phpcs:ignore

	const BLOCK_NAME = 'newspack-blocks/homepage-articles';

	const PAGINATION_MARKUP = '<!-- wp:query-pagination --><!-- wp:query-pagination-previous /--><!-- wp:query-pagination-numbers /--><!-- wp:query-pagination-next /--><!-- /wp:query-pagination -->';

	/**
	 * Theme active before the test.
	 *
	 * @var string
	 */
	private $original_theme = '';

	public function set_up() { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		parent::set_up();
		$this->original_theme = get_stylesheet();
		$this->set_permalink_structure( '/%postname%/' );
		$GLOBALS['coauthors_plus'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		self::reset_state();
	}

	public function tear_down() { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		if ( get_stylesheet() !== $this->original_theme ) {
			remove_theme_support( 'block-templates' );
			switch_theme( $this->original_theme );
		}
		self::reset_state();
		unset( $GLOBALS['_wp_current_template_content'] );
		wp_reset_postdata();
		parent::tear_down();
	}

	/**
	 * Clear request-scoped deduplication state.
	 */
	private static function reset_state() {
		unset( $GLOBALS['newspack_blocks_post_id'], $GLOBALS['newspack_blocks_all_specific_posts_ids'] );
		Newspack_Content_Blocks\Contextual_Query::reset();
	}

	/**
	 * Create published posts in a category, newest last.
	 *
	 * @param int $count       Number of posts.
	 * @param int $category_id Category ID.
	 * @return int[] Post IDs, newest first.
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
	 * Block attributes for a contextual block.
	 *
	 * @param array $attributes Attributes to override.
	 * @return array
	 */
	private static function contextual_attributes( $attributes = [] ) {
		return array_merge(
			[
				'contextualMode' => true,
				'postsToShow'    => 3,
				'deduplicate'    => true,
			],
			$attributes
		);
	}

	/**
	 * Full attributes of a block render, with block.json defaults.
	 *
	 * @param array $attributes Attributes to override.
	 * @return array
	 */
	private static function render_attributes( $attributes = [] ) {
		$block = WP_Block_Type_Registry::get_instance()->get_registered( self::BLOCK_NAME );
		return $block->prepare_attributes_for_render( $attributes );
	}

	/**
	 * Markup of a contextual block, for a template.
	 *
	 * @param int  $posts_to_show Number of posts.
	 * @param bool $hide_on_paged Whether the block hides on page 2 and later.
	 * @return string
	 */
	private static function contextual_block_markup( $posts_to_show, $hide_on_paged = false ) {
		return sprintf(
			'<!-- wp:%s {"contextualMode":true,"postsToShow":%d,"hideOnPaged":%s} /-->',
			self::BLOCK_NAME,
			$posts_to_show,
			$hide_on_paged ? 'true' : 'false'
		);
	}

	/**
	 * A category archive queries that category, children included.
	 */
	public function test_category_archive_context() {
		$category_id = self::factory()->category->create();
		$this->go_to( get_category_link( $category_id ) );

		$args = Newspack_Content_Blocks\Blocks::build_articles_query( self::contextual_attributes(), self::BLOCK_NAME );

		$this->assertSame(
			[
				[
					'taxonomy'         => 'category',
					'field'            => 'term_id',
					'terms'            => [ $category_id ],
					'include_children' => true,
				],
			],
			$args['tax_query']
		);
		$this->assertSame( [ 'post' ], $args['post_type'] );
		$this->assertSame( [ 'publish' ], $args['post_status'] );
		$this->assertSame( 3, $args['posts_per_page'] );
		$this->assertSame( 0, $args['offset'] );
	}

	/**
	 * An author archive queries that author's posts.
	 */
	public function test_author_archive_context() {
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		self::factory()->post->create( [ 'post_author' => $author_id ] );
		$this->go_to( get_author_posts_url( $author_id ) );

		$args = Newspack_Content_Blocks\Blocks::build_articles_query( self::contextual_attributes(), self::BLOCK_NAME );

		$this->assertSame( $author_id, $args['author'] );
		$this->assertSame( [], $args['tax_query'] );
	}

	/**
	 * A Co-Authors Plus guest author with no author term matches no posts,
	 * rather than every post on the site.
	 */
	public function test_guest_author_without_term_matches_nothing() {
		self::factory()->post->create();
		$GLOBALS['coauthors_plus'] = new CoAuthors_Plus_Mock(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$GLOBALS['wp_query']       = new WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$GLOBALS['wp_query']->is_archive     = true;
		$GLOBALS['wp_query']->is_author      = true;
		$GLOBALS['wp_query']->queried_object = (object) [
			'type'          => 'guest-author',
			'user_nicename' => 'guest-without-term',
		];

		$context = Newspack_Content_Blocks\Contextual_Query::get_request_context();
		$args    = Newspack_Content_Blocks\Blocks::build_articles_query( self::contextual_attributes(), self::BLOCK_NAME );

		$this->assertTrue( $context['match_none'] );
		$this->assertSame( [ 0 ], $args['post__in'] );
		$this->assertSame( [], ( new WP_Query( $args ) )->posts );
	}

	/**
	 * A single post shows posts that share its categories, without itself.
	 */
	public function test_singular_context_is_related_by_category() {
		$category_id = self::factory()->category->create();
		$other_id    = self::factory()->category->create();
		$related     = $this->create_posts_in_category( 2, $category_id );
		$unrelated   = $this->create_posts_in_category( 2, $other_id );
		$current     = self::factory()->post->create(
			[
				'post_category' => [ $category_id ],
				'post_date'     => '2026-02-01 00:00:00',
			]
		);
		$this->go_to( get_permalink( $current ) );

		$args  = Newspack_Content_Blocks\Blocks::build_articles_query( self::contextual_attributes(), self::BLOCK_NAME );
		$query = new WP_Query( $args );

		$this->assertContains( $current, $args['post__not_in'] );
		$this->assertEqualsCanonicalizing( $related, wp_list_pluck( $query->posts, 'ID' ) );
		$this->assertEmpty( array_intersect( $unrelated, wp_list_pluck( $query->posts, 'ID' ) ) );
	}

	/**
	 * Two stacked deduplicating blocks split each page between them by offset.
	 */
	public function test_stacked_blocks_offsets_on_page_two() {
		$category_id = self::factory()->category->create();
		$posts       = $this->create_posts_in_category( 14, $category_id );
		$GLOBALS['_wp_current_template_content'] = self::contextual_block_markup( 3 ) . self::contextual_block_markup( 4 ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->go_to( add_query_arg( 'paged', 2, get_category_link( $category_id ) ) );
		$this->assertSame( 2, Newspack_Content_Blocks\Contextual_Query::get_current_page() );

		$first_attributes = self::contextual_attributes( [ 'postsToShow' => 3 ] );
		$first_args       = Newspack_Content_Blocks\Blocks::build_articles_query( $first_attributes, self::BLOCK_NAME );
		$first            = wp_list_pluck( ( new WP_Query( $first_args ) )->posts, 'ID' );
		Newspack_Content_Blocks\Contextual_Query::mark_rendered( $first_attributes );

		$second_attributes = self::contextual_attributes( [ 'postsToShow' => 4 ] );
		$second_args       = Newspack_Content_Blocks\Blocks::build_articles_query( $second_attributes, self::BLOCK_NAME );
		$second            = wp_list_pluck( ( new WP_Query( $second_args ) )->posts, 'ID' );

		$this->assertSame( 7, $first_args['offset'] );
		$this->assertSame( 10, $second_args['offset'] );
		$this->assertSame( array_slice( $posts, 7, 3 ), $first );
		$this->assertSame( array_slice( $posts, 10, 4 ), $second );
		$this->assertSame(
			[
				'first' => 7,
				'later' => 7,
			],
			Newspack_Content_Blocks\Contextual_Query::get_page_shares( $second_attributes )
		);
	}

	/**
	 * A block hidden on later pages takes its share of the first page only.
	 */
	public function test_hidden_on_paged_block_counts_on_first_page_only() {
		$category_id = self::factory()->category->create();
		$posts       = $this->create_posts_in_category( 20, $category_id );
		$GLOBALS['_wp_current_template_content'] = self::contextual_block_markup( 3, true ) . self::contextual_block_markup( 4 ) . self::contextual_block_markup( 2 ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->go_to( add_query_arg( 'paged', 3, get_category_link( $category_id ) ) );
		$this->assertTrue( Newspack_Content_Blocks\Contextual_Query::is_paged_view() );

		$second_attributes = self::contextual_attributes( [ 'postsToShow' => 4 ] );
		$second_args       = Newspack_Content_Blocks\Blocks::build_articles_query( $second_attributes, self::BLOCK_NAME );
		Newspack_Content_Blocks\Contextual_Query::mark_rendered( $second_attributes );
		$third_args = Newspack_Content_Blocks\Blocks::build_articles_query( self::contextual_attributes( [ 'postsToShow' => 2 ] ), self::BLOCK_NAME );

		// Page 1 shows 9 posts, page 2 the next 6, so page 3 starts at 15.
		$this->assertSame( 15, $second_args['offset'] );
		$this->assertSame( 19, $third_args['offset'] );
		$this->assertSame( array_slice( $posts, 15, 4 ), wp_list_pluck( ( new WP_Query( $second_args ) )->posts, 'ID' ) );

		$shares = Newspack_Content_Blocks\Contextual_Query::get_page_shares();
		$this->assertSame( 1, Newspack_Content_Blocks\Contextual_Query::count_pages( 9, $shares ) );
		$this->assertSame( 2, Newspack_Content_Blocks\Contextual_Query::count_pages( 15, $shares ) );
		$this->assertSame( 3, Newspack_Content_Blocks\Contextual_Query::count_pages( 20, $shares ) );
	}

	/**
	 * When every contextual block hides on later pages, the archive has one page.
	 */
	public function test_all_blocks_hidden_on_paged_gives_one_page() {
		$GLOBALS['_wp_current_template_content'] = self::contextual_block_markup( 3, true ) . self::contextual_block_markup( 4, true ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertSame( 1, Newspack_Content_Blocks\Contextual_Query::count_pages( 50, Newspack_Content_Blocks\Contextual_Query::get_page_shares() ) );
	}

	/**
	 * A block saved above the posts cap counts as the capped size in the page math, as it renders.
	 *
	 * @group articles-posts-cap
	 */
	public function test_page_shares_use_the_capped_posts_to_show() {
		$GLOBALS['_wp_current_template_content'] = self::contextual_block_markup( 150 ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertSame(
			[
				'first' => 100,
				'later' => 100,
			],
			Newspack_Content_Blocks\Contextual_Query::get_page_shares()
		);
	}

	/**
	 * Sticky posts lead the ordered list once and never repeat on later pages.
	 */
	public function test_sticky_posts_come_first_and_page_with_the_rest() {
		$category_id = self::factory()->category->create();
		$posts       = $this->create_posts_in_category( 6, $category_id );
		$sticky_id   = $posts[4];
		stick_post( $sticky_id );
		$this->go_to( get_category_link( $category_id ) );

		$page_one = wp_list_pluck( ( new WP_Query( Newspack_Content_Blocks\Blocks::build_articles_query( self::contextual_attributes( [ 'stickyFirst' => true ] ), self::BLOCK_NAME ) ) )->posts, 'ID' );
		$this->go_to( add_query_arg( 'paged', 2, get_category_link( $category_id ) ) );
		$page_two = wp_list_pluck( ( new WP_Query( Newspack_Content_Blocks\Blocks::build_articles_query( self::contextual_attributes( [ 'stickyFirst' => true ] ), self::BLOCK_NAME ) ) )->posts, 'ID' );

		$this->assertSame( [ $sticky_id, $posts[0], $posts[1] ], $page_one );
		$this->assertSame( [ $posts[2], $posts[3], $posts[5] ], $page_two );

		$request = new WP_REST_Request( 'GET', '/newspack-blocks/v1/articles' );
		$request->set_query_params(
			[
				'contextualMode'  => 1,
				'stickyFirst'     => 1,
				'postsToShow'     => 3,
				'moreButton'      => 1,
				'contextualQuery' => [
					'taxonomy' => 'category',
					'terms'    => [ $category_id ],
				],
				'exclude_ids'     => implode( ',', $page_one ),
			]
		);
		$this->assertSame( $page_two, rest_do_request( $request )->get_data()['ids'], 'Load More continues after the sticky post without repeating it.' );

		unstick_post( $sticky_id );
	}

	/**
	 * IDs of the posts a rendered block shows, in order.
	 *
	 * @param string $html Block markup.
	 * @return int[]
	 */
	private static function rendered_ids( $html ) {
		preg_match_all( '/data-post-id="(\d+)"/', (string) $html, $matches );
		return array_values( array_unique( array_map( 'intval', $matches[1] ) ) );
	}

	/**
	 * A block above the contextual ones that only shows on page 1 does not
	 * shift where page 2 starts.
	 */
	public function test_page_two_starts_after_page_one_despite_a_first_page_only_block() {
		$category_id = self::factory()->category->create();
		$posts       = $this->create_posts_in_category( 12, $category_id );
		$GLOBALS['_wp_current_template_content'] = self::contextual_block_markup( 3 ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$lead_block = self::render_attributes(
			[
				'categories'  => [ $category_id ],
				'postsToShow' => 2,
				'hideOnPaged' => true,
			]
		);
		$contextual = self::render_attributes( self::contextual_attributes() );

		$this->go_to( get_category_link( $category_id ) );
		$GLOBALS['newspack_blocks_all_specific_posts_ids'] = []; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		Newspack_Content_Blocks\Homepage_Articles\render( $lead_block );
		$page_one = self::rendered_ids( Newspack_Content_Blocks\Homepage_Articles\render( $contextual ) );

		self::reset_state();
		$this->go_to( add_query_arg( 'paged', 2, get_category_link( $category_id ) ) );
		$GLOBALS['newspack_blocks_all_specific_posts_ids'] = []; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->assertSame( '', Newspack_Content_Blocks\Homepage_Articles\render( $lead_block ) );
		$page_two = self::rendered_ids( Newspack_Content_Blocks\Homepage_Articles\render( $contextual ) );

		$this->assertSame( array_slice( $posts, 0, 3 ), $page_one );
		$this->assertSame( array_slice( $posts, 3, 3 ), $page_two );
	}

	/**
	 * Sticky posts only lead a sticky-first query when the query matches them.
	 */
	public function test_sticky_first_keeps_the_query_limits() {
		$posts = self::factory()->post->create_many( 3 );
		stick_post( $posts[0] );
		stick_post( $posts[1] );
		$exclude_second = function ( $query ) use ( $posts ) {
			if ( $query->get( 'newspack_sticky_first' ) ) {
				$query->set( 'post__not_in', [ $posts[1] ] );
			}
		};
		add_action( 'pre_get_posts', $exclude_second );

		$match_nothing = new WP_Query(
			[
				'post__in'              => [ 0 ],
				'ignore_sticky_posts'   => true,
				'newspack_sticky_first' => [ $posts[0] ],
			]
		);
		$excluded      = new WP_Query(
			[
				'posts_per_page'        => 10,
				'ignore_sticky_posts'   => true,
				'newspack_sticky_first' => [ $posts[0], $posts[1] ],
			]
		);

		remove_action( 'pre_get_posts', $exclude_second );
		unstick_post( $posts[0] );
		unstick_post( $posts[1] );

		$this->assertSame( [], $match_nothing->posts );
		$this->assertNotContains( $posts[1], wp_list_pluck( $excluded->posts, 'ID' ) );
		$this->assertSame( $posts[0], $excluded->posts[0]->ID );
	}

	/**
	 * Blocks whose posts depend on the archive and page stay out of the block cache.
	 */
	public function test_page_dependent_blocks_skip_the_block_cache() {
		$block = function ( $attrs ) {
			return [
				'blockName' => self::BLOCK_NAME,
				'attrs'     => $attrs,
			];
		};

		$this->assertTrue( Content_Blocks_Caching_Probe::can_cache( $block( [] ) ) );
		$this->assertFalse( Content_Blocks_Caching_Probe::can_cache( $block( [ 'contextualMode' => true ] ) ) );
		$this->assertFalse( Content_Blocks_Caching_Probe::can_cache( $block( [ 'hideOnPaged' => true ] ) ) );

		$GLOBALS['newspack_blocks_post_id'] = [ 123 => Newspack_Content_Blocks\Contextual_Query::DEDUP_MARKER ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->assertFalse( Content_Blocks_Caching_Probe::can_cache( $block( [] ) ), 'A deduplicating block after a contextual one depends on the page.' );
		$this->assertTrue( Content_Blocks_Caching_Probe::can_cache( $block( [ 'deduplicate' => false ] ) ) );
	}

	/**
	 * A block that allows duplicates pages through the posts on its own.
	 */
	public function test_non_deduplicating_block_pages_on_its_own() {
		$category_id = self::factory()->category->create();
		$GLOBALS['_wp_current_template_content'] = self::contextual_block_markup( 3 ) . self::contextual_block_markup( 4 ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->go_to( add_query_arg( 'paged', 3, get_category_link( $category_id ) ) );

		$args = Newspack_Content_Blocks\Blocks::build_articles_query( self::contextual_attributes( [ 'deduplicate' => false ] ), self::BLOCK_NAME );

		$this->assertSame( 6, $args['offset'] );
	}

	/**
	 * Load a paged category archive under a block theme whose category
	 * template holds the given markup, the way a request would.
	 *
	 * @param string $template_content Category template markup.
	 * @param int    $posts            Number of posts in the category.
	 * @param int    $page             Page to load.
	 */
	private function go_to_paged_category_with_template( $template_content, $posts, $page ) {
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
		$category_id = self::factory()->category->create();
		$this->create_posts_in_category( $posts, $category_id );
		$this->go_to( add_query_arg( 'paged', $page, get_category_link( $category_id ) ) );
	}

	/**
	 * A registered pattern holding a contextual block and a Pagination block
	 * counts, however the block's attributes are spaced.
	 */
	public function test_contextual_pagination_found_in_registered_pattern() {
		Newspack_Content_Blocks\Contextual_Query::forget_pagination_flag();
		$this->assertFalse( Newspack_Content_Blocks\Contextual_Query::site_has_contextual_pagination() );

		register_block_pattern(
			'newspack-blocks-test/contextual-archive',
			[
				'title'   => 'Contextual archive',
				'content' => sprintf( '<!-- wp:%s { "contextualMode": true } /-->', self::BLOCK_NAME ) . self::PAGINATION_MARKUP,
			]
		);
		Newspack_Content_Blocks\Contextual_Query::forget_pagination_flag();
		$found = Newspack_Content_Blocks\Contextual_Query::site_has_contextual_pagination();
		unregister_block_pattern( 'newspack-blocks-test/contextual-archive' );
		Newspack_Content_Blocks\Contextual_Query::forget_pagination_flag();

		$this->assertTrue( $found );
	}

	/**
	 * Create synced patterns holding an ordinary paginated Query Loop.
	 *
	 * @param int $count Number of patterns.
	 */
	private function create_query_loop_patterns( $count ) {
		$content = '<!-- wp:query {"query":{"inherit":true}} --><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template -->' . self::PAGINATION_MARKUP . '<!-- /wp:query -->';
		for ( $i = 0; $i < $count; $i++ ) {
			self::factory()->post->create(
				[
					'post_type'    => 'wp_block',
					'post_status'  => 'publish',
					'post_content' => $content,
				]
			);
		}
	}

	/**
	 * A synced pattern holding a contextual block and a Pagination block is
	 * found however many ordinary paginated Query Loop patterns the site has.
	 */
	public function test_contextual_synced_pattern_found_among_many_query_loop_patterns() {
		$this->create_query_loop_patterns( 101 );
		self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => self::contextual_block_markup( 3 ) . self::PAGINATION_MARKUP,
			]
		);
		Newspack_Content_Blocks\Contextual_Query::forget_pagination_flag();
		$found = Newspack_Content_Blocks\Contextual_Query::site_has_contextual_pagination();
		Newspack_Content_Blocks\Contextual_Query::forget_pagination_flag();

		$this->assertTrue( $found );
	}

	/**
	 * A Pagination block in a synced pattern pages a contextual block held
	 * elsewhere, past any number of Query Loop patterns.
	 */
	public function test_pagination_synced_pattern_found_among_many_query_loop_patterns() {
		register_block_pattern(
			'newspack-blocks-test/contextual-only',
			[
				'title'   => 'Contextual only',
				'content' => self::contextual_block_markup( 3 ),
			]
		);
		$this->create_query_loop_patterns( 101 );
		self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => self::PAGINATION_MARKUP,
			]
		);
		Newspack_Content_Blocks\Contextual_Query::forget_pagination_flag();
		$found = Newspack_Content_Blocks\Contextual_Query::site_has_contextual_pagination();
		unregister_block_pattern( 'newspack-blocks-test/contextual-only' );
		Newspack_Content_Blocks\Contextual_Query::forget_pagination_flag();

		$this->assertTrue( $found );
	}

	/**
	 * Pagination blocks inside synced Query Loops don't page a contextual
	 * synced pattern.
	 */
	public function test_pagination_inside_synced_query_loop_not_counted() {
		$this->create_query_loop_patterns( 3 );
		self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => self::contextual_block_markup( 3 ),
			]
		);
		Newspack_Content_Blocks\Contextual_Query::forget_pagination_flag();
		$found = Newspack_Content_Blocks\Contextual_Query::site_has_contextual_pagination();
		Newspack_Content_Blocks\Contextual_Query::forget_pagination_flag();

		$this->assertFalse( $found );
	}

	/**
	 * A Pagination block inside a Query Loop doesn't page contextual blocks, so
	 * it doesn't count towards the site's cached answer.
	 */
	public function test_pagination_inside_query_loop_not_counted_for_site() {
		register_block_pattern(
			'newspack-blocks-test/archive-with-query-loop',
			[
				'title'   => 'Archive with a Query Loop',
				'content' => self::contextual_block_markup( 3 ) . '<!-- wp:query {"query":{"inherit":true}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template -->' . self::PAGINATION_MARKUP . '</div><!-- /wp:query -->',
			]
		);
		Newspack_Content_Blocks\Contextual_Query::forget_pagination_flag();
		$found = Newspack_Content_Blocks\Contextual_Query::site_has_contextual_pagination();
		unregister_block_pattern( 'newspack-blocks-test/archive-with-query-loop' );
		Newspack_Content_Blocks\Contextual_Query::forget_pagination_flag();

		$this->assertFalse( $found );
	}

	/**
	 * Deleting a post revision keeps the cached answer; deleting a synced
	 * pattern forgets it.
	 */
	public function test_pagination_flag_forgotten_only_for_template_deletions() {
		$post_id     = self::factory()->post->create();
		$revision_id = wp_save_post_revision( $post_id );
		$pattern_id  = self::factory()->post->create( [ 'post_type' => 'wp_block' ] );

		set_transient( Newspack_Content_Blocks\Contextual_Query::PAGINATION_FLAG, 'yes' );
		wp_delete_post( $revision_id, true );
		$this->assertSame( 'yes', get_transient( Newspack_Content_Blocks\Contextual_Query::PAGINATION_FLAG ) );

		wp_delete_post( $pattern_id, true );
		$this->assertFalse( get_transient( Newspack_Content_Blocks\Contextual_Query::PAGINATION_FLAG ) );
	}

	/**
	 * On a single page, a deduplicating Static Carousel in the block template
	 * keeps its picks out of a Content Loop in the page's content.
	 */
	public function test_template_static_carousel_picks_excluded_on_singular() {
		$category_id = self::factory()->category->create();
		$posts       = $this->create_posts_in_category( 4, $category_id );
		$markup      = '<!-- wp:newspack-blocks/homepage-articles {"postsToShow":3} /-->';
		$page_id     = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => $markup,
			]
		);
		$this->go_to( get_permalink( $page_id ) );
		$GLOBALS['_wp_current_template_content'] = sprintf( '<!-- wp:newspack-blocks/carousel {"specificMode":true,"specificPosts":[%d]} /-->', $posts[0] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertSame( [ $posts[0] ], Newspack_Content_Blocks\Contextual_Query::get_template_specific_posts() );
		$this->assertSame( [ $posts[1], $posts[2], $posts[3] ], self::rendered_ids( do_blocks( $markup ) ) );
	}

	/**
	 * Only Content Loops count as contextual blocks of a template, whatever
	 * attributes a Carousel carries.
	 */
	public function test_template_carousel_is_not_a_contextual_block() {
		$GLOBALS['_wp_current_template_content'] = '<!-- wp:newspack-blocks/carousel {"contextualMode":true} /-->' . self::contextual_block_markup( 2 ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertSame( [ self::BLOCK_NAME ], array_column( Newspack_Content_Blocks\Contextual_Query::get_template_blocks(), 'blockName' ) );
	}

	/**
	 * A contextual block drops its Load more button when the template's
	 * Pagination block pages the archive, and keeps it otherwise.
	 */
	public function test_load_more_hidden_when_template_has_pagination() {
		$category_id = self::factory()->category->create();
		$this->create_posts_in_category( 8, $category_id );
		$this->go_to( get_category_link( $category_id ) );
		$attributes = self::render_attributes( self::contextual_attributes( [ 'moreButton' => true ] ) );

		$GLOBALS['_wp_current_template_content'] = self::contextual_block_markup( 3 ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$without_pagination                      = Newspack_Content_Blocks\Homepage_Articles\render( $attributes );
		self::reset_state();
		$GLOBALS['_wp_current_template_content'] = self::contextual_block_markup( 3 ) . self::PAGINATION_MARKUP; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$with_pagination                         = Newspack_Content_Blocks\Homepage_Articles\render( $attributes );

		$this->assertStringContainsString( 'data-next=', $without_pagination );
		$this->assertStringNotContainsString( 'data-next=', $with_pagination );
		$this->assertStringNotContainsString( 'has-more-button', $with_pagination );
	}

	/**
	 * On a single page, a template's Pagination block has no pages to link to,
	 * so a contextual block keeps its Load more button.
	 */
	public function test_load_more_kept_on_single_page_with_pagination() {
		$category_id = self::factory()->category->create();
		$this->create_posts_in_category( 8, $category_id );
		$page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$this->go_to( get_permalink( $page_id ) );
		$attributes = self::render_attributes( self::contextual_attributes( [ 'moreButton' => true ] ) );

		$GLOBALS['_wp_current_template_content'] = self::contextual_block_markup( 3 ) . self::PAGINATION_MARKUP; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$output                                  = Newspack_Content_Blocks\Homepage_Articles\render( $attributes );

		$this->assertTrue( is_singular() );
		$this->assertStringContainsString( 'has-more-button', $output );
	}

	/**
	 * A search with no results says so once, from the first contextual block,
	 * and only on its first page.
	 */
	public function test_empty_search_says_so_once() {
		$this->create_posts_in_category( 2, self::factory()->category->create() );
		$attributes = self::render_attributes( self::contextual_attributes() );

		$this->go_to( home_url( '/?s=zzqxnomatch' ) );
		$first  = Newspack_Content_Blocks\Homepage_Articles\render( $attributes );
		$second = Newspack_Content_Blocks\Homepage_Articles\render( $attributes );
		self::reset_state();
		$this->go_to( home_url( '/?s=zzqxnomatch&paged=2' ) );
		$paged = Newspack_Content_Blocks\Homepage_Articles\render( $attributes );

		$this->assertStringContainsString( 'Nothing matched your search.', $first );
		$this->assertEmpty( $second );
		$this->assertEmpty( $paged );
	}

	/**
	 * A search with results never says it found nothing, even when a later block runs out.
	 */
	public function test_search_with_results_does_not_say_nothing_matched() {
		$category_id = self::factory()->category->create();
		foreach ( $this->create_posts_in_category( 3, $category_id ) as $post_id ) {
			wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Zzqxmatch story ' . $post_id,
				]
			);
		}

		$this->go_to( home_url( '/?s=zzqxmatch' ) );
		$first  = Newspack_Content_Blocks\Homepage_Articles\render( self::render_attributes( self::contextual_attributes( [ 'postsToShow' => 4 ] ) ) );
		$second = Newspack_Content_Blocks\Homepage_Articles\render( self::render_attributes( self::contextual_attributes( [ 'postsToShow' => 6 ] ) ) );

		$this->assertStringContainsString( 'Zzqxmatch story', $first );
		$this->assertStringNotContainsString( 'Nothing matched your search.', (string) $second );
	}

	/**
	 * Outside a search, a contextual block with no posts renders nothing.
	 */
	public function test_empty_archive_renders_nothing() {
		$category_id = self::factory()->category->create();
		$this->go_to( get_category_link( $category_id ) );

		$this->assertEmpty( Newspack_Content_Blocks\Homepage_Articles\render( self::render_attributes( self::contextual_attributes() ) ) );
	}

	/**
	 * With a Pagination block only inside a Query Loop, core decides which pages exist.
	 */
	public function test_core_decides_pages_without_standalone_pagination() {
		update_option( 'posts_per_page', 2 );
		$this->go_to_paged_category_with_template(
			self::contextual_block_markup( 3, true ) . '<!-- wp:query {"query":{"inherit":true}} --><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template -->' . self::PAGINATION_MARKUP . '<!-- /wp:query -->',
			5,
			2
		);

		$this->assertFalse( is_404() );
		$this->assertSame( 3, $GLOBALS['wp_query']->max_num_pages, 'The main query keeps the Reading setting\'s page count.' );
	}

	/**
	 * Without a Pagination block, core decides which pages exist.
	 */
	public function test_core_decides_pages_without_any_pagination() {
		update_option( 'posts_per_page', 2 );
		$this->go_to_paged_category_with_template( self::contextual_block_markup( 3 ), 5, 3 );

		$this->assertFalse( is_404() );
		$this->assertSame( 3, $GLOBALS['wp_query']->max_num_pages );
	}

	/**
	 * A page past the contextual blocks' last page is a 404, even when the main query has posts there.
	 */
	public function test_page_past_contextual_pages_is_404() {
		update_option( 'posts_per_page', 2 );
		$this->go_to_paged_category_with_template(
			'<!-- wp:group --><div class="wp-block-group">' . self::contextual_block_markup( 3 ) . '</div><!-- /wp:group -->' . self::PAGINATION_MARKUP,
			5,
			3
		);

		$this->assertTrue( have_posts(), 'The main query still has posts on this page.' );
		$this->assertTrue( is_404() );
		$this->assertSame( 2, $GLOBALS['wp_query']->max_num_pages, 'The main query reports the contextual page count, not the Reading setting\'s.' );
	}

	/**
	 * A page the contextual blocks fill exists, even past the main query's last page.
	 */
	public function test_page_within_contextual_pages_exists_past_main_query() {
		update_option( 'posts_per_page', 10 );
		$this->go_to_paged_category_with_template( self::contextual_block_markup( 2 ) . self::PAGINATION_MARKUP, 5, 3 );

		$this->assertFalse( have_posts(), 'The main query has no posts on this page.' );
		$this->assertFalse( is_404() );
		$this->assertSame( 3, $GLOBALS['wp_query']->max_num_pages );
	}

	/**
	 * When every contextual block hides on later pages, the archive has one page.
	 */
	public function test_template_of_first_page_only_blocks_has_one_page() {
		update_option( 'posts_per_page', 2 );
		$this->go_to_paged_category_with_template(
			self::contextual_block_markup( 3, true ) . self::contextual_block_markup( 2, true ) . self::PAGINATION_MARKUP,
			10,
			2
		);

		$this->assertTrue( is_404() );
		$this->assertSame( 1, $GLOBALS['wp_query']->max_num_pages );
	}

	/**
	 * A Pagination block outside a Query Loop links the pages two stacked
	 * contextual blocks fill, on the first page and on later ones.
	 */
	public function test_standalone_pagination_links_contextual_pages() {
		update_option( 'posts_per_page', 10 );
		$template = self::contextual_block_markup( 2 ) . self::contextual_block_markup( 3 ) . self::PAGINATION_MARKUP;

		$this->go_to_paged_category_with_template( $template, 12, 1 );
		$this->assertSame( 3, $GLOBALS['wp_query']->max_num_pages, 'Five items a page over twelve items make three pages.' );
		$first_page = do_blocks( self::PAGINATION_MARKUP );

		$this->assertStringContainsString( '/page/2/', $first_page );
		$this->assertStringContainsString( '/page/3/', $first_page );
		$this->assertStringContainsString( 'class="wp-block-query-pagination-next"', $first_page );
		$this->assertStringNotContainsString( 'wp-block-query-pagination-previous', $first_page );
		$this->assertStringNotContainsString( 'query-page', $first_page );

		$category_link = get_category_link( get_queried_object_id() );
		$this->go_to( add_query_arg( 'paged', 2, $category_link ) );
		$second_page = do_blocks( self::PAGINATION_MARKUP );

		$this->assertFalse( is_404() );
		$this->assertMatchesRegularExpression( '#<span aria-current="page" class="page-numbers current">2</span>#', $second_page );
		$this->assertMatchesRegularExpression( '#<a href="[^"]*/page/3/[^"]*" class="wp-block-query-pagination-next"#', $second_page );
		$this->assertStringContainsString( 'wp-block-query-pagination-previous', $second_page );
	}

	/**
	 * A Pagination block inside a Query Loop keeps paging that Query Loop.
	 */
	public function test_pagination_inside_query_loop_keeps_its_query() {
		$category_id = self::factory()->category->create();
		$this->create_posts_in_category( 3, $category_id );
		$this->go_to( get_category_link( $category_id ) );

		$markup = do_blocks(
			'<!-- wp:query {"queryId":7,"query":{"perPage":1,"postType":"post","inherit":false}} --><div class="wp-block-query">' . self::PAGINATION_MARKUP . '</div><!-- /wp:query -->'
		);

		$this->assertStringContainsString( 'query-7-page=2', $markup );
		$this->assertStringNotContainsString( '/page/2/', $markup );
	}

	/**
	 * The context of a Load More request is cast and checked.
	 */
	public function test_sanitize_context() {
		register_taxonomy( 'np_private_tax', 'post', [ 'public' => false ] );
		$category_id = self::factory()->category->create();

		$this->assertSame(
			[
				'taxonomy' => 'category',
				'terms'    => [ $category_id, 7 ],
				'year'     => 2026,
				's'         => 'local news',
				'post_type' => [ 'post' ],
			],
			Newspack_Content_Blocks\Contextual_Query::sanitize_context(
				[
					'taxonomy'  => 'category',
					'terms'     => $category_id . ',abc,7,-3',
					'year'      => '2026',
					'monthnum'  => '13',
					'author'    => 'x',
					's'         => '<b>local</b> news',
					'post_type' => [ 'post', 'not_a_type', [ 'nested' ] ],
					'tax_query' => [ 'anything' ],
				]
			)
		);
		$this->assertSame( [], Newspack_Content_Blocks\Contextual_Query::sanitize_context( [ 'taxonomy' => 'np_private_tax', 'terms' => [ 1 ] ] ) );
		$this->assertSame( [], Newspack_Content_Blocks\Contextual_Query::sanitize_context( 'category' ) );

		unregister_taxonomy( 'np_private_tax' );
	}

	/**
	 * The editor previews a contextual block in a post as related posts: posts
	 * sharing the categories picked for it, never the post itself, and nothing
	 * from a context it cannot trust.
	 */
	public function test_editor_preview_shows_related_posts() {
		$category_id = self::factory()->category->create();
		$related     = $this->create_posts_in_category( 3, $category_id );
		self::factory()->post->create();
		$current = $related[0];
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$preview = function ( $params ) {
			$request = new WP_REST_Request( 'GET', '/newspack-blocks/v1/newspack-blocks-posts' );
			$request->set_query_params( array_merge( [ 'contextualMode' => 1 ], $params ) );
			return wp_list_pluck( rest_do_request( $request )->get_data(), 'id' );
		};
		$context = [
			'taxonomy'   => 'category',
			'terms'      => [ $category_id ],
			'post_type'  => [ 'post' ],
			'exclude_id' => $current,
		];

		$this->assertSame( array_slice( $related, 1 ), $preview( [ 'contextualQuery' => $context ] ) );
		$this->assertSame(
			array_slice( $related, 1 ),
			$preview(
				[
					'contextualQuery' => $context,
					'exclude'         => [ 999999 ],
				]
			),
			'Deduplication keeps the post itself out.'
		);
		$this->assertNotContains(
			$current,
			$preview(
				[
					'postsToShow'     => 10,
					'contextualQuery' => [
						'taxonomy'   => 'not_a_taxonomy',
						'terms'      => [ $category_id ],
						'exclude_id' => $current,
					],
				]
			),
			'An unknown taxonomy falls back to the latest posts, still without the post itself.'
		);
	}

	/**
	 * In the editor, a contextual block is deduplicated like on the front end: against
	 * the starting list and other contextual blocks, not the Dynamic blocks above it.
	 */
	public function test_editor_batch_dedupes_contextual_blocks_like_the_front_end() {
		$category_id = self::factory()->category->create();
		$posts       = $this->create_posts_in_category( 6, $category_id );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$context = [
			'taxonomy' => 'category',
			'terms'    => [ $category_id ],
		];
		$query   = function ( $client_id, $posts_query ) {
			return [
				'clientId'    => $client_id,
				'deduplicate' => true,
				'postsQuery'  => array_merge( [ 'postsToShow' => 2 ], $posts_query ),
			];
		};

		$request = new WP_REST_Request( 'POST', '/newspack-blocks/v1/newspack-blocks-posts-batch' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				[
					'exclude'            => [ $posts[5] ],
					'contextual_exclude' => [ $posts[5] ],
					'queries'            => [
						$query( 'dynamic', [ 'categories' => [ $category_id ] ] ),
						$query(
							'first',
							[
								'contextualMode'  => true,
								'contextualQuery' => $context,
							]
						),
						$query(
							'second',
							[
								'contextualMode'  => true,
								'contextualQuery' => $context,
							]
						),
					],
				]
			)
		);
		$ids = [];
		foreach ( rest_do_request( $request )->get_data() as $result ) {
			$ids[ $result['clientId'] ] = wp_list_pluck( $result['posts'], 'id' );
		}

		$this->assertSame( array_slice( $posts, 0, 2 ), $ids['dynamic'] );
		$this->assertSame( array_slice( $posts, 0, 2 ), $ids['first'] );
		$this->assertSame( array_slice( $posts, 2, 2 ), $ids['second'] );
	}

	/**
	 * Load More finds where a deep page starts without loading every post before it.
	 */
	public function test_articles_endpoint_offset_correction_stays_bounded() {
		$category_id = self::factory()->category->create();
		$posts       = $this->create_posts_in_category( 12, $category_id );
		wp_set_current_user( 0 );
		$largest_page_size = 0;
		$track             = function ( $query ) use ( &$largest_page_size ) {
			$largest_page_size = max( $largest_page_size, (int) $query->get( 'posts_per_page' ) );
		};
		add_action( 'pre_get_posts', $track );

		// The page shows posts 8 and 9; posts 0 and 7 also appear elsewhere on it.
		$exclude_ids = [ $posts[0], $posts[7], $posts[8], $posts[9] ];
		$request     = new WP_REST_Request( 'GET', '/newspack-blocks/v1/articles' );
		$request->set_query_params(
			[
				'contextualMode'   => 1,
				'postsToShow'      => 2,
				'moreButton'       => 1,
				'contextualOffset' => 8,
				'contextualQuery'  => [
					'taxonomy' => 'category',
					'terms'    => [ $category_id ],
				],
				'exclude_ids'      => implode( ',', $exclude_ids ),
			]
		);
		$ids = rest_do_request( $request )->get_data()['ids'];
		remove_action( 'pre_get_posts', $track );

		$this->assertSame( [ $posts[10], $posts[11] ], $ids );
		$this->assertLessThanOrEqual( count( $exclude_ids ) + 1, $largest_page_size );
	}

	/**
	 * Load More continues a contextual block from the posts the page has not shown,
	 * and drops context it cannot trust.
	 */
	public function test_articles_endpoint_continues_contextual_block() {
		$category_id = self::factory()->category->create();
		$posts       = $this->create_posts_in_category( 10, $category_id );
		$private_id  = self::factory()->post->create(
			[
				'post_status'   => 'private',
				'post_category' => [ $category_id ],
			]
		);
		self::factory()->post->create( [ 'post_status' => 'publish' ] );
		wp_set_current_user( 0 );

		// Page 2 of an archive with two 2-post blocks has shown posts 4 to 7.
		$request = new WP_REST_Request( 'GET', '/newspack-blocks/v1/articles' );
		$request->set_query_params(
			[
				'contextualMode'   => 1,
				'postsToShow'      => 2,
				'moreButton'       => 1,
				'contextualOffset' => 4,
				'contextualQuery'  => [
					'taxonomy'  => 'category',
					'terms'     => [ $category_id ],
					'post_type' => [ 'post', 'attachment_x' ],
				],
				'exclude_ids'      => implode( ',', array_slice( $posts, 4, 4 ) ),
			]
		);
		$data = rest_do_request( $request )->get_data();

		$this->assertSame( array_slice( $posts, 8, 2 ), $data['ids'] );
		$this->assertNotContains( $private_id, $data['ids'] );
		$this->assertSame( '', $data['next'] );

		// A post from page 1 shown elsewhere on this page does not shift the offset.
		$params                = $request->get_query_params();
		$params['exclude_ids'] = implode( ',', array_merge( [ $posts[0] ], array_slice( $posts, 4, 4 ) ) );
		$request->set_query_params( $params );
		$this->assertSame( array_slice( $posts, 8, 2 ), rest_do_request( $request )->get_data()['ids'] );
	}

	/**
	 * A sticky-first lead and a default-order block below it page through one
	 * sequence, so the second block neither repeats the sticky post nor skips
	 * the newest one, and its Load More keeps that order.
	 */
	public function test_stacked_blocks_share_the_sticky_first_order() {
		$category_id = self::factory()->category->create();
		$posts       = $this->create_posts_in_category( 6, $category_id );
		$sticky_id   = $posts[5];
		stick_post( $sticky_id );
		$GLOBALS['_wp_current_template_content'] = sprintf( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			'<!-- wp:%1$s {"contextualMode":true,"postsToShow":1,"stickyFirst":true} /--><!-- wp:%1$s {"contextualMode":true,"postsToShow":2,"moreButton":true} /-->',
			self::BLOCK_NAME
		);
		$this->go_to( get_category_link( $category_id ) );

		$lead   = self::rendered_ids( Newspack_Content_Blocks\Homepage_Articles\render( self::render_attributes( self::contextual_attributes( [ 'postsToShow' => 1, 'stickyFirst' => true ] ) ) ) );
		$html   = Newspack_Content_Blocks\Homepage_Articles\render( self::render_attributes( self::contextual_attributes( [ 'postsToShow' => 2, 'moreButton' => true ] ) ) );
		$second = self::rendered_ids( $html );
		unstick_post( $sticky_id );

		$this->assertSame( [ $sticky_id ], $lead );
		$this->assertSame( [ $posts[0], $posts[1] ], $second );
		$this->assertMatchesRegularExpression( '/data-next="[^"]*stickyFirst=1/', $html, 'Load More asks for the order the block was rendered in.' );
	}

	/**
	 * The editor previews a stack in the order the front end shows it: when a
	 * block below a default-order lead puts sticky posts first, the lead does too.
	 */
	public function test_editor_batch_shares_the_sticky_first_order() {
		$category_id = self::factory()->category->create();
		$posts       = $this->create_posts_in_category( 4, $category_id );
		$sticky_id   = $posts[3];
		stick_post( $sticky_id );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$query = function ( $client_id, $posts_query ) use ( $category_id ) {
			return [
				'clientId'    => $client_id,
				'deduplicate' => true,
				'postsQuery'  => array_merge(
					[
						'postsToShow'     => 2,
						'contextualMode'  => true,
						'contextualQuery' => [
							'taxonomy' => 'category',
							'terms'    => [ $category_id ],
						],
					],
					$posts_query
				),
			];
		};

		$request = new WP_REST_Request( 'POST', '/newspack-blocks/v1/newspack-blocks-posts-batch' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				[
					'queries' => [
						$query( 'lead', [] ),
						$query( 'rest', [ 'stickyFirst' => true ] ),
					],
				]
			)
		);
		$ids = [];
		foreach ( rest_do_request( $request )->get_data() as $result ) {
			$ids[ $result['clientId'] ] = wp_list_pluck( $result['posts'], 'id' );
		}
		unstick_post( $sticky_id );

		$this->assertSame( [ $sticky_id, $posts[0] ], $ids['lead'] );
		$this->assertSame( [ $posts[1], $posts[2] ], $ids['rest'] );
	}

	/**
	 * On a single post, a contextual block leaves out the posts that Static
	 * blocks in the template, and in synced patterns it references, pick, and
	 * so does its Load More.
	 */
	public function test_singular_contextual_block_skips_template_static_picks() {
		$category_id = self::factory()->category->create();
		$related     = $this->create_posts_in_category( 6, $category_id );
		$current     = self::factory()->post->create(
			[
				'post_category' => [ $category_id ],
				'post_date'     => '2026-02-01 00:00:00',
			]
		);
		$synced      = self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => sprintf( '<!-- wp:%s {"specificMode":true,"specificPosts":[%d]} /-->', self::BLOCK_NAME, $related[1] ),
			]
		);
		$GLOBALS['_wp_current_template_content'] = sprintf( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			'<!-- wp:%1$s {"specificMode":true,"specificPosts":[%2$d]} /--><!-- wp:block {"ref":%3$d} /--><!-- wp:%1$s {"contextualMode":true,"postsToShow":2,"moreButton":true} /-->',
			self::BLOCK_NAME,
			$related[0],
			$synced
		);
		$this->go_to( get_permalink( $current ) );
		the_post();

		$html = Newspack_Content_Blocks\Homepage_Articles\render( self::render_attributes( self::contextual_attributes( [ 'postsToShow' => 2, 'moreButton' => true ] ) ) );

		$this->assertSame( [ $related[2], $related[3] ], self::rendered_ids( $html ) );
		$this->assertMatchesRegularExpression( '/data-next="([^"]+)"/', $html );
		preg_match( '/data-next="([^"]+)"/', $html, $match );
		wp_parse_str( wp_parse_url( html_entity_decode( $match[1] ), PHP_URL_QUERY ), $params );
		$params['exclude_ids'] = implode( ',', [ $current, $related[2], $related[3] ] );
		$request               = new WP_REST_Request( 'GET', '/newspack-blocks/v1/articles' );
		$request->set_query_params( $params );
		$this->assertSame( [ $related[4], $related[5] ], rest_do_request( $request )->get_data()['ids'] );
	}

	/**
	 * Restrictions that pre_get_posts adds to a sticky-first query carry into
	 * the queries that read its sticky posts and the rest.
	 */
	public function test_sticky_first_keeps_restrictions_from_pre_get_posts() {
		$hidden_id = self::factory()->category->create();
		$hidden    = self::factory()->post->create( [ 'post_category' => [ $hidden_id ] ] );
		$shown     = self::factory()->post->create_many( 2 );
		stick_post( $hidden );
		$hide = function ( $query ) use ( $hidden_id ) {
			if ( $query->get( 'newspack_sticky_first' ) ) {
				$query->set( 'category__not_in', [ $hidden_id ] );
			}
		};
		add_action( 'pre_get_posts', $hide );

		$query = new WP_Query(
			[
				'posts_per_page'        => 10,
				'ignore_sticky_posts'   => true,
				'newspack_sticky_first' => [ $hidden ],
			]
		);

		remove_action( 'pre_get_posts', $hide );
		unstick_post( $hidden );

		$this->assertNotContains( $hidden, wp_list_pluck( $query->posts, 'ID' ) );
		$this->assertEqualsCanonicalizing( $shown, wp_list_pluck( $query->posts, 'ID' ) );
	}

	/**
	 * A caller's own list of categories reaches the sticky-first queries whole.
	 */
	public function test_sticky_first_keeps_a_callers_category_list() {
		$first_id  = self::factory()->category->create();
		$second_id = self::factory()->category->create();
		$sticky    = self::factory()->post->create( [ 'post_category' => [ $first_id ] ] );
		$second    = self::factory()->post->create( [ 'post_category' => [ $second_id ] ] );
		stick_post( $sticky );

		$query = new WP_Query(
			[
				'posts_per_page'        => 10,
				'ignore_sticky_posts'   => true,
				'cat'                   => $first_id . ',' . $second_id,
				'newspack_sticky_first' => [ $sticky ],
			]
		);
		unstick_post( $sticky );

		$this->assertSame( [ $sticky, $second ], wp_list_pluck( $query->posts, 'ID' ) );
	}

	/**
	 * Sticky-first queries over several categories keep posts from every one
	 * of them, not just the first.
	 */
	public function test_sticky_first_keeps_every_queried_category() {
		$first_id  = self::factory()->category->create();
		$second_id = self::factory()->category->create();
		$sticky    = self::factory()->post->create( [ 'post_category' => [ $first_id ] ] );
		$second    = self::factory()->post->create( [ 'post_category' => [ $second_id ] ] );
		stick_post( $sticky );

		$query = new WP_Query(
			[
				'posts_per_page'        => 10,
				'ignore_sticky_posts'   => true,
				'category__in'          => [ $first_id, $second_id ],
				'newspack_sticky_first' => [ $sticky ],
			]
		);
		unstick_post( $sticky );

		$this->assertSame( [ $sticky, $second ], wp_list_pluck( $query->posts, 'ID' ) );
	}

	/**
	 * On a single post, a default-order block in the post's content already
	 * reads the stack in the sticky-first order a later block in the content,
	 * or in a synced pattern it references, asks for, with no block template.
	 */
	public function test_post_content_blocks_share_the_sticky_first_order() {
		$category_id = self::factory()->category->create();
		$related     = $this->create_posts_in_category( 5, $category_id );
		$sticky_id   = $related[4];
		stick_post( $sticky_id );
		$synced  = self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => sprintf( '<!-- wp:%s {"contextualMode":true,"postsToShow":2,"stickyFirst":true} /-->', self::BLOCK_NAME ),
			]
		);
		$current = self::factory()->post->create(
			[
				'post_category' => [ $category_id ],
				'post_date'     => '2026-02-01 00:00:00',
				'post_content'  => sprintf( '<!-- wp:%1$s {"contextualMode":true,"postsToShow":1} /--><!-- wp:block {"ref":%2$d} /-->', self::BLOCK_NAME, $synced ),
			]
		);
		$this->go_to( get_permalink( $current ) );
		the_post();

		$lead = self::rendered_ids( Newspack_Content_Blocks\Homepage_Articles\render( self::render_attributes( self::contextual_attributes( [ 'postsToShow' => 1 ] ) ) ) );
		$rest = self::rendered_ids( Newspack_Content_Blocks\Homepage_Articles\render( self::render_attributes( self::contextual_attributes( [ 'postsToShow' => 2, 'stickyFirst' => true ] ) ) ) );
		unstick_post( $sticky_id );

		$this->assertSame( [ $sticky_id ], $lead );
		$this->assertSame( [ $related[0], $related[1] ], $rest );
	}

	/**
	 * Load More continues a contextual block from how many posts it shows, so it
	 * sends only the IDs other blocks show.
	 */
	public function test_articles_endpoint_continues_contextual_block_from_its_shown_count() {
		$category_id = self::factory()->category->create();
		$posts       = $this->create_posts_in_category( 12, $category_id );
		wp_set_current_user( 0 );

		// Page 2 of an archive with two 2-post blocks: the first shows posts 4 and 5, this
		// one posts 6 and 7, and a block elsewhere shows post 0 from page 1.
		$request = new WP_REST_Request( 'GET', '/newspack-blocks/v1/articles' );
		$request->set_query_params(
			[
				'contextualMode'   => 1,
				'postsToShow'      => 2,
				'moreButton'       => 1,
				'contextualOffset' => 4,
				'contextualQuery'  => [
					'taxonomy' => 'category',
					'terms'    => [ $category_id ],
				],
				'exclude_ids'      => implode( ',', [ $posts[0], $posts[4], $posts[5] ] ),
				'shown_count'      => 2,
				'last_shown_id'    => $posts[7],
			]
		);

		$this->assertSame( array_slice( $posts, 8, 2 ), rest_do_request( $request )->get_data()['ids'] );
	}
}
