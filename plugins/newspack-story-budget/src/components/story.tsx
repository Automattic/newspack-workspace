/* eslint @wordpress/no-unsafe-wp-apis: 0 */
/**
 * WordPress dependencies.
 */
import { __ } from '@wordpress/i18n';
import {
	__experimentalHStack as HStack,
	__experimentalVStack as VStack,
	__experimentalSpacer as Spacer,
	Icon,
	Spinner,
	Button,
	Notice,
} from '@wordpress/components';
import { notAllowed } from '@wordpress/icons';
import { select as dataSelect, useSelect, useDispatch } from '@wordpress/data';
import { useEffect, useRef, useState, useCallback, useMemo } from '@wordpress/element';

/**
 * Internal dependencies.
 */
import utils from '../utils';
import { NAMESPACE as storeNamespace } from '../store/constants';
import StoryFieldPanel from './story-field-panel';
import { useFields, useStory } from '../hooks';
import type { Field, Story, StoryBudgetSelectors } from './types';

export interface StoryProps {
	storyId: Story[ 'id' ];
	onCancel?: () => void;
}

export default ( { storyId, onCancel }: StoryProps ) => {
	const { isLoadingStory, canEditStory, storyError } = useSelect( select => {
		const selectors = select( storeNamespace ) as StoryBudgetSelectors;
		return {
			isLoadingStory: selectors.isLoadingStory( storyId ),
			canEditStory: selectors.canEditStory( storyId ),
			storyError: selectors.getStoryError( storyId ),
		};
	} );
	const story = useStory( storyId ) as Story | null | undefined;
	const fields = useFields() as Field[];

	const [ editedStory, setEditedStory ] = useState( story );
	const [ isIframeLoading, setIsIframeLoading ] = useState( true );

	const { saveStory, clearErrors, fetchStory } = useDispatch( storeNamespace );

	const hasStory = !! story;
	const hasMetadata = !! story?.metadata;
	const hasEdited = useRef( false );
	const editCount = useRef( 0 );
	const fetchedFor = useRef< Story[ 'id' ] | null >( null );
	const sawLoading = useRef( false );
	const [ fetchDone, setFetchDone ] = useState( false );

	useEffect( () => {
		clearErrors( storyId );
		hasEdited.current = false;
		sawLoading.current = false;
		setFetchDone( false );
	}, [ storyId ] );

	useEffect( () => {
		if ( isLoadingStory ) {
			sawLoading.current = true;
		} else if ( sawLoading.current ) {
			setFetchDone( true );
		}
	}, [ isLoadingStory, storyId ] );

	useEffect( () => {
		if ( hasStory && ! hasMetadata && fetchedFor.current !== storyId ) {
			fetchedFor.current = storyId;
			fetchStory( storyId );
		}
	}, [ storyId, hasStory, hasMetadata ] );

	useEffect( () => {
		if ( ! hasEdited.current ) {
			setEditedStory( story );
		}
	}, [ story ] );

	const handleSave = useCallback( async () => {
		clearErrors( storyId );
		const editsAtSave = editCount.current;
		await saveStory( storyId, editedStory );
		const stored = dataSelect( storeNamespace );
		if ( ! stored.getStoryError( storyId ) && editCount.current === editsAtSave ) {
			hasEdited.current = false;
			setEditedStory( stored.getStory( storyId ) );
		}
	}, [ clearErrors, storyId, editedStory, saveStory ] );

	const handleCancel = useCallback( () => {
		clearErrors( storyId );
		onCancel?.();
	}, [ clearErrors, storyId, onCancel ] );

	const handleFieldChange = useCallback(
		( newStory: Story ) => {
			clearErrors( storyId );
			hasEdited.current = true;
			editCount.current += 1;
			setEditedStory( newStory );
		},
		[ clearErrors, storyId ]
	);

	const isAwaitingMetadata = ! hasMetadata && ( isLoadingStory || ! fetchDone );

	const canPreview = useMemo( () => {
		return story?.metadata?.can_preview && ! utils.sites.isRemoteSite();
	}, [ story?.metadata?.can_preview, utils.sites.isRemoteSite ] );

	if ( ! story ) {
		if ( isLoadingStory ) {
			return (
				<VStack expanded style={ { height: '100%' } } alignment="center" justify="center">
					<HStack expanded alignment="center" justify="center">
						<Spinner />
					</HStack>
				</VStack>
			);
		}
		return null;
	}

	return (
		<HStack alignment="stretch" spacing="0" className="newspack-story-budget__story">
			<VStack style={ { flexGrow: 1, position: 'relative' } }>
				{ ! isAwaitingMetadata && ! canPreview && (
					<VStack
						style={ {
							position: 'absolute',
							top: 0,
							left: 0,
							right: 0,
							bottom: 0,
							background: '#fff',
							zIndex: 2,
						} }
						alignment="center"
						justify="center"
					>
						<Icon icon={ notAllowed } size={ 32 } />
						{ utils.sites.isRemoteSite() ? (
							<>
								<p>{ __( 'Preview is unavailable when accessing remotely', 'newspack-story-budget' ) }</p>
								{ story.metadata?.preview_url && (
									<Button variant="secondary" href={ story.metadata?.preview_url } target="_blank">
										{ __( 'Preview in a new tab', 'newspack-story-budget' ) }
									</Button>
								) }
							</>
						) : (
							<p>{ __( 'Preview is unavailable', 'newspack-story-budget' ) }</p>
						) }
					</VStack>
				) }
				{ ( isAwaitingMetadata || ( canPreview && isIframeLoading ) ) && (
					<VStack
						style={ {
							position: 'absolute',
							top: 0,
							left: 0,
							right: 0,
							bottom: 0,
							background: '#fff',
							zIndex: 2,
						} }
						alignment="center"
						justify="center"
					>
						<Spinner />
					</VStack>
				) }
				{ story.metadata?.can_preview && story?.metadata?.preview_url && (
					<iframe
						title={ story.title }
						src={ story.metadata.preview_url }
						style={ {
							width: '100%',
							height: '100%',
							minHeight: '500px',
						} }
						onLoad={ () => setIsIframeLoading( false ) }
					/>
				) }
			</VStack>
			<VStack justify="top" className="newspack-story-budget__sidebar">
				{ ( ! canPreview || ! isIframeLoading ) && storyError && (
					<Notice className="newspack-story-budget__error" isDismissible={ false } status="error">
						{ storyError }
					</Notice>
				) }
				<div
					style={ {
						flexGrow: 1,
						justifyContent: 'flex-start',
						overflow: 'auto',
						padding: '16px',
					} }
				>
					<StoryFieldPanel fields={ fields } story={ editedStory ?? story } onChange={ handleFieldChange } />
				</div>
				{ ( canEditStory || onCancel ) && (
					<HStack expanded direction="row-reverse" justify="end" style={ { padding: '16px', boxSizing: 'border-box' } }>
						{ canEditStory && (
							<Button variant="primary" disabled={ isLoadingStory } onClick={ handleSave }>
								{ __( 'Save', 'newspack-story-budget' ) }
							</Button>
						) }
						<Button variant="secondary" disabled={ isLoadingStory } onClick={ handleCancel }>
							{ canEditStory ? __( 'Cancel', 'newspack-story-budget' ) : __( 'Close', 'newspack-story-budget' ) }
						</Button>
						<Spacer />
						{ ! isLoadingStory && canEditStory && story.metadata?.edit_url && (
							<Button variant="link" href={ story.metadata.edit_url } target="_blank">
								{ __( 'Edit post', 'newspack-story-budget' ) }
							</Button>
						) }
						{ isLoadingStory && <Spinner /> }
					</HStack>
				) }
			</VStack>
		</HStack>
	);
};
