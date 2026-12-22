<?php
/**
 * The Content Loop v2 blocks that stand in for this plugin's own v1 blocks, in
 * the homepage and elections patterns and the starter homepages, where v2 is
 * available, keyed by the v1 block markup. A block the Homepage Posts patterns
 * of newspack-content-blocks also use has its v2 block there, in
 * src/block-patterns/homepage-posts-v2.php. Each is what Convert to New Content
 * Loop makes of that v1 block, adjusted where the result would not look like
 * v1: side-by-side columns drop the bottom margin the theme would add between
 * posts, and four and five column grids are wider per column so phones show
 * one.
 *
 * @package Newspack
 */

return [
	'<!-- wp:newspack-blocks/homepage-articles {"showExcerpt":false,"showAuthor":false,"postLayout":"grid","columns":4,"postsToShow":4,"authors":[],"categories":[],"tags":[],"tagExclusions":[],"specificPosts":[],"typeScale":2} /-->' => '<!-- wp:newspack-blocks/content-loop {"postsToShow":4} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|50"},"@mobile":{"layout":{"columnCount":1}},"@tablet":{"layout":{"columnCount":2}}},"layout":{"type":"grid","columnCount":4}} -->
<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3","style":{"spacing":{"margin":{"bottom":"var:preset|spacing|30"}}}} /-->

<!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"small"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0.25rem"}},"fontSize":"x-small","layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group has-x-small-font-size"><!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->',
	'<!-- wp:newspack-blocks/homepage-articles {"className":"is-style-borders","excerptLength":12,"showImage":false,"showAuthor":false,"showAvatar":false,"postsToShow":7,"mediaPosition":"left","typeScale":2,"imageScale":1} /-->' => '<!-- wp:newspack-blocks/content-loop {"postsToShow":7} -->
<!-- wp:newspack-blocks/content-loop-item {"className":"is-style-borders","style":{"spacing":{"blockGap":"var:preset|spacing|30"}}} -->
<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"small"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":12,"fontSize":"small"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0.25rem"}},"fontSize":"x-small","layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group has-x-small-font-size"><!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->',
	'<!-- wp:newspack-blocks/homepage-articles {"showExcerpt":false,"showAuthor":false,"postLayout":"grid","columns":5,"postsToShow":5,"authors":[],"categories":[],"tags":[],"tagExclusions":[],"specificPosts":[],"typeScale":2} /-->' => '<!-- wp:newspack-blocks/content-loop {"postsToShow":5} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|50"},"@mobile":{"layout":{"columnCount":1}},"@tablet":{"layout":{"columnCount":2}}},"layout":{"type":"grid","columnCount":5}} -->
<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3","style":{"spacing":{"margin":{"bottom":"var:preset|spacing|30"}}}} /-->

<!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"small"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0.25rem"}},"fontSize":"x-small","layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group has-x-small-font-size"><!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->',
	'<!-- wp:newspack-blocks/homepage-articles {"showAuthor":false,"postsToShow":1,"mediaPosition":"right","typeScale":7} /-->' => '<!-- wp:newspack-blocks/content-loop {"postsToShow":1} -->
<!-- wp:newspack-blocks/content-loop-item -->
<!-- wp:columns {"isStackedOnMobile":false,"style":{"spacing":{"blockGap":{"left":"var:preset|spacing|30"},"margin":{"bottom":"0"}}}} -->
<div class="wp-block-columns is-not-stacked-on-mobile" style="margin-bottom:0"><!-- wp:column {"width":"50%"} -->
<div class="wp-block-column" style="flex-basis:50%"><!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"xxx-large"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"fontSize":"large"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0.25rem"}},"fontSize":"small","layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group has-small-font-size"><!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:column -->

<!-- wp:column {"width":"50%"} -->
<div class="wp-block-column" style="flex-basis:50%"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3"} /--></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->',
	'<!-- wp:newspack-blocks/homepage-articles {"showExcerpt":false,"showAvatar":false,"postLayout":"grid"} /-->' => '<!-- wp:newspack-blocks/content-loop -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|50"},"@mobile":{"layout":{"columnCount":1}}},"layout":{"type":"grid","columnCount":3}} -->
<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3","style":{"spacing":{"margin":{"bottom":"var:preset|spacing|30"}}}} /-->

<!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"large"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0.25rem"}},"fontSize":"small","layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group has-small-font-size"><!-- wp:newspack/byline /-->

