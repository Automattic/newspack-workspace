<?php
/**
 * Content Loop v2 pattern: Lead story over image with headlines.
 *
 * @package Newspack_Content_Blocks
 */

return [
	'title'         => __( 'Lead story over image with headlines', 'newspack-content-blocks' ),
	'categories'    => [ 'newspack-content-loop-v2' ],
	'viewportWidth' => 1280,
	'content'       => '<!-- wp:columns -->
<div class="wp-block-columns"><!-- wp:column {"width":"66.66%"} -->
<div class="wp-block-column" style="flex-basis:66.66%"><!-- wp:newspack-blocks/content-loop {"postsToShow":1} -->
<!-- wp:newspack-blocks/content-loop-item -->
<!-- wp:cover {"useFeaturedImage":true,"dimRatio":50,"isUserOverlayColor":true,"minHeight":55,"minHeightUnit":"vh","contentPosition":"bottom left","style":{"elements":{"heading":{"color":{"text":"inherit"}}}}} -->
<div class="wp-block-cover has-custom-content-position is-position-bottom-left" style="min-height:55vh"><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><div class="wp-block-cover__inner-container"><!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels {"style":{"elements":{"link":{"color":{"text":"inherit"}}}}} /-->

<!-- wp:post-title {"isLink":true,"style":{"elements":{"link":{"color":{"text":"inherit"}}}},"fontSize":"xx-large"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"fontSize":"small","layout":{"type":"flex","flexWrap":"nowrap","verticalAlignment":"center"}} -->
<div class="wp-block-group has-small-font-size"><!-- wp:newspack/avatar /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"var(--wp--custom--spacing--10)"}},"layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor-byline {"style":{"color":{"text":"inherit"},"elements":{"link":{"color":{"text":"inherit"}}}}} /-->

<!-- wp:newspack/byline {"style":{"color":{"text":"inherit"},"elements":{"link":{"color":{"text":"inherit"}}}}} /-->

<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}},"style":{"color":{"text":"inherit"},"elements":{"link":{"color":{"text":"inherit"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div></div>
<!-- /wp:cover -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop --></div>
<!-- /wp:column -->

<!-- wp:column {"width":"33.33%"} -->
<div class="wp-block-column" style="flex-basis:33.33%"><!-- wp:newspack-blocks/content-loop -->
<!-- wp:newspack-blocks/content-loop-item -->
<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"x-large"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"fontSize":"small","layout":{"type":"flex","flexWrap":"nowrap","verticalAlignment":"center"}} -->
<div class="wp-block-group has-small-font-size"><!-- wp:newspack/avatar /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"var(--wp--custom--spacing--10)"}},"layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor-byline /-->

<!-- wp:newspack/byline /-->

<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->',
];
