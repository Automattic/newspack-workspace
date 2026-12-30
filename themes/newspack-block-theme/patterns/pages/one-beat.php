<?php
/**
 * Title: One beat
 * Slug: newspack-block-theme/page-one-beat
 * Categories: newspack-block-theme-pages
 * Keywords: reporter, topic, subject, issue, tips, coverage, full page
 * Block Types: core/post-content
 * Post Types: page
 * Viewport Width: 1400
 * Description: For a reporter who follows one subject all year. The author of the page is introduced at the top, then come the newest story, a request for tips and every story on the subject. Choose the same category in both lists. Works with 5 stories.
 *
 * @package Newspack_Block_Theme
 */

?>
<!-- wp:columns {"metadata":{"name":"<?php esc_attr_e( 'Reporter', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":{"top":"var:preset|spacing|30","left":"var:preset|spacing|50"}}}} -->
<div class="wp-block-columns"><!-- wp:column {"width":"25%","style":{"spacing":{"blockGap":"var:preset|spacing|20"}}} -->
<div class="wp-block-column" style="flex-basis:25%"><!-- wp:newspack-blocks/author-profile {"metadata":{"name":"<?php esc_attr_e( 'Portrait: the author of this page', 'newspack-block-theme' ); ?>"},"isContextual":true,"layoutVersion":2} -->
<!-- wp:newspack/avatar {"size":160} /-->
<!-- /wp:newspack-blocks/author-profile --></div>
<!-- /wp:column -->

<!-- wp:column {"width":"75%","style":{"spacing":{"blockGap":"var:preset|spacing|20"}}} -->
<div class="wp-block-column" style="flex-basis:75%"><!-- wp:paragraph {"metadata":{"name":"<?php esc_attr_e( 'What you cover', 'newspack-block-theme' ); ?>"},"fontSize":"x-large"} -->
<p class="has-x-large-font-size"><?php esc_html_e( 'I cover [housing] in [your area]: [who builds it, who can afford it and who decides].', 'newspack-block-theme' ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:newspack-blocks/author-profile {"metadata":{"name":"<?php esc_attr_e( 'Name and biography: the author of this page', 'newspack-block-theme' ); ?>"},"isContextual":true,"layoutVersion":2} -->
<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:heading {"metadata":{"name":"<?php esc_attr_e( 'Reporter name', 'newspack-block-theme' ); ?>","bindings":{"content":{"source":"newspack-blocks/author","args":{"key":"name"}}}},"fontSize":"medium"} -->
<h2 class="wp-block-heading has-medium-font-size"></h2>
<!-- /wp:heading -->

<!-- wp:paragraph {"metadata":{"name":"<?php esc_attr_e( 'Biography', 'newspack-block-theme' ); ?>","bindings":{"content":{"source":"newspack-blocks/author","args":{"key":"bio"}}}},"textColor":"contrast-2","fontSize":"small"} -->
<p class="has-contrast-2-color has-text-color has-small-font-size"></p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/author-profile --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->

<!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Newest story: choose a category', 'newspack-block-theme' ); ?>"},"postsToShow":1,"align":"wide","style":{"spacing":{"margin":{"top":"var:preset|spacing|80"}}}} -->
<!-- wp:newspack-blocks/content-loop-item {"style":{"spacing":{"blockGap":"var:preset|spacing|50"}},"layout":{"type":"default"}} -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|50"}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group"><!-- wp:columns {"style":{"spacing":{"blockGap":{"top":"var:preset|spacing|20","left":"var:preset|spacing|50"}}}} -->
<div class="wp-block-columns"><!-- wp:column {"width":"25%","style":{"spacing":{"blockGap":"var:preset|spacing|20"}}} -->
<div class="wp-block-column" style="flex-basis:25%"><!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}},"style":{"spacing":{"margin":{"top":"var:preset|spacing|20"}}},"textColor":"contrast-2","fontSize":"x-small"} /--></div>
<!-- /wp:column -->

