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
	 * Loads the conditional and modal checkout mocks and registers WooCommerce's
	 * block theme stylesheet.
	 */
	public function set_up() {
		parent::set_up();
		require_once __DIR__ . '/mocks/wc-conditionals.php';
		require_once __DIR__ . '/mocks/class-modal-checkout.php';
		wp_enqueue_style( 'woocommerce-blocktheme', 'https://example.org/woocommerce-blocktheme.css', [], '1' );
	}

	/**
	 * Resets the flags, the remembered blocks and the stylesheet.
	 */
	public function tear_down() {
		unset( $GLOBALS['newspack_block_theme_wc_conditionals'] );
		\Newspack_Blocks\Modal_Checkout::$is_modal = false;
		if ( class_exists( 'Newspack\WooCommerce_Content_Detector', false ) ) {
			\Newspack\WooCommerce_Content_Detector::$has_content = false;
		}
		$rendered = new ReflectionProperty( WooCommerce::class, 'has_rendered_woocommerce_block' );
		$rendered->setAccessible( true );
		$rendered->setValue( null, false );
		remove_filter( 'render_block', [ WooCommerce::class, 'note_woocommerce_block' ] );
		set_current_screen( 'front' );
		wp_dequeue_style( 'woocommerce-blocktheme' );
		wp_deregister_style( 'woocommerce-blocktheme' );
		parent::tear_down();
	}

	/**
	 * Loads the mock of newspack-plugin's detector, which by default finds nothing.
	 */
	private function load_detector() {
		require_once __DIR__ . '/mocks/class-woocommerce-content-detector.php';
	}

	/**
	 * Asserts that both stylesheets load.
	 */
	private function assert_styles_kept() {
		$this->assertSame( self::STYLES, WooCommerce::remove_woocommerce_general_styles( self::STYLES ) );

		WooCommerce::remove_woocommerce_blocktheme_styles();

		$this->assertTrue( wp_style_is( 'woocommerce-blocktheme', 'registered' ) );
		$this->assertTrue( wp_style_is( 'woocommerce-blocktheme', 'enqueued' ) );
	}

	/**
	 * Asserts that both stylesheets are removed, and the others stay.
	 */
	private function assert_styles_removed() {
		$this->assertSame(
			[ 'woocommerce-layout', 'woocommerce-smallscreen' ],
			array_keys( WooCommerce::remove_woocommerce_general_styles( self::STYLES ) )
		);

		WooCommerce::remove_woocommerce_blocktheme_styles();

		$this->assertFalse( wp_style_is( 'woocommerce-blocktheme', 'registered' ) );
		$this->assertFalse( wp_style_is( 'woocommerce-blocktheme', 'enqueued' ) );
	}

	/**
	 * Without the detector there is no telling, so the styles stay. Declared first,
	 * because the other tests load the detector for the rest of the run.
	 */
	public function test_styles_kept_without_the_detector() {
		if ( class_exists( 'Newspack\WooCommerce_Content_Detector', false ) ) {
			$this->markTestSkipped( 'The detector is already loaded.' );
		}

		$this->assert_styles_kept();
	}

	/**
	 * A page with nothing from WooCommerce on it, such as an article, loses the styles.
	 */
	public function test_styles_removed_without_woocommerce_content() {
		$this->load_detector();

		$this->assert_styles_removed();
	}

	/**
	 * WooCommerce's own pages.
	 *
	 * @return array[]
	 */
	public function data_woocommerce_routes() {
		return [
			'shop, product, taxonomy, product search' => [ 'is_woocommerce' ],
			'cart'                                    => [ 'is_cart' ],
			'checkout, order received, order pay'     => [ 'is_checkout' ],
		];
	}

	/**
	 * WooCommerce's own pages keep the styles, though the detector does not cover them.
	 *
	 * @dataProvider data_woocommerce_routes
	 *
	 * @param string $conditional Conditional that is true.
	 */
	public function test_styles_kept_on_woocommerce_pages( $conditional ) {
		$this->load_detector();
		$GLOBALS['newspack_block_theme_wc_conditionals'] = [ $conditional ];

		$this->assert_styles_kept();
	}

	/**
	 * WooCommerce's store notice shows on every page and is not a block, so while it is
	 * on the styles stay everywhere but the account page.
	 */
	public function test_styles_kept_while_the_store_notice_shows() {
		$this->load_detector();
		$GLOBALS['newspack_block_theme_wc_conditionals'] = [ 'is_store_notice_showing' ];

		$this->assert_styles_kept();
	}

	/**
	 * A page where the detector finds WooCommerce content keeps the styles.
	 */
	public function test_styles_kept_with_detected_woocommerce_content() {
		$this->load_detector();
		\Newspack\WooCommerce_Content_Detector::$has_content = true;

		$this->assert_styles_kept();
	}

	/**
	 * A WooCommerce block the detector cannot find, such as one in a navigation menu,
	 * keeps the styles once it has rendered.
	 */
	public function test_styles_kept_after_a_woocommerce_block_renders() {
		$this->load_detector();
		add_filter( 'render_block', [ WooCommerce::class, 'note_woocommerce_block' ], 10, 2 );

		do_blocks( '<!-- wp:group --><div class="wp-block-group"><!-- wp:woocommerce/mini-cart /--></div><!-- /wp:group -->' );

		$this->assert_styles_kept();
	}

	/**
	 * A WooCommerce block in a synced pattern counts, also when the pattern sits in a
	 * template part.
	 */
	public function test_styles_kept_for_a_synced_pattern_in_a_template_part() {
		$this->load_detector();
		add_filter( 'render_block', [ WooCommerce::class, 'note_woocommerce_block' ], 10, 2 );
		$pattern = self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_content' => '<!-- wp:woocommerce/single-product /-->',
			]
		);
		$part    = self::factory()->post->create(
			[
				'post_type'    => 'wp_template_part',
				'post_name'    => 'test-shop-part',
				'post_content' => '<!-- wp:block {"ref":' . $pattern . '} /-->',
			]
		);
		wp_set_object_terms( $part, get_stylesheet(), 'wp_theme' );

		do_blocks( '<!-- wp:template-part {"slug":"test-shop-part","theme":"' . get_stylesheet() . '"} /-->' );

		$this->assert_styles_kept();
	}

	/**
	 * Other blocks do not count.
	 */
	public function test_styles_removed_after_other_blocks_render() {
		$this->load_detector();
		add_filter( 'render_block', [ WooCommerce::class, 'note_woocommerce_block' ], 10, 2 );

		do_blocks( '<!-- wp:paragraph --><p>Test</p><!-- /wp:paragraph -->' );

		$this->assert_styles_removed();
	}

	/**
	 * The account page loses the styles, although it is full of WooCommerce content.
	 */
	public function test_styles_removed_on_the_account_page() {
		$this->load_detector();
		\Newspack\WooCommerce_Content_Detector::$has_content = true;
		$GLOBALS['newspack_block_theme_wc_conditionals']    = [ 'is_account_page', 'is_woocommerce' ];

		$this->assert_styles_removed();
	}

	/**
	 * Modal checkout loses the block theme stylesheet, which its design does not expect.
	 */
	public function test_blocktheme_styles_removed_in_modal_checkout() {
		$this->load_detector();
		$GLOBALS['newspack_block_theme_wc_conditionals'] = [ 'is_checkout' ];
		\Newspack_Blocks\Modal_Checkout::$is_modal       = true;

		WooCommerce::remove_woocommerce_blocktheme_styles();

		$this->assertFalse( wp_style_is( 'woocommerce-blocktheme', 'registered' ) );
		$this->assertFalse( wp_style_is( 'woocommerce-blocktheme', 'enqueued' ) );
	}

	/**
	 * Editor screens filter the same list, and are left alone.
	 */
	public function test_general_styles_left_alone_in_wp_admin() {
		$this->load_detector();
		set_current_screen( 'post' );

		$this->assertSame( self::STYLES, WooCommerce::remove_woocommerce_general_styles( self::STYLES ) );
	}
}
