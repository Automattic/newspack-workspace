<?php
/**
 * Archive pattern: section front.
 *
 * @package Newspack_Content_Blocks
 */

ob_start();
?>
<!-- wp:template-part {"slug":"header","tagName":"header"} /-->

<!-- wp:group {"tagName":"main","style":{"spacing":{"padding":{"top":"var:preset|spacing|60","bottom":"var:preset|spacing|80"},"blockGap":"var:preset|spacing|60"}},"layout":{"type":"constrained"}} -->
<main class="wp-block-group" style="padding-top:var(--wp--preset--spacing--60);padding-bottom:var(--wp--preset--spacing--80)"><!-- wp:group {"metadata":{"name":"<?php echo \Newspack_Content_Blocks\Patterns::attr_text( __( 'Archive header', 'newspack-content-blocks' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>"},"align":"wide","style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"constrained","justifyContent":"left"}} -->
<div class="wp-block-group alignwide"><!-- wp:query-title {"type":"archive","showPrefix":false} /-->

<!-- wp:term-description {"textColor":"contrast-2"} /--></div>
<!-- /wp:group -->

<!-- wp:group {"metadata":{"name":"<?php echo \Newspack_Content_Blocks\Patterns::attr_text( __( 'Top stories', 'newspack-content-blocks' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>"},"align":"wide","style":{"spacing":{"blockGap":"var:preset|spacing|50"}},"layout":{"type":"default"}} -->
<div class="wp-block-group alignwide"><!-- wp:newspack-blocks/homepage-articles {"align":"wide","excerptLength":40,"disableImageLazyLoad":true,"fetchPriority":"high","showAvatar":false,"postsToShow":1,"mediaPosition":"left","imageScale":3,"typeScale":7,"mobileStack":true,"contextualMode":true,"hideOnPaged":true,"stickyFirst":true} /-->

<!-- wp:newspack-blocks/homepage-articles {"align":"wide","showExcerpt":false,"showAvatar":false,"postLayout":"grid","columns":4,"postsToShow":4,"typeScale":3,"contextualMode":true,"hideOnPaged":true,"stickyFirst":true} /--></div>
<!-- /wp:group -->

<?php echo \Newspack_Content_Blocks\Patterns::get_ad_placeholder(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>

<!-- wp:columns {"align":"wide","style":{"spacing":{"blockGap":{"top":"var:preset|spacing|60","left":"var:preset|spacing|60"}}}} -->
<div class="wp-block-columns alignwide"><!-- wp:column {"width":"66.66%"} -->
<div class="wp-block-column" style="flex-basis:66.66%"><!-- wp:newspack-blocks/homepage-articles {"excerptLength":25,"showAvatar":false,"postsToShow":8,"mediaPosition":"right","imageScale":1,"typeScale":3,"sectionHeader":"<?php echo \Newspack_Content_Blocks\Patterns::attr_text( __( 'More stories', 'newspack-content-blocks' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>","contextualMode":true,"stickyFirst":true} /-->

<?php echo \Newspack_Content_Blocks\Patterns::get_pagination(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
<!-- /wp:column -->

<!-- wp:column {"width":"33.33%"} -->
<div class="wp-block-column" style="flex-basis:33.33%"><?php echo \Newspack_Content_Blocks\Patterns::get_ad_placeholder( false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
<!-- /wp:column --></div>
<!-- /wp:columns --></main>
<!-- /wp:group -->

<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->
<?php
$content = ob_get_clean();

return [
	'title'         => __( 'Section front', 'newspack-content-blocks' ),
	'description'   => __( 'For your main news sections. One big story leads, four more follow, and older stories page through a list with an ad beside it.', 'newspack-content-blocks' ) . ' ' . \Newspack_Content_Blocks\Patterns::get_ad_slot_note(),
	'content'       => $content,
	'categories'    => [ 'newspack-archives' ],
	'templateTypes' => [ 'archive', 'category', 'tag', 'taxonomy' ],
	'viewportWidth' => 1400,
	'inserter'      => false,
];
