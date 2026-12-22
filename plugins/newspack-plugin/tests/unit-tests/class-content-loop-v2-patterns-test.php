<?php
/**
 * Tests for the Content Loop v2 versions of the homepage and elections patterns.
 *
 * @package Newspack\Tests
 */

use Newspack\Newspack_Elections;
use Newspack\Starter_Content;
use Newspack_Content_Blocks\Content_Loop;

require_once dirname( __DIR__ ) . '/mocks/content-loop-mock.php';

/**
 * Every Content Loop v1 block in the homepage and elections patterns has a v2
 * block to stand in for it on sites that offer v2.
 */
class Content_Loop_V2_Patterns_Test extends WP_UnitTestCase {

	/**
	 * Tear down.
	 */
	public function tear_down() {
		Content_Loop::$available = false;
		foreach ( array_keys( Newspack_Elections::get_block_patterns() ) as $slug ) {
			if ( WP_Block_Patterns_Registry::get_instance()->is_registered( 'newspack-elections/' . $slug ) ) {
				unregister_block_pattern( 'newspack-elections/' . $slug );
			}
		}
		parent::tear_down();
	}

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

	/**
	 * No Cover in the v2 replacements is positioned left or right, which would put
	 * a short title on the wrong side of its photo in right-to-left languages.
	 */
	public function test_covers_follow_the_reading_direction() {
		$markup = implode( '', require dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/block-patterns/content-loop-v2.php' );
		$this->assertStringContainsString( '<!-- wp:cover ', $markup );
		$this->assertDoesNotMatchRegularExpression( '/"contentPosition":"[a-z]+ (left|right)"/', $markup );
		$this->assertDoesNotMatchRegularExpression( '/is-position-[a-z]+-(left|right)/', $markup );
	}

	/**
	 * Homepage patterns and layouts reach publishers with v2 blocks where the
	 * site offers v2.
	 */
	public function test_homepage_patterns_are_served_with_v2_blocks() {
		Content_Loop::$available = true;
		$patterns                = Starter_Content::get_homepage_patterns();
		$this->assertNotEmpty( $patterns );
		foreach ( array_keys( $patterns ) as $index ) {
			$content = Starter_Content::get_homepage_pattern( $index )['content'];
			$this->assertStringNotContainsString( 'wp:newspack-blocks/homepage-articles', $content, "Homepage pattern $index has v1 blocks." );
			$this->assertSame( $content, $patterns[ $index ]['content'] );
		}
		$this->assertStringContainsString( '<!-- wp:newspack-blocks/content-loop ', $patterns[0]['content'] );
	}

	/**
	 * Elections patterns are registered with v2 blocks where the site offers v2.
	 */
	public function test_elections_patterns_are_registered_with_v2_blocks() {
		Content_Loop::$available = true;
		Newspack_Elections::register_block_patterns();

		$content = '';
		foreach ( array_keys( Newspack_Elections::get_block_patterns() ) as $slug ) {
			$content .= WP_Block_Patterns_Registry::get_instance()->get_registered( 'newspack-elections/' . $slug )['content'];
		}
		$this->assertStringContainsString( '<!-- wp:newspack-blocks/content-loop ', $content );
		$this->assertStringNotContainsString( 'wp:newspack-blocks/homepage-articles', $content );
	}
}
