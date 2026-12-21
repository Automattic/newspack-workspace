<?php
/**
 * Title: Author Bio with Avatar
 * Slug: newspack-block-theme/author-bio-avatar
 * Categories: newspack-block-theme-author-bio
 * Viewport Width: 800
 * Inserter: yes
 * Block Types: newspack-blocks/author-profile, core/avatar, core/post-author-name, core/post-author-biography
 *
 * @package Newspack_Block_Theme
 */

?>
<!-- wp:group {"metadata":{"name":"<?php esc_html_e( 'Author Bio', 'newspack-block-theme' ); ?>"},"layout":{"type":"flex","orientation":"vertical","justifyContent":"stretch"}} -->
<div class="wp-block-group">

	<!-- wp:separator {"className":"is-style-wide"} -->
	<hr class="wp-block-separator has-alpha-channel-opacity is-style-wide"/>
	<!-- /wp:separator -->

	<!-- wp:newspack-blocks/author-profile {"isContextual":true,"layoutVersion":2,"variation":"avatar-left"} /-->

	<!-- wp:separator {"className":"is-style-wide"} -->
	<hr class="wp-block-separator has-alpha-channel-opacity is-style-wide"/>
	<!-- /wp:separator -->

</div>
<!-- /wp:group -->
