/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { BlockPreview } from '@wordpress/block-editor';
import type { Block } from '@wordpress/blocks';
import { Button, CheckboxControl, Modal } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';
import { Badge, Field, Fieldset, Radio, RadioGroup, Skeleton, Stack } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { selectEditor } from './hooks';
import type { TemplateOption } from './hooks';
import './style.scss';

interface TemplatePickerModalProps {
	options: TemplateOption[];
	postType: string;
	defaultTemplate: string;
	canSetDefault: boolean;
	onClose: () => void;
}

function TemplatePreview( { blocks }: { blocks: Block[] } ) {
	return (
		<span className="newspack-block-theme-template-picker__preview" aria-hidden="true">
			<BlockPreview.Async placeholder={ <Skeleton className="newspack-block-theme-template-picker__placeholder" /> }>
				<BlockPreview blocks={ blocks } viewportWidth={ 1200 } />
			</BlockPreview.Async>
		</span>
	);
}

interface SavedDefault {
	post_type: string;
	template: string;
}

function saveDefaultTemplate( postType: string, template: string ) {
	return apiFetch< SavedDefault >( {
		path: '/newspack-block-theme/v1/default-template',
		method: 'POST',
		data: { post_type: postType, template },
	} );
}

function getSaveDefaultErrorMessage( postType: string, title: string ) {
	if ( postType === 'post' ) {
		// translators: %s: template name.
		return sprintf( __( 'Couldn’t make “%s” the default for new posts. This post still uses it.', 'newspack-block-theme' ), title );
	}
	if ( postType === 'page' ) {
		// translators: %s: template name.
		return sprintf( __( 'Couldn’t make “%s” the default for new pages. This page still uses it.', 'newspack-block-theme' ), title );
	}
	// translators: %s: template name.
	return sprintf( __( 'Couldn’t make “%s” the default for this content type. This item still uses it.', 'newspack-block-theme' ), title );
}

function getDefaultCheckboxLabel( postType: string ) {
	if ( postType === 'post' ) {
		return __( 'Start all new posts with this template', 'newspack-block-theme' );
	}
	if ( postType === 'page' ) {
		return __( 'Start all new pages with this template', 'newspack-block-theme' );
	}
	return __( 'Start all new items of this type with this template', 'newspack-block-theme' );
}

function getSavedDefaultMessage( postType: string, title: string ) {
	if ( postType === 'post' ) {
		// translators: %s: template name.
		return sprintf( __( 'New posts will start with “%s”.', 'newspack-block-theme' ), title );
	}
	if ( postType === 'page' ) {
		// translators: %s: template name.
		return sprintf( __( 'New pages will start with “%s”.', 'newspack-block-theme' ), title );
	}
	// translators: %s: template name.
	return sprintf( __( 'New items of this type will start with “%s”.', 'newspack-block-theme' ), title );
}

export default function TemplatePickerModal( { options, postType, defaultTemplate, canSetDefault, onClose }: TemplatePickerModalProps ) {
	const currentTemplate = useSelect( select => ( selectEditor( select ).getEditedPostAttribute( 'template' ) as string ) || '', [] );
	const [ selection, setSelection ] = useState< string >( () =>
		options.some( option => option.id === currentTemplate ) ? currentTemplate : ''
	);
	const [ makeDefault, setMakeDefault ] = useState( false );
	const { editPost } = useDispatch( editorStore );
	const { createSuccessNotice, createErrorNotice } = useDispatch( noticesStore );
	const canMakeDefault = canSetDefault && selection !== defaultTemplate;

	const onConfirm = () => {
		if ( selection !== currentTemplate ) {
			editPost( { template: selection } );
		}
		onClose();
		if ( ! canMakeDefault || ! makeDefault ) {
			return;
		}
		const title = options.find( option => option.id === selection )?.title || '';
		const showError = () => createErrorNotice( getSaveDefaultErrorMessage( postType, title ), { type: 'snackbar' } );
		saveDefaultTemplate( postType, selection )
			.then( saved => {
				if ( saved?.template !== selection ) {
					throw new Error( 'Default template not saved.' );
				}
				createSuccessNotice( getSavedDefaultMessage( postType, title ), { type: 'snackbar' } );
			} )
			.catch( showError );
	};

	return (
		<Modal
			title={ __( 'Choose a template', 'newspack-block-theme' ) }
			className="newspack-block-theme-template-picker"
			size="large"
			focusOnMount="firstContentElement"
			onRequestClose={ onClose }
		>
			<Field.Root className="newspack-block-theme-template-picker__field">
				<Fieldset.Root
					render={
						<RadioGroup
							value={ selection }
							onValueChange={ value => setSelection( value as string ) }
							render={ <div className="newspack-block-theme-template-picker__grid" /> }
						/>
					}
				>
					<Fieldset.Legend hideFromVision>{ __( 'Templates', 'newspack-block-theme' ) }</Fieldset.Legend>
					{ options.map( option => (
						<Field.Item key={ option.id } render={ <div className="newspack-block-theme-template-picker__option" /> }>
							<Field.Label variant="plain" className="newspack-block-theme-template-picker__label">
								<TemplatePreview blocks={ option.blocks } />
								<Stack direction="row" gap="sm" align="center" className="newspack-block-theme-template-picker__title">
									<Radio value={ option.id } />
									<span>{ option.title }</span>
									{ option.id === defaultTemplate && (
										<Badge intent="informational">{ __( 'Default', 'newspack-block-theme' ) }</Badge>
									) }
								</Stack>
							</Field.Label>
						</Field.Item>
					) ) }
				</Fieldset.Root>
			</Field.Root>
			<Stack direction="row" gap="md" align="center" justify="space-between" className="newspack-block-theme-template-picker__footer">
				<div>
					{ canMakeDefault && (
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ getDefaultCheckboxLabel( postType ) }
							checked={ makeDefault }
							onChange={ setMakeDefault }
						/>
					) }
				</div>
				<Button variant="primary" __next40pxDefaultSize onClick={ onConfirm }>
					{ __( 'Use Template', 'newspack-block-theme' ) }
				</Button>
			</Stack>
		</Modal>
	);
}
