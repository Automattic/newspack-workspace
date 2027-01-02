<?php
/**
 * Stand-ins for plugin blocks the theme's markup uses.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Registers stand-in blocks for the plugin blocks used in the theme's templates, template
 * parts and patterns, when the plugin that provides them isn't active.
 *
 * Without the plugin, the editor shows those blocks as unsupported. A stand-in takes the
 * same name and declares the same attributes and supports, copied from the real block's
 * block.json into blocks/<slug>/block.json, so a template saved without the plugin keeps
 * them and the real block takes over once the plugin is activated. The stand-in renders
 * the closest core equivalent, or nothing where there is none.
 *
 * The copies can't close these gaps:
 * - newspack-plugin adds a `show<Field>` attribute to the Author Profile block for each
 *   custom author field at runtime. The stand-in doesn't declare them, so a template saved
 *   with the plugin off loses those settings.
 * - The supports of the Author Profile block and of the first version of the Content Loop,
 *   `newspack-blocks/homepage-articles`, live in their index.js, not their block.json, so
 *   the parity test can't compare them. They are copied by hand.
 */
final class Block_Fallbacks {
	/**
	 * Editor script of the stand-ins. newspack-plugin tells a stand-in from the real block by it, so keep the name.
	 */
	const SCRIPT_HANDLE = 'newspack-block-theme-block-fallbacks';

	const SITE_LOGO_ATTRIBUTES = [ 'width', 'isLink', 'linkTarget', 'align', 'anchor', 'className', 'style' ];

	/**
	 * The font family of the theme's headings, once read.
	 *
	 * @var string|null
	 */
	private static $heading_font = null;

	/**
	 * Initializer.
	 */
	public static function init() {
		// After plugins register the real blocks at the default priority, and before block supports add their attributes at 22.
		\add_action( 'init', [ __CLASS__, 'register_blocks' ], 20 );
		\add_filter( 'render_block_core/group', [ __CLASS__, 'hide_sign_up_box' ], 10, 2 );
		\add_filter( 'render_block_core/group', [ __CLASS__, 'hide_donation_box' ], 10, 2 );
		\add_filter( 'the_content', [ Content_Loop_Fallback::class, 'start_content' ], PHP_INT_MIN );
		\add_filter( 'the_content', [ Content_Loop_Fallback::class, 'end_content' ], PHP_INT_MAX );
	}

	/**
	 * Hides a box made for the newsletter sign-up form when the form prints nothing: it is a stand-in, or
	 * no newsletter list is chosen. Its heading would otherwise promise a form that isn't there.
	 *
	 * @param string $content Block markup.
	 * @param array  $block   Parsed block.
	 * @return string The markup, or nothing when the group holds only a heading and the form.
	 */
	public static function hide_sign_up_box( $content, $block ) {
		$form = 'newspack-newsletters/subscribe';
		if ( [ 'core/heading', $form ] !== self::get_inner_names( $block ) ) {
			return $content;
		}
		return self::is_stand_in( $form ) || ! str_contains( $content, 'wp-block-newspack-newsletters-subscribe' ) ? '' : $content;
	}

	/**
	 * Hides a box made for the donation form when it leaves the reader nothing to click: the form prints
	 * nothing without donations set up, and its stand-in without a donation page.
	 *
	 * @param string $content Block markup.
	 * @param array  $block   Parsed block.
	 * @return string The markup, or nothing when the group holds only a heading and, in a group, a paragraph and the form.
	 */
	public static function hide_donation_box( $content, $block ) {
		if ( [ 'core/heading', 'core/group' ] !== self::get_inner_names( $block ) || [ 'core/paragraph', 'newspack-blocks/donate' ] !== self::get_inner_names( $block['innerBlocks'][1] ) ) {
			return $content;
		}
		return preg_match( '/<(?:a|button|form)\b/', $content ) ? $content : '';
	}

	/**
	 * Names of the blocks directly inside a block.
	 *
	 * @param array $block Parsed block.
	 * @return string[]
	 */
	private static function get_inner_names( $block ) {
		return array_column( $block['innerBlocks'] ?? [], 'blockName' );
	}

