<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class ContentLoopV2HidesV1Test
 *
 * @package Newspack_Content_Blocks
 */

use Newspack_Content_Blocks\Patterns;

/**
 * With Content Loop v2 on, the v1 block and its patterns leave the inserter.
 * Tests that need the flag on define it, so they run in their own process.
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
		remove_filter( 'template', [ __CLASS__, 'newspack_block_theme' ] );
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
	 * With the flag off the v1 block is offered in the inserter.
	 */
	public function test_v1_block_insertable_when_flag_off() {
		$block_type = self::reregister_v1();
		$this->assertNotFalse( $block_type->supports['inserter'] ?? true );
	}

	/**
	 * With the flag on the v1 block is hidden from the inserter but still renders.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_v1_block_hidden_but_renders_when_flag_on() {
		define( 'NEWSPACK_CONTENT_LOOP_V2', true ); // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing
		$block_type = self::reregister_v1();
		$this->assertFalse( $block_type->supports['inserter'] );
		$this->assertIsCallable( $block_type->render_callback );

		self::factory()->post->create( [ 'post_title' => 'A post for the v1 loop' ] );
		$output = do_blocks( '<!-- wp:newspack-blocks/homepage-articles {"postsToShow":1} /-->' );
		$this->assertStringContainsString( 'A post for the v1 loop', $output );
	}

	/**
	 * With the flag off the Homepage Posts patterns are offered in the inserter.
	 */
	public function test_homepage_patterns_insertable_when_flag_off() {
		self::register_patterns();
		$registry = WP_Block_Patterns_Registry::get_instance();
		foreach ( self::homepage_pattern_names() as $name ) {
			$pattern = $registry->get_registered( $name );
			$this->assertNotFalse( $pattern['inserter'] ?? true, "$name is offered in the inserter." );
		}
	}

	/**
	 * With the flag on the Homepage Posts patterns stay registered, so templates
	 * can reference them, but the inserter does not offer them. The archive
	 * patterns are unaffected.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_homepage_patterns_hidden_but_archive_patterns_untouched_when_flag_on() {
		define( 'NEWSPACK_CONTENT_LOOP_V2', true ); // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing
		self::register_patterns();
		$registry = WP_Block_Patterns_Registry::get_instance();
		foreach ( self::homepage_pattern_names() as $name ) {
			$this->assertTrue( $registry->is_registered( $name ), "$name stays registered." );
			$this->assertFalse( $registry->get_registered( $name )['inserter'], "$name is hidden from the inserter." );
		}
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
