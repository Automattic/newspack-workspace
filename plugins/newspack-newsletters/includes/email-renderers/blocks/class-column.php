<?php
/**
 * Newspack override of the WC email-editor core/column renderer.
 *
 * Writes a valid vertical alignment for vertically centered columns, and tags the
 * cell that carries the columns gap.
 *
 * @package Newspack
 */

namespace Newspack\Newsletters\Email_Renderers\Blocks;

use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Rendering_Context;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Column as Package_Column;
use Newspack\Newsletters\Email_Renderers\Block_Normalizer;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a core/column block with email-safe vertical alignment.
 *
 * Extending the package's renderer also inherits its no-op `add_spacer()`: columns
 * must not be spacer-wrapped.
 */
class Column extends Package_Column {
	/**
	 * Block vertical alignments mapped to their table-cell `vertical-align` value. The
	 * package writes the block value straight into CSS, and `center` isn't a valid
	 * `vertical-align`: Chrome drops it and falls back to `middle`, but Firefox (and
	 * email clients that are stricter still) align the cell on its baseline, which drops
	 * text beside a block-level image to the bottom of the row.
	 */
	const VERTICAL_ALIGN = [
		'top'    => 'top',
		'center' => 'middle',
		'bottom' => 'bottom',
	];

	/**
	 * Render the column with a valid vertical alignment.
	 *
	 * @param string            $block_content     Block content.
	 * @param array             $parsed_block      Parsed block.
	 * @param Rendering_Context $rendering_context Rendering context.
	 * @return string
	 */
	protected function render_content( string $block_content, array $parsed_block, Rendering_Context $rendering_context ): string {
		$valign = self::VERTICAL_ALIGN[ $parsed_block['attrs']['verticalAlignment'] ?? '' ] ?? null;
		if ( null !== $valign ) {
			$parsed_block['attrs']['verticalAlignment'] = $valign;
		}
		$html = parent::render_content( $block_content, $parsed_block, $rendering_context );
		if ( ! empty( $parsed_block['attrs'][ Block_Normalizer::GAP_ATTR ] ) ) {
			$html = self::mark_gap_padding( $html );
		}
		return null === $valign ? $html : self::add_valign( $html, $valign );
	}

	/**
	 * Tag the cell that holds the column's padding when that padding carries the
	 * columns gap, so the email's phone styles can drop it once columns stack.
	 *
	 * @param string $html Rendered column HTML.
	 * @return string
	 */
	private static function mark_gap_padding( string $html ): string {
		$processor = new \WP_HTML_Tag_Processor( $html );
		if ( $processor->next_tag(
			[
				'tag_name'   => 'table',
				'class_name' => 'email-block-column-content',
			]
		) && $processor->next_tag( 'td' ) ) {
			$processor->add_class( Block_Normalizer::GAP_CLASS );
		}
		return $processor->get_updated_html();
	}

	/**
	 * Set the `valign` attribute on the column cell, which email clients that strip CSS
	 * still honor.
	 *
	 * @param string $html   Rendered column HTML.
	 * @param string $valign `top`, `middle` or `bottom`.
	 * @return string
	 */
	private static function add_valign( string $html, string $valign ): string {
		$processor = new \WP_HTML_Tag_Processor( $html );
		if ( $processor->next_tag(
			[
				'tag_name'   => 'td',
				'class_name' => 'email-block-column',
			]
		) ) {
			$processor->set_attribute( 'valign', $valign );
		}
		return $processor->get_updated_html();
	}
}

// Self-register via the blocks/ glob.
\Newspack\Newsletters\Email_Renderers\Block_Renderer_Registry::add( 'core/column', Column::class );
