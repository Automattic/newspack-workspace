<?php
/**
 * Title: Magazine shop
 * Slug: newspack-block-theme/page-magazine-shop
 * Categories: newspack-block-theme-pages
 * Keywords: shop, store, products, merchandise, gifts, full page
 * Block Types: core/post-content
 * Post Types: page
 * Viewport Width: 1400
 * Description: For a newsroom selling a few things, such as mugs, books and prints. Shows your eight latest products like a magazine feature, then how orders work. Each product's short description is its caption.
 *
 * @package Newspack_Block_Theme
 */

$newspack_block_theme_shop_url = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/shop/' );

?>
<!-- wp:woocommerce/product-collection {"metadata":{"name":"<?php esc_attr_e( 'Magazine shop: choose products', 'newspack-block-theme' ); ?>"},"query":{"perPage":8,"pages":1,"offset":0,"postType":"product","order":"desc","orderBy":"date","search":"","exclude":[],"inherit":false,"taxQuery":[],"isProductCollectionBlock":true,"featured":false,"woocommerceOnSale":false,"woocommerceStockStatus":["instock","onbackorder","outofstock"],"woocommerceAttributes":[],"woocommerceHandPickedProducts":[],"filterable":false},"tagName":"div","displayLayout":{"type":"flex","columns":3,"shrinkColumns":true},"dimensions":{"widthType":"fill"},"queryContextIncludes":["collection"],"align":"full","className":"newspack-magazine"} -->
<div class="wp-block-woocommerce-product-collection alignfull newspack-magazine"><!-- wp:paragraph {"metadata":{"name":"<?php esc_attr_e( 'Introduction', 'newspack-block-theme' ); ?>"},"className":"newspack-magazine__opening","style":{"typography":{"fontStyle":"italic"}},"fontSize":"large"} -->
<p class="newspack-magazine__opening has-large-font-size" style="font-style:italic"><?php esc_html_e( 'Things we like enough to put our name on. Every order helps pay for our reporting.', 'newspack-block-theme' ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:woocommerce/product-template -->
<!-- wp:woocommerce/product-image {"showSaleBadge":false} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Caption', 'newspack-block-theme' ); ?>"},"className":"newspack-magazine__caption","style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group newspack-magazine__caption"><!-- wp:post-title {"isLink":true,"__woocommerceNamespace":"woocommerce/product-collection/product-title"} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Price and stock', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":{"top":"var:preset|spacing|20","left":"var:preset|spacing|30"}}},"layout":{"type":"flex","flexWrap":"wrap"}} -->
<div class="wp-block-group"><!-- wp:woocommerce/product-price {"fontSize":"small"} /-->

<!-- wp:woocommerce/product-stock-indicator {"fontSize":"small"} /--></div>
<!-- /wp:group -->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":30,"style":{"typography":{"fontStyle":"italic"}},"fontSize":"small","__woocommerceNamespace":"woocommerce/product-collection/product-summary"} /--></div>
<!-- /wp:group -->
<!-- /wp:woocommerce/product-template -->

<!-- wp:woocommerce/product-collection-no-results -->
<!-- wp:paragraph -->
<p><?php esc_html_e( 'Nothing for sale right now. Check back soon.', 'newspack-block-theme' ); ?></p>
<!-- /wp:paragraph -->
<!-- /wp:woocommerce/product-collection-no-results -->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Orders', 'newspack-block-theme' ); ?>"},"className":"newspack-magazine__closing","style":{"spacing":{"blockGap":"var:preset|spacing|40"}},"layout":{"type":"default"}} -->
<div class="wp-block-group newspack-magazine__closing"><!-- wp:paragraph {"fontSize":"small"} -->
<p class="has-small-font-size"><?php esc_html_e( 'Orders go out every [Friday] from [address], or you can pick yours up at the front desk. Something wrong with it? Write to [shop email].', 'newspack-block-theme' ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:paragraph {"fontSize":"large"} -->
<p class="has-large-font-size"><a href="<?php echo esc_url( $newspack_block_theme_shop_url ); ?>"><?php esc_html_e( 'See everything in the shop', 'newspack-block-theme' ); ?></a></p>
<!-- /wp:paragraph --></div>
<!-- /wp:group --></div>
<!-- /wp:woocommerce/product-collection -->
