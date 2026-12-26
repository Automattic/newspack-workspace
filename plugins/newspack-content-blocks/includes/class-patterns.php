<?php
/**
 * Content Loop block patterns.
 *
 * @package Newspack_Content_Blocks
 */

namespace Newspack_Content_Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the Content Loop (Homepage Posts) block patterns and their category.
 */
class Patterns {

	/**
	 * Number of Content Loop patterns shipped in src/block-patterns.
	 *
	 * @var int
	 */
	const HOMEPAGE_POSTS_COUNT = 31;

	/**
	 * Name of the transient holding the archive patterns' prepared markup,
	 * without the locale.
	 *
	 * @var string
	 */
	const ARCHIVE_PATTERNS_TRANSIENT = 'newspack_content_blocks_archive_patterns';

	/**
	 * Add hooks and filters.
	 */
	public static function init() {
		add_action( 'admin_init', [ __CLASS__, 'register_block_patterns_and_categories' ] );
		add_action( 'admin_init', [ __CLASS__, 'register_archive_patterns' ] );
		add_action( 'rest_api_init', [ __CLASS__, 'register_archive_patterns' ] );
	}

	/**
	 * Slugs of the archive patterns, without the `newspack/` prefix.
	 *
	 * @return string[]
	 */
	public static function get_archive_pattern_slugs() {
		return [
			'archive-section-front',
			'archive-front-with-rail',
			'archive-topic-hub',
			'archive-magazine-grid',
			'archive-briefing',
			'archive-headline-list',
			'archive-opinion',
			'archive-author',
			'archive-search-results',
			'archive-photo-led',
		];
	}

	/**
	 * A translated string as it goes inside a block comment's attribute JSON,
	 * without its surrounding quotes.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function attr_text( $text ) {
		return substr( serialize_block_attributes( [ 'v' => (string) $text ] ), 6, -2 );
	}

	/**
	 * Whether the Newspack Ads ad unit block can fill the patterns' ad slots.
	 *
	 * @return bool
	 */
	public static function has_ad_unit_block() {
		return \WP_Block_Type_Registry::get_instance()->is_registered( 'newspack-ads/ad-unit' );
	}

	/**
	 * Sentence for the description of a pattern with ad slots.
	 *
	 * @return string
	 */
	public static function get_ad_slot_note() {
		return self::has_ad_unit_block()
			? __( 'Choose an ad unit for each ad slot.', 'newspack-content-blocks' )
			: __( 'Replace the ad placeholders with your own ads.', 'newspack-content-blocks' );
	}

	/**
	 * Markup of an ad slot: a Newspack Ads ad unit block when that plugin is
	 * active, otherwise a labeled placeholder for the publisher to replace.
	 *
	 * @param bool $wide Whether the slot spans the wide width, as a banner.
	 * @return string
	 */
	public static function get_ad_placeholder( $wide = true ) {
		if ( self::has_ad_unit_block() ) {
			return $wide ? '<!-- wp:newspack-ads/ad-unit {"align":"wide"} /-->' : '<!-- wp:newspack-ads/ad-unit /-->';
		}
		$name     = self::attr_text( __( 'Ad slot: replace with an ad unit', 'newspack-content-blocks' ) );
		$label    = esc_html__( 'Advertisement', 'newspack-content-blocks' );
		$padding  = $wide ? '50' : '80';
		$align    = $wide ? ',"align":"wide"' : '';
		$class    = $wide ? ' alignwide' : '';
		$style    = sprintf(
			'padding-top:var(--wp--preset--spacing--%1$s);padding-right:var(--wp--preset--spacing--30);padding-bottom:var(--wp--preset--spacing--%1$s);padding-left:var(--wp--preset--spacing--30)',
			$padding
		);
		$template = '<!-- wp:group {"metadata":{"name":"%1$s"}%2$s,"backgroundColor":"base-2","style":{"spacing":{"padding":{"top":"var:preset|spacing|%3$s","bottom":"var:preset|spacing|%3$s","left":"var:preset|spacing|30","right":"var:preset|spacing|30"}}},"layout":{"type":"flex","orientation":"vertical","justifyContent":"center"}} -->
<div class="wp-block-group%4$s has-base-2-background-color has-background" style="%5$s"><!-- wp:paragraph {"textColor":"contrast-2","fontSize":"xx-small","style":{"typography":{"textTransform":"uppercase"}}} -->
<p class="has-contrast-2-color has-text-color has-xx-small-font-size" style="text-transform:uppercase">%6$s</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->';
		return sprintf( $template, $name, $align, $padding, $class, $style, $label );
	}

