<?php
/**
 * Content Loop v2 pattern: Lead over image.
 *
 * @package Newspack_Content_Blocks
 */

return [
	'title'         => __( 'Lead over image', 'newspack-content-blocks' ),
	'categories'    => [ 'newspack-content-loop-v2' ],
	'blockTypes'    => [ 'newspack-blocks/content-loop' ],
	'viewportWidth' => 1000,
	'content'       => '<!-- wp:newspack-blocks/content-loop {"postsToShow":1,"className":"is-style-mosaic"} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|30"}},"layout":{"type":"grid","columnCount":4,"minimumColumnWidth":"12rem"}} -->
<!-- wp:cover {"useFeaturedImage":true,"dimRatio":60,"isUserOverlayColor":true,"contentPosition":"bottom center","style":{"spacing":{"padding":{"top":"var:preset|spacing|30","right":"var:preset|spacing|30","bottom":"var:preset|spacing|30","left":"var:preset|spacing|30"}},"elements":{"heading":{"color":{"text":"inherit"}}}}} -->
<div class="wp-block-cover has-custom-content-position is-position-bottom-center" style="padding-top:var(--wp--preset--spacing--30);padding-right:var(--wp--preset--spacing--30);padding-bottom:var(--wp--preset--spacing--30);padding-left:var(--wp--preset--spacing--30)"><span aria-hidden="true" class="wp-block-cover__background has-background-dim-60 has-background-dim"></span><div class="wp-block-cover__inner-container"><!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-category {"style":{"elements":{"link":{"color":{"text":"inherit"}}}}} /-->

<!-- wp:post-title {"isLink":true,"style":{"elements":{"link":{"color":{"text":"inherit"}}}}} /-->

<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}},"style":{"color":{"text":"inherit"},"elements":{"link":{"color":{"text":"inherit"}}}},"fontSize":"small"} /--></div>
<!-- /wp:group --></div></div>
<!-- /wp:cover -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->',
];
