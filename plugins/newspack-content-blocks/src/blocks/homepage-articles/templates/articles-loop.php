<?php
/**
 * Articles loop template.
 *
 * @package WordPress
 * @global \WP_Query $article_query Article query.
 * @global array     $attributes
 * @global array     $newspack_blocks_post_id
 */

call_user_func(
	function( $data ) {
		$attributes    = $data['attributes'];
		$article_query = $data['article_query'];

		global $newspack_blocks_post_id;
		do_action( 'newspack_blocks_homepage_posts_before_render' );

		\Newspack_Content_Blocks\Blocks::filter_excerpt( $attributes );

		$dedup_source = \Newspack_Content_Blocks\Contextual_Query::is_contextual( $attributes ) ? \Newspack_Content_Blocks\Contextual_Query::DEDUP_MARKER : true;

		while ( $article_query->have_posts() ) {
			$article_query->the_post();
			if ( \Newspack_Content_Blocks\Blocks::should_deduplicate_block( $attributes ) ) {
				$newspack_blocks_post_id[ get_the_ID() ] = $dedup_source;
			}
			echo \Newspack_Content_Blocks\Blocks::template_inc( __DIR__ . '/article.php', array( 'attributes' => $attributes ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		\Newspack_Content_Blocks\Blocks::remove_excerpt_filter();

		do_action( 'newspack_blocks_homepage_posts_after_render' );
		wp_reset_postdata();
	},
	$data // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UndefinedVariable
);
