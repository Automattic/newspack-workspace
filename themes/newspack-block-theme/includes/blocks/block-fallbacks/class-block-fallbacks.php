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
 * same name and declares the same attributes and supports (copied from the real block's
 * block.json into blocks/<slug>/block.json), so a template saved without the plugin keeps
 * them, and the real block takes over once the plugin is activated. The stand-in renders
 * the closest core equivalent, or nothing where there is none.
 */
final class Block_Fallbacks {
	const SCRIPT_HANDLE = 'newspack-block-theme-block-fallbacks';

	/**
	 * Initializer.
	 */
	public static function init() {
		// After plugins register the real blocks at the default priority, and before block supports add their attributes at 22.
		\add_action( 'init', [ __CLASS__, 'register_blocks' ], 20 );
	}

	/**
	 * The stand-ins, keyed by the slug of their metadata directory under blocks/.
	 *
	 * Each entry takes:
	 * - `render`: a block render callback. Without one, the block renders nothing.
	 * - `skip_inner_blocks`: true when `render` renders the inner blocks it needs itself.
	 * - `edit`: how the editor shows the block. `none` shows nothing, `preview` shows the
	 *   server render, `inner` shows the inner blocks, `desktop` shows the inner blocks of
	 *   a desktop breakpoint only.
	 * - `save`: what the editor saves, which must match the real block's save. `null` saves
	 *   no markup, `inner` saves the inner blocks, `wrapper` saves them in a div whose class
	 *   is `className`, where `{attribute}` is replaced by that attribute's value.
	 * - `placeholder`: text the `preview` view shows when the server render is empty.
	 *
	 * @return array[] Stand-in definitions, keyed by slug.
	 */
	public static function get_fallbacks() {
		$fallbacks = [
			'ad-slot'                         => [],
			'my-account-button'               => [],
			'color-scheme-switch'             => [],
			'homepage-articles'               => [],
			'overlay-menu-trigger'            => [],
			'comments-panel-trigger'          => [],
			'byline'                          => [
				'render'      => [ __CLASS__, 'render_byline' ],
				'edit'        => 'preview',
				'placeholder' => __( 'By Author Name', 'newspack-block-theme' ),
			],
			'avatar'                          => [
				'render' => [ __CLASS__, 'render_avatar' ],
				'edit'   => 'preview',
			],
			'author-profile'                  => [
				'render'      => [ __CLASS__, 'render_author_profile' ],
				'edit'        => 'preview',
				'save'        => 'inner',
				'placeholder' => __( 'Author Name', 'newspack-block-theme' ),
			],
			'overlay-search'                  => [
				'render' => [ __CLASS__, 'render_overlay_search' ],
				'edit'   => 'preview',
			],
			'copyright'                       => [
				'render' => [ __CLASS__, 'render_copyright' ],
				'edit'   => 'preview',
			],
			'featured-image-caption'          => [
				'render'      => [ __CLASS__, 'render_featured_image_caption' ],
				'edit'        => 'preview',
				'placeholder' => __( 'Featured image caption', 'newspack-block-theme' ),
			],
			'responsive-container'            => [
				'render'            => [ __CLASS__, 'render_responsive_container' ],
				'skip_inner_blocks' => true,
				'edit'              => 'inner',
				'save'              => 'wrapper',
				'className'         => 'newspack-responsive-container',
			],
			'responsive-container-breakpoint' => [
				'render'            => [ __CLASS__, 'render_breakpoint' ],
				'skip_inner_blocks' => true,
				'edit'              => 'desktop',
				'save'              => 'wrapper',
				'className'         => 'newspack-responsive-container-breakpoint--{view}',
			],
			'overlay-menu'                    => [
				'render'            => [ __CLASS__, 'render_overlay_menu' ],
				'skip_inner_blocks' => true,
				'edit'              => 'inner',
				'save'              => 'wrapper',
			],
			'overlay-menu-panel'              => [
				'render'            => [ __CLASS__, 'render_inner_blocks' ],
				'skip_inner_blocks' => true,
				'edit'              => 'inner',
				'save'              => 'wrapper',
			],
			'comments-panel'                  => [
				'render'            => [ __CLASS__, 'render_comments_panel' ],
				'skip_inner_blocks' => true,
				'edit'              => 'inner',
				'save'              => 'inner',
			],
			'comments-panel-content'          => [
				'render'            => [ __CLASS__, 'render_inner_blocks' ],
				'skip_inner_blocks' => true,
				'edit'              => 'inner',
				'save'              => 'inner',
			],
		];

		/**
		 * Filters the stand-in blocks registered when their plugin isn't active.
		 *
		 * @param array[] $fallbacks Stand-in definitions, keyed by the slug of their metadata directory.
		 */
		return \apply_filters( 'newspack_block_theme_block_fallbacks', $fallbacks );
	}

