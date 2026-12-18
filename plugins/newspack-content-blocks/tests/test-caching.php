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
	 * Set a private static of the caching class.
	 *
	 * @param string $name  Property name.
	 * @param mixed  $value Value.
	 */
	private static function set_caching_state( $name, $value ) {
		$property = new ReflectionProperty( Newspack_Content_Blocks\Caching::class, $name );
		$property->setAccessible( true );
		$property->setValue( null, $value );
	}

	/**
	 * Whether every block on the page may be served from the cache.
	 *
	 * @return bool
	 */
	private static function can_serve_all_blocks_from_cache() {
		// The public entry points serve or skip a cached block; reading the flag avoids rendering a page with an object cache.
		$property = new ReflectionProperty( Newspack_Content_Blocks\Caching::class, 'can_serve_all_blocks_from_cache' );
		$property->setAccessible( true );
		return $property->getValue();
	}

	/**
	 * Visit a post whose content opens with a cached Content Loop, then check the
	 * cache status of its blocks.
	 *
	 * @param string $more_content Content after the cached block.
	 */
	private function check_page_with_cached_block( $more_content ) {
		$v1_block = '<!-- wp:newspack-blocks/homepage-articles {"postsToShow":2} /-->';
		$post_id  = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => $v1_block . $more_content,
			]
		);
		$this->go_to( get_permalink( $post_id ) );

		self::set_caching_state( 'can_serve_all_blocks_from_cache', true );
		self::set_caching_state( 'current_block_index', 0 );
		Newspack_Content_Blocks\Caching::maybe_cache_block( '<div>cached</div>', parse_blocks( $v1_block )[0] );
		self::set_caching_state( 'current_block_index', 0 );

		Newspack_Content_Blocks\Caching::check_all_blocks_cache_status();
	}

	/**
	 * A page whose Content Loops are all cached is served from the cache.
	 */
	public function test_cached_blocks_alone_can_be_served_from_cache() {
		$this->check_page_with_cached_block( '' );

		$this->assertTrue( self::can_serve_all_blocks_from_cache() );
	}

	/**
	 * A Content Loop v2 block is never cached yet, and a cached v1 block above it
	 * would not record its posts for deduplication, so the page renders afresh.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_v2_block_disables_serving_all_blocks_from_cache() {
		define( 'NEWSPACK_CONTENT_LOOP_V2', true ); // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing
		$this->check_page_with_cached_block( '<!-- wp:group --><div class="wp-block-group"><!-- wp:newspack-blocks/content-loop --><!-- wp:newspack-blocks/content-loop-item --><!-- wp:post-title /--><!-- /wp:newspack-blocks/content-loop-item --><!-- /wp:newspack-blocks/content-loop --></div><!-- /wp:group -->' );

		$this->assertFalse( self::can_serve_all_blocks_from_cache() );
	}
}
