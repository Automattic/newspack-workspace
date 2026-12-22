<?php
/**
 * Tests for the Light and Dark Switch block.
 *
 * @package Newspack\Tests
 * @covers \Newspack\Blocks\Color_Scheme_Switch\Color_Scheme_Switch_Block
 */

use Newspack\Blocks\Color_Scheme_Switch\Color_Scheme_Switch_Block;
use Newspack\Dark_Mode;
use Newspack\Newspack_UI_Theme_Style;
use Newspack\Site_Logos;

require_once dirname( __DIR__ ) . '/mocks/dark-mode-theme-mock.php';

/**
 * Test class for the Light and Dark Switch block.
 *
 * @group dark-mode
 */
class Newspack_Test_Color_Scheme_Switch_Block extends WP_UnitTestCase {

	const BLOCK_NAME = 'newspack/color-scheme-switch';

	/**
	 * Setup.
	 */
	public function set_up(): void {
		parent::set_up();
		require_once NEWSPACK_ABSPATH . 'src/blocks/color-scheme-switch/class-color-scheme-switch-block.php';
		add_theme_support( Dark_Mode::THEME_SUPPORT );
		add_theme_support( Newspack_UI_Theme_Style::THEME_SUPPORT );
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		remove_theme_support( Dark_Mode::THEME_SUPPORT );
		remove_theme_support( Newspack_UI_Theme_Style::THEME_SUPPORT );
		remove_all_filters( 'newspack_dark_mode_enabled' );
		if ( $this->is_registered() ) {
			unregister_block_type( self::BLOCK_NAME );
		}
		parent::tear_down();
	}

	/**
	 * Whether the block is registered.
	 *
	 * @return bool
	 */
	private function is_registered(): bool {
		return WP_Block_Type_Registry::get_instance()->is_registered( self::BLOCK_NAME );
	}

	/**
	 * The block is registered only for a theme that has a dark mode.
	 */
	public function test_registration_needs_theme_support(): void {
		remove_theme_support( Dark_Mode::THEME_SUPPORT );
		Color_Scheme_Switch_Block::register_block();
		$this->assertFalse( $this->is_registered() );

		add_theme_support( Dark_Mode::THEME_SUPPORT );
		Color_Scheme_Switch_Block::register_block();
		$this->assertTrue( $this->is_registered() );
	}

	/**
	 * Simple is one button holding both icons and both labels, since the page is cached for every reader.
	 */
	public function test_render_simple(): void {
		Color_Scheme_Switch_Block::register_block();
		$output = do_blocks( '<!-- wp:newspack/color-scheme-switch /-->' );

		$this->assertSame( 1, substr_count( $output, '<button' ) );
		$this->assertStringContainsString( 'newspack-color-scheme-switch__to-light', $output );
		$this->assertStringContainsString( 'Switch to light mode', $output );
		$this->assertStringContainsString( 'Switch to dark mode', $output );
		$this->assertSame( 2, substr_count( $output, '<svg' ) );
		$this->assertStringNotContainsString( 'role="switch"', $output );
		$this->assertStringNotContainsString( 'type="radio"', $output );
	}

	/**
	 * Toggle is a labeled switch, off until the script reads the scheme.
	 */
	public function test_render_toggle(): void {
		Color_Scheme_Switch_Block::register_block();
		$output = do_blocks( '<!-- wp:newspack/color-scheme-switch {"className":"is-style-toggle"} /-->' );

		$this->assertStringContainsString( 'newspack-color-scheme-switch__toggle--capsule', $output );
		$this->assertStringContainsString( '<input type="checkbox" role="switch" class="newspack-color-scheme-switch__input" autocomplete="off">', $output );
		$this->assertSame( 1, substr_count( $output, '<label' ) );
		$this->assertStringContainsString( '>Dark mode</span>', $output );
		$this->assertStringNotContainsString( 'aria-label', $output );
		$this->assertStringNotContainsString( 'aria-checked', $output );
		$this->assertStringNotContainsString( '<button', $output );
	}

	/**
	 * Day and night is a switch named only for screen readers, with the sun as a mask and the moon as an icon.
	 */
	public function test_render_day_night(): void {
		Color_Scheme_Switch_Block::register_block();
		$output = do_blocks( '<!-- wp:newspack/color-scheme-switch {"className":"is-style-day-night"} /-->' );

		$this->assertStringContainsString( 'newspack-color-scheme-switch__toggle--day-night', $output );
		$this->assertStringContainsString( '<input type="checkbox" role="switch" class="newspack-color-scheme-switch__input" autocomplete="off" aria-label="Dark mode">', $output );
		$this->assertStringNotContainsString( '<button', $output );
		$this->assertStringNotContainsString( '>Dark mode<', $output );
		$this->assertStringContainsString( '--newspack-color-scheme-switch-sun: url(&quot;data:image/svg+xml,', $output );
		$this->assertSame( 1, substr_count( $output, '<svg' ) );
		$this->assertStringContainsString( 'newspack-ui__svg-icon--moon', $output );
	}

	/**
	 * An unknown style falls back to Simple.
	 */
	public function test_render_unknown_style_as_simple(): void {
		Color_Scheme_Switch_Block::register_block();
		$output = do_blocks( '<!-- wp:newspack/color-scheme-switch {"className":"is-style-unknown"} /-->' );

		$this->assertStringContainsString( 'newspack-color-scheme-switch__button', $output );
		$this->assertStringNotContainsString( 'role="switch"', $output );
		$this->assertStringNotContainsString( 'type="radio"', $output );
	}

	/**
	 * Nothing to switch when dark mode is off or a brand opted out.
	 */
	public function test_renders_nothing_when_off(): void {
		Color_Scheme_Switch_Block::register_block();
		add_filter( 'newspack_dark_mode_enabled', '__return_false' );
		$this->assertSame( '', do_blocks( '<!-- wp:newspack/color-scheme-switch /-->' ) );
	}

	/**
	 * A feed or an email has no stylesheet or script, so the switch would do nothing there.
	 */
	public function test_no_switch_in_feeds_and_emails(): void {
		Color_Scheme_Switch_Block::register_block();
		$block = '<!-- wp:newspack/color-scheme-switch /-->';

		Site_Logos::start_email_render();
		$email = do_blocks( $block );
		Site_Logos::end_email_render();
		$this->assertSame( '', $email );
		$this->assertNotSame( '', do_blocks( $block ) );

		$this->go_to( get_feed_link() );
		$this->assertSame( '', do_blocks( $block ) );
	}
}
