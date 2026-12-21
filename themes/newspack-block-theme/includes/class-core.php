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
	 * Theme mod recording that saved template parts were moved to the theme's own areas.
	 */
	const TEMPLATE_PART_AREAS_MIGRATED = 'newspack_template_part_areas_migrated';

	/**
	 * Template parts the migration reads at a time.
	 */
	const MIGRATION_PAGE_SIZE = 100;

	/**
	 * Areas of the desktop and mobile parts, which are also the class names marking the
	 * blocks that load them in the Header and Footer.
	 */
	const SLOT_AREAS = [ 'header-desktop', 'header-mobile', 'footer-desktop', 'footer-mobile' ];

	/**
	 * Post meta Newspack Multibranded Site stores on a per-brand copy of a part: the brand's
	 * term ID and the slot, as `<term ID>:<slot>`.
	 */
	const BRAND_COPY_META_KEY = '_newspack_brand_copy';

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
		\add_filter( 'default_wp_template_part_areas', [ __CLASS__, 'register_template_part_areas' ] );
		\add_action( 'init', [ __CLASS__, 'migrate_template_part_areas' ] );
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
	 * Adds the theme's template part areas: a Sidebar area, and one area for each of the
	 * desktop and mobile parts the Header and Footer load. Separate areas keep the Site
	 * Editor from offering a desktop or mobile design as a replacement for the Header or
	 * Footer itself, and let anything listing template parts by area (such as per-brand
	 * parts) offer only parts that fit.
	 *
	 * @param array $areas Template part areas.
	 * @return array
	 */
	public static function register_template_part_areas( $areas ) {
		$areas[] = [
			'area'        => 'header-desktop',
			'label'       => \__( 'Header (Desktop)', 'newspack-block-theme' ),
			'description' => \__( 'Shown inside the Header on larger screens.', 'newspack-block-theme' ),
			'icon'        => 'header',
			'area_tag'    => 'div',
		];
		$areas[] = [
			'area'        => 'header-mobile',
			'label'       => \__( 'Header (Mobile)', 'newspack-block-theme' ),
			'description' => \__( 'Shown inside the Header on smaller screens.', 'newspack-block-theme' ),
			'icon'        => 'header',
			'area_tag'    => 'div',
		];
		$areas[] = [
			'area'        => 'footer-desktop',
			'label'       => \__( 'Footer (Desktop)', 'newspack-block-theme' ),
			'description' => \__( 'Shown inside the Footer on larger screens.', 'newspack-block-theme' ),
			'icon'        => 'footer',
			'area_tag'    => 'div',
		];
		$areas[] = [
			'area'        => 'footer-mobile',
			'label'       => \__( 'Footer (Mobile)', 'newspack-block-theme' ),
			'description' => \__( 'Shown inside the Footer on smaller screens.', 'newspack-block-theme' ),
			'icon'        => 'footer',
			'area_tag'    => 'div',
		];
		$areas[] = [
			'area'        => 'sidebar',
			'label'       => \__( 'Sidebar', 'newspack-block-theme' ),
			'description' => \__( 'Sidebars hold content shown next to a post, such as on the Sidebar Layout post template.', 'newspack-block-theme' ),
			'icon'        => 'sidebar',
			'area_tag'    => 'aside',
		];
		return $areas;
	}

	/**
	 * Moves desktop and mobile header and footer parts saved before they had their own
	 * areas out of the Header and Footer areas. A saved part keeps the area it was saved
	 * with, so without this a customized part would stay listed, and offered as a
	 * replacement, with the Header or Footer. A part moves when the saved Header or Footer
	 * loads it in a desktop or mobile slot, when it is a per-brand copy made for one, or
	 * when its slug starts with the part it was copied from.
	 */
	public static function migrate_template_part_areas() {
		if ( \get_theme_mod( self::TEMPLATE_PART_AREAS_MIGRATED ) ) {
			return;
		}

		$loaded = self::parts_loaded_in_slots();
		$page   = 1;
		do {
			$parts = \get_posts(
				[
					'post_type'      => 'wp_template_part',
					'post_status'    => [ 'publish', 'draft', 'auto-draft' ],
					'posts_per_page' => self::MIGRATION_PAGE_SIZE,
					'paged'          => $page,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'no_found_rows'  => true,
					// Not narrowed to the Header and Footer areas: moving parts out of them while paging would shift later pages.
					'tax_query'      => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
						[
							'taxonomy' => 'wp_theme',
							'field'    => 'name',
							'terms'    => \get_stylesheet(),
						],
					],
				]
			);

			foreach ( $parts as $part ) {
				$areas = \get_the_terms( $part, 'wp_template_part_area' );
				if ( ! is_array( $areas ) || ! array_intersect( [ 'header', 'footer' ], \wp_list_pluck( $areas, 'name' ) ) ) {
					continue;
				}
				$slot = self::slot_of_saved_part( $part, $loaded );
				if ( $slot ) {
					\wp_set_post_terms( $part->ID, $slot, 'wp_template_part_area' );
				}
			}
			++$page;
			$full_page = count( $parts ) === self::MIGRATION_PAGE_SIZE;
		} while ( $full_page );

		\set_theme_mod( self::TEMPLATE_PART_AREAS_MIGRATED, true );
	}

	/**
	 * The slot a saved part fills, if it is a desktop or mobile part.
	 *
	 * @param \WP_Post $part   Saved template part.
	 * @param array    $loaded Slugs of the parts the saved Header and Footer load, keyed to their slot.
	 * @return string Slot, or '' when the part isn't a desktop or mobile part.
	 */
	private static function slot_of_saved_part( $part, $loaded ) {
		if ( in_array( $part->post_name, [ 'header', 'footer' ], true ) ) {
			return '';
		}
		if ( isset( $loaded[ $part->post_name ] ) ) {
			return $loaded[ $part->post_name ];
		}
		if ( preg_match( '/^\d+:(.+)$/', (string) \get_post_meta( $part->ID, self::BRAND_COPY_META_KEY, true ), $matches ) && in_array( $matches[1], self::SLOT_AREAS, true ) ) {
			return $matches[1];
		}
		if ( preg_match( '/^(header|footer)-(desktop|mobile)(-|$)/', $part->post_name, $matches ) ) {
			return $matches[1] . '-' . $matches[2];
		}
		return '';
	}

	/**
	 * Slugs of the parts the saved Header and Footer load in their desktop and mobile slots,
	 * which may have been replaced by parts with any slug.
	 *
	 * @return array Slug => slot.
	 */
	private static function parts_loaded_in_slots() {
		$wrappers = \get_posts(
			[
				'post_type'      => 'wp_template_part',
				'post_status'    => [ 'publish', 'draft', 'auto-draft' ],
				'post_name__in'  => [ 'header', 'footer' ],
				'posts_per_page' => 10,
				'no_found_rows'  => true,
				'tax_query'      => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					[
						'taxonomy' => 'wp_theme',
						'field'    => 'name',
						'terms'    => \get_stylesheet(),
					],
				],
			]
		);

		$loaded = [];
		foreach ( $wrappers as $wrapper ) {
			self::collect_slot_parts( \parse_blocks( $wrapper->post_content ), $loaded );
		}
		return $loaded;
	}

	/**
	 * Adds the template part blocks marked with a slot class to a slug => slot map.
	 *
	 * @param array $blocks Parsed blocks.
	 * @param array $loaded Slug => slot map to add to.
	 */
	private static function collect_slot_parts( $blocks, &$loaded ) {
		foreach ( $blocks as $block ) {
			if ( 'core/template-part' === ( $block['blockName'] ?? '' ) && ! empty( $block['attrs']['slug'] ) ) {
				$slots = array_values( array_intersect( self::SLOT_AREAS, preg_split( '/\s+/', (string) ( $block['attrs']['className'] ?? '' ) ) ) );
				if ( $slots ) {
					$loaded[ $block['attrs']['slug'] ] = $slots[0];
				}
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				self::collect_slot_parts( $block['innerBlocks'], $loaded );
			}
		}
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
