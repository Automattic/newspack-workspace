<?php
/**
 * Content Gate Layout - Shared layout meta registration for content gates.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Trait for content gate layout functionality.
 *
 * Handles registration of layout-related meta fields and rendering logic that are shared
 * between Content_Gate and Memberships gate implementations.
 */
trait Content_Gate_Layout {

	/**
	 * Get the meta fields configuration for content gate layouts.
	 *
	 * @return array Associative array of meta field configurations.
	 */
	protected static function get_layout_meta_config() {
		return [
			'style'              => [
				'type'    => 'string',
				'default' => 'inline',
			],
			'inline_fade'        => [
				'type'    => 'boolean',
				'default' => true,
			],
			'use_more_tag'       => [
				'type'    => 'boolean',
				'default' => true,
			],
			'visible_paragraphs' => [
				'type'    => 'integer',
				'default' => 2,
			],
			'overlay_position'   => [
				'type'    => 'string',
				'default' => 'center',
			],
			'overlay_size'       => [
				'type'    => 'string',
				'default' => 'medium',
			],
		];
	}

	/**
	 * Get the default value for a layout meta field.
	 *
	 * @param string $key The meta field key.
	 *
	 * @return mixed The default value, or null if not found.
	 */
	protected static function get_layout_meta_default( $key ) {
		$config = self::get_layout_meta_config();
		return $config[ $key ]['default'] ?? null;
	}

	/**
	 * Register layout meta fields for a given post type.
	 *
	 * @param string $post_type The post type to register meta for.
	 */
	protected static function register_layout_meta( $post_type ) {
		$meta = self::get_layout_meta_config();

		foreach ( $meta as $key => $config ) {
			\register_meta(
				'post',
				$key,
				[
					'object_subtype' => $post_type,
					'show_in_rest'   => $config['show_in_rest'] ?? true,
					'type'           => $config['type'],
					'default'        => $config['default'],
					'single'         => true,
				]
			);
		}
	}

	/**
	 * Register a gate custom post type with common configuration.
	 *
	 * @param string $post_type    The post type slug.
	 * @param string $label        The singular label for the post type.
	 * @param string $label_plural Optional plural label. Defaults to singular + 's'.
	 */
	public static function register_layout_post_type( $post_type, $label, $label_plural = '' ) {
		if ( empty( $label_plural ) ) {
			$label_plural = $label . 's';
		}

		\register_post_type(
			$post_type,
			[
				'label'        => $label,
				'labels'       => [
					// Translators: %s is the gate label.
					'item_published'         => sprintf( __( '%s published.', 'newspack' ), $label ),
					// Translators: %s is the gate label.
					'item_reverted_to_draft' => sprintf( __( '%s reverted to draft.', 'newspack' ), $label ),
					// Translators: %s is the gate label.
					'item_updated'           => sprintf( __( '%s updated.', 'newspack' ), $label ),
					// Translators: %s is the gate label.
					'new_item'               => sprintf( __( 'New %s', 'newspack' ), $label ),
					// Translators: %s is the gate label.
					'edit_item'              => sprintf( __( 'Edit %s', 'newspack' ), $label ),
					// Translators: %s is the gate label.
					'view_item'              => sprintf( __( 'View %s', 'newspack' ), $label ),
				],
				'public'       => false,
				'show_ui'      => true,
				'show_in_menu' => false,
				'show_in_rest' => true,
				'supports'     => [ 'editor', 'custom-fields', 'revisions', 'title' ],
			]
		);

		self::register_layout_meta( $post_type );

		add_action(
			'enqueue_block_editor_assets',
			function() use ( $post_type ) {
				self::enqueue_block_editor_layout_assets( $post_type );
			}
		);
	}

