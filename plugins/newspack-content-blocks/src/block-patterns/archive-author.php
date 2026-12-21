<?php
/**
 * Archive pattern: author page.
 *
 * @package Newspack_Content_Blocks
 */

ob_start();
?>
<!-- wp:template-part {"slug":"header","tagName":"header"} /-->

<!-- wp:group {"tagName":"main","style":{"spacing":{"padding":{"top":"var:preset|spacing|60","bottom":"var:preset|spacing|80"},"blockGap":"var:preset|spacing|60"}},"layout":{"type":"constrained"}} -->
<main class="wp-block-group" style="padding-top:var(--wp--preset--spacing--60);padding-bottom:var(--wp--preset--spacing--80)"><!-- wp:newspack-blocks/author-profile {"metadata":{"name":"<?php echo \Newspack_Content_Blocks\Patterns::attr_text( __( 'Author profile', 'newspack-content-blocks' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>"},"align":"wide","isContextual":true,"layoutVersion":2,"showArchiveLink":false,"variation":"avatar-left"} -->
<!-- wp:columns {"className":"author-profile-columns","templateLock":"insert"} -->
<div class="wp-block-columns author-profile-columns"><!-- wp:column {"className":"author-profile-avatar-column","templateLock":"insert","allowedBlocks":["newspack/avatar"]} -->
<div class="wp-block-column author-profile-avatar-column"><!-- wp:newspack/avatar {"size":128} /--></div>
<!-- /wp:column -->

<!-- wp:column {"className":"author-profile-content-column","templateLock":false,"allowedBlocks":["core/heading","core/paragraph","core/separator","core/spacer","newspack/author-profile-social"],"style":{"spacing":{"blockGap":"var:preset|spacing|20"},"elements":{"link":{"color":{"text":"var:preset|color|contrast-3"}}}},"textColor":"contrast-3","fontSize":"medium","layout":{"type":"constrained","justifyContent":"left"}} -->
<div class="wp-block-column author-profile-content-column has-contrast-3-color has-text-color has-link-color has-medium-font-size"><!-- wp:heading {"level":1,"metadata":{"name":"<?php echo \Newspack_Content_Blocks\Patterns::attr_text( __( 'Author Name', 'newspack-content-blocks' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>","bindings":{"content":{"source":"newspack-blocks/author","args":{"key":"name"}}}},"className":"author-name","textColor":"contrast"} -->
<h1 class="wp-block-heading author-name has-contrast-color has-text-color"></h1>
<!-- /wp:heading -->

<!-- wp:paragraph {"metadata":{"name":"<?php echo \Newspack_Content_Blocks\Patterns::attr_text( __( 'Job Title', 'newspack-content-blocks' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>","bindings":{"content":{"source":"newspack-blocks/author","args":{"key":"newspack_job_title"}}}},"className":"author-job-title","style":{"typography":{"fontStyle":"normal","fontWeight":"600"},"elements":{"link":{"color":{"text":"var:preset|color|contrast"}}}},"textColor":"contrast"} -->
<p class="author-job-title has-contrast-color has-text-color has-link-color" style="font-style:normal;font-weight:600"></p>
<!-- /wp:paragraph -->

<!-- wp:paragraph {"metadata":{"name":"<?php echo \Newspack_Content_Blocks\Patterns::attr_text( __( 'Biography', 'newspack-content-blocks' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>","bindings":{"content":{"source":"newspack-blocks/author","args":{"key":"bio"}}}},"className":"author-bio"} -->
<p class="author-bio"></p>
<!-- /wp:paragraph -->

<!-- wp:newspack/author-profile-social {"style":{"spacing":{"padding":{"top":"var:preset|spacing|20"}}}} /--></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
<!-- /wp:newspack-blocks/author-profile -->

<!-- wp:separator {"align":"wide","className":"is-style-wide"} -->
<hr class="wp-block-separator alignwide has-alpha-channel-opacity is-style-wide"/>
<!-- /wp:separator -->

<!-- wp:newspack-blocks/content-loop {"postsToShow":2,"contextualMode":true,"hideOnPaged":true,"stickyFirst":true,"align":"wide"} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|50"}},"layout":{"type":"grid","columnCount":2,"minimumColumnWidth":"12rem"}} -->
<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3","style":{"spacing":{"margin":{"bottom":"var:preset|spacing|30"}}}} /-->

<!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"isLink":true,"fontSize":"x-large"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":30} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0.25rem"}},"fontSize":"small","layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group has-small-font-size"><!-- wp:newspack-blocks/content-loop-sponsor-byline /-->

<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->

<!-- wp:newspack-blocks/content-loop {"postsToShow":10,"contextualMode":true,"stickyFirst":true,"align":"wide"} -->
<!-- wp:heading {"style":{"typography":{"fontWeight":"400"}},"fontSize":"medium"} -->
<h2 class="wp-block-heading has-medium-font-size" style="font-weight:400"><?php echo esc_html__( 'All stories', 'newspack-content-blocks' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:newspack-blocks/content-loop-item -->
<!-- wp:columns {"isStackedOnMobile":false,"style":{"spacing":{"blockGap":{"left":"var:preset|spacing|30"}}}} -->
<div class="wp-block-columns is-not-stacked-on-mobile"><!-- wp:column {"width":"25%"} -->
<div class="wp-block-column" style="flex-basis:25%"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3"} /--></div>
<!-- /wp:column -->

<!-- wp:column {"width":"75%"} -->
<div class="wp-block-column" style="flex-basis:75%"><!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor /-->

<!-- wp:newspack-blocks/content-loop-category /-->

<!-- wp:newspack-blocks/content-loop-tag-labels /-->

<!-- wp:post-title {"level":3,"isLink":true,"fontSize":"medium"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":25,"fontSize":"small"} /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0.25rem"}},"fontSize":"x-small","layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group has-x-small-font-size"><!-- wp:newspack-blocks/content-loop-sponsor-byline /-->

<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->

<?php echo \Newspack_Content_Blocks\Patterns::get_pagination( true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></main>
<!-- /wp:group -->

<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->
<?php
$content = ob_get_clean();

return [
	'title'         => __( 'Author page', 'newspack-content-blocks' ),
	'description'   => __( "Introduces the writer with their photo, job title and biography, then lists everything they've published.", 'newspack-content-blocks' ),
	'content'       => $content,
	'categories'    => [ 'newspack-archives' ],
	'templateTypes' => [ 'author' ],
	'viewportWidth' => 1400,
	'inserter'      => false,
];
