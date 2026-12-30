<?php
/**
 * Title: The year in stories
 * Slug: newspack-block-theme/page-year-in-stories
 * Categories: newspack-block-theme-pages
 * Keywords: best of, year in review, december, highlights, donate, full page
 * Block Types: core/post-content
 * Post Types: page
 * Viewport Width: 1400
 * Description: For the stories you want readers to see again, at the end of the year or for any best of. Pick ten stories by hand, in your order, with a donation request between them. Shows your latest stories until you pick.
 *
 * @package Newspack_Block_Theme
 */

?>
<!-- wp:paragraph {"metadata":{"name":"<?php esc_attr_e( 'Introduction', 'newspack-block-theme' ); ?>"},"fontSize":"large"} -->
<p class="has-large-font-size"><?php esc_html_e( '[Ten] stories from [2026] to read, or to read again.', 'newspack-block-theme' ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Opening story: choose 1', 'newspack-block-theme' ); ?>"},"specificMode":true,"postsToShow":1,"align":"wide","style":{"spacing":{"margin":{"top":"var:preset|spacing|60"}}}} -->
<!-- wp:newspack-blocks/content-loop-item {"layout":{"type":"default"}} -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|30"}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group"><!-- wp:post-featured-image {"isLink":true,"align":"wide","aspectRatio":"16/9","style":{"spacing":{"margin":{"bottom":"0"}}}} /-->

<!-- wp:post-title {"isLink":true,"fontSize":"xxxx-large"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":40,"fontSize":"large"} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Byline and month', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":{"top":"0","left":"var:preset|spacing|30"}}},"textColor":"contrast-3","fontSize":"x-small","layout":{"type":"flex","flexWrap":"wrap"}} -->
<div class="wp-block-group has-contrast-3-color has-text-color has-x-small-font-size"><!-- wp:newspack/byline {"fontSize":"x-small"} /-->

<!-- wp:post-date {"format":"F Y","metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->

<!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Stories without pictures: choose 4', 'newspack-block-theme' ); ?>"},"specificMode":true,"postsToShow":4,"align":"wide","style":{"spacing":{"margin":{"top":"var:preset|spacing|80"},"padding":{"top":"var:preset|spacing|80"}}}} -->
<!-- wp:newspack-blocks/content-loop-item {"className":"is-style-borders","style":{"spacing":{"blockGap":"var:preset|spacing|60"}},"layout":{"type":"default"}} -->
<!-- wp:columns {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":{"top":"var:preset|spacing|20","left":"var:preset|spacing|50"}}}} -->
<div class="wp-block-columns"><!-- wp:column {"metadata":{"name":"<?php esc_attr_e( 'Headline', 'newspack-block-theme' ); ?>"},"width":"66.66%"} -->
<div class="wp-block-column" style="flex-basis:66.66%"><!-- wp:post-title {"isLink":true,"fontSize":"xx-large"} /--></div>
<!-- /wp:column -->

<!-- wp:column {"metadata":{"name":"<?php esc_attr_e( 'Summary', 'newspack-block-theme' ); ?>"},"width":"33.33%","style":{"spacing":{"blockGap":"var:preset|spacing|20","padding":{"top":"var:preset|spacing|20"}},"@mobile":{"spacing":{"padding":{"top":"0"}}}}} -->
<div class="wp-block-column" style="padding-top:var(--wp--preset--spacing--20);flex-basis:33.33%"><!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":30,"fontSize":"small"} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Byline and month', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":{"top":"0","left":"var:preset|spacing|30"}}},"textColor":"contrast-3","fontSize":"x-small","layout":{"type":"flex","flexWrap":"wrap"}} -->
<div class="wp-block-group has-contrast-3-color has-text-color has-x-small-font-size"><!-- wp:newspack/byline {"fontSize":"x-small"} /-->

<!-- wp:post-date {"format":"F Y","metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->

<!-- wp:columns {"metadata":{"name":"<?php esc_attr_e( 'Stories around the donation request', 'newspack-block-theme' ); ?>"},"align":"wide","style":{"spacing":{"blockGap":{"top":"var:preset|spacing|80","left":"var:preset|spacing|50"},"margin":{"top":"var:preset|spacing|80"},"padding":{"top":"var:preset|spacing|80"}}}} -->
<div class="wp-block-columns alignwide" style="margin-top:var(--wp--preset--spacing--80);padding-top:var(--wp--preset--spacing--80)"><!-- wp:column {"metadata":{"name":"<?php esc_attr_e( 'First stories', 'newspack-block-theme' ); ?>"}} -->
<div class="wp-block-column"><!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Stories before the request: choose 2', 'newspack-block-theme' ); ?>"},"specificMode":true,"postsToShow":2} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|80"}}} -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3","style":{"spacing":{"margin":{"bottom":"0"}}}} /-->

<!-- wp:post-title {"isLink":true,"fontSize":"large"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":20,"fontSize":"small"} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Byline and month', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":{"top":"0","left":"var:preset|spacing|30"}}},"textColor":"contrast-3","fontSize":"x-small","layout":{"type":"flex","flexWrap":"wrap"}} -->
<div class="wp-block-group has-contrast-3-color has-text-color has-x-small-font-size"><!-- wp:newspack/byline {"fontSize":"x-small"} /-->

