<?php
/**
 * Archive pattern: text-only briefing.
 *
 * @package Newspack_Content_Blocks
 */

ob_start();
?>
<!-- wp:template-part {"slug":"header","tagName":"header"} /-->

<!-- wp:group {"tagName":"main","style":{"spacing":{"padding":{"top":"var:preset|spacing|60","bottom":"var:preset|spacing|80"},"blockGap":"var:preset|spacing|60"}},"layout":{"type":"constrained"}} -->
<main class="wp-block-group" style="padding-top:var(--wp--preset--spacing--60);padding-bottom:var(--wp--preset--spacing--80)"><!-- wp:group {"metadata":{"name":"<?php echo \Newspack_Content_Blocks\Patterns::attr_text( __( 'Archive header', 'newspack-content-blocks' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group"><!-- wp:query-title {"type":"archive","showPrefix":false} /-->

<!-- wp:term-description {"textColor":"contrast-2"} /--></div>
<!-- /wp:group -->

<!-- wp:group {"metadata":{"name":"<?php echo \Newspack_Content_Blocks\Patterns::attr_text( __( 'Top stories', 'newspack-content-blocks' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|50"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/homepage-articles {"excerptLength":55,"showImage":false,"showAvatar":false,"postsToShow":1,"typeScale":7,"contextualMode":true,"hideOnPaged":true,"stickyFirst":true} /-->

<!-- wp:newspack-blocks/homepage-articles {"excerptLength":25,"showImage":false,"showAvatar":false,"postLayout":"grid","columns":2,"postsToShow":4,"typeScale":4,"contextualMode":true,"hideOnPaged":true,"stickyFirst":true} /--></div>
<!-- /wp:group -->

<!-- wp:separator {"className":"is-style-wide"} -->
<hr class="wp-block-separator has-alpha-channel-opacity is-style-wide"/>
<!-- /wp:separator -->

<!-- wp:newspack-blocks/homepage-articles {"excerptLength":20,"showImage":false,"showAvatar":false,"postsToShow":10,"typeScale":3,"contextualMode":true,"stickyFirst":true} /-->

<?php echo \Newspack_Content_Blocks\Patterns::get_pagination(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></main>
<!-- /wp:group -->

<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->
<?php
$content = ob_get_clean();

return [
	'title'         => __( 'Text-only briefing', 'newspack-content-blocks' ),
	'description'   => __( 'No images, one reading column. Good for briefings and sections that rarely run photos.', 'newspack-content-blocks' ),
	'content'       => $content,
	'categories'    => [ 'newspack-archives' ],
	'templateTypes' => [ 'archive', 'category', 'tag', 'taxonomy', 'date' ],
	'viewportWidth' => 1000,
	'inserter'      => false,
];
