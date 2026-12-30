<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Mock of the newspack-newsletters email renderer. Inactive unless a test turns it on.
 *
 * @package Newspack\Tests
 */

namespace Newspack\Newsletters\Email_Renderers;

if ( ! class_exists( __NAMESPACE__ . '\Renderer_Controller' ) ) {
	/**
	 * Renderer mock.
	 */
	class Renderer_Controller {
 // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
		/**
		 * HTML to return from render_wc(), a callback that returns it, or null when the
		 * renderer is off.
		 *
		 * @var string|\Closure|null
		 */
		public static $html = null;

		/**
		 * Whether the renderer is on for a post type.
		 *
		 * @param string $post_type Post type.
		 */
		public static function is_active_for( string $post_type ): bool {
			return null !== self::$html
				&& in_array( $post_type, apply_filters( 'newspack_newsletters_woo_renderer_post_types', [] ), true );
		}

		/**
		 * Render a post.
		 *
		 * @param \WP_Post|null $post Post.
		 */
		public static function render_wc( ?\WP_Post $post ): string {
			if ( ! $post ) {
				return '';
			}
			return self::$html instanceof \Closure ? ( self::$html )( $post ) : (string) self::$html;
		}
	}
}
