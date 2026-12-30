<?php
/**
 * Title: What changed
 * Slug: newspack-block-theme/page-what-changed
 * Categories: newspack-block-theme-pages
 * Keywords: impact, results, accountability, donors, grants, full page
 * Block Types: core/post-content
 * Post Types: page
 * Viewport Width: 1400
 * Description: For showing donors and grant makers what your reporting led to. Write one short post for each result, with the result as the headline, and put them in one category. Choose that category in both lists; the newest comes first. No pictures needed. The lists stay hidden until you show them, so ordinary news never appears as a result.
 *
 * @package Newspack_Block_Theme
 */

$newspack_block_theme_donate_url = \Newspack_Block_Theme\Patterns::get_donation_page_url();

?>
<!-- wp:paragraph {"placeholder":"<?php esc_attr_e( 'The results are hidden until you set them up. In List View, select Results, click Hidden in the toolbar and untick “Omit from published content”. Then choose the category of your results in both lists.', 'newspack-block-theme' ); ?>","metadata":{"name":"<?php esc_attr_e( 'How to start', 'newspack-block-theme' ); ?>"}} -->
<p></p>
<!-- /wp:paragraph -->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Results: show this, then choose the category', 'newspack-block-theme' ); ?>","blockVisibility":false},"align":"full","layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull"><!-- wp:paragraph {"metadata":{"name":"<?php esc_attr_e( 'Introduction', 'newspack-block-theme' ); ?>"},"fontSize":"large"} -->
<p class="has-large-font-size"><?php esc_html_e( 'What happened after we reported on it, newest first.', 'newspack-block-theme' ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Newest result: choose the category', 'newspack-block-theme' ); ?>"},"postsToShow":1,"align":"wide","style":{"spacing":{"margin":{"top":"var:preset|spacing|80"}}}} -->
<!-- wp:newspack-blocks/content-loop-item {"layout":{"type":"default"}} -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Result', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|40"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-title {"isLink":true,"style":{"@tablet":{"typography":{"fontSize":"3rem"}}},"fontSize":"xxxxx-large"} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Date and summary', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":{"top":"var:preset|spacing|20","left":"var:preset|spacing|50"}}},"layout":{"type":"grid","columnCount":6,"minimumColumnWidth":"6.5rem"}} -->
<div class="wp-block-group"><!-- wp:post-date {"style":{"spacing":{"padding":{"top":"var:preset|spacing|20"}}},"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Summary', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20"},"layout":{"columnSpan":4}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":40,"fontSize":"large"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop -->

<!-- wp:newspack-blocks/content-loop {"metadata":{"name":"<?php esc_attr_e( 'Earlier results: choose the same category', 'newspack-block-theme' ); ?>"},"postsToShow":19,"align":"wide","style":{"spacing":{"margin":{"top":"var:preset|spacing|80"},"padding":{"top":"var:preset|spacing|80","bottom":"var:preset|spacing|50"}}}} -->
<!-- wp:newspack-blocks/content-loop-item {"className":"is-style-borders","style":{"spacing":{"blockGap":"var:preset|spacing|60"}},"layout":{"type":"default"}} -->
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Result', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":{"top":"var:preset|spacing|20","left":"var:preset|spacing|50"}}},"layout":{"type":"grid","columnCount":6,"minimumColumnWidth":"6.5rem"}} -->
<div class="wp-block-group"><!-- wp:post-date {"style":{"spacing":{"padding":{"top":"var:preset|spacing|20"}}},"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /-->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Headline and summary', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|20"},"layout":{"columnSpan":4}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:post-title {"isLink":true,"fontSize":"x-large"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false,"excerptLength":40,"fontSize":"small"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
<!-- /wp:newspack-blocks/content-loop-item -->
<!-- /wp:newspack-blocks/content-loop --></div>
<!-- /wp:group -->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Donation request', 'newspack-block-theme' ); ?>"},"align":"full","className":"is-style-section-accent","style":{"spacing":{"blockGap":"var:preset|spacing|40","margin":{"top":"var:preset|spacing|80"},"padding":{"top":"var:preset|spacing|80","bottom":"var:preset|spacing|80"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull is-style-section-accent" style="margin-top:var(--wp--preset--spacing--80);padding-top:var(--wp--preset--spacing--80);padding-bottom:var(--wp--preset--spacing--80)"><!-- wp:heading {"fontSize":"xxx-large"} -->
<h2 class="wp-block-heading has-xxx-large-font-size"><?php esc_html_e( 'The next result takes time', 'newspack-block-theme' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:paragraph {"fontSize":"large"} -->
<p class="has-large-font-size"><?php esc_html_e( 'Someone has to read the files, make the calls and go back a year later. A gift pays for that.', 'newspack-block-theme' ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:buttons -->
<div class="wp-block-buttons"><!-- wp:button -->
<div class="wp-block-button"><a class="wp-block-button__link wp-element-button"<?php echo $newspack_block_theme_donate_url ? ' href="' . esc_url( $newspack_block_theme_donate_url ) . '"' : ''; ?>><?php esc_html_e( 'Donate', 'newspack-block-theme' ); ?></a></div>
<!-- /wp:button --></div>
<!-- /wp:buttons --></div>
<!-- /wp:group -->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'What we count', 'newspack-block-theme' ); ?>"},"align":"wide","style":{"spacing":{"blockGap":{"top":"var:preset|spacing|20","left":"var:preset|spacing|50"},"margin":{"top":"var:preset|spacing|80"},"padding":{"bottom":"var:preset|spacing|80"}}},"layout":{"type":"grid","columnCount":6,"minimumColumnWidth":"6.5rem"}} -->
<div class="wp-block-group alignwide" style="margin-top:var(--wp--preset--spacing--80);padding-bottom:var(--wp--preset--spacing--80)"><!-- wp:heading {"fontSize":"medium"} -->
<h2 class="wp-block-heading has-medium-font-size"><?php esc_html_e( 'What we count', 'newspack-block-theme' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Rule and contact', 'newspack-block-theme' ); ?>"},"style":{"spacing":{"blockGap":"var:preset|spacing|30"},"layout":{"columnSpan":4}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:paragraph {"fontSize":"medium"} -->
<p class="has-medium-font-size"><?php esc_html_e( 'A result goes on this page when a rule, a budget or a decision changed after we reported on it. If others worked on it too, we say so.', 'newspack-block-theme' ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:paragraph {"fontSize":"small"} -->
<p class="has-small-font-size"><?php esc_html_e( 'Questions about a result? [Write to us].', 'newspack-block-theme' ); ?></p>
<!-- /wp:paragraph --></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
