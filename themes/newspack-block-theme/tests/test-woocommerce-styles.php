<?php
/**
 * WooCommerce stylesheet tests.
 *
 * @package Newspack_Block_Theme
 */

use Newspack_Block_Theme\WooCommerce;

/**
 * Tests which pages get WooCommerce's stylesheets.
 */
class Test_WooCommerce_Styles extends WP_UnitTestCase {
	/**
	 * Stylesheets WooCommerce passes to its filter.
	 */
	const STYLES = [
		'woocommerce-layout'      => [],
		'woocommerce-smallscreen' => [],
		'woocommerce-general'     => [],
	];

	/**
	 * Loads the account page and modal checkout mocks and registers WooCommerce's block theme stylesheet.
	 */
	public function set_up() {
		parent::set_up();
		require_once __DIR__ . '/mocks/wc-account-page.php';
		require_once __DIR__ . '/mocks/class-modal-checkout.php';
		wp_enqueue_style( 'woocommerce-blocktheme', 'https://example.org/woocommerce-blocktheme.css', [], '1' );
	}

	/**
	 * Resets the account page and modal checkout flags and the stylesheet.
	 */
	public function tear_down() {
		unset( $GLOBALS['newspack_block_theme_is_account_page'] );
		\Newspack_Blocks\Modal_Checkout::$is_modal = false;
		wp_dequeue_style( 'woocommerce-blocktheme' );
		wp_deregister_style( 'woocommerce-blocktheme' );
		parent::tear_down();
	}

	/**
	 * Shop and checkout pages keep WooCommerce's general stylesheet.
	 */
	public function test_general_styles_kept_outside_the_account_page() {
		$this->assertSame( self::STYLES, WooCommerce::remove_woocommerce_general_styles( self::STYLES ) );
	}

	/**
	 * The account page loses the general stylesheet and keeps the others.
	 */
	public function test_general_styles_removed_on_the_account_page() {
		$GLOBALS['newspack_block_theme_is_account_page'] = true;

		$this->assertSame(
			[ 'woocommerce-layout', 'woocommerce-smallscreen' ],
			array_keys( WooCommerce::remove_woocommerce_general_styles( self::STYLES ) )
		);
	}

	/**
	 * Shop and checkout pages keep WooCommerce's block theme stylesheet.
	 */
	public function test_blocktheme_styles_kept_outside_the_account_page() {
		WooCommerce::remove_woocommerce_blocktheme_styles();

		$this->assertTrue( wp_style_is( 'woocommerce-blocktheme', 'registered' ) );
		$this->assertTrue( wp_style_is( 'woocommerce-blocktheme', 'enqueued' ) );
	}

	/**
	 * The account page loses the block theme stylesheet.
	 */
	public function test_blocktheme_styles_removed_on_the_account_page() {
		$GLOBALS['newspack_block_theme_is_account_page'] = true;

		WooCommerce::remove_woocommerce_blocktheme_styles();

		$this->assertFalse( wp_style_is( 'woocommerce-blocktheme', 'registered' ) );
		$this->assertFalse( wp_style_is( 'woocommerce-blocktheme', 'enqueued' ) );
	}

	/**
	 * Modal checkout loses the block theme stylesheet, which its design does not expect.
	 */
	public function test_blocktheme_styles_removed_in_modal_checkout() {
		\Newspack_Blocks\Modal_Checkout::$is_modal = true;

		WooCommerce::remove_woocommerce_blocktheme_styles();

		$this->assertFalse( wp_style_is( 'woocommerce-blocktheme', 'registered' ) );
		$this->assertFalse( wp_style_is( 'woocommerce-blocktheme', 'enqueued' ) );
	}
}
