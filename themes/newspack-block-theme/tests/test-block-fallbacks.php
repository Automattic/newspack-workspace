<?php
/**
 * Block stand-in tests.
 *
 * @package Newspack_Block_Theme
 */

use Newspack_Block_Theme\Block_Fallbacks;

/**
 * Tests the stand-ins for plugin blocks used in the theme's markup.
 */
class Test_Block_Fallbacks extends WP_UnitTestCase {
	const AD_SLOT = 'newspack-ads/ad-slot';

	/**
	 * Remove the ad slot block so each test registers it fresh.
	 */
	public function set_up() {
		parent::set_up();
		$this->unregister_ad_slot();
	}

	/**
	 * Restore the stand-in for the other tests.
	 */
	public function tear_down() {
		$this->unregister_ad_slot();
		Block_Fallbacks::register_blocks();
		parent::tear_down();
	}

	/**
	 * Unregister the ad slot block, if registered.
	 */
	private function unregister_ad_slot() {
		if ( WP_Block_Type_Registry::get_instance()->is_registered( self::AD_SLOT ) ) {
			unregister_block_type( self::AD_SLOT );
		}
	}

	/**
	 * The stand-in is registered when Newspack Ads hasn't registered the block.
	 */
	public function test_registers_ad_slot_when_missing() {
		$this->assertSame( [ self::AD_SLOT ], Block_Fallbacks::register_blocks() );
		$this->assertTrue( WP_Block_Type_Registry::get_instance()->is_registered( self::AD_SLOT ) );
		$this->assertTrue( wp_script_is( Block_Fallbacks::SCRIPT_HANDLE, 'registered' ) );
	}

	/**
	 * The stand-in renders nothing, not even a wrapper carrying the slot's spacing.
	 */
	public function test_ad_slot_renders_nothing() {
		Block_Fallbacks::register_blocks();

		$markup = '<!-- wp:newspack-ads/ad-slot {"placement":"global_below_header","style":{"spacing":{"margin":{"bottom":"var:preset|spacing|50","top":"var:preset|spacing|30"}}}} /-->';

		$this->assertSame( '', do_blocks( $markup ) );
	}

	/**
	 * The real block wins when Newspack Ads registers it first.
	 */
	public function test_real_ad_slot_wins() {
		register_block_type(
			self::AD_SLOT,
			[
				'render_callback' => function () {
					return 'real ad slot';
				},
			]
		);

		$this->assertSame( [], Block_Fallbacks::register_blocks() );
		$this->assertSame( 'real ad slot', do_blocks( '<!-- wp:newspack-ads/ad-slot {"placement":"sticky"} /-->' ) );
	}

	/**
	 * The editor gets the stand-in's attributes and supports, so it parses and saves them.
	 */
	public function test_editor_receives_ad_slot_definition() {
		Block_Fallbacks::register_blocks();

		$settings = get_block_editor_server_block_settings();

		$this->assertArrayHasKey( self::AD_SLOT, $settings );
		$this->assertArrayHasKey( 'placement', $settings[ self::AD_SLOT ]['attributes'] );
		$this->assertTrue( $settings[ self::AD_SLOT ]['supports']['spacing']['margin'] );
		$this->assertFalse( $settings[ self::AD_SLOT ]['supports']['inserter'] );
	}

	/**
	 * A later entry can render something in place of the missing block.
	 */
	public function test_fallback_can_render() {
		$filter = function ( $fallbacks ) {
			$fallbacks['newspack-block-theme-test/stand-in'] = [
				'title'  => 'Stand-in',
				'render' => function ( $attributes ) {
					return 'rendered ' . ( $attributes['label'] ?? '' );
				},
			];
			return $fallbacks;
		};
		add_filter( 'newspack_block_theme_block_fallbacks', $filter );

		$registered = Block_Fallbacks::register_blocks();
		$output     = do_blocks( '<!-- wp:newspack-block-theme-test/stand-in {"label":"byline"} /-->' );

		remove_filter( 'newspack_block_theme_block_fallbacks', $filter );
		unregister_block_type( 'newspack-block-theme-test/stand-in' );

		$this->assertContains( 'newspack-block-theme-test/stand-in', $registered );
		$this->assertSame( 'rendered byline', $output );
	}

	/**
	 * Every ad slot in the theme's markup uses only attributes the stand-in keeps, so an
	 * editor save without Newspack Ads can't drop one.
	 */
	public function test_theme_ad_slots_use_kept_attributes() {
		$fallbacks = Block_Fallbacks::get_fallbacks();
		$kept      = array_merge( array_keys( $fallbacks[ self::AD_SLOT ]['attributes'] ), [ 'style', 'className', 'lock', 'metadata' ] );

		$root  = dirname( __DIR__ );
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
		$found = 0;
		foreach ( $files as $file ) {
			$path = $file->getPathname();
			if ( ! preg_match( '#/(parts|templates|patterns)/.+\.(html|php)$#', substr( $path, strlen( $root ) ) ) ) {
				continue;
			}
			$found += $this->assert_ad_slot_attributes( parse_blocks( file_get_contents( $path ) ), $kept, $path ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
		}

		$this->assertGreaterThan( 0, $found );
	}

	/**
	 * Check the ad slots in a list of blocks, at any depth.
	 *
	 * @param array    $blocks Parsed blocks.
	 * @param string[] $kept   Attribute names the stand-in keeps.
	 * @param string   $path   File the blocks came from.
	 * @return int Number of ad slots checked.
	 */
	private function assert_ad_slot_attributes( $blocks, $kept, $path ) {
		$found = 0;
		foreach ( $blocks as $block ) {
			if ( self::AD_SLOT === $block['blockName'] ) {
				++$found;
				$this->assertSame( [], array_diff( array_keys( $block['attrs'] ), $kept ), $path );
			}
			$found += $this->assert_ad_slot_attributes( $block['innerBlocks'], $kept, $path );
		}
		return $found;
	}
}
