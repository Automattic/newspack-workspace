/* globals newspack_network_incoming_post */

/**
 * WordPress dependencies.
 */
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';
import { useEffect, useState } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import {
	Button,
	__experimentalConfirmDialog as ConfirmDialog, // eslint-disable-line @wordpress/no-unsafe-wp-apis
} from '@wordpress/components';
import { broadcast } from 'newspack-icons';
import { registerPlugin } from '@wordpress/plugins';

/**
 * Internal dependencies.
 */
import './style.scss';
import ContentDistributionPanel from '../content-distribution-panel';

/**
 * The global `wp.data` singleton, used here (instead of the `useDispatch` and
 * `useSelect` hooks) to reach stores outside of the component's render.
 */
declare const wp: {
	data: {
		dispatch: typeof import('@wordpress/data').dispatch;
		// Typed by hand: `select()` has no usable type for a plain store name, so declare the one selector used.
		select: ( store: 'core' ) => {
			getEntityRecord: ( kind: string, name: string, id: number ) => Record< string, unknown > | undefined;
		};
	};
};

const originalSiteUrl = newspack_network_incoming_post.originalSiteUrl;
const originalPostEditUrl = newspack_network_incoming_post.originalPostEditUrl;
const unlinked = newspack_network_incoming_post.unlinked;

