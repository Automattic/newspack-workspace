<?php
/**
 * Site Logo block.
 *
 * @package Newspack
 */

namespace Newspack\Blocks\Site_Logo;

use Newspack\Dark_Mode;
use Newspack\Site_Logos;

defined( 'ABSPATH' ) || exit;

/**
 * Site_Logo_Block Class
 */
final class Site_Logo_Block {

	/**
	 * Block name.
	 */
	public const BLOCK_NAME = 'newspack/site-logo';

	/**
	 * Newsletters plugin's email renderer for core's Site Logo block, and the list it belongs to.
	 */
	private const EMAIL_RENDERER = '\Newspack\Newsletters\Email_Renderers\Blocks\Site_Logo';
	private const EMAIL_REGISTRY = '\Newspack\Newsletters\Email_Renderers\Block_Renderer_Registry';

	/**
	 * Newsletters plugin's post type, whose posts are also emails.
	 */
	private const NEWSLETTER_POST_TYPE = 'newspack_nl_cpt';

	/**
	 * Initializes the block.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'register_block' ] );
		add_filter( 'newspack_newsletters_allowed_block_types', [ __CLASS__, 'allow_in_newsletters' ] );
		add_filter( 'newspack_newsletters_render_mjml_component', [ __CLASS__, 'render_mjml' ], 10, 6 );
		// Before the newsletters plugin sets the email renderers, at 10.
		add_action( 'woocommerce_email_editor_render_start', [ __CLASS__, 'register_email_renderer' ], 5 );
	}

	/**
	 * Register the block.
	 *
	 * @return void
	 */
	public static function register_block() {
		register_block_type_from_metadata(
			__DIR__ . '/block.json',
			[
				'render_callback' => [ __CLASS__, 'render_block' ],
			]
		);
	}

	/**
	 * Data for the block in the editor.
	 *
	 * @return array
	 */
	public static function get_editor_data(): array {
		$is_email = method_exists( '\Newspack_Newsletters_Editor', 'is_email_editor_request' ) && \Newspack_Newsletters_Editor::is_email_editor_request();
		return [
			// Classic themes print their own logos, so there the block is only of use in newsletters.
			'is_available'  => wp_is_block_theme() || $is_email,
			'replaces_core' => wp_is_block_theme(),
			'is_email'      => $is_email,
			'has_dark_mode' => Dark_Mode::is_enabled(),
			'home_url'      => home_url( '/' ),
			'site_name'     => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'heading_font'  => self::get_heading_font(),
			'logos'         => array_map( [ Site_Logos::class, 'get_image_data' ], Site_Logos::get_ids() ),
		];
	}

	/**
	 * Block render callback.
	 *
	 * @param array $attributes The block attributes.
	 *
	 * @return string The block HTML.
	 */
	public static function render_block( array $attributes ) {
		$slot   = (string) ( $attributes['logo'] ?? 'logo' );
		$width  = (int) ( $attributes['width'] ?? 0 );
		$images = Site_Logos::get_images(
			$slot,
			$width > 0 ? $width : Site_Logos::DEFAULT_WIDTH,
			'keep' !== ( $attributes['inDarkMode'] ?? 'switch' )
		);
		if ( '' === $images ) {
			return self::render_site_title( $attributes );
		}

		if ( $attributes['isLink'] ?? true ) {
			$images = self::link_home( $images, $attributes, Site_Logos::get_alt( Site_Logos::resolve( $slot ) ) );
		}

		return sprintf( '<div %s>%s</div>', get_block_wrapper_attributes(), $images );
	}

	/**
	 * The site title in place of a logo that is not set, as core's Site Title block prints it, so the header of a
	 * block theme is not left empty. Classic themes print the site title themselves.
	 *
	 * @param array $attributes The block attributes.
	 *
	 * @return string The block HTML. Empty when the theme is classic, in the content of a newsletter, which prints
	 *                nothing in its email either, or when the site has no title.
	 */
	private static function render_site_title( array $attributes ): string {
		$name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		if ( ! wp_is_block_theme() || self::is_in_newsletter() || '' === trim( $name ) ) {
			return '';
		}

		// Core's Site Title block brings its styles and the theme's when it is on the page; this block may be the only title there.
		wp_enqueue_style( 'wp-block-site-title' );

		$title = esc_html( $name );
		if ( $attributes['isLink'] ?? true ) {
			$title = self::link_home( $title, $attributes, $name );
		}

		$font  = self::get_heading_font();
		$extra = '' === $font ? [] : [ 'style' => safecss_filter_attr( 'font-family:' . $font ) ];

		return sprintf( '<div %s><p class="wp-block-site-title">%s</p></div>', get_block_wrapper_attributes( $extra ), $title );
	}

	/**
	 * Whether the block is in the content of a newsletter's web view, rather than in the site's header around it.
	 *
	 * @return bool
	 */
	private static function is_in_newsletter(): bool {
		return is_singular( self::NEWSLETTER_POST_TYPE ) && doing_filter( 'the_content' );
	}

