<?php
/**
 * Title: Local front page
 * Slug: newspack-block-theme/page-front-page
 * Categories: newspack-block-theme-pages
 * Keywords: homepage, home, news, local, headlines, sections, full page
 * Block Types: core/post-content
 * Post Types: page
 * Viewport Width: 1400
 * Description: For a newsroom that publishes a few stories a day. Your newest story leads, the next ones follow by themselves, and three sections wait for a category each. Works with 6 stories and is full with 15.
 *
 * @package Newspack_Block_Theme
 */

?>
<!-- wp:columns {"metadata":{"name":"<?php esc_attr_e( 'Top stories', 'newspack-block-theme' ); ?>"},"align":"wide","style":{"spacing":{"blockGap":{"top":"var:preset|spacing|60","left":"var:preset|spacing|50"}}}} -->
<div class="wp-block-columns alignwide"><!-- wp:column {"width":"66.66%","style":{"spacing":{"blockGap":"var:preset|spacing|20"}}} -->
<div class="wp-block-column" style="flex-basis:66.66%"><!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Lead story: your newest, or choose one', 'newspack-block-theme' ); ?>"},"postsToShow":1} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|50"}},"layout":{"type":"default"}} -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Photo with headline box', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"0"}},"layout":{"type":"grid","columnCount":12}} -->
<div class="wp-block-group"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3","style":{"spacing":{"margin":{"bottom":"0"}},"layout":{"columnStart":1,"columnSpan":12,"rowStart":1,"rowSpan":12},"@mobile":{"layout":{"rowSpan":1}}}} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Headline box', 'newspack-block-theme' ); ?>"},"backgroundColor":"base","style":{"spacing":{"padding":{"top":"var:preset|spacing|40","right":"0","bottom":"0","left":"0"}},"layout":{"columnStart":1,"columnSpan":8,"rowStart":12,"rowSpan":1},"@mobile":{"spacing":{"padding":{"top":"var:preset|spacing|30"}},"layout":{"columnSpan":12,"rowStart":2}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group has-base-background-color has-background" style="padding-top:var(--wp--preset--spacing--40);padding-right:0;padding-bottom:0;padding-left:0"><!-- wp:group {"style":{"spacing":{"blockGap":"0"}},"layout":{"type":"flex","flexWrap":"nowrap","verticalAlignment":"top"}} -->
<div class="wp-block-group"><!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Headline and summary', 'newspack-block-theme' ); ?>"},"style":{"layout":{"selfStretch":"fill","flexSize":null},"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-title {"isLink":true,"fontSize":"x-large"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":30,"fontSize":"small"} /-->

<!-- wp:newspack/byline {"textColor":"contrast-2","style":{"elements":{"link":{"color":{"text":"var:preset|color|contrast-2"}}}},"fontSize":"x-small"} /--></div>
<!-- /wp:group -->

<!-- wp:spacer {"height":"0px","width":"0px","style":{"layout":{"selfStretch":"fixed","flexSize":"2rem"}},"metadata":{"name":"<?php esc_attr_e( 'Space between text and photo (not on phones)', 'newspack-block-theme' ); ?>","blockVisibility":{"viewport":{"mobile":false}}}} -->
<div style="height:0px;width:0px" aria-hidden="true" class="wp-block-spacer"></div>
<!-- /wp:spacer --></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop --></div>
<!-- /wp:column -->

<!-- wp:column {"width":"33.33%","style":{"spacing":{"blockGap":"var:preset|spacing|20"}}} -->
<div class="wp-block-column" style="flex-basis:33.33%"><!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Latest news', 'newspack-block-theme' ); ?>"},"postsToShow":4} -->
<!-- wp:heading {"fontSize":"large","style":{"spacing":{"margin":{"top":"0"}}}} -->
<h2 class="wp-block-heading has-large-font-size" style="margin-top:0"><?php esc_html_e( 'Latest', 'newspack-block-theme' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:newspack-blocks/content-loop-item {"className":"is-style-borders","style":{"spacing":{"blockGap":"var:preset|spacing|30"}},"layout":{"type":"default"}} -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-title {"level":3,"isLink":true,"fontSize":"medium"} /-->

<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}},"format":"human-diff","textColor":"contrast-2","fontSize":"x-small"} /--></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->

<!-- wp:columns {"metadata":{"name":"<?php esc_attr_e( 'More of today', 'newspack-block-theme' ); ?>"},"align":"wide","style":{"spacing":{"margin":{"top":"var:preset|spacing|70"},"blockGap":{"top":"var:preset|spacing|50","left":"var:preset|spacing|50"}}}} -->
<div class="wp-block-columns alignwide" style="margin-top:var(--wp--preset--spacing--70)"><!-- wp:column {"width":"50%","style":{"spacing":{"blockGap":"var:preset|spacing|50"}}} -->
<div class="wp-block-column" style="flex-basis:50%"><!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Large story', 'newspack-block-theme' ); ?>"},"postsToShow":1} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|50"}},"layout":{"type":"default"}} -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"3/2"} /-->

