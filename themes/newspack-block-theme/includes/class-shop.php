<?php
/**
 * Newspack Block Theme shop and product pages.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * The parts of the shop and product templates that depend on what the shop sells.
 */
final class Shop {
	/**
	 * Handle of the shop stylesheet.
	 */
	const STYLE_HANDLE = 'newspack-block-theme-woocommerce';

	/**
	 * Templates that only make sense with WooCommerce.
	 */
	const TEMPLATES = [ 'archive-product', 'product-search-results', 'single-product', 'page-cart', 'page-checkout', 'order-confirmation' ];

	/**
	 * Initializer.
	 */
	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			\add_filter( 'get_block_templates', [ __CLASS__, 'hide_shop_templates' ], 10, 3 );
			return;
		}

		// The product template has its own list of these.
		\remove_action( 'woocommerce_after_single_product_summary', 'woocommerce_upsell_display', 15 );

		\add_action( 'after_setup_theme', [ __CLASS__, 'add_editor_styles' ] );
		\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_styles' ], 20 );
		\add_filter( 'render_block_woocommerce/product-collection', [ __CLASS__, 'enqueue_collection_styles' ] );
		\add_filter( 'render_block_woocommerce/product-filters', [ __CLASS__, 'hide_unneeded_tools' ] );
		\add_filter( 'render_block_woocommerce/product-filters', [ __CLASS__, 'count_active_filters' ] );
		\add_filter( 'render_block_core/group', [ __CLASS__, 'hide_unneeded_toolbar' ], 10, 2 );
		\add_filter( 'render_block_core/group', [ __CLASS__, 'pick_empty_message' ], 10, 2 );
		\add_filter( 'render_block_woocommerce/product-filter-taxonomy', [ __CLASS__, 'hide_single_option_filter' ] );
		\add_filter( 'render_block_woocommerce/product-filter-status', [ __CLASS__, 'hide_single_option_filter' ] );
		\add_filter( 'render_block_woocommerce/product-image', [ __CLASS__, 'replace_placeholder' ] );
		\add_filter( 'render_block_woocommerce/product-button', [ __CLASS__, 'add_cart_link' ] );
		\add_filter( 'render_block_core/details', [ __CLASS__, 'prepare_review_form' ], 10, 2 );
		\add_filter( 'render_block_core/accordion-item', [ __CLASS__, 'open_reviews' ], 10, 2 );
		\add_filter( 'render_block_woocommerce/breadcrumbs', [ __CLASS__, 'trim_breadcrumbs' ] );
		\add_filter( 'render_block_core/post-terms', [ __CLASS__, 'hide_repeated_category' ], 10, 2 );
		\add_filter( 'woocommerce_get_breadcrumb', [ __CLASS__, 'add_shop_breadcrumb' ] );
		\add_filter( 'woocommerce_related_products', [ __CLASS__, 'prefer_upsells' ], 20, 2 );
	}

	/**
	 * Leaves the shop templates out of the Site Editor and the template hierarchy while
	 * WooCommerce is inactive. One that was edited stays, so the edit isn't lost from view.
	 *
	 * @param \WP_Block_Template[] $templates     Templates.
	 * @param array                $query         Query arguments.
	 * @param string               $template_type wp_template or wp_template_part.
	 * @return \WP_Block_Template[]
	 */
	public static function hide_shop_templates( $templates, $query, $template_type ) {
		if ( 'wp_template' !== $template_type || ! is_array( $templates ) ) {
			return $templates;
		}

		return array_values(
			array_filter(
				$templates,
				fn( $template ) => 'theme' !== $template->source || ! in_array( $template->slug, self::TEMPLATES, true )
			)
		);
	}

	/**
	 * Load the shop stylesheet in the editor canvas.
	 */
	public static function add_editor_styles() {
		\add_editor_style( 'dist/woocommerce.css' );
	}

	/**
	 * Load the shop stylesheet on shop, product category and product pages.
	 */
	public static function enqueue_styles() {
		if ( \is_woocommerce() ) {
			self::enqueue_stylesheet();
		}
	}

	/**
	 * Load the shop stylesheet wherever a list of products shows, except on the account
	 * page, which goes without WooCommerce's stylesheets too.
	 *
	 * @param string $block_content Block markup.
	 * @return string
	 */
	public static function enqueue_collection_styles( $block_content ) {
		if ( ! \is_account_page() ) {
			self::enqueue_stylesheet();
		}
		return $block_content;
	}

	/**
	 * Enqueue the shop stylesheet.
	 */
	public static function enqueue_stylesheet() {
		\wp_enqueue_style(
			self::STYLE_HANDLE,
			\get_parent_theme_file_uri( 'dist/woocommerce.css' ),
			[ 'newspack_block_theme-style' ],
			\wp_get_theme( \get_template() )->get( 'Version' )
		);
	}

	/**
	 * Whether the reader has narrowed the list of products.
	 *
	 * @return bool
	 */
	public static function is_filtered() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only looks at which parameters the address has.
		return (bool) preg_grep( '/^(min_price|max_price|rating_filter|categories|tags|brands|filter_.+)$/', array_keys( $_GET ) );
	}

	/**
	 * Whether the current list needs filters and sorting. Products that fit on one page can
	 * be taken in at a glance, so the tools only come in once there are more.
	 *
	 * @return bool
	 */
	public static function needs_tools() {
		global $wp_query;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only looks at which parameters the address has.
		return self::is_filtered() || isset( $_GET['orderby'] ) || $wp_query->max_num_pages > 1;
	}

	/**
	 * Leave the filters out of a list that fits on one page.
	 *
	 * @param string $block_content Block markup.
	 * @return string
	 */
	public static function hide_unneeded_tools( $block_content ) {
		return ! \is_woocommerce() || self::needs_tools() ? $block_content : '';
	}

	/**
	 * Say on the button that opens the filters how many are set. On a phone the filters are
	 * out of sight, and nothing else on the page tells the list is filtered.
	 *
	 * @param string $block_content Block markup.
	 * @return string
	 */
	public static function count_active_filters( $block_content ) {
		$block = new \WP_HTML_Tag_Processor( $block_content );
		if ( ! $block->next_tag( [ 'class_name' => 'wc-block-product-filters' ] ) ) {
			return $block_content;
		}

		$context = json_decode( (string) $block->get_attribute( 'data-wp-context' ), true );
		$count   = count( $context['activeFilters'] ?? [] );
		if ( ! $count ) {
			return $block_content;
		}

		return (string) preg_replace(
			'#(wc-block-product-filters__open-overlay.*?<span>[^<]*)(</span>)#s',
			'${1} <span class="newspack-shop__filter-count">(' . \number_format_i18n( $count ) . ')</span>${2}',
			$block_content,
			1
		);
	}

	/**
	 * Leave the product count and the sorting out of a list that fits on one page.
	 *
	 * @param string $block_content Block markup.
	 * @param array  $block         Parsed block.
	 * @return string
	 */
	public static function hide_unneeded_toolbar( $block_content, $block ) {
		return self::has_class( $block, 'newspack-shop__toolbar' ) ? self::hide_unneeded_tools( $block_content ) : $block_content;
	}

	/**
	 * Leave out a filter with a single option, unless the reader picked it.
	 *
	 * @param string $block_content Block markup.
	 * @return string
	 */
	public static function hide_single_option_filter( $block_content ) {
		// WooCommerce's script gets a blank copy of the option in a template element.
		$options = (string) preg_replace( '#<template\b.*?</template>#s', '', $block_content );
		if ( substr_count( $options, 'type="checkbox"' ) !== 1 || preg_match( '/<input\b[^>]*\schecked\b/', $options ) ) {
			return $block_content;
		}
		return '';
	}

	/**
	 * Show the publication's name on a product without a picture, such as a gift
	 * subscription, instead of WooCommerce's placeholder. A placeholder the publisher chose
	 * is kept.
	 *
	 * @param string $block_content Block markup.
	 * @return string
	 */
	public static function replace_placeholder( $block_content ) {
		if ( ! str_contains( $block_content, 'data-image-id="0"' ) || ! preg_match( '/<img\b[^>]*woocommerce-placeholder[^>]*>/', $block_content, $image ) ) {
			return $block_content;
		}
		if ( ! preg_match( '#\bsrc="[^"]*/(?:woocommerce-placeholder|assets/images/placeholder)[^/"]*"#', $image[0] ) ) {
			return $block_content;
		}

		$block_content = str_replace(
			$image[0],
			self::get_nameplate(),
			$block_content
		);

		// Without a picture the link has nothing to say. The product's name links to the same page.
		$link = new \WP_HTML_Tag_Processor( $block_content );
		if ( $link->next_tag( 'a' ) ) {
			$link->set_attribute( 'aria-hidden', 'true' );
			$link->set_attribute( 'tabindex', '-1' );
		}
		return $link->get_updated_html();
	}

	/**
	 * The publication's name, to stand in for a picture.
	 *
	 * @return string
	 */
	public static function get_nameplate() {
		return sprintf( '<span class="newspack-product-nameplate" aria-hidden="true"><span>%s</span></span>', \esc_html( \get_bloginfo( 'name' ) ) );
	}

	/**
	 * Lead readers from a product to the cart once the product is in it. WooCommerce only
	 * changes the button to "1 in cart" there, and a header without a cart has no way on.
	 *
	 * The link uses the state WooCommerce has for the same link in lists of products.
	 *
	 * @param string $block_content Block markup.
	 * @return string
	 */
	public static function add_cart_link( $block_content ) {
		$end = strrpos( $block_content, '</div>' );
		if ( false === $end || ! str_contains( $block_content, 'single_add_to_cart_button' ) || ! str_contains( $block_content, 'data-wp-interactive="woocommerce/product-button"' ) || \wc_get_page_id( 'cart' ) < 1 ) {
			return $block_content;
		}

		// WooCommerce counts the products inside a group, not the group itself.
		$state = str_contains( $block_content, 'product_type_grouped' ) ? 'context.hasPressedButton' : 'state.displayViewCart';
		$link  = sprintf(
			'<div class="newspack-product__cart-link" aria-live="polite" data-wp-context=\'{"displayViewCart":true}\'><a href="%1$s" hidden data-wp-bind--hidden="!%2$s">%3$s</a></div>',
			\esc_url( \wc_get_cart_url() ),
			\esc_attr( $state ),
			\esc_html__( 'View cart', 'newspack-block-theme' )
		);

		return substr_replace( $block_content, $link, $end, 0 );
	}

	/**
	 * Leave out breadcrumbs that repeat the title below them: all of them on the first
	 * level of the shop, and the last step on a product.
	 *
	 * @param string $block_content Block markup.
	 * @return string
	 */
	public static function trim_breadcrumbs( $block_content ) {
		if ( \is_shop() && ! \is_search() ) {
			return '';
		}

		$last_link = strrpos( $block_content, '</a>' );
		$end       = strrpos( $block_content, '</nav>' );
		if ( ! \is_product() || false === $last_link || false === $end || $end < $last_link ) {
			return $block_content;
		}

		return substr( $block_content, 0, $last_link + strlen( '</a>' ) ) . substr( $block_content, $end );
	}

	/**
	 * Leave the category off the products of that category's own page.
	 *
	 * @param string $block_content Block markup.
	 * @param array  $block         Parsed block.
	 * @return string
	 */
	public static function hide_repeated_category( $block_content, $block ) {
		if ( 'product_cat' !== ( $block['attrs']['term'] ?? '' ) || ! \is_product_category() ) {
			return $block_content;
		}

		$terms = \get_the_terms( \get_the_ID(), 'product_cat' );
		return is_array( $terms ) && [ \get_queried_object_id() ] === \wp_list_pluck( $terms, 'term_id' ) ? '' : $block_content;
	}

	/**
	 * Lead readers back to the shop from categories, products and searches. WooCommerce only
	 * adds the shop when the product addresses start with it.
	 *
	 * @param array[] $crumbs Name and address of each step.
	 * @return array[]
	 */
	public static function add_shop_breadcrumb( $crumbs ) {
		$shop_id = \wc_get_page_id( 'shop' );
		if ( ! $crumbs || $shop_id < 1 || ! \is_woocommerce() || (int) \get_option( 'page_on_front' ) === $shop_id ) {
			return $crumbs;
		}

		$url = \get_permalink( $shop_id );
		if ( ! $url || in_array( $url, array_column( $crumbs, 1 ), true ) ) {
			return $crumbs;
		}

		array_splice( $crumbs, 1, 0, [ [ \get_the_title( $shop_id ), $url ] ] );
		return $crumbs;
	}

	/**
	 * Show the products the publisher linked to this one, when readers can see any of them,
	 * instead of the ones WooCommerce finds.
	 *
	 * @param int[] $related    Related product IDs.
	 * @param int   $product_id Product ID.
	 * @return int[]
	 */
	public static function prefer_upsells( $related, $product_id ) {
		$product = \wc_get_product( $product_id );
		$upsells = $product ? array_filter( array_map( 'wc_get_product', $product->get_upsell_ids() ), 'wc_products_array_filter_visible' ) : [];
		return $upsells ? array_values( array_map( fn( $upsell ) => $upsell->get_id(), $upsells ) ) : $related;
	}

	/**
	 * Whether the current product has reviews.
	 *
	 * @return bool
	 */
	public static function has_reviews() {
		if ( ! function_exists( 'is_product' ) || ! \is_product() ) {
			return false;
		}

		$product = \wc_get_product( \get_queried_object_id() );
		return $product && $product->get_review_count() > 0;
	}

	/**
	 * Give the disclosure around the review form the look of a button, and open it for a
	 * reader who follows a link to reply. Browsers open it themselves for a link to the
	 * form. The first review needs no disclosure, and neither does the message WooCommerce
	 * shows instead of the form to readers who may not leave one.
	 *
	 * @param string $block_content Block markup.
	 * @param array  $block         Parsed block.
	 * @return string
	 */
	public static function prepare_review_form( $block_content, $block ) {
		if ( ! self::has_class( $block, 'newspack-product__review-form' ) ) {
			return $block_content;
		}

		if ( ! self::has_reviews() || ! str_contains( $block_content, '<form' ) ) {
			return (string) preg_replace( '#^\s*<details\b[^>]*>\s*<summary\b.*?</summary>|</details>\s*$#s', '', $block_content );
		}

		$tags = new \WP_HTML_Tag_Processor( $block_content );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only looks at whether the address has the parameter.
		if ( $tags->next_tag( 'details' ) && isset( $_GET['replytocom'] ) ) {
			$tags->set_attribute( 'open', true );
		}
		if ( $tags->next_tag( 'summary' ) ) {
			$tags->add_class( 'wp-element-button' );
		}
		return $tags->get_updated_html();
	}

	/**
	 * Open the reviews from the start once there are any, so readers see them without
	 * having to look for them.
	 *
	 * The template can't say so itself: saving it in the Site Editor would keep the answer
	 * for every product. The same goes for the empty list below.
	 *
	 * @param string $block_content Block markup.
	 * @param array  $block         Parsed block.
	 * @return string
	 */
	public static function open_reviews( $block_content, $block ) {
		$item = new \WP_HTML_Tag_Processor( $block_content );
		if ( ! self::has_class( $block, 'newspack-product__reviews' ) || ! self::has_reviews() || ! $item->next_tag( [ 'class_name' => 'wp-block-accordion-item' ] ) ) {
			return $block_content;
		}

		$context = json_decode( (string) $item->get_attribute( 'data-wp-context' ), true );
		if ( is_array( $context ) ) {
			$item->set_attribute( 'data-wp-context', \wp_json_encode( [ 'openByDefault' => true ] + $context ) );
		}
		return $item->get_updated_html();
	}

	/**
	 * Whether a block has a class set on it.
	 *
	 * @param array  $block      Parsed block.
	 * @param string $class_name Class name.
	 * @return bool
	 */
	private static function has_class( $block, $class_name ) {
		return in_array( $class_name, preg_split( '/\s+/', (string) ( $block['attrs']['className'] ?? '' ) ), true );
	}

	/**
	 * Keep the message that fits why the list of products is empty.
	 *
	 * @param string $block_content Block markup.
	 * @param array  $block         Parsed block.
	 * @return string
	 */
	public static function pick_empty_message( $block_content, $block ) {
		if ( ! self::has_class( $block, 'newspack-shop__empty' ) ) {
			return $block_content;
		}

		$reason = \is_shop() ? 'shop' : 'archive';
		if ( self::is_filtered() ) {
			$reason = 'filtered';
		} elseif ( \is_search() ) {
			$reason = 'search';
		}
		foreach ( array_keys( self::get_empty_messages() ) as $state ) {
			if ( $state !== $reason && self::has_class( $block, "is-$state" ) ) {
				return '';
			}
		}
		return $block_content;
	}

	/**
	 * What an empty list of products can say.
	 *
	 * @return array[] For each reason, the name of the message in the editor, its title and
	 *                 text, and the address of the shop when there is more to see there.
	 */
	public static function get_empty_messages() {
		$shop = function_exists( 'wc_get_page_id' ) ? (string) \get_permalink( \wc_get_page_id( 'shop' ) ) : '';
		return [
			'search'   => [
				'name'  => \__( 'No Search Results', 'newspack-block-theme' ),
				'title' => \__( 'No products found', 'newspack-block-theme' ),
				'text'  => \__( 'Try a different word, or a more general one.', 'newspack-block-theme' ),
				'link'  => $shop,
			],
			'filtered' => [
				'name'  => \__( 'No Filter Results', 'newspack-block-theme' ),
				'title' => \__( 'No products found', 'newspack-block-theme' ),
				'text'  => \__( 'Try removing a filter.', 'newspack-block-theme' ),
				'link'  => $shop,
			],
			'archive'  => [
				'name'  => \__( 'Empty Category', 'newspack-block-theme' ),
				'title' => \__( 'No products found', 'newspack-block-theme' ),
				'text'  => \__( 'There is nothing in this part of the shop yet.', 'newspack-block-theme' ),
				'link'  => $shop,
			],
			'shop'     => [
				'name'  => \__( 'Empty Shop', 'newspack-block-theme' ),
				'title' => \__( 'Nothing for sale yet', 'newspack-block-theme' ),
				'text'  => \__( 'Please check back soon.', 'newspack-block-theme' ),
				'link'  => '',
			],
		];
	}
}

Shop::init();
