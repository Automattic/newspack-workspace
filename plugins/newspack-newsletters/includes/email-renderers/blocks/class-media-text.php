<?php
/**
 * Newspack override of the WC email-editor core/media-text renderer.
 *
 * Tags the block so the email's phone styles stack its media and text, which the
 * package's fixed two-cell table never does, and gives its images the pixel width
 * of their cells and a height in proportion, which Outlook Windows (classic) needs.
 * The package leaves the height off when the block saved no dimensions.
 *
 * The sizing leans on the package declaring the image cell's width as a percentage
 * in a `style` attribute. The end-to-end tests in
 * `tests/email-renderers/test-wc-renderer-image-sizing.php` assert the rendered
 * widths and catch a package bump that moves them.
 *
 * @package Newspack
 */

namespace Newspack\Newsletters\Email_Renderers\Blocks;

use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Rendering_Context;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Media_Text as Package_Media_Text;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Styles_Helper;
use Newspack\Newsletters\Email_Renderers\Block_Normalizer;
use Newspack\Newsletters\Email_Renderers\Image_Renditions;
use Newspack\Newsletters\Email_Renderers\Image_Sizing;
use Newspack\Newsletters\Email_Renderers\Nested_Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a core/media-text block that stacks on phones.
 *
 * The package renders the block as a table whose two cells carry inline percentage
 * widths, so media and text stay side by side at every width: on a 375px screen
 * each half lands at about 164px, leaving the text column around 111px of usable
 * space. WordPress stacks the block when `isStackedOnMobile` is set, which is the
 * default, and the `is-stacked-on-mobile` class is carried into the email with no
 * rule behind it.
 *
 * This subclass tags the wrapper table so `Block_Normalizer`'s phone styles can
 * stack it, the same split the columns gap uses: the override marks the markup,
 * the normalizer emits the rule.
 *
 * Stacked, the media goes above the text, as in WordPress, whichever side the media
 * takes when the two sit together. The package orders its two cells from the block's
 * `mediaPosition` and emits the text first whenever that resolves to `right`, so
 * those blocks carry a second marker and the phone rule lays their row out bottom to
 * top. See is_text_first() for when that bites, which is wider than it looks.
 *
 * One known deviation from vanilla WordPress, deliberate: stacked, both halves sit
 * flush to the email gutter, where WP keeps an 8% inset on the text half and only
 * the media goes flush. The block already sits inside the email's own gutter, so a
 * further 8% each side takes about 50px off a 327px column on a phone, and columns
 * in this renderer already stack flush. Matching how the rest of the email stacks
 * was judged to matter more here than matching core's proportions.
 */
class Media_Text extends Package_Media_Text {
	/**
	 * Render the block, tagging it for stacking when the block asks for it.
	 *
	 * @param string            $block_content     Block content.
	 * @param array             $parsed_block      Parsed block.
	 * @param Rendering_Context $rendering_context Rendering context.
	 * @return string
	 */
	protected function render_content( string $block_content, array $parsed_block, Rendering_Context $rendering_context ): string {
		$html = parent::render_content( $block_content, $parsed_block, $rendering_context );

		// Size the images to their cells for Outlook, which honors the intrinsic `width`
		// attribute over `max-width`. The block's width falls back to the email's layout
		// width; the theme's variable values go with it, so preset padding comes off in px.
		$block_width = Image_Sizing::block_width(
			$parsed_block,
			(int) Styles_Helper::parse_value( $rendering_context->get_layout_width_without_padding() ),
			Nested_Blocks::variables_map()
		);
		$html        = Image_Sizing::size_cells( $html, $block_width );

		// The block records no image size, so core renders it `size-full` and the markup
		// carries the whole upload however narrow the cell. Serve the rendition that covers
		// the width the sizing pass just wrote.
		$html = Image_Renditions::downsize( $html );

		if ( ! self::should_stack( $parsed_block ) ) {
			return $html;
		}
		return self::mark_stackable( $html, self::is_text_first( $parsed_block, $rendering_context ) );
	}

	/**
	 * Whether the package put this block's text half before its media half.
	 *
	 * The package reads `mediaPosition` and falls back to the email's start side,
	 * which is `right` in a right-to-left email, then emits the text cell first
	 * whenever that resolves to `right`. WordPress writes the attribute only when
	 * it differs from `left`, so in a right-to-left email every block that leaves
	 * the position alone takes the fallback and comes out text-first. So in a
	 * right-to-left email the marker this drives is the common case.
	 *
	 * @param array             $parsed_block      Parsed block.
	 * @param Rendering_Context $rendering_context Rendering context.
	 * @return boolean
	 */
	public static function is_text_first( array $parsed_block, Rendering_Context $rendering_context ): bool {
		return 'right' === ( $parsed_block['attrs']['mediaPosition'] ?? $rendering_context->get_start_side() );
	}

	/**
	 * Whether this block stacks on phones.
	 *
	 * WordPress defaults `isStackedOnMobile` to true and writes the attribute only
	 * when the author turns stacking off, so a missing attribute means stack. An
	 * explicit false is the only opt-out; anything else is read as the default.
	 *
	 * @param array $parsed_block Parsed block.
	 * @return boolean
	 */
	public static function should_stack( array $parsed_block ): bool {
		return false !== ( $parsed_block['attrs']['isStackedOnMobile'] ?? true );
	}

	/**
	 * Add the stacking class to the block's wrapper table.
	 *
	 * Returns the HTML unchanged when the wrapper table isn't found, so a package
	 * markup change degrades to the current side-by-side rendering rather than
	 * producing a broken block.
	 *
	 * @param string  $html    Rendered media-text HTML.
	 * @param boolean $reverse Whether the halves were emitted text-first, so the
	 *                         stacked row has to lay them out bottom to top.
	 * @return string
	 */
	public static function mark_stackable( string $html, bool $reverse = false ): string {
		$processor = new \WP_HTML_Tag_Processor( $html );
		if ( $processor->next_tag(
			[
				'tag_name'   => 'table',
				'class_name' => 'email-block-media-text',
			]
		) ) {
			$processor->add_class( Block_Normalizer::STACK_CLASS );
			if ( $reverse ) {
				$processor->add_class( Block_Normalizer::STACK_REVERSE_CLASS );
			}
		}
		return $processor->get_updated_html();
	}
}

// Self-register via the blocks/ glob.
\Newspack\Newsletters\Email_Renderers\Block_Renderer_Registry::add( 'core/media-text', Media_Text::class );
