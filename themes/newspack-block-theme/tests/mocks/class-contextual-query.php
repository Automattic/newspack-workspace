<?php
/**
 * Mock of the class of Newspack Content Blocks that knows the contextual loops of a template.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Content_Blocks;

/**
 * Mock class.
 */
class Contextual_Query {
	/**
	 * Contextual loops of the current template.
	 *
	 * @var array[]
	 */
	public static $blocks = [];

	/**
	 * Contextual loops of the current template.
	 *
	 * @return array[]
	 */
	public static function get_template_blocks() {
		return self::$blocks;
	}
}
