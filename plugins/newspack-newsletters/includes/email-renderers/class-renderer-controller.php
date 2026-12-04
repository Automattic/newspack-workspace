<?php
/**
 * Dispatches newsletter rendering between the legacy MJML and WC engines.
 *
 * @package Newspack
 */

namespace Newspack\Newsletters\Email_Renderers;

defined( 'ABSPATH' ) || exit;

/**
 * Single dispatch point for newsletter HTML rendering.
 */
class Renderer_Controller {
	/**
	 * Post meta key recording which engine produced a sent newsletter's HTML.
	 */
	const RENDERER_META = 'newspack_newsletter_renderer';

	/**
	 * Legacy MJML engine. The default for any newsletter without a stamp.
	 */
	const ENGINE_MJML = 'mjml';

	/**
	 * WC (WooCommerce/block) engine.
	 */
	const ENGINE_WC = 'wc';

	/**
	 * Elements whose `width`/`height` attributes are a presentational pixel count.
	 *
	 * On an SVG element the same attribute names are geometry in user units, where a px
	 * unit is legal and a fractional value is meaningful, so rewriting one would move the
	 * drawing. Inline SVG reaches a newsletter through a Custom HTML block. Naming the
	 * elements that take presentational dimensions keeps the pass off everything else.
	 *
	 * @var string[]
	 */
	private const DIMENSION_ELEMENTS = [
		'IMG',
		'TABLE',
		'TD',
		'TH',
		'COL',
		'IFRAME',
		'VIDEO',
		'EMBED',
		'OBJECT',
		'CANVAS',
		'INPUT',
	];

	/**
	 * The newsletter post currently being rendered by render_wc().
	 *
	 * The `woocommerce_email_editor_theme_json` hook provides no post argument and
	 * Renderer::render() does not set global $post, so this static carries the
	 * post explicitly for per-newsletter color injection.
	 *
	 * @var \WP_Post|null
	 */
	private static $rendering_post = null;

	/**
	 * Resolve which engine a post's stored HTML was produced by.
	 * Absence of a stamp means the newsletter predates this feature, so it is MJML.
	 *
	 * @param int $post_id Post ID.
	 * @return string One of self::ENGINE_MJML|self::ENGINE_WC.
	 */
	public static function get_post_renderer( int $post_id ): string {
		$stamp = get_post_meta( $post_id, self::RENDERER_META, true );
		return ( self::ENGINE_WC === $stamp ) ? self::ENGINE_WC : self::ENGINE_MJML;
	}

	/**
	 * Stamp the producing engine on a post (called at send time).
	 *
	 * @param int    $post_id Post ID.
	 * @param string $engine  One of self::ENGINE_MJML|self::ENGINE_WC.
	 * @return void
	 */
	public static function stamp_renderer( int $post_id, string $engine ): void {
		update_post_meta( $post_id, self::RENDERER_META, self::ENGINE_WC === $engine ? self::ENGINE_WC : self::ENGINE_MJML );
	}

	/**
	 * The post currently being rendered by render_wc(), or null when idle.
	 *
	 * @return \WP_Post|null
	 */
	public static function get_rendering_post(): ?\WP_Post {
		return self::$rendering_post;
	}

