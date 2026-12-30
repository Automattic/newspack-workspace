<?php
/**
 * Title: Long reads
 * Slug: newspack-block-theme/page-long-reads
 * Categories: newspack-block-theme-pages
 * Keywords: features, longform, essays, writing, magazine, reading, full page
 * Block Types: core/post-content
 * Post Types: page
 * Viewport Width: 1400
 * Description: For features, essays and other strong writing without strong pictures. Each story opens with its first lines, or its excerpt when it has one, and only one picture shows. Needs 8 stories. Choose the same category in all four lists.
 *
 * @package Newspack_Block_Theme
 */

?>
<!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Opening story: choose a category', 'newspack-block-theme' ); ?>"},"postsToShow":1,"align":"wide"} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|50"}},"layout":{"type":"default"}} -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|40"}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group"><!-- wp:post-title {"isLink":true,"align":"wide","fontSize":"xxxxx-large"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":90,"fontSize":"large"} /-->

<!-- wp:newspack/byline {"textColor":"contrast-2","style":{"elements":{"link":{"color":{"text":"var:preset|color|contrast-2"}}}},"fontSize":"small"} /--></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->

<!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Next stories: choose the same category', 'newspack-block-theme' ); ?>"},"postsToShow":2,"align":"wide","style":{"spacing":{"margin":{"top":"var:preset|spacing|80"}}}} -->
<!-- wp:newspack-blocks/content-loop-item {"className":"is-style-borders","style":{"spacing":{"blockGap":"var:preset|spacing|70"}},"layout":{"type":"default"}} -->
<!-- wp:columns {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":{"top":"var:preset|spacing|20","left":"var:preset|spacing|80"}}}} -->
<div class="wp-block-columns"><!-- wp:column {"width":"42%","style":{"spacing":{"blockGap":"var:preset|spacing|20"}}} -->
<div class="wp-block-column" style="flex-basis:42%"><!-- wp:post-title {"isLink":true,"fontSize":"xx-large"} /-->

<!-- wp:newspack/byline {"textColor":"contrast-2","style":{"elements":{"link":{"color":{"text":"var:preset|color|contrast-2"}}}},"fontSize":"x-small"} /--></div>
<!-- /wp:column -->

<!-- wp:column {"width":"50%","style":{"spacing":{"blockGap":"var:preset|spacing|20"}}} -->
<div class="wp-block-column" style="flex-basis:50%"><!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":55,"fontSize":"medium"} /--></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->

<!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'One story in its own words: choose a category', 'newspack-block-theme' ); ?>"},"postsToShow":1,"align":"full","backgroundColor":"contrast","textColor":"base","style":{"spacing":{"margin":{"top":"var:preset|spacing|80"},"padding":{"top":"var:preset|spacing|80","bottom":"var:preset|spacing|80"}}}} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|50"}},"layout":{"type":"default"}} -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"layout":{"type":"constrained"}} -->
<div class="wp-block-group"><!-- wp:columns {"verticalAlignment":"center","align":"wide","style":{"spacing":{"blockGap":{"top":"var:preset|spacing|40","left":"var:preset|spacing|80"}}}} -->
<div class="wp-block-columns alignwide are-vertically-aligned-center"><!-- wp:column {"verticalAlignment":"center","width":"33.33%","style":{"spacing":{"blockGap":"var:preset|spacing|20"}}} -->
<div class="wp-block-column is-vertically-aligned-center" style="flex-basis:33.33%"><!-- wp:post-featured-image {"isLink":true} /--></div>
<!-- /wp:column -->

<!-- wp:column {"verticalAlignment":"center","width":"66.66%","style":{"spacing":{"blockGap":"var:preset|spacing|20"}}} -->
<div class="wp-block-column is-vertically-aligned-center" style="flex-basis:66.66%"><!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":24,"fontSize":"xxx-large"} /-->

<!-- wp:post-title {"isLink":true,"style":{"elements":{"link":{"color":{"text":"inherit"}}},"spacing":{"margin":{"top":"var:preset|spacing|40"}}},"fontSize":"large"} /-->

<!-- wp:newspack/byline {"style":{"elements":{"link":{"color":{"text":"inherit"}}}},"fontSize":"x-small"} /--></div>
<!-- /wp:column --></div>
<!-- /wp:columns --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->

<!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'More to read: choose the same category', 'newspack-block-theme' ); ?>"},"postsToShow":4,"align":"wide","style":{"spacing":{"margin":{"top":"var:preset|spacing|80"}}}} -->
<!-- wp:heading {"fontSize":"large"} -->
<h2 class="wp-block-heading has-large-font-size"><?php esc_html_e( 'More to read', 'newspack-block-theme' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:newspack-blocks/content-loop-item {"className":"is-style-borders","style":{"spacing":{"blockGap":"var:preset|spacing|40"}},"layout":{"type":"default"}} -->
<!-- wp:columns {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":{"top":"var:preset|spacing|20","left":"var:preset|spacing|50"}}}} -->
<div class="wp-block-columns"><!-- wp:column {"width":"66.66%","style":{"spacing":{"blockGap":"var:preset|spacing|20"}}} -->
<div class="wp-block-column" style="flex-basis:66.66%"><!-- wp:post-title {"level":3,"isLink":true,"fontSize":"x-large"} /--></div>
<!-- /wp:column -->

<!-- wp:column {"width":"33.33%","style":{"spacing":{"blockGap":"var:preset|spacing|20"}}} -->
<div class="wp-block-column" style="flex-basis:33.33%"><!-- wp:newspack/byline {"textColor":"contrast-2","style":{"elements":{"link":{"color":{"text":"var:preset|color|contrast-2"}}}},"fontSize":"x-small"} /-->

<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}},"textColor":"contrast-2","fontSize":"x-small"} /--></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->
