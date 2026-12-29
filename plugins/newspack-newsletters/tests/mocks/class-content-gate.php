<?php
/**
 * Mock Content_Gate class, standing in for the one in newspack-plugin.
 *
 * Only require this in a test that runs in its own process: the rest of the suite
 * checks what happens when the gate is absent.
 *
 * @package Newspack_Newsletters
 */

namespace Newspack;

if ( ! class_exists( '\Newspack\Content_Gate' ) ) {
	/**
	 * Returns markers in place of the gate's real assets.
	 */
	class Content_Gate {
		/**
		 * The gate's assets.
		 *
		 * @return array
		 */
		public static function get_gate_document_assets() {
			return [
				'head' => '<!--gate-head-->',
				'body' => '<!--gate-body-->',
			];
		}

		/**
		 * Whether the post is gated. Always yes.
		 *
		 * @param mixed $post The post being rendered.
		 * @return bool
		 */
		public static function restrict_rendered_post( $post ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
			return true;
		}
	}
}