	/**
	 * Enqueue block editor assets.
	 *
	 * @param string $post_type The post type to enqueue assets for.
	 */
	protected static function enqueue_block_editor_layout_assets( $post_type ) {
		if ( $post_type !== get_post_type() ) {
			return;
		}
		$asset = require dirname( NEWSPACK_PLUGIN_FILE ) . '/dist/content-gate-editor.asset.php';
		wp_enqueue_script( 'newspack-content-gate', Newspack::plugin_url() . '/dist/content-gate-editor.js', $asset['dependencies'], $asset['version'], true );
		wp_localize_script(
			'newspack-content-gate',
			'newspack_content_gate',
			[
				'has_campaigns'  => class_exists( 'Newspack_Popups' ),
				'is_block_theme' => self::is_block_theme(),
				// Preview is only offered for Access Control gate layouts while Access
				// Control owns the front-end (parity: no Woo Memberships bypass). The
				// Memberships gate layout CPT and WCM-active sites get no preview data.
				'preview'        => (
					Content_Gate::GATE_LAYOUT_CPT === $post_type
					&& Content_Gate::is_newspack_feature_enabled()
					&& ! Memberships::is_active()
				) ? Content_Gate\Gate_Preview::get_editor_preview_data() : null,
			]
		);
		wp_enqueue_style( 'newspack-content-gate', Newspack::plugin_url() . '/dist/content-gate-editor.css', [], $asset['version'] );
	}

	/**
	 * Check if the current theme is a block theme.
	 *
	 * @return boolean True if the current theme is a block theme.
	 */
	private static function is_block_theme() {
		return function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();
	}


	/**
	 * Get the number of visible paragraphs for the gate.
	 *
	 * @param int $gate_post_id Gate post ID.
	 *
	 * @return int
	 */
	protected static function get_visible_paragraphs( $gate_post_id ) {
		$visible_paragraphs = \get_post_meta( $gate_post_id, 'visible_paragraphs', true );
		return '' === $visible_paragraphs ? self::get_layout_meta_default( 'visible_paragraphs' ) : max( 0, (int) $visible_paragraphs );
	}

	/**
	 * Get the default gate content.
	 *
	 * @return string
	 */
	protected static function get_default_gate_content() {
		return '<!-- wp:paragraph --><p>' . __( 'This post is only available to members.', 'newspack' ) . '</p><!-- /wp:paragraph -->';
	}

	/**
	 * Get the default gate content for an archive page.
	 *
	 * @return string
	 */
	protected static function get_default_archive_gate_content() {
		return '<!-- wp:paragraph --><p>' . __( 'This page is only available to members.', 'newspack-plugin' ) . '</p><!-- /wp:paragraph -->';
	}

	/**
	 * Get the gate HTML that takes the place of an archive page's list.
	 *
	 * Always inline, whatever the layout's `style`: an overlay covers content the
	 * reader scrolls into, and an archive gate leaves no content behind it. No fade
	 * either, since there's no teaser above the gate to fade out.
	 *
	 * @param int $gate_layout_id The gate layout ID.
	 *
	 * @return string The gate HTML.
	 */
	public static function get_archive_gate_html( int $gate_layout_id ): string {
		// Checked before get_post(): given 0, it returns the global post, which on an
		// archive is the first item in the list.
		$gate_layout_post = $gate_layout_id ? \get_post( $gate_layout_id ) : null;
		if ( $gate_layout_post ) {
			/** This filter is documented in includes/content-gate/trait-content-gate-layout.php */
			$gate_content = \apply_filters( 'newspack_gate_layout_content', \get_the_content( null, false, $gate_layout_post ), $gate_layout_id );
		} else {
			$gate_content = self::get_default_archive_gate_content();
		}

		$gate_content_classes = [ 'newspack-content-gate__gate', 'newspack-content-gate__inline-gate', 'newspack-content-gate__archive-gate' ];
		if ( self::is_block_theme() ) {
			$gate_content_classes[] = 'is-layout-constrained';
		}
		$gate_content = '<div class="' . esc_attr( implode( ' ', $gate_content_classes ) ) . '">' . $gate_content . '</div>';

		return self::annotate_gate_ctas( \apply_filters( 'newspack_gate_content', $gate_content ) );
	}

