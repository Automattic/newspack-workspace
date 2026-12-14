import apiFetch from '@wordpress/api-fetch';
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
import { Text } from '@wordpress/ui';
import CardSortableList from 'newspack-components/dist/esm/card-sortable-list';

import { notifyError } from '../../notices';
import { errorMessage } from '../../utils/errors';
import LocalListDeleteModal from './local-list-delete-modal';
import LocalListModal from './local-list-modal';
import { groupListsBySection, moveItem } from './sections-api';

import type { ReactElement } from 'react';
import type { ListKind, ListSection, SubscriptionListRow } from './types';

interface ListsSectionProps {
	lists?: SubscriptionListRow[];
	sections?: ListSection[];
	isLoading: boolean;
	error: unknown;
	canAddLocal: boolean;
	onPatchList: ( dbId: number, patch: Partial< SubscriptionListRow > ) => Promise< SubscriptionListRow >;
	onReorderLists?: ( dbIds: number[] ) => Promise< void >;
	onLocalListChanged?: () => void;
}

// `null` = closed, `'add'` = create modal, `{ list, kind }` = edit modal pre-populated.
type ModalState = null | 'add' | { list: SubscriptionListRow; kind: ListKind };

export default function ListsSection( {
	lists,
	sections = [],
	isLoading,
	error,
	canAddLocal,
	onPatchList,
	onReorderLists,
	onLocalListChanged,
}: ListsSectionProps ): ReactElement {
	const [ modalState, setModalState ] = useState< ModalState >( null );
	const [ deletingId, setDeletingId ] = useState< number | null >( null );
	const [ pendingDelete, setPendingDelete ] = useState< SubscriptionListRow | null >( null );
	const closeModal = () => setModalState( null );
	const cancelDelete = () => setPendingDelete( null );

	const confirmDelete = async () => {
		if ( ! pendingDelete ) {
			return;
		}
		const list = pendingDelete;
		setDeletingId( list.db_id );
		try {
			await apiFetch( {
				path: `/newspack-newsletters/v1/lists/local/${ list.db_id }`,
				method: 'DELETE',
			} );
			if ( onLocalListChanged ) {
				onLocalListChanged();
			}
			setPendingDelete( null );
		} catch ( err ) {
			notifyError( errorMessage( err ) || __( 'Could not delete the local list.', 'newspack-newsletters' ) );
			setPendingDelete( null );
		} finally {
			setDeletingId( null );
		}
	};

	const handleToggleActive = async ( list: SubscriptionListRow, next: boolean ) => {
		try {
			await onPatchList( list.db_id, { active: next } );
		} catch ( err ) {
			notifyError( errorMessage( err ) || __( 'Could not update the subscription list.', 'newspack-newsletters' ) );
		}
	};

	const handleReorder = async ( groupLists: SubscriptionListRow[], from: number, to: number ) => {
		if ( ! onReorderLists ) {
			return;
		}
		try {
			await onReorderLists( moveItem( groupLists, from, to ).map( list => list.db_id ) );
		} catch ( err ) {
			notifyError( errorMessage( err ) || __( 'Couldn’t save the new order. Try again.', 'newspack-newsletters' ) );
		}
	};

	const handleModalSaved = () => {
		if ( onLocalListChanged ) {
			onLocalListChanged();
		}
	};

	if ( error ) {
		return (
			<Card>
				<CardHeader>
					<h2>{ __( 'Subscription lists', 'newspack-newsletters' ) }</h2>
				</CardHeader>
				<CardBody>
					<Notice status="error" isDismissible={ false }>
						{ errorMessage( error ) || __( 'Could not load lists from the configured provider.', 'newspack-newsletters' ) }
					</Notice>
				</CardBody>
			</Card>
		);
	}

	if ( isLoading ) {
		return (
			<Card>
				<CardHeader>
					<h2>{ __( 'Subscription lists', 'newspack-newsletters' ) }</h2>
				</CardHeader>
				<CardBody>
					<p>{ __( 'Loading lists…', 'newspack-newsletters' ) }</p>
				</CardBody>
			</Card>
		);
	}

	const renderModal = () => {
		if ( ! modalState ) {
			return null;
		}
		if ( modalState === 'add' ) {
			return <LocalListModal key="add:local" list={ null } kind="local" onClose={ closeModal } onSaved={ handleModalSaved } />;
		}
		return (
			<LocalListModal
				key={ `edit:${ modalState.kind }:${ modalState.list?.db_id }` }
				list={ modalState.list }
				kind={ modalState.kind }
				onClose={ closeModal }
				onSaved={ handleModalSaved }
			/>
		);
	};

	if ( ! lists?.length ) {
		return (
			<Card>
				<CardHeader>
					<h2>{ __( 'Subscription lists', 'newspack-newsletters' ) }</h2>
					{ canAddLocal && (
						<Button variant="secondary" onClick={ () => setModalState( 'add' ) }>
							{ __( 'Add new local list', 'newspack-newsletters' ) }
						</Button>
					) }
				</CardHeader>
				<CardBody>
					<p>
						{ __(
							'No lists found for the configured provider yet. Save provider settings first if you have just connected.',
							'newspack-newsletters'
						) }
					</p>
				</CardBody>
				{ renderModal() }
			</Card>
		);
	}

	return (
		<Card>
			<CardHeader>
				<h2>{ __( 'Subscription lists', 'newspack-newsletters' ) }</h2>
				{ canAddLocal && (
					<Button variant="secondary" onClick={ () => setModalState( 'add' ) }>
						{ __( 'Add new local list', 'newspack-newsletters' ) }
					</Button>
				) }
			</CardHeader>
			<CardBody>
				<VStack spacing={ 6 }>
					<span>{ __( 'Manage which lists are available for subscription.', 'newspack-newsletters' ) }</span>
					{ groupListsBySection( lists, sections ).map( group => (
						<VStack key={ group.section?.id || 0 } spacing={ 3 }>
							{ sections.length > 0 && (
								<VStack spacing={ 1 }>
									{ /* eslint-disable-next-line jsx-a11y/heading-has-content -- content is supplied via the Text children through @wordpress/ui's render prop. */ }
									<Text variant="heading-sm" render={ <h3 /> }>
										{ group.section ? group.section.name : __( 'Without a section', 'newspack-newsletters' ) }
									</Text>
									{ ! group.section && (
										<Text variant="body-sm">
											{ __( 'Lists without a section appear first, above the sections.', 'newspack-newsletters' ) }
										</Text>
									) }
								</VStack>
							) }
							<CardSortableList
								headingLevel={ sections.length > 0 ? 4 : 3 }
								disabled={ deletingId !== null }
								items={ group.lists.map( list => {
									const isLocal = list.type === 'local';
									const needsAudience = isLocal && ! list.audience;
									const title = list.title || list.name || list.remote_name || __( '(unnamed list)', 'newspack-newsletters' );
									const actions: { label: string; action: () => void; destructive?: boolean }[] = [
										{
											label: __( 'Edit', 'newspack-newsletters' ),
											action: () => setModalState( { list, kind: isLocal ? 'local' : 'esp' } ),
										},
									];
									if ( isLocal ) {
										actions.push( {
											label: __( 'Delete', 'newspack-newsletters' ),
											action: () => setPendingDelete( list ),
											destructive: true,
										} );
									}
									return {
										id: list.db_id,
										title,
										description: needsAudience
											? __( 'Configure an audience to enable this list.', 'newspack-newsletters' )
											: list.description,
										badge: list.type_label ? { label: list.type_label } : undefined,
										toggleChecked: !! list.active && ! needsAudience,
										onToggleChange: needsAudience ? undefined : () => handleToggleActive( list, ! list.active ),
										actions,
										actionsLabel: sprintf(
											// translators: %s is the list name.
											__( 'Actions for %s', 'newspack-newsletters' ),
											title
										),
									};
								} ) }
								onDragCallback={ ( from, to ) => handleReorder( group.lists, from, to ) }
							/>
						</VStack>
					) ) }
				</VStack>
			</CardBody>

			{ renderModal() }

			<LocalListDeleteModal
				list={ pendingDelete }
				onConfirm={ confirmDelete }
				onCancel={ cancelDelete }
				isBusy={ deletingId === pendingDelete?.db_id }
			/>
		</Card>
	);
}
