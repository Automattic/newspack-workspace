<?php
/**
 * Newspack block patterns
 *
 * @package Newspack_Blocks
 */

/**
 * Selectively register block patterns and categories, by post type.
 */
class Newspack_Blocks_Patterns {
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
		return WP_Block_Type_Registry::get_instance()->is_registered( 'newspack-ads/ad-unit' );
	}

	/**
	 * Sentence for the description of a pattern with ad slots.
	 *
	 * @return string
	 */
	public static function get_ad_slot_note() {
		return self::has_ad_unit_block()
			? __( 'Choose an ad unit for each ad slot.', 'newspack-blocks' )
			: __( 'Replace the ad placeholders with your own ads.', 'newspack-blocks' );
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
			return '<!-- wp:newspack-ads/ad-unit /-->';
		}
		$name     = self::attr_text( __( 'Ad slot: replace with an ad unit', 'newspack-blocks' ) );
		$label    = esc_html__( 'Advertisement', 'newspack-blocks' );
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
		$label    = self::attr_text( __( 'Pagination', 'newspack-blocks' ) );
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
	 * parts of the Newspack block theme, so other themes don't get them.
	 */
	public static function register_archive_patterns() {
		if ( ! function_exists( 'register_block_pattern' ) || ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}
		if ( 'newspack-block-theme' !== get_template() ) {
			return;
		}
		$block_types = WP_Block_Type_Registry::get_instance();
		if ( ! $block_types->is_registered( 'newspack-blocks/homepage-articles' ) ) {
			return;
		}

		if ( function_exists( 'register_block_pattern_category' ) ) {
			register_block_pattern_category(
				'newspack-archives',
				[ 'label' => __( 'Newspack Archives', 'newspack-blocks' ) ]
			);
		}

		$registry = WP_Block_Patterns_Registry::get_instance();
		foreach ( self::get_archive_pattern_slugs() as $slug ) {
			if ( $registry->is_registered( 'newspack/' . $slug ) ) {
				continue;
			}
			if ( 'archive-author' === $slug && ! ( $block_types->is_registered( 'newspack/avatar' ) && $block_types->is_registered( 'newspack/author-profile-social' ) ) ) {
				continue;
			}
			register_block_pattern(
				'newspack/' . $slug,
				require NEWSPACK_BLOCKS__PLUGIN_DIR . 'src/block-patterns/' . $slug . '.php'
			);
		}
	}

	/**
	 * Registers block patterns and categories.
	 *
	 * @package Newspack_Blocks
	 */
	public static function register_block_patterns_and_categories() {
		/*
		* Register block patterns.
		*/
		if ( function_exists( 'register_block_pattern' ) ) {
			/*
			* Register block patterns for particular post types.
			* We need to get the post type using the post ID from $_REQUEST
			* since the global $post is not available inside the admin_init hook.
			*/
			$post_type = isset( $_REQUEST['post_type'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['post_type'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$post_id   = isset( $_REQUEST['post'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['post'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

			if ( empty( $post_type ) && ! empty( $post_id ) ) {
				$post_type = get_post_type( $post_id );
			}

			/*
			* Check if donations have been configured.
			* If not, we won't show the Donations patterns.
			*/
			$donations_configured = false;
			if ( class_exists( 'Newspack\Donations' ) ) {
				$settings = Newspack\Donations::get_donation_settings();
				if ( ! is_wp_error( $settings ) ) {
					$donations_configured = true;
				}
			}

			$block_patterns            = [];
			$post_types_with_campaigns = [ 'page', 'post' ];

			// If Campaigns plugin is active, allow patterns in prompts.
			if ( class_exists( 'Newspack_Popups' ) ) {
				$post_types_with_campaigns[] = Newspack_Popups::NEWSPACK_POPUPS_CPT;
			}

			// Donations: pages, posts, and prompts if Campaigns is active.
			if (
				$donations_configured &&
				( null === $post_type || in_array( $post_type, $post_types_with_campaigns, true ) )
			) {
				array_push(
					$block_patterns,
					'donations-1',
					'donations-2',
					'donations-3',
					'donations-4',
					'donations-5'
				);
			}

			// Content Loop: pages only.
			if ( null === $post_type || 'page' === $post_type ) {
				array_push(
					$block_patterns,
					'homepage-posts-1',
					'homepage-posts-2',
					'homepage-posts-3',
					'homepage-posts-4',
					'homepage-posts-5',
					'homepage-posts-6',
					'homepage-posts-7',
					'homepage-posts-8',
					'homepage-posts-9',
					'homepage-posts-10',
					'homepage-posts-11',
					'homepage-posts-12',
					'homepage-posts-13',
					'homepage-posts-14',
					'homepage-posts-15',
					'homepage-posts-16',
					'homepage-posts-17',
					'homepage-posts-18',
					'homepage-posts-19',
					'homepage-posts-20',
					'homepage-posts-21',
					'homepage-posts-22',
					'homepage-posts-23',
					'homepage-posts-24',
					'homepage-posts-25',
					'homepage-posts-26',
					'homepage-posts-27',
					'homepage-posts-28',
					'homepage-posts-29',
					'homepage-posts-30',
					'homepage-posts-31'
				);
			}

			// Subscribe: pages, posts, and prompts if Campaigns is active.
			if ( null === $post_type || in_array( $post_type, $post_types_with_campaigns, true ) ) {
				array_push(
					$block_patterns,
					'subscribe-1',
					'subscribe-2',
					'subscribe-3',
					'subscribe-4',
					'subscribe-5',
					'subscribe-6',
					'subscribe-7'
				);
			}

			// Patterns: common variables.
			// phpcs:disable VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
			$donations_title = esc_html__( 'Support our publication', 'newspack-blocks' );
			$donations_desc  = esc_html__( 'With the support of readers like you, we provide thoughtfully researched articles for a more informed and connected community. This is your chance to support credible, community-based, public-service journalism. Please join us!', 'newspack-blocks' );
			$donations_image = esc_url( plugins_url( 'src/assets/placeholder-donations-image.jpg', NEWSPACK_BLOCKS__PLUGIN_FILE ) );
			$donations_cover = esc_url( plugins_url( 'src/assets/placeholder-donations-cover.jpg', NEWSPACK_BLOCKS__PLUGIN_FILE ) );
			$subscribe_title = esc_html__( 'Subscribe to our newsletter', 'newspack-blocks' );
			$subscribe_desc  = esc_html__( 'Be the first to know about breaking news, articles, and updates.', 'newspack-blocks' );
			$subscribe_image = esc_url( plugins_url( 'src/assets/placeholder-subscribe-image.jpg', NEWSPACK_BLOCKS__PLUGIN_FILE ) );
			$subscribe_cover = esc_url( plugins_url( 'src/assets/placeholder-subscribe-cover.jpg', NEWSPACK_BLOCKS__PLUGIN_FILE ) );
			// phpcs:enable VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable

			foreach ( $block_patterns as $block_pattern ) {
				register_block_pattern(
					'newspack/' . $block_pattern,
					require NEWSPACK_BLOCKS__PLUGIN_DIR . 'src/block-patterns/' . $block_pattern . '.php'
				);
			}
		}

		/*
		* Register block pattern categories.
		*/
		if ( function_exists( 'register_block_pattern_category' ) ) {
			register_block_pattern_category(
				'newspack-donations',
				[ 'label' => __( 'Newspack Donations', 'newspack-blocks' ) ]
			);
			register_block_pattern_category(
				'newspack-homepage-posts',
				[ 'label' => __( 'Newspack Content Loop', 'newspack-blocks' ) ]
			);
			register_block_pattern_category(
				'newspack-subscribe',
				[ 'label' => __( 'Newspack Subscribe', 'newspack-blocks' ) ]
			);
		}
	}
}
Newspack_Blocks_Patterns::init();
