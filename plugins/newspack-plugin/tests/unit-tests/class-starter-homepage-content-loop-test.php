<?php
/**
 * Tests the Content Loop blocks of the starter homepages.
 *
 * @package Newspack\Tests
 */

use Newspack\Starter_Content_Generated;
use Newspack\Starter_Content_WordPress;
use Newspack_Content_Blocks\Content_Loop;

require_once dirname( __DIR__ ) . '/mocks/content-loop-mock.php';

/**
 * The starter homepages use Content Loop v2 where the site offers it, and v1
 * elsewhere.
 */
class Starter_Homepage_Content_Loop_Test extends WP_UnitTestCase {

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		Starter_Content_Generated::create_categories();
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		Content_Loop::$available = false;
		parent::tear_down();
	}

	/**
	 * Blocks of one type in a new starter homepage.
	 *
	 * @param string $provider     Starter content provider class.
	 * @param string $block_name   Block name.
	 * @param bool   $is_available Whether the site offers v2.
	 * @return array[] Parsed blocks, in order.
	 */
	private static function create_and_find_blocks( $provider, $block_name, $is_available ) {
		Content_Loop::$available = $is_available;
		$page_id                 = $provider::create_homepage();
		$found                   = [];
		$blocks                  = parse_blocks( get_post( $page_id )->post_content );
		while ( $blocks ) {
			$block = array_shift( $blocks );
			if ( $block_name === $block['blockName'] ) {
				$found[] = $block;
			}
			array_unshift( $blocks, ...$block['innerBlocks'] );
		}
		wp_delete_post( $page_id, true );
		return $found;
	}

	/**
	 * Every v1 block becomes a v2 block showing as many posts of the same
	 * categories, under the same section header.
	 *
	 * @dataProvider data_providers
	 *
	 * @param string $provider Starter content provider class.
	 */
	public function test_v2_homepage_shows_the_same_posts_and_headers( $provider ) {
		$v1_blocks = self::create_and_find_blocks( $provider, 'newspack-blocks/homepage-articles', false );
		$this->assertNotEmpty( $v1_blocks );
		$this->assertSame( [], self::create_and_find_blocks( $provider, 'newspack-blocks/content-loop', false ) );
		$this->assertSame( [], self::create_and_find_blocks( $provider, 'newspack-blocks/homepage-articles', true ) );

		$expected = array_map(
			fn( $block ) => [ $block['attrs']['postsToShow'], $block['attrs']['categories'] ?? [], $block['attrs']['sectionHeader'] ?? '' ],
			$v1_blocks
		);
		$actual   = array_map(
			function ( $block ) {
				$first_block = $block['innerBlocks'][0];
				$header      = 'core/heading' === $first_block['blockName'] ? trim( wp_strip_all_tags( $first_block['innerHTML'] ) ) : '';
				return [ $block['attrs']['postsToShow'], $block['attrs']['categories'] ?? [], $header ];
			},
			self::create_and_find_blocks( $provider, 'newspack-blocks/content-loop', true )
		);
		$this->assertSame( $expected, $actual );
	}

	/**
	 * Starter content providers.
	 *
	 * @return array[]
	 */
	public function data_providers() {
		return [
			'generated' => [ Starter_Content_Generated::class ],
			'import'    => [ Starter_Content_WordPress::class ],
		];
	}
}
