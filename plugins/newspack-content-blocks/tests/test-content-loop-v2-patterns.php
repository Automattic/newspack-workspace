<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class ContentLoopV2PatternsTest
 *
 * @package Newspack_Content_Blocks
 */

use Newspack_Content_Blocks\Content_Loop;

/**
 * Content Loop v2 pattern registration. Tests that need the flag on define it,
 * so they run in their own process.
 */
class ContentLoopV2PatternsTest extends WP_UnitTestCase_Blocks { // phpcs:ignore

	/**
	 * Tear down.
	 */
	public function tear_down() {
		$registry = \WP_Block_Patterns_Registry::get_instance();
		foreach ( self::get_v2_patterns() as $pattern ) {
			$registry->unregister( $pattern['name'] );
		}
		foreach ( [ 'newspack/byline', 'newspack/avatar' ] as $name ) {
			if ( \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
				unregister_block_type( $name );
			}
		}
		parent::tear_down();
	}

	/**
	 * Turn the flag on. Only call from a test that runs in its own process.
	 */
	private static function enable_v2() {
		define( 'NEWSPACK_CONTENT_LOOP_V2', true ); // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing
	}

	/**
	 * Registered Content Loop v2 patterns.
	 *
	 * @return array[]
	 */
	private static function get_v2_patterns() {
		return array_values(
			array_filter(
				\WP_Block_Patterns_Registry::get_instance()->get_all_registered(),
				function ( $pattern ) {
					return 0 === strpos( $pattern['name'], 'newspack/content-loop-v2-' );
				}
			)
		);
	}

	/**
	 * Names of every block in a parsed block tree.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return string[]
	 */
	private static function block_names( array $blocks ) {
		$names = [];
		foreach ( $blocks as $block ) {
			if ( $block['blockName'] ) {
				$names[] = $block['blockName'];
			}
			$names = array_merge( $names, self::block_names( $block['innerBlocks'] ) );
		}
		return $names;
	}

	/**
	 * Register the Newspack people blocks the patterns use, as newspack-plugin would.
	 */
	private static function register_people_blocks() {
		foreach ( [ 'newspack/byline', 'newspack/avatar' ] as $name ) {
			register_block_type( $name, [ 'render_callback' => '__return_empty_string' ] );
		}
	}

	/**
	 * With the flag off, no v2 pattern exists.
	 */
	public function test_no_patterns_when_flag_off() {
		self::register_people_blocks();
		Content_Loop::register_patterns();

		$this->assertSame( [], self::get_v2_patterns() );
	}

