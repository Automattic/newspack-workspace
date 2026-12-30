<?php
/**
 * Cart, checkout and order page tests.
 *
 * @package Newspack_Block_Theme
 */

use Newspack_Block_Theme\Checkout;
use Newspack_Block_Theme\Shop;

/**
 * Tests the templates of the cart, checkout and order pages and what is changed in
 * WooCommerce's blocks on them.
 */
class Test_Checkout extends WP_UnitTestCase {
	/**
	 * Loads the WooCommerce mocks.
	 */
	public function set_up() {
		parent::set_up();
		require_once __DIR__ . '/mocks/wc-checkout.php';
		require_once __DIR__ . '/mocks/class-modal-checkout.php';
	}

	/**
	 * Resets the mocks and the stylesheet.
	 */
	public function tear_down() {
		unset( $GLOBALS['newspack_block_theme_wc_conditionals'] );
		\Newspack_Blocks\Modal_Checkout::$is_modal = false;
		wp_dequeue_style( Shop::STYLE_HANDLE );
		parent::tear_down();
	}

	/**
	 * Markup of one of the theme's templates.
	 *
	 * @param string $name Template name.
	 * @return string
	 */
	private function get_template( $name ) {
		return file_get_contents( dirname( __DIR__ ) . '/templates/' . $name . '.html' ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
	}

	/**
	 * Every buying page has the site's own header and footer, not WooCommerce's
	 * checkout header.
	 *
	 * @dataProvider buying_templates
	 *
	 * @param string $name Template name.
	 */
	public function test_templates_use_the_site_header_and_footer( $name ) {
		$markup = $this->get_template( $name );
		$this->assertStringContainsString( '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->', $markup );
		$this->assertStringContainsString( '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->', $markup );
		$this->assertStringNotContainsString( 'checkout-header', $markup );
		$this->assertStringNotContainsString( 'mini-cart', $markup );
		$this->assertStringNotContainsString( 'customer-account', $markup );
	}

	/**
	 * Data provider for test_templates_use_the_site_header_and_footer.
	 *
	 * @return array[]
	 */
	public function buying_templates() {
		return [ [ 'page-cart' ], [ 'page-checkout' ], [ 'order-confirmation' ] ];
	}

	/**
	 * The cart and checkout templates show the title and the content of their page.
	 */
	public function test_page_templates_have_a_title_and_the_page_content() {
		foreach ( [ 'page-cart', 'page-checkout' ] as $name ) {
			$markup = $this->get_template( $name );
			$this->assertStringContainsString( '<!-- wp:post-title {"level":1} /-->', $markup, $name );
			$this->assertStringContainsString( '<!-- wp:post-content ', $markup, $name );
		}
	}

	/**
	 * The stylesheet loads on the cart and checkout, and stays out of modal checkout.
	 *
	 * @dataProvider styled_requests
	 *
	 * @param string $conditional WooCommerce conditional that is true.
	 * @param bool   $is_modal    Whether the request is for modal checkout.
	 * @param bool   $expected    Whether the stylesheet loads.
	 */
	public function test_styles_load_outside_modal_checkout( $conditional, $is_modal, $expected ) {
		$GLOBALS['newspack_block_theme_wc_conditionals'] = [ $conditional ];
		\Newspack_Blocks\Modal_Checkout::$is_modal       = $is_modal;

		Checkout::enqueue_styles();
		$this->assertSame( $expected, wp_style_is( Shop::STYLE_HANDLE ) );
	}

	/**
	 * Data provider for test_styles_load_outside_modal_checkout.
	 *
	 * @return array[]
	 */
	public function styled_requests() {
		return [
			'cart'           => [ 'is_cart', false, true ],
			'checkout'       => [ 'is_checkout', false, true ],
			'modal checkout' => [ 'is_checkout', true, false ],
			'account'        => [ 'is_account_page', false, false ],
			'any other page' => [ '', false, false ],
		];
	}

	/**
	 * The order page gets a title when WooCommerce prints none, and only then.
	 */
	public function test_order_page_always_has_one_title() {
		$this->assertSame(
			'<div class="status"><h1>Order received</h1><p>Thank you.</p></div>',
			Checkout::add_order_title( '<div class="status"><p>Thank you.</p></div>' )
		);

		$failed = '<div class="status"><h1>Order failed</h1><p>Please try again.</p></div>';
		$this->assertSame( $failed, Checkout::add_order_title( $failed ) );
		$this->assertSame( '', Checkout::add_order_title( '' ) );
	}

	/**
	 * Links that stand on their own become buttons, and one inside a sentence stays a link.
	 */
	public function test_only_standalone_links_become_buttons() {
		foreach ( [ '<p class="wc-block-order-confirmation-status__actions">', '<td class="download-file">' ] as $parent ) {
			$this->assertStringContainsString( 'class="button wp-element-button"', Checkout::style_buttons( $parent . '<a href="#" class="button">Go</a>' ), $parent );
		}

		$sentence = '<p class="wc-block-order-confirmation-status__actions"></p><p>Have an account? <a href="#" class="button">Log in here</a>.</p>';
		$this->assertSame( $sentence, Checkout::style_buttons( $sentence ) );
	}

	/**
	 * Each cell of the downloads carries the name of its column.
	 */
	public function test_download_cells_are_named() {
		$output = Checkout::label_download_cells( '<table><tr><td class="download-remaining">3</td><td class="other">x</td></tr></table>' );
		$this->assertStringContainsString( 'data-title="Downloads remaining"', $output );
		$this->assertSame( 1, substr_count( $output, 'data-title' ) );
	}

	/**
	 * The shipping method can go under its price where an order is paid for, and nowhere
	 * else, modal checkout included.
	 */
	public function test_shipping_method_breaks_only_on_the_pay_page() {
		$method = '&nbsp;<small class="shipped_via">via Standard delivery</small>';
		$this->assertSame( $method, Checkout::break_before_shipping_method( $method ) );

		$GLOBALS['newspack_block_theme_wc_conditionals'] = [ 'is_checkout_pay_page' ];
		$this->assertSame( ' <small class="shipped_via">via Standard delivery</small>', Checkout::break_before_shipping_method( $method ) );

		\Newspack_Blocks\Modal_Checkout::$is_modal = true;
		$this->assertSame( $method, Checkout::break_before_shipping_method( $method ) );
	}

	/**
	 * A product with the given picture.
	 *
	 * @param int $image_id Attachment ID, or 0 for none.
	 * @return object
	 */
	private function get_product( $image_id ) {
		return new class( $image_id ) {
			/**
			 * Attachment ID.
			 *
			 * @var int
			 */
			private $image_id;

			/**
			 * Constructor.
			 *
			 * @param int $image_id Attachment ID.
			 */
			public function __construct( $image_id ) {
				$this->image_id = $image_id;
			}

			/**
			 * Attachment ID.
			 *
			 * @return int
			 */
			public function get_image_id() {
				return $this->image_id;
			}

			/**
			 * Picture in the given size.
			 *
			 * @param string $size Image size.
			 * @return string
			 */
			public function get_image( $size ) {
				return '<img src="' . $size . '.jpg">';
			}
		};
	}

	/**
	 * The empty cart shows the publication's name on a product without a picture, and the
	 * whole picture of the others. Lists on other pages are left alone.
	 */
	public function test_pictures_in_the_empty_cart() {
		update_option( 'blogname', 'The Gazette' );
		$placeholder = '<li><img src="https://example.org/wp-content/uploads/woocommerce-placeholder-300x300.webp"/></li>';
		$cropped     = '<li><img src="https://example.org/mug-300x300.jpg"/></li>';
		$this->assertSame( $placeholder, Checkout::replace_grid_picture( $placeholder, null, $this->get_product( 0 ) ) );

		$GLOBALS['newspack_block_theme_wc_conditionals'] = [ 'is_cart' ];
		$nameplate                                       = Checkout::replace_grid_picture( $placeholder, null, $this->get_product( 0 ) );
		$this->assertStringContainsString( 'The Gazette', $nameplate );
		$this->assertStringNotContainsString( '<img', $nameplate );
		$this->assertSame( '<li><img src="medium.jpg"></li>', Checkout::replace_grid_picture( $cropped, null, $this->get_product( 7 ) ) );
		$this->assertSame( $cropped, Checkout::replace_grid_picture( $cropped, null, $this->get_product( 0 ) ) );
	}

	/**
	 * The cart gets a size that isn't cropped. A picture that is gone stays as it was.
	 */
	public function test_cart_pictures_are_whole() {
		$id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );

		$images = Checkout::uncrop_cart_pictures(
			[
				(object) [
					'id'        => $id,
					'thumbnail' => 'cropped.jpg',
				],
				(object) [
					'id'        => 999999,
					'thumbnail' => 'cropped.jpg',
				],
			]
		);

		$this->assertSame( wp_get_attachment_image_src( $id, 'medium' )[0], $images[0]->thumbnail );
		$this->assertSame( 'cropped.jpg', $images[1]->thumbnail );
	}
}
