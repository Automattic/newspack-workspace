<?php
/**
 * Mock of the class in Newspack Campaigns that provides archive prompts.
 *
 * @package Newspack_Block_Theme
 */

// phpcs:disable Squiz.Commenting, Universal.Files.SeparateFunctionsFromOO

class Newspack_Popups_Inserter {
	public static $prompt_after = 0;

	public static function get_inline_prompt_html_for_archive_pages( $post_count, $tag = 'article' ) {
		return $post_count === self::$prompt_after ? "<$tag>Archive prompt</$tag>" : '';
	}
}
