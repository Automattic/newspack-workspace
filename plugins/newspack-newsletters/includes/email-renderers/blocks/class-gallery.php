<?php
/**
 * Newspack override of the WC email-editor rendering of core/gallery.
 *
 * Gallery images arrive with no `width` or `height` attribute, held only by
 * `max-width: 100%`, which Outlook Windows (classic) does not apply, so they render at
 * their source file's width there.
 *
 * The cell each image sits in already declares the width it should take, so this
 * override hands the package's finished markup to `Image_Sizing`, which reads that back
 * and writes it onto the image as a pixel width the Word engine will use.
 *
 * This leans on the package declaring the image cells' widths as percentages. A bump
 * that moved them to px would make the pass a no-op, so the end-to-end tests in
 * `tests/email-renderers/test-wc-renderer-image-sizing.php` assert the rendered widths.
 *
 * @package Newspack
 */

namespace Newspack\Newsletters\Email_Renderers\Blocks;

use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Rendering_Context;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Gallery as Package_Gallery;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Styles_Helper;
use Newspack\Newsletters\Email_Renderers\Image_Sizing;
use Newspack\Newsletters\Email_Renderers\Nested_Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Renders core/gallery with its images sized to their cells.
 */
class Gallery extends Package_Gallery {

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

		// Core's gallery CSS stretches a cropped image to its slot (`width: 100%`), and shows
		// an uncropped one at its own size, so the email does the same. Cropping is on unless
		// the author turned it off.
		$crop = false !== ( $parsed_block['attrs']['imageCrop'] ?? true );

		return Image_Sizing::size_cells( $html, $block_width, $crop, $crop ? [] : Image_Sizing::source_widths( $parsed_block ) );
	}
}

// Self-register via the blocks/ glob.
\Newspack\Newsletters\Email_Renderers\Block_Renderer_Registry::add( 'core/gallery', Gallery::class );
