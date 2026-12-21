export const ITEM_BLOCK = 'newspack-blocks/content-loop-item';

type CanInsertSelectors = {
	getBlock: ( clientId: string ) => { name: string; innerBlocks?: { name: string }[] } | null;
	getBlockParentsByBlockName: ( clientId: string, blockName: string ) => string[];
};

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
 * `allowedBlocks` list on the item only covers its direct children. A loop
 * holds one item template, so a second one, inserted or duplicated, is refused.
 */
export const canInsertInItem = (
	canInsert: boolean,
	blockType: { name: string },
	rootClientId: string | undefined,
	selectors: CanInsertSelectors
): boolean => {
	if ( ! canInsert ) {
		return false;
	}
	if ( blockType.name === ITEM_BLOCK && rootClientId ) {
		return ! selectors.getBlock( rootClientId )?.innerBlocks?.some( block => block.name === ITEM_BLOCK );
	}
	if ( ! isInItem( rootClientId, selectors ) ) {
		return true;
	}
	const allowed = getAllowedBlocks();
	return ! allowed.length || allowed.includes( blockType.name );
};
