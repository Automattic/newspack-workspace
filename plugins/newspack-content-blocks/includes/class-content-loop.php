<?php
/**
 * Content Loop v2: a Content Loop whose items are built from child blocks.
 *
 * @package Newspack_Content_Blocks
 */

namespace Newspack_Content_Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and renders the Content Loop v2 parent and item template blocks.
 */
final class Content_Loop {
	const PARENT_BLOCK = 'newspack-blocks/content-loop';

	const ITEM_BLOCK = 'newspack-blocks/content-loop-item';

	const LOOP_POST_IDS_CONTEXT = 'newspack-blocks/loopPostIds';

	/**
	 * Add hooks.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'register_blocks' ] );
		add_filter( 'block_type_metadata', [ __CLASS__, 'filter_block_metadata' ] );
	}

	/**
	 * Whether Content Loop v2 is turned on for this site.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		/**
		 * Turns on the Content Loop v2 blocks.
		 *
		 * @constant NEWSPACK_CONTENT_LOOP_V2
		 * @type bool
		 * @default false
		 * @status draft
		 * @example define( 'NEWSPACK_CONTENT_LOOP_V2', true );
		 */
		return defined( 'NEWSPACK_CONTENT_LOOP_V2' ) && NEWSPACK_CONTENT_LOOP_V2;
	}

	/**
	 * Register both blocks. They are registered with the flag off too, so saved
	 * content keeps a render callback that prints nothing.
	 */
	public static function register_blocks() {
		register_block_type(
			NEWSPACK_CONTENT_BLOCKS_PLUGIN_DIR . 'src/blocks/content-loop',
			[
				'render_callback'   => [ __CLASS__, 'render_parent' ],
				'skip_inner_blocks' => true,
			]
		);
		register_block_type(
			NEWSPACK_CONTENT_BLOCKS_PLUGIN_DIR . 'src/blocks/content-loop-item',
			[
				'render_callback'   => [ __CLASS__, 'render_item' ],
				'skip_inner_blocks' => true,
			]
		);
	}

	/**
	 * Hide both blocks from the inserter while the flag is off. Done on the
	 * metadata, because `supports` passed to `register_block_type` would replace
	 * the whole block.json `supports`.
	 *
	 * @param array $metadata Block metadata from block.json.
	 * @return array
	 */
	public static function filter_block_metadata( $metadata ) {
		if ( ! isset( $metadata['name'] ) || ! in_array( $metadata['name'], [ self::PARENT_BLOCK, self::ITEM_BLOCK ], true ) ) {
			return $metadata;
		}
		if ( ! self::is_enabled() ) {
			$metadata['supports']             = $metadata['supports'] ?? [];
			$metadata['supports']['inserter'] = false;
		}
		return $metadata;
	}

	/**
	 * Render the parent block.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Saved inner content, unused.
	 * @param \WP_Block $block      Block instance.
	 * @return string
	 */
	public static function render_parent( $attributes, $content, $block ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		if ( ! self::is_enabled() ) {
			return '';
		}
		return '';
	}

	/**
	 * Render the item template block once per post.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Saved inner content, unused.
	 * @param \WP_Block $block      Block instance.
	 * @return string
	 */
	public static function render_item( $attributes, $content, $block ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		if ( ! self::is_enabled() ) {
			return '';
		}
		return '';
	}
}
