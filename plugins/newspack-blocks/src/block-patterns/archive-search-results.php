<?php
/**
 * Archive pattern: search results.
 *
 * @package Newspack_Blocks
 */

ob_start();
?>
<!-- wp:template-part {"slug":"header","tagName":"header"} /-->

<!-- wp:group {"tagName":"main","style":{"spacing":{"padding":{"top":"var:preset|spacing|60","bottom":"var:preset|spacing|80"},"blockGap":"var:preset|spacing|60"}},"layout":{"type":"constrained"}} -->
<main class="wp-block-group" style="padding-top:var(--wp--preset--spacing--60);padding-bottom:var(--wp--preset--spacing--80)"><!-- wp:group {"metadata":{"name":"<?php echo Newspack_Blocks_Patterns::attr_text( __( 'Search header', 'newspack-blocks' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|40"}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group"><!-- wp:query-title {"type":"search"} /-->

<!-- wp:search {"label":"<?php echo Newspack_Blocks_Patterns::attr_text( __( 'Search', 'newspack-blocks' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>","showLabel":false,"buttonText":"<?php echo Newspack_Blocks_Patterns::attr_text( __( 'Search', 'newspack-blocks' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>"} /--></div>
<!-- /wp:group -->

<!-- wp:newspack-blocks/homepage-articles {"excerptLength":30,"showAvatar":false,"showCategory":true,"postsToShow":10,"mediaPosition":"right","imageScale":1,"typeScale":3,"contextualMode":true} /-->

<?php echo Newspack_Blocks_Patterns::get_pagination(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></main>
<!-- /wp:group -->

<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->
<?php
$content = ob_get_clean();

return [
	'title'         => __( 'Search results', 'newspack-blocks' ),
	'description'   => __( "Repeats what the reader searched for, lets them search again, and shows each result's section and summary.", 'newspack-blocks' ),
	'content'       => $content,
	'categories'    => [ 'newspack-archives' ],
	'templateTypes' => [ 'search' ],
	'viewportWidth' => 1000,
	'inserter'      => false,
];