	/**
	 * Render a newsletter to email-safe HTML via the WC email-editor engine.
	 *
	 * Sets $rendering_post before delegating so the theme.json filter can apply
	 * per-newsletter colors; clears it in a finally block. Returns '' on any
	 * failure (never fatals).
	 *
	 * @param \WP_Post|null $post Newsletter post to render.
	 * @return string Rendered email HTML, or '' on failure.
	 */
	public static function render_wc( ?\WP_Post $post ): string {
		if ( ! $post instanceof \WP_Post || ! class_exists( \Automattic\WooCommerce\EmailEditor\Email_Editor_Container::class ) ) {
			return '';
		}

		// Reset ad-insertion tracking before each render — Ads::$inserted_ads is
		// process-global, so a second render in the same request would silently drop all ads.
		if ( class_exists( '\Newspack_Newsletters\Ads' ) && method_exists( '\Newspack_Newsletters\Ads', 'reset_inserted_ads' ) ) {
			\Newspack_Newsletters\Ads::reset_inserted_ads( $post->ID );
		}

		// Reset the per-render theme.json memoization — it's keyed by post ID and
		// process-global, so a repeated render must rebuild from current meta.
		Editor_Bootstrap::reset_theme_json_cache();
		Nested_Blocks::reset_cache();

		// Apply the newspack_newsletters_newsletter_content filter to inject ad blocks,
		// mirroring what the MJML renderer does. Feed the result to the package via a
		// render-scoped `the_content` filter rather than the object cache — the package
		// re-fetches the post by ID, and swapping the `posts` cache entry (a persistent
		// group) would expose ad content to concurrent requests reading the post mid-render.
		$filtered_content          = (string) apply_filters( 'newspack_newsletters_newsletter_content', $post->post_content, $post );
		$render_post               = clone $post;
		$render_post->post_content = $filtered_content;

		$inject_content = static function ( $content ) use ( $post, $filtered_content ) {
			return ( isset( $GLOBALS['post'] ) && $GLOBALS['post'] instanceof \WP_Post && (int) $GLOBALS['post']->ID === (int) $post->ID )
				? $filtered_content
				: $content;
		};
		add_filter( 'the_content', $inject_content, 0 );

		// Wrap conditional-content blocks in their ESP merge-tag guards, mirroring the MJML
		// path's <mj-raw> conditional wrapping (class-newspack-newsletters-renderer.php). A
		// block carrying conditionalBefore/conditionalAfter is shown/hidden per recipient
		// segment by the ESP; without the wrap the guarded block ships unguarded to everyone.
		//
		// Runs at priority 20 — after the package's own render_block callback (priority 10),
		// which replaces a structural block's content with its composed email table — so the
		// guards wrap the package's final email HTML for the block rather than being discarded.
		$wrap_conditionals = static function ( $block_content, $block ) {
			$attrs = $block['attrs'] ?? [];
			if ( ! empty( $attrs['conditionalBefore'] ) && ! empty( $attrs['conditionalAfter'] ) ) {
				return $attrs['conditionalBefore'] . $block_content . $attrs['conditionalAfter'];
			}
			return $block_content;
		};
		add_filter( 'render_block', $wrap_conditionals, 20, 2 );

		// Rewrite attributes the engine can't read (render-time block supports) before
		// its own preprocessing of each parsed block list. See Block_Normalizer.
		Block_Normalizer::add_hooks();

		// Save/restore so nested render_wc() calls leave the outer post intact.
		$previous             = self::$rendering_post;
		self::$rendering_post = $post;
		// Attribute ad click-tracking to the source newsletter: Click::process_link()
		// reads Newspack_Newsletters_Renderer::$newsletter_id when proxying ad links.
		$previous_newsletter_id                        = \Newspack_Newsletters_Renderer::$newsletter_id;
		\Newspack_Newsletters_Renderer::$newsletter_id = $post->ID;
		try {
			$container = \Automattic\WooCommerce\EmailEditor\Email_Editor_Container::container();
			$renderer  = $container->get( \Automattic\WooCommerce\EmailEditor\Engine\Renderer\Renderer::class );
			// Route the preheader through the legacy resolver for parity: it falls back
			// to a trimmed text version of the newsletter when preview_text meta is empty
			// and strips ESP merge tags, matching the MJML path.
			$preheader = (string) \Newspack_Newsletters_Renderer::get_preview_text( $post );
			$result    = $renderer->render(
				$render_post,
				(string) $post->post_title,
				$preheader,
				(string) get_bloginfo( 'language' ),
				'',
				Editor_Bootstrap::TEMPLATE_SLUG
			);
			if ( ! isset( $result['html'] ) ) {
				return '';
			}
			$html = Full_Bleed_Sections::transform( (string) $result['html'] );
			return self::finalize_html( $html, $post );
		} catch ( \Throwable $e ) {
			\Newspack_Newsletters_Logger::log( 'Email editor: WC render failed — ' . $e->getMessage() );
			return '';
		} finally {
			self::$rendering_post                          = $previous;
			\Newspack_Newsletters_Renderer::$newsletter_id = $previous_newsletter_id;
			remove_filter( 'the_content', $inject_content, 0 );
			remove_filter( 'render_block', $wrap_conditionals, 20 );
			Block_Normalizer::remove_hooks();
		}
	}

