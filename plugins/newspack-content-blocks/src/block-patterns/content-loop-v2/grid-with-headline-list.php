<?php
/**
 * Content Loop v2 pattern: Grid with headline list.
 *
 * @package Newspack_Content_Blocks
 */

return [
	'title'         => __( 'Grid with headline list', 'newspack-content-blocks' ),
	'categories'    => [ 'newspack-content-loop-v2' ],
	'viewportWidth' => 1280,
	'content'       => '<!-- wp:columns -->
<div class="wp-block-columns"><!-- wp:column {"width":"75%"} -->
<div class="wp-block-column" style="flex-basis:75%"><!-- wp:newspack-blocks/content-loop -->
<!-- wp:newspack-blocks/content-loop-item {"layout":{"type":"grid","columnCount":3,"minimumColumnWidth":"12rem"}} -->
<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3","style":{"spacing":{"margin":{"bottom":"var:preset|spacing|30"}}}} /-->

<!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"medium"} /-->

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
<!-- /wp:column -->

<!-- wp:column {"width":"25%"} -->
<div class="wp-block-column" style="flex-basis:25%"><!-- wp:newspack-blocks/content-loop {"postsToShow":4} -->
<!-- wp:newspack-blocks/content-loop-item -->
<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"small"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"fontSize":"small","layout":{"type":"flex","flexWrap":"wrap"}} -->
<div class="wp-block-group has-small-font-size"><!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->',
];
