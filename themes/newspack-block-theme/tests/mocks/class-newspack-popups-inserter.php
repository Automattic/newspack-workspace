<?php
/**
 * Mock of the class in Newspack Campaigns that provides archive prompts.
 *
 * @package Newspack_Block_Theme
 */

// phpcs:disable Squiz.Commenting, Universal.Files.SeparateFunctionsFromOO

class Newspack_Popups_Inserter {
	public static $prompts = [];

	public static $lookups = 0;

	public static $knows_total = true;

	public static function popups_for_post() {
		++self::$lookups;
		return self::$prompts;
	}

	public static function get_inline_prompt_html_for_archive_pages( $post_count, $tag = 'article', $archives_popups = null, $attrs = '', $total_posts = null ) {
		$total_posts = self::$knows_total && null !== $total_posts ? $total_posts : $GLOBALS['wp_query']->post_count;
		$output      = '';
		foreach ( $archives_popups ?? self::popups_for_post() as $prompt ) {
			$is_due  = $prompt['after'] === $post_count
				|| ( ! empty( $prompt['options']['archive_insertion_is_repeating'] ) && 0 === $post_count % $prompt['after'] )
				|| ( $prompt['after'] >= $total_posts && $post_count === $total_posts );
			$output .= $is_due ? '<' . trim( "$tag $attrs" ) . ">{$prompt['title']}" . do_blocks( $prompt['content'] ?? '' ) . "</$tag>" : '';
		}
		return $output;
	}
}
