<?php
/**
 * Site Logo fallback tests.
 *
 * @package Newspack_Block_Theme
 */

use Newspack_Block_Theme\Site_Logo;

/**
 * Tests the fallback to core's Site Logo block.
 */
class Test_Site_Logo extends WP_UnitTestCase {
	/**
	 * The Newspack block, held while a test unregisters it.
	 *
	 * @var WP_Block_Type|null
	 */
	private $newspack_block;

	/**
	 * Block under test.
	 *
	 * @var array
	 */
	private $block = [
		'blockName' => 'newspack/site-logo',
		'attrs'     => [
			'width'        => 256,
			'align'        => 'center',
			'className'    => 'is-style-rounded',
			'isLink'       => false,
			'linkTarget'   => '_blank',
			'logo'         => 'alt',
			'inDarkMode'   => 'keep',
			'fallbackUrl'  => 'https://example.org/logo.png',
			'fallbackAlt'  => 'Logo',
			'fallbackHref' => 'https://example.org',
		],
	];

	/**
	 * Remember the Newspack block, which a test may unregister.
	 */
	public function set_up() {
		parent::set_up();
		$this->newspack_block = WP_Block_Type_Registry::get_instance()->get_registered( Site_Logo::BLOCK );
	}

	/**
	 * Put the Newspack block back.
	 */
	public function tear_down() {
		$registry = WP_Block_Type_Registry::get_instance();
		if ( $this->newspack_block && ! $registry->is_registered( Site_Logo::BLOCK ) ) {
			$registry->register( $this->newspack_block );
		} elseif ( ! $this->newspack_block && $registry->is_registered( Site_Logo::BLOCK ) ) {
			$registry->unregister( Site_Logo::BLOCK );
		}
		parent::tear_down();
	}

	/**
	 * Make the Newspack block registered or not.
	 *
	 * @param bool $registered Whether it should be registered.
	 */
	private function set_registered( $registered ) {
		$registry = WP_Block_Type_Registry::get_instance();
		if ( $registered && ! $registry->is_registered( Site_Logo::BLOCK ) ) {
			$registry->register( Site_Logo::BLOCK, [] );
		} elseif ( ! $registered && $registry->is_registered( Site_Logo::BLOCK ) ) {
			$registry->unregister( Site_Logo::BLOCK );
		}
	}

	/**
	 * The pattern block name is Newspack's when registered.
	 */
	public function test_block_name_registered() {
		$this->set_registered( true );
		$this->assertSame( 'newspack/site-logo', Site_Logo::block_name() );
	}

	/**
	 * The pattern block name is core's when the Newspack block is missing.
	 */
	public function test_block_name_not_registered() {
		$this->set_registered( false );
		$this->assertSame( 'core/site-logo', Site_Logo::block_name() );
	}

	/**
	 * Saved blocks render unchanged when the Newspack block is registered.
	 */
	public function test_render_unchanged_when_registered() {
		$this->set_registered( true );
		$this->assertSame( $this->block, Site_Logo::render_block_data( $this->block ) );
	}

	/**
	 * Saved blocks become core's, without the Newspack-only attributes, when the block is missing.
	 */
	public function test_render_falls_back_when_not_registered() {
		$this->set_registered( false );
		$result = Site_Logo::render_block_data( $this->block );
		$this->assertSame( 'core/site-logo', $result['blockName'] );
		$this->assertSame(
			[
				'width'      => 256,
				'align'      => 'center',
				'className'  => 'is-style-rounded',
				'isLink'     => false,
				'linkTarget' => '_blank',
			],
			$result['attrs']
		);
	}

	/**
	 * Other blocks are left alone.
	 */
	public function test_other_blocks_unchanged() {
		$this->set_registered( false );
		$block = [
			'blockName' => 'core/paragraph',
			'attrs'     => [ 'logo' => 'x' ],
		];
		$this->assertSame( $block, Site_Logo::render_block_data( $block ) );
	}
}
