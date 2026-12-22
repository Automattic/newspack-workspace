<?php
/**
 * Tests for the Content Loop v2 versions of the homepage and elections patterns.
 *
 * @package Newspack\Tests
 */

use Newspack\Newspack_Elections;
use Newspack\Starter_Content;

/**
 * Every Content Loop v1 block in the homepage and elections patterns has a v2
 * block to stand in for it on sites that offer v2.
 */
class Content_Loop_V2_Patterns_Test extends WP_UnitTestCase {

	/**
	 * Markup of every homepage and elections pattern, by name.
	 *
	 * @return string[]
	 */
	private static function get_pattern_contents() {
		$contents = [];
		foreach ( Starter_Content::get_homepage_patterns() as $index => $pattern ) {
			$contents[ 'homepage ' . ( $index + 1 ) ] = $pattern['content'];
		}
		foreach ( array_keys( Newspack_Elections::get_block_patterns() ) as $slug ) {
			ob_start();
			require dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/block-patterns/elections/' . $slug . '.php';
			$contents[ $slug ] = ob_get_clean();
		}
		return $contents;
	}

	/**
	 * Each v1 block of the patterns is a key of this plugin's replacements file
	 * or of the one in newspack-content-blocks it adds to, so none stays v1
	 * where v2 is offered. No block is in both, where the two could drift apart.
	 */
	public function test_every_v1_block_has_a_v2_replacement() {
		$own          = require dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/block-patterns/content-loop-v2.php';
		$shared       = require dirname( __DIR__, 3 ) . '/newspack-content-blocks/src/block-patterns/homepage-posts-v2.php';
		$replacements = $own + $shared;
		$found        = 0;
		$this->assertSame( [], array_keys( array_intersect_key( $own, $shared ) ), 'A block has a replacement in both files.' );
		foreach ( self::get_pattern_contents() as $name => $content ) {
			$found   += substr_count( $content, '<!-- wp:newspack-blocks/homepage-articles' );
			$replaced = strtr( $content, $replacements );
			$this->assertStringNotContainsString( 'wp:newspack-blocks/homepage-articles', $replaced, "The $name pattern has a v1 block with no v2 replacement." );
		}
		$this->assertGreaterThan( 0, $found );
		foreach ( $replacements as $v2_block ) {
			$this->assertStringStartsWith( '<!-- wp:newspack-blocks/content-loop ', $v2_block );
		}
	}
}
