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
		self::start_request();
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
	 * Forget what this request rendered, as a new page load would, keeping the cache.
	 */
	private static function start_request() {
		unset( $GLOBALS['newspack_blocks_post_id'], $GLOBALS['newspack_blocks_all_specific_posts_ids'] );
		Newspack_Content_Blocks\Blocks::reset_deduplication();
		// A seam: the counters are per request, and the test runs several requests in one process.
		foreach ( [ 'occurrences' => [], 'pending' => [] ] as $name => $value ) {
			$property = new ReflectionProperty( Newspack_Content_Blocks\Caching::class, $name );
			$property->setAccessible( true );
			$property->setValue( null, $value );
		}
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
	 * Publish a post newer than every other.
	 *
	 * @return int
	 */
	private static function publish_newest_post() {
		return self::factory()->post->create(
			[
				'post_status' => 'publish',
				'post_title'  => 'Newest post',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ),
			]
		);
	}

	/**
	 * Visit a page holding the content and render it.
	 *
	 * @param string $content Page content.
	 * @return string
	 */
	private function render_page( $content ) {
		$page_id = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => $content,
			]
		);
		$this->go_to( get_permalink( $page_id ) );
		$GLOBALS['post'] = get_post( $page_id );
		setup_postdata( $GLOBALS['post'] );
		return do_blocks( $content );
	}

	/**
	 * Render the same content again in a new request.
	 *
	 * @param string $content Page content.
	 * @return string
	 */
	private static function render_again( $content ) {
		self::start_request();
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
}