	/**
	 * Patterns that are one loop are offered by the layout picker; patterns
	 * that combine loops are not.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_single_loop_patterns_are_offered_as_layouts() {
		self::enable_v2();
		self::register_people_blocks();
		Content_Loop::register_patterns();

		$patterns = self::get_v2_patterns();
		$this->assertNotEmpty( $patterns );
		$layouts = 0;
		foreach ( $patterns as $pattern ) {
			$top_level = array_values( array_filter( parse_blocks( $pattern['content'] ), fn( $block ) => null !== $block['blockName'] ) );
			if ( 1 === count( $top_level ) && Content_Loop::PARENT_BLOCK === $top_level[0]['blockName'] ) {
				++$layouts;
				$this->assertSame( [ Content_Loop::PARENT_BLOCK ], $pattern['blockTypes'], $pattern['name'] );
			} else {
				$this->assertArrayNotHasKey( 'blockTypes', $pattern, $pattern['name'] );
			}
		}
		$this->assertGreaterThan( 0, $layouts );
	}

	/**
	 * Patterns are prepared once and kept, so later requests register them
	 * without parsing their markup again.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_prepared_patterns_are_reused() {
		self::enable_v2();
		self::register_people_blocks();
		Content_Loop::register_patterns();
		$prepared = get_transient( Content_Loop::PATTERNS_TRANSIENT );
		$this->assertIsArray( $prepared );
		$prepared['patterns']['lead-story']['content'] = '<!-- wp:paragraph --><p>Prepared</p><!-- /wp:paragraph -->';
		set_transient( Content_Loop::PATTERNS_TRANSIENT, $prepared );
		foreach ( self::get_v2_patterns() as $pattern ) {
			\WP_Block_Patterns_Registry::get_instance()->unregister( $pattern['name'] );
		}

		Content_Loop::register_patterns();

		$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( 'newspack/content-loop-v2-lead-story' );
		$this->assertSame( $prepared['patterns']['lead-story']['content'], $pattern['content'] );
		$this->assertCount( count( Content_Loop::PATTERNS ), self::get_v2_patterns() );
	}

	/**
	 * Patterns are prepared again when the label blocks a site can show change.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_patterns_are_prepared_again_when_labels_change() {
		self::enable_v2();
		self::register_people_blocks();
		Content_Loop::register_patterns();
		$prepared = get_transient( Content_Loop::PATTERNS_TRANSIENT );
		$prepared['patterns']['lead-story']['content'] = '<!-- wp:paragraph --><p>Prepared</p><!-- /wp:paragraph -->';
		$prepared['hash'] = 'stale';
		set_transient( Content_Loop::PATTERNS_TRANSIENT, $prepared );
		foreach ( self::get_v2_patterns() as $pattern ) {
			\WP_Block_Patterns_Registry::get_instance()->unregister( $pattern['name'] );
		}

		Content_Loop::register_patterns();

		$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( 'newspack/content-loop-v2-lead-story' );
		$this->assertStringContainsString( 'wp:newspack-blocks/content-loop', $pattern['content'] );
	}

	/**
	 * Without newspack-plugin's people blocks, patterns that use them are left out.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_patterns_using_missing_blocks_are_skipped() {
		self::enable_v2();
		Content_Loop::register_patterns();

		$patterns = self::get_v2_patterns();
		$this->assertNotEmpty( $patterns, 'Patterns without people blocks still register.' );
		foreach ( $patterns as $pattern ) {
			$names = self::block_names( parse_blocks( $pattern['content'] ) );
			$this->assertNotContains( 'newspack/byline', $names, $pattern['name'] );
			$this->assertNotContains( 'newspack/avatar', $names, $pattern['name'] );
		}
	}

	/**
	 * Every Post Date in a pattern shows each post's own date.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_pattern_post_dates_are_bound_to_each_post() {
		self::enable_v2();
		self::register_people_blocks();
		Content_Loop::register_patterns();

		$dates = 0;
		foreach ( self::get_v2_patterns() as $pattern ) {
			$stack = parse_blocks( $pattern['content'] );
			while ( $stack ) {
				$block = array_shift( $stack );
				$stack = array_merge( $stack, $block['innerBlocks'] );
				if ( 'core/post-date' === $block['blockName'] ) {
					++$dates;
					$this->assertSame(
						[
							'source' => 'core/post-data',
							'args'   => [ 'field' => 'date' ],
						],
						$block['attrs']['metadata']['bindings']['datetime'] ?? null,
						$pattern['name']
					);
				}
			}
		}
		$this->assertGreaterThan( 0, $dates );
	}

	/**
	 * Every Byline and Avatar in a pattern gives way to the sponsor on a
	 * sponsored post, as v1's items do.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_pattern_people_blocks_follow_sponsors() {
		self::enable_v2();
		self::register_people_blocks();
		Content_Loop::register_patterns();

		$bylines = 0;
		foreach ( self::get_v2_patterns() as $pattern ) {
			$stack = parse_blocks( $pattern['content'] );
			while ( $stack ) {
				$block = array_shift( $stack );
				$stack = array_merge( $stack, $block['innerBlocks'] );
				if ( 'newspack/byline' === $block['blockName'] ) {
					++$bylines;
					$this->assertTrue( $block['attrs']['showSponsors'] ?? false, $pattern['name'] );
				}
				if ( 'newspack/avatar' === $block['blockName'] ) {
					$this->assertTrue( $block['attrs']['hideOnSponsoredPosts'] ?? false, $pattern['name'] );
				}
			}
		}
		$this->assertGreaterThan( 0, $bylines );
	}

	/**
	 * List items with a small image keep it beside the headline on phones, as
	 * v1 does, so their Columns must not stack.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_small_image_list_items_do_not_stack_on_mobile() {
		self::enable_v2();
		self::register_people_blocks();
		Content_Loop::register_patterns();

		$registry = \WP_Block_Patterns_Registry::get_instance();
		foreach ( [ 'lead-story-with-list', 'compact-list' ] as $slug ) {
			$name    = 'newspack/content-loop-v2-' . $slug;
			$columns = 0;
			$stack   = parse_blocks( $registry->get_registered( $name )['content'] );
			while ( $stack ) {
				$block = array_shift( $stack );
				$stack = array_merge( $stack, $block['innerBlocks'] );
				if ( 'newspack-blocks/content-loop-item' !== $block['blockName'] ) {
					continue;
				}
				foreach ( $block['innerBlocks'] as $inner ) {
					if ( 'core/columns' === $inner['blockName'] ) {
						++$columns;
						$this->assertFalse( $inner['attrs']['isStackedOnMobile'] ?? true, $name );
						$this->assertStringContainsString( 'is-not-stacked-on-mobile', $inner['innerHTML'], $name );
					}
				}
			}
			$this->assertSame( 1, $columns, $name );
		}
	}
}