<!-- wp:column {"width":"75%","style":{"spacing":{"blockGap":"var:preset|spacing|20"}}} -->
<div class="wp-block-column" style="flex-basis:75%"><!-- wp:post-title {"isLink":true,"fontSize":"xx-large"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":40,"fontSize":"medium"} /--></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->

<!-- wp:post-featured-image {"isLink":true,"aspectRatio":"16/9","align":"wide"} /--></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Request for tips', 'newspack-block-theme' ); ?>"},"align":"full","className":"is-style-section-accent","style":{"spacing":{"margin":{"top":"var:preset|spacing|80"},"padding":{"top":"var:preset|spacing|80","bottom":"var:preset|spacing|80"},"blockGap":"var:preset|spacing|50"}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull is-style-section-accent" style="margin-top:var(--wp--preset--spacing--80);padding-top:var(--wp--preset--spacing--80);padding-bottom:var(--wp--preset--spacing--80)"><!-- wp:heading {"fontSize":"xxx-large"} -->
<h2 class="wp-block-heading has-xxx-large-font-size"><?php esc_html_e( 'What do you know?', 'newspack-block-theme' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:columns {"metadata":{"name":"<?php esc_attr_e( 'Questions', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":{"top":"var:preset|spacing|40","left":"var:preset|spacing|50"}}}} -->
<div class="wp-block-columns"><!-- wp:column {"width":"25%","style":{"spacing":{"blockGap":"var:preset|spacing|40"}}} -->
<div class="wp-block-column" style="flex-basis:25%"><!-- wp:paragraph {"fontSize":"small"} -->
<p class="has-small-font-size"><?php esc_html_e( 'You may know something I do not. Right now I am trying to find out:', 'newspack-block-theme' ); ?></p>
<!-- /wp:paragraph --></div>
<!-- /wp:column -->

<!-- wp:column {"width":"75%","style":{"spacing":{"blockGap":"var:preset|spacing|40"}}} -->
<div class="wp-block-column" style="flex-basis:75%"><!-- wp:paragraph {"fontSize":"x-large"} -->
<p class="has-x-large-font-size"><?php esc_html_e( '[Has your rent gone up this year? By how much?]', 'newspack-block-theme' ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:separator {"className":"is-style-wide"} -->
<hr class="wp-block-separator has-alpha-channel-opacity is-style-wide"/>
<!-- /wp:separator -->

<!-- wp:paragraph {"fontSize":"x-large"} -->
<p class="has-x-large-font-size"><?php esc_html_e( '[Have you waited more than a month for a repair?]', 'newspack-block-theme' ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:separator {"className":"is-style-wide"} -->
<hr class="wp-block-separator has-alpha-channel-opacity is-style-wide"/>
<!-- /wp:separator -->

<!-- wp:paragraph {"fontSize":"x-large"} -->
<p class="has-x-large-font-size"><?php esc_html_e( '[Do you work for the city or for a landlord? What should I know?]', 'newspack-block-theme' ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:buttons {"metadata":{"name":"<?php esc_attr_e( 'Button: hidden until you type a label', 'newspack-block-theme' ); ?>"}} -->
<div class="wp-block-buttons"><!-- wp:button {"placeholder":<?php echo wp_json_encode( __( 'Type a label, such as Send me a tip, then add your link', 'newspack-block-theme' ) ); ?>} -->
<div class="wp-block-button"><a class="wp-block-button__link wp-element-button"></a></div>
<!-- /wp:button --></div>
<!-- /wp:buttons -->

<!-- wp:paragraph {"fontSize":"small"} -->
<p class="has-small-font-size"><?php esc_html_e( 'Write to [email address], or call or text [phone number]. Tell me if you do not want your name used.', 'newspack-block-theme' ); ?></p>
<!-- /wp:paragraph --></div>
<!-- /wp:column --></div>
<!-- /wp:columns --></div>
<!-- /wp:group -->

<!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Earlier stories: choose the same category', 'newspack-block-theme' ); ?>"},"postsToShow":10,"moreButton":true,"style":{"spacing":{"margin":{"top":"var:preset|spacing|80"}}}} -->
<!-- wp:heading {"fontSize":"xx-large"} -->
<h2 class="wp-block-heading has-xx-large-font-size"><?php esc_html_e( 'More on [housing]', 'newspack-block-theme' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:newspack-blocks/content-loop-item {"className":"is-style-borders","style":{"spacing":{"blockGap":"var:preset|spacing|40"}},"layout":{"type":"default"}} -->
<!-- wp:columns {"metadata":{"name":"<?php esc_attr_e( 'Story', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":{"top":"var:preset|spacing|20","left":"var:preset|spacing|50"}}}} -->
<div class="wp-block-columns"><!-- wp:column {"width":"25%","style":{"spacing":{"blockGap":"var:preset|spacing|20"}}} -->
<div class="wp-block-column" style="flex-basis:25%"><!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}},"textColor":"contrast-2","fontSize":"x-small"} /--></div>
<!-- /wp:column -->

<!-- wp:column {"width":"75%","style":{"spacing":{"blockGap":"var:preset|spacing|20"}}} -->
<div class="wp-block-column" style="flex-basis:75%"><!-- wp:post-title {"level":3,"isLink":true,"fontSize":"large"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":26,"fontSize":"small"} /--></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
<!-- /wp:newspack-blocks/content-loop-item -->

<!-- wp:newspack-blocks/content-loop-load-more {"lock":{"move":true}} -->
<!-- wp:buttons -->
<div class="wp-block-buttons"><!-- wp:button {"tagName":"button"} -->
<div class="wp-block-button"><button type="button" class="wp-block-button__link wp-element-button"><?php esc_html_e( 'Load more stories', 'newspack-block-theme' ); ?></button></div>
<!-- /wp:button --></div>
<!-- /wp:buttons -->
<!-- /wp:newspack-blocks/content-loop-load-more -->
<!-- /wp:newspack-blocks/content-loop -->
