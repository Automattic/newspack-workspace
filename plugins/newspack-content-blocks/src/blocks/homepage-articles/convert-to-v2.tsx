/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { useState } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { store as blockEditorStore } from '@wordpress/block-editor';
// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
import { Button, PanelBody, __experimentalConfirmDialog as ConfirmDialog } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { PARENT_BLOCK } from '../content-loop/layout';
import { canConvertFromV1, transformFromV1, type V1Attributes } from '../content-loop/transform-from-v1';

type ConvertToV2PanelProps = {
	clientId: string;
	attributes: V1Attributes;
};

/**
 * Inspector panel that replaces a v1 Content Loop with a v2 one, in one undo step.
 */
const ConvertToV2Panel = ( { clientId, attributes }: ConvertToV2PanelProps ) => {
	const [ isConfirming, setIsConfirming ] = useState( false );
	const { replaceBlocks } = useDispatch( blockEditorStore );
	const canConvert = useSelect(
		select => {
			const { canRemoveBlock, canInsertBlockType, getBlockRootClientId } = select( blockEditorStore ) as unknown as {
				canRemoveBlock: ( id: string ) => boolean;
				canInsertBlockType: ( name: string, rootClientId?: string | null ) => boolean;
				getBlockRootClientId: ( id: string ) => string | null;
			};
			return canRemoveBlock( clientId ) && canInsertBlockType( PARENT_BLOCK, getBlockRootClientId( clientId ) );
		},
		[ clientId ]
	);

	if ( ! canConvert || ! canConvertFromV1( attributes ) ) {
		return null;
	}

	return (
		<PanelBody>
			<p>
				{ __(
					'Switch this list to the new Content Loop, where each post is built from blocks you can move, style and remove.',
					'newspack-content-blocks'
				) }
			</p>
			<Button variant="secondary" onClick={ () => setIsConfirming( true ) } __next40pxDefaultSize>
				{ __( 'Convert to New Content Loop', 'newspack-content-blocks' ) }
			</Button>
			<ConfirmDialog
				isOpen={ isConfirming }
				size="medium"
				title={ __( 'Convert to the new Content Loop?', 'newspack-content-blocks' ) }
				confirmButtonText={ __( 'Convert', 'newspack-content-blocks' ) }
				cancelButtonText={ __( 'Cancel', 'newspack-content-blocks' ) }
				onCancel={ () => setIsConfirming( false ) }
				onConfirm={ () => {
					setIsConfirming( false );
					replaceBlocks( clientId, transformFromV1( attributes ) );
				} }
			>
				{ __(
					'This list keeps showing the same posts. Its look is rebuilt from blocks, so it may differ a little. Check it before you save, or undo to bring this block back.',
					'newspack-content-blocks'
				) }
			</ConfirmDialog>
		</PanelBody>
	);
};

export default ConvertToV2Panel;