<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->',
	'<!-- wp:newspack-blocks/homepage-articles {"showExcerpt":false,"showAvatar":false,"postLayout":"grid","columns":4,"postsToShow":4,"typeScale":3} /-->' => '<!-- wp:newspack-blocks/content-loop {"postsToShow":4} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|50"},"@mobile":{"layout":{"columnCount":1}},"@tablet":{"layout":{"columnCount":2}}},"layout":{"type":"grid","columnCount":4}} -->
<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3","style":{"spacing":{"margin":{"bottom":"var:preset|spacing|30"}}}} /-->

<!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"medium"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0.25rem"}},"fontSize":"x-small","layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group has-x-small-font-size"><!-- wp:newspack/byline /-->

<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->',
	'<!-- wp:newspack-blocks/homepage-articles {"showExcerpt":false,"showAvatar":false,"postLayout":"grid","postsToShow":9,"mediaPosition":"left","typeScale":2,"imageScale":1} /-->' => '<!-- wp:newspack-blocks/content-loop {"postsToShow":9} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|50"},"@mobile":{"layout":{"columnCount":1}}},"layout":{"type":"grid","columnCount":3}} -->
<!-- wp:columns {"isStackedOnMobile":false,"style":{"spacing":{"blockGap":{"left":"var:preset|spacing|30"},"margin":{"bottom":"0"}}}} -->
<div class="wp-block-columns is-not-stacked-on-mobile" style="margin-bottom:0"><!-- wp:column {"width":"25%"} -->
<div class="wp-block-column" style="flex-basis:25%"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3"} /--></div>
<!-- /wp:column -->

<!-- wp:column {"width":"75%"} -->
<div class="wp-block-column" style="flex-basis:75%"><!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"small"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0.25rem"}},"fontSize":"x-small","layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group has-x-small-font-size"><!-- wp:newspack/byline /-->

<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->',
	'<!-- wp:newspack-blocks/homepage-articles {"excerptLength":25,"showImage":false,"showAvatar":false,"postLayout":"grid","postsToShow":6,"typeScale":3,"imageScale":1} /-->' => '<!-- wp:newspack-blocks/content-loop {"postsToShow":6} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|50"},"@mobile":{"layout":{"columnCount":1}}},"layout":{"type":"grid","columnCount":3}} -->
<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"medium"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":25,"fontSize":"small"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0.25rem"}},"fontSize":"x-small","layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group has-x-small-font-size"><!-- wp:newspack/byline /-->

<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->',
	'<!-- wp:newspack-blocks/homepage-articles {"excerptLength":30,"showAvatar":false,"postsToShow":1,"mediaPosition":"left","typeScale":6,"imageScale":4} /-->' => '<!-- wp:newspack-blocks/content-loop {"postsToShow":1} -->
<!-- wp:newspack-blocks/content-loop-item -->
<!-- wp:columns {"isStackedOnMobile":false,"style":{"spacing":{"blockGap":{"left":"var:preset|spacing|30"},"margin":{"bottom":"0"}}}} -->
<div class="wp-block-columns is-not-stacked-on-mobile" style="margin-bottom:0"><!-- wp:column {"width":"75%"} -->
<div class="wp-block-column" style="flex-basis:75%"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3"} /--></div>
<!-- /wp:column -->

<!-- wp:column {"width":"25%"} -->
<div class="wp-block-column" style="flex-basis:25%"><!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"xx-large"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":30} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0.25rem"}},"fontSize":"small","layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group has-small-font-size"><!-- wp:newspack/byline /-->

<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->',
	'<!-- wp:newspack-blocks/homepage-articles {"showExcerpt":false,"minHeight":75,"showAvatar":false,"postsToShow":1,"mediaPosition":"behind","typeScale":8} /-->' => '<!-- wp:newspack-blocks/content-loop {"postsToShow":1} -->
