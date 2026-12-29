/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { getBlockType, switchToBlockType } from '@wordpress/blocks';
import { BlockControls, BlockSettingsMenuControls, store as blockEditorStore, useBlockProps } from '@wordpress/block-editor';
import { Button, MenuItem, Placeholder, ToolbarButton } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useRef } from '@wordpress/element';
import { siteLogo } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { getCounterpart, resolveSlot } from '../../site-logos';
import selectImage from '../../site-logos/select-image';
import { DEFAULT_WIDTH } from './constants';
import getFallback from './fallback';
import Inspector from './inspector';
import SiteTitle, { useSiteTitle } from './site-title';
import useSiteLogos, { getEditorData } from './use-site-logos';
import type { SiteLogoAttributes } from './types';

type EditProps = {
	attributes: SiteLogoAttributes;
	setAttributes: ( attributes: Partial< SiteLogoAttributes > ) => void;
	clientId: string;
	isSelected: boolean;
};

/**
 * Menu item to go back to core's block. The inserter and the transform menu both leave that block out.
 *
 * @param props          Component props.
 * @param props.clientId The block's client ID.
 */
function UseCoreBlock( { clientId }: { clientId: string } ) {
	const { replaceBlocks } = useDispatch( blockEditorStore );
	const { getBlock, canRemoveBlock } = useSelect( blockEditorStore, [] );
	if ( ! getBlockType( 'core/site-logo' ) || ! canRemoveBlock( clientId ) ) {
		return null;
	}
	return (
		<BlockSettingsMenuControls>
			{ ( { selectedClientIds, onClose }: { selectedClientIds: string[]; onClose: () => void } ) =>
				selectedClientIds.length === 1 &&
				selectedClientIds[ 0 ] === clientId && (
					<MenuItem
						onClick={ () => {
							const block = getBlock( clientId );
							const coreBlocks = block && switchToBlockType( block, 'core/site-logo' );
							if ( coreBlocks ) {
								replaceBlocks( clientId, coreBlocks );
							}
							onClose();
						} }
					>
						{ __( 'Use the WordPress Site Logo block', 'newspack-plugin' ) }
					</MenuItem>
				)
			}
		</BlockSettingsMenuControls>
	);
}

export default function Edit( { attributes, setAttributes, clientId, isSelected }: EditProps ) {
	const { logo, inDarkMode, width = DEFAULT_WIDTH, fallbackUrl } = attributes;
	const { logos, setLogo } = useSiteLogos();
	const editorData = getEditorData();
	const canSwitch = !! editorData?.has_dark_mode && ! editorData.is_email;

	const shownSlot = resolveSlot( logos, logo );
	const darkSlot = canSwitch && inDarkMode === 'switch' ? resolveSlot( logos, getCounterpart( logo ) ) : undefined;
	const image = shownSlot && logos[ shownSlot ];
	const darkImage = darkSlot && darkSlot !== shownSlot ? logos[ darkSlot ] : undefined;

	// Fills in the saved image of a new block. A block that was already there keeps its markup until the
	// author changes it: opening a template, or replacing a logo, would otherwise mark it as edited.
	const wasJustInserted = useSelect(
		select => ( select( 'core/block-editor' ) as { wasBlockJustInserted: ( id: string ) => boolean } ).wasBlockJustInserted( clientId ),
		[ clientId ]
	);
	const isNew = useRef( wasJustInserted );
	const { __unstableMarkNextChangeAsNotPersistent } = useDispatch( 'core/block-editor' );
	useEffect( () => {
		if ( ! isNew.current || fallbackUrl || ! image ) {
			return;
		}
		// Not a step to undo on its own.
		__unstableMarkNextChangeAsNotPersistent();
		setAttributes( getFallback( logos, logo ) );
	}, [ image, fallbackUrl ] );

	// A block being edited anyway gets its saved image brought up to date.
	const updateAttributes = ( changes: Partial< SiteLogoAttributes > ) =>
		setAttributes( { ...changes, ...getFallback( logos, changes.logo ?? logo ) } );

	const imageStyle = { width, maxWidth: '100%', height: 'auto' };
	const alt = image?.alt || editorData?.site_name || '';
	// Emails print nothing without a logo, and neither does a site without a title, so there the block still asks for one.
	const canShowTitle = ! image && ! editorData?.is_email;
	const { title, fontFamily } = useSiteTitle( canShowTitle );
	const showsTitle = canShowTitle && title.trim() !== '';
	const blockProps = useBlockProps( showsTitle ? { style: { fontFamily } } : {} );

	return (
		<>
			<div { ...blockProps }>
				{ image && (
					<>
						<img src={ image.url } alt={ alt } className={ darkImage ? 'newspack-logo-light-preview' : undefined } style={ imageStyle } />
						{ darkImage && <img src={ darkImage.url } alt={ alt } className="newspack-logo-dark-preview" style={ imageStyle } /> }
					</>
				) }
				{ showsTitle && <SiteTitle title={ title } isLink={ attributes.isLink } /> }
				{ ! image && ! showsTitle && (
					<Placeholder icon={ siteLogo } label={ __( 'Site Logo', 'newspack-plugin' ) } className="newspack-site-logo-placeholder">
						{ setLogo ? (
							<Button __next40pxDefaultSize variant="primary" onClick={ () => selectImage( picked => setLogo( 'logo', picked ) ) }>
								{ __( 'Add Logo', 'newspack-plugin' ) }
							</Button>
						) : (
							__( 'This site has no logo yet. An administrator can add one.', 'newspack-plugin' )
						) }
					</Placeholder>
				) }
			</div>
			{ showsTitle && setLogo && (
				<BlockControls group="other">
					<ToolbarButton onClick={ () => selectImage( picked => setLogo( 'logo', picked ) ) }>
						{ __( 'Add Logo', 'newspack-plugin' ) }
					</ToolbarButton>
				</BlockControls>
			) }
			{ isSelected && (
				<>
					<Inspector
						attributes={ attributes }
						setAttributes={ updateAttributes }
						clientId={ clientId }
						logos={ logos }
						onChangeLogo={ setLogo }
						canSwitch={ canSwitch }
						showsTitle={ showsTitle }
					/>
					<UseCoreBlock clientId={ clientId } />
				</>
			) }
		</>
	);
}
