/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { Notice } from '@wordpress/components';
import { filterSortAndPaginate } from '@wordpress/dataviews';
import type { View } from '@wordpress/dataviews';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Text } from '@wordpress/ui';

/**
 * External dependencies
 */
import { Button, DataViews, Page, formatSiteDateTime, useConfirmDialog } from 'newspack-components';

/**
 * Internal dependencies
 */
import ApprovalRule from './approval-rule';
import { APP_IDS, APPS, EDITABLE_JOBS, JOBS, appName, reachOf, type Connection } from './data';
import ConnectionDrawer from './connection-drawer';
import { ConnectionApp, ConnectionPerson, ConnectionStatus } from './connection-fields';
import JobIcon from './job-icon';
import './connections.scss';

const NAMESPACE = '/agent-access/v1/settings/connections';

const removeMessage = ( { person, app }: Connection ) =>
	sprintf(
		/* translators: 1: a person's name, 2: an AI app, such as Claude. */
		__(
			'%1$s’s %2$s connection loses access to your site right away. If they connect again, you may need to approve it.',
			'botcreds-agent-access'
		),
		person,
		appName( app )
	);

const getTitle = ( item: Connection ) => JOBS[ item.job ].title;
const isEditable = ( item: Connection ) => EDITABLE_JOBS.includes( item.job );

/**
 * Every connection on the site. A person has one per AI app.
 *
 * @param props          Component props.
 * @param props.tabs     The tab bar.
 * @param props.onNotice Shows a snackbar.
 * @param props.onEmpty  There is nothing to list. Told whether that's because the last connection was just removed.
 */
