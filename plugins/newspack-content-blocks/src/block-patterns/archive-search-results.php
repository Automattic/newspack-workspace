<?php
/**
 * Archive pattern: search results.
 *
 * @package Newspack_Content_Blocks
 */

ob_start();
?>
<!-- wp:template-part {"slug":"header","tagName":"header"} /-->

<!-- wp:group {"tagName":"main","style":{"spacing":{"padding":{"top":"var:preset|spacing|60","bottom":"var:preset|spacing|80"},"blockGap":"var:preset|spacing|60"}},"layout":{"type":"constrained"}} -->
<main class="wp-block-group" style="padding-top:var(--wp--preset--spacing--60);padding-bottom:var(--wp--preset--spacing--80)"><!-- wp:group {"metadata":{"name":"<?php echo \Newspack_Content_Blocks\Patterns::attr_text( __( 'Search header', 'newspack-content-blocks' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|40"}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group"><!-- wp:query-title {"type":"search"} /-->

<!-- wp:search {"label":"<?php echo \Newspack_Content_Blocks\Patterns::attr_text( __( 'Search', 'newspack-content-blocks' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>","showLabel":false,"buttonText":"<?php echo \Newspack_Content_Blocks\Patterns::attr_text( __( 'Search', 'newspack-content-blocks' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>"} /--></div>
<!-- /wp:group -->

<!-- wp:newspack-blocks/content-loop {"postsToShow":10,"contextualMode":true} -->
<!-- wp:newspack-blocks/content-loop-item -->
<!-- wp:columns {"isStackedOnMobile":false,"style":{"spacing":{"blockGap":{"left":"var:preset|spacing|30"}}}} -->
<div class="wp-block-columns is-not-stacked-on-mobile"><!-- wp:column {"width":"75%"} -->
<div class="wp-block-column" style="flex-basis:75%"><!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-category /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"medium"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":30,"fontSize":"small"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0.25rem"}},"fontSize":"x-small","layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group has-x-small-font-size"><!-- wp:newspack-blocks/content-loop-sponsor-byline /-->

<!-- wp:newspack/byline /-->

<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:column -->

<!-- wp:column {"width":"25%"} -->
<div class="wp-block-column" style="flex-basis:25%"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3"} /--></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->

<?php echo \Newspack_Content_Blocks\Patterns::get_pagination(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></main>
<!-- /wp:group -->

<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->
<?php
$content = ob_get_clean();

return [
	'title'         => __( 'Search results', 'newspack-content-blocks' ),
	'description'   => __( "Repeats what the reader searched for, lets them search again, and shows each result's section and summary.", 'newspack-content-blocks' ),
	'content'       => $content,
	'categories'    => [ 'newspack-archives' ],
	'templateTypes' => [ 'search' ],
	'viewportWidth' => 1000,
	'inserter'      => false,
];
