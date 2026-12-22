<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class ContentLoopV2PatternsTest
 *
 * @package Newspack_Content_Blocks
 */

use Newspack_Content_Blocks\Content_Loop;

/**
 * Content Loop v2 pattern registration. The test site's theme is not Newspack
 * Block Theme, so v2 is not available unless a test makes it so.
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
	 * Make v2 available, as Newspack Block Theme does.
	 */
	private static function enable_v2() {
		add_filter( 'newspack_content_blocks_content_loop_v2_available', '__return_true' );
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
	 * Where v2 is not available, its patterns and their category are not
	 * registered.
	 */
	public function test_patterns_not_registered_when_not_available() {
		self::register_people_blocks();
		Content_Loop::register_patterns();

		$this->assertSame( [], self::get_v2_patterns() );
		$this->assertFalse( \WP_Block_Pattern_Categories_Registry::get_instance()->is_registered( Content_Loop::PATTERN_CATEGORY ) );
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
		$prepared = get_transient( Content_Loop::get_patterns_transient() );
		$this->assertIsArray( $prepared );
		$prepared['patterns']['featured-story-with-grid']['content'] = '<!-- wp:paragraph --><p>Prepared</p><!-- /wp:paragraph -->';
		set_transient( Content_Loop::get_patterns_transient(), $prepared );
		foreach ( self::get_v2_patterns() as $pattern ) {
			\WP_Block_Patterns_Registry::get_instance()->unregister( $pattern['name'] );
		}

		Content_Loop::register_patterns();

		$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( 'newspack/content-loop-v2-featured-story-with-grid' );
		$this->assertSame( $prepared['patterns']['featured-story-with-grid']['content'], $pattern['content'] );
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
		$prepared = get_transient( Content_Loop::get_patterns_transient() );
		$prepared['patterns']['featured-story-with-grid']['content'] = '<!-- wp:paragraph --><p>Prepared</p><!-- /wp:paragraph -->';
		$prepared['hash'] = 'stale';
		set_transient( Content_Loop::get_patterns_transient(), $prepared );
		foreach ( self::get_v2_patterns() as $pattern ) {
			\WP_Block_Patterns_Registry::get_instance()->unregister( $pattern['name'] );
		}

		Content_Loop::register_patterns();

		$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( 'newspack/content-loop-v2-featured-story-with-grid' );
		$this->assertStringContainsString( 'wp:newspack-blocks/content-loop', $pattern['content'] );
	}

	/**
	 * Patterns are prepared again in another locale, as they hold translated text.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_patterns_are_prepared_again_in_another_locale() {
		self::enable_v2();
		self::register_people_blocks();
		Content_Loop::register_patterns();
		$prepared = get_transient( Content_Loop::get_patterns_transient() );
		$prepared['patterns']['featured-story-with-grid']['content'] = '<!-- wp:paragraph --><p>Prepared</p><!-- /wp:paragraph -->';
		set_transient( Content_Loop::get_patterns_transient(), $prepared );
		foreach ( self::get_v2_patterns() as $pattern ) {
			\WP_Block_Patterns_Registry::get_instance()->unregister( $pattern['name'] );
		}
		$en_transient = Content_Loop::get_patterns_transient();
		add_filter( 'determine_locale', fn() => 'fr_FR' );

		Content_Loop::register_patterns();

		$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( 'newspack/content-loop-v2-featured-story-with-grid' );
		$this->assertStringContainsString( 'wp:newspack-blocks/content-loop', $pattern['content'] );
		$this->assertSame( $prepared, get_transient( $en_transient ), 'Preparing patterns in another locale leaves the first locale\'s cache in place.' );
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
	 * Every Post Excerpt in a pattern leaves out the editor's extra read more line.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_pattern_excerpts_hide_the_editor_read_more_line() {
		self::enable_v2();
		self::register_people_blocks();
		Content_Loop::register_patterns();

		$excerpts = 0;
		foreach ( self::get_v2_patterns() as $pattern ) {
			$stack = parse_blocks( $pattern['content'] );
			while ( $stack ) {
				$block = array_shift( $stack );
				$stack = array_merge( $stack, $block['innerBlocks'] );
				if ( 'core/post-excerpt' === $block['blockName'] ) {
					++$excerpts;
					$this->assertFalse( $block['attrs']['showMoreOnNewLine'] ?? true, $pattern['name'] );
				}
			}
		}
		$this->assertGreaterThan( 0, $excerpts );
	}

	/**
	 * Every block in a parsed block tree with its parent and grandparent.
	 *
	 * @param array[]    $blocks      Parsed blocks.
	 * @param array|null $parent      Parent block.
	 * @param array|null $grandparent Grandparent block.
	 * @return array[] Each entry: [ block, parent, grandparent ].
	 */
	private static function with_ancestors( array $blocks, $parent = null, $grandparent = null ) {
		$found = [];
		foreach ( $blocks as $block ) {
			$found[] = [ $block, $parent, $grandparent ];
			$found   = array_merge( $found, self::with_ancestors( $block['innerBlocks'], $block, $parent ) );
		}
		return $found;
	}

	/**
	 * Every Byline in a pattern sits over the date with v1's spacing, beside an
	 * avatar, the way v1 prints a byline by default.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_pattern_bylines_stack_the_date_under_the_author_beside_an_avatar() {
		self::enable_v2();
		self::register_people_blocks();
		Content_Loop::register_patterns();

		$bylines = 0;
		foreach ( self::get_v2_patterns() as $pattern ) {
			foreach ( self::with_ancestors( parse_blocks( $pattern['content'] ) ) as [ $block, $stack, $row ] ) {
				if ( 'newspack/byline' !== $block['blockName'] ) {
					continue;
				}
				++$bylines;
				$this->assertSame( 'vertical', $stack['attrs']['layout']['orientation'] ?? null, $pattern['name'] );
				$this->assertSame( '0.25rem', $stack['attrs']['style']['spacing']['blockGap'] ?? null, $pattern['name'] );
				$this->assertSame( 'newspack/avatar', $row['innerBlocks'][0]['blockName'] ?? null, $pattern['name'] );
			}
		}
		$this->assertGreaterThan( 0, $bylines );
	}

	/**
	 * The byline stack's gap survives WordPress's block gap sanitising, so it
	 * is printed on any theme that supports block gap.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_pattern_byline_stack_gap_is_printed_by_the_layout_support() {
		self::enable_v2();
		self::register_people_blocks();
		add_filter(
			'wp_theme_json_data_theme',
			function ( $theme_json ) {
				return $theme_json->update_with( [ 'version' => \WP_Theme_JSON::LATEST_SCHEMA, 'settings' => [ 'spacing' => [ 'blockGap' => true ] ] ] );
			}
		);
		Content_Loop::register_patterns();

		$stacks = 0;
		foreach ( self::get_v2_patterns() as $pattern ) {
			foreach ( self::with_ancestors( parse_blocks( $pattern['content'] ) ) as [ $block, $stack ] ) {
				if ( 'newspack/byline' !== $block['blockName'] ) {
					continue;
				}
				++$stacks;
				$html = do_blocks( serialize_block( $stack ) );
				preg_match( '/wp-container-core-group-is-layout-[a-z0-9]+/', $html, $matches );
				$this->assertNotEmpty( $matches, $pattern['name'] );
				$css = wp_style_engine_get_stylesheet_from_context( 'block-supports', [ 'prettify' => false ] );
				$this->assertMatchesRegularExpression( '/\.' . preg_quote( $matches[0], '/' ) . '\{[^}]*gap:0\.25rem/', $css, $pattern['name'] );
			}
		}
		$this->assertGreaterThan( 0, $stacks );
	}

	/**
	 * A featured image stacked above the text leaves v1's space under it; a
	 * thumbnail beside the text leaves none.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_pattern_images_above_the_text_leave_v1_space() {
		self::enable_v2();
		self::register_people_blocks();
		Content_Loop::register_patterns();

		$images = 0;
		foreach ( self::get_v2_patterns() as $pattern ) {
			foreach ( self::with_ancestors( parse_blocks( $pattern['content'] ) ) as [ $block, $parent ] ) {
				if ( 'core/post-featured-image' !== $block['blockName'] || 'core/group' !== ( $parent['blockName'] ?? '' ) ) {
					continue;
				}
				++$images;
				$beside = 'flex' === ( $parent['attrs']['layout']['type'] ?? '' ) && 'vertical' !== ( $parent['attrs']['layout']['orientation'] ?? '' );
				$this->assertSame( $beside ? '0' : 'var:preset|spacing|30', $block['attrs']['style']['spacing']['margin']['bottom'] ?? null, $pattern['name'] );
			}
		}
		$this->assertGreaterThan( 0, $images );
	}

	/**
	 * Covers keep the overlay the pattern sets. Without isUserOverlayColor the
	 * editor replaces it with the first post's average image color, which the
	 * front end never shows and which a save would store for every post.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_pattern_covers_keep_their_overlay_in_the_editor() {
		self::enable_v2();
		self::register_people_blocks();
		Content_Loop::register_patterns();

		$covers = 0;
		foreach ( self::get_v2_patterns() as $pattern ) {
			foreach ( self::with_ancestors( parse_blocks( $pattern['content'] ) ) as [ $block ] ) {
				if ( 'core/cover' === $block['blockName'] ) {
					++$covers;
					$this->assertTrue( $block['attrs']['isUserOverlayColor'] ?? false, $pattern['name'] );
				}
			}
		}
		$this->assertGreaterThan( 0, $covers );
	}

	/**
	 * None of this plugin's Covers is positioned left or right. Core then sizes the content to
	 * its text and keeps it on that side, so in a right-to-left language a short
	 * title sits on the wrong side of its photo.
	 */
	public function test_pattern_covers_follow_the_reading_direction() {
		$dir    = NEWSPACK_CONTENT_BLOCKS_PLUGIN_DIR . 'src/block-patterns/';
		$covers = 0;
		foreach ( array_merge( glob( $dir . '*.php' ), glob( $dir . 'content-loop-v2/*.php' ) ) as $file ) {
			$data = require $file;
			foreach ( isset( $data['content'] ) ? [ $data['content'] ] : $data as $content ) {
				foreach ( self::with_ancestors( parse_blocks( $content ) ) as [ $block ] ) {
					if ( 'core/cover' !== $block['blockName'] ) {
						continue;
					}
					++$covers;
					$position = $block['attrs']['contentPosition'] ?? 'center center';
					$this->assertDoesNotMatchRegularExpression( '/ (left|right)$/', $position, basename( $file ) );
					if ( 'center center' !== $position ) {
						$this->assertMatchesRegularExpression( '/ is-position-' . str_replace( ' ', '-', $position ) . '[ "]/', $block['innerHTML'], basename( $file ) );
					}
				}
			}
		}
		$this->assertGreaterThan( 0, $covers );
	}

	/**
	 * Every block style a pattern's Content Loop or item uses is one the block
	 * declares, so a misspelt name can't ship an unstyled layout.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_pattern_styles_are_declared_by_their_blocks() {
		self::enable_v2();
		self::register_people_blocks();
		Content_Loop::register_patterns();

		$declared = [];
		foreach ( [ 'content-loop', 'content-loop-item' ] as $dir ) {
			$metadata                      = wp_json_file_decode( NEWSPACK_CONTENT_BLOCKS_PLUGIN_DIR . 'src/blocks/' . $dir . '/block.json', [ 'associative' => true ] );
			$declared[ $metadata['name'] ] = array_column( $metadata['styles'] ?? [], 'name' );
		}

		$styles = 0;
		foreach ( self::get_v2_patterns() as $pattern ) {
			foreach ( self::with_ancestors( parse_blocks( $pattern['content'] ) ) as [ $block ] ) {
				if ( ! isset( $declared[ $block['blockName'] ] ) ) {
					continue;
				}
				preg_match_all( '/(?:^|\s)is-style-([a-z0-9-]+)/', $block['attrs']['className'] ?? '', $matches );
				foreach ( $matches[1] as $style ) {
					++$styles;
					$this->assertContains( $style, $declared[ $block['blockName'] ], $pattern['name'] );
				}
			}
		}
		$this->assertGreaterThan( 0, $styles );
	}
}
