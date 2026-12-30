<?php
/**
 * Newspack Block Theme patterns handling.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Main Patterns class.
 */
final class Patterns {
	/**
	 * Blocks from plugins that each full-page pattern is built around, keyed by pattern name.
	 */
	const PAGE_PATTERN_BLOCKS = [
		'newspack-block-theme/page-magazine-news' => 'newspack-blocks/content-loop',
		'newspack-block-theme/page-magazine-shop' => 'woocommerce/product-collection',
	];

	/**
	 * Handle of the magazine patterns' styles, which is also the class of their outer block.
	 */
	const MAGAZINE = 'newspack-magazine';

	/**
	 * Initializer.
	 */
	public static function init() {
		// Prevent external patterns from loading.
		\add_filter( 'should_load_remote_block_patterns', '__return_false' );
		\add_filter( 'a8c_override_patterns_source_site', '__return_false' );
		\add_filter( 'jetpack_load_block_patterns', '__return_false' );

		// Early WooCommerce pattern prevention.
		\add_action( 'plugins_loaded', [ __CLASS__, 'prevent_woocommerce_patterns' ], 1 );
		\add_action( 'woocommerce_blocks_loaded', [ __CLASS__, 'disable_woocommerce_patterns' ] );
		\add_action( 'wp_loaded', [ __CLASS__, 'disable_additional_woocommerce_patterns' ], \PHP_INT_MIN );

		// Register our own pattern categories.
		\add_action( 'init', [ __CLASS__, 'block_pattern_categories' ] );

		// After the theme's stand-in blocks register at 20, so they can be told from the real ones.
		\add_action( 'init', [ __CLASS__, 'remove_unavailable_page_patterns' ], 21 );

		// Load the magazine patterns' styles in the editor, and on the pages that use them.
		\add_action( 'enqueue_block_assets', [ __CLASS__, 'enqueue_magazine_styles_in_editor' ] );
		\add_filter( 'render_block_core/group', [ __CLASS__, 'enqueue_magazine_styles' ], 10, 2 );
		\add_filter( 'render_block_woocommerce/product-collection', [ __CLASS__, 'enqueue_magazine_styles' ], 10, 2 );

		// Give new header and footer template parts starting content. Priority 9 so core's block hooks pass, at 10, sees it.
		\add_filter( 'rest_pre_insert_wp_template_part', [ __CLASS__, 'template_part_starter_content' ], 9, 2 );

		// Clean up any remaining unwanted patterns.
		\add_filter( 'rest_dispatch_request', [ __CLASS__, 'restrict_patterns' ], 12, 3 );
		\add_action( 'current_screen', [ __CLASS__, 'remove_patterns_in_block_editor' ], 999 );
	}

	/**
	 * Pattern content and category methods.
	 */

	/**
	 * Fills an empty header or footer template part with starter content when it is
	 * first created, so it starts with the Responsive Container and the ad slots the
	 * theme's own header and footer use. The Site Editor creates new template parts
	 * empty and, unlike templates, offers no pattern to start from.
	 *
	 * @param stdClass        $changes The template part about to be saved.
	 * @param WP_REST_Request $request The REST request.
	 * @return stdClass The template part, with starter content if it applies.
	 */
	public static function template_part_starter_content( $changes, $request ) {
		// Only new template parts; an existing one may have been emptied on purpose.
		if ( ! empty( $request['id'] ) || ! empty( trim( $changes->post_content ?? '' ) ) ) {
			return $changes;
		}

		$area = $changes->tax_input['wp_template_part_area'] ?? '';
		if ( ! in_array( $area, [ 'header', 'footer' ], true ) ) {
			return $changes;
		}

		$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( 'newspack-block-theme/' . $area . '-starter' );
		if ( ! empty( $pattern['content'] ) ) {
			$changes->post_content = $pattern['content'];
		}

		return $changes;
	}

