<?php
/**
 * Template picker shown when creating a new post.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Offers a choice of template when a new post is created, and applies the
 * default template stored for each post type.
 *
 * Defaults are stored in the `{post_type}_template_default` theme mods, the
 * same ones Newspack > Settings > Advanced uses for posts and pages, with
 * 'default' meaning the theme's own template.
 */
final class Template_Picker {
	/**
	 * Script handle.
	 *
	 * @var string
	 */
	const SCRIPT_HANDLE = 'newspack-block-theme-template-picker';

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	const REST_NAMESPACE = 'newspack-block-theme/v1';

	/**
	 * Stored value meaning the theme's own template.
	 *
	 * @var string
	 */
	const THEME_DEFAULT = 'default';

	/**
	 * Custom templates by post type, cached for the request.
	 *
	 * @var array<string, array<string, string>>
	 */
	private static array $templates = [];

	/**
	 * Initializer.
	 */
	public static function init(): void {
		\add_action( 'wp_insert_post', [ __CLASS__, 'apply_default_template' ], 10, 3 );
		\add_action( 'rest_api_init', [ __CLASS__, 'register_rest_routes' ] );
		\add_action( 'enqueue_block_editor_assets', [ __CLASS__, 'enqueue_assets' ] );
		\add_action( 'clean_post_cache', [ __CLASS__, 'flush_templates' ], 10, 2 );
	}

	/**
	 * Forget the cached templates when a template changes.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 */
	public static function flush_templates( int $post_id, \WP_Post $post ): void {
		if ( 'wp_template' === $post->post_type ) {
			self::$templates = [];
		}
	}

	/**
	 * Name of the theme mod holding a post type's default template.
	 *
	 * @param string $post_type Post type.
	 * @return string
	 */
	public static function get_theme_mod_name( string $post_type ): string {
		return $post_type . '_template_default';
	}

	/**
	 * Get the stored default template for a post type.
	 *
	 * @param string $post_type Post type.
	 * @return string Template slug, or an empty string for the theme default.
	 */
	public static function get_default_template( string $post_type ): string {
		$template = \get_theme_mod( self::get_theme_mod_name( $post_type ), self::THEME_DEFAULT );
		if ( ! is_string( $template ) || self::THEME_DEFAULT === $template ) {
			return '';
		}
		return self::is_available_template( $post_type, $template ) ? $template : '';
	}

