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
import { getBlockGridSpans, GRID_CLASS, SPAN_CLASS_PREFIX } from './spans';

type BlockListBlockProps = {
	name: string;
	clientId: string;
	className?: string;
	[ key: string ]: unknown;
};

type BlockEditorSelectors = {
	getBlocks: ( clientId: string ) => Array< { clientId: string; name: string; attributes: Record< string, unknown > } >;
	getBlockRootClientId: ( clientId: string ) => string | null;
	getBlockName: ( clientId: string ) => string | null;
};

const withClass = ( className: string | undefined, extra: string ) => ( className ? `${ className } ${ extra }` : extra );

const ColumnsGrid = ( { BlockListBlock, ...props }: BlockListBlockProps & { BlockListBlock: React.ComponentType< BlockListBlockProps > } ) => {
	const isGrid = useSelect(
		select => {
			const { getBlocks } = select( blockEditorStore ) as unknown as BlockEditorSelectors;
			return getBlockGridSpans( getBlocks( props.clientId ) ) !== null;
		},
		[ props.clientId ]
	);
	return <BlockListBlock { ...props } className={ isGrid ? withClass( props.className, GRID_CLASS ) : props.className } />;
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
	return <BlockListBlock { ...props } className={ span ? withClass( props.className, `${ SPAN_CLASS_PREFIX }${ span }` ) : props.className } />;
};

addFilter(
	'editor.BlockListBlock',
	'newspack-block-theme/columns-grid',
	createHigherOrderComponent( ( BlockListBlock: React.ComponentType< BlockListBlockProps > ) => {
		return ( props: BlockListBlockProps ) => {
			if ( props.name === 'core/columns' ) {
				return <ColumnsGrid { ...props } BlockListBlock={ BlockListBlock } />;
			}
			if ( props.name === 'core/column' ) {
				return <ColumnGrid { ...props } BlockListBlock={ BlockListBlock } />;
			}
			return <BlockListBlock { ...props } />;
		};
	}, 'withColumnsGrid' )
);