	/**
	 * Outputs the markup of one of the theme's template files, so a pattern can offer a
	 * template's design without a second copy of it. Template Types patterns use this to
	 * appear when a template is created in the Site Editor.
	 *
	 * @param string $name Template path under templates/, without the extension, such as `single/wide-image`.
	 */
	public static function render_template( string $name ): void {
		if ( ! preg_match( '#^[a-z0-9-]+(/[a-z0-9-]+)?$#', $name ) ) {
			return;
		}

		$file = \get_theme_file_path( 'templates/' . $name . '.html' );
		if ( ! is_readable( $file ) ) {
			return;
		}

		echo Archive_Loop::set_posts_per_page( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
	}

	/**
	 * Add block pattern categories.
	 *
	 * @since Newspack Block Theme 1.0
	 */
	public static function block_pattern_categories() {
		register_block_pattern_category(
			'newspack-block-theme',
			array(
				'label'       => __( 'Newspack Theme', 'newspack-block-theme' ),
				'description' => __( 'Patterns bundled with the Newspack Block Theme.', 'newspack-block-theme' ),
			)
		);

		register_block_pattern_category(
			'newspack-block-theme-author-bio',
			array(
				'label'       => __( 'Newspack Theme - Author Bio', 'newspack-block-theme' ),
				'description' => __( 'Patterns bundled with the Newspack Block Theme, specifically built for the author biography.', 'newspack-block-theme' ),
			)
		);

		register_block_pattern_category(
			'newspack-block-theme-post-header',
			array(
				'label'       => __( 'Newspack Theme - Post Header', 'newspack-block-theme' ),
				'description' => __( 'Patterns bundled with the Newspack Block Theme, specifically built for the post header.', 'newspack-block-theme' ),
			)
		);

		register_block_pattern_category(
			'newspack-block-theme-post-meta',
			array(
				'label'       => __( 'Newspack Theme - Post Meta', 'newspack-block-theme' ),
				'description' => __( 'Patterns bundled with the Newspack Block Theme, specifically built for the post meta.', 'newspack-block-theme' ),
			)
		);

		register_block_pattern_category(
			'newspack-block-theme-sections',
			array(
				'label'       => __( 'Newspack Theme - Sections', 'newspack-block-theme' ),
				'description' => __( 'Sections for building a front page or landing page, such as a lead story banner, an opinion strip or a newsletter sign-up.', 'newspack-block-theme' ),
			)
		);

		register_block_pattern_category(
			'newspack-block-theme-pages',
			array(
				'label'       => __( 'Newspack Theme - Pages', 'newspack-block-theme' ),
				'description' => __( 'Full pages to start from, filled with your own stories or products.', 'newspack-block-theme' ),
			)
		);
	}

	/**
	 * Unregisters the full-page patterns whose plugin is not active, so a new page doesn't
	 * offer one that would insert blocks the site can't show.
	 */
	public static function remove_unavailable_page_patterns(): void {
		foreach ( self::PAGE_PATTERN_BLOCKS as $pattern => $block ) {
			$is_available = \WP_Block_Type_Registry::get_instance()->is_registered( $block ) && ! Block_Fallbacks::is_stand_in( $block );
			if ( ! $is_available && \WP_Block_Patterns_Registry::get_instance()->is_registered( $pattern ) ) {
				\unregister_block_pattern( $pattern );
			}
		}
	}

	/**
	 * Loads the magazine patterns' styles when a block with their class renders.
	 *
	 * @param string $content Block markup.
	 * @param array  $block   Parsed block.
	 * @return string The block markup, unchanged.
	 */
	public static function enqueue_magazine_styles( $content, $block = [] ) {
		if ( in_array( self::MAGAZINE, explode( ' ', $block['attrs']['className'] ?? '' ), true ) ) {
			self::enqueue_magazine_stylesheet();
		}
		return $content;
	}

	/**
	 * Loads the magazine patterns' styles in the editor, where either can be inserted at any time.
	 */
	public static function enqueue_magazine_styles_in_editor(): void {
		if ( \wp_should_load_block_editor_scripts_and_styles() ) {
			self::enqueue_magazine_stylesheet();
		}
	}

	/**
	 * Enqueues the magazine patterns' stylesheet.
	 */
	private static function enqueue_magazine_stylesheet(): void {
		$file  = \get_parent_theme_file_path( 'dist/magazine.asset.php' );
		$asset = is_readable( $file ) ? require $file : [];
		\wp_enqueue_style( self::MAGAZINE, \get_parent_theme_file_uri( 'dist/magazine.css' ), [], $asset['version'] ?? \wp_get_theme( \get_template() )->get( 'Version' ) );
	}

	/**
	 * Pattern restriction and removal methods.
	 */

	/**
	 * Restricts block editor patterns in the editor by removing support for patterns from:
	 *   - WordPress Core
	 *   - Jetpack
	 *   - WooCommerce
	 *   - Dotorg pattern directory (Core patterns)
	 *
	 * @link https://developer.wordpress.com/docs/developer-tools/block-patterns/disable-all-patterns/
	 *
	 * @since Newspack Block Theme 1.0
	 *
	 * @param mixed           $dispatch_result Dispatch result, will be used if not empty.
	 * @param WP_REST_Request $request Request used to generate the response.
	 * @param string          $route Route matched for the request.
	 * @return mixed Dispatch result.
	 */
	public static function restrict_patterns( $dispatch_result, $request, $route ) {
		// Define the pattern prefixes to blacklist.
		$blacklisted_pattern_prefixes = [
			'core/',
			'jetpack/',
			'woocommerce/',
			'woo/',
		];

		if ( strpos( $route, '/wp/v2/block-patterns/patterns' ) === 0 ) {
			self::remove_registered_patterns();

			$patterns = \WP_Block_Patterns_Registry::get_instance()->get_all_registered();

			if ( ! empty( $patterns ) ) {
				// Remove patterns that match any of the blacklisted prefixes.
				foreach ( $patterns as $pattern ) {
					$should_remove = false;

					// Preserve patterns required for the WooCommerce Coming Soon mode — these need to remain in the inserter listing and stay registered globally so the template can render at runtime.
					if ( self::is_woocommerce_coming_soon_pattern( $pattern['name'] ) ) {
						continue;
					}

					// Check if the pattern's name starts with any of the blacklisted prefixes.
					foreach ( $blacklisted_pattern_prefixes as $prefix ) {
						if ( strpos( $pattern['name'], $prefix ) === 0 ) {
							$should_remove = true;
							break;
						}
					}

					// Also check for WooCommerce patterns that might not have the expected prefix.
					if ( ! $should_remove && isset( $pattern['source'] ) && $pattern['source'] === 'plugin' ) {
						// Check if it's from WooCommerce by looking at the pattern content or other indicators.
						if ( strpos( $pattern['name'], 'wc-' ) === 0 ||
							( isset( $pattern['categories'] ) && in_array( 'woocommerce', $pattern['categories'], true ) ) ) {
							$should_remove = true;
						}
					}

					// Unregister the pattern if it matches a blacklisted prefix.
					if ( $should_remove ) {
						\unregister_block_pattern( $pattern['name'] );
					}
				}

				// Remove theme support for Core patterns from the Dotorg pattern directory.
				\remove_theme_support( 'core-block-patterns' );
			}
		}

		return $dispatch_result;
	}

	/**
	 * Removes unwanted patterns before a block editor screen reads the registry for its
	 * settings. The post editor and the Site Editor pass patterns registered after `init`
	 * to the editor directly; everything else reaches them through the patterns REST route,
	 * which `restrict_patterns()` cleans up.
	 *
	 * @param \WP_Screen $screen The current admin screen.
	 */
	public static function remove_patterns_in_block_editor( \WP_Screen $screen ): void {
		if ( $screen->is_block_editor() || 'site-editor' === $screen->id ) {
			self::remove_registered_patterns();
		}
	}

	/**
	 * Remove any registered patterns that match our blacklist. Reading the registry loads
	 * every pattern file, so this only runs when patterns are about to be listed: for the
	 * block patterns REST route and on block editor screens, never on other admin, REST
	 * or front-end requests.
	 *
	 * @since Newspack Block Theme 1.0
	 */
	public static function remove_registered_patterns() {
		$patterns = \WP_Block_Patterns_Registry::get_instance()->get_all_registered();

		if ( empty( $patterns ) ) {
			return;
		}

		$blacklisted_patterns = [];

		foreach ( $patterns as $pattern ) {
			$pattern_name = $pattern['name'];

			// Preserve patterns required for the WooCommerce Coming Soon mode. These are
			// referenced at render time by the coming-soon block template and must remain
			// registered on the frontend.
			if ( self::is_woocommerce_coming_soon_pattern( $pattern_name ) ) {
				continue;
			}

			// Check for various WooCommerce pattern naming conventions.
			if ( strpos( $pattern_name, 'woocommerce' ) === 0 ||
				strpos( $pattern_name, 'woo-' ) === 0 ||
				strpos( $pattern_name, 'wc-' ) === 0 ||
				strpos( $pattern_name, 'core/' ) === 0 ||
				strpos( $pattern_name, 'jetpack/' ) === 0 ||
				( isset( $pattern['categories'] ) && \array_intersect( [ 'woocommerce', 'featured' ], $pattern['categories'] ) ) ) {
				$blacklisted_patterns[] = $pattern_name;
			}
		}

		// Remove blacklisted patterns.
		foreach ( $blacklisted_patterns as $pattern_name ) {
			\unregister_block_pattern( $pattern_name );
		}
	}

	/**
	 * WooCommerce-specific pattern handling methods.
	 */

	/**
	 * Check whether a pattern name belongs to the WooCommerce Coming Soon chain.
	 *
	 * The `woocommerce/coming-soon` pattern resolves at runtime to either
	 * `woocommerce/coming-soon-store-only` or `woocommerce/page-coming-soon-default`,
	 * depending on the `woocommerce_store_pages_only` option. Both prefixes must be
	 * preserved so the chain can render.
	 *
	 * @param string $pattern_name The pattern name to check.
	 * @return bool
	 */
	private static function is_woocommerce_coming_soon_pattern( $pattern_name ) {
		return strpos( $pattern_name, 'woocommerce/coming-soon' ) === 0
			|| strpos( $pattern_name, 'woocommerce/page-coming-soon' ) === 0;
	}

	/**
	 * Prevent WooCommerce patterns from being registered early.
	 *
	 * @since Newspack Block Theme 1.0
	 */
	public static function prevent_woocommerce_patterns() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		// Remove WooCommerce pattern registration actions early.
		if ( class_exists( '\Automattic\WooCommerce\Blocks\Package' ) ) {
			try {
				$container = \Automattic\WooCommerce\Blocks\Package::container();
				if ( $container && $container->has( \Automattic\WooCommerce\Blocks\BlockPatterns::class ) ) {
					\remove_action( 'init', [ $container->get( \Automattic\WooCommerce\Blocks\BlockPatterns::class ), 'register_block_patterns' ], 9 );
					\remove_action( 'init', [ $container->get( \Automattic\WooCommerce\Blocks\BlockPatterns::class ), 'register_ptk_patterns' ], 9 );
				}
			} catch ( \Exception $e ) {
				// Silently fail.
				unset( $e );
			}
		}

		// Prevent individual block types from registering patterns.
		\add_action( 'init', [ __CLASS__, 'remove_woocommerce_block_patterns' ], 5 );
	}