	/**
	 * Get the inline gate content with fade effect.
	 *
	 * @param int  $gate_layout_id The gate layout ID.
	 * @param bool $with_fade      Whether to apply the layout's fade. The fade
	 *                             sits over the teaser above the gate, so a
	 *                             gate printed without a teaser turns it off.
	 * @param bool $force_inline   Render the layout inline whatever its style
	 *                             says. A render with no footer and no block
	 *                             injection has no other slot for an overlay
	 *                             layout, so the choice is inline or nothing.
	 *
	 * @return string The inline gate HTML content.
	 */
	public static function get_inline_gate_content_for_post( $gate_layout_id, $with_fade = true, $force_inline = false ) {
		$gate_layout_post = \get_post( $gate_layout_id );

		// Get style, defaulting if post doesn't exist or meta is not set.
		$style = $gate_layout_post ? \get_post_meta( $gate_layout_id, 'style', true ) : '';
		if ( empty( $style ) ) {
			$style = self::get_layout_meta_default( 'style' );
		}

		if ( 'inline' !== $style && ! $force_inline ) {
			return '';
		}

		// A layout that is inline only because the caller forced it never had the
		// fade configured: the editor offers that control to inline layouts alone,
		// so an overlay layout carries the meta default. The gradient is absolutely
		// positioned, so a render that resolves neither would smear it over the
		// teaser.
		if ( 'inline' !== $style ) {
			$with_fade = false;
		}

		// Build gate content.
		$gate_content = '<div style=\'content:"";clear:both;display:table;\'></div>';
		if ( $gate_layout_post ) {
			/**
			 * Filters the raw layout content before it is wrapped and run through
			 * the gate content pipeline. Lets the gate preview substitute autosaved
			 * content for the previewed layout.
			 *
			 * @param string $content        The layout post content.
			 * @param int    $gate_layout_id The gate layout ID.
			 */
			$gate_content        .= \apply_filters( 'newspack_gate_layout_content', \get_the_content( null, false, $gate_layout_post ), $gate_layout_id );
			$visible_paragraphs   = self::get_visible_paragraphs( $gate_layout_id );
			$inline_fade          = \get_post_meta( $gate_layout_id, 'inline_fade', true );
		} else {
			// Use defaults when layout post doesn't exist.
			$gate_content       .= self::get_default_gate_content();
			$visible_paragraphs  = self::get_layout_meta_default( 'visible_paragraphs' );
			$inline_fade         = self::get_layout_meta_default( 'inline_fade' );
		}

		// Apply inline fade.
		if ( $with_fade && $visible_paragraphs > 0 && $inline_fade ) {
			$gate_content = self::get_inline_fade_html() . $gate_content;
		}

		$gate_content_classes = [ 'newspack-content-gate__gate', 'newspack-content-gate__inline-gate' ];
		// Add a class if the current theme is a block theme.
		if ( self::is_block_theme() ) {
			$gate_content_classes[] = 'is-layout-constrained';
		}

		// Wrap gate in a div for styling.
		$gate_content = '<div class="' . esc_attr( implode( ' ', $gate_content_classes ) ) . '">' . $gate_content . '</div>';
		return $gate_content;
	}

	/**
	 * Whether this request rendered an inline gate with a fade.
	 *
	 * @var bool
	 */
	private static $rendered_inline_fade = false;

	/**
	 * Whether this request printed the script that colours the fade.
	 *
	 * @var bool
	 */
	private static $printed_inline_fade_script = false;

	/**
	 * Get the fade shown over the end of the teaser, above an inline gate.
	 *
	 * The fade ends in `--newspack-content-gate-backdrop`, which the script from
	 * print_inline_fade_script() sets to the colour behind the article. Without
	 * it, the fade ends in the block theme's base colour, then the Newspack UI
	 * surface colour.
	 *
	 * @return string The fade HTML.
	 */
	private static function get_inline_fade_html(): string {
		self::$rendered_inline_fade = true;
		return '<div class="newspack-content-gate__fade" style="pointer-events: none; height: 10em; margin-top: -10em; width: 100%; position: absolute; --newspack-content-gate-fade: var(--newspack-content-gate-backdrop, var(--wp--preset--color--base, var(--newspack-ui-color-surface, Canvas))); background: linear-gradient(180deg, color-mix(in oklab, var(--newspack-content-gate-fade) 0%, transparent) 14%, var(--newspack-content-gate-fade) 76%); max-width: 100%;"></div>';
	}

