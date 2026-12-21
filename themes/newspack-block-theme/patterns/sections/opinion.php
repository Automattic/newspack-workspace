<?php
/**
 * Title: Opinion strip
 * Slug: newspack-block-theme/section-opinion
 * Categories: newspack-block-theme-sections
 * Keywords: opinion, columns, commentary, voices
 * Viewport Width: 1400
 * Inserter: yes
 *
 * @package Newspack_Block_Theme
 */

$newspack_block_theme_opinions = [
	[
		__( 'What the new budget leaves out', 'newspack-block-theme' ),
		__( 'A columnist’s argument, summed up in a sentence that makes readers want the rest.', 'newspack-block-theme' ),
		__( 'Columnist name', 'newspack-block-theme' ),
	],
	[
		__( 'The case for slower streets downtown', 'newspack-block-theme' ),
		__( 'A guest writer’s view on a question the community is arguing about this week.', 'newspack-block-theme' ),
		__( 'Guest writer name', 'newspack-block-theme' ),
	],
	[
		__( 'Letters: readers answer back', 'newspack-block-theme' ),
		__( 'A selection of letters from readers, edited for length and clarity.', 'newspack-block-theme' ),
		__( 'From our readers', 'newspack-block-theme' ),
	],
];
?>
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Opinion strip', 'newspack-block-theme' ); ?>"},"align":"full","className":"is-style-section-highlight","style":{"spacing":{"margin":{"top":"0","bottom":"0"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull is-style-section-highlight" style="margin-top:0;margin-bottom:0">
	<!-- wp:group {"align":"wide","layout":{"type":"default"}} -->
	<div class="wp-block-group alignwide">
		<!-- wp:heading {"className":"is-style-kicker"} -->
		<h2 class="wp-block-heading is-style-kicker"><?php esc_html_e( 'Opinion', 'newspack-block-theme' ); ?></h2>
		<!-- /wp:heading -->

		<!-- wp:columns {"style":{"spacing":{"blockGap":{"left":"var:preset|spacing|50"}}}} -->
		<div class="wp-block-columns">
			<?php foreach ( $newspack_block_theme_opinions as $newspack_block_theme_opinion ) : ?>
			<!-- wp:column -->
			<div class="wp-block-column">
				<!-- wp:heading {"level":3,"fontSize":"large"} -->
				<h3 class="wp-block-heading has-large-font-size"><?php echo esc_html( $newspack_block_theme_opinion[0] ); ?></h3>
				<!-- /wp:heading -->

				<!-- wp:paragraph {"fontSize":"small"} -->
				<p class="has-small-font-size"><?php echo esc_html( $newspack_block_theme_opinion[1] ); ?></p>
				<!-- /wp:paragraph -->

				<!-- wp:paragraph {"textColor":"contrast-3","fontSize":"x-small"} -->
				<p class="has-contrast-3-color has-text-color has-x-small-font-size"><?php echo esc_html( $newspack_block_theme_opinion[2] ); ?></p>
				<!-- /wp:paragraph -->
			</div>
			<!-- /wp:column -->
			<?php endforeach; ?>
		</div>
		<!-- /wp:columns -->
	</div>
	<!-- /wp:group -->
</div>
<!-- /wp:group -->
