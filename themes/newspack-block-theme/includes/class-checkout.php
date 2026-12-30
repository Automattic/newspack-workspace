<?php
/**
 * Newspack Block Theme cart, checkout and order pages.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * What the cart, checkout and order pages need beyond their templates and styles.
 */
final class Checkout {
	/**
	 * Initializer.
	 */
	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		\add_filter( 'render_block_woocommerce/order-confirmation-status', [ __CLASS__, 'add_order_title' ] );
		\add_filter( 'render_block_woocommerce/order-confirmation-status', [ __CLASS__, 'style_buttons' ] );
		\add_filter( 'render_block_woocommerce/order-confirmation-downloads', [ __CLASS__, 'style_buttons' ] );
		\add_filter( 'woocommerce_blocks_product_grid_item_html', [ __CLASS__, 'replace_grid_picture' ], 10, 3 );
		\add_filter( 'woocommerce_order_shipping_to_display_shipped_via', [ __CLASS__, 'break_before_shipping_method' ] );
		\add_filter( 'woocommerce_store_api_cart_item_images', [ __CLASS__, 'uncrop_cart_pictures' ] );
		\add_filter( 'woocommerce_cart_item_thumbnail', [ __CLASS__, 'uncrop_shortcode_cart_picture' ], 1, 2 );
		\add_filter( 'hooked_block_types', [ __CLASS__, 'move_account_form' ], 20, 4 );
	}

	/**
	 * The font of the site's headings. WooCommerce's order summary has a title that isn't
	 * a heading element, so the site's heading styles don't reach it.
	 *
	 * @return string CSS, or nothing when headings use the font of the text.
	 */
	public static function get_heading_font_css() {
		$font = \wp_get_global_styles( [ 'elements', 'heading', 'typography', 'fontFamily' ] );
		return is_string( $font ) && '' !== $font ? ':root{--newspack-block-theme-heading-font-family:' . \wp_strip_all_tags( $font ) . '}' : '';
	}

	/**
	 * Give the order page a title when WooCommerce leaves it out: while it waits for a
	 * guest to confirm their email address, and when the address has no order in it.
	 *
	 * @param string $block_content Block markup.
	 * @return string
	 */
	public static function add_order_title( $block_content ) {
		$start = strpos( $block_content, '<p' );
		if ( false === $start || str_contains( $block_content, '<h1' ) ) {
			return $block_content;
		}

		$title = \WC()->query->get_endpoint_title( 'order-received' );
		return $title ? substr_replace( $block_content, '<h1>' . \esc_html( $title ) . '</h1>', $start, 0 ) : $block_content;
	}

	/**
	 * Turn the links WooCommerce means as buttons into the theme's buttons. A link inside
	 * a sentence stays a link.
	 *
	 * @param string $block_content Block markup.
	 * @return string
	 */
	public static function style_buttons( $block_content ) {
		$tags      = new \WP_HTML_Tag_Processor( $block_content );
		$is_button = false;
		while ( $tags->next_tag() ) {
			if ( in_array( $tags->get_tag(), [ 'P', 'TD' ], true ) ) {
				$is_button = $tags->has_class( 'wc-block-order-confirmation-status__actions' ) || $tags->has_class( 'download-file' );
			} elseif ( $is_button && 'A' === $tags->get_tag() && $tags->has_class( 'button' ) ) {
				$tags->add_class( 'wp-element-button' );
			}
		}
		return $tags->get_updated_html();
	}

	/**
	 * Let the shipping method go under its price where an order is paid for. WooCommerce
	 * ties them together with a space that doesn't break.
	 *
	 * @param string $method Shipping method markup.
	 * @return string
	 */
	public static function break_before_shipping_method( $method ) {
		return \is_checkout_pay_page() && ! WooCommerce::is_modal_checkout() ? (string) preg_replace( '/^(?:&nbsp;|\s)+/', ' ', $method ) : $method;
	}

	/**
	 * Put WooCommerce's form to create an account after the order. WooCommerce adds it next
	 * to the summary, which in the theme's template is a narrow column.
	 *
	 * @param string[]                          $block_types Blocks to add.
	 * @param string                            $position    Where they go, relative to the anchor.
	 * @param string                            $anchor      Anchor block.
	 * @param \WP_Block_Template|\WP_Post|array $context     Template, or whatever else the anchor is in.
	 * @return string[]
	 */
	public static function move_account_form( $block_types, $position, $anchor, $context ) {
		$form = 'woocommerce/order-confirmation-create-account';
		if ( 'after' !== $position || ! $context instanceof \WP_Block_Template || ! str_contains( $context->content, 'newspack-order__details' ) || ! str_contains( $context->content, '<!-- wp:woocommerce/order-confirmation-totals-wrapper' ) ) {
			return $block_types;
		}

		if ( 'woocommerce/order-confirmation-summary' === $anchor ) {
			return array_values( array_diff( $block_types, [ $form ] ) );
		}
		if ( 'woocommerce/order-confirmation-totals-wrapper' === $anchor && 'yes' === \get_option( 'woocommerce_enable_delayed_account_creation' ) && ! str_contains( $context->content, "<!-- wp:$form" ) ) {
			$block_types[] = $form;
		}
		return $block_types;
	}

	/**
	 * Show products in the empty cart as the shop does: the whole picture, or the
	 * publication's name on a product without one. A placeholder the publisher chose is kept.
	 *
	 * @param string      $html    Product markup.
	 * @param object      $data    Parts of the markup.
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	public static function replace_grid_picture( $html, $data, $product ) {
		if ( ! \is_cart() ) {
			return $html;
		}

		$has_picture = (bool) $product->get_image_id();
		if ( ! preg_match( '/<img\b[^>]*>/', $html, $image ) || ( ! $has_picture && ! Shop::is_placeholder( $image[0] ) ) ) {
			return $html;
		}

		return str_replace( $image[0], $has_picture ? $product->get_image( 'medium' ) : Shop::get_nameplate(), $html );
	}

	/**
	 * Give the cart and the order summary the whole picture of a product. WooCommerce
	 * sends them the size it crops for lists.
	 *
	 * @param object[] $images Pictures of a product in the cart.
	 * @return object[]
	 */
	public static function uncrop_cart_pictures( $images ) {
		if ( ! is_array( $images ) ) {
			return $images;
		}

		foreach ( $images as $image ) {
			$picture = empty( $image->id ) ? false : \wp_get_attachment_image_src( $image->id, 'medium' );
			if ( $picture ) {
				$image->thumbnail        = $picture[0];
				$image->thumbnail_srcset = (string) \wp_get_attachment_image_srcset( $image->id, 'medium' );
				$image->thumbnail_sizes  = (string) \wp_get_attachment_image_sizes( $image->id, 'medium' );
			}
		}
		return $images;
	}

	/**
	 * Show the whole picture of a product in a cart page that still has the shortcode.
	 *
	 * @param string $picture   Picture markup.
	 * @param array  $cart_item Product in the cart.
	 * @return string
	 */
	public static function uncrop_shortcode_cart_picture( $picture, $cart_item ) {
		return \is_cart() ? $cart_item['data']->get_image( 'medium' ) : $picture;
	}
}

Checkout::init();
