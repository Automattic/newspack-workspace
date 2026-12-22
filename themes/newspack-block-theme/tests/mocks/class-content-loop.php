<?php
/**
 * Mock of the class of Newspack Content Blocks that knows where a loop is.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Content_Blocks;

/**
 * Mock class.
 */
class Content_Loop {
	/**
	 * Whether the loop is in the template or in the content of a post.
	 *
	 * @var string
	 */
	public static $source = 'template';

	/**
	 * Where the loop rendering now is.
	 *
	 * @return array
	 */
	public static function get_location() {
		return [ 'source' => self::$source ];
	}
}
