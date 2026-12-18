/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { Notice } from '@wordpress/components';
import { filterSortAndPaginate } from '@wordpress/dataviews';
import type { View } from '@wordpress/dataviews';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { EmptyState, Stack, Text } from '@wordpress/ui';

/**
 * External dependencies
 */
import { Button, DataViews, Page, StatusBadge, formatSiteDateTime, useConfirmDialog } from 'newspack-components';

/**
 * Internal dependencies
 */
import { JOBS, reachOf, type Connection } from './data';
import ConnectionDrawer from './connection-drawer';
import JobImage from './job-image';

const NAMESPACE = '/agent-access/v1/settings/connections';

const removeMessage = ( person: string ) =>
	sprintf(
		/* translators: %s: a person's name. */
		__(
			'%s won’t be able to use their AI app with your site. If they connect again, the House Rules decide whether it waits for your approval.',
			'botcreds-agent-access'
		),
		person
	);

const getTitle = ( item: Connection ) => JOBS[ item.job ].title;

/**
 * Every connection on the site, one per person.
 *
 * @param props          Component props.
 * @param props.tabs     The tab bar.
 * @param props.onNotice Shows a snackbar.
 */
const Connections = ( { tabs, onNotice }: { tabs: React.ReactNode; onNotice: ( message: string ) => void } ) => {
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
		fields: [ 'person', 'status', 'lastUsed' ],
		layout: {},
	} );
	const { confirmDialog, requestConfirm } = useConfirmDialog( {
		title: __( 'Remove connection', 'botcreds-agent-access' ),
		message: target ? removeMessage( target.person ) : '',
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
					setError( err.message || __( 'Connections couldn’t load.', 'botcreds-agent-access' ) );
				}
			}
		);
	};
	// Load once on mount. Later loads follow a change or a retry.
	useEffect( () => {
		load();
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	const fields = useMemo(
		() => [
			{
				id: 'job',
				label: __( 'Job', 'botcreds-agent-access' ),
				enableHiding: false,
				enableGlobalSearch: true,
				getValue: ( { item }: { item: Connection } ) => getTitle( item ),
				render: ( { item }: { item: Connection } ) => (
					<Stack gap="md" align="start">
						<JobImage job={ item.job } size="sm" />
						<Stack direction="column" gap="xs">
							<Button
								variant="link"
								className="newspack-ai__job-button"
								onClick={ () => setEditing( item ) }
								aria-label={ sprintf(
									/* translators: 1: what the connection does, 2: a person's name. */
									__( '%1$s, connected by %2$s: change what it can do', 'botcreds-agent-access' ),
									getTitle( item ),
									item.person
								) }
							>
								{ getTitle( item ) }
							</Button>
							<Text
								variant="body-sm"
								render={ <span /> }
								className={ 'allow' === item.publishing ? 'newspack-ai__reach is-open' : 'newspack-ai__reach' }
							>
								{ reachOf( item ) }
							</Text>
						</Stack>
					</Stack>
				),
			},
			{
				id: 'person',
				label: __( 'Connected by', 'botcreds-agent-access' ),
				enableGlobalSearch: true,
				elements: [ ...new Set( ( items || [] ).map( item => item.person ) ) ].map( name => ( { value: name, label: name } ) ),
				filterBy: { operators: [ 'isAny' as const ] },
			},
			{
				id: 'status',
				label: __( 'Status', 'botcreds-agent-access' ),
				elements: [
					{ value: 'active', label: __( 'Active', 'botcreds-agent-access' ) },
					{ value: 'pending', label: __( 'Needs approval', 'botcreds-agent-access' ) },
				],
				filterBy: { operators: [ 'isAny' as const ] },
				render: ( { item }: { item: Connection } ) =>
					'pending' === item.status ? (
						<StatusBadge status="attention">{ __( 'Needs approval', 'botcreds-agent-access' ) }</StatusBadge>
					) : (
						<StatusBadge status="active">{ __( 'Active', 'botcreds-agent-access' ) }</StatusBadge>
					),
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
							<span aria-hidden="true">—</span>
							<span className="screen-reader-text">{ __( 'Not used yet', 'botcreds-agent-access' ) }</span>
						</>
					),
			},
		],
		[ items ]
	);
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
					setFailed( err.message || __( 'That didn’t work. Try again.', 'botcreds-agent-access' ) );
					return load();
				}
			)
			.finally( () => setBusy( ids => ids.filter( busyId => busyId !== id ) ) );
	};
	const actions = [
		{
			id: 'edit',
			label: __( 'Change what it can do', 'botcreds-agent-access' ),
			callback: ( [ item ]: Connection[] ) => setEditing( item ),
		},
		{
			id: 'approve',
			label: __( 'Approve', 'botcreds-agent-access' ),
			isEligible: ( item: Connection ) => 'pending' === item.status && ! busy.includes( item.id ),
			callback: ( [ item ]: Connection[] ) =>
				act(
					item.id,
					() => {
						// Show the approval at once. A failure reloads the list, which puts it back.
						setItems( current => ( current || [] ).map( row => ( row.id === item.id ? { ...row, status: 'active' } : row ) ) );
						return apiFetch( { path: `${ NAMESPACE }/${ item.id }/approve`, method: 'POST', data: { uuid: item.uuid } } );
					},
					__( 'Connection approved.', 'botcreds-agent-access' )
				),
		},
		{
			id: 'remove',
			label: __( 'Remove', 'botcreds-agent-access' ),
			isDestructive: true,
			isEligible: ( item: Connection ) => ! busy.includes( item.id ),
			callback: ( [ item ]: Connection[] ) => {
				setTarget( item );
				requestConfirm( () =>
					act(
						item.id,
						() => {
							// Drop the row at once. A failure reloads the list, which puts it back.
							setItems( current => ( current || [] ).filter( row => row.id !== item.id ) );
							return apiFetch( { path: `${ NAMESPACE }/${ item.id }?uuid=${ encodeURIComponent( item.uuid ) }`, method: 'DELETE' } );
						},
						__( 'Connection removed.', 'botcreds-agent-access' )
					)
				);
			},
		},
	];
	const count = items?.length ?? 0;
	// While loading, the table shows its spinner. After a failed first load, only the error shows.
	const showTable = null === items ? ! error : count > 0;
	const showEmpty = null !== items && 0 === count;
	const countLabel = ( total: number, formatted: string ) =>
		/* translators: %s: number of connections. */
		sprintf( _n( '%s connection', '%s connections', total, 'botcreds-agent-access' ), formatted );

	return (
		<Page
			breadcrumbItems={ [
				{ label: __( 'Newspack AI', 'botcreds-agent-access' ) },
				null === items
					? { label: __( 'Connections', 'botcreds-agent-access' ) }
					: { label: __( 'Connections', 'botcreds-agent-access' ), count, countLabel: countLabel( count, String( count ) ) },
			] }
			subTitle={ __( 'Each person connects their own AI app, and you decide what it can do.', 'botcreds-agent-access' ) }
			actions={ count ? [ { type: 'primary', label: __( 'Add Connection', 'botcreds-agent-access' ), href: '#/start' } ] : undefined }
			tabbedNavigation={ tabs }
		>
			{ error && (
				<Stack direction="column" align="start" gap="md" className="newspack-ai__notice">
					<Notice status="error" isDismissible={ false } politeness="polite">
						{ error }
					</Notice>
					<Button variant="secondary" onClick={ load }>
						{ __( 'Try Again', 'botcreds-agent-access' ) }
					</Button>
				</Stack>
			) }
			{ failed && (
				<Notice status="error" onRemove={ () => setFailed( '' ) } className="newspack-ai__notice">
					{ failed }
				</Notice>
			) }
			{ showTable && (
				<DataViews
					isLoading={ null === items }
					data={ data }
					fields={ fields }
					view={ view }
					onChangeView={ setView }
					actions={ actions }
					paginationInfo={ paginationInfo }
					defaultLayouts={ { table: {} } }
					getItemId={ ( item: Connection ) => item.id }
					fitColumns={ [ 'status' ] }
					countLabel={ countLabel }
					search
					inlineFilters
					empty={
						<Text variant="body-md" render={ <p /> } className="newspack-ai__muted">
							{ __( 'No connections match.', 'botcreds-agent-access' ) }
						</Text>
					}
				/>
			) }
			{ showEmpty && (
				<Stack direction="column" align="center" className="newspack-ai__empty">
					<EmptyState.Root>
						<EmptyState.Title>{ __( 'No connections yet', 'botcreds-agent-access' ) }</EmptyState.Title>
						<EmptyState.Description>
							{ __( 'Connect Claude or ChatGPT and give it a first job.', 'botcreds-agent-access' ) }
						</EmptyState.Description>
						<EmptyState.Actions>
							<Button __next40pxDefaultSize variant="primary" href="#/start">
								{ __( 'Add Connection', 'botcreds-agent-access' ) }
							</Button>
						</EmptyState.Actions>
					</EmptyState.Root>
				</Stack>
			) }
			{ confirmDialog }
			<ConnectionDrawer item={ editing } onClose={ () => setEditing( null ) } onChanged={ load } onNotice={ onNotice } />
		</Page>
	);
};

export default Connections;
