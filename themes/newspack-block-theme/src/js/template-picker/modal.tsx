/**
 * External dependencies
 */
import type { FocusEvent } from 'react';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { BlockPreview } from '@wordpress/block-editor';
import type { Block } from '@wordpress/blocks';
import { Composite, Modal } from '@wordpress/components';
import { useInstanceId } from '@wordpress/compose';
import { useDispatch, useSelect } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';
import { store as preferencesStore } from '@wordpress/preferences';
import { Badge, Button, CheckboxControl, Skeleton, Stack } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { PREFERENCE_SCOPE, SHOW_ON_NEW_POSTS, selectEditor, useShowOnNewPosts } from './hooks';
import type { TemplateOption } from './template-options';
import './style.scss';

interface TemplatePickerModalProps {
	options: TemplateOption[];
	postType: string;
	defaultTemplate: string;
	canSetDefault: boolean;
	onClose: () => void;
}

const makeInert = ( element: HTMLDivElement | null ) => {
	if ( element ) {
		element.inert = true;
	}
};

function TemplatePreview( { blocks }: { blocks: Block[] } ) {
	return (
		<div className="newspack-block-theme-template-picker__preview" aria-hidden="true" ref={ makeInert }>
			<BlockPreview.Async placeholder={ <Skeleton className="newspack-block-theme-template-picker__placeholder" /> }>
				<BlockPreview blocks={ blocks } viewportWidth={ 1200 } />
			</BlockPreview.Async>
		</div>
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
	const [ selection, setSelection ] = useState< string >( currentTemplate );
	const gridRef = useRef< HTMLDivElement >( null );
	const [ makeDefault, setMakeDefault ] = useState( false );
	const showOnNewPosts = useShowOnNewPosts();
	const [ keepShowing, setKeepShowing ] = useState( showOnNewPosts );
	const { set: setPreference } = useDispatch( preferencesStore );
	const { editPost } = useDispatch( editorStore );
	const { createSuccessNotice, createErrorNotice } = useDispatch( noticesStore );
	const canMakeDefault = canSetDefault && selection !== defaultTemplate && options.some( option => option.id === selection );
	const instanceId = useInstanceId( TemplatePickerModal, 'newspack-block-theme-template-picker' );
	const getItemId = ( index: number ) => `${ instanceId }-${ index }`;
	const selectedIndex = options.findIndex( option => option.id === selection );

	const selectOnFocusMove = ( event: FocusEvent< HTMLElement >, id: string ) => {
		const from = event.relatedTarget;
		if ( event.target === event.currentTarget && from instanceof Node && from !== event.currentTarget && gridRef.current?.contains( from ) ) {
			setSelection( id );
		}
	};

	const close = () => {
		if ( keepShowing !== showOnNewPosts ) {
			setPreference( PREFERENCE_SCOPE, SHOW_ON_NEW_POSTS, keepShowing );
		}
		onClose();
	};

	const onConfirm = () => {
		if ( selection !== currentTemplate ) {
			editPost( { template: selection } );
		}
		close();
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
			onRequestClose={ close }
		>
			<Composite
				ref={ gridRef }
				role="radiogroup"
				aria-label={ __( 'Templates', 'newspack-block-theme' ) }
				className="newspack-block-theme-template-picker__grid"
				defaultActiveId={ selectedIndex === -1 ? undefined : getItemId( selectedIndex ) }
			>
				{ options.map( ( option, index ) => {
					const isSelected = option.id === selection;
					return (
						<Composite.Item
							key={ option.id }
							id={ getItemId( index ) }
							render={ <div /> }
							role="radio"
							aria-checked={ isSelected }
							className={ `newspack-block-theme-template-picker__option${ isSelected ? ' is-selected' : '' }` }
							onFocus={ ( event: FocusEvent< HTMLElement > ) => selectOnFocusMove( event, option.id ) }
							onClick={ () => setSelection( option.id ) }
						>
							<TemplatePreview blocks={ option.blocks } />
							<Stack direction="row" gap="sm" align="center" className="newspack-block-theme-template-picker__title">
								<span>{ option.title }</span>
								{ option.id === defaultTemplate && <Badge intent="informational">{ __( 'Default', 'newspack-block-theme' ) }</Badge> }
							</Stack>
						</Composite.Item>
					);
				} ) }
			</Composite>
			<Stack direction="row" gap="md" align="center" justify="space-between" className="newspack-block-theme-template-picker__footer">
				<Stack direction="column" gap="sm">
					<CheckboxControl
						label={ __( 'Always show templates for new content', 'newspack-block-theme' ) }
						checked={ keepShowing }
						onCheckedChange={ checked => setKeepShowing( checked ) }
					/>
					{ canMakeDefault && (
						<CheckboxControl
							label={ getDefaultCheckboxLabel( postType ) }
							checked={ makeDefault }
							onCheckedChange={ checked => setMakeDefault( checked ) }
						/>
					) }
				</Stack>
				<Button onClick={ onConfirm }>{ __( 'Use Template', 'newspack-block-theme' ) }</Button>
			</Stack>
		</Modal>
	);
}
