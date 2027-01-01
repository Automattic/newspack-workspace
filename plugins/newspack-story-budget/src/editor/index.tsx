/* eslint @wordpress/no-unsafe-wp-apis: 0 */
/**
 * WordPress dependencies.
 */
import { __ } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';
import { PluginPostStatusInfo, store as editorStore } from '@wordpress/editor';
import { store as noticesStore } from '@wordpress/notices';
import { useSelect, useDispatch } from '@wordpress/data';
import { useState, useEffect, useMemo } from '@wordpress/element';

/**
 * Internal dependencies.
 */
import { NAMESPACE as storeNamespace } from '../store/constants';
import type { StoreSelectors } from '../store/store-shape';
import type { Field as ComponentField, Story as ComponentStory } from '../components/types';
import StoryFieldPanel from '../components/story-field-panel';
import { useFields } from '../hooks';
import { isSameValue } from '../utils/fields';
import '../style.scss';

/**
 * A post edit that only tells the editor the post has unsaved changes.
 *
 * Story Budget fields are not saved as part of the post: the `isSavingPost` effect below saves
 * them through this plugin's API when the post saves. Without an edit of its own, the editor
 * sees nothing to save and keeps Save draft and Update disabled. Core's posts endpoint ignores
 * this unknown key when it arrives with the post.
 */
const POST_EDITED_FLAG = 'newspack_story_budget_edited';

const ERROR_NOTICE_ID = 'newspack-story-budget-story-error';

type FieldValues = Record< string, unknown >;

/**
 * The values changed in the panel and not saved yet, by post ID.
 *
 * They live outside the component because the editor rebuilds the panel when it opens the post's
 * template or a synced pattern, and again on the way back. The editor keeps the post's own unsaved
 * changes through that, so the fields have to last as well.
 */
const keptEdits = new Map< string | number | null, FieldValues >();

