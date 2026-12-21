<?php
/**
 * Title: Reader support box
 * Slug: newspack-block-theme/section-support
 * Categories: newspack-block-theme-sections
 * Keywords: donate, support, membership, contribution
 * Viewport Width: 1400
 * Inserter: yes
 *
 * @package Newspack_Block_Theme
 */

?>
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Reader support box', 'newspack-block-theme' ); ?>"},"align":"wide","layout":{"type":"constrained"}} -->
<div class="wp-block-group alignwide">
	<!-- wp:group {"className":"is-style-section-boxed","layout":{"type":"constrained"}} -->
	<div class="wp-block-group is-style-section-boxed">
		<!-- wp:heading {"textAlign":"center","level":2,"fontSize":"x-large"} -->
		<h2 class="wp-block-heading has-text-align-center has-x-large-font-size"><?php esc_html_e( 'Support independent local news', 'newspack-block-theme' ); ?></h2>
		<!-- /wp:heading -->

		<!-- wp:paragraph {"align":"center"} -->
		<p class="has-text-align-center"><?php esc_html_e( 'Readers like you make this reporting possible. A gift of any size keeps our stories free for everyone.', 'newspack-block-theme' ); ?></p>
		<!-- /wp:paragraph -->

		<!-- wp:buttons {"layout":{"type":"flex","justifyContent":"center"}} -->
		<div class="wp-block-buttons">
			<!-- wp:button -->
			<div class="wp-block-button"><a class="wp-block-button__link wp-element-button"><?php esc_html_e( 'Donate', 'newspack-block-theme' ); ?></a></div>
			<!-- /wp:button -->
		</div>
		<!-- /wp:buttons -->
	</div>
	<!-- /wp:group -->
</div>
<!-- /wp:group -->