	/**
	 * Link the content of the block to the home page.
	 *
	 * @param string $content    The HTML to link.
	 * @param array  $attributes The block attributes.
	 * @param string $name       Name of the link, for the label of one that opens in a new tab.
	 *
	 * @return string
	 */
	private static function link_home( string $content, array $attributes, string $name ): string {
		$link = '';
		if ( '_blank' === ( $attributes['linkTarget'] ?? '' ) ) {
			$link = sprintf(
				' target="_blank" aria-label="%s"',
				esc_attr(
					sprintf(
						/* translators: %s: Site name. */
						__( '%s (opens in a new tab)', 'newspack-plugin' ),
						$name
					)
				)
			);
		}
		if ( is_front_page() && ! is_paged() ) {
			$link .= ' aria-current="page"';
		}
		/** This filter is documented in src/blocks/copyright/class-copyright-block.php */
		$home_url = apply_filters( 'newspack_site_title_url', home_url( '/' ) );
		if ( ! is_string( $home_url ) || '' === $home_url ) {
			// A brand's term link can be a WP_Error.
			$home_url = home_url( '/' );
		}
		return sprintf( '<a href="%s" rel="home"%s>%s</a>', esc_url( $home_url ), $link, $content );
	}

	/**
	 * The font family of the theme's headings, from its global styles, by theme.
	 *
	 * @var string[]
	 */
	private static $heading_fonts = [];

	/**
	 * The font family of the theme's top-level headings, from its global styles: core's Site Title block is one
	 * by default.
	 *
	 * @return string A CSS value. Empty when the theme sets none.
	 */
	public static function get_heading_font(): string {
		if ( ! wp_is_block_theme() ) {
			return '';
		}
		$theme = get_stylesheet();
		if ( ! isset( self::$heading_fonts[ $theme ] ) ) {
			$font = '';
			foreach ( [ 'h1', 'heading' ] as $element ) {
				$value = wp_get_global_styles( [ 'elements', $element, 'typography', 'fontFamily' ] );
				if ( is_string( $value ) && '' !== $value ) {
					$styles = wp_style_engine_get_styles( [ 'typography' => [ 'fontFamily' => $value ] ] );
					$font   = (string) ( $styles['declarations']['font-family'] ?? '' );
					break;
				}
			}
			self::$heading_fonts[ $theme ] = $font;
		}
		return self::$heading_fonts[ $theme ];
	}

	/**
	 * Allow the block in newsletters.
	 *
	 * @param string[] $block_types Allowed block types.
	 *
	 * @return string[]
	 */
	public static function allow_in_newsletters( $block_types ) {
		if ( is_array( $block_types ) ) {
			$block_types[] = self::BLOCK_NAME;
		}
		return $block_types;
	}

	/**
	 * Render the block in a newsletter made with MJML.
	 *
	 * The newsletters plugin renders core's Site Logo block already, with its width, alignment, visibility and
	 * spacing, so the block goes through it as that one, with its own logo as the site logo.
	 *
	 * @param string|null $markup              Markup from another callback.
	 * @param array       $block               Parsed block.
	 * @param bool        $is_in_column        Whether the block is in a column.
	 * @param bool        $is_in_group         Whether the block is in a group.
	 * @param array       $default_attrs       Default attributes.
	 * @param bool        $is_in_list_or_quote Whether the block is in a list or a quote.
	 *
	 * @return string|null
	 */
	public static function render_mjml( $markup, $block, $is_in_column = false, $is_in_group = false, $default_attrs = [], $is_in_list_or_quote = false ) {
		if ( null !== $markup || self::BLOCK_NAME !== ( $block['blockName'] ?? '' ) ) {
			return $markup;
		}

		$logo_id            = Site_Logos::resolve( (string) ( $block['attrs']['logo'] ?? 'logo' ) );
		$use_logo           = static function () use ( $logo_id ) {
			return $logo_id;
		};
		$block['blockName'] = 'core/site-logo';

		add_filter( 'theme_mod_custom_logo', $use_logo, PHP_INT_MAX );
		try {
			return \Newspack_Newsletters_Renderer::render_mjml_component( $block, $is_in_column, $is_in_group, $default_attrs, $is_in_list_or_quote );
		} finally {
			remove_filter( 'theme_mod_custom_logo', $use_logo, PHP_INT_MAX );
		}
	}

	/**
	 * Render the block in a WooCommerce email as core's Site Logo block is.
	 *
	 * @return void
	 */
	public static function register_email_renderer() {
		if ( class_exists( self::EMAIL_REGISTRY ) && class_exists( self::EMAIL_RENDERER ) ) {
			call_user_func( [ self::EMAIL_REGISTRY, 'add' ], self::BLOCK_NAME, self::EMAIL_RENDERER );
		}
	}
}

Site_Logo_Block::init();