	/**
	 * Apply the final send-path post-processing the MJML path bakes into its saved HTML,
	 * so a flag-on newsletter ships with the same link tracking, custom CSS and open pixel.
	 *
	 * @param string   $html Rendered email HTML.
	 * @param \WP_Post $post Newsletter post.
	 * @return string Finalized email HTML.
	 */
	private static function finalize_html( string $html, \WP_Post $post ): string {
		// UTM + click-tracking link rewriting. Ad links are already processed with the
		// ad's own post context inside the ad block renderer (click tracking only proxies
		// ad links); the process_links() dedup skips them on this newsletter-context pass.
		if ( class_exists( '\Newspack_Newsletters_Renderer' ) ) {
			$html = (string) \Newspack_Newsletters_Renderer::process_links( $html, $post );
		}
		$html = self::undecorate_image_links( $html );
		$html = self::integer_dimension_attributes( $html );
		$html = self::inject_custom_css( $html, $post );
		$html = self::inject_tracking_pixel( $html, $post );
		return $html;
	}

	/**
	 * Rewrite every `width`/`height` attribute carrying a px length to a bare integer.
	 *
	 * HTML presentational dimensions are a number of pixels, so the `width="660px"` the
	 * engine writes is invalid. Browsers read the leading number and move on; Outlook's
	 * Word engine discards the value. The NPPD-1975 client review caught this on social
	 * icons in Outlook Windows (classic), where the discarded width left them at their
	 * intrinsic size.
	 *
	 * The engine emits these from several places (the template canvas for the lane, the
	 * width preprocessor for columns and nested blocks, the image renderer), all of them
	 * in the upstream package, so this pass normalizes the finished document.
	 *
	 * The defect is at the package's attribute-write sites, not in how it resolves widths:
	 * `Engine/Renderer/template-canvas.php` writes the lane's `contentSize` straight into
	 * `width`, `Blocks/class-social-links.php` writes the px icon size into both `width`
	 * and `height`, and the group and gallery renderers push `email_attrs['width']` into
	 * table and cell attributes. Fixing it in the width preprocessor is not open to us:
	 * the `"{$width}px"` it writes is also read back as a CSS length, so dropping the unit
	 * there would break the CSS side to fix the attribute side. The package exposes no
	 * post-render HTML filter, which leaves `finalize_html()` as the seam, the same one
	 * `undecorate_image_links()` uses. A document-wide pass is the right shape here because
	 * four renderers write these attributes; a per-block fix would have to be repeated in
	 * each and would miss the lane, which no block renderer owns.
	 *
	 * Delete this pass once the package writes bare integers at those sites and the
	 * `composer.json` pin has moved past that release. Until then a package bump leaves it
	 * in place, where it is a no-op on any attribute already free of a unit.
	 *
	 * Two passes are needed. The tag processor covers the document, but it reads an
	 * `[if mso]` conditional as a single comment token, so the Outlook-only wrappers inside
	 * those comments need a pass of their own. What a conditional holds between its opening
	 * and closing markers is markup, so that pass hands the payload to the same tag processor
	 * and splices the result back between the markers it came from. Reaching into the
	 * conditional's text with a pattern would reach too far: it would also rewrite a dimension
	 * written in visible text or inside another attribute's value, `alt="the width='24px'
	 * lane"` for instance, where nothing is an attribute to begin with.
	 *
	 * Only a px length is rewritten. A bare number, a percentage and any other form are
	 * left alone, and a `width` inside a `style` attribute stays CSS. A PCRE failure in
	 * the conditional pass leaves the document as it stands, because an empty return from
	 * the render path is its failure sentinel.
	 *
	 * @param string $html Email HTML.
	 * @return string
	 */
	public static function integer_dimension_attributes( string $html ): string {
		if ( ! preg_match( '/(?<![\w-])(?:width|height)=["\']?\s*\d+(?:\.\d+)?\s*px/i', $html ) ) {
			return $html;
		}

		$html = self::integer_dimension_tags( $html );

		$normalized = preg_replace_callback(
			'/(<!--\[if\b[^\]]*\]>)(.*?)(<!\[endif\]-->)/is',
			static function ( array $conditional ): string {
				return $conditional[1] . self::integer_dimension_tags( $conditional[2] ) . $conditional[3];
			},
			$html
		);

		return is_string( $normalized ) ? $normalized : $html;
	}