	/**
	 * Disable WooCommerce block patterns.
	 *
	 * Removes the main block pattern registration actions.
	 *
	 * @since Newspack Block Theme 1.0
	 */
	public static function disable_woocommerce_patterns() {
		if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Package' ) ) {
			return;
		}

		try {
			\remove_action( 'init', [ \Automattic\WooCommerce\Blocks\Package::container()->get( \Automattic\WooCommerce\Blocks\BlockPatterns::class ), 'register_block_patterns' ] );
			\remove_action( 'init', [ \Automattic\WooCommerce\Blocks\Package::container()->get( \Automattic\WooCommerce\Blocks\BlockPatterns::class ), 'register_ptk_patterns' ] );
		} catch ( \Exception $e ) {
			// Silently fail if WooCommerce structure has changed.
			// This is intentional - we don't want to break the site if WooCommerce changes.
			unset( $e );
		}
	}

	/**
	 * Disable additional WooCommerce block patterns.
	 *
	 * Removes additional pattern registration actions that may be registered later.
	 *
	 * @since Newspack Block Theme 1.0
	 */
	public static function disable_additional_woocommerce_patterns() {
		global $wp_filter;

		if ( ! isset( $wp_filter['wp_loaded']->callbacks[10] ) ) {
			return;
		}

		foreach ( $wp_filter['wp_loaded']->callbacks[10] as $filter ) {
			if ( ! \is_callable( $filter['function'] ) ) {
				continue;
			}

			if ( ! \is_array( $filter['function'] ) ) {
				continue;
			}

			if (
				( $filter['function'][0] instanceof \Automattic\WooCommerce\Blocks\BlockTypes\Cart && $filter['function'][1] === 'register_patterns' )
				|| ( $filter['function'][0] instanceof \Automattic\WooCommerce\Blocks\BlockTypesController && $filter['function'][1] === 'register_block_patterns' )
			) {
				\remove_action( 'wp_loaded', $filter['function'] );
			}
		}
	}

	/**
	 * Remove WooCommerce block patterns from specific block types.
	 *
	 * @since Newspack Block Theme 1.0
	 */
	public static function remove_woocommerce_block_patterns() {
		// List of WooCommerce block types that might register patterns.
		$woocommerce_blocks = [
			'woocommerce/cart',
			'woocommerce/checkout',
			'woocommerce/product-gallery',
			'woocommerce/mini-cart',
			'woocommerce/product-collection',
		];

		foreach ( $woocommerce_blocks as $block_name ) {
			if ( \WP_Block_Type_Registry::get_instance()->is_registered( $block_name ) ) {
				$block_type = \WP_Block_Type_Registry::get_instance()->get_registered( $block_name );
				if ( $block_type && method_exists( $block_type, 'register_patterns' ) ) {
					\remove_action( 'init', [ $block_type, 'register_patterns' ] );
				}
			}
		}
	}
}

Patterns::init();
