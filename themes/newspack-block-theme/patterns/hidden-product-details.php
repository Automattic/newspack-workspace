<?php
/**
 * Title: Hidden Product Details
 * Slug: newspack-block-theme/hidden-product-details
 * Inserter: no
 * Description: The description, details and reviews of a product, in an accordion.
 *
 * @package Newspack_Block_Theme
 */

$newspack_reviews_open = \Newspack_Block_Theme\Shop::has_reviews();

?>
<!-- wp:woocommerce/product-details -->
<div class="wp-block-woocommerce-product-details alignwide"><!-- wp:accordion -->
<div role="group" class="wp-block-accordion"><!-- wp:accordion-item {"openByDefault":true} -->
<div class="wp-block-accordion-item is-open"><!-- wp:accordion-heading {"level":2,"fontSize":"small"} -->
<h2 class="wp-block-accordion-heading has-icon has-icon-right has-small-font-size"><button type="button" class="wp-block-accordion-heading__toggle"><span class="wp-block-accordion-heading__toggle-title"><?php esc_html_e( 'Description', 'newspack-block-theme' ); ?></span><span class="wp-block-accordion-heading__toggle-icon" aria-hidden="true">+</span></button></h2>
<!-- /wp:accordion-heading -->

<!-- wp:accordion-panel -->
<div role="region" class="wp-block-accordion-panel"><!-- wp:woocommerce/product-description /--></div>
<!-- /wp:accordion-panel --></div>
<!-- /wp:accordion-item -->

<!-- wp:accordion-item -->
<div class="wp-block-accordion-item"><!-- wp:accordion-heading {"level":2,"fontSize":"small"} -->
<h2 class="wp-block-accordion-heading has-icon has-icon-right has-small-font-size"><button type="button" class="wp-block-accordion-heading__toggle"><span class="wp-block-accordion-heading__toggle-title"><?php esc_html_e( 'Details', 'newspack-block-theme' ); ?></span><span class="wp-block-accordion-heading__toggle-icon" aria-hidden="true">+</span></button></h2>
<!-- /wp:accordion-heading -->

<!-- wp:accordion-panel -->
<div role="region" class="wp-block-accordion-panel"><!-- wp:woocommerce/product-specifications /--></div>
<!-- /wp:accordion-panel --></div>
<!-- /wp:accordion-item -->

<!-- wp:accordion-item<?php echo $newspack_reviews_open ? ' {"openByDefault":true}' : ''; ?> -->
<div class="wp-block-accordion-item<?php echo $newspack_reviews_open ? ' is-open' : ''; ?>"><!-- wp:accordion-heading {"level":2,"fontSize":"small"} -->
<h2 class="wp-block-accordion-heading has-icon has-icon-right has-small-font-size"><button type="button" class="wp-block-accordion-heading__toggle"><span class="wp-block-accordion-heading__toggle-title"><?php esc_html_e( 'Reviews', 'newspack-block-theme' ); ?></span><span class="wp-block-accordion-heading__toggle-icon" aria-hidden="true">+</span></button></h2>
<!-- /wp:accordion-heading -->

<!-- wp:accordion-panel -->
<div role="region" class="wp-block-accordion-panel"><!-- wp:group {"anchor":"reviews","layout":{"type":"default"}} -->
<div class="wp-block-group" id="reviews"><!-- wp:woocommerce/product-reviews -->
<div class="wp-block-woocommerce-product-reviews"><!-- wp:woocommerce/product-review-template -->
<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:woocommerce/product-review-rating /-->

<!-- wp:woocommerce/product-review-content /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"flex","flexWrap":"wrap"}} -->
<div class="wp-block-group"><!-- wp:woocommerce/product-review-author-name {"fontSize":"x-small"} /-->

<!-- wp:woocommerce/product-review-date {"fontSize":"x-small"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:woocommerce/product-review-template -->

<!-- wp:woocommerce/product-reviews-pagination -->
<!-- wp:woocommerce/product-reviews-pagination-previous /-->

<!-- wp:woocommerce/product-reviews-pagination-numbers /-->

<!-- wp:woocommerce/product-reviews-pagination-next /-->
<!-- /wp:woocommerce/product-reviews-pagination -->

<?php if ( $newspack_reviews_open ) : ?>
<!-- wp:details {"className":"newspack-product__review-form"} -->
<details class="wp-block-details newspack-product__review-form"><summary><?php esc_html_e( 'Write a review', 'newspack-block-theme' ); ?></summary><!-- wp:woocommerce/product-review-form /--></details>
<!-- /wp:details -->
<?php else : ?>
<!-- wp:woocommerce/product-review-form /-->
<?php endif; ?></div>
<!-- /wp:woocommerce/product-reviews --></div>
<!-- /wp:group --></div>
<!-- /wp:accordion-panel --></div>
<!-- /wp:accordion-item --></div>
<!-- /wp:accordion --></div>
<!-- /wp:woocommerce/product-details -->