	/**
	 * The stand-ins, keyed by block name. Each one's block.json is blocks/<name without its namespace>/block.json.
	 *
	 * Each entry takes:
	 * - `render`: a block render callback; `null` prints the saved markup and inner blocks,
	 *   as a static block does. Without the key, the block and its inner blocks render nothing.
	 * - `skip_inner_blocks`: true when `render` doesn't use the inner blocks.
	 * - `edit`: how the editor shows the block. `none` shows nothing, `preview` shows the
	 *   server render, `placeholder` shows `placeholder` text, `avatar` shows an empty avatar,
	 *   `inner` shows the inner blocks,
	 *   `desktop` shows the inner blocks of a desktop breakpoint only.
	 * - `save`: what the editor saves, which must match the real block's save. `null` saves
	 *   no markup, `inner` saves the inner blocks, `wrapper` saves them in a div whose class
	 *   is `className`, where `{attribute}` is replaced by that attribute's value, and
	 *   `site-logo` saves the Site Logo block's plain image.
	 * - `placeholder`: text the editor shows in place of a preview, or of an empty one.
	 *
	 * @return array[] Stand-in definitions, keyed by block name.
	 */
	private static function get_fallbacks() {
		return [
			'newspack-ads/ad-slot'                     => [],
			'newspack/my-account-button'               => [],
			'newspack/color-scheme-switch'             => [],
			'newspack-blocks/homepage-articles'        => [],
			'newspack-blocks/content-loop'             => [
				'render'            => [ Content_Loop_Fallback::class, 'render' ],
				'skip_inner_blocks' => true,
				'edit'              => 'inner',
				'save'              => 'inner',
			],
			'newspack-blocks/content-loop-item'        => [
				'render'            => '__return_empty_string',
				'skip_inner_blocks' => true,
				'edit'              => 'inner',
				'save'              => 'inner',
			],
			'newspack-blocks/content-loop-load-more'   => [ 'save' => 'inner' ],
			'newspack-blocks/content-loop-sponsor'     => [],
			'newspack-blocks/content-loop-tag-labels'  => [],
			'newspack/overlay-menu'                    => [ 'save' => 'wrapper' ],
			'newspack/overlay-menu-trigger'            => [],
			'newspack/overlay-menu-panel'              => [ 'save' => 'wrapper' ],
			'newspack/comments-panel-trigger'          => [],
			'newspack/site-logo'                       => [
				'render'      => [ __CLASS__, 'render_site_logo' ],
				'edit'        => 'preview',
				'save'        => 'site-logo',
				'placeholder' => __( 'Site Title', 'newspack-block-theme' ),
			],
			'newspack/byline'                          => [
				'render'      => [ __CLASS__, 'render_byline' ],
				'edit'        => 'placeholder',
				'placeholder' => __( 'By Author Name', 'newspack-block-theme' ),
			],
			'newspack/avatar'                          => [
				'render' => [ __CLASS__, 'render_avatar' ],
				'edit'   => 'avatar',
			],
			'newspack/featured-image-caption'          => [
				'render'      => [ __CLASS__, 'render_featured_image_caption' ],
				'edit'        => 'placeholder',
				'placeholder' => __( 'Featured image caption', 'newspack-block-theme' ),
			],
			'newspack-blocks/author-profile'           => [
				'render'            => [ __CLASS__, 'render_author_profile' ],
				'skip_inner_blocks' => true,
				'edit'              => 'preview',
				'save'              => 'inner',
				'placeholder'       => __( 'Author Name', 'newspack-block-theme' ),
			],
			'newspack/overlay-search'                  => [
				'render' => [ __CLASS__, 'render_overlay_search' ],
				'edit'   => 'preview',
			],
			'newspack/copyright'                       => [
				'render' => [ __CLASS__, 'render_copyright' ],
				'edit'   => 'preview',
			],
			'newspack/responsive-container'            => [
				'render'    => null,
				'edit'      => 'inner',
				'save'      => 'wrapper',
				'className' => 'newspack-responsive-container',
			],
			'newspack/responsive-container-breakpoint' => [
				'render'    => [ __CLASS__, 'render_breakpoint' ],
				'edit'      => 'desktop',
				'save'      => 'wrapper',
				'className' => 'newspack-responsive-container-breakpoint--{view}',
			],
			'newspack-newsletters/subscribe'           => [
				'edit'        => 'placeholder',
				'placeholder' => __( 'Newsletter sign-up form', 'newspack-block-theme' ),
			],
			'newspack-blocks/donate'                   => [
				'render'      => [ __CLASS__, 'render_donate' ],
				'edit'        => 'placeholder',
				'placeholder' => __( 'Donation form', 'newspack-block-theme' ),
			],
			'newspack/comments-panel'                  => [
				'render' => null,
				'edit'   => 'inner',
				'save'   => 'inner',
			],
			'newspack/comments-panel-content'          => [
				'render' => null,
				'edit'   => 'inner',
				'save'   => 'inner',
			],
		];
	}