const Connections = ( {
	tabs,
	onNotice,
	onEmpty,
}: {
	tabs: React.ReactNode;
	onNotice: ( message: string ) => void;
	onEmpty: ( wasRemoved: boolean ) => void;
} ) => {
	const [ items, setItems ] = useState< Connection[] | null >( null );
	const [ error, setError ] = useState( '' );
	const [ failed, setFailed ] = useState( '' );
	const [ target, setTarget ] = useState< Connection | null >( null );
	const [ editing, setEditing ] = useState< Connection | null >( null );
	const [ view, setView ] = useState< View >( {
		type: 'table',
		page: 1,
		perPage: 20,
		search: '',
		filters: [],
		sort: { field: 'lastUsed', direction: 'desc' },
		titleField: 'job',
		descriptionField: 'reach',
		mediaField: 'image',
		fields: [ 'status', 'person', 'app', 'lastUsed' ],
		layout: {},
	} );
	const { confirmDialog, requestConfirm } = useConfirmDialog( {
		title: __( 'Remove connection', 'botcreds-agent-access' ),
		message: target ? removeMessage( target ) : '',
		confirmButtonText: __( 'Remove', 'botcreds-agent-access' ),
		isDestructive: true,
	} );

	const [ busy, setBusy ] = useState< string[] >( [] );
	// Only the latest request may set the list, so a slow earlier one can't overwrite it.
	const latest = useRef( 0 );

	const load = () => {
		const request = ++latest.current;
		// Retrying a failed first load brings back the table's spinner.
		if ( null === items ) {
			setError( '' );
		}
		return apiFetch< Connection[] >( { path: NAMESPACE } ).then(
			next => {
				if ( request !== latest.current ) {
					return;
				}
				setItems( next );
				setError( '' );
			},
			( err: { message?: string } ) => {
				if ( request === latest.current ) {
					setError( err.message || __( 'Connections couldn’t load. Try again.', 'botcreds-agent-access' ) );
				}
			}
		);
	};
	// Load once on mount. Later loads follow a change or a retry.
	useEffect( () => {
		load();
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	// Closing the drawer moves focus to its row. A row can also leave the list, removed or filtered out by a reload
	// that lands later, so keep the one to use instead; '' when no rows are left.
	const rowFocus = useRef< { id: string; fallback: string; move: boolean } | null >( null );
	const jobTitles = useRef( new Map< string, HTMLElement >() );
	const emptyFocus = useRef< HTMLElement | null >( null );
	useEffect( () => {
		const row = rowFocus.current;
		// eslint-disable-next-line @wordpress/no-global-active-element
		const isLost = ! document.activeElement || document.activeElement === document.body;
		if ( ! row || ( ! row.move && ! isLost ) ) {
			return;
		}
		const fallback = row.fallback ? jobTitles.current.get( row.fallback ) : emptyFocus.current;
		const next = jobTitles.current.get( row.id ) ?? fallback;
		if ( next ) {
			next.focus();
			row.move = false;
		}
	}, [ items, editing, view.page ] );

	// DataViews mounts each `render` as a component, so a new function on reload would remount the row and drop its focus.
	const columns = useMemo(
		() => [
			{
				id: 'job',
				label: __( 'Job', 'botcreds-agent-access' ),
				enableHiding: false,
				enableGlobalSearch: true,
				getValue: ( { item }: { item: Connection } ) => getTitle( item ),
				render: ( { item }: { item: Connection } ) => {
					const ref = ( node: HTMLElement | null ) => {
						if ( node ) {
							jobTitles.current.set( item.id, node );
						} else {
							jobTitles.current.delete( item.id );
						}
					};
					return isEditable( item ) ? (
						<Button
							ref={ ref }
							variant="link"
							onClick={ () => setEditing( item ) }
							aria-label={ sprintf(
								/* translators: 1: what the connection does, 2: a person's name, 3: an AI app, such as Claude. */
								__( '%1$s, connected by %2$s in %3$s: edit', 'botcreds-agent-access' ),
								getTitle( item ),
								item.person,
								appName( item.app )
							) }
						>
							{ getTitle( item ) }
						</Button>
					) : (
						<span ref={ ref } tabIndex={ -1 }>
							{ getTitle( item ) }
							<span className="screen-reader-text">
								{ sprintf(
									/* translators: 1: a person's name, 2: an AI app, such as Claude. */
									__( ', connected by %1$s in %2$s', 'botcreds-agent-access' ),
									item.person,
									appName( item.app )
								) }
							</span>
						</span>
					);
				},
			},
			{
				id: 'image',
				label: __( 'Icon', 'botcreds-agent-access' ),
				type: 'media' as const,
				enableSorting: false,
				filterBy: false as const,
				render: ( { item }: { item: Connection } ) => <JobIcon job={ item.job } />,
			},
			{
				id: 'reach',
				label: __( 'What it can do', 'botcreds-agent-access' ),
				enableSorting: false,
				enableHiding: false,
				filterBy: false as const,
				getValue: ( { item }: { item: Connection } ) => reachOf( item ),
			},
			{
				id: 'status',
				label: __( 'Status', 'botcreds-agent-access' ),
				elements: [
					{ value: 'active', label: __( 'Active', 'botcreds-agent-access' ) },
					{ value: 'pending', label: __( 'Needs approval', 'botcreds-agent-access' ) },
				],
				filterBy: { operators: [ 'isAny' as const ] },
				render: ( { item }: { item: Connection } ) => <ConnectionStatus status={ item.status } />,
			},
			{
				id: 'person',
				label: __( 'Connected by', 'botcreds-agent-access' ),
				enableGlobalSearch: true,
				filterBy: { operators: [ 'isAny' as const ] },
				render: ( { item }: { item: Connection } ) => <ConnectionPerson person={ item.person } avatar={ item.avatar } />,
			},
			{
				id: 'app',
				label: __( 'App', 'botcreds-agent-access' ),
				enableGlobalSearch: true,
				elements: APP_IDS.map( id => ( { value: id, label: APPS[ id ] } ) ),
				filterBy: { operators: [ 'isAny' as const ] },
				render: ( { item }: { item: Connection } ) => <ConnectionApp app={ item.app } />,
			},
			{
				id: 'lastUsed',
				label: __( 'Last used', 'botcreds-agent-access' ),
				filterBy: false as const,
				getValue: ( { item }: { item: Connection } ) => item.lastUsed || '',
				render: ( { item }: { item: Connection } ) =>
					item.lastUsed ? (
						<span className="newspack-dataviews__date">{ formatSiteDateTime( item.lastUsed ) }</span>
					) : (
						<>
							<span className="newspack-text-muted" aria-hidden="true">
								—
							</span>
							<span className="screen-reader-text">{ __( 'Not used yet', 'botcreds-agent-access' ) }</span>
						</>
					),
			},
		],
		[]
	);
	const fields = useMemo( () => {
		const people = [ ...new Set( ( items || [] ).map( item => item.person ) ) ].map( name => ( { value: name, label: name } ) );
		return columns.map( column => ( 'person' === column.id ? { ...column, elements: people } : column ) );
	}, [ columns, items ] );
	const { data, paginationInfo } = filterSortAndPaginate( items || [], view, fields );
	// Removing or approving the last row on a page, filtered or not, would otherwise leave that page empty.
	const lastPage = Math.max( 1, paginationInfo.totalPages );
	useEffect( () => {
		if ( ( view.page ?? 1 ) > lastPage ) {
			setView( current => ( { ...current, page: lastPage } ) );
		}
	}, [ lastPage, view.page ] );

	// The list reloads either way, since a change that failed usually means the row is out of date.
	const act = ( id: string, request: () => Promise< unknown >, message: string ) => {
		setBusy( ids => [ ...ids, id ] );
		setFailed( '' );
		return request()
			.then(
				() => {
					onNotice( message );
					return load();
				},
				( err: { message?: string } ) => {
					// The row snaps back, so say why where it stays readable.
					setFailed( err.message || __( 'The connection wasn’t changed. Try again.', 'botcreds-agent-access' ) );
					return load();
				}
			)
			.finally( () => setBusy( ids => ids.filter( busyId => busyId !== id ) ) );
	};
	const count = items?.length ?? 0;
	const keepFocus = ( id: string, move: boolean ) => {
		const rows = filterSortAndPaginate( items || [], { ...view, page: 1, perPage: count }, fields ).data;
		const index = rows.findIndex( row => row.id === id );
		rowFocus.current = { id, fallback: ( rows[ index + 1 ] ?? rows[ index - 1 ] )?.id ?? '', move };
	};
	const actions = [
		{
			id: 'edit',
			label: __( 'Edit', 'botcreds-agent-access' ),
			isEligible: isEditable,
			callback: ( [ item ]: Connection[] ) => setEditing( item ),
		},
		{
			id: 'approve',
			label: __( 'Approve', 'botcreds-agent-access' ),
			isEligible: ( item: Connection ) => 'pending' === item.status && ! busy.includes( item.id ),
			callback: ( [ item ]: Connection[] ) => {
				keepFocus( item.id, false );
				return act(
					item.id,
					() => {
						// Show the approval at once. A failure reloads the list, which puts it back.
						setItems( current => ( current || [] ).map( row => ( row.id === item.id ? { ...row, status: 'active' } : row ) ) );
						return apiFetch( { path: `${ NAMESPACE }/${ item.user }/approve`, method: 'POST', data: { uuid: item.id } } );
					},
					__( 'Connection approved.', 'botcreds-agent-access' )
				);
			},
		},
		{
			id: 'remove',
			label: __( 'Remove', 'botcreds-agent-access' ),
			isDestructive: true,
			isEligible: ( item: Connection ) => ! busy.includes( item.id ),
			callback: ( [ item ]: Connection[] ) => {
				setTarget( item );
				requestConfirm( () => {
					keepFocus( item.id, true );
					return act(
						item.id,
						() => {
							// Drop the row at once. A failure reloads the list, which puts it back.
							setItems( current => ( current || [] ).filter( row => row.id !== item.id ) );
							return apiFetch( { path: `${ NAMESPACE }/${ item.user }?uuid=${ encodeURIComponent( item.id ) }`, method: 'DELETE' } );
						},
						__( 'Connection removed.', 'botcreds-agent-access' )
					);
				} );
			},
		},
	];
	// While loading, the table shows its spinner. After a failed first load, only the error shows.
	const showTable = count > 0 || ! error;
	// A removal empties the list before it's saved, so wait for it: one that fails puts its row back. If the reload
	// fails too, stay here with the errors, since the connection may still work.
	const isEmpty = null !== items && 0 === count && ! busy.length && ! error;
	useEffect( () => {
		if ( isEmpty ) {
			onEmpty( null !== rowFocus.current );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ isEmpty ] );
	const countLabel = ( total: number, formatted: string ) =>
		/* translators: %s: number of connections. */
		sprintf( _n( '%s connection', '%s connections', total, 'botcreds-agent-access' ), formatted );

	return (
		<Page
			breadcrumbItems={ [
				{ label: __( 'AI', 'botcreds-agent-access' ) },
				! count
					? { label: __( 'Connections', 'botcreds-agent-access' ) }
					: { label: __( 'Connections', 'botcreds-agent-access' ), count, countLabel: countLabel( count, String( count ) ) },
			] }
			subTitle={ __( 'Each person connects their own AI apps, and you decide what they can do.', 'botcreds-agent-access' ) }
			tabbedNavigation={ tabs }
		>
			{ error && (
				<Notice
					className="newspack-wizard__load-error"
					status="error"
					isDismissible={ false }
					politeness="polite"
					actions={ [ { label: __( 'Try Again', 'botcreds-agent-access' ), onClick: load } ] }
				>
					{ error }
				</Notice>
			) }
			{ failed && (
				<Notice className="newspack-wizard__load-error" status="error" onRemove={ () => setFailed( '' ) }>
					{ failed }
				</Notice>
			) }
			{ showTable && (
				<div className="newspack-wizard__content newspack-wizard__content--full-width">
					<DataViews
						isLoading={ ! count }
						data={ data }
						fields={ fields }
						view={ view }
						onChangeView={ setView }
						actions={ actions }
						paginationInfo={ paginationInfo }
						defaultLayouts={ { table: {} } }
						getItemId={ ( item: Connection ) => item.id }
						countLabel={ countLabel }
						titleShare={ 26 }
						search
						inlineFilters
						empty={
							<Text variant="body-md" render={ <p ref={ emptyFocus as React.RefObject< HTMLParagraphElement > } tabIndex={ -1 } /> }>
								{ __( 'No connections match your search or filters.', 'botcreds-agent-access' ) }
							</Text>
						}
					/>
					{ count > 0 && (
						<div className="newspack-ai-connections__rule">
							<ApprovalRule onNotice={ onNotice } />
						</div>
					) }
				</div>
			) }
			{ confirmDialog }
			<ConnectionDrawer
				item={ editing }
				onClose={ () => {
					if ( editing ) {
						keepFocus( editing.id, true );
					}
					setEditing( null );
				} }
				onChanged={ load }
				onNotice={ onNotice }
				onFailed={ setFailed }
			/>
		</Page>
	);
};

export default Connections;
