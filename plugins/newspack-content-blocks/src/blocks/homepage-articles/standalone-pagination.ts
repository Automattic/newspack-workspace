/**
 * WordPress dependencies
 */
import { addFilter } from '@wordpress/hooks';
import { select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { getContextualEditorSupport } from './utils';

export const PAGINATION_BLOCK = 'core/query-pagination';

type BlockSettings = { ancestor?: string[] } & Record< string, unknown >;

type InsertionSelectors = {
	getBlock: ( clientId: string ) => { name: string } | null;
	getBlockParentsByBlockName: ( clientId: string, blockName: string ) => string[];
};

/**
 * Let the Pagination block leave the Query Loop. Where it may go instead is
 * decided at insertion time by canInsertPagination(), since the editor's post
 * type isn't known yet when core registers its blocks.
 *
 * @param settings Block settings.
 * @param name     Block name.
 */
export const liftPaginationAncestor = ( settings: BlockSettings, name: string ): BlockSettings => {
	if ( PAGINATION_BLOCK !== name || ! settings.ancestor ) {
		return settings;
	}
	return { ...settings, ancestor: undefined };
};

/**
 * Whether a Pagination block may be inserted: inside a Query Loop anywhere, as
 * core allows, and elsewhere only in a template-like editor, where it pages the
 * archive's contextual Content Loop blocks.
 *
 * @param canInsert    Whether the editor would allow the insertion.
 * @param blockType    Block type being inserted.
 * @param rootClientId Client ID of the block it would be inserted into.
 * @param selectors    Selectors of the editor's registry.
 * @param postType     Post type being edited.
 */
export const canInsertPagination = (
	canInsert: boolean,
	blockType: { name?: string } | undefined,
	rootClientId: string | null | undefined,
	selectors: InsertionSelectors,
	postType: string | null | undefined
): boolean => {
	if ( ! canInsert || PAGINATION_BLOCK !== blockType?.name ) {
		return canInsert;
	}
	if ( rootClientId ) {
		if ( 'core/query' === selectors.getBlock( rootClientId )?.name ) {
			return true;
		}
		if ( selectors.getBlockParentsByBlockName( rootClientId, 'core/query' ).length > 0 ) {
			return true;
		}
	}
	return getContextualEditorSupport( postType ).isTemplateContext;
};

const getCurrentPostType = (): string | null | undefined =>
	( select( 'core/editor' ) as { getCurrentPostType?: () => string | null } | undefined )?.getCurrentPostType?.();

addFilter( 'blocks.registerBlockType', 'newspack-blocks/standalone-pagination', liftPaginationAncestor );
addFilter(
	'blockEditor.__unstableCanInsertBlockType',
	'newspack-blocks/standalone-pagination',
	( canInsert: boolean, blockType: { name?: string }, rootClientId: string | null | undefined, selectors: InsertionSelectors ) =>
		canInsertPagination( canInsert, blockType, rootClientId, selectors, getCurrentPostType() )
);
