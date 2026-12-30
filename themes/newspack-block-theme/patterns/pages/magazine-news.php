<?php
/**
 * Title: Weekend magazine
 * Slug: newspack-block-theme/page-magazine-news
 * Categories: newspack-block-theme-pages
 * Keywords: weekend, features, culture, food, stories, landing, full page
 * Block Types: core/post-content
 * Post Types: page
 * Viewport Width: 1400
 * Description: For weekend, culture, food and other stories readers take their time with. Shows your eight latest stories with pictures at very different sizes, and a newsletter sign-up. To show one section, choose the same category in all five lists.
 *
 * @package Newspack_Block_Theme
 */

?>
<!-- wp:paragraph {"style":{"typography":{"fontStyle":"italic"}},"fontSize":"large"} -->
<p class="has-large-font-size" style="font-style:italic"><?php esc_html_e( 'Stories to take your time with, from the people who cover [your area].', 'newspack-block-theme' ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Lead story: choose a category', 'newspack-block-theme' ); ?>"},"postsToShow":1,"align":"full","style":{"spacing":{"margin":{"top":"var:preset|spacing|60"},"padding":{"right":"0","left":"0"}}}} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|80"}}} -->
<!-- wp:columns {"verticalAlignment":"bottom","style":{"spacing":{"blockGap":{"top":"var:preset|spacing|30","left":"0"}}}} -->
<div class="wp-block-columns are-vertically-aligned-bottom"><!-- wp:column {"verticalAlignment":"bottom","width":"58.33%"} -->
<div class="wp-block-column is-vertically-aligned-bottom" style="flex-basis:58.33%"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"3/2","style":{"spacing":{"margin":{"bottom":"0"}},"border":{"radius":"0px"}}} /--></div>
<!-- /wp:column -->

