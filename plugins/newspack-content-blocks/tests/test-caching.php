<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class CachingTest
 *
 * @package Newspack_Content_Blocks
 */

/**
 * Newspack_Content_Blocks\Caching test case.
 *
 * @group caching
 */
class CachingTest extends WP_UnitTestCase { // phpcs:ignore

	/**
	 * A self-referencing synced pattern should not cause infinite recursion
	 * in check_all_blocks_cache_status().
	 */
	public function test_self_referencing_reusable_block_does_not_recurse() {
		// Create a synced pattern (wp_block) with placeholder content.
		$pattern_id = self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_title'   => 'Recursive Pattern',
				'post_content' => '<!-- wp:newspack-blocks/homepage-articles /-->',
			]
		);

		// Update the pattern to include a reference to itself.
		wp_update_post(
			[
				'ID'           => $pattern_id,
				'post_content' => sprintf(
					'<!-- wp:newspack-blocks/homepage-articles /--><!-- wp:block {"ref":%d} /-->',
					$pattern_id
				),
			]
		);

		// Create a post that embeds the recursive pattern.
		$post_id = self::factory()->post->create(
			[
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_title'   => 'Test Post',
				'post_content' => sprintf(
					'<!-- wp:block {"ref":%d} /-->',
					$pattern_id
				),
			]
		);

		// Simulate a singular request for this post.
		$this->go_to( get_permalink( $post_id ) );

		// If the recursion guard is working, this completes without a fatal error.
		Newspack_Content_Blocks\Caching::check_all_blocks_cache_status();

		// Reaching this assertion means no infinite recursion occurred.
		$this->assertTrue( true, 'check_all_blocks_cache_status() completed without infinite recursion.' );
	}

	/**
	 * Two distinct synced patterns embedded in the same post should both
	 * be traversed by check_all_blocks_cache_status().
	 */
	public function test_non_recursive_reusable_blocks_are_traversed() {
		$pattern_a = self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_title'   => 'Pattern A',
				'post_content' => '<!-- wp:newspack-blocks/homepage-articles /-->',
			]
		);
		$pattern_b = self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_title'   => 'Pattern B',
				'post_content' => '<!-- wp:newspack-blocks/homepage-articles /-->',
			]
		);

		$post_id = self::factory()->post->create(
			[
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_title'   => 'Test Post',
				'post_content' => sprintf(
					'<!-- wp:block {"ref":%d} /--><!-- wp:block {"ref":%d} /-->',
					$pattern_a,
					$pattern_b
				),
			]
		);

		$this->go_to( get_permalink( $post_id ) );

		// Should complete without error — neither pattern references the other.
		Newspack_Content_Blocks\Caching::check_all_blocks_cache_status();
		$this->assertTrue( true, 'Non-recursive patterns traversed without error.' );
	}

	/**
	 * A cycle between two synced patterns (A references B, B references A)
	 * should be caught by the recursion guard.
	 */
	public function test_mutual_recursion_between_patterns_is_caught() {
		// Create two patterns with placeholder content first.
		$pattern_a = self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_title'   => 'Pattern A',
				'post_content' => '<!-- wp:paragraph --><p>placeholder</p><!-- /wp:paragraph -->',
			]
		);
		$pattern_b = self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_title'   => 'Pattern B',
				'post_content' => '<!-- wp:paragraph --><p>placeholder</p><!-- /wp:paragraph -->',
			]
		);

		// Now wire them into a cycle: A includes B, B includes A.
		wp_update_post(
			[
				'ID'           => $pattern_a,
				'post_content' => sprintf(
					'<!-- wp:newspack-blocks/homepage-articles /--><!-- wp:block {"ref":%d} /-->',
					$pattern_b
				),
			]
		);
		wp_update_post(
			[
				'ID'           => $pattern_b,
				'post_content' => sprintf(
					'<!-- wp:newspack-blocks/homepage-articles /--><!-- wp:block {"ref":%d} /-->',
					$pattern_a
				),
			]
		);

		$post_id = self::factory()->post->create(
			[
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_title'   => 'Test Post',
				'post_content' => sprintf(
					'<!-- wp:block {"ref":%d} /-->',
					$pattern_a
				),
			]
		);

		$this->go_to( get_permalink( $post_id ) );

		Newspack_Content_Blocks\Caching::check_all_blocks_cache_status();
		$this->assertTrue( true, 'Mutual recursion between two patterns was caught.' );
	}

	/**
	 * The cache time constant is only ever read: the plugin falls back to 120 seconds
	 * without defining it.
	 */
	public function test_cache_time_constant_is_read_not_defined() {
		if ( defined( 'NEWSPACK_BLOCKS_CACHE_BLOCKS_TIME' ) ) {
			$this->assertSame( (int) NEWSPACK_BLOCKS_CACHE_BLOCKS_TIME, Newspack_Content_Blocks\Caching::get_cache_time() );
			return;
		}
		Newspack_Content_Blocks\Caching::setup_block_caching();
		$this->assertSame( 120, Newspack_Content_Blocks\Caching::get_cache_time() );
		$this->assertFalse( defined( 'NEWSPACK_BLOCKS_CACHE_BLOCKS_TIME' ), 'The plugin must not define the constant.' );
	}

	/**
	 * Set up: caching runs as for a logged-out visitor, from an empty cache.
	 */
	public function set_up() {
		parent::set_up();
		Newspack_Content_Blocks\Caching::setup_block_caching();
		self::start_request();
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		remove_all_filters( 'newspack_blocks_cacheable_blocks' );
		wp_using_ext_object_cache( false );
		self::start_request();
		wp_reset_postdata();
		parent::tear_down();
	}

	/**
	 * Make v2 available, as Newspack Block Theme does.
	 */
	private static function enable_v2() {
		add_filter( 'newspack_content_blocks_content_loop_v2_available', '__return_true' );
		wp_using_ext_object_cache( true );
	}

	/**
	 * Forget what this request rendered, as a new page load would, keeping the cache.
	 */
	private static function start_request() {
		unset( $GLOBALS['newspack_blocks_post_id'], $GLOBALS['newspack_blocks_all_specific_posts_ids'] );
		Newspack_Content_Blocks\Blocks::reset_deduplication();
		// A seam: the counters are per request, and the test runs several requests in one process.
		$state = [
			'occurrences'                     => [],
			'pending'                         => [],
			'missed'                          => null,
			'can_serve_all_blocks_from_cache' => true,
			'visited_reusable_blocks'         => [],
			'current_block_index'             => 0,
		];
		foreach ( $state as $name => $value ) {
			$property = new ReflectionProperty( Newspack_Content_Blocks\Caching::class, $name );
			$property->setAccessible( true );
			$property->setValue( null, $value );
		}
		$locations = new ReflectionProperty( Newspack_Content_Blocks\REST\Content_Loop_Controller::class, 'locations' );
		$locations->setAccessible( true );
		$locations->setValue( null, [] );
	}

	/**
	 * Publish posts, newest first, older than any published later.
	 *
	 * @param int $count How many.
	 * @return int[]
	 */
	private static function create_posts( $count ) {
		$ids = [];
		for ( $i = 1; $i <= $count; $i++ ) {
			$ids[] = self::factory()->post->create(
				[
					'post_status' => 'publish',
					'post_title'  => "Cached post $i",
					'post_date'   => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS - $i * HOUR_IN_SECONDS ),
				]
			);
		}
		return $ids;
	}

	/**
	 * Publish a post newer than every other, without changing the cache
	 * generation, so a block served from the cache can be told apart from one
	 * rendered afresh.
	 *
	 * @return int
	 */
	private static function publish_newest_post() {
		foreach ( Newspack_Content_Blocks\Cache_Generation::HOOKS as $hook => list( $method ) ) {
			remove_action( $hook, [ Newspack_Content_Blocks\Cache_Generation::class, $method ] );
		}
		$post_id = self::factory()->post->create(
			[
				'post_status' => 'publish',
				'post_title'  => 'Newest post',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ),
			]
		);
		Newspack_Content_Blocks\Cache_Generation::register_hooks();
		return $post_id;
	}

	/**
	 * Visit a page holding the content and render it.
	 *
	 * @param string $content Page content.
	 * @param int    $page_id Page to give the content to. A new page by default.
	 * @return string
	 */
	private function render_page( $content, $page_id = 0 ) {
		if ( $page_id ) {
			wp_update_post(
				[
					'ID'           => $page_id,
					'post_content' => $content,
				]
			);
		} else {
			$page_id = self::factory()->post->create(
				[
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_content' => $content,
				]
			);
		}
		self::start_request();
		$this->go_to( get_permalink( $page_id ) );
		$GLOBALS['post'] = get_post( $page_id );
		setup_postdata( $GLOBALS['post'] );
		self::run_template_redirect();
		return do_blocks( $content );
	}

	/**
	 * Run what block caching hooks to template_redirect, which go_to() doesn't fire.
	 */
	private static function run_template_redirect() {
		if ( has_action( 'template_redirect', [ Newspack_Content_Blocks\Caching::class, 'check_all_blocks_cache_status' ] ) ) {
			Newspack_Content_Blocks\Caching::check_all_blocks_cache_status();
		}
	}

	/**
	 * Render the same content again in a new request.
	 *
	 * @param string $content Page content.
	 * @return string
	 */
	private static function render_again( $content ) {
		self::start_request();
		self::run_template_redirect();
		return do_blocks( $content );
	}

	/**
	 * Post IDs each top-level Content Loop shows, in order.
	 *
	 * @param string $html Rendered markup.
	 * @return int[][]
	 */
	private static function post_ids_per_block( $html ) {
		preg_match_all( '/<div[^>]*class="[^"]*wp-block-newspack-blocks-(?:homepage-articles|content-loop)[ "].*?(?=<div[^>]*class="[^"]*wp-block-newspack-blocks-(?:homepage-articles|content-loop)[ "]|$)/s', $html, $blocks );
		return array_map(
			function ( $block ) {
				preg_match_all( '/<article[^>]*data-post-id="(\d+)"/', $block, $matches );
				return array_map( 'intval', $matches[1] );
			},
			$blocks[0]
		);
	}

	/**
	 * Saved markup of a v1 block.
	 *
	 * @param array $attrs Attributes.
	 * @return string
	 */
	private static function v1_block( $attrs = [] ) {
		return '<!-- wp:newspack-blocks/homepage-articles ' . wp_json_encode( array_merge( [ 'postsToShow' => 2 ], $attrs ) ) . ' /-->';
	}

	/**
	 * Saved markup of a v2 block.
	 *
	 * @param array  $attrs      Attributes.
	 * @param string $item_inner Item template content.
	 * @return string
	 */
	private static function v2_block( $attrs = [], $item_inner = '<!-- wp:post-title /-->' ) {
		return '<!-- wp:newspack-blocks/content-loop ' . wp_json_encode( array_merge( [ 'postsToShow' => 2 ], $attrs ) ) . ' -->'
			. '<!-- wp:newspack-blocks/content-loop-item -->' . $item_inner . '<!-- /wp:newspack-blocks/content-loop-item -->'
			. ( empty( $attrs['moreButton'] ) ? '' : WP_UnitTestCase_Blocks::LOAD_MORE_MARKUP )
			. '<!-- /wp:newspack-blocks/content-loop -->';
	}

	/**
	 * A v1 block served from the cache still records its posts, so a v2 block
	 * rendered below it doesn't repeat them.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_cached_v1_above_v2_does_not_repeat_posts() {
		self::enable_v2();
		self::create_posts( 5 );
		$content = self::v1_block() . self::v2_block();
		$first   = self::post_ids_per_block( $this->render_page( $content ) );
		add_filter(
			'newspack_blocks_cacheable_blocks',
			function ( $names ) {
				return array_diff( $names, [ 'newspack-blocks/content-loop' ] );
			}
		);
		self::publish_newest_post();

		$second = self::post_ids_per_block( self::render_again( $content ) );

		$this->assertSame( $first[0], $second[0], 'The v1 block is served from the cache.' );
		$this->assertEmpty( array_intersect( $second[0], $second[1] ), 'The v2 block skips the cached v1 posts.' );
	}

	/**
	 * Where v2 is not available, the cache doesn't record the posts a cached
	 * block showed, so a page holding a saved v2 block renders every block
	 * afresh rather than let the v2 block repeat them.
	 */
	public function test_legacy_cache_v2_below_v1_does_not_repeat_posts() {
		self::create_posts( 5 );
		$content = self::v1_block() . self::v2_block();
		$this->render_page( $content );
		$newest = self::publish_newest_post();

		$second = self::post_ids_per_block( self::render_again( $content ) );

		$this->assertContains( $newest, $second[0], 'The v1 block renders afresh.' );
		$this->assertCount( 2, $second[1], 'The v2 block renders.' );
		$this->assertEmpty( array_intersect( $second[0], $second[1] ), 'The v2 block skips the v1 posts.' );
	}

	/**
	 * A v2 block served from the cache still records its posts, so a v1 block
	 * rendered below it doesn't repeat them.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_cached_v2_above_v1_does_not_repeat_posts() {
		self::enable_v2();
		self::create_posts( 5 );
		$content = self::v2_block() . self::v1_block();
		$first   = self::post_ids_per_block( $this->render_page( $content ) );
		add_filter(
			'newspack_blocks_cacheable_blocks',
			function ( $names ) {
				return array_diff( $names, [ 'newspack-blocks/homepage-articles' ] );
			}
		);
		self::publish_newest_post();

		$second = self::post_ids_per_block( self::render_again( $content ) );

		$this->assertSame( $first[0], $second[0], 'The v2 block is served from the cache.' );
		$this->assertEmpty( array_intersect( $second[0], $second[1] ), 'The v1 block skips the cached v2 posts.' );
	}

	/**
	 * When a block above shows different posts than when the cache was filled,
	 * the cached block below is rendered again rather than repeat one of them.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_block_below_a_changed_block_renders_again() {
		self::enable_v2();
		$post_ids = self::create_posts( 6 );
		$content  = self::v1_block() . self::v2_block();
		$first    = self::post_ids_per_block( $this->render_page( $content ) );
		add_filter(
			'newspack_blocks_cacheable_blocks',
			function ( $names ) {
				return array_diff( $names, [ 'newspack-blocks/homepage-articles' ] );
			}
		);
		wp_trash_post( $post_ids[0] );

		$second = self::post_ids_per_block( self::render_again( $content ) );

		$this->assertContains( $first[1][0], $second[0], 'The block above now shows a post the cached block below showed.' );
		$this->assertEmpty( array_intersect( $second[0], $second[1] ), 'The block below renders again without it.' );
	}

	/**
	 * A v2 block whose item layout was edited, its settings unchanged, shows the
	 * new layout rather than the cached one.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_v2_blocks_with_same_query_and_different_layout_get_different_keys() {
		self::enable_v2();
		self::create_posts( 2 );
		$this->render_page( self::v2_block() );

		$second = self::render_again( self::v2_block( [], '<!-- wp:paragraph --><p>Layout B</p><!-- /wp:paragraph -->' ) );

		$this->assertSame( 2, substr_count( $second, 'Layout B' ) );
		$this->assertStringNotContainsString( 'Cached post', $second );
	}

	/**
	 * A contextual v2 block changes with the page being viewed, so it is never cached.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_v2_contextual_block_is_not_cached() {
		self::enable_v2();
		self::create_posts( 3 );
		$content = self::v2_block( [ 'contextualMode' => true ] );
		$this->render_page( $content );
		$newest = self::publish_newest_post();

		$second = self::post_ids_per_block( self::render_again( $content ) );

		$this->assertContains( $newest, $second[0] );
	}

	/**
	 * A v2 block served from the cache brings back the layout styles and the
	 * stylesheets its render added, which only a render would otherwise add.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_cached_v2_restores_its_layout_styles() {
		self::enable_v2();
		self::create_posts( 2 );
		$item    = '<!-- wp:group {"layout":{"type":"flex","flexWrap":"nowrap"}} --><div class="wp-block-group"><!-- wp:post-title /--></div><!-- /wp:group -->';
		$content = self::v2_block( [], $item );
		$this->render_page( $content );
		WP_Style_Engine_CSS_Rules_Store::remove_all_stores();
		wp_dequeue_style( 'newspack-content-blocks-content-loop' );

		$second = self::render_again( $content );

		preg_match( '/wp-container-core-group-is-layout-[a-z0-9]+/', $second, $container );
		$this->assertNotEmpty( $container );
		$this->assertStringContainsString( '.' . $container[0], wp_style_engine_get_stylesheet_from_context( 'block-supports' ) );
		$this->assertTrue( wp_style_is( 'newspack-content-blocks-content-loop', 'enqueued' ) );
	}

	/**
	 * A v2 block cached below a block whose layout matches one in its items
	 * keeps that layout's styles when served from the cache on its own: block
	 * supports name the class after the layout, so only the block above added
	 * the rule.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_cached_v2_keeps_layout_styles_a_block_above_added() {
		self::enable_v2();
		self::create_posts( 2 );
		$group   = '<!-- wp:group {"layout":{"type":"flex","flexWrap":"nowrap"}} --><div class="wp-block-group"><!-- wp:paragraph --><p>Above</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
		$item    = '<!-- wp:group {"layout":{"type":"flex","flexWrap":"nowrap"}} --><div class="wp-block-group"><!-- wp:post-title /--></div><!-- /wp:group -->';
		$content = self::v2_block( [], $item );
		$this->render_page( $group . $content );
		WP_Style_Engine_CSS_Rules_Store::remove_all_stores();

		$built  = 0;
		$filter = function ( $args ) use ( &$built ) {
			++$built;
			return $args;
		};
		add_filter( 'newspack_blocks_build_articles_query', $filter );
		$second = self::render_again( $content );
		remove_filter( 'newspack_blocks_build_articles_query', $filter );

		$this->assertSame( 0, $built, 'The block is served from the cache.' );
		preg_match( '/wp-container-core-group-is-layout-[a-z0-9]+/', $second, $container );
		$this->assertNotEmpty( $container );
		$this->assertStringContainsString( '.' . $container[0], wp_style_engine_get_stylesheet_from_context( 'block-supports' ) );
	}

	/**
	 * A v2 block whose items carry element colours, numbered per request, is
	 * rendered afresh on every view, so a block after it keeps its own colour.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_v2_with_per_request_element_classes_is_not_cached() {
		self::enable_v2();
		self::create_posts( 2 );
		$item      = '<!-- wp:post-title {"isLink":true,"style":{"elements":{"link":{"color":{"text":"#0000ff"}}}}} /-->';
		$paragraph = '<!-- wp:paragraph {"style":{"elements":{"link":{"color":{"text":"#ff0000"}}}}} --><p class="has-link-color"><a href="#zz">ZZ link</a></p><!-- /wp:paragraph -->';
		$content   = self::v2_block( [], $item ) . $paragraph;
		$built     = 0;
		$filter    = function ( $args ) use ( &$built ) {
			++$built;
			return $args;
		};
		add_filter( 'newspack_blocks_build_articles_query', $filter );
		$this->render_page( $content );
		WP_Style_Engine_CSS_Rules_Store::remove_all_stores();

		$second = self::render_again( $content );

		$this->assertSame( 2, $built, 'The loop renders afresh.' );
		$this->assertMatchesRegularExpression( '/<p class="[^"]*\\b(wp-elements-\\d+)\\b/', $second );
		preg_match( '/<p class="[^"]*\\b(wp-elements-\\d+)\\b/', $second, $paragraph_class );
		$this->assertMatchesRegularExpression( '/\\.' . $paragraph_class[1] . ' a[^{]*\\{color: ?#ff0000/', wp_style_engine_get_stylesheet_from_context( 'block-supports' ) );
	}

	/**
	 * A v2 block whose items use a block style variation, styled per request,
	 * keeps the variation's styles on every view.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_v2_with_block_style_variation_keeps_its_styles() {
		self::enable_v2();
		self::create_posts( 2 );
		register_block_style(
			'core/post-title',
			[
				'name'       => 'zz-variation',
				'label'      => 'ZZ variation',
				'style_data' => [ 'color' => [ 'text' => '#00ff00' ] ],
			]
		);
		$content = self::v2_block( [], '<!-- wp:post-title {"className":"is-style-zz-variation"} /-->' );
		$this->render_page( $content );
		wp_styles()->add_data( 'block-style-variation-styles', 'after', [] );

		$second = self::render_again( $content );

		preg_match( '/\\bis-style-zz-variation--\\d+\\b/', $second, $variation );
		$this->assertNotEmpty( $variation );
		$this->assertStringContainsString( '.' . $variation[0], implode( '', (array) wp_styles()->get_data( 'block-style-variation-styles', 'after' ) ) );
	}

	/**
	 * A v2 block whose items have custom CSS, printed outside the style store,
	 * keeps that CSS on every view.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_v2_with_custom_css_keeps_it() {
		self::enable_v2();
		self::create_posts( 2 );
		$content = self::v2_block( [], '<!-- wp:post-title {"style":{"css":"color: #00ffaa;"}} /-->' );
		$this->render_page( $content );
		wp_styles()->add_data( 'wp-block-custom-css', 'after', [] );

		$second = self::render_again( $content );

		preg_match( '/\\bwp-custom-css-[\\w-]+/', $second, $custom );
		$this->assertNotEmpty( $custom );
		$this->assertStringContainsString( '.' . $custom[0], implode( '', (array) wp_styles()->get_data( 'wp-block-custom-css', 'after' ) ) );
	}

	/**
	 * A v2 block cached as the page's first loop, served below another loop,
	 * gives up its image's high fetch priority and loads it lazily, and loads
	 * the stylesheet of the separators between its posts, though a block above
	 * had loaded it when it was cached.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_cached_v2_below_another_loop_loads_its_image_lazily() {
		self::enable_v2();
		$post_ids = self::create_posts( 4 );
		$image_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		foreach ( $post_ids as $post_id ) {
			set_post_thumbnail( $post_id, $image_id );
		}
		$item   = '<!-- wp:post-featured-image /--><!-- wp:post-title /-->';
		$cached = '<!-- wp:newspack-blocks/content-loop {"postsToShow":2,"deduplicate":false} --><!-- wp:newspack-blocks/content-loop-item {"className":"is-style-borders","layout":{"type":"default"}} -->' . $item . '<!-- /wp:newspack-blocks/content-loop-item --><!-- /wp:newspack-blocks/content-loop -->';
		$above  = self::v2_block(
			[
				'postsToShow' => 1,
				'deduplicate' => false,
			],
			$item
		);
		$first  = $this->render_page( '<!-- wp:separator --><hr class="wp-block-separator has-alpha-channel-opacity"/><!-- /wp:separator -->' . $cached );
		$this->assertStringContainsString( 'fetchpriority="high"', $first );
		$this->assertStringContainsString( 'wp-block-separator', $first );
		$has_rendered = new ReflectionProperty( Newspack_Content_Blocks\Content_Loop::class, 'has_rendered_posts' );
		$has_rendered->setAccessible( true );
		$has_rendered->setValue( null, false );
		wp_high_priority_element_flag( true );
		wp_dequeue_style( 'wp-block-separator' );
		$built  = 0;
		$filter = function ( $args ) use ( &$built ) {
			++$built;
			return $args;
		};
		add_filter( 'newspack_blocks_build_articles_query', $filter );

		$second = self::render_again( $above . $cached );

		$this->assertSame( 1, $built, 'Only the loop above renders.' );
		preg_match_all( '/<img[^>]*>/', $second, $images );
		$this->assertCount( 3, $images[0] );
		$this->assertStringContainsString( 'fetchpriority="high"', $images[0][0] );
		foreach ( array_slice( $images[0], 1 ) as $image ) {
			$this->assertStringNotContainsString( 'fetchpriority', $image );
			$this->assertStringContainsString( 'loading="lazy"', $image );
		}
		$this->assertTrue( wp_style_is( 'wp-block-separator', 'enqueued' ) );
	}

	/**
	 * A v2 block cached on a page where a block above already enqueued its
	 * stylesheet still enqueues it when served from the cache on its own.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_cached_v2_enqueues_its_own_styles() {
		self::enable_v2();
		self::create_posts( 3 );
		$below = self::v2_block( [ 'deduplicate' => false ] );
		$first = self::post_ids_per_block( $this->render_page( self::v2_block() . $below ) );
		wp_dequeue_style( 'newspack-content-blocks-content-loop' );
		self::publish_newest_post();

		$second = self::post_ids_per_block( self::render_again( $below ) );

		$this->assertSame( $first[1], $second[0], 'The block is served from the cache.' );
		$this->assertTrue( wp_style_is( 'newspack-content-blocks-content-loop', 'enqueued' ) );
	}

	/**
	 * A v2 block with a Load more button, cached on a page where a block above
	 * already enqueued the Load more script, still enqueues it when served from
	 * the cache on its own.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_cached_v2_with_load_more_enqueues_its_script() {
		self::enable_v2();
		self::create_posts( 6 );
		$above = self::v2_block(
			[
				'moreButton' => true,
				'loopId'     => 'loop-above',
			]
		);
		$below = self::v2_block(
			[
				'moreButton'  => true,
				'loopId'      => 'loop-below',
				'deduplicate' => false,
			]
		);
		$first = $this->render_page( $above . $below );
		$this->assertSame( 2, substr_count( $first, 'data-next=' ), 'Both blocks show a Load more button.' );
		self::publish_newest_post();

		$requested = [];
		add_filter(
			'newspack_blocks_enqueue_view_assets',
			function ( $path, $type ) use ( &$requested ) {
				$requested[] = $type;
				return $path;
			},
			10,
			2
		);
		$second = self::render_again( $below );

		$this->assertSame( self::post_ids_per_block( $first )[1], self::post_ids_per_block( $second )[0], 'The block is served from the cache.' );
		$this->assertStringContainsString( 'data-next=', $second );
		$this->assertContains( 'content-loop', $requested, 'The Load more view assets are requested on the cache hit.' );
	}

	/**
	 * Blocks inside a synced pattern are cached and deduplicated like any other.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_v2_in_synced_pattern_is_cached_and_deduplicated() {
		self::enable_v2();
		self::create_posts( 5 );
		$pattern_id = self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => self::v2_block(),
			]
		);
		$content = self::v1_block() . '<!-- wp:block {"ref":' . $pattern_id . '} /-->';
		$first   = self::post_ids_per_block( $this->render_page( $content ) );
		self::publish_newest_post();

		$second = self::post_ids_per_block( self::render_again( $content ) );

		$this->assertSame( $first, $second, 'Both blocks are served from the cache.' );
		$this->assertEmpty( array_intersect( $second[0], $second[1] ) );
	}

	/**
	 * A block rendered twice in the same content is served from the cache the
	 * second time, and leaves nothing waiting to be cached.
	 *
	 * @param string $content Page content.
	 */
	private function assert_served_from_cache( $content ) {
		self::create_posts( 3 );
		$first = self::post_ids_per_block( $this->render_page( $content ) );
		self::publish_newest_post();

		$second = self::post_ids_per_block( self::render_again( $content ) );

		$this->assertNotEmpty( $first );
		$this->assertSame( $first, $second, 'The block is served from the cache.' );
		$pending = new ReflectionProperty( Newspack_Content_Blocks\Caching::class, 'pending' );
		$pending->setAccessible( true );
		$this->assertSame( [], $pending->getValue(), 'No render is left waiting to be cached.' );
	}

	/**
	 * Wrap content in a Group with a layout, which core gives its inner blocks
	 * as parentLayout once they start rendering.
	 *
	 * @param string $content Inner content.
	 * @return string
	 */
	private static function in_constrained_group( $content ) {
		return '<!-- wp:group {"layout":{"type":"constrained"}} --><div class="wp-block-group">' . $content . '</div><!-- /wp:group -->';
	}

	/**
	 * A v1 block inside a Group with a layout is served from the cache.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_v1_in_layout_group_is_served_from_cache() {
		self::enable_v2();
		$this->assert_served_from_cache( self::in_constrained_group( self::v1_block() ) );
	}

	/**
	 * A v2 block inside a Group with a layout is served from the cache.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_v2_in_layout_group_is_served_from_cache() {
		self::enable_v2();
		$this->assert_served_from_cache( self::in_constrained_group( self::v2_block() ) );
	}

	/**
	 * A v2 block with a link colour, numbered per request, renders afresh and
	 * leaves no render waiting to be cached.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_v2_with_link_color_renders_afresh() {
		self::enable_v2();
		self::create_posts( 3 );
		$content = self::v2_block( [ 'style' => [ 'elements' => [ 'link' => [ 'color' => [ 'text' => '#cc0000' ] ] ] ] ] );
		$this->render_page( $content );
		$newest = self::publish_newest_post();

		$second = self::post_ids_per_block( self::render_again( $content ) );

		$this->assertContains( $newest, $second[0] );
		$pending = new ReflectionProperty( Newspack_Content_Blocks\Caching::class, 'pending' );
		$pending->setAccessible( true );
		$this->assertSame( [], $pending->getValue(), 'No render is left waiting to be cached.' );
	}

	/**
	 * A v2 block with a block restricted by Access Control in its item layout
	 * renders afresh, since who is asking decides what it shows. The restricted
	 * block may come from a synced pattern.
	 *
	 * @param bool $in_pattern Whether a synced pattern holds the restricted block.
	 *
	 * @testWith [false]
	 *           [true]
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_v2_with_restricted_block_renders_afresh( $in_pattern ) {
		self::enable_v2();
		self::create_posts( 3 );
		$restricted = '<!-- wp:group {"newspackAccessControlMode":"custom","newspackAccessControlRules":{"registration":{"active":true}}} --><div class="wp-block-group"><!-- wp:post-title /--></div><!-- /wp:group -->';
		if ( $in_pattern ) {
			$pattern_id = self::factory()->post->create(
				[
					'post_type'    => 'wp_block',
					'post_content' => wp_slash( $restricted ),
				]
			);
			$restricted = '<!-- wp:block {"ref":' . $pattern_id . '} /-->';
		}
		$content = self::v2_block( [], $restricted );
		$this->render_page( $content );
		$newest = self::publish_newest_post();

		$second = self::post_ids_per_block( self::render_again( $content ) );

		$this->assertContains( $newest, $second[0] );
	}

	/**
	 * Where v2 is not available, a block is cached under its original key: its hashed
	 * attributes and its index on the page, holding only the markup.
	 */
	public function test_legacy_cache_keeps_the_original_cache_key_and_data() {
		self::create_posts( 2 );
		$this->render_page( self::v1_block() );

		$key    = 'np_cached_block_' . md5( wp_json_encode( [ 'postsToShow' => 2 ] ) ) . '_0';
		$cached = wp_cache_get( $key, 'newspack_blocks-post-' . get_the_ID() );

		$this->assertIsArray( $cached );
		$this->assertSame( [ 'timestamp_generated', 'cached_content' ], array_keys( $cached ) );
	}

	/**
	 * A v1 block in post content is served from the cache on the next visit.
	 *
	 * @param bool $v2 Whether v2 is available.
	 */
	private function assert_v1_block_in_post_content_is_served_from_cache( $v2 ) {
		if ( $v2 ) {
			self::enable_v2();
		}
		self::create_posts( 3 );
		$content = self::v1_block();
		$first   = self::post_ids_per_block( $this->render_page( $content ) );
		self::publish_newest_post();

		$second = self::post_ids_per_block( self::render_again( $content ) );

		$this->assertSame( $first, $second );
	}

	/**
	 * Where v2 is not available, a v1 block in post content is served from the cache.
	 */
	public function test_legacy_cache_serves_v1_block_in_post_content_from_cache() {
		$this->assert_v1_block_in_post_content_is_served_from_cache( false );
	}

	/**
	 * Where v2 is available, a v1 block in post content is served from the cache.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_signature_cache_serves_v1_block_in_post_content_from_cache() {
		$this->assert_v1_block_in_post_content_is_served_from_cache( true );
	}

	/**
	 * Render a page holding a v1 block and a carousel, the carousel left out of
	 * the cache, then visit it again with the carousel cacheable but not cached.
	 *
	 * @return array{0: int[], 1: int} What the v1 block shows, and the newest post.
	 */
	private function render_cached_block_above_uncached_block() {
		self::create_posts( 6 );
		$content = self::v1_block() . '<!-- wp:newspack-blocks/carousel {"postsToShow":3} /-->';
		$skip    = function ( $names ) {
			return array_diff( $names, [ 'newspack-blocks/carousel' ] );
		};
		add_filter( 'newspack_blocks_cacheable_blocks', $skip );
		$this->render_page( $content );
		remove_filter( 'newspack_blocks_cacheable_blocks', $skip );
		$newest = self::publish_newest_post();

		$second = self::render_again( $content );
		$before = strstr( $second, 'wp-block-newspack-blocks-carousel', true );
		$this->assertNotFalse( $before, 'The carousel renders.' );

		return [ self::post_ids_per_block( $before )[0], $newest ];
	}

	/**
	 * Where v2 is not available, one uncached block on a page renders every block afresh,
	 * the cached ones included.
	 */
	public function test_legacy_cache_one_uncached_block_renders_every_block_afresh() {
		list( $first_block, $newest ) = $this->render_cached_block_above_uncached_block();

		$this->assertContains( $newest, $first_block );
	}

	/**
	 * Where v2 is available, a cached block is served even when a block below it isn't cached.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_signature_cache_serves_a_cached_block_above_an_uncached_one() {
		self::enable_v2();
		list( $first_block, $newest ) = $this->render_cached_block_above_uncached_block();

		$this->assertNotContains( $newest, $first_block );
	}

	/**
	 * Render a v1 block outside post content, as a template does, on two visits.
	 *
	 * @return array{0: int[], 1: int} What the block shows on the second visit, and the newest post.
	 */
	private function render_v1_block_outside_post_content_twice() {
		self::create_posts( 3 );
		$this->render_page( '' );
		do_blocks( self::v1_block() );
		$newest = self::publish_newest_post();

		$second = self::post_ids_per_block( self::render_again( self::v1_block() ) );

		return [ $second[0], $newest ];
	}

	/**
	 * Where v2 is not available, a block outside post content reads its cache under one
	 * index and writes it under the next, so it is never served from the cache.
	 * Kept as it was before v2.
	 */
	public function test_legacy_cache_block_outside_post_content_is_not_served_from_cache() {
		list( $shown, $newest ) = $this->render_v1_block_outside_post_content_twice();

		$this->assertContains( $newest, $shown );
	}

	/**
	 * Where v2 is available, a block outside post content is served from the cache.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_signature_cache_block_outside_post_content_is_served_from_cache() {
		self::enable_v2();
		list( $shown, $newest ) = $this->render_v1_block_outside_post_content_twice();

		$this->assertNotContains( $newest, $shown );
	}

	/**
	 * Visit a view and render content on it, keeping the cache, which go_to() flushes.
	 *
	 * @param array  $query   Main query of the view.
	 * @param string $content Content to render.
	 * @return string
	 */
	private static function render_on_view( $query, $content ) {
		self::start_request();
		$GLOBALS['wp_query']                = new WP_Query( $query ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$GLOBALS['wp_the_query']            = $GLOBALS['wp_query']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$GLOBALS['post']                    = $GLOBALS['wp_query']->posts[0]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$GLOBALS['_wp_current_template_id'] = $GLOBALS['wp_query']->is_singular() ? 'twentytwentyfive//single' : ''; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );
		self::run_template_redirect();
		return do_blocks( $content );
	}

	/**
	 * Publish the default block theme's single template, holding the content.
	 *
	 * @param string $content Template content.
	 */
	private static function create_single_template( $content ) {
		switch_theme( 'twentytwentyfive' );
		add_theme_support( 'block-templates' );
		$template_id = self::factory()->post->create(
			[
				'post_type'    => 'wp_template',
				'post_name'    => 'single',
				'post_title'   => 'Single',
				'post_status'  => 'publish',
				'post_content' => $content,
			]
		);
		wp_set_object_terms( $template_id, 'twentytwentyfive', 'wp_theme' );
	}

	/**
	 * The post ID a block's Load more URL names.
	 *
	 * @param string $html Rendered markup.
	 * @return int
	 */
	private function load_more_post_id( $html ) {
		preg_match( '/data-next="([^"]*)"/', $html, $next );
		$this->assertNotEmpty( $next, 'The block shows a Load more button.' );
		wp_parse_str( (string) wp_parse_url( html_entity_decode( $next[1] ), PHP_URL_QUERY ), $params );
		return (int) $params['post_id'];
	}

	/**
	 * A deduplicating block in a single template, which leaves out the post being
	 * viewed, gets a cache entry per post, each with that post's data.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_deduplicating_block_in_single_template_is_cached_per_post() {
		self::enable_v2();
		list( $post_a, $post_b ) = self::create_posts( 6 );
		$template                = self::v2_block(
			[
				'moreButton' => true,
				'loopId'     => 'loop-single',
			]
		);
		self::create_single_template( $template );

		$on_a = self::render_on_view( [ 'p' => $post_a ], $template );
		$on_b = self::render_on_view( [ 'p' => $post_b ], $template );
		self::publish_newest_post();
		$on_b_again = self::render_on_view( [ 'p' => $post_b ], $template );

		$this->assertNotContains( $post_a, self::post_ids_per_block( $on_a )[0] );
		$this->assertNotContains( $post_b, self::post_ids_per_block( $on_b )[0], 'The block never lists the post being viewed.' );
		$this->assertStringContainsString( 'data-current-post-id="' . $post_a . '"', $on_a );
		$this->assertStringContainsString( 'data-current-post-id="' . $post_b . '"', $on_b );
		$this->assertSame( 0, $this->load_more_post_id( $on_a ), 'The Load more URL names the template, not the post.' );
		$this->assertSame( $on_b, $on_b_again, 'Each post is served its own entry from the cache.' );
	}

	/**
	 * A block in a single template that does not deduplicate shows the same posts
	 * on every post, so every post shares one cache entry.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_non_deduplicating_block_in_single_template_shares_one_entry() {
		self::enable_v2();
		list( $post_a, $post_b ) = self::create_posts( 4 );
		$template                = self::v2_block( [ 'deduplicate' => false ] );
		self::create_single_template( $template );

		$on_a = self::post_ids_per_block( self::render_on_view( [ 'p' => $post_a ], $template ) );
		self::publish_newest_post();
		$html_b = self::render_on_view( [ 'p' => $post_b ], $template );
		$on_b   = self::post_ids_per_block( $html_b );

		$this->assertSame( $on_a, $on_b, 'The second post is served the first post\'s entry.' );
		$this->assertStringContainsString( 'data-current-post-id="0"', $html_b );
	}

	/**
	 * The parameters of a block's Load more URL.
	 *
	 * @param string $html Rendered markup.
	 * @return array
	 */
	private function load_more_params( $html ) {
		preg_match( '/data-next="([^"]*)"/', $html, $next );
		$this->assertNotEmpty( $next, 'The block shows a Load more button.' );
		wp_parse_str( (string) wp_parse_url( html_entity_decode( $next[1] ), PHP_URL_QUERY ), $params );
		return $params;
	}

	/**
	 * A Load more block in a single template that doesn't deduplicate names no
	 * post, so every post shares its cached markup.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_load_more_block_in_single_template_names_no_post() {
		self::enable_v2();
		list( $post_a, $post_b ) = self::create_posts( 6 );
		$template                = self::v2_block(
			[
				'moreButton'  => true,
				'loopId'      => 'loop-template',
				'deduplicate' => false,
			]
		);
		self::create_single_template( $template );

		$on_a = self::render_on_view( [ 'p' => $post_a ], $template );
		self::publish_newest_post();
		$on_b = self::render_on_view( [ 'p' => $post_b ], $template );

		$this->assertSame( $on_a, $on_b, 'The second post is served the first post\'s entry.' );
		$params = $this->load_more_params( $on_b );
		$this->assertSame( 'template', $params['source'] );
		$this->assertSame( '0', $params['post_id'] );
	}

	/**
	 * Identical Load more blocks in two posts' content each name their own
	 * post, though they would otherwise share a cache entry.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_load_more_blocks_in_post_content_name_their_post() {
		self::enable_v2();
		self::create_posts( 6 );
		$loop   = self::v2_block(
			[
				'moreButton'  => true,
				'loopId'      => 'loop-content',
				'deduplicate' => false,
			]
		);
		$post_a = self::factory()->post->create(
			[
				'post_status'  => 'publish',
				'post_content' => $loop,
				'post_date'    => '2001-01-01 00:00:00',
			]
		);
		$post_b = self::factory()->post->create(
			[
				'post_status'  => 'publish',
				'post_content' => $loop,
				'post_date'    => '2001-01-02 00:00:00',
			]
		);
		self::create_single_template( '<!-- wp:post-content /-->' );

		$on_a = $this->load_more_params( self::render_on_view( [ 'p' => $post_a ], '<!-- wp:post-content /-->' ) );
		$on_b = $this->load_more_params( self::render_on_view( [ 'p' => $post_b ], '<!-- wp:post-content /-->' ) );

		$this->assertSame( [ 'post', (string) $post_a ], [ $on_a['source'], $on_a['post_id'] ] );
		$this->assertSame( [ 'post', (string) $post_b ], [ $on_b['source'], $on_b['post_id'] ] );
	}

	/**
	 * A deduplicating block on archives, where no post is left out, shares one
	 * cache entry between them.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_deduplicating_block_on_archives_shares_one_entry() {
		self::enable_v2();
		$posts    = self::create_posts( 4 );
		$category = self::factory()->category->create();
		wp_set_post_categories( $posts[0], [ $category ] );
		$content = self::v2_block();

		$on_home = self::post_ids_per_block( self::render_on_view( [ 'posts_per_page' => 10 ], $content ) );
		self::publish_newest_post();
		$on_category = self::post_ids_per_block( self::render_on_view( [ 'cat' => $category ], $content ) );

		$this->assertSame( $on_home, $on_category );
	}
}
