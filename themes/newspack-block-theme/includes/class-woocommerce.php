<?php
/**
 * Newspack Block Theme WooCommerce integration.
 *
 * @link https://woocommerce.com/
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce integration class.
 * Handles all WooCommerce-specific functionality and theme support.
 */
final class WooCommerce {
	/**
	 * Template part slug of WooCommerce's simplified checkout header.
	 */
	const CHECKOUT_HEADER_SLUG = 'checkout-header';

	/**
	 * Handle of the stylesheet every WooCommerce block needs. The handles of its two parts
	 * add the name of the part.
	 */
	const STYLE_HANDLE = 'newspack-block-theme-woocommerce';

	/**
	 * Blocks each part has styles for, by the start of their name. The blocks inside them
	 * need no entry of their own. A list of products counts by its template, which is empty
	 * when there is nothing to list, as in the cart of a shop without cross-sells. The
	 * mini-cart can be on every page, so what it needs is in the shared stylesheet.
	 */
	const STYLE_PARTS = [
		'shop'     => '#^woocommerce/(breadcrumbs|product-(template|filter|details|review|specifications)|add-to-cart-with-options)#',
		'checkout' => '#^woocommerce/(cart$|checkout$|classic-shortcode$|order-confirmation-)#',
	];

	/**
	 * Whether a WooCommerce block has rendered on this request.
	 *
	 * @var bool
	 */
	private static $has_rendered_woocommerce_block = false;

	/**
	 * Parts of the theme's styles that the blocks rendered so far need, as keys.
	 *
	 * @var true[]
	 */
	private static $style_parts = [];

