<?php
/**
 * Title: Questions and answers
 * Slug: newspack-block-theme/section-faq
 * Categories: newspack-block-theme-sections
 * Keywords: faq, explainer, questions, accordion
 * Viewport Width: 1400
 * Inserter: yes
 *
 * @package Newspack_Block_Theme
 */

$newspack_block_theme_questions = [
	[
		__( 'What happened?', 'newspack-block-theme' ),
		__( 'Start with the news in one or two sentences, for readers arriving late to the story.', 'newspack-block-theme' ),
	],
	[
		__( 'Why does it matter?', 'newspack-block-theme' ),
		__( 'Explain who is affected and what changes for them.', 'newspack-block-theme' ),
	],
	[
		__( 'What happens next?', 'newspack-block-theme' ),
		__( 'Note the dates, meetings or decisions readers should watch for.', 'newspack-block-theme' ),
	],
];
?>
<!-- wp:group {"metadata":{"name":"<?php esc_attr_e( 'Questions and answers', 'newspack-block-theme' ); ?>"},"layout":{"type":"constrained"}} -->
<div class="wp-block-group">
	<!-- wp:heading {"level":2} -->
	<h2 class="wp-block-heading"><?php esc_html_e( 'What you need to know', 'newspack-block-theme' ); ?></h2>
	<!-- /wp:heading -->

	<!-- wp:accordion -->
	<div role="group" class="wp-block-accordion">
		<?php foreach ( $newspack_block_theme_questions as $newspack_block_theme_question ) : ?>
		<!-- wp:accordion-item -->
		<div class="wp-block-accordion-item"><!-- wp:accordion-heading -->
		<h3 class="wp-block-accordion-heading has-icon has-icon-right"><button type="button" class="wp-block-accordion-heading__toggle"><span class="wp-block-accordion-heading__toggle-title"><?php echo esc_html( $newspack_block_theme_question[0] ); ?></span><span class="wp-block-accordion-heading__toggle-icon" aria-hidden="true">+</span></button></h3>
		<!-- /wp:accordion-heading -->

		<!-- wp:accordion-panel -->
		<div role="region" class="wp-block-accordion-panel"><!-- wp:paragraph -->
		<p><?php echo esc_html( $newspack_block_theme_question[1] ); ?></p>
		<!-- /wp:paragraph --></div>
		<!-- /wp:accordion-panel --></div>
		<!-- /wp:accordion-item -->
		<?php endforeach; ?>
	</div>
	<!-- /wp:accordion -->
</div>
<!-- /wp:group -->
