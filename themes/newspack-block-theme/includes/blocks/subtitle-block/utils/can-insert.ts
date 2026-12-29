/**
 * WordPress dependencies
 */
import { select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import metadata from '../block.json';

const LOOP_BLOCKS = [ 'newspack-blocks/content-loop-item', 'core/post-template' ];

const TEMPLATE_POST_TYPES = [ 'wp_template', 'wp_template_part', 'wp_block' ];

type CanInsertSelectors = {
	getBlock: ( clientId: string ) => { name: string } | null;
	getBlockParentsByBlockName: ( clientId: string, blockNames: string[] ) => string[];
};

/**
 * Filter for `blockEditor.__unstableCanInsertBlockType`: a template, template
 * part or pattern takes the subtitle anywhere, and any other content only inside
 * a loop, at any depth. Blocks already saved elsewhere are not affected.
 */
export const canInsertSubtitle = (
	canInsert: boolean,
	blockType: { name: string },
	rootClientId: string | undefined,
	{ getBlock, getBlockParentsByBlockName }: CanInsertSelectors
): boolean => {
	if ( ! canInsert || blockType.name !== metadata.name ) {
		return canInsert;
	}
	const editor = select( 'core/editor' ) as unknown as { getCurrentPostType: () => string | null } | undefined;
	if ( TEMPLATE_POST_TYPES.includes( editor?.getCurrentPostType() ?? '' ) ) {
		return true;
	}
	if ( ! rootClientId ) {
		return false;
	}
	return LOOP_BLOCKS.includes( getBlock( rootClientId )?.name ?? '' ) || getBlockParentsByBlockName( rootClientId, LOOP_BLOCKS ).length > 0;
};
