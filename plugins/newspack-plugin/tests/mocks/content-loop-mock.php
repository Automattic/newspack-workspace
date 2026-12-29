<?php // phpcs:disable WordPress.Files.FileName.InvalidClassFileName -- mirrors the plugin's class name.
/**
 * Stand-in for the Content Loop v2 class of newspack-content-blocks.
 *
 * @package Newspack\Tests
 */

namespace Newspack_Content_Blocks;

if ( ! class_exists( __NAMESPACE__ . '\Content_Loop' ) ) {
	/**
	 * The part of the class that the plugin calls.
	 */
	final class Content_Loop {

		/**
		 * Whether the site offers v2. Off, so that loading this file changes
		 * nothing for other tests.
		 *
		 * @var bool
		 */
		public static $available = false;

		/**
		 * Put v2 blocks in place of v1 ones, from the shared replacements and
		 * the caller's own.
		 *
		 * @param string $content      Markup.
		 * @param string $replacements Path of the caller's replacements file.
		 * @return string
		 */
		public static function replace_v1_blocks( string $content, string $replacements = '' ): string {
			if ( ! self::$available ) {
				return $content;
			}
			$own_blocks = '' === $replacements ? [] : require $replacements;
			return strtr( $content, $own_blocks + require dirname( __DIR__, 3 ) . '/newspack-content-blocks/src/block-patterns/homepage-posts-v2.php' );
		}
	}
}
