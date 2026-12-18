<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class ContentLoopV2Test
 *
 * @package Newspack_Content_Blocks
 */

use Newspack_Content_Blocks\Content_Loop;

/**
 * Content Loop v2 tests. Tests that need the flag on define it, so they run in
 * their own process.
 */
class ContentLoopV2Test extends WP_UnitTestCase_Blocks { // phpcs:ignore

	/**
	 * Saved markup of a parent holding an item holding a Post Title block.
	 *
	 * @param string $item_inner Inner markup of the item template.
	 * @param array  $attrs      Parent attributes.
	 * @return string
	 */
	private static function loop_markup( $item_inner = '<!-- wp:post-title /-->', $attrs = [] ) {
		$attrs_json = $attrs ? ' ' . wp_json_encode( $attrs ) : '';
		return '<!-- wp:newspack-blocks/content-loop' . $attrs_json . ' --><div class="wp-block-newspack-blocks-content-loop">'
			. '<!-- wp:newspack-blocks/content-loop-item --><div class="wp-block-newspack-blocks-content-loop-item">'
			. $item_inner
			. '</div><!-- /wp:newspack-blocks/content-loop-item -->'
			. '</div><!-- /wp:newspack-blocks/content-loop -->';
	}

	/**
	 * Without the constant, v2 is off.
	 */
	public function test_is_enabled_false_without_constant() {
		$this->assertFalse( defined( 'NEWSPACK_CONTENT_LOOP_V2' ) );
		$this->assertFalse( Content_Loop::is_enabled() );
	}

	/**
	 * With the flag off both blocks stay registered, so saved content keeps a render
	 * callback, but the inserter does not offer them.
	 */
	public function test_blocks_registered_and_hidden_when_flag_off() {
		$registry = WP_Block_Type_Registry::get_instance();
		foreach ( [ Content_Loop::PARENT_BLOCK, Content_Loop::ITEM_BLOCK ] as $name ) {
			$block_type = $registry->get_registered( $name );
			$this->assertNotNull( $block_type, "$name is registered." );
			$this->assertFalse( $block_type->supports['inserter'], "$name is hidden from the inserter." );
			$this->assertTrue( $block_type->skip_inner_blocks, "$name renders its own inner blocks." );
		}
	}

	/**
	 * With the flag off a saved v2 block prints nothing: no layout markup and no
	 * post block rendered against the page itself.
	 */
	public function test_blocks_render_nothing_when_flag_off() {
		$page_id         = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'The page title',
			]
		);
		$GLOBALS['post'] = get_post( $page_id );
		setup_postdata( $GLOBALS['post'] );

		$output = do_blocks( self::loop_markup( '<!-- wp:group --><div class="wp-block-group"><!-- wp:post-title /--></div><!-- /wp:group -->' ) );

		$this->assertSame( '', trim( $output ) );
		$this->assertStringNotContainsString( 'The page title', $output );
		wp_reset_postdata();
	}

	/**
	 * With the flag on both blocks are offered in the inserter.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_blocks_insertable_when_flag_on() {
		define( 'NEWSPACK_CONTENT_LOOP_V2', true ); // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing
		unregister_block_type( Content_Loop::PARENT_BLOCK );
		unregister_block_type( Content_Loop::ITEM_BLOCK );
		Content_Loop::register_blocks();

		$registry = WP_Block_Type_Registry::get_instance();
		foreach ( [ Content_Loop::PARENT_BLOCK, Content_Loop::ITEM_BLOCK ] as $name ) {
			$block_type = $registry->get_registered( $name );
			$this->assertNotNull( $block_type, "$name is registered." );
			$this->assertNotFalse( $block_type->supports['inserter'] ?? true, "$name is offered in the inserter." );
		}
	}
}