	/**
	 * Rewrite the px dimension attributes on every sized tag in a piece of markup.
	 *
	 * The tag processor reads attributes off tags, so a dimension in text or in another
	 * attribute's value is left where it is. It takes a fragment as readily as a document,
	 * which is what a conditional's payload is: a run of opening tags with their closers in
	 * the conditional at the other end of the block.
	 *
	 * @param string $html Markup, whole or a fragment.
	 * @return string
	 */
	private static function integer_dimension_tags( string $html ): string {
		$processor = new \WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag() ) {
			if ( ! in_array( (string) $processor->get_tag(), self::DIMENSION_ELEMENTS, true ) ) {
				continue;
			}
			foreach ( [ 'width', 'height' ] as $attribute ) {
				$value = $processor->get_attribute( $attribute );
				if ( ! is_string( $value ) || ! preg_match( '/^\s*(\d+(?:\.\d+)?)\s*px\s*$/i', $value, $matches ) ) {
					continue;
				}
				$processor->set_attribute( $attribute, self::dimension_pixels( $matches[1] ) );
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * Floor a px length to the bare integer that fits inside its container.
	 *
	 * Outlook honors these values once they are valid, which makes the conversion rule
	 * load-bearing. The width preprocessor resolves auto columns to two decimals, so
	 * cells rounded up can sum past the lane they sit in, and the Word engine answers an
	 * over-specified row by widening the table or wrapping a cell. Flooring can only ever
	 * land inside the container. A sub-pixel length floors to 1, so the pass never turns
	 * a dimension into an instruction to collapse the element.
	 *
	 * @param string $length Px length: digits with an optional fraction.
	 * @return string
	 */
	private static function dimension_pixels( string $length ): string {
		$pixels = (float) $length;
		$floor  = (int) floor( $pixels );
		if ( $pixels > 0 && $floor < 1 ) {
			$floor = 1;
		}
		return (string) $floor;
	}

	/**
	 * Remove the text-link underline from links that hold only images.
	 *
	 * Links are underlined like text links in the editor (see Theme_Json_Builder), which
	 * the CSS inliner applies to every link. On a link around an image, some email
	 * clients draw that underline as a line under the image.
	 *
	 * @param string $html Email HTML.
	 * @return string
	 */
	private static function undecorate_image_links( string $html ): string {
		if ( false === stripos( $html, 'text-decoration: underline' ) && false === stripos( $html, 'text-decoration:underline' ) ) {
			return $html;
		}
		// First pass: find the links whose content is images only. A link with any text,
		// before or after its image (`<a>Read <img></a>`, `<a><img> Read more</a>`), is a
		// text link and keeps its underline.
		$image_links = [];
		$scan        = new \WP_HTML_Tag_Processor( $html );
		$link_index  = -1;
		$link        = null;
		while ( $scan->next_token() ) {
			$type = $scan->get_token_type();
			if ( '#text' === $type ) {
				// A failed match (invalid UTF-8) counts as text, so the link keeps its underline.
				if ( null !== $link && 0 !== preg_match( '/[^\s\x{00A0}]/u', $scan->get_modifiable_text() ) ) {
					$link['text'] = true;
				}
				continue;
			}
			if ( '#tag' !== $type ) {
				continue;
			}
			$tag = $scan->get_tag();
			if ( 'A' === $tag && $scan->is_tag_closer() ) {
				if ( null !== $link && $link['image'] && ! $link['text'] ) {
					$image_links[ $link['index'] ] = true;
				}
				$link = null;
			} elseif ( 'A' === $tag ) {
				++$link_index;
				$link = preg_match( '/text-decoration:\s*underline/i', (string) $scan->get_attribute( 'style' ) )
					? [
						'index' => $link_index,
						'image' => false,
						'text'  => false,
					]
					: null;
			} elseif ( 'IMG' === $tag && null !== $link ) {
				$link['image'] = true;
			}
		}
		if ( empty( $image_links ) ) {
			return $html;
		}

		// Second pass: rewrite those links.
		$processor  = new \WP_HTML_Tag_Processor( $html );
		$link_index = -1;
		while ( $processor->next_tag( 'a' ) ) {
			++$link_index;
			if ( isset( $image_links[ $link_index ] ) ) {
				$style = (string) $processor->get_attribute( 'style' );
				$processor->set_attribute( 'style', (string) preg_replace( '/text-decoration:\s*underline/i', 'text-decoration: none', $style ) );
			}
		}
		return $processor->get_updated_html();
	}

	/**
	 * Inject the newsletter's custom_css meta into the email <head>, mirroring the MJML
	 * template which appends custom_css to its <style> block (and esc_html()s it).
	 *
	 * @param string   $html Email HTML.
	 * @param \WP_Post $post Newsletter post.
	 * @return string
	 */
	private static function inject_custom_css( string $html, \WP_Post $post ): string {
		$custom_css = (string) \get_post_meta( $post->ID, 'custom_css', true );
		if ( '' === trim( $custom_css ) ) {
			return $html;
		}
		$style = '<style type="text/css">' . \esc_html( $custom_css ) . '</style>';
		$pos   = stripos( $html, '</head>' );
		if ( false !== $pos ) {
			// substr_replace (not preg) so a `$`/`\` in the CSS isn't read as a backreference.
			return substr_replace( $html, $style . '</head>', $pos, strlen( '</head>' ) );
		}
		return $style . $html;
	}

	/**
	 * Inject the open-tracking pixel before </body> when tracking is enabled, mirroring
	 * the MJML path's newspack_newsletters_editor_mjml_body hook.
	 *
	 * @param string   $html Email HTML.
	 * @param \WP_Post $post Newsletter post.
	 * @return string
	 */
	private static function inject_tracking_pixel( string $html, \WP_Post $post ): string {
		if ( ! class_exists( '\Newspack_Newsletters\Tracking\Pixel' ) ) {
			return $html;
		}
		$pixel = \Newspack_Newsletters\Tracking\Pixel::get_pixel_markup( $post->ID );
		if ( '' === $pixel ) {
			return $html;
		}
		$pos = stripos( $html, '</body>' );
		if ( false !== $pos ) {
			return substr_replace( $html, $pixel . '</body>', $pos, strlen( '</body>' ) );
		}
		return $html . $pixel;
	}

	/**
	 * Resolve which engine should render new newsletters right now.
	 *
	 * @return string self::ENGINE_WC when the WC renderer flag is on, else self::ENGINE_MJML.
	 */
	public static function active_engine(): string {
		return Feature_Flag::is_enabled() ? self::ENGINE_WC : self::ENGINE_MJML;
	}
}
