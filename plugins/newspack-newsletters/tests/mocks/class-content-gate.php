<?php
/**
 * Mock Content_Gate class, standing in for the one in newspack-plugin.
 *
 * Not loaded from the bootstrap. The rest of this suite runs with the gate
 * absent, which is what pins the no-op path, so a test that needs the gate
 * present requires this file in a process of its own.
 *
 * @package Newspack_Newsletters
 */

namespace Newspack;

if ( ! class_exists( '\Newspack\Content_Gate' ) ) {
	/**
	 * Stands in for the gate's three asset getters.
	 *
	 * Each returns a marker instead of real tags. What the tags hold is pinned on
	 * the other side of the boundary, in newspack-plugin's Test_Gate_Asset_Tags;
	 * what this stand-in is here for is where each one lands in the document.
	 */
	class Content_Gate {
		/**
		 * The gate's stylesheet tags.
		 *
		 * @return string
		 */
		public static function get_gate_style_tags() {
			return '<!--gate-styles-->';
		}

		/**
		 * The gate's script tags.
		 *
		 * @return string
		 */
		public static function get_gate_script_tags() {
			return '<!--gate-scripts-->';
		}

		/**
		 * The markup the gate's scripts act on.
		 *
		 * @return string
		 */
		public static function get_gate_footer_markup() {
			return '<!--gate-footer-->';
		}

		/**
		 * Whether the post is gated, and the hook the asset filter hangs off.
		 *
		 * Answers yes so the staging path reaches the point where it attaches
		 * `add_gate_assets()`. The real one stages a teaser and the gate's markup;
		 * nothing here needs that, only the answer.
		 *
		 * @param mixed $post The post being rendered.
		 * @return bool
		 */
		public static function restrict_rendered_post( $post ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
			return true;
		}
	}
}
