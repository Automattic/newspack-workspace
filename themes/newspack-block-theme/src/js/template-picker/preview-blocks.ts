/**
 * WordPress dependencies
 */
import { createBlock, parse } from '@wordpress/blocks';
import type { Block } from '@wordpress/blocks';

const MAX_DEPTH = 5;

/**
 * Parse a template for its preview. Template parts are inlined as groups, so
 * blocks the post editor doesn't register can be dropped from them too instead
 * of previewing as warnings.
 *
 * @param content     Serialized template content.
 * @param partsBySlug Serialized template part content, keyed by slug.
 * @return Blocks to preview.
 */
export function getPreviewBlocks( content: string, partsBySlug: Record< string, string > ): Block[] {
	const prepare = ( blocks: Block[], depth: number ): Block[] =>
		blocks.flatMap( block => {
			if ( block.name === 'core/missing' ) {
				return [];
			}
			if ( block.name === 'core/template-part' ) {
				const partContent = partsBySlug[ block.attributes.slug as string ];
				if ( partContent === undefined || depth >= MAX_DEPTH ) {
					return [];
				}
				return [
					createBlock(
						'core/group',
						{ tagName: block.attributes.tagName || 'div', className: block.attributes.className, layout: block.attributes.layout },
						prepare( parse( partContent ), depth + 1 )
					),
				];
			}
			return [ { ...block, innerBlocks: prepare( block.innerBlocks, depth ) } ];
		} );
	return prepare( parse( content ), 0 );
}
