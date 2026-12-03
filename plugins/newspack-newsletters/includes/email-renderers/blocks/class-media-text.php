<?php
/**
 * Newspack override of the WC email-editor rendering of core/media-text.
 *
 * The media image arrives at its intrinsic size, `width="1200" height="800"`, inside a cell declared at 50%. Outlook Windows (classic) honors the attribute and ignores the `max-width`, so the image renders at 1200px and widens the row around it.
 *
 * The cell the image sits in already declares the width it should take, so this override
 * hands the package's finished markup to `Image_Sizing`, which reads that back and writes
 * it onto the image as a pixel width the Word engine will use.
 *
 * This leans on the package declaring the image cell's width as a percentage in a `style`
 * attribute. A bump that moved those cells to a `width` attribute or to px would make the
 * sizing pass a no-op and bring the Outlook defect back with nothing to show for it, so the
 * end-to-end tests in `tests/email-renderers/test-wc-renderer-image-sizing.php` assert the
 * rendered widths and are what catches it.
 *
 * @package Newspack
 */

namespace Newspack\Newsletters\Email_Renderers\Blocks;

use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Rendering_Context;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Media_Text as Package_Media_Text;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Styles_Helper;
use Newspack\Newsletters\Email_Renderers\Image_Sizing;
use Newspack\Newsletters\Email_Renderers\Nested_Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Renders core/media-text with its images sized to their cells.
 */
class Media_Text extends Package_Media_Text {

	/**
	 * Render the block, then size its images.
	 *
	 * @param string            $block_content     Block content.
	 * @param array             $parsed_block      Parsed block.
	 * @param Rendering_Context $rendering_context Rendering context.
	 * @return string
	 */
	protected function render_content( string $block_content, array $parsed_block, Rendering_Context $rendering_context ): string {
		$html = parent::render_content( $block_content, $parsed_block, $rendering_context );

		// The engine's own width for this block instance, falling back to the email's layout
		// width, which `parse_value()` returns as an integer once it drops the unit. The
		// theme's variable values go with it, so preset padding comes off in px.
		$block_width = Image_Sizing::block_width(
			$parsed_block,
			(int) Styles_Helper::parse_value( $rendering_context->get_layout_width_without_padding() ),
			Nested_Blocks::variables_map()
		);

		return Image_Sizing::size_cells( $html, $block_width );
	}
}

// Self-register via the blocks/ glob.
\Newspack\Newsletters\Email_Renderers\Block_Renderer_Registry::add( 'core/media-text', Media_Text::class );
