/**
 * WordPress dependencies
 */
import { getBlockType } from '@wordpress/blocks';

export const ITEM_BLOCK = 'newspack-blocks/content-loop-item';

type TemplateEntry = [ string, Record< string, unknown >? ];

type CanInsertSelectors = {
	getBlock: ( clientId: string ) => { name: string } | null;
	getBlockParentsByBlockName: ( clientId: string, blockName: string ) => string[];
};

const DEFAULT_TEMPLATE: TemplateEntry[] = [
	[ 'core/post-featured-image' ],
	[ 'core/post-title', { isLink: true } ],
	[ 'newspack/byline' ],
	[ 'core/post-date', { metadata: { bindings: { datetime: { source: 'core/post-data', args: { field: 'date' } } } } } ],
];

export const getAllowedBlocks = (): string[] => window.newspack_content_blocks_data?.content_loop_allowed_blocks ?? [];

const isInItem = ( rootClientId: string | undefined, { getBlock, getBlockParentsByBlockName }: CanInsertSelectors ): boolean => {
	if ( ! rootClientId ) {
		return false;
	}
	return getBlock( rootClientId )?.name === ITEM_BLOCK || getBlockParentsByBlockName( rootClientId, ITEM_BLOCK ).length > 0;
};

/**
 * Filter for `blockEditor.__unstableCanInsertBlockType`: inside an item
 * template, at any depth, only the allowed blocks may be inserted. An
 * `allowedBlocks` list on the item only covers its direct children.
 */
export const canInsertInItem = (
	canInsert: boolean,
	blockType: { name: string },
	rootClientId: string | undefined,
	selectors: CanInsertSelectors
): boolean => {
	if ( ! canInsert || ! isInItem( rootClientId, selectors ) ) {
		return canInsert;
	}
	const allowed = getAllowedBlocks();
	return ! allowed.length || allowed.includes( blockType.name );
};

/**
 * Layout a new item template starts with, without blocks this site lacks.
 */
export const getItemTemplate = (): TemplateEntry[] => {
	const allowed = getAllowedBlocks();
	return DEFAULT_TEMPLATE.filter( ( [ name ] ) => Boolean( getBlockType( name ) ) && ( ! allowed.length || allowed.includes( name ) ) );
};