<!-- wp:post-title {"isLink":true,"fontSize":"large"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":30,"fontSize":"small"} /-->

<!-- wp:newspack/byline {"textColor":"contrast-2","style":{"elements":{"link":{"color":{"text":"var:preset|color|contrast-2"}}}},"fontSize":"x-small"} /--></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop --></div>
<!-- /wp:column -->

<!-- wp:column {"width":"50%","style":{"spacing":{"blockGap":"var:preset|spacing|50"}}} -->
<div class="wp-block-column" style="flex-basis:50%"><!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Two small stories', 'newspack-block-theme' ); ?>"},"postsToShow":2} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|50"}},"layout":{"type":"grid","columnCount":2,"minimumColumnWidth":"10rem"}} -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"3/2"} /-->

<!-- wp:post-title {"isLink":true,"fontSize":"medium"} /-->

<!-- wp:newspack/byline {"textColor":"contrast-2","style":{"elements":{"link":{"color":{"text":"var:preset|color|contrast-2"}}}},"fontSize":"x-small"} /--></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Newsletter sign-up: choose a list', 'newspack-block-theme' ); ?>"},"className":"is-style-section-accent","style":{"spacing":{"blockGap":"var:preset|spacing|30"}},"layout":{"type":"default"}} -->
<div class="wp-block-group is-style-section-accent"><!-- wp:heading {"fontSize":"large"} -->
<h2 class="wp-block-heading has-large-font-size"><?php esc_html_e( '[Your town] in your inbox every morning', 'newspack-block-theme' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:newspack-newsletters/subscribe {"label":"<?php esc_attr_e( 'Sign up', 'newspack-block-theme' ); ?>","className":"is-style-modern"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->

<!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Headlines only: choose a category', 'newspack-block-theme' ); ?>"},"postsToShow":3,"align":"wide","className":"is-style-ruled","style":{"spacing":{"margin":{"top":"var:preset|spacing|70"}}}} -->
<!-- wp:heading {"fontSize":"x-large"} -->
<h2 class="wp-block-heading has-x-large-font-size"><?php esc_html_e( '[Schools]', 'newspack-block-theme' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|50"},"@tablet":{"layout":{"columnCount":1}},"@mobile":{"layout":{"columnCount":1}}},"layout":{"type":"grid","columnCount":3}} -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-title {"level":3,"isLink":true,"fontSize":"large"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":30,"fontSize":"small"} /-->

<!-- wp:newspack/byline {"textColor":"contrast-2","style":{"elements":{"link":{"color":{"text":"var:preset|color|contrast-2"}}}},"fontSize":"x-small"} /--></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->

<!-- wp:columns {"metadata":{"name":"<?php esc_attr_e( 'Two sections', 'newspack-block-theme' ); ?>"},"align":"wide","style":{"spacing":{"margin":{"top":"var:preset|spacing|70"},"blockGap":{"top":"var:preset|spacing|50","left":"var:preset|spacing|50"}}}} -->
<div class="wp-block-columns alignwide" style="margin-top:var(--wp--preset--spacing--70)"><!-- wp:column {"width":"50%","style":{"spacing":{"blockGap":"var:preset|spacing|20"}}} -->
<div class="wp-block-column" style="flex-basis:50%"><!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Section: choose a category', 'newspack-block-theme' ); ?>"},"postsToShow":2,"className":"is-style-compact"} -->
<!-- wp:heading {"fontSize":"x-large"} -->
<h2 class="wp-block-heading has-x-large-font-size"><?php esc_html_e( '[Business]', 'newspack-block-theme' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:newspack-blocks/content-loop-item {"className":"is-style-borders","style":{"spacing":{"blockGap":"var:preset|spacing|30"}},"layout":{"type":"default"}} -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|30"}},"layout":{"type":"flex","flexWrap":"nowrap","verticalAlignment":"top"}} -->
<div class="wp-block-group"><!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Text', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-title {"level":3,"isLink":true,"fontSize":"medium"} /-->

<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}},"textColor":"contrast-2","fontSize":"x-small"} /--></div>
<!-- /wp:group -->

<!-- wp:post-featured-image {"isLink":true,"aspectRatio":"1","width":"96px","style":{"spacing":{"margin":{"bottom":"0"}}}} /--></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop --></div>
<!-- /wp:column -->

<!-- wp:column {"width":"50%","style":{"spacing":{"blockGap":"var:preset|spacing|20"}}} -->
<div class="wp-block-column" style="flex-basis:50%"><!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Section: choose another category', 'newspack-block-theme' ); ?>"},"postsToShow":2,"className":"is-style-compact"} -->
<!-- wp:heading {"fontSize":"x-large"} -->
<h2 class="wp-block-heading has-x-large-font-size"><?php esc_html_e( '[Sports]', 'newspack-block-theme' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:newspack-blocks/content-loop-item {"className":"is-style-borders","style":{"spacing":{"blockGap":"var:preset|spacing|30"}},"layout":{"type":"default"}} -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|30"}},"layout":{"type":"flex","flexWrap":"nowrap","verticalAlignment":"top"}} -->
<div class="wp-block-group"><!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Text', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-title {"level":3,"isLink":true,"fontSize":"medium"} /-->

<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}},"textColor":"contrast-2","fontSize":"x-small"} /--></div>
<!-- /wp:group -->

<!-- wp:post-featured-image {"isLink":true,"aspectRatio":"1","width":"96px","style":{"spacing":{"margin":{"bottom":"0"}}}} /--></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
