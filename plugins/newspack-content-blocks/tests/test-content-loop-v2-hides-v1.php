<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class ContentLoopV2HidesV1Test
 *
 * @package Newspack_Content_Blocks
 */

use Newspack_Content_Blocks\Content_Loop;
use Newspack_Content_Blocks\Content_Loop_Labels;
use Newspack_Content_Blocks\Patterns;

/**
 * Where Content Loop v2 is available, the v1 block leaves the inserter and the
 * Homepage Posts patterns stay, with v2 blocks in place of their v1 blocks.
 */
class ContentLoopV2HidesV1Test extends WP_UnitTestCase_Blocks { // phpcs:ignore

	const V1_BLOCK = 'newspack-blocks/homepage-articles';

	/**
	 * Tear down.
	 */
	public function tear_down() {
		$registry = WP_Block_Patterns_Registry::get_instance();
		foreach ( self::homepage_pattern_names() as $name ) {
			if ( $registry->is_registered( $name ) ) {
				$registry->unregister( $name );
			}
		}
		foreach ( Patterns::get_archive_pattern_slugs() as $slug ) {
			if ( $registry->is_registered( 'newspack/' . $slug ) ) {
				$registry->unregister( 'newspack/' . $slug );
			}
		}
		$categories = WP_Block_Pattern_Categories_Registry::get_instance();
		if ( $categories->is_registered( Content_Loop::PATTERN_CATEGORY ) ) {
			$categories->unregister( Content_Loop::PATTERN_CATEGORY );
		}
		remove_filter( 'template', [ __CLASS__, 'newspack_block_theme' ] );
		remove_all_filters( 'newspack_content_blocks_content_loop_v2_available' );
		self::reregister_v1();
		parent::tear_down();
	}

	/**
	 * Template filter that makes the Newspack block theme the active theme.
	 *
	 * @return string
	 */
	public static function newspack_block_theme() {
		return 'newspack-block-theme';
	}

	/**
	 * Names of the v1 Homepage Posts patterns.
	 *
	 * @return string[]
	 */
	private static function homepage_pattern_names() {
		$names = [];
		for ( $i = 1; $i <= Patterns::HOMEPAGE_POSTS_COUNT; $i++ ) {
			$names[] = 'newspack/homepage-posts-' . $i;
		}
		return $names;
	}

	/**
	 * Register the v1 block again, as init does.
	 */
	private static function reregister_v1() {
		unregister_block_type( self::V1_BLOCK );
		Newspack_Content_Blocks\Homepage_Articles\register();
		return WP_Block_Type_Registry::get_instance()->get_registered( self::V1_BLOCK );
	}

	/**
	 * Register the homepage and archive patterns afresh.
	 */
	private static function register_patterns() {
		$registry = WP_Block_Patterns_Registry::get_instance();
		foreach ( self::homepage_pattern_names() as $name ) {
			if ( $registry->is_registered( $name ) ) {
				$registry->unregister( $name );
			}
		}
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		add_filter( 'template', [ __CLASS__, 'newspack_block_theme' ] );
		Patterns::register_block_patterns_and_categories();
		Patterns::register_archive_patterns();
	}

	/**
	 * Where v2 is not available the v1 block is offered in the inserter.
	 */
	public function test_v1_block_insertable_when_v2_not_available() {
		$block_type = self::reregister_v1();
		$this->assertNotFalse( $block_type->supports['inserter'] ?? true );
	}

	/**
	 * On Newspack Block Theme the v1 block is hidden from the inserter but still
	 * renders.
	 */
	public function test_v1_block_hidden_but_renders_on_block_theme() {
		add_filter( 'template', [ __CLASS__, 'newspack_block_theme' ] );
		$block_type = self::reregister_v1();
		$this->assertFalse( $block_type->supports['inserter'] );
		$this->assertIsCallable( $block_type->render_callback );

		self::factory()->post->create( [ 'post_title' => 'A post for the v1 loop' ] );
		$output = do_blocks( '<!-- wp:newspack-blocks/homepage-articles {"postsToShow":1} /-->' );
		$this->assertStringContainsString( 'A post for the v1 loop', $output );
	}

	/**
	 * Where the filter turns v2 off, the Homepage Posts patterns are offered in
	 * the inserter with their v1 blocks, on Newspack Block Theme too.
	 */
	public function test_homepage_patterns_insertable_when_v2_turned_off() {
		add_filter( 'newspack_content_blocks_content_loop_v2_available', '__return_false' );
		self::register_patterns();
		$registry = WP_Block_Patterns_Registry::get_instance();
		foreach ( self::homepage_pattern_names() as $name ) {
			$pattern  = $registry->get_registered( $name );
			$original = require NEWSPACK_CONTENT_BLOCKS_PLUGIN_DIR . 'src/block-patterns/' . substr( $name, strlen( 'newspack/' ) ) . '.php';
			$this->assertNotFalse( $pattern['inserter'] ?? true, "$name is offered in the inserter." );
			$this->assertSame( $original['content'], $pattern['content'], "$name keeps its v1 blocks." );
			$this->assertSame( [ 'newspack-homepage-posts' ], $pattern['categories'], "$name keeps its category." );
		}
		$this->assertTrue( WP_Block_Pattern_Categories_Registry::get_instance()->is_registered( 'newspack-homepage-posts' ) );
	}

	/**
	 * On Newspack Block Theme the Homepage Posts patterns are offered with
	 * Content Loop v2 blocks in place of every v1 block, in the category of the
	 * v2 patterns, and keep the label blocks the site can show: the test stubs
	 * stand in for newspack-sponsors and tag labels. The archive patterns keep
	 * their own settings.
	 */
	public function test_homepage_patterns_use_v2_on_block_theme() {
		self::register_patterns();
		$registry = WP_Block_Patterns_Registry::get_instance();
		$contents = '';
		foreach ( self::homepage_pattern_names() as $name ) {
			$pattern = $registry->get_registered( $name );
			$this->assertNotFalse( $pattern['inserter'] ?? true, "$name is offered in the inserter." );
			$this->assertStringNotContainsString( 'wp:' . self::V1_BLOCK, $pattern['content'], "$name has no v1 block." );
			$this->assertStringContainsString( '<!-- wp:newspack-blocks/content-loop ', $pattern['content'], "$name has a v2 block." );
			$this->assertSame( [ Content_Loop::PATTERN_CATEGORY ], $pattern['categories'], "$name is in the v2 category." );
			$contents .= $pattern['content'];
		}
		$this->assertStringContainsString( '<!-- wp:' . Content_Loop_Labels::SPONSOR_BLOCK . ' ', $contents );
		$this->assertStringContainsString( '<!-- wp:' . Content_Loop_Labels::TAG_LABELS_BLOCK . ' ', $contents );
		$this->assertTrue( WP_Block_Pattern_Categories_Registry::get_instance()->is_registered( Content_Loop::PATTERN_CATEGORY ) );
		foreach ( Patterns::get_archive_pattern_slugs() as $slug ) {
			$pattern = $registry->get_registered( 'newspack/' . $slug );
			if ( $pattern ) {
				$original = require NEWSPACK_CONTENT_BLOCKS_PLUGIN_DIR . 'src/block-patterns/' . $slug . '.php';
				$this->assertSame( $original['inserter'] ?? true, $pattern['inserter'], "$slug is untouched." );
			}
		}
		$this->assertTrue( $registry->is_registered( 'newspack/archive-section-front' ) );
	}
}
