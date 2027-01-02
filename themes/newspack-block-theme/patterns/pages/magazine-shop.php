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
<!-- wp:paragraph {"style":{"typography":{"fontStyle":"italic"}},"fontSize":"large"} -->
<p class="has-large-font-size" style="font-style:italic"><?php esc_html_e( 'Things we like enough to put our name on. Every order helps pay for our reporting.', 'newspack-block-theme' ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:columns {"metadata":{"name":"<?php esc_attr_e( 'First three products', 'newspack-block-theme' ); ?>"},"align":"full","style":{"spacing":{"blockGap":{"top":"var:preset|spacing|80","left":"0"},"margin":{"top":"var:preset|spacing|60"},"padding":{"right":"0","left":"0"}}}} -->
<div class="wp-block-columns alignfull" style="margin-top:var(--wp--preset--spacing--60);padding-right:0;padding-left:0"><!-- wp:column {"metadata":{"name":"<?php esc_attr_e( 'Space', 'newspack-block-theme' ); ?>"},"width":"16.67%"} -->
<div class="wp-block-column" style="flex-basis:16.67%"></div>
<!-- /wp:column -->

<!-- wp:column {"width":"41.66%","style":{"spacing":{"padding":{"right":"var:preset|spacing|50","left":"var:preset|spacing|30"}},"@tablet":{"spacing":{"padding":{"right":"var:preset|spacing|30","left":"var:preset|spacing|30"}}},"@mobile":{"spacing":{"padding":{"right":"var:preset|spacing|30","left":"var:preset|spacing|30"}}}}} -->
<div class="wp-block-column" style="padding-right:var(--wp--preset--spacing--50);padding-left:var(--wp--preset--spacing--30);flex-basis:41.66%"><!-- wp:spacer {"height":"var:preset|spacing|80","metadata":{"name":"<?php esc_attr_e( 'Space (desktop only)', 'newspack-block-theme' ); ?>","blockVisibility":{"viewport":{"mobile":false,"tablet":false}}}} -->
<div style="height:var(--wp--preset--spacing--80)" aria-hidden="true" class="wp-block-spacer"></div>
<!-- /wp:spacer -->

<!-- wp:woocommerce/product-collection {"metadata":{"name":"<?php esc_attr_e( 'Two small products: products 2 and 3', 'newspack-block-theme' ); ?>"},"query":{"perPage":2,"pages":1,"offset":1,"postType":"product","order":"desc","orderBy":"date","search":"","exclude":[],"inherit":false,"taxQuery":[],"isProductCollectionBlock":true,"featured":false,"woocommerceOnSale":false,"woocommerceStockStatus":["instock","onbackorder","outofstock"],"woocommerceAttributes":[],"woocommerceHandPickedProducts":[],"filterable":false},"tagName":"div","displayLayout":{"type":"flex","columns":1,"shrinkColumns":true},"dimensions":{"widthType":"fill"},"queryContextIncludes":["collection"]} -->
<div class="wp-block-woocommerce-product-collection"><!-- wp:woocommerce/product-template -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Picture and caption', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|30","padding":{"bottom":"var:preset|spacing|80"}}},"layout":{"type":"default"}} -->
<div class="wp-block-group" style="padding-bottom:var(--wp--preset--spacing--80)"><!-- wp:woocommerce/product-image {"showSaleBadge":false,"width":"55%"} -->
<!-- wp:woocommerce/product-sale-badge {"align":"left","metadata":{"name":"<?php esc_attr_e( 'Sale label on the picture (hidden)', 'newspack-block-theme' ); ?>","blockVisibility":false}} /-->
<!-- /wp:woocommerce/product-image -->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Caption', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-title {"isLink":true,"fontSize":"large","__woocommerceNamespace":"woocommerce/product-collection/product-title"} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Price and stock', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":{"top":"var:preset|spacing|20","left":"var:preset|spacing|30"}}},"layout":{"type":"flex","flexWrap":"wrap"}} -->
<div class="wp-block-group"><!-- wp:woocommerce/product-price {"fontSize":"small"} /-->

<!-- wp:woocommerce/product-stock-indicator {"fontSize":"small"} /--></div>
<!-- /wp:group -->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":30,"style":{"typography":{"fontStyle":"italic"}},"fontSize":"small","__woocommerceNamespace":"woocommerce/product-collection/product-summary"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:woocommerce/product-template --></div>
<!-- /wp:woocommerce/product-collection --></div>
<!-- /wp:column -->

<!-- wp:column {"width":"41.67%"} -->
<div class="wp-block-column" style="flex-basis:41.67%"><!-- wp:woocommerce/product-collection {"metadata":{"name":"<?php esc_attr_e( 'Large product: the newest', 'newspack-block-theme' ); ?>"},"query":{"perPage":1,"pages":1,"offset":0,"postType":"product","order":"desc","orderBy":"date","search":"","exclude":[],"inherit":false,"taxQuery":[],"isProductCollectionBlock":true,"featured":false,"woocommerceOnSale":false,"woocommerceStockStatus":["instock","onbackorder","outofstock"],"woocommerceAttributes":[],"woocommerceHandPickedProducts":[],"filterable":false},"tagName":"div","displayLayout":{"type":"flex","columns":1,"shrinkColumns":true},"dimensions":{"widthType":"fill"},"queryContextIncludes":["collection"]} -->
<div class="wp-block-woocommerce-product-collection"><!-- wp:woocommerce/product-template -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Picture and caption', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|30"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:woocommerce/product-image {"showSaleBadge":false} -->
<!-- wp:woocommerce/product-sale-badge {"align":"left","metadata":{"name":"<?php esc_attr_e( 'Sale label on the picture (hidden)', 'newspack-block-theme' ); ?>","blockVisibility":false}} /-->
<!-- /wp:woocommerce/product-image -->

<!-- wp:group {"style":{"spacing":{"blockGap":"0"}},"layout":{"type":"flex","flexWrap":"nowrap","verticalAlignment":"top"}} -->
<div class="wp-block-group"><!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Caption', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20"},"layout":{"selfStretch":"fill","flexSize":null},"@tablet":{"spacing":{"padding":{"right":"var:preset|spacing|30","left":"var:preset|spacing|30"}}},"@mobile":{"spacing":{"padding":{"right":"var:preset|spacing|30","left":"var:preset|spacing|30"}}}},"layout":{"type":"constrained","contentSize":"400px","justifyContent":"left"}} -->
<div class="wp-block-group"><!-- wp:post-title {"isLink":true,"fontSize":"xx-large","__woocommerceNamespace":"woocommerce/product-collection/product-title"} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Price and stock', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":{"top":"var:preset|spacing|20","left":"var:preset|spacing|30"}}},"layout":{"type":"flex","flexWrap":"wrap"}} -->
<div class="wp-block-group"><!-- wp:woocommerce/product-price {"fontSize":"small"} /-->

<!-- wp:woocommerce/product-stock-indicator {"fontSize":"small"} /--></div>
<!-- /wp:group -->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":30,"style":{"typography":{"fontStyle":"italic"}},"fontSize":"small","__woocommerceNamespace":"woocommerce/product-collection/product-summary"} /--></div>
<!-- /wp:group -->

<!-- wp:spacer {"height":"0px","width":"0px","style":{"layout":{"selfStretch":"fixed","flexSize":"1rem"}},"metadata":{"name":"<?php esc_attr_e( 'Space beside the text (desktop only)', 'newspack-block-theme' ); ?>","blockVisibility":{"viewport":{"mobile":false,"tablet":false}}}} -->
<div style="height:0px;width:0px" aria-hidden="true" class="wp-block-spacer"></div>
<!-- /wp:spacer --></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:woocommerce/product-template -->

<!-- wp:woocommerce/product-collection-no-results -->
<!-- wp:group {"style":{"spacing":{"padding":{"right":"var:preset|spacing|30","left":"var:preset|spacing|30"}}},"layout":{"type":"default"}} -->
<div class="wp-block-group" style="padding-right:var(--wp--preset--spacing--30);padding-left:var(--wp--preset--spacing--30)"><!-- wp:paragraph -->
<p><?php esc_html_e( 'Nothing for sale right now. Check back soon.', 'newspack-block-theme' ); ?></p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->
<!-- /wp:woocommerce/product-collection-no-results --></div>
<!-- /wp:woocommerce/product-collection --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->

<!-- wp:columns {"metadata":{"name":"<?php esc_attr_e( 'Next five products', 'newspack-block-theme' ); ?>"},"align":"full","style":{"spacing":{"blockGap":{"top":"var:preset|spacing|80","left":"0"},"margin":{"top":"var:preset|spacing|80"},"padding":{"right":"0","left":"0"}}}} -->
<div class="wp-block-columns alignfull" style="margin-top:var(--wp--preset--spacing--80);padding-right:0;padding-left:0"><!-- wp:column {"metadata":{"name":"<?php esc_attr_e( 'Space', 'newspack-block-theme' ); ?>"},"width":"8.33%"} -->
<div class="wp-block-column" style="flex-basis:8.33%"></div>
<!-- /wp:column -->

<!-- wp:column {"width":"50%","style":{"spacing":{"padding":{"right":"var:preset|spacing|50","left":"var:preset|spacing|80"}},"@tablet":{"spacing":{"padding":{"right":"var:preset|spacing|30","left":"var:preset|spacing|30"}}},"@mobile":{"spacing":{"padding":{"right":"var:preset|spacing|30","left":"var:preset|spacing|30"}}}}} -->
<div class="wp-block-column" style="padding-right:var(--wp--preset--spacing--50);padding-left:var(--wp--preset--spacing--80);flex-basis:50%"><!-- wp:woocommerce/product-collection {"metadata":{"name":"<?php esc_attr_e( 'Two medium products: products 4 and 5', 'newspack-block-theme' ); ?>"},"query":{"perPage":2,"pages":1,"offset":3,"postType":"product","order":"desc","orderBy":"date","search":"","exclude":[],"inherit":false,"taxQuery":[],"isProductCollectionBlock":true,"featured":false,"woocommerceOnSale":false,"woocommerceStockStatus":["instock","onbackorder","outofstock"],"woocommerceAttributes":[],"woocommerceHandPickedProducts":[],"filterable":false},"tagName":"div","displayLayout":{"type":"flex","columns":1,"shrinkColumns":true},"dimensions":{"widthType":"fill"},"queryContextIncludes":["collection"]} -->
<div class="wp-block-woocommerce-product-collection"><!-- wp:woocommerce/product-template -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Picture and caption', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|30","padding":{"bottom":"var:preset|spacing|80"}}},"layout":{"type":"default"}} -->
<div class="wp-block-group" style="padding-bottom:var(--wp--preset--spacing--80)"><!-- wp:woocommerce/product-image {"showSaleBadge":false,"width":"60%"} -->
<!-- wp:woocommerce/product-sale-badge {"align":"left","metadata":{"name":"<?php esc_attr_e( 'Sale label on the picture (hidden)', 'newspack-block-theme' ); ?>","blockVisibility":false}} /-->
<!-- /wp:woocommerce/product-image -->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Caption', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20","padding":{"left":"var:preset|spacing|80"}}},"layout":{"type":"default"}} -->
<div class="wp-block-group" style="padding-left:var(--wp--preset--spacing--80)"><!-- wp:post-title {"isLink":true,"fontSize":"x-large","__woocommerceNamespace":"woocommerce/product-collection/product-title"} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Price and stock', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":{"top":"var:preset|spacing|20","left":"var:preset|spacing|30"}}},"layout":{"type":"flex","flexWrap":"wrap"}} -->
<div class="wp-block-group"><!-- wp:woocommerce/product-price {"fontSize":"small"} /-->

<!-- wp:woocommerce/product-stock-indicator {"fontSize":"small"} /--></div>
<!-- /wp:group -->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":30,"style":{"typography":{"fontStyle":"italic"}},"fontSize":"small","__woocommerceNamespace":"woocommerce/product-collection/product-summary"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:woocommerce/product-template --></div>
<!-- /wp:woocommerce/product-collection -->

<!-- wp:woocommerce/product-collection {"metadata":{"name":"<?php esc_attr_e( 'Product without a picture: product 8', 'newspack-block-theme' ); ?>"},"query":{"perPage":1,"pages":1,"offset":7,"postType":"product","order":"desc","orderBy":"date","search":"","exclude":[],"inherit":false,"taxQuery":[],"isProductCollectionBlock":true,"featured":false,"woocommerceOnSale":false,"woocommerceStockStatus":["instock","onbackorder","outofstock"],"woocommerceAttributes":[],"woocommerceHandPickedProducts":[],"filterable":false},"tagName":"div","displayLayout":{"type":"flex","columns":1,"shrinkColumns":true},"dimensions":{"widthType":"fill"},"queryContextIncludes":["collection"]} -->
<div class="wp-block-woocommerce-product-collection"><!-- wp:woocommerce/product-template -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Picture and caption', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|30"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Caption', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20","padding":{"left":"var:preset|spacing|80"}}},"layout":{"type":"default"}} -->
<div class="wp-block-group" style="padding-left:var(--wp--preset--spacing--80)"><!-- wp:post-title {"isLink":true,"fontSize":"x-large","__woocommerceNamespace":"woocommerce/product-collection/product-title"} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Price and stock', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":{"top":"var:preset|spacing|20","left":"var:preset|spacing|30"}}},"layout":{"type":"flex","flexWrap":"wrap"}} -->
<div class="wp-block-group"><!-- wp:woocommerce/product-price {"fontSize":"small"} /-->

<!-- wp:woocommerce/product-stock-indicator {"fontSize":"small"} /--></div>
<!-- /wp:group -->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":30,"style":{"typography":{"fontStyle":"italic"}},"fontSize":"small","__woocommerceNamespace":"woocommerce/product-collection/product-summary"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:woocommerce/product-template --></div>
<!-- /wp:woocommerce/product-collection --></div>
<!-- /wp:column -->

<!-- wp:column {"width":"41.67%"} -->
<div class="wp-block-column" style="flex-basis:41.67%"><!-- wp:spacer {"height":"var:preset|spacing|80","metadata":{"name":"<?php esc_attr_e( 'Space (desktop only)', 'newspack-block-theme' ); ?>","blockVisibility":{"viewport":{"mobile":false,"tablet":false}}}} -->
<div style="height:var(--wp--preset--spacing--80)" aria-hidden="true" class="wp-block-spacer"></div>
<!-- /wp:spacer -->

<!-- wp:spacer {"height":"var:preset|spacing|80","metadata":{"name":"<?php esc_attr_e( 'Space (desktop only)', 'newspack-block-theme' ); ?>","blockVisibility":{"viewport":{"mobile":false,"tablet":false}}}} -->
<div style="height:var(--wp--preset--spacing--80)" aria-hidden="true" class="wp-block-spacer"></div>
<!-- /wp:spacer -->

<!-- wp:woocommerce/product-collection {"metadata":{"name":"<?php esc_attr_e( 'Two large products: products 6 and 7', 'newspack-block-theme' ); ?>"},"query":{"perPage":2,"pages":1,"offset":5,"postType":"product","order":"desc","orderBy":"date","search":"","exclude":[],"inherit":false,"taxQuery":[],"isProductCollectionBlock":true,"featured":false,"woocommerceOnSale":false,"woocommerceStockStatus":["instock","onbackorder","outofstock"],"woocommerceAttributes":[],"woocommerceHandPickedProducts":[],"filterable":false},"tagName":"div","displayLayout":{"type":"flex","columns":1,"shrinkColumns":true},"dimensions":{"widthType":"fill"},"queryContextIncludes":["collection"]} -->
<div class="wp-block-woocommerce-product-collection"><!-- wp:woocommerce/product-template -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Picture and caption', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|30","padding":{"bottom":"var:preset|spacing|80"}}},"layout":{"type":"default"}} -->
<div class="wp-block-group" style="padding-bottom:var(--wp--preset--spacing--80)"><!-- wp:woocommerce/product-image {"showSaleBadge":false} -->
<!-- wp:woocommerce/product-sale-badge {"align":"left","metadata":{"name":"<?php esc_attr_e( 'Sale label on the picture (hidden)', 'newspack-block-theme' ); ?>","blockVisibility":false}} /-->
<!-- /wp:woocommerce/product-image -->

<!-- wp:group {"style":{"spacing":{"blockGap":"0"}},"layout":{"type":"flex","flexWrap":"nowrap","verticalAlignment":"top"}} -->
<div class="wp-block-group"><!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Caption', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20"},"layout":{"selfStretch":"fill","flexSize":null},"@tablet":{"spacing":{"padding":{"right":"var:preset|spacing|30","left":"var:preset|spacing|30"}}},"@mobile":{"spacing":{"padding":{"right":"var:preset|spacing|30","left":"var:preset|spacing|30"}}}},"layout":{"type":"constrained","contentSize":"400px","justifyContent":"left"}} -->
<div class="wp-block-group"><!-- wp:post-title {"isLink":true,"fontSize":"xx-large","__woocommerceNamespace":"woocommerce/product-collection/product-title"} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Price and stock', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":{"top":"var:preset|spacing|20","left":"var:preset|spacing|30"}}},"layout":{"type":"flex","flexWrap":"wrap"}} -->
<div class="wp-block-group"><!-- wp:woocommerce/product-price {"fontSize":"small"} /-->

<!-- wp:woocommerce/product-stock-indicator {"fontSize":"small"} /--></div>
<!-- /wp:group -->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":30,"style":{"typography":{"fontStyle":"italic"}},"fontSize":"small","__woocommerceNamespace":"woocommerce/product-collection/product-summary"} /--></div>
<!-- /wp:group -->

<!-- wp:spacer {"height":"0px","width":"0px","style":{"layout":{"selfStretch":"fixed","flexSize":"1rem"}},"metadata":{"name":"<?php esc_attr_e( 'Space beside the text (desktop only)', 'newspack-block-theme' ); ?>","blockVisibility":{"viewport":{"mobile":false,"tablet":false}}}} -->
<div style="height:0px;width:0px" aria-hidden="true" class="wp-block-spacer"></div>
<!-- /wp:spacer --></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:woocommerce/product-template --></div>
<!-- /wp:woocommerce/product-collection --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Orders', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|40","padding":{"bottom":"var:preset|spacing|80"}}},"layout":{"type":"default"}} -->
<div class="wp-block-group" style="padding-bottom:var(--wp--preset--spacing--80)"><!-- wp:paragraph {"fontSize":"small"} -->
<p class="has-small-font-size"><?php esc_html_e( 'Orders go out every [Friday] from [address], or you can pick yours up at the front desk. Something wrong with it? Write to [shop email].', 'newspack-block-theme' ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:paragraph {"fontSize":"large"} -->
<p class="has-large-font-size"><a href="<?php echo esc_url( $newspack_block_theme_shop_url ); ?>"><?php esc_html_e( 'See everything in the shop', 'newspack-block-theme' ); ?></a></p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->
