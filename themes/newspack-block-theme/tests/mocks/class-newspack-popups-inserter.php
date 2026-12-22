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

	public static function popups_for_post() {
		++self::$lookups;
		return self::$prompts;
	}

	public static function get_inline_prompt_html_for_archive_pages( $post_count, $tag = 'article', $archives_popups = null ) {
		$output = '';
		foreach ( $archives_popups ?? self::popups_for_post() as $prompt ) {
			$output .= $prompt['after'] === $post_count ? "<$tag>{$prompt['title']}</$tag>" : '';
		}
		return $output;
	}
}