<!-- wp:newspack-blocks/content-loop-item -->
<!-- wp:cover {"useFeaturedImage":true,"dimRatio":50,"isUserOverlayColor":true,"minHeight":75,"minHeightUnit":"vh","contentPosition":"bottom left","style":{"spacing":{"padding":{"top":"var:preset|spacing|50","right":"var:preset|spacing|50","bottom":"var:preset|spacing|50","left":"var:preset|spacing|50"}},"elements":{"heading":{"color":{"text":"inherit"}}},"@mobile":{"spacing":{"padding":{"top":"var:preset|spacing|30","right":"var:preset|spacing|30","bottom":"var:preset|spacing|30","left":"var:preset|spacing|30"}}},"@tablet":{"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}}}} -->
<div class="wp-block-cover has-custom-content-position is-position-bottom-left" style="padding-top:var(--wp--preset--spacing--50);padding-right:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--50);padding-left:var(--wp--preset--spacing--50);min-height:75vh"><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><div class="wp-block-cover__inner-container"><!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels {"style":{"elements":{"link":{"color":{"text":"inherit"}}}}} /-->

<!-- wp:post-title {"isLink":true,"style":{"elements":{"link":{"color":{"text":"inherit"}}}},"fontSize":"xxxx-large"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0.25rem"}},"fontSize":"small","layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group has-small-font-size"><!-- wp:newspack/byline {"style":{"color":{"text":"inherit"},"elements":{"link":{"color":{"text":"inherit"}}}}} /-->

<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}},"style":{"color":{"text":"inherit"},"elements":{"link":{"color":{"text":"inherit"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div></div>
<!-- /wp:cover -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->',
	'<!-- wp:newspack-blocks/homepage-articles {"className":"is-style-borders","showExcerpt":false,"showDate":false,"showImage":false,"showAuthor":false,"mediaPosition":"right","typeScale":2} /-->' => '<!-- wp:newspack-blocks/content-loop -->
<!-- wp:newspack-blocks/content-loop-item {"className":"is-style-borders","style":{"spacing":{"blockGap":"var:preset|spacing|30"}}} -->
<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"small"} /--></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->',
	'<!-- wp:newspack-blocks/homepage-articles {"showExcerpt":false,"postsToShow":1} /-->' => '<!-- wp:newspack-blocks/content-loop {"postsToShow":1} -->
<!-- wp:newspack-blocks/content-loop-item -->
<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3","style":{"spacing":{"margin":{"bottom":"var:preset|spacing|30"}}}} /-->

<!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"large"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"fontSize":"small","layout":{"type":"flex","flexWrap":"nowrap","verticalAlignment":"center"}} -->
<div class="wp-block-group has-small-font-size"><!-- wp:newspack/avatar /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0.25rem"}},"layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group"><!-- wp:newspack/byline /-->

<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->',
	'<!-- wp:newspack-blocks/homepage-articles {"showExcerpt":false,"showDate":false,"showImage":false,"showAuthor":false} /-->' => '<!-- wp:newspack-blocks/content-loop -->
<!-- wp:newspack-blocks/content-loop-item -->
<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"large"} /--></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->',
	'<!-- wp:newspack-blocks/homepage-articles {"showDate":false,"showAuthor":false,"postLayout":"grid","typeScale":2,"sectionHeader":"FULL ELECTION COVERAGE"} /-->' => '<!-- wp:newspack-blocks/content-loop -->
<!-- wp:heading {"style":{"typography":{"fontWeight":"400"}},"fontSize":"medium"} -->
<h2 class="wp-block-heading has-medium-font-size" style="font-weight:400">FULL ELECTION COVERAGE</h2>
<!-- /wp:heading -->

<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|50"},"@mobile":{"layout":{"columnCount":1}}},"layout":{"type":"grid","columnCount":3}} -->
<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3","style":{"spacing":{"margin":{"bottom":"var:preset|spacing|30"}}}} /-->

<!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"level":3,"isLink":true,"fontSize":"small"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"fontSize":"small"} /--></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->',
	'<!-- wp:newspack-blocks/homepage-articles {"showExcerpt":false,"imageShape":"square","showAvatar":false,"mediaPosition":"left","typeScale":2,"imageScale":1} /-->' => '<!-- wp:newspack-blocks/content-loop -->
<!-- wp:newspack-blocks/content-loop-item -->
<!-- wp:columns {"isStackedOnMobile":false,"style":{"spacing":{"blockGap":{"left":"var:preset|spacing|30"},"margin":{"bottom":"0"}}}} -->
<div class="wp-block-columns is-not-stacked-on-mobile" style="margin-bottom:0"><!-- wp:column {"width":"25%"} -->
<div class="wp-block-column" style="flex-basis:25%"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"1"} /--></div>
<!-- /wp:column -->

<!-- wp:column {"width":"75%"} -->
<div class="wp-block-column" style="flex-basis:75%"><!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"small"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0.25rem"}},"fontSize":"x-small","layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group has-x-small-font-size"><!-- wp:newspack/byline /-->

<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->',
	'<!-- wp:newspack-blocks/homepage-articles {"showExcerpt":false,"imageShape":"square","mediaPosition":"left","typeScale":2,"imageScale":1} /-->' => '<!-- wp:newspack-blocks/content-loop -->
<!-- wp:newspack-blocks/content-loop-item -->
<!-- wp:columns {"isStackedOnMobile":false,"style":{"spacing":{"blockGap":{"left":"var:preset|spacing|30"},"margin":{"bottom":"0"}}}} -->
<div class="wp-block-columns is-not-stacked-on-mobile" style="margin-bottom:0"><!-- wp:column {"width":"25%"} -->
<div class="wp-block-column" style="flex-basis:25%"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"1"} /--></div>
<!-- /wp:column -->