	/**
	 * The path of a stand-in's block.json.
	 *
	 * @param string $name Block name.
	 * @return string Path to the block.json file.
	 */
	public static function get_metadata_file( $name ) {
		return __DIR__ . '/blocks/' . substr( $name, strpos( $name, '/' ) + 1 ) . '/block.json';
	}

	/**
	 * Names of all the stand-ins.
	 *
	 * @return string[]
	 */
	public static function get_names() {
		return array_keys( self::get_fallbacks() );
	}

	/**
	 * Whether the block registered under a name is a stand-in, not the plugin's own.
	 *
	 * @param string $name Block name.
	 * @return bool
	 */
	public static function is_stand_in( $name ) {
		$block_type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
		return $block_type && in_array( self::SCRIPT_HANDLE, (array) $block_type->editor_script_handles, true );
	}

	/**
	 * Register a stand-in for each block that isn't registered yet.
	 *
	 * @return string[] Names of the stand-ins registered.
	 */
	public static function register_blocks() {
		$registry = \WP_Block_Type_Registry::get_instance();
		$editor   = [];

		foreach ( self::get_fallbacks() as $name => $fallback ) {
			if ( $registry->is_registered( $name ) ) {
				continue;
			}

			$args = [
				'editor_script_handles' => [ self::SCRIPT_HANDLE ],
				'skip_inner_blocks'     => ! empty( $fallback['skip_inner_blocks'] ),
			];
			if ( ! array_key_exists( 'render', $fallback ) ) {
				$args['render_callback']   = '__return_empty_string';
				$args['skip_inner_blocks'] = true;
			} elseif ( null !== $fallback['render'] ) {
				$args['render_callback'] = $fallback['render'];
			}

			if ( \register_block_type_from_metadata( self::get_metadata_file( $name ), $args ) ) {
				$editor[ $name ] = [
					'edit'        => $fallback['edit'] ?? 'none',
					'save'        => $fallback['save'] ?? 'null',
					'className'   => $fallback['className'] ?? '',
					'placeholder' => $fallback['placeholder'] ?? '',
				];
			}
		}

		if ( $editor ) {
			self::register_script( $editor );
		}

		return array_keys( $editor );
	}