<!-- wp:column {"verticalAlignment":"bottom","width":"41.67%","style":{"spacing":{"padding":{"right":"var:preset|spacing|30","left":"var:preset|spacing|80"}},"@tablet":{"spacing":{"padding":{"left":"var:preset|spacing|30"}}},"@mobile":{"spacing":{"padding":{"left":"var:preset|spacing|30"}}}}} -->
<div class="wp-block-column is-vertically-aligned-bottom" style="padding-right:var(--wp--preset--spacing--30);padding-left:var(--wp--preset--spacing--80);flex-basis:41.67%"><!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-title {"isLink":true,"fontSize":"xx-large"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":30,"style":{"typography":{"fontStyle":"italic"}},"fontSize":"small"} /-->

<!-- wp:newspack/byline {"textColor":"contrast-2","style":{"elements":{"link":{"color":{"text":"var:preset|color|contrast-2"}}}},"fontSize":"x-small"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->

<!-- wp:columns {"metadata":{"name":"<?php esc_attr_e( 'Two columns of stories', 'newspack-block-theme' ); ?>"},"align":"wide","style":{"spacing":{"blockGap":{"top":"var:preset|spacing|80","left":"var:preset|spacing|50"},"margin":{"top":"var:preset|spacing|80"},"padding":{"top":"var:preset|spacing|50"}}}} -->
<div class="wp-block-columns alignwide" style="margin-top:var(--wp--preset--spacing--80);padding-top:var(--wp--preset--spacing--50)"><!-- wp:column {"width":"58.33%"} -->
<div class="wp-block-column" style="flex-basis:58.33%"><!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Small stories: choose the same category', 'newspack-block-theme' ); ?>"},"postsToShow":2} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|80"}}} -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Picture and story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|30"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-featured-image {"isLink":true,"width":"55%","style":{"spacing":{"margin":{"bottom":"0"}},"border":{"radius":"0px"}}} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20","padding":{"left":"var:preset|spacing|80"}}},"layout":{"type":"default"}} -->
<div class="wp-block-group" style="padding-left:var(--wp--preset--spacing--80)"><!-- wp:post-title {"isLink":true,"fontSize":"large"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":30,"style":{"typography":{"fontStyle":"italic"}},"fontSize":"small"} /-->

<!-- wp:newspack/byline {"textColor":"contrast-2","style":{"elements":{"link":{"color":{"text":"var:preset|color|contrast-2"}}}},"fontSize":"x-small"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop --></div>
<!-- /wp:column -->

<!-- wp:column {"width":"41.67%"} -->
<div class="wp-block-column" style="flex-basis:41.67%"><!-- wp:spacer {"height":"var:preset|spacing|80","metadata":{"name":"<?php esc_attr_e( 'Space (desktop only)', 'newspack-block-theme' ); ?>","blockVisibility":{"viewport":{"mobile":false,"tablet":false}}}} -->
<div style="height:var(--wp--preset--spacing--80)" aria-hidden="true" class="wp-block-spacer"></div>
<!-- /wp:spacer -->

<!-- wp:spacer {"height":"var:preset|spacing|80","metadata":{"name":"<?php esc_attr_e( 'Space (desktop only)', 'newspack-block-theme' ); ?>","blockVisibility":{"viewport":{"mobile":false,"tablet":false}}}} -->
<div style="height:var(--wp--preset--spacing--80)" aria-hidden="true" class="wp-block-spacer"></div>
<!-- /wp:spacer -->

<!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Tall stories: choose the same category', 'newspack-block-theme' ); ?>"},"postsToShow":2} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|80"}}} -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Picture and story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|30"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-featured-image {"isLink":true,"style":{"spacing":{"margin":{"bottom":"0"}},"border":{"radius":"0px"}}} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-title {"isLink":true,"fontSize":"x-large"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":30,"style":{"typography":{"fontStyle":"italic"}},"fontSize":"small"} /-->

<!-- wp:newspack/byline {"textColor":"contrast-2","style":{"elements":{"link":{"color":{"text":"var:preset|color|contrast-2"}}}},"fontSize":"x-small"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->

<!-- wp:columns {"metadata":{"name":"<?php esc_attr_e( 'Wide story', 'newspack-block-theme' ); ?>"},"align":"full","style":{"spacing":{"blockGap":{"top":"0","left":"0"},"margin":{"top":"var:preset|spacing|80"},"padding":{"top":"var:preset|spacing|50","right":"0","left":"0"}}}} -->
<div class="wp-block-columns alignfull" style="margin-top:var(--wp--preset--spacing--80);padding-top:var(--wp--preset--spacing--50);padding-right:0;padding-left:0"><!-- wp:column {"metadata":{"name":"<?php esc_attr_e( 'Space', 'newspack-block-theme' ); ?>"},"width":"33.33%"} -->
<div class="wp-block-column" style="flex-basis:33.33%"></div>
<!-- /wp:column -->

<!-- wp:column {"width":"66.67%"} -->
<div class="wp-block-column" style="flex-basis:66.67%"><!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Wide story: choose the same category', 'newspack-block-theme' ); ?>"},"postsToShow":1} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|80"}}} -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Picture and story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|30"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-featured-image {"isLink":true,"aspectRatio":"3/2","style":{"spacing":{"margin":{"bottom":"0"}},"border":{"radius":"0px"}}} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20","padding":{"right":"var:preset|spacing|30"}},"@tablet":{"spacing":{"padding":{"left":"var:preset|spacing|30"}}},"@mobile":{"spacing":{"padding":{"left":"var:preset|spacing|30"}}}},"layout":{"type":"default"}} -->
<div class="wp-block-group" style="padding-right:var(--wp--preset--spacing--30)"><!-- wp:post-title {"isLink":true,"fontSize":"xx-large"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":30,"style":{"typography":{"fontStyle":"italic"}},"fontSize":"small"} /-->

<!-- wp:newspack/byline {"textColor":"contrast-2","style":{"elements":{"link":{"color":{"text":"var:preset|color|contrast-2"}}}},"fontSize":"x-small"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->

<!-- wp:columns {"metadata":{"name":"<?php esc_attr_e( 'Newsletter and last stories', 'newspack-block-theme' ); ?>"},"align":"wide","style":{"spacing":{"blockGap":{"top":"var:preset|spacing|80","left":"var:preset|spacing|50"},"margin":{"top":"var:preset|spacing|80"},"padding":{"top":"var:preset|spacing|50","bottom":"var:preset|spacing|80"}}}} -->
<div class="wp-block-columns alignwide" style="margin-top:var(--wp--preset--spacing--80);padding-top:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--80)"><!-- wp:column {"width":"58.33%"} -->
<div class="wp-block-column" style="flex-basis:58.33%"><!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Newsletter sign-up: choose a list', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|40","padding":{"top":"var:preset|spacing|70","right":"var:preset|spacing|50","bottom":"var:preset|spacing|70","left":"var:preset|spacing|50"}}},"backgroundColor":"base-2","layout":{"type":"default"}} -->
<div class="wp-block-group has-base-2-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-right:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--70);padding-left:var(--wp--preset--spacing--50)"><!-- wp:heading {"fontSize":"x-large"} -->
<h2 class="wp-block-heading has-x-large-font-size"><?php esc_html_e( 'These stories, by email, every [Friday]', 'newspack-block-theme' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:newspack-newsletters/subscribe {"label":"<?php esc_attr_e( 'Sign up', 'newspack-block-theme' ); ?>","className":"is-style-modern"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:column -->

<!-- wp:column {"width":"41.67%"} -->
<div class="wp-block-column" style="flex-basis:41.67%"><!-- wp:spacer {"height":"var:preset|spacing|80","metadata":{"name":"<?php esc_attr_e( 'Space (desktop only)', 'newspack-block-theme' ); ?>","blockVisibility":{"viewport":{"mobile":false,"tablet":false}}}} -->
<div style="height:var(--wp--preset--spacing--80)" aria-hidden="true" class="wp-block-spacer"></div>
<!-- /wp:spacer -->

<!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Last stories: choose the same category', 'newspack-block-theme' ); ?>"},"postsToShow":2} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|80"}}} -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Picture and story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|30"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-featured-image {"isLink":true,"width":"80%","style":{"spacing":{"margin":{"bottom":"0"}},"border":{"radius":"0px"}}} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-title {"isLink":true,"fontSize":"x-large"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":30,"style":{"typography":{"fontStyle":"italic"}},"fontSize":"small"} /-->

<!-- wp:newspack/byline {"textColor":"contrast-2","style":{"elements":{"link":{"color":{"text":"var:preset|color|contrast-2"}}}},"fontSize":"x-small"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
