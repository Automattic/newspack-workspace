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
	 * Each v1 block of the patterns is a key of the replacements file, so none
	 * stays v1 where v2 is offered.
	 */
	public function test_every_v1_block_has_a_v2_replacement() {
		$replacements = require dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/block-patterns/content-loop-v2.php';
		$found        = 0;
		foreach ( self::get_pattern_contents() as $name => $content ) {
			preg_match_all( '#<!-- wp:newspack-blocks/homepage-articles \{.*?\} /-->#', $content, $matches );
			foreach ( $matches[0] as $v1_block ) {
				++$found;
				$this->assertArrayHasKey( $v1_block, $replacements, "The $name pattern has a v1 block with no v2 replacement." );
				$this->assertStringStartsWith( '<!-- wp:newspack-blocks/content-loop ', $replacements[ $v1_block ] );
			}
		}
		$this->assertGreaterThan( 0, $found );
	}
}
