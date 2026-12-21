/**
 * WordPress dependencies
 */
import { addFilter } from '@wordpress/hooks';
import { createHigherOrderComponent } from '@wordpress/compose';
import { useSelect } from '@wordpress/data';
import { store as blockEditorStore } from '@wordpress/block-editor';

/**
 * Internal dependencies
 */
import { getBlockGridSpans, withGridSpan } from './spans';

type BlockListBlockProps = {
	name: string;
	clientId: string;
	wrapperProps?: { style?: Record< string, unknown >; [ key: string ]: unknown };
	[ key: string ]: unknown;
};

type BlockEditorSelectors = {
	getBlocks: ( clientId: string ) => Array< { clientId: string; name: string; attributes: Record< string, unknown > } >;
	getBlockRootClientId: ( clientId: string ) => string | null;
	getBlockName: ( clientId: string ) => string | null;
};

const ColumnGrid = ( { BlockListBlock, ...props }: BlockListBlockProps & { BlockListBlock: React.ComponentType< BlockListBlockProps > } ) => {
	const span = useSelect(
		select => {
			const { getBlocks, getBlockRootClientId, getBlockName } = select( blockEditorStore ) as unknown as BlockEditorSelectors;
			const rootClientId = getBlockRootClientId( props.clientId );
			if ( ! rootClientId || getBlockName( rootClientId ) !== 'core/columns' ) {
				return 0;
			}
			const siblings = getBlocks( rootClientId );
			const spans = getBlockGridSpans( siblings );
			const index = siblings.findIndex( block => block.clientId === props.clientId );
			return spans && index > -1 ? spans[ index ] : 0;
		},
		[ props.clientId ]
	);
	return <BlockListBlock { ...props } wrapperProps={ span ? withGridSpan( props.wrapperProps, span ) : props.wrapperProps } />;
};

declare global {
	interface Window {
		newspackBlockThemeColumnsGrid?: { enabled?: boolean };
	}
}

if ( window.newspackBlockThemeColumnsGrid?.enabled !== false ) {
	addFilter(
		'editor.BlockListBlock',
		'newspack-block-theme/columns-grid',
		createHigherOrderComponent( ( BlockListBlock: React.ComponentType< BlockListBlockProps > ) => {
			return ( props: BlockListBlockProps ) => {
				if ( props.name === 'core/column' ) {
					return <ColumnGrid { ...props } BlockListBlock={ BlockListBlock } />;
				}
				return <BlockListBlock { ...props } />;
			};
		}, 'withColumnsGrid' )
	);
}
