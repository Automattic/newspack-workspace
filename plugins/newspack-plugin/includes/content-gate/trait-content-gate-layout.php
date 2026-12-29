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
	 * Whether a layout belongs to the gate that refused the reader the page being viewed.
	 *
	 * Tells that gate's layout from any other on the page (a preview, a second gate
	 * rendered by a third party). Holds for a gated post and for a gated archive.
	 *
	 * @param int $gate_layout_id The gate layout ID.
	 *
	 * @return bool
	 */
	public static function is_refusing_layout( int $gate_layout_id ): bool {
		$archive_gate = Content_Restriction_Control::get_archive_gate();
		return $gate_layout_id === (int) ( $archive_gate['gate_layout_id'] ?? self::get_gate_layout_id() );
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
	 *                             applies to whatever sits right above the gate,
	 *                             so a gate printed without a teaser turns it off.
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
		// so an overlay layout carries the meta default.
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

		$gate_content_classes = [ 'newspack-content-gate__gate', 'newspack-content-gate__inline-gate' ];
		// The class sits on the gate, because the teaser has no wrapper of its own: the
		// stylesheet fades the element right before a gate that carries it.
		if ( $with_fade && $visible_paragraphs > 0 && $inline_fade ) {
			$gate_content_classes[] = 'newspack-content-gate--with-fade';
		}
		// Add a class if the current theme is a block theme.
		if ( self::is_block_theme() ) {
			$gate_content_classes[] = 'is-layout-constrained';
		}

		// Wrap gate in a div for styling.
		$gate_content = '<div class="' . esc_attr( implode( ' ', $gate_content_classes ) ) . '">' . $gate_content . '</div>';
		return $gate_content;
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
			/**
			 * Filters content rendered by a content gate: a gate's own layout, or the
			 * article its teaser is cut from.
			 *
			 * @param string   $content The content.
			 * @param \WP_Post $post    The article, passed only when rendering its teaser.
			 */
			$content = apply_filters( 'newspack_gate_content', explode( '<!--more-->', $content )[0], $post );
		} else {
			if ( 0 === $count ) {
				return '';
			}

			/** This filter is documented in includes/content-gate/trait-content-gate-layout.php */
			$content = apply_filters( 'newspack_gate_content', $content, $post );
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
				<?php // Flow, not constrained: the same block spacing, without the content-width limit. ?>
				<div class="newspack-content-gate__overlay-gate__content<?php echo self::is_block_theme() ? ' is-layout-flow' : ''; ?>">
					<?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</div>
			</div>
		</div>
		<?php
	}
}