	/**
	 * Initializer.
	 */
	public static function init() {
		// Only initialize if WooCommerce is active.
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		// This theme doesn't have a traditional sidebar.
		\remove_action( 'woocommerce_sidebar', 'woocommerce_get_sidebar', 10 );

		// Register theme features.
		\add_action( 'after_setup_theme', [ __CLASS__, 'theme_support' ] );
		\add_action( 'after_setup_theme', [ __CLASS__, 'add_editor_styles' ] );
		\add_filter( 'hooked_block_types', [ __CLASS__, 'remove_wc_hooked_blocks' ], 10, 4 );
		\add_filter( 'get_block_templates', [ __CLASS__, 'move_checkout_header_out_of_header_area' ], 20, 3 );
		\add_filter( 'get_block_template', [ __CLASS__, 'move_checkout_header_to_general_area' ], 20, 3 );

		// Load WooCommerce styles, and the theme's own, only where needed.
		\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_styles' ], 20 );
		\add_filter( 'render_block', [ __CLASS__, 'note_woocommerce_block' ], 10, 2 );
		\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'remove_woocommerce_blocktheme_styles' ], 100 );
		\add_filter( 'woocommerce_enqueue_styles', [ __CLASS__, 'remove_woocommerce_general_styles' ] );
	}

	/**
	 * Add WooCommerce theme support.
	 *
	 * @since Newspack Block Theme 1.0
	 *
	 * @return void
	 */
	public static function theme_support() {
		\add_theme_support(
			'woocommerce',
			[
				'thumbnail_image_width' => 300,
				'single_image_width'    => 1296,
				'product_grid'          => [
					'default_columns' => 3,
					'default_rows'    => 4,
				],
			]
		);
		\add_theme_support( 'wc-product-gallery-zoom' );
		\add_theme_support( 'wc-product-gallery-lightbox' );
		\add_theme_support( 'wc-product-gallery-slider' );
	}

	/**
	 * Whether a template part is WooCommerce's Checkout Header, as WooCommerce provides it
	 * or as saved after editing it in the Site Editor.
	 *
	 * @param mixed $template Template part.
	 * @return bool
	 */
	public static function is_checkout_header( $template ) {
		if ( ! $template instanceof \WP_Block_Template || self::CHECKOUT_HEADER_SLUG !== $template->slug ) {
			return false;
		}
		if ( 'woocommerce/woocommerce' === $template->theme || 'woocommerce' === $template->plugin ) {
			return true;
		}
		return \get_stylesheet() === $template->theme && 'plugin' === $template->origin;
	}

	/**
	 * Keeps WooCommerce's Checkout Header out of the Header area, so the Site Editor lists
	 * it under General and never offers it as a replacement for the theme's Header. Its
	 * area changes rather than the part going away: WooCommerce's Checkout page template
	 * still loads it. The first save in the Site Editor then stores the General area.
	 *
	 * Only Header queries need it dropped: WooCommerce's own filter and the area query
	 * already leave it out of General ones.
	 *
	 * @param \WP_Block_Template[] $templates     Templates.
	 * @param array                $query         Query arguments.
	 * @param string               $template_type wp_template or wp_template_part.
	 * @return \WP_Block_Template[]
	 */
	public static function move_checkout_header_out_of_header_area( $templates, $query, $template_type ) {
		if ( 'wp_template_part' !== $template_type || ! is_array( $templates ) ) {
			return $templates;
		}

		$kept = [];
		foreach ( $templates as $template ) {
			if ( self::is_checkout_header( $template ) ) {
				if ( 'header' === ( $query['area'] ?? '' ) ) {
					continue;
				}
				$template->area = \WP_TEMPLATE_PART_AREA_UNCATEGORIZED;
			}
			$kept[] = $template;
		}
		return $kept;
	}

	/**
	 * Lists WooCommerce's Checkout Header under General when it is fetched on its own,
	 * matching move_checkout_header_out_of_header_area().
	 *
	 * @param \WP_Block_Template|null $template      Template.
	 * @param string                  $id            Template ID.
	 * @param string                  $template_type wp_template or wp_template_part.
	 * @return \WP_Block_Template|null
	 */
	public static function move_checkout_header_to_general_area( $template, $id, $template_type ) {
		if ( 'wp_template_part' === $template_type && self::is_checkout_header( $template ) ) {
			$template->area = \WP_TEMPLATE_PART_AREA_UNCATEGORIZED;
		}
		return $template;
	}

	/**
	 * Remembers that a WooCommerce block has rendered, and loads the theme's styles for
	 * it. A block theme renders its template before `wp_head`, so this finds blocks the
	 * detector cannot, such as those in a navigation menu, by the time stylesheets are
	 * decided. Overlay prompts render in the footer, too late to count.
	 *
	 * @param string $block_content Rendered block.
	 * @param array  $block         Parsed block.
	 * @return string The rendered block, unchanged.
	 */
	public static function note_woocommerce_block( $block_content, $block ) {
		$name = (string) ( $block['blockName'] ?? '' );
		if ( str_starts_with( $name, 'woocommerce/' ) ) {
			self::$has_rendered_woocommerce_block = true;
			if ( '' !== trim( $block_content ) ) {
				self::$style_parts += array_map( '__return_true', array_filter( self::STYLE_PARTS, fn( $blocks ) => preg_match( $blocks, $name ) ) );
			}
			if ( \did_action( 'wp_enqueue_scripts' ) ) {
				self::enqueue_styles();
			}
		}

		return $block_content;
	}

	/**
	 * Load the theme's WooCommerce styles in the editor canvas.
	 */
	public static function add_editor_styles() {
		\add_editor_style( [ 'dist/woocommerce.css', 'dist/woocommerce-shop.css', 'dist/woocommerce-checkout.css' ] );
	}

	/**
	 * Load the theme's WooCommerce styles where WooCommerce shows something, after its own
	 * stylesheets, which some rules only win over by coming last. WooCommerce's pages can
	 * show classic markup without a block in it, such as the page to pay for an order. The
	 * account page and modal checkout have a design of their own.
	 */
	public static function enqueue_styles() {
		$parts = self::$style_parts;
		if ( \is_woocommerce() ) {
			$parts['shop'] = true;
		}
		if ( \is_cart() || \is_checkout() ) {
			$parts['checkout'] = true;
		}
		if ( ( ! $parts && ! self::$has_rendered_woocommerce_block ) || \is_account_page() || self::is_modal_checkout() ) {
			return;
		}

		$version = \wp_get_theme( \get_template() )->get( 'Version' );
		\wp_enqueue_style( self::STYLE_HANDLE, \get_parent_theme_file_uri( 'dist/woocommerce.css' ), [ 'newspack_block_theme-style' ], $version );
		foreach ( array_keys( $parts ) as $part ) {
			$handle = self::STYLE_HANDLE . '-' . $part;
			if ( \wp_style_is( $handle ) ) {
				continue;
			}
			\wp_enqueue_style( $handle, \get_parent_theme_file_uri( "dist/woocommerce-$part.css" ), [ self::STYLE_HANDLE ], $version );
			if ( 'checkout' === $part ) {
				\wp_add_inline_style( $handle, Checkout::get_heading_font_css() );
			}
		}
	}

	/**
	 * Whether the request is for modal checkout, which has a design of its own.
	 *
	 * @return bool
	 */
	public static function is_modal_checkout() {
		return method_exists( '\Newspack_Blocks\Modal_Checkout', 'is_modal_checkout' )
			&& \Newspack_Blocks\Modal_Checkout::is_modal_checkout();
	}

	/**
	 * Whether this request goes without WooCommerce's stylesheets: the account page,
	 * where they conflict with the Newspack My Account design, and pages where
	 * WooCommerce renders nothing. Editor screens keep them, and so does any page
	 * when newspack-plugin's detector is missing.
	 *
	 * @return bool
	 */
	private static function should_remove_woocommerce_styles() {
		if ( \is_admin() ) {
			return false;
		}

		if ( \is_account_page() ) {
			return true;
		}

		if ( \is_woocommerce() || \is_cart() || \is_checkout() || self::$has_rendered_woocommerce_block || \is_store_notice_showing() ) {
			return false;
		}

		return method_exists( 'Newspack\WooCommerce_Content_Detector', 'current_request_has_woocommerce_content' )
			&& ! \Newspack\WooCommerce_Content_Detector::current_request_has_woocommerce_content();
	}

	/**
	 * Remove WooCommerce block theme styles where they are not needed, and in modal
	 * checkout, whose design they conflict with.
	 *
	 * @since Newspack Block Theme 1.0.22
	 *
	 * @return void
	 */
	public static function remove_woocommerce_blocktheme_styles() {
		if ( ! self::is_modal_checkout() && ! self::should_remove_woocommerce_styles() ) {
			return;
		}

		\wp_dequeue_style( 'woocommerce-blocktheme' );
		\wp_deregister_style( 'woocommerce-blocktheme' );
	}

	/**
	 * Remove WooCommerce general styles where they are not needed. In modal checkout,
	 * newspack-plugin removes this stylesheet itself.
	 *
	 * @since Newspack Block Theme 1.0.22
	 *
	 * @param array $enqueue_styles The styles to enqueue.
	 * @return array The modified styles.
	 */
	public static function remove_woocommerce_general_styles( $enqueue_styles ) {
		if ( self::should_remove_woocommerce_styles() ) {
			unset( $enqueue_styles['woocommerce-general'] );
		}

		return $enqueue_styles;
	}

	/**
	 * Remove WooCommerce blocks from being hooked into navigation blocks.
	 *
	 * Filters the list of hooked block types to remove WooCommerce blocks.
	 *
	 * @since Newspack Block Theme 1.0
	 *
	 * @param array  $hooked_block_types The list of hooked block types.
	 * @param string $position           The relative position of the hooked blocks.
	 * @param string $anchor_block_type  The anchor block type.
	 * @param array  $context            The block context.
	 * @return array Modified list of hooked block types with WooCommerce blocks removed.
	 */
	public static function remove_wc_hooked_blocks( $hooked_block_types, $position, $anchor_block_type, $context ) {
		// Only filter navigation blocks.
		if ( 'core/navigation' !== $anchor_block_type ) {
			return $hooked_block_types;
		}

		// Remove WooCommerce blocks from being hooked.
		$wc_blocks_to_remove = [
			'woocommerce/mini-cart',
			'woocommerce/customer-account',
		];

		foreach ( $wc_blocks_to_remove as $block_type ) {
			$key = array_search( $block_type, $hooked_block_types, true );
			if ( false !== $key ) {
				unset( $hooked_block_types[ $key ] );
			}
		}

		return $hooked_block_types;
	}
}

WooCommerce::init();