<!-- wp:column {"width":"75%"} -->
<div class="wp-block-column" style="flex-basis:75%"><!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"small"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"fontSize":"x-small","layout":{"type":"flex","flexWrap":"nowrap","verticalAlignment":"center"}} -->
<div class="wp-block-group has-x-small-font-size"><!-- wp:newspack/avatar /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0.25rem"}},"layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group"><!-- wp:newspack/byline /-->

<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->',
	'<!-- wp:newspack-blocks/homepage-articles {"className":"is-style-borders","showExcerpt":false,"showAuthor":false,"postsToShow":1,"typeScale":3,"imageScale":1} /-->' => '<!-- wp:newspack-blocks/content-loop {"postsToShow":1} -->
<!-- wp:newspack-blocks/content-loop-item {"className":"is-style-borders","style":{"spacing":{"blockGap":"var:preset|spacing|30"}}} -->
<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3","style":{"spacing":{"margin":{"bottom":"var:preset|spacing|30"}}}} /-->

<!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"medium"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0.25rem"}},"fontSize":"x-small","layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group has-x-small-font-size"><!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->

<!-- wp:separator {"className":"is-style-wide","style":{"spacing":{"margin":{"top":"var:preset|spacing|30"}}}} -->
<hr class="wp-block-separator has-alpha-channel-opacity is-style-wide" style="margin-top:var(--wp--preset--spacing--30)"/>
<!-- /wp:separator -->
<!-- /wp:newspack-blocks/content-loop -->',
	'<!-- wp:newspack-blocks/homepage-articles {"className":"is-style-borders","showExcerpt":false,"showAuthor":false,"showAvatar":false,"mediaPosition":"left","typeScale":2,"imageScale":1} /-->' => '<!-- wp:newspack-blocks/content-loop {"style":{"spacing":{"margin":{"top":"var:preset|spacing|30"}}}} -->
<!-- wp:newspack-blocks/content-loop-item {"className":"is-style-borders","style":{"spacing":{"blockGap":"var:preset|spacing|30"}}} -->
<!-- wp:columns {"isStackedOnMobile":false,"style":{"spacing":{"blockGap":{"left":"var:preset|spacing|30"},"margin":{"bottom":"0"}}}} -->
<div class="wp-block-columns is-not-stacked-on-mobile" style="margin-bottom:0"><!-- wp:column {"width":"25%"} -->
<div class="wp-block-column" style="flex-basis:25%"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3"} /--></div>
<!-- /wp:column -->

<!-- wp:column {"width":"75%"} -->
<div class="wp-block-column" style="flex-basis:75%"><!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"small"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0.25rem"}},"fontSize":"x-small","layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group has-x-small-font-size"><!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->',
	'<!-- wp:newspack-blocks/homepage-articles {"className":"is-style-borders","showExcerpt":false,"showImage":false,"showAuthor":false,"showAvatar":false,"postsToShow":1,"mediaPosition":"left","imageScale":1} /-->' => '<!-- wp:newspack-blocks/content-loop {"postsToShow":1} -->
<!-- wp:newspack-blocks/content-loop-item {"className":"is-style-borders","style":{"spacing":{"blockGap":"var:preset|spacing|30"}}} -->
<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"large"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0.25rem"}},"fontSize":"small","layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group has-small-font-size"><!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->

<!-- wp:separator {"className":"is-style-wide","style":{"spacing":{"margin":{"top":"var:preset|spacing|30"}}}} -->
<hr class="wp-block-separator has-alpha-channel-opacity is-style-wide" style="margin-top:var(--wp--preset--spacing--30)"/>
<!-- /wp:separator -->
<!-- /wp:newspack-blocks/content-loop -->',
	'<!-- wp:newspack-blocks/homepage-articles {"className":"is-style-borders","showExcerpt":false,"showImage":false,"showAuthor":false,"showAvatar":false,"mediaPosition":"left","typeScale":3,"imageScale":1} /-->' => '<!-- wp:newspack-blocks/content-loop {"style":{"spacing":{"margin":{"top":"var:preset|spacing|30"}}}} -->
<!-- wp:newspack-blocks/content-loop-item {"className":"is-style-borders","style":{"spacing":{"blockGap":"var:preset|spacing|30"}}} -->
<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"medium"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0.25rem"}},"fontSize":"x-small","layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group has-x-small-font-size"><!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->',
];
