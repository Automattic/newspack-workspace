<?php
/**
 * Newspack override of the WC email-editor core/media-text renderer.
 *
 * Tags the block so the email's phone styles stack its media and text, which the
 * package's fixed two-cell table never does.
 *
 * @package Newspack
 */

namespace Newspack\Newsletters\Email_Renderers\Blocks;

use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Rendering_Context;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Media_Text as Package_Media_Text;
use Newspack\Newsletters\Email_Renderers\Block_Normalizer;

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
 * Two known deviations from vanilla WordPress, both deliberate:
 *
 * - When the media sits on the right, WP still stacks the media above the text,
 *   while this keeps document order and puts the text first. Reordering table
 *   cells needs either duplicated markup or direction tricks that cost more than
 *   the ordering is worth here.
 * - Stacked, both halves sit flush to the email gutter. WP keeps an 8% inset on
 *   the text half and only the media goes flush. The block already sits inside
 *   the email's own gutter, so a further 8% each side takes about 50px off a
 *   327px column on a phone, and columns in this renderer already stack flush.
 *   Matching how the rest of the email stacks was judged to matter more here
 *   than matching core's proportions.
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
		return self::should_stack( $parsed_block ) ? self::mark_stackable( $html ) : $html;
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
	 * @param string $html Rendered media-text HTML.
	 * @return string
	 */
	public static function mark_stackable( string $html ): string {
		$processor = new \WP_HTML_Tag_Processor( $html );
		if ( $processor->next_tag(
			[
				'tag_name'   => 'table',
				'class_name' => 'email-block-media-text',
			]
		) ) {
			$processor->add_class( Block_Normalizer::STACK_CLASS );
		}
		return $processor->get_updated_html();
	}
}

// Self-register via the blocks/ glob.
\Newspack\Newsletters\Email_Renderers\Block_Renderer_Registry::add( 'core/media-text', Media_Text::class );
