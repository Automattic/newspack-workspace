import {
	__experimentalVStack as VStack, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	Button,
	Card,
	CardBody,
	CardHeader,
	Notice,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import CardSortableList from 'newspack-components/dist/esm/card-sortable-list';

import { notifyError, notifySuccess } from '../../notices';
import { errorMessage } from '../../utils/errors';
import SectionDeleteModal from './section-delete-modal';
import SectionModal from './section-modal';
import { deleteSection, moveItem } from './sections-api';

import type { ReactElement } from 'react';
import type { ListSection } from './types';

interface SectionsSectionProps {
	sections: ListSection[];
	isLoading: boolean;
	error: unknown;
	onReorder: ( ids: number[] ) => Promise< void >;
	onChanged: () => void;
}

type ModalState = null | 'add' | ListSection;

export default function SectionsSection( { sections, isLoading, error, onReorder, onChanged }: SectionsSectionProps ): ReactElement {
	const [ modalState, setModalState ] = useState< ModalState >( null );
	const [ pendingDelete, setPendingDelete ] = useState< ListSection | null >( null );
	const [ isDeleting, setIsDeleting ] = useState( false );
	const [ deleteError, setDeleteError ] = useState( '' );

	const handleSaved = ( _section: ListSection, mode: 'add' | 'edit' ) => {
		notifySuccess( 'add' === mode ? __( 'Section added.', 'newspack-newsletters' ) : __( 'Section saved.', 'newspack-newsletters' ) );
		onChanged();
	};

	const confirmDelete = async () => {
		if ( ! pendingDelete ) {
			return;
		}
		setIsDeleting( true );
		setDeleteError( '' );
		try {
			await deleteSection( pendingDelete.id );
			setPendingDelete( null );
			notifySuccess( __( 'Section deleted.', 'newspack-newsletters' ) );
			onChanged();
		} catch ( err ) {
			setDeleteError( errorMessage( err ) || __( 'Couldn’t delete the section. Try again.', 'newspack-newsletters' ) );
		} finally {
			setIsDeleting( false );
		}
	};

	const closeDelete = () => {
		setPendingDelete( null );
		setDeleteError( '' );
	};

	const handleReorder = async ( from: number, to: number ) => {
		try {
			await onReorder( moveItem( sections, from, to ).map( section => section.id ) );
		} catch ( err ) {
			notifyError( errorMessage( err ) || __( 'Couldn’t save the new order. Try again.', 'newspack-newsletters' ) );
		}
	};

	const renderBody = () => {
		if ( error ) {
			return (
				<Notice status="error" isDismissible={ false }>
					{ errorMessage( error ) || __( 'Couldn’t load the sections. Refresh the page to try again.', 'newspack-newsletters' ) }
				</Notice>
			);
		}
		if ( isLoading ) {
			return <p>{ __( 'Loading sections…', 'newspack-newsletters' ) }</p>;
		}
		if ( ! sections.length ) {
			return <p>{ __( 'No sections yet. Add one to group your lists under a heading.', 'newspack-newsletters' ) }</p>;
		}
		return (
			<VStack spacing={ 6 }>
				<span>
					{ __(
						'Group lists under headings on the Newsletters page in My Account. Readers see the sections in this order.',
						'newspack-newsletters'
					) }
				</span>
				<CardSortableList
					disabled={ isDeleting }
					items={ sections.map( section => ( {
						id: section.id,
						title: section.name,
						description: section.description,
						actions: [
							{ label: __( 'Edit', 'newspack-newsletters' ), action: () => setModalState( section ) },
							{ label: __( 'Delete', 'newspack-newsletters' ), action: () => setPendingDelete( section ), destructive: true },
						],
						actionsLabel: sprintf(
							// translators: %s is the section name.
							__( 'Actions for %s', 'newspack-newsletters' ),
							section.name
						),
					} ) ) }
					onDragCallback={ handleReorder }
				/>
			</VStack>
		);
	};

	return (
		<Card>
			<CardHeader>
				<h2>{ __( 'Newsletter Sections', 'newspack-newsletters' ) }</h2>
				<Button variant="secondary" onClick={ () => setModalState( 'add' ) } __next40pxDefaultSize>
					{ __( 'Add Section', 'newspack-newsletters' ) }
				</Button>
			</CardHeader>
			<CardBody>{ renderBody() }</CardBody>
			{ modalState && (
				<SectionModal
					key={ 'add' === modalState ? 'add' : modalState.id }
					section={ 'add' === modalState ? null : modalState }
					onClose={ () => setModalState( null ) }
					onSaved={ handleSaved }
				/>
			) }
			<SectionDeleteModal
				section={ pendingDelete }
				onConfirm={ confirmDelete }
				onCancel={ closeDelete }
				isBusy={ isDeleting }
				error={ deleteError }
			/>
		</Card>
	);
}
