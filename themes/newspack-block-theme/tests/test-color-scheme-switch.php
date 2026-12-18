<?php
/**
 * Light and Dark Switch availability tests.
 *
 * @package Newspack_Block_Theme
 */

use Newspack_Block_Theme\Color_Scheme_Switch;

/**
 * Tests that footer patterns only place the switch when its block exists.
 */
class Test_Color_Scheme_Switch extends WP_UnitTestCase {
	/**
	 * Registers a stand-in block when the plugin's is absent.
	 */
	public function set_up() {
		parent::set_up();
		if ( ! WP_Block_Type_Registry::get_instance()->is_registered( Color_Scheme_Switch::BLOCK ) ) {
			register_block_type( Color_Scheme_Switch::BLOCK );
		}
	}

	/**
	 * Removes the stand-in block.
	 */
	public function tear_down() {
		if ( WP_Block_Type_Registry::get_instance()->is_registered( Color_Scheme_Switch::BLOCK ) ) {
			unregister_block_type( Color_Scheme_Switch::BLOCK );
		}
		parent::tear_down();
	}

	/**
	 * Footer patterns carry the switch only while the block is registered.
	 */
	public function test_footer_pattern_follows_block_registration() {
		$file = get_template_directory() . '/patterns/footer/footer-desktop-style-1.php';

		$this->assertTrue( Color_Scheme_Switch::is_available() );
		$this->assertStringContainsString( 'wp:newspack/color-scheme-switch', $this->render_pattern( $file ) );

		unregister_block_type( Color_Scheme_Switch::BLOCK );

		$this->assertFalse( Color_Scheme_Switch::is_available() );
		$this->assertStringNotContainsString( 'wp:newspack/color-scheme-switch', $this->render_pattern( $file ) );
	}

	/**
	 * Output of a pattern file.
	 *
	 * @param string $file Pattern path.
	 * @return string
	 */
	private function render_pattern( string $file ): string {
		ob_start();
		include $file;
		return (string) ob_get_clean();
	}
}