	/**
	 * The path of a stand-in's block.json.
	 *
	 * @param string $slug    Stand-in slug.
	 * @param array  $fallback Stand-in definition; `metadata` overrides the path.
	 * @return string Path to the block.json file.
	 */
	public static function get_metadata_file( $slug, $fallback = [] ) {
		return $fallback['metadata'] ?? __DIR__ . '/blocks/' . $slug . '/block.json';
	}

	/**
	 * Register a stand-in for each block that isn't registered yet.
	 *
	 * @return string[] Names of the stand-ins registered.
	 */
	public static function register_blocks() {
		$registry = \WP_Block_Type_Registry::get_instance();
		$editor   = [];

		foreach ( self::get_fallbacks() as $slug => $fallback ) {
			$file     = self::get_metadata_file( $slug, $fallback );
			$metadata = is_readable( $file ) ? \wp_json_file_decode( $file, [ 'associative' => true ] ) : null;
			if ( empty( $metadata['name'] ) || $registry->is_registered( $metadata['name'] ) ) {
				continue;
			}

			$block_type = \register_block_type_from_metadata(
				$file,
				[
					'render_callback'       => $fallback['render'] ?? '__return_empty_string',
					'skip_inner_blocks'     => ! empty( $fallback['skip_inner_blocks'] ),
					'editor_script_handles' => [ self::SCRIPT_HANDLE ],
				]
			);

			if ( $block_type ) {
				$editor[ $metadata['name'] ] = [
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
		$asset      = is_readable( $asset_file ) ? require $asset_file : [
			'dependencies' => [ 'wp-blocks', 'wp-block-editor', 'wp-element', 'wp-server-side-render' ],
			'version'      => NEWSPACK_BLOCK_THEME_VERSION,
		];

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
	 * Render a core block in the context of a stand-in.
	 *
	 * @param string    $name  Core block name.
	 * @param array     $attrs Block attributes.
	 * @param \WP_Block $block The stand-in, whose context the core block gets.
	 * @return string Rendered block.
	 */
	private static function render_core_block( $name, $attrs, $block ) {
		$parsed = [
			'blockName'    => $name,
			'attrs'        => $attrs,
			'innerBlocks'  => [],
			'innerHTML'    => '',
			'innerContent' => [],
		];
		return ( new \WP_Block( $parsed, (array) $block->context ) )->render();
	}

	/**
	 * Render the inner blocks of a block.
	 *
	 * @param \WP_Block $block Block instance.
	 * @return string Rendered inner blocks.
	 */
	private static function render_children( $block ) {
		$output = '';
		foreach ( $block->inner_blocks as $inner_block ) {
			$output .= $inner_block->render();
		}
		return $output;
	}

	/**
	 * Render the inner blocks of the first inner block with a given name.
	 *
	 * @param \WP_Block $block Block instance.
	 * @param string    $name  Name of the inner block whose inner blocks render.
	 * @param array     $attrs Attributes that inner block must have.
	 * @return string Rendered blocks.
	 */
	private static function render_child_contents( $block, $name, $attrs = [] ) {
		foreach ( $block->inner_blocks as $inner_block ) {
			if ( $name !== $inner_block->name ) {
				continue;
			}
			foreach ( $attrs as $key => $value ) {
				if ( ( $inner_block->attributes[ $key ] ?? null ) !== $value ) {
					continue 2;
				}
			}
			return self::render_children( $inner_block );
		}
		return '';
	}

	/**
	 * Render callback: the block's inner blocks, without a wrapper.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Block content.
	 * @param \WP_Block $block      Block instance.
	 * @return string Rendered block.
	 */
	public static function render_inner_blocks( $attributes, $content, $block ) {
		return self::render_children( $block );
	}

	/**
	 * Render callback for the byline: the post author, as core's post author name shows it.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Block content.
	 * @param \WP_Block $block      Block instance.
	 * @return string Rendered block.
	 */
	public static function render_byline( $attributes, $content, $block ) {
		$author_id = (int) \get_post_field( 'post_author', self::get_post_id( $block ) );
		$author    = $author_id ? \get_userdata( $author_id ) : false;
		if ( ! $author ) {
			return '';
		}

		$name = \esc_html( $author->display_name );
		if ( $attributes['linkToAuthorArchive'] ?? true ) {
			$name = sprintf( '<a class="url fn n" href="%1$s">%2$s</a>', \esc_url( \get_author_posts_url( $author_id ) ), $name );
		} else {
			$name = sprintf( '<span class="fn n">%s</span>', $name );
		}

		$prefix = $attributes['prefix'] ?? 'By';
		if ( 'By' === $prefix ) {
			$prefix = __( 'By', 'newspack-block-theme' );
		}

		return sprintf(
			'<div %1$s><span class="byline">%2$s<span class="author vcard">%3$s</span></span></div>',
			\get_block_wrapper_attributes(),
			'' !== $prefix ? \esc_html( $prefix ) . ' ' : '',
			$name
		);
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
		$attrs = array_intersect_key( $attributes, array_flip( [ 'align', 'className', 'style' ] ) );

		$attrs['size']   = (int) ( $attributes['size'] ?? 48 );
		$attrs['isLink'] = ! empty( $attributes['linkToAuthorArchive'] );

		return self::render_core_block( 'core/avatar', $attrs, $block );
	}

	/**
	 * Render callback for the author profile: the author's avatar, name and biography, for
	 * the post in context or the author archive being viewed.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Block content.
	 * @param \WP_Block $block      Block instance.
	 * @return string Rendered block.
	 */
	public static function render_author_profile( $attributes, $content, $block ) {
		$author_id = 0;
		if ( ! empty( $attributes['isContextual'] ) ) {
			$post_id = (int) ( $block->context['postId'] ?? 0 );
			if ( $post_id ) {
				$author_id = (int) \get_post_field( 'post_author', $post_id );
			} elseif ( \is_author() ) {
				$author_id = (int) \get_queried_object_id();
			} elseif ( \is_singular() ) {
				$author_id = (int) \get_post_field( 'post_author', \get_queried_object_id() );
			}
		} else {
			$author_id = (int) ( $attributes['authorId'] ?? 0 );
		}

		$author = $author_id ? \get_userdata( $author_id ) : false;
		if ( ! $author ) {
			return '';
		}

		$output = '';

		if ( $attributes['showAvatar'] ?? true ) {
			$avatar = \get_avatar( $author_id, (int) ( $attributes['avatarSize'] ?? 128 ) );
			if ( $avatar ) {
				$output .= '<div class="wp-block-avatar">' . $avatar . '</div>';
			}
		}

		$output .= sprintf(
			'<div class="wp-block-post-author-name"><a href="%1$s" class="wp-block-post-author-name__link">%2$s</a></div>',
			\esc_url( \get_author_posts_url( $author_id ) ),
			\esc_html( $author->display_name )
		);

		$bio = \get_the_author_meta( 'description', $author_id );
		if ( ( $attributes['showBio'] ?? true ) && $bio ) {
			$output .= '<div class="wp-block-post-author-biography">' . \wp_kses_post( \wpautop( $bio ) ) . '</div>';
		}

		return sprintf( '<div %1$s>%2$s</div>', \get_block_wrapper_attributes(), $output );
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
	 * Render callback for the featured image caption.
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
	 * Render callback for the responsive container: the desktop blocks only.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Block content.
	 * @param \WP_Block $block      Block instance.
	 * @return string Rendered block.
	 */
	public static function render_responsive_container( $attributes, $content, $block ) {
		$wrapper_attributes = \get_block_wrapper_attributes( [ 'class' => 'newspack-responsive-container' ] );
		$inner              = self::render_child_contents( $block, 'newspack/responsive-container-breakpoint', [ 'view' => 'desktop' ] );

		return sprintf( '<div %1$s>%2$s</div>', $wrapper_attributes, $inner );
	}

	/**
	 * Render callback for a responsive container breakpoint: its blocks, on desktop only.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Block content.
	 * @param \WP_Block $block      Block instance.
	 * @return string Rendered block.
	 */
	public static function render_breakpoint( $attributes, $content, $block ) {
		return 'mobile' === ( $attributes['view'] ?? 'desktop' ) ? '' : self::render_children( $block );
	}

	/**
	 * Render callback for the overlay menu: the panel's blocks, shown in place.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Block content.
	 * @param \WP_Block $block      Block instance.
	 * @return string Rendered block.
	 */
	public static function render_overlay_menu( $attributes, $content, $block ) {
		$inner = self::render_child_contents( $block, 'newspack/overlay-menu-panel' );

		return '' === $inner ? '' : sprintf( '<div %1$s>%2$s</div>', \get_block_wrapper_attributes(), $inner );
	}

	/**
	 * Render callback for the comments panel: the comments, shown in place.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Block content.
	 * @param \WP_Block $block      Block instance.
	 * @return string Rendered block.
	 */
	public static function render_comments_panel( $attributes, $content, $block ) {
		return self::render_child_contents( $block, 'newspack/comments-panel-content' );
	}
}
Block_Fallbacks::init();