function IncomingPost() {
	const { createNotice } = useDispatch( 'core/notices' );
	const { lockPostAutosaving, unlockPostAutosaving } = useDispatch( 'core/editor' );
	const { openGeneralSidebar } = useDispatch( 'core/edit-post' );
	const { receiveEntityRecords } = useDispatch( 'core' );
	const [ isUnLinkedToggling, setIsUnLinkedToggling ] = useState( false );
	const [ isUnLinked, setIsUnLinked ] = useState( false );
	const [ hasInitializedSidebar, setHasInitializedSidebar ] = useState( false );
	const [ showConfirmDialog, setShowConfirmDialog ] = useState( false );

	const { postId, postType, areMetaBoxesInitialized } = useSelect( select => {
		// `select( storeName )` resolves to `never` for plain string store names (it's only
		// typed for `StoreDescriptor` arguments); cast to the subset of selectors used here.
		const { getCurrentPostId, getCurrentPostType } = select( 'core/editor' ) as {
			getCurrentPostId: () => number;
			getCurrentPostType: () => string;
		};
		const { areMetaBoxesInitialized: _areMetaBoxesInitialized } = select( 'core/edit-post' ) as {
			areMetaBoxesInitialized: () => boolean;
		};
		return {
			postId: getCurrentPostId(),
			postType: getCurrentPostType(),
			areMetaBoxesInitialized: _areMetaBoxesInitialized(),
		};
	} );

	useEffect( () => {
		setIsUnLinked( unlinked );
	}, [ unlinked ] );

	useEffect( () => {
		if ( ! hasInitializedSidebar && areMetaBoxesInitialized ) {
			openGeneralSidebar( 'newspack-network-incoming-post/newspack-network-content-distribution-panel' );
			setHasInitializedSidebar( true ); // We only want to strongarm this once.
		}
	}, [ areMetaBoxesInitialized ] );

	useEffect( () => {
		createNotice(
			'warning',
			isUnLinked
				? sprintf(
						// translators: %s: original site URL.
						__( 'Originally distributed from %s.', 'newspack-network' ),
						originalSiteUrl
				  )
				: sprintf(
						// translators: %s: original site URL.
						__( 'Distributed from %s.', 'newspack-network' ),
						originalSiteUrl
				  ),

			{
				id: 'newspack-network-incoming-post-notice',
			}
		);

		const lockName = 'distributed-incoming-post-lock';
		if ( isUnLinked ) {
			unlockPostAutosaving( lockName );
		} else {
			lockPostAutosaving( lockName );
		}
		// Toggle the CSS overlay.
		document.querySelector( '#editor' )?.classList.toggle( 'newspack-network-incoming-post-linked', ! isUnLinked );
	}, [ isUnLinked ] );

	const toggleUnlinkedState = async ( _unlinked: boolean ) => {
		return apiFetch< { unlinked: boolean } >( {
			path: `newspack-network/v1/content-distribution/unlink/${ postId }`,
			method: 'POST',
			data: {
				unlinked: _unlinked,
			},
		} )
			.then( data => {
				setIsUnLinked( data.unlinked );
				// On WordPress 7.2+ the sidebar fields lock on the post's unlinked state (see
				// linked-fields.js), so the editor's copy has to carry the new value. Receiving it
				// as saved, not as an edit, keeps it out of the next save.
				const record = wp.data.select( 'core' ).getEntityRecord( 'postType', postType, postId );
				if ( record ) {
					receiveEntityRecords( 'postType', postType, [ { ...record, newspack_network_unlinked: data.unlinked } ], undefined, false );
				}
			} )
			.catch( error => createNotice( 'error', error.message ) );
	};

	const toggleUnlinkedClicked = ( _unlinked: boolean ) => {
		setIsUnLinkedToggling( true );
		if ( isUnLinked ) {
			// For relinking, we need to save the post (it will be overwritten by the origin post)
			// to avoid the browser warning when reloading.
			// `dispatch( storeName )` resolves to `unknown` for plain string store names; cast to
			// the subset of action creators used here.
			( wp.data.dispatch( 'core/editor' ) as { savePost: () => Promise< void > } ).savePost().then( () => {
				// Remove the 'draft saved' notice.
				( wp.data.dispatch( 'core/notices' ) as { removeNotice: ( id: string ) => void } ).removeNotice( 'SAVE_POST_NOTICE_ID' );
				toggleUnlinkedState( _unlinked ).then( () => {
					setIsUnLinkedToggling( false );
					setIsUnLinked( false );
					window.location.reload();
				} ); // Reload to get the origin post content.
			} );
		} else {
			toggleUnlinkedState( _unlinked ).then( () => {
				setIsUnLinkedToggling( false );
				createNotice(
					'info',
					sprintf(
						// translators: %s: post type
						__( '%s has been unlinked', 'newspack-network' ),
						newspack_network_incoming_post.postTypeLabel
					),
					{
						type: 'snackbar',
						isDismissible: true,
						autoDismiss: true,
						autoDismissTimeout: 3000,
					}
				);
			} );
		}
	};

	return (
		<>
			<ContentDistributionPanel
				header={
					isUnLinked
						? sprintf(
								// translators: %1$s: post type
								__(
									'This %1$s has been unlinked from its origin. Edits to the origin %1$s will not update this version.',
									'newspack-network'
								),
								newspack_network_incoming_post.postTypeLabel.toLowerCase()
						  )
						: sprintf(
								// translators: %1$s: post type
								__( 'This %1$s is linked to its origin. Edits to the origin %1$s will update this version.', 'newspack-network' ),
								newspack_network_incoming_post.postTypeLabel.toLowerCase()
						  )
				}
				buttons={
					<>
						<Button variant="secondary" target="_blank" href={ originalPostEditUrl }>
							{ sprintf(
								// translators: %s: post type
								__( 'Edit origin %s', 'newspack-network' ),
								newspack_network_incoming_post.postTypeLabel.toLowerCase()
							) }
						</Button>
						<Button
							variant={ isUnLinked ? 'primary' : 'secondary' }
							isDestructive={ ! isUnLinked }
							disabled={ isUnLinkedToggling }
							onClick={ () => {
								setShowConfirmDialog( true );
							} }
						>
							{ isUnLinkedToggling
								? isUnLinked
									? __( 'Relinking…', 'newspack-network' )
									: __( 'Unlinking…', 'newspack-network' )
								: ! isUnLinked
								? sprintf(
										// translators: %s: post type
										__( 'Unlink from origin %s', 'newspack-network' ),
										newspack_network_incoming_post.postTypeLabel.toLowerCase()
								  )
								: sprintf(
										// translators: %s: post type
										__( 'Relink to origin %s', 'newspack-network' ),
										newspack_network_incoming_post.postTypeLabel.toLowerCase()
								  ) }
						</Button>
					</>
				}
			/>
			<ConfirmDialog
				isOpen={ showConfirmDialog }
				onConfirm={ () => {
					toggleUnlinkedClicked( ! isUnLinked );
					setShowConfirmDialog( false );
				} }
				onCancel={ () => setShowConfirmDialog( false ) }
				confirmButtonText={ isUnLinked ? __( 'Relink', 'newspack-network' ) : __( 'Unlink', 'newspack-network' ) }
				size="small"
			>
				{ isUnLinked
					? sprintf(
							// translators: %s: post type
							__( "Are you sure you want to relink this %s to its origin? Any changes you've made will be lost.", 'newspack-network' ),
							newspack_network_incoming_post.postTypeLabel.toLowerCase()
					  )
					: sprintf(
							// translators: %s: post type
							__( 'Are you sure you want to unlink this %s from its origin?', 'newspack-network' ),
							newspack_network_incoming_post.postTypeLabel.toLowerCase()
					  ) }
			</ConfirmDialog>
		</>
	);
}

registerPlugin( 'newspack-network-incoming-post', {
	render: IncomingPost,
	icon: broadcast,
} );
