<?php
/**
 * Title: Weekend magazine
 * Slug: newspack-block-theme/page-magazine-news
 * Categories: newspack-block-theme-pages
 * Keywords: weekend, features, culture, food, stories, landing, full page
 * Block Types: core/post-content
 * Post Types: page
 * Viewport Width: 1400
 * Description: For weekend, culture, food and other stories readers take their time with. Shows your nine latest stories with large pictures, and a newsletter sign-up. Choose the same category in both lists to show one section.
 *
 * @package Newspack_Block_Theme
 */

?>
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Weekend magazine', 'newspack-block-theme' ); ?>"},"align":"full","className":"newspack-magazine","style":{"spacing":{"blockGap":"0"}},"layout":{"type":"default"}} -->
<div class="wp-block-group alignfull newspack-magazine"><!-- wp:paragraph {"metadata":{"name":"<?php esc_attr_e( 'Introduction', 'newspack-block-theme' ); ?>"},"className":"newspack-magazine__opening","style":{"typography":{"fontStyle":"italic","fontWeight":"300","letterSpacing":"-0.01em","lineHeight":"1.35"}},"fontSize":"x-large"} -->
<p class="newspack-magazine__opening has-x-large-font-size" style="font-style:italic;font-weight:300;letter-spacing:-0.01em;line-height:1.35"><?php esc_html_e( 'Stories to take your time with, from the people who cover [your area].', 'newspack-block-theme' ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Opening stories: choose a category', 'newspack-block-theme' ); ?>"},"postsToShow":5,"align":"full","className":"newspack-magazine__first"} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"0"}},"layout":{"type":"default"}} -->
<!-- wp:post-featured-image {"isLink":true,"scale":"contain","style":{"border":{"radius":"0px"}}} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-title {"isLink":true,"style":{"typography":{"fontWeight":"300","letterSpacing":"-0.02em","lineHeight":"1.2"}}} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":30,"style":{"typography":{"fontStyle":"italic","lineHeight":"1.5"}},"fontSize":"small"} /-->

<!-- wp:newspack/byline {"textColor":"contrast-2","style":{"elements":{"link":{"color":{"text":"var:preset|color|contrast-2"}}}},"fontSize":"x-small"} /--></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Newsletter sign-up: choose a list', 'newspack-block-theme' ); ?>"},"className":"newspack-magazine__letter","style":{"spacing":{"blockGap":"var:preset|spacing|40","padding":{"top":"var:preset|spacing|70","right":"var:preset|spacing|50","bottom":"var:preset|spacing|70","left":"var:preset|spacing|50"}}},"backgroundColor":"base-2","layout":{"type":"default"}} -->
<div class="wp-block-group newspack-magazine__letter has-base-2-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-right:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--70);padding-left:var(--wp--preset--spacing--50)"><!-- wp:heading {"style":{"typography":{"fontStyle":"italic","fontWeight":"300","letterSpacing":"-0.01em","lineHeight":"1.35"}},"fontSize":"x-large"} -->
<h2 class="wp-block-heading has-x-large-font-size" style="font-style:italic;font-weight:300;letter-spacing:-0.01em;line-height:1.35"><?php esc_html_e( 'These stories, by email, every [Friday]', 'newspack-block-theme' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:newspack-newsletters/subscribe {"label":"<?php esc_attr_e( 'Sign up', 'newspack-block-theme' ); ?>","className":"is-style-modern"} /--></div>
<!-- /wp:group -->

<!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'More stories: choose the same category', 'newspack-block-theme' ); ?>"},"postsToShow":4,"align":"full","className":"newspack-magazine__more"} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"0"}},"layout":{"type":"default"}} -->
<!-- wp:post-featured-image {"isLink":true,"scale":"contain","style":{"border":{"radius":"0px"}}} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-title {"isLink":true,"style":{"typography":{"fontWeight":"300","letterSpacing":"-0.02em","lineHeight":"1.2"}}} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":30,"style":{"typography":{"fontStyle":"italic","lineHeight":"1.5"}},"fontSize":"small"} /-->

<!-- wp:newspack/byline {"textColor":"contrast-2","style":{"elements":{"link":{"color":{"text":"var:preset|color|contrast-2"}}}},"fontSize":"x-small"} /--></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop --></div>
<!-- /wp:group -->
