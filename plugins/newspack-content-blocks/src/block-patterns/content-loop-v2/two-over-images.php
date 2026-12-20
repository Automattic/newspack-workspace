<?php
/**
 * Content Loop v2 pattern: Two stories over images.
 *
 * @package Newspack_Content_Blocks
 */

return [
	'title'         => __( 'Two stories over images', 'newspack-content-blocks' ),
	'categories'    => [ 'newspack-content-loop-v2' ],
	'blockTypes'    => [ 'newspack-blocks/content-loop' ],
	'viewportWidth' => 1000,
	'content'       => '<!-- wp:newspack-blocks/content-loop {"postsToShow":2} -->
<!-- wp:newspack-blocks/content-loop-item {"layout":{"type":"grid","columnCount":2,"minimumColumnWidth":"16rem"}} -->
<!-- wp:cover {"useFeaturedImage":true,"dimRatio":50,"isUserOverlayColor":true,"minHeight":60,"minHeightUnit":"vh","contentPosition":"bottom left","style":{"elements":{"heading":{"color":{"text":"inherit"}}}}} -->
<div class="wp-block-cover has-custom-content-position is-position-bottom-left" style="min-height:60vh"><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><div class="wp-block-cover__inner-container"><!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels {"style":{"elements":{"link":{"color":{"text":"inherit"}}}}} /-->

<!-- wp:post-title {"isLink":true,"style":{"elements":{"link":{"color":{"text":"inherit"}}}},"fontSize":"large"} /-->

<!-- wp:post-excerpt {"excerptLength":20,"showMoreOnNewLine":false} /-->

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
<!-- /wp:newspack-blocks/content-loop -->',
];
