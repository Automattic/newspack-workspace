import { useCallback, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import SectionDeleteModal from '../admin-shell/screens/settings/section-delete-modal';
import SectionModal from '../admin-shell/screens/settings/section-modal';
import { deleteSection } from '../admin-shell/screens/settings/sections-api';
import type { ListSection } from '../admin-shell/screens/settings/types';
import { errorMessage } from '../admin-shell/utils/errors';
import { EVENTS } from './events';

interface SectionDetail {
	section?: ListSection;
}

type ModalState = null | { section: ListSection | null };

/**
 * Opens the section modals for the Newsletters wizard, which asks for them with
 * document events and reloads when this host reports a save or a delete.
 */
export default function SectionModalHost() {
	const [ modalState, setModalState ] = useState< ModalState >( null );
	const [ pendingDelete, setPendingDelete ] = useState< ListSection | null >( null );
	const [ isDeleting, setIsDeleting ] = useState( false );
	const [ deleteError, setDeleteError ] = useState( '' );

	useEffect( () => {
		const handleOpen = ( event: Event ) => {
			const section = ( event as CustomEvent< SectionDetail > ).detail?.section;
			setModalState( { section: section?.id ? section : null } );
		};
		const handleConfirmDelete = ( event: Event ) => {
			const section = ( event as CustomEvent< SectionDetail > ).detail?.section;
			if ( section?.id ) {
				setDeleteError( '' );
				setPendingDelete( section );
			}
		};
		document.addEventListener( EVENTS.OPEN_SECTION_MODAL, handleOpen );
		document.addEventListener( EVENTS.OPEN_SECTION_CONFIRM_DELETE, handleConfirmDelete );
		return () => {
			document.removeEventListener( EVENTS.OPEN_SECTION_MODAL, handleOpen );
			document.removeEventListener( EVENTS.OPEN_SECTION_CONFIRM_DELETE, handleConfirmDelete );
		};
	}, [] );

	const handleSaved = useCallback( ( section: ListSection, mode: 'add' | 'edit' ) => {
		document.dispatchEvent( new CustomEvent( EVENTS.SECTION_SAVED, { detail: { section, mode } } ) );
	}, [] );

	const confirmDelete = useCallback( async () => {
		if ( ! pendingDelete ) {
			return;
		}
		setIsDeleting( true );
		setDeleteError( '' );
		try {
			await deleteSection( pendingDelete.id );
			document.dispatchEvent( new CustomEvent( EVENTS.SECTION_DELETED, { detail: { sectionId: pendingDelete.id } } ) );
			setPendingDelete( null );
		} catch ( err ) {
			setDeleteError( errorMessage( err ) || __( 'Couldn’t delete the section. Try again.', 'newspack-newsletters' ) );
		} finally {
			setIsDeleting( false );
		}
	}, [ pendingDelete ] );

	return (
		<>
			{ modalState && (
				<SectionModal
					key={ modalState.section?.id || 'add' }
					section={ modalState.section }
					onClose={ () => setModalState( null ) }
					onSaved={ handleSaved }
				/>
			) }
			<SectionDeleteModal
				section={ pendingDelete }
				onConfirm={ confirmDelete }
				onCancel={ () => setPendingDelete( null ) }
				isBusy={ isDeleting }
				error={ deleteError }
			/>
		</>
	);
}
