/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { BlockPreview } from '@wordpress/block-editor';
import type { Block } from '@wordpress/blocks';
import { Button, CheckboxControl, Modal } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';
import { addQueryArgs } from '@wordpress/url';
import { Badge, Field, Fieldset, Radio, RadioGroup, Stack } from '@wordpress/ui';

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
	optionName: string;
	onClose: () => void;
}

function TemplatePreview( { blocks }: { blocks: Block[] } ) {
	return (
		<span className="newspack-block-theme-template-picker__preview" aria-hidden="true">
			<BlockPreview blocks={ blocks } viewportWidth={ 1200 } />
		</span>
	);
}

async function saveDefaultTemplate( optionName: string, postType: string, template: string ) {
	const settings = await apiFetch< Record< string, unknown > >( {
		path: addQueryArgs( '/wp/v2/settings', { _fields: optionName } ),
	} );
	const current = settings?.[ optionName ];
	const defaults: Record< string, string > =
		current && typeof current === 'object' && ! Array.isArray( current ) ? { ...( current as Record< string, string > ) } : {};
	if ( template ) {
		defaults[ postType ] = template;
	} else {
		delete defaults[ postType ];
	}
	await apiFetch( { path: '/wp/v2/settings', method: 'POST', data: { [ optionName ]: defaults } } );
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

export default function TemplatePickerModal( { options, postType, defaultTemplate, canSetDefault, optionName, onClose }: TemplatePickerModalProps ) {
	const [ selection, setSelection ] = useState< string >( defaultTemplate );
	const [ makeDefault, setMakeDefault ] = useState( false );
	const groupRef = useRef< HTMLDivElement >( null );
	const { editPost } = useDispatch( editorStore );
	const { createSuccessNotice, createErrorNotice } = useDispatch( noticesStore );
	const currentTemplate = useSelect( select => ( selectEditor( select ).getEditedPostAttribute( 'template' ) as string ) || '', [] );

	useEffect( () => {
		const frame = window.requestAnimationFrame( () => {
			groupRef.current?.querySelector< HTMLElement >( '[role="radio"][aria-checked="true"]' )?.focus();
		} );
		return () => window.cancelAnimationFrame( frame );
	}, [] );

	const applyTemplate = ( template: string ) => {
		if ( template !== currentTemplate ) {
			editPost( { template } );
		}
	};

	const onRequestClose = () => {
		applyTemplate( defaultTemplate );
		onClose();
	};

	const onConfirm = () => {
		applyTemplate( selection );
		onClose();
		if ( ! canSetDefault || ! makeDefault || selection === defaultTemplate ) {
			return;
		}
		const title = options.find( option => option.id === selection )?.title || '';
		saveDefaultTemplate( optionName, postType, selection )
			.then( () => createSuccessNotice( getSavedDefaultMessage( postType, title ), { type: 'snackbar' } ) )
			.catch( () =>
				createErrorNotice(
					// translators: %s: template name.
					sprintf( __( 'Couldn’t save “%s” as the default template. This post still uses it.', 'newspack-block-theme' ), title ),
					{ type: 'snackbar' }
				)
			);
	};

	return (
		<Modal
			title={ __( 'Choose a template', 'newspack-block-theme' ) }
			className="newspack-block-theme-template-picker"
			size="large"
			focusOnMount={ false }
			onRequestClose={ onRequestClose }
		>
			<Field.Root className="newspack-block-theme-template-picker__field">
				<Fieldset.Root
					render={
						<RadioGroup
							ref={ groupRef }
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
					{ canSetDefault && (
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
