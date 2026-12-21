<?php
/**
 * Content Loop v2 pattern: Compact list with small thumbnails.
 *
 * @package Newspack_Content_Blocks
 */

return [
	'title'         => __( 'Compact list with small thumbnails', 'newspack-content-blocks' ),
	'categories'    => [ 'newspack-content-loop-v2' ],
	'blockTypes'    => [ 'newspack-blocks/content-loop' ],
	'viewportWidth' => 1000,
	'content'       => '<!-- wp:newspack-blocks/content-loop {"postsToShow":5,"className":"is-style-compact"} -->
<!-- wp:newspack-blocks/content-loop-item {"className":"is-style-borders","style":{"spacing":{"blockGap":"var:preset|spacing|30"}}} -->
<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|30"}},"layout":{"type":"flex","flexWrap":"nowrap","verticalAlignment":"top"}} -->
<div class="wp-block-group"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"1","width":"5.5rem","style":{"spacing":{"margin":{"bottom":"0"}}}} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-category /-->

<!-- wp:post-title {"isLink":true,"fontSize":"small"} /-->

<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}},"fontSize":"small"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->',
];
