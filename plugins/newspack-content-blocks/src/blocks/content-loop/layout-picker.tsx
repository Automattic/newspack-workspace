/* eslint-disable @typescript-eslint/no-explicit-any */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import {
	BlockControls,
	BlockIcon,
	store as blockEditorStore,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalBlockPatternsList as BlockPatternsList,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalBlockVariationPicker as BlockVariationPicker,
} from '@wordpress/block-editor';
import { cloneBlock, createBlock, createBlocksFromInnerBlocksTemplate, store as blocksStore } from '@wordpress/blocks';
import { Button, Modal, Placeholder, ToolbarButton } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { blockIcon } from './icon';
import { filterTemplate, ItemTemplate } from '../content-loop-item/variations';
import { getLayoutAttributes, getLayoutPatterns, ITEM_BLOCK, LayoutBlock, LayoutPattern, PARENT_BLOCK, withItem, withLoadMore } from './layout';

type PickerProps = {
	clientId: string;
	attributes: Record< string, unknown >;
};

const useLayoutPatterns = ( clientId: string ): LayoutPattern[] =>
	useSelect(
		( select: any ) => {
			const { getBlockRootClientId, getPatternsByBlockTypes } = select( blockEditorStore );
			return getLayoutPatterns( getPatternsByBlockTypes( PARENT_BLOCK, getBlockRootClientId( clientId ) ) ?? [] );
		},
		[ clientId ]
	);

const useApplyPattern = ( clientId: string, attributes: Record< string, unknown >, isFirstLayout: boolean ) => {
	const { replaceInnerBlocks, updateBlockAttributes } = useDispatch( blockEditorStore ) as any;
	const currentBlocks: LayoutBlock[] = useSelect( ( select: any ) => select( blockEditorStore ).getBlocks( clientId ), [ clientId ] );
	return ( pattern: LayoutPattern, blocks?: LayoutBlock[] ) => {
		const patternBlock = ( blocks ?? pattern.blocks )?.[ 0 ];
		if ( ! patternBlock ) {
			return;
		}
		updateBlockAttributes( clientId, getLayoutAttributes( attributes, patternBlock.attributes, { isFirstLayout } ) );
		replaceInnerBlocks(
			clientId,
			withLoadMore( patternBlock.innerBlocks.map( block => cloneBlock( block as any ) ) as LayoutBlock[], currentBlocks ) as any,
			false
		);
	};
};

const LayoutPatterns = ( { clientId, attributes, isFirstLayout, onApply }: PickerProps & { isFirstLayout: boolean; onApply?: () => void } ) => {
	const patterns = useLayoutPatterns( clientId );
	const applyPattern = useApplyPattern( clientId, attributes, isFirstLayout );
	return (
		<BlockPatternsList
			blockPatterns={ patterns }
			onClickPattern={ ( pattern: LayoutPattern, blocks?: LayoutBlock[] ) => {
				applyPattern( pattern, blocks );
				onApply?.();
			} }
		/>
	);
};

const useBlockTitle = (): string => useSelect( ( select: any ) => select( blocksStore ).getBlockType( PARENT_BLOCK )?.title ?? '', [] );

const LayoutModal = ( { onClose, ...props }: PickerProps & { isFirstLayout: boolean; onClose: () => void } ) => (
	<Modal
		title={ __( 'Choose a Layout', 'newspack-content-blocks' ) }
		onRequestClose={ onClose }
		isFullScreen
		className="newspack-content-loop-layout-modal"
		overlayClassName="block-library-query-pattern__selection-modal"
	>
		<div className="block-library-query-pattern__selection-content">
			<LayoutPatterns { ...props } onApply={ onClose } />
		</div>
	</Modal>
);

const ItemVariationPicker = ( { clientId }: { clientId: string } ) => {
	const variations = useSelect( ( select: any ) => select( blocksStore ).getBlockVariations( ITEM_BLOCK, 'block' ) ?? [], [] );
	const innerBlocks = useSelect( ( select: any ) => select( blockEditorStore ).getBlocks( clientId ), [ clientId ] );
	const { replaceInnerBlocks } = useDispatch( blockEditorStore ) as any;
	return (
		<BlockVariationPicker
			icon={ <BlockIcon icon={ blockIcon } showColors /> }
			label={ useBlockTitle() }
			instructions={ __( 'Pick what each post shows. You can add blocks later.', 'newspack-content-blocks' ) }
			variations={ variations }
			onSelect={ ( variation: { attributes?: Record< string, unknown >; innerBlocks?: ItemTemplate } ) => {
				const item = createBlock(
					ITEM_BLOCK,
					variation?.attributes ?? {},
					createBlocksFromInnerBlocksTemplate( filterTemplate( variation?.innerBlocks ?? [] ) as any )
				);
				replaceInnerBlocks( clientId, withItem( innerBlocks, item ), false );
			} }
		/>
	);
};

/**
 * Shown in place of the loop's posts until its item template has blocks.
 */
export const LayoutPlaceholder = ( { clientId, attributes }: PickerProps ) => {
	const [ isStartingBlank, setIsStartingBlank ] = useState( false );
	const [ isModalOpen, setIsModalOpen ] = useState( false );
	const hasPatterns = useLayoutPatterns( clientId ).length > 0;
	const label = useBlockTitle();

	if ( isStartingBlank ) {
		return <ItemVariationPicker clientId={ clientId } />;
	}
	return (
		<>
			<Placeholder
				icon={ <BlockIcon icon={ blockIcon } showColors /> }
				label={ label }
				instructions={ __( 'Pick how these posts look, or start blank and build it from blocks.', 'newspack-content-blocks' ) }
			>
				{ hasPatterns && (
					<Button __next40pxDefaultSize variant="primary" onClick={ () => setIsModalOpen( true ) }>
						{ __( 'Choose Layout', 'newspack-content-blocks' ) }
					</Button>
				) }
				<Button __next40pxDefaultSize variant="secondary" onClick={ () => setIsStartingBlank( true ) }>
					{ __( 'Start Blank', 'newspack-content-blocks' ) }
				</Button>
			</Placeholder>
			{ isModalOpen && <LayoutModal clientId={ clientId } attributes={ attributes } isFirstLayout onClose={ () => setIsModalOpen( false ) } /> }
		</>
	);
};

/**
 * Toolbar button that swaps the layout of a loop that already has one.
 */
export const ChangeLayoutControl = ( { clientId, attributes }: PickerProps ) => {
	const [ isModalOpen, setIsModalOpen ] = useState( false );
	const hasPatterns = useLayoutPatterns( clientId ).length > 0;
	if ( ! hasPatterns ) {
		return null;
	}
	return (
		<>
			<BlockControls group="other">
				<ToolbarButton onClick={ () => setIsModalOpen( true ) }>{ __( 'Change Layout', 'newspack-content-blocks' ) }</ToolbarButton>
			</BlockControls>
			{ isModalOpen && (
				<LayoutModal clientId={ clientId } attributes={ attributes } isFirstLayout={ false } onClose={ () => setIsModalOpen( false ) } />
			) }
		</>
	);
};
