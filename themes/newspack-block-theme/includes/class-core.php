<?php
/**
 * Newspack Block Theme core.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Main Core class.
 * Primary theme functionaltiy.
 */
final class Core {
	/**
	 * Initializer.
	 */
	public static function init() {
		\add_action( 'after_setup_theme', [ __CLASS__, 'theme_support' ] );
		\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'theme_styles' ] );
		\add_action( 'enqueue_block_assets', [ __CLASS__, 'enqueue_block_assets' ] );
		\add_action( 'enqueue_block_editor_assets', [ __CLASS__, 'enqueue_block_editor_assets' ] );
		\add_filter( 'body_class', [ __CLASS__, 'body_class' ] );
		\add_filter( 'block_type_metadata', [ __CLASS__, 'block_variations' ] );
		\add_filter( 'default_template_types', [ __CLASS__, 'register_newsletter_template_types' ] );
		\add_filter( 'default_wp_template_part_areas', [ __CLASS__, 'register_sidebar_area' ] );
		\add_filter( 'frontpage_template_hierarchy', [ __CLASS__, 'frontpage_template_hierarchy' ] );
	}

	/**
	 * Leaves the front page template out when the front page lists the latest posts.
	 *
	 * The front page template shows a page's content, so on a front page of latest posts
	 * it would print the first post's body instead of the posts list in the home template.
	 * Core runs this filter with file names for the front end and with slugs for the Site
	 * Editor, so both are removed. A front page template edited in the Site Editor stays,
	 * since the publisher may have adapted it for latest posts.
	 *
	 * @param string[] $templates Front page template candidates.
	 * @return string[]
	 */
	public static function frontpage_template_hierarchy( $templates ) {
		if ( 'posts' !== \get_option( 'show_on_front' ) ) {
			return $templates;
		}
		$customized = \get_block_template( \get_stylesheet() . '//front-page' );
		if ( $customized && 'custom' === $customized->source ) {
			return $templates;
		}
		return array_values( array_diff( $templates, [ 'front-page.php', 'front-page' ] ) );
	}

	/**
	 * Adds a Sidebar template part area, so sidebars are grouped in the Site Editor and
	 * anything listing template parts by area (such as per-brand sidebars) can offer only sidebars.
	 *
	 * @param array $areas Template part areas.
	 * @return array
	 */
	public static function register_sidebar_area( $areas ) {
		$areas[] = [
			'area'        => 'sidebar',
			'label'       => \esc_html__( 'Sidebar', 'newspack-block-theme' ),
			'description' => \esc_html__( 'Sidebars hold content shown next to a post, such as on the Sidebar Layout post template.', 'newspack-block-theme' ),
			'icon'        => 'sidebar',
			'area_tag'    => 'aside',
		];
		return $areas;
	}

	/**
	 * Sets up theme defaults and registers support for various WordPress features.
	 *
	 * @since Newspack Block Theme 1.0
	 *
	 * @return void
	 */
	public static function theme_support() {
		// Enqueue editor styles. Loaded from dist/ because a child theme's style.css would replace a root style.css here.
		\add_editor_style( 'dist/style.css' );

		// Make theme available for translation.
		\load_theme_textdomain( 'newspack-block-theme' );

		\add_theme_support( 'post-subtitle' );
		\add_theme_support( 'newspack-ui-theme-style' );
	}

	/**
	 * Enqueue styles.
	 *
	 * @since Newspack Block Theme 1.0
	 *
	 * @return void
	 */
	public static function theme_styles() {
		// Register theme stylesheet.
		\wp_register_style(
			'newspack_block_theme-style',
			\get_parent_theme_file_uri( 'style.css' ),
			array(),
			\wp_get_theme( \get_template() )->get( 'Version' )
		);

		// Enqueue theme stylesheet.
		\wp_enqueue_style( 'newspack_block_theme-style' );
	}

	/**
	 * Enqueue editor scripts.
	 */
	public static function enqueue_block_assets() {
		if ( ! wp_should_load_block_editor_scripts_and_styles() ) {
			return;
		}
		// Enqueue editor JavaScript.
		$asset = self::get_editor_asset();
		wp_enqueue_script( 'editor-script', get_parent_theme_file_uri( 'dist/editor.js' ), array_values( array_unique( array_merge( [ 'wp-blocks', 'wp-dom' ], $asset['dependencies'] ) ) ), $asset['version'], true );
		wp_set_script_translations( 'editor-script', 'newspack-block-theme' );
	}

	/**
	 * The dependencies and version webpack wrote for the editor bundle.
	 *
	 * @return array The asset data. Without a build, no dependencies and the theme's version.
	 */
	private static function get_editor_asset() {
		$file  = get_parent_theme_file_path( 'dist/editor.asset.php' );
		$asset = is_readable( $file ) ? require $file : [];

		return [
			'dependencies' => $asset['dependencies'] ?? [],
			'version'      => $asset['version'] ?? wp_get_theme( get_template() )->get( 'Version' ),
		];
	}

	/**
	 * Enqueue styles for the editor interface, outside the canvas.
	 */
	public static function enqueue_block_editor_assets() {
		$asset = self::get_editor_asset();
		wp_enqueue_style( 'newspack-block-theme-editor', get_parent_theme_file_uri( 'dist/editor.css' ), [], $asset['version'] );
	}

	/**
	 * Body class.
	 *
	 * @since Newspack Block Theme 1.0
	 *
	 * @param array $classes Array of body class names.
	 * @return array Modified array of body class names.
	 */
	public static function body_class( $classes ) {
		$global_settings = wp_get_global_settings();

		$classes[] = 'theme-variation-' . esc_attr(
			$global_settings['custom']['className'] ?? 'default'
		);

		return $classes;
	}

	/**
	 * Register the newsletter post type's hierarchy templates as default template types.
	 *
	 * Marks them as hierarchy templates so they apply automatically to newsletters
	 * rather than appearing as assignable templates for other post types.
	 *
	 * @param array[] $template_types The default template types.
	 * @return array[] Modified default template types.
	 */
	public static function register_newsletter_template_types( $template_types ) {
		$template_types['single-newspack_nl_cpt']  = [
			'title'       => \__( 'Single Newsletter', 'newspack-block-theme' ),
			'description' => \__( 'Displays a single newsletter.', 'newspack-block-theme' ),
		];
		$template_types['archive-newspack_nl_cpt'] = [
			'title'       => \__( 'Newsletter Archive', 'newspack-block-theme' ),
			'description' => \__( 'Displays the newsletter archive.', 'newspack-block-theme' ),
		];

		return $template_types;
	}

	/**
	 * Add block variations.
	 *
	 * @since Newspack Block Theme 1.0
	 *
	 * We may be able to replace this with JavaScript; I'm unclear whether isDefault isn't working, or just not working as I expect it to.
	 * See: https://github.com/WordPress/gutenberg/issues/28119
	 *
	 * @param array $metadata Block metadata.
	 * @return array Block metadata.
	 */
	public static function block_variations( $metadata ) {
		if ( $metadata['name'] == 'core/search' ) {
			$metadata['attributes']['buttonPosition']['default'] = 'button-inside';
			$metadata['attributes']['buttonUseIcon']['default']  = true;
			$metadata['attributes']['placeholder']['default']    = esc_html__( 'Search posts, categories, authors…', 'newspack-block-theme' );
			$metadata['attributes']['showLabel']['default']      = false;
		}
		if ( $metadata['name'] == 'core/navigation' ) {
			$metadata['attributes']['overlayMenu']['default'] = 'never';
		}
		return $metadata;
	}
}

Core::init();
