/**
 * WordPress dependencies
 */
import { __experimentalHStack as HStack, __experimentalVStack as VStack, Button, TextControl } from '@wordpress/components'; // eslint-disable-line @wordpress/no-unsafe-wp-apis
import { store as coreStore } from '@wordpress/core-data';
import { useDispatch, useSelect } from '@wordpress/data';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';

/**
 * External dependencies
 */
import type { FormEvent } from 'react';

/**
 * Internal dependencies
 */
import { settleMeta, type PostMeta } from '../utils/settle-meta';
import { useSubtitle } from '../utils/use-subtitle';

type Post = { status?: string; meta: PostMeta };

type SubtitleFormProps = {
	postId: number;
	closeModal?: () => void;
	onSaved?: () => void;
};

/**
 * The content of the "Rename subtitle" modal. Like core's Rename action, Save
 * writes to the database at once. Unlike it, only the subtitle is sent, so the
 * post's other unsaved edits stay unsaved. On a new post that has never been
 * saved, the subtitle waits for the first save: WordPress refuses to save a post
 * without a title, content or excerpt.
 */
export const SubtitleForm = ( { postId, closeModal, onSaved }: SubtitleFormProps ) => {
	const subtitle = useSubtitle( postId );
	const { getEntityRecord, getEditedEntityRecord } = useSelect( coreStore );
	const [ typedSubtitle, setTypedSubtitle ] = useState< string >();
	const { editEntityRecord, saveEntityRecord } = useDispatch( coreStore );
	const { createSuccessNotice, createErrorNotice } = useDispatch( noticesStore );
	const value = typedSubtitle ?? subtitle;

	const save = async ( event: FormEvent ) => {
		event.preventDefault();
		const meta = { [ newspack_block_theme_subtitle_block.post_meta_name ]: value };
		closeModal?.();
		try {
			const post = getEntityRecord( 'postType', 'post', postId ) as Post;
			if ( post.status === 'auto-draft' ) {
				await editEntityRecord( 'postType', 'post', postId, { meta } );
				return;
			}
			// Shows the new subtitle while it saves, and keeps it if that fails. No undo step: undoing it would
			// bring back all of the post's meta as it was before the save.
			await editEntityRecord( 'postType', 'post', postId, { meta }, { undoIgnore: true } );
			const savedPost = ( await saveEntityRecord( 'postType', 'post', { id: postId, meta }, { throwOnError: true } ) ) as Post;
			const { meta: editedMeta } = getEditedEntityRecord( 'postType', 'post', postId ) as Post;
			await editEntityRecord(
				'postType',
				'post',
				postId,
				{ meta: settleMeta( editedMeta, { ...post.meta, ...meta }, savedPost.meta ) },
				{ undoIgnore: true }
			);
			createSuccessNotice( __( 'Subtitle updated', 'newspack-block-theme' ), { type: 'snackbar' } );
			onSaved?.();
		} catch ( error ) {
			const { message, code } = error as { message?: string; code?: string };
			createErrorNotice(
				message && code !== 'unknown_error' ? message : __( 'An error occurred while updating the subtitle', 'newspack-block-theme' ),
				{ type: 'snackbar' }
			);
		}
	};

	return (
		<form onSubmit={ save }>
			<VStack spacing="5">
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Subtitle', 'newspack-block-theme' ) }
					value={ value }
					onChange={ setTypedSubtitle }
				/>
				<HStack justify="right">
					<Button __next40pxDefaultSize variant="tertiary" onClick={ closeModal }>
						{ __( 'Cancel', 'newspack-block-theme' ) }
					</Button>
					<Button __next40pxDefaultSize variant="primary" type="submit">
						{ __( 'Save', 'newspack-block-theme' ) }
					</Button>
				</HStack>
			</VStack>
		</form>
	);
};
