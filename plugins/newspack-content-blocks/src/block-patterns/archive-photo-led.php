<?php
/**
 * Archive pattern: photo-led archive, for sections where every story has a featured image.
 *
 * @package Newspack_Content_Blocks
 */

ob_start();
?>
<!-- wp:template-part {"slug":"header","tagName":"header"} /-->

<!-- wp:group {"tagName":"main","style":{"spacing":{"padding":{"top":"var:preset|spacing|60","bottom":"var:preset|spacing|80"},"blockGap":"var:preset|spacing|50"}},"layout":{"type":"constrained"}} -->
<main class="wp-block-group" style="padding-top:var(--wp--preset--spacing--60);padding-bottom:var(--wp--preset--spacing--80)"><!-- wp:group {"metadata":{"name":"<?php echo \Newspack_Content_Blocks\Patterns::attr_text( __( 'Archive header', 'newspack-content-blocks' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>"},"align":"wide","style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"constrained","justifyContent":"left"}} -->
<div class="wp-block-group alignwide"><!-- wp:query-title {"type":"archive","showPrefix":false} /-->

<!-- wp:term-description {"textColor":"contrast-2"} /--></div>
<!-- /wp:group -->

<!-- wp:newspack-blocks/homepage-articles {"align":"wide","showExcerpt":false,"disableImageLazyLoad":true,"fetchPriority":"high","showAvatar":false,"postsToShow":1,"mediaPosition":"behind","minHeight":70,"typeScale":8,"contextualMode":true,"hideOnPaged":true,"stickyFirst":true} /-->

<!-- wp:newspack-blocks/homepage-articles {"align":"wide","showExcerpt":false,"showAvatar":false,"postLayout":"grid","columns":2,"postsToShow":2,"mediaPosition":"behind","minHeight":40,"typeScale":5,"contextualMode":true,"hideOnPaged":true,"stickyFirst":true} /-->

<!-- wp:newspack-blocks/homepage-articles {"align":"wide","showExcerpt":false,"showAvatar":false,"postLayout":"grid","columns":4,"postsToShow":8,"imageShape":"portrait","typeScale":3,"contextualMode":true,"stickyFirst":true} /-->

<?php echo \Newspack_Content_Blocks\Patterns::get_pagination( true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></main>
<!-- /wp:group -->

<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->
<?php
$content = ob_get_clean();

return [
	'title'         => __( 'Photo-led archive (needs images)', 'newspack-content-blocks' ),
	'description'   => __( 'Headlines sit on large photos, and the grid below uses tall images. Use it only where every story has a featured image.', 'newspack-content-blocks' ),
	'content'       => $content,
	'categories'    => [ 'newspack-archives' ],
	'templateTypes' => [ 'archive', 'category', 'tag', 'taxonomy' ],
	'viewportWidth' => 1400,
	'inserter'      => false,
];
