<?php
/**
 * Mock of the class in Newspack Campaigns that knows where a prompt belongs.
 *
 * @package Newspack_Block_Theme
 */

// phpcs:disable Squiz.Commenting

class Newspack_Popups_Model {
	public static function should_be_inserted_in_archive_pages( $popup ) {
		return 'archives' === $popup['placement'];
	}
}
