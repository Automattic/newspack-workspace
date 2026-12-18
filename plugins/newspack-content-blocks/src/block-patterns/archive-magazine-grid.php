<?php
/**
 * Archive pattern: magazine grid.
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
<div class="wp-block-group alignwide"><!-- wp:newspack-blocks/homepage-articles {"align":"wide","excerptLength":30,"disableImageLazyLoad":true,"fetchPriority":"high","showAvatar":false,"postLayout":"grid","columns":2,"colGap":4,"postsToShow":2,"imageScale":4,"typeScale":5,"contextualMode":true,"hideOnPaged":true,"stickyFirst":true} /-->

<!-- wp:newspack-blocks/homepage-articles {"align":"wide","showExcerpt":false,"showAvatar":false,"showAuthor":false,"postLayout":"grid","columns":4,"postsToShow":4,"typeScale":2,"contextualMode":true,"hideOnPaged":true,"stickyFirst":true} /--></div>
<!-- /wp:group -->

<?php echo \Newspack_Content_Blocks\Patterns::get_ad_placeholder(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>

<!-- wp:newspack-blocks/homepage-articles {"align":"wide","showExcerpt":false,"showAvatar":false,"postLayout":"grid","columns":3,"postsToShow":9,"typeScale":3,"contextualMode":true,"stickyFirst":true} /-->

<?php echo \Newspack_Content_Blocks\Patterns::get_pagination( true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></main>
<!-- /wp:group -->

<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->
<?php
$content = ob_get_clean();

return [
	'title'         => __( 'Magazine grid', 'newspack-content-blocks' ),
	'description'   => __( 'Every story gets a card: two large ones on top, then rows of four and three. Looks best when most stories have a featured image.', 'newspack-content-blocks' ) . ' ' . \Newspack_Content_Blocks\Patterns::get_ad_slot_note(),
	'content'       => $content,
	'categories'    => [ 'newspack-archives' ],
	'templateTypes' => [ 'archive', 'category', 'tag', 'taxonomy' ],
	'viewportWidth' => 1400,
	'inserter'      => false,
];
