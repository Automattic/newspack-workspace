<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class ContentLoopV2Test
 *
 * @package Newspack_Content_Blocks
 */

use Newspack_Content_Blocks\Content_Loop;

/**
 * Content Loop v2 tests. Tests that need the flag on define it, so they run in
 * their own process.
 */
class ContentLoopV2Test extends WP_UnitTestCase_Blocks { // phpcs:ignore

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		unset( $GLOBALS['newspack_blocks_post_id'], $GLOBALS['newspack_blocks_all_specific_posts_ids'] );
		\Newspack_Content_Blocks\Blocks::reset_deduplication();
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		unset( $GLOBALS['newspack_blocks_post_id'], $GLOBALS['newspack_blocks_all_specific_posts_ids'] );
		wp_reset_postdata();
		parent::tear_down();
	}

	/**
	 * Turn the flag on. Only call from a test that runs in its own process.
	 */
	private static function enable_v2() {
		define( 'NEWSPACK_CONTENT_LOOP_V2', true ); // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing
	}

	/**
	 * Create published posts, newest first.
	 *
	 * @param int    $count  How many.
	 * @param string $prefix Title prefix.
	 * @return int[] Post IDs, newest first.
	 */
	private static function create_posts( $count, $prefix = 'Loop post' ) {
		$ids = [];
		for ( $i = 1; $i <= $count; $i++ ) {
			$ids[] = self::factory()->post->create(
				[
					'post_status' => 'publish',
					'post_title'  => "$prefix $i",
					'post_date'   => gmdate( 'Y-m-d H:i:s', time() - $i * HOUR_IN_SECONDS ),
				]
			);
		}
		return $ids;
	}

	/**
	 * Make a page holding the given content the current post.
	 *
	 * @param string $content Page content.
	 * @return WP_Post
	 */
	private static function set_current_page( $content ) {
		$page_id         = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'The page title',
				'post_content' => $content,
			]
		);
		$GLOBALS['post'] = get_post( $page_id );
		setup_postdata( $GLOBALS['post'] );
		return $GLOBALS['post'];
	}

	/**
	 * Post IDs in the order the output lists them.
	 *
	 * @param string $html Rendered markup.
	 * @return int[]
	 */
	private static function rendered_post_ids( $html ) {
		preg_match_all( '/<article[^>]*data-post-id="(\d+)"/', $html, $matches );
		return array_map( 'intval', $matches[1] );
	}

	/**
	 * Saved markup of a parent holding an item holding a Post Title block.
	 *
	 * @param string $item_inner Inner markup of the item template.
	 * @param array  $attrs      Parent attributes.
	 * @return string
	 */
	private static function loop_markup( $item_inner = '<!-- wp:post-title /-->', $attrs = [] ) {
		$attrs_json = $attrs ? ' ' . wp_json_encode( $attrs ) : '';
		return '<!-- wp:newspack-blocks/content-loop' . $attrs_json . ' -->'
			. '<!-- wp:newspack-blocks/content-loop-item -->'
			. $item_inner
			. '<!-- /wp:newspack-blocks/content-loop-item -->'
			. '<!-- /wp:newspack-blocks/content-loop -->';
	}

	/**
	 * Without the constant, v2 is off.
	 */
	public function test_is_enabled_false_without_constant() {
		$this->assertFalse( defined( 'NEWSPACK_CONTENT_LOOP_V2' ) );
		$this->assertFalse( Content_Loop::is_enabled() );
	}

	/**
	 * With the flag off both blocks stay registered, so saved content keeps a render
	 * callback, but the inserter does not offer them.
	 */
	public function test_blocks_registered_and_hidden_when_flag_off() {
		$registry = WP_Block_Type_Registry::get_instance();
		foreach ( [ Content_Loop::PARENT_BLOCK, Content_Loop::ITEM_BLOCK ] as $name ) {
			$block_type = $registry->get_registered( $name );
			$this->assertNotNull( $block_type, "$name is registered." );
			$this->assertFalse( $block_type->supports['inserter'], "$name is hidden from the inserter." );
			$this->assertTrue( $block_type->skip_inner_blocks, "$name renders its own inner blocks." );
		}
	}

	/**
	 * With the flag off a saved v2 block prints nothing: no layout markup and no
	 * post block rendered against the page itself.
	 */
	public function test_blocks_render_nothing_when_flag_off() {
		$page_id         = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'The page title',
			]
		);
		$GLOBALS['post'] = get_post( $page_id );
		setup_postdata( $GLOBALS['post'] );

		$output = do_blocks( self::loop_markup( '<!-- wp:group --><div class="wp-block-group"><!-- wp:post-title /--></div><!-- /wp:group -->' ) );

		$this->assertSame( '', trim( $output ) );
		$this->assertStringNotContainsString( 'The page title', $output );
		wp_reset_postdata();
	}

	/**
	 * With the flag on both blocks are offered in the inserter.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_blocks_insertable_when_flag_on() {
		define( 'NEWSPACK_CONTENT_LOOP_V2', true ); // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing
		unregister_block_type( Content_Loop::PARENT_BLOCK );
		unregister_block_type( Content_Loop::ITEM_BLOCK );
		Content_Loop::register_blocks();

		$registry = WP_Block_Type_Registry::get_instance();
		foreach ( [ Content_Loop::PARENT_BLOCK, Content_Loop::ITEM_BLOCK ] as $name ) {
			$block_type = $registry->get_registered( $name );
			$this->assertNotNull( $block_type, "$name is registered." );
			$this->assertNotFalse( $block_type->supports['inserter'] ?? true, "$name is offered in the inserter." );
		}
	}

	/**
	 * A parent whose item template was deleted renders nothing.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_parent_renders_nothing_without_item_child() {
		self::enable_v2();
		self::create_posts( 2 );
		$markup = '<!-- wp:newspack-blocks/content-loop --><!-- /wp:newspack-blocks/content-loop -->';
		self::set_current_page( $markup );

		$this->assertSame( '', trim( do_blocks( $markup ) ) );
	}

	/**
	 * The item template renders its inner blocks once per post, newest first, each
	 * in an article carrying the post ID, inside one posts container.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_item_renders_inner_blocks_per_post() {
		self::enable_v2();
		$post_ids = self::create_posts( 3 );
		$markup   = self::loop_markup();
		self::set_current_page( $markup );

		$output = do_blocks( $markup );

		$this->assertSame( $post_ids, self::rendered_post_ids( $output ) );
		$this->assertSame( 3, substr_count( $output, '<article' ) );
		$this->assertSame( 1, substr_count( $output, 'data-posts' ) );
		$title_positions = array_map(
			function ( $title ) use ( $output ) {
				return strpos( $output, $title );
			},
			[ 'Loop post 1', 'Loop post 2', 'Loop post 3' ]
		);
		$this->assertNotContains( false, $title_positions, 'Every post title is printed.' );
		$sorted = $title_positions;
		sort( $sorted );
		$this->assertSame( $sorted, $title_positions, 'Titles are in date order.' );
		$this->assertStringNotContainsString( 'The page title', $output );
	}

	/**
	 * Post context reaches blocks nested inside other blocks in the item.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_item_receives_post_context() {
		self::enable_v2();
		self::create_posts( 2 );
		$markup = self::loop_markup( '<!-- wp:group --><div class="wp-block-group"><!-- wp:post-title /--></div><!-- /wp:group -->' );
		self::set_current_page( $markup );

		$output = do_blocks( $markup );

		$this->assertStringContainsString( 'Loop post 1', $output );
		$this->assertStringContainsString( 'Loop post 2', $output );
		$this->assertStringNotContainsString( 'The page title', $output );
	}

	/**
	 * The global post is the page again once the loop has rendered.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_global_post_restored_after_render() {
		self::enable_v2();
		self::create_posts( 2 );
		$markup = self::loop_markup();
		$page   = self::set_current_page( $markup );

		do_blocks( $markup );

		$this->assertSame( $page->ID, get_the_ID() );
		$this->assertSame( $page->ID, $GLOBALS['post']->ID );
		$this->assertSame( $markup, get_the_content(), 'Post data is the page again, not the last item.' );
	}

	/**
	 * Two deduplicating v2 blocks on one page show different posts.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_two_blocks_do_not_repeat_posts_when_deduplicating() {
		self::enable_v2();
		$post_ids = self::create_posts( 6 );
		$markup   = self::loop_markup() . self::loop_markup();
		self::set_current_page( $markup );

		$rendered_ids = self::rendered_post_ids( do_blocks( $markup ) );

		$this->assertSame( $post_ids, $rendered_ids );
	}

	/**
	 * A v1 Content Loop below a v2 one skips the posts the v2 block showed.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_v1_block_below_v2_skips_its_posts() {
		self::enable_v2();
		$post_ids = self::create_posts( 6 );
		$markup   = self::loop_markup() . '<!-- wp:newspack-blocks/homepage-articles {"postsToShow":3} /-->';
		self::set_current_page( $markup );

		$rendered_ids = self::rendered_post_ids( do_blocks( $markup ) );

		$this->assertSame( $post_ids, $rendered_ids );
	}

	/**
	 * A post with no featured image and no excerpt still gets its item.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_post_without_image_or_excerpt_renders_item() {
		self::enable_v2();
		$post_id = self::factory()->post->create(
			[
				'post_status'  => 'publish',
				'post_title'   => 'Bare post',
				'post_content' => '',
				'post_excerpt' => '',
			]
		);
		$markup  = self::loop_markup( '<!-- wp:post-featured-image /--><!-- wp:post-title /--><!-- wp:post-excerpt /-->', [ 'postsToShow' => 1 ] );
		self::set_current_page( $markup );

		$output = do_blocks( $markup );

		$this->assertSame( [ $post_id ], self::rendered_post_ids( $output ) );
		$this->assertStringContainsString( 'Bare post', $output );
	}
}