	/**
	 * Markup of a Pagination block that pages the archive's contextual Content
	 * Loop blocks, laid out like the pagination of the theme's own archives.
	 *
	 * @param bool $wide Whether it spans the wide width, under a wide list.
	 * @return string
	 */
	public static function get_pagination( $wide = false ) {
		$label    = self::attr_text( __( 'Pagination', 'newspack-content-blocks' ) );
		$align    = $wide ? ',"align":"wide"' : '';
		$class    = $wide ? ' alignwide' : '';
		$template = '<!-- wp:group {"metadata":{"name":"%1$s"}%2$s,"className":"wp-block-query-pagination__container","style":{"spacing":{"margin":{"top":"var:preset|spacing|80"},"blockGap":"var:preset|spacing|30"}},"layout":{"type":"default"}} -->
<div class="wp-block-group%3$s wp-block-query-pagination__container" style="margin-top:var(--wp--preset--spacing--80)"><!-- wp:separator {"className":"is-style-wide","style":{"spacing":{"margin":{"bottom":"var:preset|spacing|30"}}}} -->
<hr class="wp-block-separator has-alpha-channel-opacity is-style-wide" style="margin-bottom:var(--wp--preset--spacing--30)"/>
<!-- /wp:separator -->

<!-- wp:query-pagination {"paginationArrow":"arrow","showLabel":false,"layout":{"type":"flex","justifyContent":"space-between"}} -->
<!-- wp:query-pagination-previous /-->

<!-- wp:query-pagination-numbers {"midSize":1} /-->

<!-- wp:query-pagination-next /-->
<!-- /wp:query-pagination --></div>
<!-- /wp:group -->';
		return sprintf( $template, $label, $align, $class );
	}

	/**
	 * Registers the archive patterns, which the Site Editor offers when a
	 * template is created for a category, tag, author, search or other archive.
	 *
	 * They are hidden from the inserter, and registered for REST requests too,
	 * since the Site Editor reads template patterns from the block patterns
	 * endpoint, where admin_init does not run. They use the presets and template
	 * parts of the Newspack block theme, so other themes don't get them. They
	 * are built from Content Loop v2 blocks only, so a site that turns v2 off
	 * gets no archive patterns. Label blocks the site can't show are left out.
	 */
	public static function register_archive_patterns() {
		if ( ! function_exists( 'register_block_pattern' ) || ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}
		if ( 'newspack-block-theme' !== get_template() || ! Content_Loop::is_available() ) {
			return;
		}
		$block_types = \WP_Block_Type_Registry::get_instance();

		if ( function_exists( 'register_block_pattern_category' ) ) {
			register_block_pattern_category(
				'newspack-archives',
				[ 'label' => __( 'Newspack Archives', 'newspack-content-blocks' ) ]
			);
		}

		$registry = \WP_Block_Patterns_Registry::get_instance();
		$patterns = [];
		foreach ( self::get_archive_pattern_slugs() as $slug ) {
			if ( $registry->is_registered( 'newspack/' . $slug ) ) {
				continue;
			}
			if ( 'archive-author' === $slug && ! ( $block_types->is_registered( 'newspack/avatar' ) && $block_types->is_registered( 'newspack/author-profile-social' ) ) ) {
				continue;
			}
			$patterns[ $slug ] = require NEWSPACK_CONTENT_BLOCKS_PLUGIN_DIR . 'src/block-patterns/' . $slug . '.php';
		}
		$contents = Content_Loop_Labels::strip_unavailable_blocks( wp_list_pluck( $patterns, 'content' ), self::ARCHIVE_PATTERNS_TRANSIENT );
		foreach ( $patterns as $slug => $pattern ) {
			$pattern['content'] = $contents[ $slug ];
			register_block_pattern( 'newspack/' . $slug, $pattern );
		}
	}

	/**
	 * Registers block patterns and categories, on admin requests only (see init()).
	 * Where Content Loop v2 is available, the Homepage Posts patterns are
	 * registered with v2 blocks in place of their v1 blocks, in the category of
	 * the v2 patterns.
	 */
	public static function register_block_patterns_and_categories() {
		if ( ! function_exists( 'register_block_pattern' ) ) {
			return;
		}
		$v2_available = Content_Loop::is_available();
		if ( $v2_available ) {
			Content_Loop::register_pattern_category();
		} else {
			register_block_pattern_category(
				'newspack-homepage-posts',
				[ 'label' => __( 'Newspack Content Loop', 'newspack-content-blocks' ) ]
			);
		}
		if ( ! self::should_register_patterns() ) {
			return;
		}
		for ( $i = 1; $i <= self::HOMEPAGE_POSTS_COUNT; $i++ ) {
			$block_pattern = 'homepage-posts-' . $i;
			$pattern       = require NEWSPACK_CONTENT_BLOCKS_PLUGIN_DIR . 'src/block-patterns/' . $block_pattern . '.php';
			if ( $v2_available ) {
				$pattern['content']    = Content_Loop::replace_v1_blocks( $pattern['content'] );
				$pattern['categories'] = [ Content_Loop::PATTERN_CATEGORY ];
			}
			register_block_pattern( 'newspack/' . $block_pattern, $pattern );
		}
	}

	/**
	 * Whether the Content Loop patterns apply to the current request. They are for
	 * pages only: when the admin request names a post type (directly or through the
	 * post being edited), any other post type skips them.
	 *
	 * @return bool
	 */
	private static function should_register_patterns() {
		$post_type = isset( $_REQUEST['post_type'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['post_type'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$post_id   = isset( $_REQUEST['post'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['post'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( empty( $post_type ) && ! empty( $post_id ) ) {
			$post_type = get_post_type( $post_id );
		}

		return empty( $post_type ) || 'page' === $post_type;
	}
}
