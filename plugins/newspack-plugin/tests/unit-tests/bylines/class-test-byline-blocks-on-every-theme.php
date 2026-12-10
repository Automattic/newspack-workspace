<?php
/**
 * Test that the byline and avatar blocks are available on every theme.
 *
 * @package Newspack\Tests
 * @covers \Newspack\Blocks
 */

namespace Newspack\Tests\Unit\Bylines;

use Newspack\Blocks;
use Newspack\Blocks\Avatar\Avatar_Block;
use Newspack\Blocks\Byline\Byline_Block;

/**
 * The byline and avatar blocks register on classic themes too, out of the inserter there.
 *
 * @group byline-block
 */
class Test_Byline_Blocks_On_Every_Theme extends \WP_UnitTestCase {

	/**
	 * Blocks that were registered before each test, to restore afterwards.
	 *
	 * @var string[]
	 */
	private $registered_before = [];

	/**
	 * Remember which blocks are registered.
	 */
	public function set_up(): void {
		parent::set_up();
		$registry                = \WP_Block_Type_Registry::get_instance();
		$this->registered_before = array_values( array_filter( Blocks::BLOCK_THEME_INSERTER_BLOCKS, [ $registry, 'is_registered' ] ) );
	}

	/**
	 * Restore the classic test theme and the blocks' registration.
	 */
	public function tear_down(): void {
		switch_theme( WP_DEFAULT_THEME );
		$registry = \WP_Block_Type_Registry::get_instance();
		foreach ( Blocks::BLOCK_THEME_INSERTER_BLOCKS as $name ) {
			if ( $registry->is_registered( $name ) ) {
				unregister_block_type( $name );
			}
		}
		if ( in_array( 'newspack/avatar', $this->registered_before, true ) ) {
			Avatar_Block::register_block();
		}
		if ( in_array( 'newspack/byline', $this->registered_before, true ) ) {
			Byline_Block::register_block();
		}
		wp_dequeue_style( 'newspack-blocks-frontend' );
		parent::tear_down();
	}

	/**
	 * Unregister both blocks and register them again under the current theme.
	 */
	private function reregister_blocks(): void {
		$registry = \WP_Block_Type_Registry::get_instance();
		foreach ( Blocks::BLOCK_THEME_INSERTER_BLOCKS as $name ) {
			if ( $registry->is_registered( $name ) ) {
				unregister_block_type( $name );
			}
		}
		Avatar_Block::register_block();
		Byline_Block::register_block();
	}

	/**
	 * On a classic theme, the plugin registers both blocks at boot, hidden from the inserter.
	 *
	 * Runs in its own process so the registry reflects the plugin's boot, not
	 * other tests that register these blocks by hand.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_blocks_register_on_classic_theme_without_inserter() {
		$this->assertFalse( wp_is_block_theme() );
		$registry = \WP_Block_Type_Registry::get_instance();
		foreach ( [ 'newspack/avatar', 'newspack/byline' ] as $name ) {
			$block_type = $registry->get_registered( $name );
			$this->assertNotNull( $block_type, "$name is registered on a classic theme." );
			$this->assertFalse( $block_type->supports['inserter'] ?? true, "$name is kept out of the inserter on a classic theme." );
		}
	}

	/**
	 * Hiding the blocks from the inserter keeps their other supports.
	 */
	public function test_classic_theme_keeps_other_supports() {
		$this->assertFalse( wp_is_block_theme() );
		$this->reregister_blocks();
		$supports = \WP_Block_Type_Registry::get_instance()->get_registered( 'newspack/byline' )->supports;
		$this->assertFalse( $supports['inserter'] );
		$this->assertTrue( $supports['typography']['fontSize'] );
	}

	/**
	 * On a block theme, both blocks stay in the inserter.
	 */
	public function test_blocks_stay_in_inserter_on_block_theme() {
		switch_theme( 'twentytwentyfour' );
		if ( ! wp_is_block_theme() ) {
			$this->markTestSkipped( 'No block theme available.' );
		}
		$this->reregister_blocks();
		$registry = \WP_Block_Type_Registry::get_instance();
		foreach ( [ 'newspack/avatar', 'newspack/byline' ] as $name ) {
			$this->assertNotFalse( $registry->get_registered( $name )->supports['inserter'] ?? true, "$name is in the inserter on a block theme." );
		}
	}

	/**
	 * Block names whose render loads the blocks' stylesheet.
	 *
	 * @return array<string, string[]>
	 */
	public function blocks_provider(): array {
		return [
			'byline' => [ 'newspack/byline' ],
			'avatar' => [ 'newspack/avatar' ],
		];
	}

	/**
	 * Rendering a block loads the blocks' stylesheet, wherever the block sits.
	 *
	 * @dataProvider blocks_provider
	 *
	 * @param string $block_name Block name.
	 */
	public function test_rendering_block_enqueues_frontend_style( string $block_name ) {
		$this->reregister_blocks();
		wp_dequeue_style( 'newspack-blocks-frontend' );
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$post_id   = self::factory()->post->create( [ 'post_author' => $author_id ] );

		$block = new \WP_Block(
			[
				'blockName'    => $block_name,
				'attrs'        => [],
				'innerBlocks'  => [],
				'innerHTML'    => '',
				'innerContent' => [],
			],
			[ 'postId' => $post_id ]
		);
		$block->render();
		$this->assertTrue( wp_style_is( 'newspack-blocks-frontend', 'enqueued' ) );
	}
}