const StoryBudgetFields = ( { postId }: { postId: string | number | null } ) => {
	// Only the values changed in the panel, kept apart from the stored story so that a story arriving
	// from the API, such as the answer to a save, never replaces a change made in the meantime.
	const [ edits, setEdits ] = useState< FieldValues >( () => keptEdits.get( postId ) ?? {} );
	const updateEdits = ( newEdits: FieldValues ) => {
		keptEdits.set( postId, newEdits );
		setEdits( newEdits );
	};

	// What the running field save sent, or `null` when none is running.
	const [ sentEdits, setSentEdits ] = useState< FieldValues | null >( null );
	const [ isSaveRequested, setIsSaveRequested ] = useState( false );

	const { storyError, isMarked, isSavingPost, isBackupAutosave, isDeletingPost, isEditedPostNew } = useSelect( select => ( {
		// `postId` (from `@wordpress/editor`) is `number | string | null`, but this store's own
		// `getStoryError` expects the non-null `string | number` every other call site provides;
		// cast at this boundary rather than guarding (the original JS never guarded it either).
		storyError: ( select( storeNamespace ) as StoreSelectors ).getStoryError( postId as string | number ),
		isMarked: !! ( select( editorStore ).getPostEdits() as FieldValues )[ POST_EDITED_FLAG ],
		isSavingPost: select( editorStore ).isSavingPost(),
		// An autosave writes the post itself only for a draft's own author. Anyone else, and any post
		// past draft, gets a backup copy until someone saves, so the fields wait for that save too.
		isBackupAutosave:
			select( editorStore ).isAutosavingPost() &&
			! (
				[ 'draft', 'auto-draft' ].includes( select( editorStore ).getCurrentPostAttribute( 'status' ) as string ) &&
				select( editorStore ).getCurrentPostAttribute( 'author' ) ===
					( select( 'core' ) as { getCurrentUser: () => { id?: number } | undefined } ).getCurrentUser()?.id
			),
		isDeletingPost: select( editorStore ).isDeletingPost(),
		isEditedPostNew: select( editorStore ).isEditedPostNew(),
	} ) );

	const story = useSelect(
		select => ( ! postId || isEditedPostNew ? ( {} as FieldValues ) : ( select( storeNamespace ) as StoreSelectors ).getStory( postId ) ),
		[ postId, isEditedPostNew ]
	);
	const fields = useFields();

	const editableFields = fields.filter( field => field.show_in_editor );

	// The field panel starts over whenever it gets a new object, so this changes only with its parts.
	const editedStory: FieldValues = useMemo( () => ( { ...story, ...edits } ), [ story, edits ] );

	// Both the mark on the post and the save read this, so the editor never offers a save with nothing in it.
	const unsavedEdits = Object.entries( edits ).filter( ( [ slug, value ] ) => ! isSameValue( value, story?.[ slug ] ) );
	const hasUnsavedEdits = unsavedEdits.length > 0;

	const { createErrorNotice, removeNotice } = useDispatch( noticesStore );
	const { saveStory, fetchStory, clearErrors } = useDispatch( storeNamespace );
	const { editPost } = useDispatch( editorStore );

	useEffect( () => {
		if ( storyError ) {
			createErrorNotice( storyError, {
				id: ERROR_NOTICE_ID,
				isDismissible: true,
			} );
		} else {
			removeNotice( ERROR_NOTICE_ID );
		}
	}, [ storyError ] );

	// Marking the post as edited makes the editor enable saving and warn before leaving.
	const markPost = ( isEdited: boolean ) => {
		// An `undefined` value removes the edit. `undoIgnore` keeps the mark out of the undo history,
		// which would otherwise undo the mark without undoing the field change.
		editPost( { [ POST_EDITED_FLAG ]: isEdited || undefined }, { undoIgnore: true } );
	};

	// The editor drops the mark with every save of the post, whatever happens to the fields, so set it
	// right once nothing is saving or waiting to. Edit the post only if the mark is wrong: any edit
	// closes the editor's "post published" panel and brings on an autosave.
	useEffect( () => {
		if ( isMarked !== hasUnsavedEdits && ! isSavingPost && ! sentEdits && ! isSaveRequested ) {
			markPost( hasUnsavedEdits );
		}
	}, [ isMarked, hasUnsavedEdits, isSavingPost, sentEdits, isSaveRequested ] );

	// The fields can take longer to save than the post, and the mark is off until they finish.
	useEffect( () => {
		if ( sentEdits ) {
			const warnBeforeLeaving = ( event: BeforeUnloadEvent ) => event.preventDefault();
			window.addEventListener( 'beforeunload', warnBeforeLeaving );
			return () => window.removeEventListener( 'beforeunload', warnBeforeLeaving );
		}
	}, [ sentEdits ] );

	useEffect( () => {
		if ( isSavingPost && ! isBackupAutosave && ! isDeletingPost && ! isEditedPostNew ) {
			setIsSaveRequested( true );
		}
	}, [ isSavingPost, isDeletingPost, isEditedPostNew ] );

	// One field save at a time: a save requested during another waits, so an older answer never
	// replaces a newer one.
	useEffect( () => {
		if ( ! isSaveRequested || sentEdits ) {
			return;
		}
		setIsSaveRequested( false );
		if ( hasUnsavedEdits ) {
			saveEdits( Object.fromEntries( unsavedEdits ) );
		}
	}, [ isSaveRequested, sentEdits ] );

	const saveEdits = async ( sent: FieldValues ) => {
		setSentEdits( sent );
		// Takes down the notice of an earlier failure, and lets the same error show again.
		clearErrors( postId );
		const result = await saveStory( postId, { id: postId, ...sent } );

		// `missing_field` means the API already stores every value sent, as when it trims a space or someone
		// else has made the same change. The story in this page can be older than that, so get it again.
		const isStored =
			result.type !== 'SAVE_STORY_ERROR' ||
			( result.payload.code === 'missing_field' && ( await fetchStory( postId ) ).type !== 'FETCH_STORY_ERROR' );
		if ( isStored ) {
			// Nothing is left to fix, so an error about having nothing to update must not stay up.
			clearErrors( postId );
			// The story now has these, so drop them, except any changed again since they were sent.
			updateEdits(
				Object.fromEntries(
					Object.entries( keptEdits.get( postId ) ?? {} ).filter(
						( [ slug, value ] ) => ! ( slug in sent ) || ! isSameValue( value, sent[ slug ] )
					)
				)
			);
		}
		setSentEdits( null );
	};

	return (
		<PluginPostStatusInfo className="newspack-story-budget__post-status-info">
			{ editedStory?.id && fields?.length ? (
				<StoryFieldPanel
					// `editableFields` is this subtree's own `Field` (`store/types`); `StoryFieldPanel`
					// declares the looser `components/types` `Field` -- cast at this cross-module
					// boundary, as with the same mismatch in `hooks/index.tsx`'s `useStoryFields()`.
					fields={
						editableFields.map( field => {
							// Change the field name to distinguish from WordPress post status
							if ( field.name === 'Status' ) {
								field.name = __( 'Story Status', 'newspack-story-budget' );
							}
							return field;
						} ) as ComponentField[]
					}
					story={ editedStory as ComponentStory }
					onChange={ ( newStory: ComponentStory ) => {
						// A field being saved stays in, even back at its stored value, which is about to change.
						const isEdited = ( slug: string ) =>
							!! ( sentEdits && slug in sentEdits ) || ! isSameValue( newStory[ slug ], story?.[ slug ] );
						const newEdits = Object.fromEntries(
							editableFields.map( ( { slug } ) => [ slug, newStory[ slug ] ] ).filter( ( [ slug ] ) => isEdited( slug as string ) )
						);
						updateEdits( newEdits );
						// Even with the mark already on, since the editor autosaves again only after another edit.
						if ( Object.keys( newEdits ).length ) {
							markPost( true );
						}
					} }
					rowAnchor="panel"
				/>
			) : null }
		</PluginPostStatusInfo>
	);
};

const StoryBudgetPanel = () => {
	const postId = useSelect( select => select( editorStore ).getCurrentPostId() );

	// The editor can move on to another post, such as its template, without reloading. The key starts
	// the panel over, so one post's changes never show on the next.
	return <StoryBudgetFields key={ postId } postId={ postId } />;
};

registerPlugin( 'newspack-story-budget-editor', {
	render: () => <StoryBudgetPanel />,
} );