	/**
	 * Print the script that ends each gate's fade in the colour behind the article.
	 *
	 * No stylesheet knows that colour when it comes from the theme's templates
	 * or from custom CSS, so the script reads it from the page: the background
	 * of the fade's nearest ancestor that has an opaque one, with any
	 * translucent backgrounds in front of it blended in.
	 *
	 * The script is printed in the head, where it sees each fade before the
	 * browser first paints it. It stays out of the gate's markup because that
	 * markup also reaches places that drop the script element and show its
	 * source as text, such as an excerpt passed through wp_kses_post(). A page
	 * that renders a fade without announcing a gate in the head gets the script
	 * in the footer.
	 *
	 * The script reads the colour again when the light or dark scheme changes,
	 * when the page's root elements are restyled, and when the document
	 * receives `newspack-content-gate-fade-update`, which a script that moves
	 * a gate elsewhere in the page has to send.
	 */
	public static function print_inline_fade_script() {
		if ( self::$printed_inline_fade_script ) {
			return;
		}
		$renders_fade = \doing_action( 'wp_head' ) ? self::get_frontend_script_conditions()['enqueue'] : self::$rendered_inline_fade;
		if ( ! $renders_fade ) {
			return;
		}
		self::$printed_inline_fade_script = true;

		$script = <<<'JS'
( function () {
	var fades = document.getElementsByClassName( 'newspack-content-gate__fade' );
	function getBackdrop( fade ) {
		var color = '';
		var layers = [];
		// The fade lies over the teaser, so its backdrop is the one behind the gate, not the gate's own.
		var gate = fade.closest( '.newspack-content-gate__gate' ) || fade;
		for ( var el = gate.parentElement; el && ! color; el = el.parentElement ) {
			var background = window.getComputedStyle( el ).backgroundColor;
			// A colour with an alpha channel is serialized as rgba( r, g, b, a ) or as fn( ... / a ).
			var legacy = background.match( /^rgba\((.+),\s*([\d.]+)\)$/ );
			var translucent = legacy || background.match( /^(.+?)\s*\/\s*([^\s\/)]+)\)$/ );
			// An alpha of `none` counts as zero.
			var alpha = translucent ? parseFloat( translucent[ 2 ] ) || 0 : 0;
			if ( ! translucent ) {
				color = 'transparent' === background ? '' : background;
			} else if ( alpha > 0 ) {
				layers.unshift( [ ( legacy ? 'rgb(' : '' ) + translucent[ 1 ] + ')', 100 * alpha ] );
			}
		}
		// With no opaque background anywhere, the browser's canvas is what shows through.
		if ( ! color && layers.length ) {
			color = 'Canvas';
		}
		// A translucent background shows the one behind it, so blend each over the opaque one, outermost first.
		layers.forEach( function ( layer ) {
			color = 'color-mix(in srgb, ' + layer[ 0 ] + ' ' + layer[ 1 ] + '%, ' + color + ')';
		} );
		return color;
	}
	function update() {
		Array.prototype.forEach.call( fades, function ( fade ) {
			var color = getBackdrop( fade );
			if ( color ) {
				fade.style.setProperty( '--newspack-content-gate-backdrop', color );
			} else {
				fade.style.removeProperty( '--newspack-content-gate-backdrop' );
			}
		} );
	}
	update();
	if ( ! window.MutationObserver ) {
		document.addEventListener( 'DOMContentLoaded', update );
	} else {
		// Colour each fade as the parser adds it, which is before the browser paints it.
		var seen = fades.length;
		var parsing = new MutationObserver( function () {
			if ( fades.length !== seen ) {
				seen = fades.length;
				update();
			}
		} );
		parsing.observe( document.documentElement, { childList: true, subtree: true } );
		document.addEventListener( 'DOMContentLoaded', function () {
			parsing.disconnect();
			update();
			// A script that restyles the page does it through these attributes: the block theme's light and dark
			// switch, or a third-party dark mode.
			var restyling = new MutationObserver( update );
			[ document.documentElement, document.body ].forEach( function ( el ) {
				restyling.observe( el, { attributes: true, attributeFilter: [ 'class', 'style', 'data-theme', 'data-newspack-scheme' ] } );
			} );
		} );
	}
	// A stylesheet that loads after the gate can still set the background.
	window.addEventListener( 'load', update );
	document.addEventListener( 'newspack-content-gate-fade-update', update );
	if ( window.matchMedia ) {
		window.matchMedia( '(prefers-color-scheme: dark)' ).addEventListener( 'change', update );
	}
	// A background that changes with a transition only has its new colour when the transition ends.
	document.addEventListener( 'transitionend', function ( event ) {
		var behindFade = Array.prototype.some.call( fades, function ( fade ) {
			return event.target.contains( fade );
		} );
		if ( behindFade && 'background-color' === event.propertyName ) {
			update();
		}
	} );
} )();
JS;

		\wp_print_inline_script_tag( $script );
	}

	/**
	 * The layout settings that decide how much of a post is free.
	 *
	 * Resolved in one place because a caller that caches a teaser has to key on
	 * exactly what shaped it: these three settings live on the layout post's meta,
	 * and editing them leaves the article's own modified time untouched.
	 * {@see Content_Gate::get_teaser_outside_article()} is that caller.
	 *
	 * @param int $gate_layout_id The gate layout ID.
	 *
	 * @return array{style: string, use_more_tag: mixed, count: int}
	 */
	public static function get_teaser_layout_settings( $gate_layout_id ) {
		// Settings from the layout post, or the defaults when it does not exist.
		if ( \get_post( $gate_layout_id ) ) {
			$style        = \get_post_meta( $gate_layout_id, 'style', true );
			$use_more_tag = \get_post_meta( $gate_layout_id, 'use_more_tag', true );
			$count        = self::get_visible_paragraphs( $gate_layout_id );
		} else {
			$style        = '';
			$use_more_tag = self::get_layout_meta_default( 'use_more_tag' );
			$count        = self::get_layout_meta_default( 'visible_paragraphs' );
		}

		// Default to configured style if not set.
		if ( empty( $style ) ) {
			$style = self::get_layout_meta_default( 'style' );
		}

		return [
			'style'        => $style,
			'use_more_tag' => $use_more_tag,
			'count'        => (int) $count,
		];
	}

	/**
	 * Get the restricted post excerpt based on gate settings.
	 *
	 * @param \WP_Post $post         The post object to get excerpt from.
	 * @param int      $gate_layout_id The gate layout ID.
	 *
	 * @return string Rendered excerpt HTML. Already through the `newspack_gate_content`
	 *                pipeline: callers must not apply that filter again, or blocks get
	 *                re-rendered and shortcodes re-expanded over the rendered output.
	 */
	public static function get_restricted_post_excerpt_for_gate( $post, $gate_layout_id ) {
		$content = $post->post_content;

		[
			'style'        => $style,
			'use_more_tag' => $use_more_tag,
			'count'        => $count,
		] = self::get_teaser_layout_settings( $gate_layout_id );

		// Use <!--more--> as threshold if it exists. Compared against false rather
		// than tested for truth: a post that opens with the tag puts it at offset 0,
		// and "0" is what an author means by "no free preview".
		if ( $use_more_tag && false !== strpos( $content, '<!--more-->' ) ) {
			$content = apply_filters( 'newspack_gate_content', explode( '<!--more-->', $content )[0] );
		} else {
			if ( 0 === $count ) {
				return '';
			}

			$content = apply_filters( 'newspack_gate_content', $content );
			// Split into paragraphs.
			$content = explode( '</p>', $content );
			// Extract the first $x paragraphs only.
			$content = array_slice( $content, 0, $count );
			if ( 'overlay' === $style ) {
				// Append ellipsis to the last paragraph.
				$content[ count( $content ) - 1 ] .= ' [&hellip;]';
			}
			// Rejoin the paragraphs into a single string again.
			$content = \force_balance_tags( \wp_kses_post( implode( '</p>', $content ) . '</p>' ) );
		}
		return $content;
	}

	/**
	 * Get the inline gate content.
	 *
	 * @param int|null $post_id Post ID to resolve the gate layout for. Pass
	 *                          explicitly outside a singular main-query view
	 *                          (e.g. a REST callback); see get_inline_gate_html().
	 * @param bool     $with_fade Whether to apply the layout's fade; see
	 *                            get_inline_gate_content_for_post().
	 * @param bool     $force_inline Render an overlay layout inline; see
	 *                               get_inline_gate_content_for_post().
	 */
	public static function get_inline_gate_content( $post_id = null, $with_fade = true, $force_inline = false ) {
		return self::get_inline_gate_content_for_post( self::get_gate_layout_id( $post_id ), $with_fade, $force_inline );
	}

	/**
	 * Stamp `data-newspack-cta` on paid-intent button anchors in rendered gate HTML.
	 *
	 * NPPD-1887. Applied at the two gate-HTML producers rather than as a filter on
	 * `newspack_gate_content`, because that filter ALSO runs over the restricted
	 * article excerpt (see get_visible_content() above and Metering::…). Stamping
	 * there would let a reader clicking a button in the article body attribute a
	 * later subscription to the gate. Gate content only.
	 *
	 * @param string $html Rendered gate HTML.
	 * @return string
	 */
	private static function annotate_gate_ctas( $html ) {
		if ( ! class_exists( '\Newspack\CTA_Intent_Classifier' ) ) {
			return $html;
		}
		return \Newspack\CTA_Intent_Classifier::annotate_button_anchors( $html );
	}

	/**
	 * Get the inline gate HTML for rendering.
	 *
	 * Resolving the gate layout without an explicit post ID depends on
	 * is_singular() and the queried object, which is only reliable inside a
	 * singular main-query view. Every existing caller runs there and keeps
	 * relying on that default; a caller outside that view (e.g. a REST
	 * callback) must pass $post_id explicitly, or get_gate_layout_id() falls
	 * through to false and get_post( false ) resolves to whatever the global
	 * $post happens to be instead of "no gate layout".
	 *
	 * @param int|null $post_id   Post ID to resolve the gate layout for.
	 * @param bool     $with_fade Whether to apply the layout's fade; see
	 *                            get_inline_gate_content_for_post().
	 * @param bool     $force_inline Render an overlay layout inline; see
	 *                               get_inline_gate_content_for_post().
	 * @return string
	 */
	public static function get_inline_gate_html( $post_id = null, $with_fade = true, $force_inline = false ) {
		return self::annotate_gate_ctas( apply_filters( 'newspack_gate_content', self::get_inline_gate_content( $post_id, $with_fade, $force_inline ) ) );
	}

	/**
	 * Render the overlay gate HTML.
	 *
	 * @param int $gate_post_id The gate post ID.
	 */
	public static function render_overlay_gate_html( $gate_post_id ) {
		$position = \get_post_meta( $gate_post_id, 'overlay_position', true );
		$size     = \get_post_meta( $gate_post_id, 'overlay_size', true );
		// $gate_post_id is the layout ID here despite the name; the preview seam keys off it.
		/** This filter is documented in includes/content-gate/trait-content-gate-layout.php */
		$content = self::annotate_gate_ctas( \apply_filters( 'newspack_gate_content', \apply_filters( 'newspack_gate_layout_content', \get_the_content( null, null, $gate_post_id ), $gate_post_id ) ) );
		?>
		<div class="newspack-content-gate__gate newspack-content-gate__overlay-gate" style="display:none;" data-position="<?php echo \esc_attr( $position ); ?>" data-size="<?php echo \esc_attr( $size ); ?>">
			<div class="newspack-content-gate__overlay-gate__container">
				<div class="newspack-content-gate__overlay-gate__content">
					<?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</div>
			</div>
		</div>
		<?php
	}
}
