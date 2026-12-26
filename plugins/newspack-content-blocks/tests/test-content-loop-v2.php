<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class ContentLoopV2Test
 *
 * @package Newspack_Content_Blocks
 */

use Newspack_Content_Blocks\Content_Loop;

/**
 * Content Loop v2 tests. The test site's theme is not Newspack Block Theme, so
 * v2 is not available unless a test makes it so.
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
	 * Make v2 available, as Newspack Block Theme does.
	 */
	private static function enable_v2() {
		add_filter( 'newspack_content_blocks_content_loop_v2_available', '__return_true' );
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
	 * v2 is not available on a theme other than Newspack Block Theme.
	 */
	public function test_not_available_on_other_theme() {
		$this->assertNotSame( 'newspack-block-theme', get_template() );
		$this->assertFalse( Content_Loop::is_available() );
	}

	/**
	 * v2 is available on Newspack Block Theme and its child themes, whose template
	 * is Newspack Block Theme, and not on another block theme or a classic theme.
	 *
	 * @dataProvider data_themes
	 *
	 * @param string $template   Active theme's template: the parent theme, or the theme itself.
	 * @param string $stylesheet Active theme.
	 * @param bool   $available  Whether v2 is available.
	 */
	public function test_availability_follows_the_parent_theme( $template, $stylesheet, $available ) {
		add_filter(
			'template',
			function () use ( $template ) {
				return $template;
			}
		);
		add_filter(
			'stylesheet',
			function () use ( $stylesheet ) {
				return $stylesheet;
			}
		);
		$this->assertSame( $available, Content_Loop::is_available() );
	}

	/**
	 * Themes and whether v2 is available with them.
	 *
	 * @return array
	 */
	public function data_themes() {
		return [
			'Newspack Block Theme'               => [ 'newspack-block-theme', 'newspack-block-theme', true ],
			'a child of Newspack Block Theme'    => [ 'newspack-block-theme', 'publisher-child', true ],
			'another block theme'                => [ 'twentytwentyfive', 'twentytwentyfive', false ],
			'Newspack Theme'                     => [ 'newspack-theme', 'newspack-theme', false ],
			'a child of Newspack Theme'          => [ 'newspack-theme', 'newspack-sacha', false ],
			'a child named like the block theme' => [ 'twentytwentyfive', 'newspack-block-theme', false ],
		];
	}

	/**
	 * The filter can turn v2 off on Newspack Block Theme, or on elsewhere.
	 */
	public function test_filter_overrides_availability() {
		add_filter(
			'template',
			function () {
				return 'newspack-block-theme';
			}
		);
		add_filter( 'newspack_content_blocks_content_loop_v2_available', '__return_false' );
		$this->assertFalse( Content_Loop::is_available() );

		remove_all_filters( 'template' );
		remove_all_filters( 'newspack_content_blocks_content_loop_v2_available' );
		add_filter( 'newspack_content_blocks_content_loop_v2_available', '__return_true' );
		$this->assertTrue( Content_Loop::is_available() );
	}

	/**
	 * Where v2 is not available both blocks stay registered, so saved content keeps
	 * a render callback, but the inserter does not offer them.
	 */
	public function test_blocks_registered_and_hidden_when_not_available() {
		$registry = WP_Block_Type_Registry::get_instance();
		foreach ( [ Content_Loop::PARENT_BLOCK, Content_Loop::ITEM_BLOCK ] as $name ) {
			$block_type = $registry->get_registered( $name );
			$this->assertNotNull( $block_type, "$name is registered." );
			$this->assertFalse( $block_type->supports['inserter'], "$name is hidden from the inserter." );
			$this->assertTrue( $block_type->skip_inner_blocks, "$name renders its own inner blocks." );
		}
	}

	/**
	 * The v2 parent block is titled plain Content Loop.
	 */
	public function test_parent_block_title() {
		$this->assertSame( 'Content Loop', WP_Block_Type_Registry::get_instance()->get_registered( Content_Loop::PARENT_BLOCK )->title );
	}

	/**
	 * The v2 pattern category is labelled Newspack Content Loop.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_pattern_category_label() {
		add_filter( 'newspack_content_blocks_content_loop_v2_available', '__return_true' );
		Content_Loop::register_patterns();
		$category = WP_Block_Pattern_Categories_Registry::get_instance()->get_registered( Content_Loop::PATTERN_CATEGORY );
		$this->assertSame( 'Newspack Content Loop', $category['label'] );
	}

	/**
	 * Where v2 is not available, as after switching away from Newspack Block
	 * Theme, a saved v2 block still renders its posts.
	 */
	public function test_blocks_render_when_not_available() {
		$post_ids = self::create_posts( 2 );
		$markup   = self::loop_markup( '<!-- wp:group --><div class="wp-block-group"><!-- wp:post-title /--></div><!-- /wp:group -->' );
		self::set_current_page( $markup );

		$this->assertFalse( Content_Loop::is_available() );
		$output = do_blocks( $markup );

		$this->assertSame( $post_ids, self::rendered_post_ids( $output ) );
		$this->assertStringContainsString( 'Loop post 1', $output );
		$this->assertStringNotContainsString( 'The page title', $output );
	}

	/**
	 * Switching theme changes what the inserter offers, not what a saved v2
	 * block renders.
	 */
	public function test_theme_switch_does_not_change_rendering() {
		self::create_posts( 3 );
		$markup = self::loop_markup();
		self::set_current_page( $markup );
		$without = do_blocks( $markup );

		unset( $GLOBALS['newspack_blocks_post_id'] );
		\Newspack_Content_Blocks\Blocks::reset_deduplication();
		add_filter(
			'template',
			function () {
				return 'newspack-block-theme';
			}
		);
		$this->assertTrue( Content_Loop::is_available() );
		$with = do_blocks( $markup );

		$this->assertNotEmpty( self::rendered_post_ids( $without ) );
		$this->assertSame( $without, $with );
	}

	/**
	 * Where v2 is available both blocks are offered in the inserter.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_blocks_insertable_when_available() {
		add_filter( 'newspack_content_blocks_content_loop_v2_available', '__return_true' );
		unregister_block_type( Content_Loop::PARENT_BLOCK );
		unregister_block_type( Content_Loop::ITEM_BLOCK );
		unregister_block_type( Content_Loop::LOAD_MORE_BLOCK );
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
	 * The post a deduplicating block names and leaves out is the post being viewed,
	 * whatever the global post is while it renders.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_current_post_id_is_the_viewed_post() {
		self::enable_v2();
		$post_ids = self::create_posts( 5 );
		$markup   = self::loop_markup( '<!-- wp:post-title /-->', [ 'postsToShow' => 3 ] );
		$this->go_to( get_permalink( $post_ids[0] ) );
		$GLOBALS['post'] = get_post( $post_ids[2] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );

		$output = do_blocks( $markup );

		$this->assertStringContainsString( 'data-current-post-id="' . $post_ids[0] . '"', $output );
		$this->assertSame( array_slice( $post_ids, 1, 3 ), self::rendered_post_ids( $output ) );
	}

	/**
	 * The parent's children go through the filters core applies to inner
	 * blocks, which name the parent: one can skip a child, or change it.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_children_render_through_core_inner_block_filters() {
		self::enable_v2();
		self::create_posts( 2 );
		$markup = str_replace(
			'<!-- wp:newspack-blocks/content-loop-item -->',
			'<!-- wp:paragraph --><p>Skipped heading</p><!-- /wp:paragraph --><!-- wp:newspack-blocks/content-loop-item -->',
			self::loop_markup()
		);
		self::set_current_page( $markup );
		$parents = [];
		add_filter(
			'pre_render_block',
			function ( $pre_render, $parsed_block, $parent_block ) use ( &$parents ) {
				if ( 'core/paragraph' !== $parsed_block['blockName'] ) {
					return $pre_render;
				}
				$parents[] = $parent_block ? $parent_block->name : null;
				return '<p>Replaced heading</p>';
			},
			10,
			3
		);
		add_filter(
			'render_block_data',
			function ( $parsed_block, $source_block, $parent_block ) {
				if ( Newspack_Content_Blocks\Content_Loop::ITEM_BLOCK === $parsed_block['blockName'] && $parent_block ) {
					$parsed_block['attrs']['className'] = 'zz-filtered-item';
				}
				return $parsed_block;
			},
			10,
			3
		);

		$output = do_blocks( $markup );

		$this->assertSame( [ Newspack_Content_Blocks\Content_Loop::PARENT_BLOCK ], $parents );
		$this->assertStringContainsString( 'Replaced heading', $output );
		$this->assertStringNotContainsString( 'Skipped heading', $output );
		$this->assertStringContainsString( 'zz-filtered-item', $output );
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
	 * Item template attributes, and how many separators three stacked posts get.
	 *
	 * @return array[]
	 */
	public function data_item_separators() {
		return [
			'Borders, stacked by default'  => [ [ 'className' => 'is-style-borders' ], 2 ],
			'Borders, flow layout'         => [
				[
					'className' => 'is-style-borders',
					'layout'    => [ 'type' => 'default' ],
				],
				2,
			],
			'Default style'                => [ [], 0 ],
			'Borders, grid'                => [
				[
					'className' => 'is-style-borders',
					'layout'    => [
						'type'        => 'grid',
						'columnCount' => 3,
					],
				],
				0,
			],
			'Borders, row'                 => [
				[
					'className' => 'is-style-borders',
					'layout'    => [ 'type' => 'flex' ],
				],
				0,
			],
			'Borders among other classes'  => [ [ 'className' => 'my-loop is-style-borders' ], 2 ],
		];
	}

	/**
	 * With the Borders style, stacked posts get a wide Separator block between
	 * them, never after the last one. A grid or a row gets none.
	 *
	 * @dataProvider data_item_separators
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @param array $item_attrs         Item template attributes.
	 * @param int   $expected_separators Separators expected.
	 */
	public function test_borders_put_a_separator_between_stacked_posts( $item_attrs, $expected_separators ) {
		self::enable_v2();
		self::create_posts( 3 );
		$item_json = $item_attrs ? ' ' . wp_json_encode( $item_attrs ) : '';
		$markup    = '<!-- wp:newspack-blocks/content-loop --><!-- wp:newspack-blocks/content-loop-item' . $item_json . ' --><!-- wp:post-title /--><!-- /wp:newspack-blocks/content-loop-item --><!-- /wp:newspack-blocks/content-loop -->';
		self::set_current_page( $markup );

		$output = do_blocks( $markup );

		$this->assertSame( $expected_separators, preg_match_all( '#<hr class="wp-block-separator has-alpha-channel-opacity is-style-wide"\s*/?>#', $output ) );
		$this->assertSame( $expected_separators, preg_match_all( '#</article>\s*<hr[^>]*>\s*<article#', $output ), 'Each separator sits between two posts.' );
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

	/**
	 * The query engine serves both versions, whether or not v2 is available.
	 */
	public function test_query_block_names_include_v2() {
		$this->assertFalse( Content_Loop::is_available() );
		$this->assertSame( [ 'newspack-blocks/homepage-articles', Content_Loop::PARENT_BLOCK ], \Newspack_Content_Blocks\Blocks::get_query_block_names() );
	}

	/**
	 * A v1 block above a v2 Static block leaves out the v2 block's picks.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_specific_posts_of_v2_block_are_excluded_from_v1_block() {
		self::enable_v2();
		$post_ids = self::create_posts( 5 );
		$markup   = '<!-- wp:newspack-blocks/homepage-articles {"postsToShow":3} /-->'
			. self::loop_markup(
				'<!-- wp:post-title /-->',
				[
					'specificMode'  => true,
					'specificPosts' => [ $post_ids[0] ],
				]
			);
		self::set_current_page( $markup );

		$rendered_ids = self::rendered_post_ids( do_blocks( $markup ) );

		$this->assertSame( [ $post_ids[1], $post_ids[2], $post_ids[3], $post_ids[0] ], $rendered_ids );
	}

	/**
	 * A v2 block above a v1 Static block leaves out the v1 block's picks.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_specific_posts_of_v1_block_are_excluded_from_v2_block() {
		self::enable_v2();
		$post_ids = self::create_posts( 5 );
		$markup   = self::loop_markup()
			. sprintf( '<!-- wp:newspack-blocks/homepage-articles {"specificMode":true,"specificPosts":[%d]} /-->', $post_ids[0] );
		self::set_current_page( $markup );

		$rendered_ids = self::rendered_post_ids( do_blocks( $markup ) );

		$this->assertSame( [ $post_ids[1], $post_ids[2], $post_ids[3], $post_ids[0] ], $rendered_ids );
	}

	/**
	 * Two v2 blocks: the lower one's Static picks stay out of the upper one.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_specific_posts_of_v2_block_are_excluded_from_v2_block_above() {
		self::enable_v2();
		$post_ids = self::create_posts( 5 );
		$markup   = self::loop_markup()
			. self::loop_markup(
				'<!-- wp:post-title /-->',
				[
					'specificMode'  => true,
					'specificPosts' => [ $post_ids[0] ],
				]
			);
		self::set_current_page( $markup );

		$rendered_ids = self::rendered_post_ids( do_blocks( $markup ) );

		$this->assertSame( [ $post_ids[1], $post_ids[2], $post_ids[3], $post_ids[0] ], $rendered_ids );
	}

	/**
	 * Where v2 is not available, a saved v2 Static block still claims its picks.
	 */
	public function test_specific_posts_of_v2_block_claimed_when_not_available() {
		$post_ids = self::create_posts( 4 );
		$markup   = '<!-- wp:newspack-blocks/homepage-articles {"postsToShow":3} /-->'
			. self::loop_markup(
				'<!-- wp:post-title /-->',
				[
					'specificMode'  => true,
					'specificPosts' => [ $post_ids[0] ],
				]
			);
		self::set_current_page( $markup );

		$this->assertSame( [ $post_ids[1], $post_ids[2], $post_ids[3], $post_ids[0] ], self::rendered_post_ids( do_blocks( $markup ) ) );
	}

	/**
	 * v1: a Static Content Loop nested in a Group still claims its picks.
	 */
	public function test_v1_nested_static_block_picks_still_excluded() {
		$post_ids = self::create_posts( 5 );
		$markup   = '<!-- wp:newspack-blocks/homepage-articles {"postsToShow":3} /-->'
			. sprintf( '<!-- wp:group --><div class="wp-block-group"><!-- wp:newspack-blocks/homepage-articles {"specificMode":true,"specificPosts":[%d]} /--></div><!-- /wp:group -->', $post_ids[0] );
		self::set_current_page( $markup );

		$this->assertSame( [ $post_ids[1], $post_ids[2], $post_ids[3], $post_ids[0] ], self::rendered_post_ids( do_blocks( $markup ) ) );
	}

	/**
	 * v1: Static picks are claimed whichever block renders first. A Carousel at the
	 * top used to collect only Carousel picks, so a Static Content Loop below
	 * repeated one of its posts.
	 */
	public function test_v1_static_picks_claimed_when_carousel_renders_first() {
		$post_ids = self::create_posts( 6 );
		$markup   = '<!-- wp:newspack-blocks/carousel {"postsToShow":3} /-->'
			. sprintf( '<!-- wp:newspack-blocks/homepage-articles {"specificMode":true,"specificPosts":[%d]} /-->', $post_ids[0] );
		self::set_current_page( $markup );

		$this->assertSame( [ $post_ids[1], $post_ids[2], $post_ids[3], $post_ids[0] ], self::rendered_post_ids( do_blocks( $markup ) ) );
	}

	/**
	 * v1: Static Carousel picks are claimed when a Content Loop renders first.
	 */
	public function test_v1_carousel_static_picks_claimed_when_content_loop_renders_first() {
		$post_ids = self::create_posts( 6 );
		$markup   = '<!-- wp:newspack-blocks/homepage-articles {"postsToShow":3} /-->'
			. sprintf( '<!-- wp:newspack-blocks/carousel {"specificMode":true,"specificPosts":[%d]} /-->', $post_ids[0] );
		self::set_current_page( $markup );

		$this->assertSame( [ $post_ids[1], $post_ids[2], $post_ids[3], $post_ids[0] ], self::rendered_post_ids( do_blocks( $markup ) ) );
	}

	/**
	 * Allowed child blocks leave out blocks that aren't registered, such as the
	 * Newspack people blocks while newspack-plugin is inactive.
	 */
	public function test_allowed_blocks_drop_unregistered() {
		$registry = WP_Block_Type_Registry::get_instance();
		if ( $registry->is_registered( 'newspack/avatar' ) ) {
			$registry->unregister( 'newspack/avatar' );
		}

		$allowed = Content_Loop::get_allowed_child_blocks();

		$this->assertContains( 'core/post-title', $allowed );
		$this->assertContains( 'core/post-featured-image', $allowed );
		$this->assertNotContains( 'newspack/avatar', $allowed );

		register_block_type( 'newspack/avatar', [] );
		$with_avatar = Content_Loop::get_allowed_child_blocks();
		$registry->unregister( 'newspack/avatar' );

		$this->assertContains( 'newspack/avatar', $with_avatar );
	}

	/**
	 * Sites can change the allowed child blocks, but not add unregistered ones.
	 */
	public function test_allowed_blocks_filterable() {
		$filter = function ( $blocks ) {
			$blocks   = array_diff( $blocks, [ 'core/separator' ] );
			$blocks[] = 'core/quote';
			$blocks[] = 'example/not-registered';
			return $blocks;
		};
		add_filter( 'newspack_content_blocks_loop_allowed_blocks', $filter );
		$allowed = Content_Loop::get_allowed_child_blocks();
		remove_filter( 'newspack_content_blocks_loop_allowed_blocks', $filter );

		$this->assertContains( 'core/quote', $allowed );
		$this->assertNotContains( 'core/separator', $allowed );
		$this->assertNotContains( 'example/not-registered', $allowed );
		$this->assertSame( array_values( $allowed ), $allowed );
	}

	/**
	 * A section heading can sit in the loop beside the item template.
	 */
	public function test_parent_allows_a_section_heading() {
		$block_type = WP_Block_Type_Registry::get_instance()->get_registered( Content_Loop::PARENT_BLOCK );

		$this->assertContains( 'core/heading', $block_type->allowed_blocks );
		$this->assertContains( Content_Loop::ITEM_BLOCK, $block_type->allowed_blocks );
	}

	/**
	 * The heading prints once, above the posts, not once per post or among them.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_section_heading_renders_once_above_the_posts() {
		self::enable_v2();
		self::create_posts( 3 );
		self::set_current_page( '' );

		$output = do_blocks(
			'<!-- wp:newspack-blocks/content-loop -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">Latest stories</h2><!-- /wp:heading -->'
			. '<!-- wp:newspack-blocks/content-loop-item --><!-- wp:post-title /--><!-- /wp:newspack-blocks/content-loop-item -->'
			. '<!-- /wp:newspack-blocks/content-loop -->'
		);

		$this->assertSame( 1, substr_count( $output, 'Latest stories' ) );
		$this->assertCount( 3, self::rendered_post_ids( $output ) );
		$this->assertLessThan( strpos( $output, 'data-posts' ), strpos( $output, 'Latest stories' ) );
	}

	/**
	 * The first image of the first loop on the page loads first: high fetch
	 * priority and no lazy loading. No other loop image claims high priority.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_first_image_of_first_loop_is_prioritized() {
		self::enable_v2();
		$post_ids = self::create_posts( 4 );
		$image_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		foreach ( $post_ids as $post_id ) {
			set_post_thumbnail( $post_id, $image_id );
		}
		self::set_current_page( '' );

		$loop   = self::loop_markup( '<!-- wp:post-featured-image /--><!-- wp:post-title /-->', [ 'postsToShow' => 2 ] );
		$output = do_blocks( $loop . $loop );

		preg_match_all( '/<img[^>]*>/', $output, $images );
		$this->assertCount( 4, $images[0] );
		$this->assertStringContainsString( 'fetchpriority="high"', $images[0][0] );
		$this->assertStringNotContainsString( 'loading="lazy"', $images[0][0] );
		foreach ( array_slice( $images[0], 1 ) as $image ) {
			$this->assertStringNotContainsString( 'fetchpriority="high"', $image );
		}
	}

	/**
	 * An image link is hidden from keyboards and screen readers only when the
	 * item's title links to the same post. Otherwise it is the only way in.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @dataProvider data_image_links
	 *
	 * @param string $item_inner Inner markup of the item template.
	 * @param bool   $is_hidden  Whether the image link is hidden.
	 */
	public function test_image_link_is_hidden_only_beside_a_linked_title( $item_inner, $is_hidden ) {
		self::enable_v2();
		$post_id  = self::create_posts( 1 )[0];
		$image_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		set_post_thumbnail( $post_id, $image_id );
		self::set_current_page( '' );

		$tags = new WP_HTML_Tag_Processor( do_blocks( self::loop_markup( $item_inner, [ 'postsToShow' => 1 ] ) ) );
		$tags->next_tag( [ 'class_name' => 'wp-block-post-featured-image' ] );
		$this->assertTrue( $tags->next_tag( 'a' ) );
		$this->assertSame( get_permalink( $post_id ), $tags->get_attribute( 'href' ) );
		$this->assertSame( $is_hidden ? '-1' : null, $tags->get_attribute( 'tabindex' ) );
		$this->assertSame( $is_hidden ? 'true' : null, $tags->get_attribute( 'aria-hidden' ) );
		while ( $tags->next_tag( 'a' ) ) {
			$this->assertNull( $tags->get_attribute( 'tabindex' ) );
			$this->assertNull( $tags->get_attribute( 'aria-hidden' ) );
		}
	}

	/**
	 * Items with a linked image, and whether that link is hidden.
	 *
	 * @return array[]
	 */
	public function data_image_links() {
		$image = '<!-- wp:post-featured-image {"isLink":true} /-->';
		return [
			'linked title'          => [ $image . '<!-- wp:post-title {"isLink":true} /-->', true ],
			'linked title in group' => [ $image . '<!-- wp:group --><div class="wp-block-group"><!-- wp:post-title {"isLink":true} /--></div><!-- /wp:group -->', true ],
			'title without a link'  => [ $image . '<!-- wp:post-title /-->', false ],
			'no title'              => [ $image . '<!-- wp:post-date {"isLink":true} /-->', false ],
		];
	}
}
