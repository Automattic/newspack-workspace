<?php
/**
 * Title: Lead story banner
 * Slug: newspack-block-theme/section-hero
 * Categories: newspack-block-theme-sections
 * Keywords: hero, lead, banner, headline
 * Viewport Width: 1400
 * Inserter: yes
 *
 * @package Newspack_Block_Theme
 */

?>
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Lead story banner', 'newspack-block-theme' ); ?>"},"align":"full","className":"is-style-section-inverted","style":{"spacing":{"margin":{"top":"0","bottom":"0"},"padding":{"top":"var:preset|spacing|80","bottom":"var:preset|spacing|80"}},"@mobile":{"spacing":{"padding":{"top":"var:preset|spacing|60","bottom":"var:preset|spacing|60"}}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull is-style-section-inverted" style="margin-top:0;margin-bottom:0;padding-top:var(--wp--preset--spacing--80);padding-bottom:var(--wp--preset--spacing--80)">
	<!-- wp:paragraph {"className":"is-style-kicker"} -->
	<p class="is-style-kicker"><?php esc_html_e( 'Special report', 'newspack-block-theme' ); ?></p>
	<!-- /wp:paragraph -->

	<!-- wp:heading {"level":2,"fontSize":"xxxx-large"} -->
	<h2 class="wp-block-heading has-xxxx-large-font-size"><?php esc_html_e( 'The headline that leads today’s edition', 'newspack-block-theme' ); ?></h2>
	<!-- /wp:heading -->

	<!-- wp:paragraph {"className":"is-style-lede"} -->
	<p class="is-style-lede"><?php esc_html_e( 'Use this banner for the story that matters most today. Keep the summary to a sentence or two, then send readers to the full report.', 'newspack-block-theme' ); ?></p>
	<!-- /wp:paragraph -->

	<!-- wp:buttons -->
	<div class="wp-block-buttons">
		<!-- wp:button -->
		<div class="wp-block-button"><a class="wp-block-button__link wp-element-button"><?php esc_html_e( 'Read the full report', 'newspack-block-theme' ); ?></a></div>
		<!-- /wp:button -->
	</div>
	<!-- /wp:buttons -->
</div>
<!-- /wp:group -->
