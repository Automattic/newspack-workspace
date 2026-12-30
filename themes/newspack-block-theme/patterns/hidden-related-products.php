<?php
/**
 * Title: Hidden Related Products
 * Slug: newspack-block-theme/hidden-related-products
 * Inserter: no
 * Description: Products to look at next: the ones the publisher picked, or else related ones.
 *
 * @package Newspack_Block_Theme
 */

?>
<!-- wp:woocommerce/product-collection {"queryId":1,"query":{"perPage":4,"pages":1,"offset":0,"postType":"product","order":"asc","orderBy":"title","search":"","exclude":[],"inherit":false,"taxQuery":{},"isProductCollectionBlock":true,"featured":false,"woocommerceOnSale":false,"woocommerceStockStatus":["instock","outofstock","onbackorder"],"woocommerceAttributes":[],"woocommerceHandPickedProducts":[],"filterable":false,"relatedBy":{"categories":true,"tags":true}},"tagName":"div","displayLayout":{"type":"flex","columns":4,"shrinkColumns":true},"dimensions":{"widthType":"fill"},"collection":"woocommerce/product-collection/related","align":"wide","queryContextIncludes":["collection"]} -->
<div class="wp-block-woocommerce-product-collection alignwide"><!-- wp:heading {"fontSize":"x-large"} -->
<h2 class="wp-block-heading has-x-large-font-size"><?php esc_html_e( 'You may also like', 'newspack-block-theme' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:woocommerce/product-template -->
<!-- wp:woocommerce/product-image {"showSaleBadge":false} /-->

<!-- wp:group {"className":"newspack-product-card__text","style":{"spacing":{"blockGap":"var(--wp--custom--spacing--10)"}},"layout":{"type":"default"}} -->
<div class="wp-block-group newspack-product-card__text"><!-- wp:post-terms {"term":"product_cat","className":"is-style-links"} /-->

<!-- wp:post-title {"level":3,"isLink":true,"fontSize":"medium","__woocommerceNamespace":"woocommerce/product-title"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"flex","flexWrap":"wrap"}} -->
<div class="wp-block-group"><!-- wp:woocommerce/product-price {"fontSize":"small"} /-->

<!-- wp:woocommerce/product-sale-badge /-->

<!-- wp:woocommerce/product-stock-indicator {"fontSize":"x-small"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:woocommerce/product-template --></div>
<!-- /wp:woocommerce/product-collection -->
