<?php
/**
 * Mock of the class of Newspack Content Blocks that limits a block's number of posts.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Content_Blocks;

/**
 * Mock class.
 */
class Blocks {
	/**
	 * Most posts a block may show.
	 *
	 * @var int
	 */
	public static $max = 100;

	/**
	 * Limit a number of posts.
	 *
	 * @param mixed $posts_to_show Number of posts.
	 * @return int
	 */
	public static function cap_posts_to_show( $posts_to_show ) {
		return min( self::$max, max( 1, (int) $posts_to_show ) );
	}
}