	/**
	 * Whether a post type gets the template picker.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function is_supported_post_type( string $post_type ): bool {
		/**
		 * Filters the post types that never get the template picker, such as
		 * those that open their own starter modal on creation.
		 *
		 * @param string[] $post_types Post type slugs.
		 */
		$excluded = (array) \apply_filters( 'newspack_block_theme_template_picker_excluded_post_types', [ 'newspack_nl_cpt' ] );
		if ( in_array( $post_type, $excluded, true ) ) {
			return false;
		}
		if ( ! \post_type_exists( $post_type ) || ! \is_post_type_viewable( $post_type ) || ! \post_type_supports( $post_type, 'editor' ) ) {
			return false;
		}
		return ! empty( self::get_templates( $post_type ) );
	}

	/**
	 * Give a new post its post type's default template.
	 *
	 * Runs only for the auto-draft the editor creates, so imports and posts
	 * created through the API keep the template they were given. Newspack applies
	 * the default to posts and pages itself when it is active.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 * @param bool     $update  Whether this is an update to an existing post.
	 */
	public static function apply_default_template( int $post_id, \WP_Post $post, bool $update ): void {
		if ( $update || 'auto-draft' !== $post->post_status ) {
			return;
		}
		if ( in_array( $post->post_type, [ 'post', 'page' ], true ) && self::newspack_applies_defaults() ) {
			return;
		}
		if ( ! self::is_supported_post_type( $post->post_type ) ) {
			return;
		}
		$template = self::get_default_template( $post->post_type );
		if ( '' === $template ) {
			return;
		}
		\update_post_meta( $post_id, '_wp_page_template', $template );
	}

	/**
	 * Register the route that saves a post type's default template.
	 */
	public static function register_rest_routes(): void {
		\register_rest_route(
			self::REST_NAMESPACE,
			'/default-template',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ __CLASS__, 'api_save_default_template' ],
				'permission_callback' => function () {
					return \current_user_can( 'edit_theme_options' );
				},
				'args'                => [
					'post_type' => [
						'type'     => 'string',
						'required' => true,
					],
					'template'  => [
						'type'     => 'string',
						'required' => true,
					],
				],
			]
		);
	}

	/**
	 * Save a post type's default template.
	 *
	 * The template is checked against the raw slug: text sanitizing strips
	 * percent-encoded characters, which valid slugs can contain.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function api_save_default_template( \WP_REST_Request $request ) {
		$post_type = (string) $request->get_param( 'post_type' );
		$template  = (string) $request->get_param( 'template' );

		if ( ! self::is_supported_post_type( $post_type ) ) {
			return new \WP_Error(
				'newspack_block_theme_invalid_post_type',
				\__( 'This content type doesn’t use templates.', 'newspack-block-theme' ),
				[ 'status' => 400 ]
			);
		}
		if ( '' !== $template && self::THEME_DEFAULT !== $template && ! self::is_available_template( $post_type, $template ) ) {
			return new \WP_Error(
				'newspack_block_theme_invalid_template',
				\__( 'This template isn’t available for this content type.', 'newspack-block-theme' ),
				[ 'status' => 400 ]
			);
		}

		\set_theme_mod( self::get_theme_mod_name( $post_type ), '' === $template ? self::THEME_DEFAULT : $template );

		return \rest_ensure_response(
			[
				'post_type' => $post_type,
				'template'  => self::get_default_template( $post_type ),
			]
		);
	}

	/**
	 * Enqueue the picker in the editor of a supported post type. It opens on its
	 * own for new posts, and from the editor's More menu on any post.
	 */
	public static function enqueue_assets(): void {
		$screen = \get_current_screen();
		if ( ! $screen || 'post' !== $screen->base || ! $screen->is_block_editor() ) {
			return;
		}
		$post_type = $screen->post_type;
		if ( ! self::is_supported_post_type( $post_type ) ) {
			return;
		}

		$asset_file = \get_parent_theme_file_path( 'dist/template-picker.asset.php' );
		if ( ! file_exists( $asset_file ) ) {
			return;
		}
		$asset = require $asset_file;

		\wp_enqueue_script(
			self::SCRIPT_HANDLE,
			\get_parent_theme_file_uri( 'dist/template-picker.js' ),
			$asset['dependencies'],
			$asset['version'],
			true
		);
		\wp_set_script_translations( self::SCRIPT_HANDLE, 'newspack-block-theme' );
		\wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.newspackBlockThemeTemplatePicker = ' . \wp_json_encode( self::get_script_data( $post_type ) ) . ';',
			'before'
		);

		if ( file_exists( \get_parent_theme_file_path( 'dist/template-picker.css' ) ) ) {
			\wp_enqueue_style(
				self::SCRIPT_HANDLE,
				\get_parent_theme_file_uri( 'dist/template-picker.css' ),
				[ 'wp-components' ],
				$asset['version']
			);
		}
	}

	/**
	 * Data the picker needs on the client.
	 *
	 * @param string $post_type Post type.
	 * @return array{defaultTemplate: string, canSetDefault: bool}
	 */
	public static function get_script_data( string $post_type ): array {
		return [
			'defaultTemplate' => self::get_default_template( $post_type ),
			'canSetDefault'   => \current_user_can( 'edit_theme_options' ),
		];
	}

	/**
	 * Whether Newspack applies the default template to new posts and pages.
	 *
	 * @return bool
	 */
	private static function newspack_applies_defaults(): bool {
		return false !== \has_action( 'wp_insert_post', [ 'Newspack\Default_Templates', 'maybe_set_default_template' ] );
	}

	/**
	 * Custom templates available to a post type, keyed by slug.
	 *
	 * @param string $post_type Post type.
	 * @return array<string, string>
	 */
	private static function get_templates( string $post_type ): array {
		if ( ! isset( self::$templates[ $post_type ] ) ) {
			self::$templates[ $post_type ] = \wp_get_theme()->get_page_templates( null, $post_type );
		}
		return self::$templates[ $post_type ];
	}

	/**
	 * Whether a template slug is one of the post type's custom templates.
	 *
	 * @param string $post_type Post type.
	 * @param string $template  Template slug.
	 * @return bool
	 */
	private static function is_available_template( string $post_type, string $template ): bool {
		return array_key_exists( $template, self::get_templates( $post_type ) );
	}
}

Template_Picker::init();
