<?php
/**
 * Title: Hidden Product Meta
 * Slug: newspack-block-theme/hidden-product-meta
 * Inserter: no
 * Description: The category, tags and SKU of a product.
 *
 * @package Newspack_Block_Theme
 */

?>
<!-- wp:woocommerce/product-meta -->
<div class="wp-block-woocommerce-product-meta"><!-- wp:group {"style":{"spacing":{"blockGap":"var(--wp--custom--spacing--10)"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-terms {"term":"product_cat","prefix":<?php echo wp_json_encode( __( 'Category:', 'newspack-block-theme' ) . ' ' ); ?>,"className":"is-style-links"} /-->

<!-- wp:post-terms {"term":"product_tag","prefix":<?php echo wp_json_encode( __( 'Tags:', 'newspack-block-theme' ) . ' ' ); ?>,"className":"is-style-links"} /-->

<!-- wp:woocommerce/product-sku {"fontSize":"x-small"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:woocommerce/product-meta -->