	/**
	 * Register the editor script that gives the stand-ins their editor view and save.
	 *
	 * @param array[] $editor Editor settings of the stand-ins registered, keyed by block name.
	 */
	private static function register_script( $editor ) {
		$asset_file = \get_theme_file_path( 'dist/block-fallbacks-editor.asset.php' );
		if ( ! is_readable( $asset_file ) ) {
			return;
		}
		$asset = require $asset_file;

		\wp_register_script(
			self::SCRIPT_HANDLE,
			\get_theme_file_uri( 'dist/block-fallbacks-editor.js' ),
			$asset['dependencies'],
			$asset['version'],
			true
		);
		\wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'var newspackBlockThemeBlockFallbacks = ' . \wp_json_encode( $editor ) . ';',
			'before'
		);
	}

	/**
	 * The post a block renders for: its context, or the current post.
	 *
	 * @param \WP_Block $block Block instance.
	 * @return int Post ID, or 0.
	 */
	private static function get_post_id( $block ) {
		return (int) ( $block->context['postId'] ?? \get_the_ID() );
	}

	/**
	 * Render a core block in the context of a stand-in, through render_block() so its
	 * filters, element styles and layout run as they would for the block itself.
	 *
	 * @param string    $name  Core block name.
	 * @param array     $attrs Block attributes.
	 * @param \WP_Block $block The stand-in, whose context the core block gets.
	 * @return string Rendered block.
	 */
	private static function render_core_block( $name, $attrs, $block ) {
		$context = (array) $block->context;
		$filter  = function ( $block_context, $parsed_block ) use ( $name, $context ) {
			return $name === $parsed_block['blockName'] ? array_merge( $block_context, $context ) : $block_context;
		};

		\add_filter( 'render_block_context', $filter, 10, 2 );
		try {
			return \render_block(
				[
					'blockName'    => $name,
					'attrs'        => $attrs,
					'innerBlocks'  => [],
					'innerHTML'    => '',
					'innerContent' => [],
				]
			);
		} finally {
			\remove_filter( 'render_block_context', $filter, 10 );
		}
	}

	/**
	 * The attributes of a stand-in that style its wrapper, to pass on to a core block.
	 *
	 * @param array $attributes Block attributes.
	 * @return array Style attributes.
	 */
	private static function get_style_attributes( $attributes ) {
		return array_intersect_key(
			$attributes,
			array_flip( [ 'align', 'className', 'style', 'fontSize', 'fontFamily', 'textColor', 'backgroundColor', 'borderColor', 'gradient' ] )
		);
	}

	/**
	 * Render callback for the site logo: core's site logo, or the site title when there is
	 * no logo, matching the title newspack-plugin's Site Logo block prints without a logo.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Block content.
	 * @param \WP_Block $block      Block instance.
	 * @return string Rendered block.
	 */
	public static function render_site_logo( $attributes, $content, $block ) {
		if ( \has_custom_logo() ) {
			return self::render_core_block( 'core/site-logo', array_intersect_key( $attributes, array_flip( self::SITE_LOGO_ATTRIBUTES ) ), $block );
		}

		$name = \wp_specialchars_decode( \get_bloginfo( 'name' ), ENT_QUOTES );
		if ( '' === trim( $name ) ) {
			return '';
		}

		\wp_enqueue_style( 'wp-block-site-title' );

		$title = \esc_html( $name );
		if ( $attributes['isLink'] ?? true ) {
			$link = '';
			if ( '_blank' === ( $attributes['linkTarget'] ?? '' ) ) {
				/* translators: %s: Site name. */
				$link = sprintf( ' target="_blank" aria-label="%s"', \esc_attr( sprintf( __( '%s (opens in a new tab)', 'newspack-block-theme' ), $name ) ) );
			}
			if ( \is_front_page() && ! \is_paged() ) {
				$link .= ' aria-current="page"';
			}
			/** This filter is documented in newspack-plugin's src/blocks/copyright/class-copyright-block.php */
			$home_url = \apply_filters( 'newspack_site_title_url', \home_url( '/' ) );
			if ( ! is_string( $home_url ) ) {
				$home_url = \home_url( '/' );
			}
			$title = sprintf( '<a href="%1$s" rel="home"%2$s>%3$s</a>', \esc_url( $home_url ), $link, $title );
		}

		$font  = self::get_heading_font();
		$extra = '' === $font ? [] : [ 'style' => \safecss_filter_attr( 'font-family:' . $font ) ];

		return sprintf( '<div %1$s><p class="wp-block-site-title">%2$s</p></div>', \get_block_wrapper_attributes( $extra ), $title );
	}

	/**
	 * The font family of the theme's first-level headings, or of its headings, from its global styles.
	 *
	 * @return string A CSS value. Empty when the theme sets none.
	 */
	private static function get_heading_font() {
		if ( null !== self::$heading_font ) {
			return self::$heading_font;
		}

		self::$heading_font = '';
		foreach ( [ 'h1', 'heading' ] as $element ) {
			$font = \wp_get_global_styles( [ 'elements', $element, 'typography', 'fontFamily' ] );
			if ( is_string( $font ) && '' !== $font ) {
				$styles             = \wp_style_engine_get_styles( [ 'typography' => [ 'fontFamily' => $font ] ] );
				self::$heading_font = (string) ( $styles['declarations']['font-family'] ?? '' );
				break;
			}
		}

		return self::$heading_font;
	}

	/**
	 * Render callback for the donation form: a button to the site's donation page, or nothing when it has none.
	 *
	 * @return string Rendered block.
	 */
	public static function render_donate() {
		$url = Patterns::get_donation_page_url();
		if ( '' === $url ) {
			return '';
		}

		return \do_blocks(
			sprintf(
				'<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="%1$s">%2$s</a></div><!-- /wp:button --></div><!-- /wp:buttons -->',
				\esc_url( $url ),
				\esc_html__( 'Donate', 'newspack-block-theme' )
			)
		);
	}

	/**
	 * Render callback for the byline: core's post author.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Block content.
	 * @param \WP_Block $block      Block instance.
	 * @return string Rendered block.
	 */
	public static function render_byline( $attributes, $content, $block ) {
		$prefix = $attributes['prefix'] ?? 'By';
		if ( 'By' === $prefix ) {
			$prefix = __( 'By', 'newspack-block-theme' );
		}

		$attrs = self::get_style_attributes( $attributes );

		$attrs['showAvatar'] = false;
		$attrs['showBio']    = false;
		$attrs['byline']     = $prefix;
		$attrs['isLink']     = $attributes['linkToAuthorArchive'] ?? true;

		return self::render_core_block( 'core/post-author', $attrs, $block );
	}

	/**
	 * Render callback for the avatar: core's avatar of the post author.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Block content.
	 * @param \WP_Block $block      Block instance.
	 * @return string Rendered block.
	 */
	public static function render_avatar( $attributes, $content, $block ) {
		$attrs = self::get_style_attributes( $attributes );

		$attrs['size']   = (int) ( $attributes['size'] ?? 48 );
		$attrs['isLink'] = ! empty( $attributes['linkToAuthorArchive'] );

		return self::render_core_block( 'core/avatar', $attrs, $block );
	}

	/**
	 * Render callback for the author profile: the author's avatar, name and biography, for
	 * the author archive being viewed or the post in context. A profile saved with inner blocks
	 * shows only the parts those hold.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Block content.
	 * @param \WP_Block $block      Block instance.
	 * @return string Rendered block.
	 */
	public static function render_author_profile( $attributes, $content, $block ) {
		$author = false;
		if ( empty( $attributes['isContextual'] ) ) {
			$author = \get_userdata( (int) ( $attributes['authorId'] ?? 0 ) );
		} elseif ( \is_author() ) {
			$queried = \get_queried_object();
			$author  = $queried instanceof \WP_User ? $queried : false;
		} else {
			$post_id = self::get_post_id( $block );
			$author  = $post_id ? \get_userdata( (int) \get_post_field( 'post_author', $post_id ) ) : false;
		}

		if ( ! $author ) {
			return '';
		}

		$inner_blocks = $block->parsed_block['innerBlocks'] ?? [];
		$parts        = $inner_blocks ? self::get_author_parts( $inner_blocks ) : [ 'avatar', 'name', 'bio' ];
		$output       = '';

		if ( in_array( 'avatar', $parts, true ) && ( $attributes['showAvatar'] ?? true ) ) {
			$avatar = \get_avatar( $author->ID, (int) ( $attributes['avatarSize'] ?? 128 ) );
			if ( $avatar ) {
				$output .= '<div class="wp-block-avatar">' . $avatar . '</div>';
			}
		}

		if ( in_array( 'name', $parts, true ) ) {
			$output .= sprintf(
				'<div class="wp-block-post-author-name"><a href="%1$s" class="wp-block-post-author-name__link">%2$s</a></div>',
				\esc_url( \get_author_posts_url( $author->ID ) ),
				\esc_html( $author->display_name )
			);
		}

		$bio = \get_the_author_meta( 'description', $author->ID );
		if ( in_array( 'bio', $parts, true ) && ( $attributes['showBio'] ?? true ) && $bio ) {
			$output .= '<div class="wp-block-post-author-biography">' . \wp_kses_post( \wpautop( $bio ) ) . '</div>';
		}

		if ( '' === $output ) {
			return '';
		}
		return sprintf( '<div %1$s>%2$s</div>', \get_block_wrapper_attributes(), $output );
	}

	/**
	 * The parts of an author that blocks inside an author profile show, at any depth: the avatar
	 * block, and the author fields other blocks are bound to, such as `name` and `bio`.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return string[]
	 */
	private static function get_author_parts( $blocks ) {
		$parts = [];
		foreach ( $blocks as $block ) {
			if ( in_array( $block['blockName'], [ 'newspack/avatar', 'core/avatar' ], true ) ) {
				$parts[] = 'avatar';
			}
			foreach ( $block['attrs']['metadata']['bindings'] ?? [] as $binding ) {
				if ( 'newspack-blocks/author' === ( $binding['source'] ?? '' ) ) {
					$parts[] = $binding['args']['key'] ?? '';
				}
			}
			$parts = array_merge( $parts, self::get_author_parts( $block['innerBlocks'] ) );
		}
		return $parts;
	}

	/**
	 * Render callback for the overlay search: core's search, as a button that opens the field.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Block content.
	 * @param \WP_Block $block      Block instance.
	 * @return string Rendered block.
	 */
	public static function render_overlay_search( $attributes, $content, $block ) {
		$label = $attributes['triggerText'] ?? '';
		if ( '' === $label || 'Search' === $label ) {
			$label = __( 'Search', 'newspack-block-theme' );
		}

		$attrs = [
			'label'          => $label,
			'showLabel'      => false,
			'buttonText'     => $label,
			'buttonPosition' => 'button-only',
			'buttonUseIcon'  => true,
		];
		if ( ! empty( $attributes['className'] ) ) {
			$attrs['className'] = $attributes['className'];
		}

		return self::render_core_block( 'core/search', $attrs, $block );
	}

	/**
	 * Render callback for the copyright line: the current year, and the site title if set.
	 * Core has no block for a year that stays current.
	 *
	 * @param array $attributes Block attributes.
	 * @return string Rendered block.
	 */
	public static function render_copyright( $attributes ) {
		$class  = \wp_get_block_default_classname( 'newspack/copyright' );
		$prefix = $attributes['prefix'] ?? '';
		$suffix = $attributes['suffix'] ?? '';
		$inner  = '';

		if ( '' !== $prefix ) {
			$inner .= sprintf( '<span class="%1$s__prefix">%2$s</span>', $class, \wp_kses_post( $prefix ) );
		}

		$inner .= sprintf( '<span class="%1$s__year">%2$s</span>', $class, \esc_html( \wp_date( 'Y' ) ) );

		if ( ! empty( $attributes['showSiteTitle'] ) ) {
			$site_title = \esc_html( \get_bloginfo( 'name' ) );
			if ( $attributes['linkSiteTitle'] ?? true ) {
				$site_title = sprintf( '<a href="%1$s" rel="home">%2$s</a>', \esc_url( \home_url( '/' ) ), $site_title );
			}
			$inner .= sprintf( ' <span class="%1$s__site-title">%2$s</span>', $class, $site_title );
		}

		if ( '' !== $suffix ) {
			$separator = preg_match( '/^[,.;:!?)]/u', \wp_strip_all_tags( $suffix ) ) ? '' : ' ';
			$inner    .= sprintf( '%1$s<span class="%2$s__suffix">%3$s</span>', $separator, $class, \wp_kses_post( $suffix ) );
		}

		return sprintf( '<div %1$s>%2$s</div>', \get_block_wrapper_attributes(), $inner );
	}

	/**
	 * Render callback for the featured image caption. Core has no block for it.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Block content.
	 * @param \WP_Block $block      Block instance.
	 * @return string Rendered block.
	 */
	public static function render_featured_image_caption( $attributes, $content, $block ) {
		$post_id  = self::get_post_id( $block );
		$image_id = $post_id ? \get_post_thumbnail_id( $post_id ) : 0;
		$caption  = $image_id ? trim( \wp_kses_post( \wp_get_attachment_caption( $image_id ) ) ) : '';
		if ( '' === $caption ) {
			return '';
		}

		return sprintf( '<figcaption %1$s>%2$s</figcaption>', \get_block_wrapper_attributes(), $caption );
	}

	/**
	 * Render callback for a responsive container breakpoint: its saved markup on desktop only.
	 *
	 * @param array  $attributes Block attributes.
	 * @param string $content    Block content.
	 * @return string Rendered block.
	 */
	public static function render_breakpoint( $attributes, $content ) {
		return 'mobile' === ( $attributes['view'] ?? 'desktop' ) ? '' : $content;
	}
}
Block_Fallbacks::init();
