/* eslint @wordpress/no-unsafe-wp-apis: 0 */
/**
 * WordPress dependencies.
 */
import { __ } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';
import { PluginPostStatusInfo, store as editorStore } from '@wordpress/editor';
import { store as noticesStore } from '@wordpress/notices';
import { useSelect, useDispatch } from '@wordpress/data';
import { useState, useEffect } from '@wordpress/element';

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

const StoryBudgetPanel = () => {
	// A story draft: `{}` until the first `setEditedStory( story )` below populates it. Typed as a
	// loose bag (matching the original untyped JS) rather than `Story`, since `Story.id` is required
	// and this starts out empty; cast to `Story` at the `StoryFieldPanel` boundary once populated.
	const [ editedStory, setEditedStory ] = useState< Record< string, unknown > >( {} );

	const postId = useSelect( select => select( editorStore ).getCurrentPostId() );

	const { storyError, isSavingPost, isBackupAutosave, isDeletingPost, isEditedPostNew } = useSelect( select => ( {
		// `postId` (from `@wordpress/editor`) is `number | string | null`, but this store's own
		// `getStoryError` expects the non-null `string | number` every other call site provides;
		// cast at this boundary rather than guarding (the original JS never guarded it either).
		storyError: ( select( storeNamespace ) as StoreSelectors ).getStoryError( postId as string | number ),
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
		select =>
			! postId || isEditedPostNew ? ( {} as Record< string, unknown > ) : ( select( storeNamespace ) as StoreSelectors ).getStory( postId ),
		[ postId, isEditedPostNew ]
	);
	const fields = useFields();

	const editableFields = fields.filter( field => field.show_in_editor );

	// Both the mark on the post and the save read this, so the editor never offers a save with nothing in it.
	const getEditedFields = ( newStory: Record< string, unknown > ) =>
		editableFields.filter( field => ! isSameValue( newStory[ field.slug ], story?.[ field.slug ] ) );

	const { createErrorNotice } = useDispatch( noticesStore );
	const { saveStory } = useDispatch( storeNamespace );
	const { editPost } = useDispatch( editorStore );

	/**
	 * Mark the post as edited while the panel holds unsaved Story Budget changes, so the editor
	 * enables saving, and remove the mark once it doesn't.
	 *
	 * @param isEdited Whether the panel holds unsaved changes.
	 */
	const setPostEdited = ( isEdited: boolean ) => {
		// An `undefined` value removes the edit. `undoIgnore` keeps the mark out of the undo history,
		// which would otherwise undo the mark without undoing the field change.
		editPost( { [ POST_EDITED_FLAG ]: isEdited || undefined }, { undoIgnore: true } );
	};

	useEffect( () => {
		if ( storyError ) {
			createErrorNotice( storyError, {
				id: 'newspack-story-budget-story-error',
				isDismissible: true,
			} );
		}
	}, [ storyError ] );

	useEffect( () => {
		setEditedStory( story );
		// The panel now shows the saved story, so nothing in it is left to save. This also removes
		// the mark after an autosave saved the fields, which the editor itself doesn't do.
		setPostEdited( false );
	}, [ story ] );

	useEffect( () => {
		if ( isSavingPost && ! isBackupAutosave && ! isDeletingPost && ! isEditedPostNew ) {
			// Save only the edited fields.
			const editedFields = getEditedFields( editedStory );
			if ( editedFields.length ) {
				saveStory( postId, {
					id: postId,
					...Object.fromEntries( editedFields.map( field => [ field.slug, editedStory[ field.slug ] ] ) ),
				} );
			}
		}
	}, [ isSavingPost, isDeletingPost, isEditedPostNew ] );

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
						setEditedStory( newStory );
						setPostEdited( getEditedFields( newStory ).length > 0 );
					} }
					rowAnchor="panel"
				/>
			) : null }
		</PluginPostStatusInfo>
	);
};

registerPlugin( 'newspack-story-budget-editor', {
	render: () => <StoryBudgetPanel />,
} );
