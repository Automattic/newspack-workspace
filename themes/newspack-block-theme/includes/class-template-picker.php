<?php
/**
 * Template picker shown when creating a new post.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Offers a choice of template when a new post is created, and stores a default
 * template per post type.
 */
final class Template_Picker {
	/**
	 * Option holding the default template slug for each post type.
	 *
	 * @var string
	 */
	const OPTION_NAME = 'newspack_block_theme_default_templates';

	/**
	 * Script handle.
	 *
	 * @var string
	 */
	const SCRIPT_HANDLE = 'newspack-block-theme-template-picker';

	/**
	 * Post types that open their own starter modal on creation.
	 *
	 * @var string[]
	 */
	const EXCLUDED_POST_TYPES = [ 'newspack_nl_cpt' ];

	/**
	 * Initializer.
	 */
	public static function init() {
		\add_action( 'init', [ __CLASS__, 'register_setting' ] );
		\add_action( 'enqueue_block_editor_assets', [ __CLASS__, 'enqueue_assets' ] );
	}

	/**
	 * Register the default templates option, exposed through the settings REST endpoint.
	 */
	public static function register_setting() {
		\register_setting(
			'options',
			self::OPTION_NAME,
			[
				'type'              => 'object',
				'description'       => \__( 'Default template for new posts, by post type.', 'newspack-block-theme' ),
				'default'           => [],
				'sanitize_callback' => [ __CLASS__, 'sanitize_default_templates' ],
				'show_in_rest'      => [
					'schema' => [
						'type'                 => 'object',
						'additionalProperties' => [
							'type' => 'string',
						],
					],
				],
			]
		);
	}

	/**
	 * Keep only entries that name an existing post type and one of its templates.
	 *
	 * An empty template means the theme default, so it is dropped rather than stored.
	 *
	 * @param mixed $value Raw option value.
	 * @return array<string, string> Template slugs keyed by post type.
	 */
	public static function sanitize_default_templates( $value ) {
		if ( ! is_array( $value ) ) {
			return [];
		}
		$sanitized = [];
		foreach ( $value as $post_type => $template ) {
			$post_type = \sanitize_key( (string) $post_type );
			if ( ! is_string( $template ) || ! \post_type_exists( $post_type ) ) {
				continue;
			}
			$template = \sanitize_text_field( $template );
			if ( '' === $template || ! self::is_available_template( $post_type, $template ) ) {
				continue;
			}
			$sanitized[ $post_type ] = $template;
		}
		return $sanitized;
	}

	/**
	 * Get the stored default template for a post type.
	 *
	 * @param string $post_type Post type.
	 * @return string Template slug, or an empty string for the theme default.
	 */
	public static function get_default_template( $post_type ) {
		$defaults = \get_option( self::OPTION_NAME, [] );
		if ( ! is_array( $defaults ) || empty( $defaults[ $post_type ] ) || ! is_string( $defaults[ $post_type ] ) ) {
			return '';
		}
		$template = $defaults[ $post_type ];
		return self::is_available_template( $post_type, $template ) ? $template : '';
	}

	/**
	 * Whether a post type gets the template picker.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function is_supported_post_type( $post_type ) {
		if ( in_array( $post_type, self::EXCLUDED_POST_TYPES, true ) ) {
			return false;
		}
		if ( ! \post_type_exists( $post_type ) || ! \is_post_type_viewable( $post_type ) || ! \post_type_supports( $post_type, 'editor' ) ) {
			return false;
		}
		return ! empty( self::get_templates( $post_type ) );
	}

	/**
	 * Enqueue the picker on the new post screen of a supported post type.
	 */
	public static function enqueue_assets() {
		$screen = \get_current_screen();
		if ( ! $screen || 'post' !== $screen->base || 'add' !== $screen->action || ! $screen->is_block_editor() ) {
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
	 * Saving a default goes through the settings endpoint, which requires
	 * `manage_options`, so the choice is offered only to users who can do both.
	 *
	 * @param string $post_type Post type.
	 * @return array{defaultTemplate: string, canSetDefault: bool, optionName: string}
	 */
	public static function get_script_data( $post_type ) {
		return [
			'defaultTemplate' => self::get_default_template( $post_type ),
			'canSetDefault'   => \current_user_can( 'edit_theme_options' ) && \current_user_can( 'manage_options' ),
			'optionName'      => self::OPTION_NAME,
		];
	}

	/**
	 * Custom templates available to a post type, keyed by slug.
	 *
	 * @param string $post_type Post type.
	 * @return array<string, string>
	 */
	private static function get_templates( $post_type ) {
		return \wp_get_theme()->get_page_templates( null, $post_type );
	}

	/**
	 * Whether a template slug is one of the post type's custom templates.
	 *
	 * @param string $post_type Post type.
	 * @param string $template  Template slug.
	 * @return bool
	 */
	private static function is_available_template( $post_type, $template ) {
		return array_key_exists( $template, self::get_templates( $post_type ) );
	}
}

Template_Picker::init();