<!-- wp:post-date {"format":"F Y","metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop --></div>
<!-- /wp:column -->

<!-- wp:column {"metadata":{"name":"<?php esc_attr_e( 'Request', 'newspack-block-theme' ); ?>"}} -->
<div class="wp-block-column"><!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Donation request', 'newspack-block-theme' ); ?>"},"style":{"dimensions":{"minHeight":"100%"},"spacing":{"blockGap":"var:preset|spacing|60","padding":{"top":"var:preset|spacing|60","right":"var:preset|spacing|30","bottom":"var:preset|spacing|60","left":"var:preset|spacing|30"}}},"backgroundColor":"accent-3","textColor":"contrast","newspackDark":{"keepLight":true},"layout":{"type":"flex","orientation":"vertical","justifyContent":"stretch","verticalAlignment":"center"}} -->
<div class="wp-block-group has-contrast-color has-accent-3-background-color has-text-color has-background" style="min-height:100%;padding-top:var(--wp--preset--spacing--60);padding-right:var(--wp--preset--spacing--30);padding-bottom:var(--wp--preset--spacing--60);padding-left:var(--wp--preset--spacing--30)"><!-- wp:heading {"fontSize":"xxxx-large"} -->
<h2 class="wp-block-heading has-xxxx-large-font-size"><?php esc_html_e( 'Help pay for the next ones', 'newspack-block-theme' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Request and form', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|40"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:paragraph {"fontSize":"large"} -->
<p class="has-large-font-size"><?php esc_html_e( 'Each of these stories took time to report. If one of them mattered to you, a gift of any size helps.', 'newspack-block-theme' ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:newspack-blocks/donate {"className":"is-style-modern"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:column -->

<!-- wp:column {"metadata":{"name":"<?php esc_attr_e( 'More stories', 'newspack-block-theme' ); ?>"}} -->
<div class="wp-block-column"><!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Stories after the request: choose 2', 'newspack-block-theme' ); ?>"},"specificMode":true,"postsToShow":2} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|80"}}} -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3","style":{"spacing":{"margin":{"bottom":"0"}}}} /-->

<!-- wp:post-title {"isLink":true,"fontSize":"large"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":20,"fontSize":"small"} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Byline and month', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":{"top":"0","left":"var:preset|spacing|30"}}},"textColor":"contrast-3","fontSize":"x-small","layout":{"type":"flex","flexWrap":"wrap"}} -->
<div class="wp-block-group has-contrast-3-color has-text-color has-x-small-font-size"><!-- wp:newspack/byline {"fontSize":"x-small"} /-->

<!-- wp:post-date {"format":"F Y","metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->

<!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Last story: choose 1', 'newspack-block-theme' ); ?>"},"specificMode":true,"postsToShow":1,"align":"wide","style":{"spacing":{"margin":{"top":"var:preset|spacing|80"},"padding":{"top":"var:preset|spacing|80","bottom":"var:preset|spacing|80"}}}} -->
<!-- wp:newspack-blocks/content-loop-item {"layout":{"type":"default"}} -->
<!-- wp:columns {"verticalAlignment":"bottom","metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":{"top":"var:preset|spacing|30","left":"var:preset|spacing|50"}}}} -->
<div class="wp-block-columns are-vertically-aligned-bottom"><!-- wp:column {"metadata":{"name":"<?php esc_attr_e( 'Picture', 'newspack-block-theme' ); ?>"},"verticalAlignment":"bottom","width":"66.66%"} -->
<div class="wp-block-column is-vertically-aligned-bottom" style="flex-basis:66.66%"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3","style":{"spacing":{"margin":{"bottom":"0"}}}} /--></div>
<!-- /wp:column -->

<!-- wp:column {"metadata":{"name":"<?php esc_attr_e( 'Headline and summary', 'newspack-block-theme' ); ?>"},"verticalAlignment":"bottom","width":"33.33%","style":{"spacing":{"blockGap":"var:preset|spacing|20"}}} -->
<div class="wp-block-column is-vertically-aligned-bottom" style="flex-basis:33.33%"><!-- wp:post-title {"isLink":true,"fontSize":"xx-large"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":30,"fontSize":"small"} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Byline and month', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":{"top":"0","left":"var:preset|spacing|30"}}},"textColor":"contrast-3","fontSize":"x-small","layout":{"type":"flex","flexWrap":"wrap"}} -->
<div class="wp-block-group has-contrast-3-color has-text-color has-x-small-font-size"><!-- wp:newspack/byline {"fontSize":"x-small"} /-->

<!-- wp:post-date {"format":"F Y","metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->
