/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { useState, useEffect, useCallback, useMemo, useRef } from '@wordpress/element';
import { useDispatch } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { Spinner } from '@wordpress/components';
import { Stack } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { DataViews, Drawer, StatusBadge } from '../../../../../packages/components/src';
import type { Field, Action, View } from '../../../../../packages/components/src/dataviews';
import { WIZARD_STORE_NAMESPACE } from '../../../../../packages/components/src/wizard/store';
import { API_BASE, WEBHOOK_LOG_STATUS_MAP, formatTimestamp } from './constants';
import type { IntegrationWebhook, WebhookLogItem, WebhookLogResponse, WebhookLogRetentionDays } from './constants';
import { buildWebhookLogQuery, getWebhookResultLabel, getWebhookEmptyMessage } from './webhook-log-utils';
import { WebhookDetails } from './webhook-details';
import { DetailsLink } from './details-link';

const FIT_COLUMNS = [ 'status', 'http_status' ];

const DEFAULT_VIEW: View = {
	type: 'table',
	page: 1,
	perPage: 25,
	sort: { field: 'updated_at', direction: 'desc' },
	search: '',
	fields: [ 'updated_at', 'endpoint', 'status', 'result', 'http_status' ],
	filters: [],
	layout: {},
};

const PER_PAGE_CONFIG = { perPageSizes: [ 10, 25, 50, 100 ] };

const STATUS_FILTER_ELEMENTS = Object.entries( WEBHOOK_LOG_STATUS_MAP ).map( ( [ value, { label } ] ) => ( { value, label } ) );

/**
 * The integration's webhook log: every request its endpoints received and what
 * each led to. The endpoints' URLs are on the integration's settings page.
 *
 * @param props               Props.
 * @param props.integrationId The integration to list.
 * @param props.endpoints     The endpoints the integration declared, offered as a filter.
 */
export const Webhooks = ( { integrationId, endpoints }: { integrationId: string; endpoints: IntegrationWebhook[] } ) => {
	const { addNotice } = useDispatch( WIZARD_STORE_NAMESPACE );

	const [ data, setData ] = useState< WebhookLogItem[] >( [] );
	const [ total, setTotal ] = useState( 0 );
	const [ retentionDays, setRetentionDays ] = useState< WebhookLogRetentionDays >( null );
	const [ hasFailed, setHasFailed ] = useState( false );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ hasLoadedOnce, setHasLoadedOnce ] = useState( false );
	const [ view, setView ] = useState< View >( DEFAULT_VIEW );

	// The request only depends on these parts of the view; hiding a column
	// must not refetch.
	const queryKey = JSON.stringify( buildWebhookLogQuery( view ) );

	// Requests answer in whatever order the server gets to them, so each one
	// takes a number and only the newest may speak for the table.
	const latestRequest = useRef( 0 );

	const fetchEntries = useCallback( () => {
		const request = ++latestRequest.current;
		const isCurrent = () => request === latestRequest.current;
		setIsLoading( true );
		return apiFetch< WebhookLogResponse >( { path: addQueryArgs( `${ API_BASE }/${ integrationId }/webhook-log`, JSON.parse( queryKey ) ) } )
			.then( response => {
				if ( ! isCurrent() ) {
					return;
				}
				setData( response.items );
				setTotal( response.total );
				setRetentionDays( response.retention_days ?? null );
				setHasFailed( false );
			} )
			.catch( () => {
				if ( ! isCurrent() ) {
					return;
				}
				// The rows on screen answered an earlier request, and under a new
				// search or filter they would read as its results. An empty table
				// says the load failed rather than reporting a log with nothing
				// in it.
				setData( [] );
				setTotal( 0 );
				setHasFailed( true );
				addNotice( {
					message: __( 'Failed to load the webhook requests. Please try again.', 'newspack-plugin' ),
					type: 'error',
					id: 'integration-webhook-log-fetch-error',
				} );
			} )
			.finally( () => {
				if ( ! isCurrent() ) {
					return;
				}
				setIsLoading( false );
				setHasLoadedOnce( true );
			} );
	}, [ integrationId, queryKey, addNotice ] );

	useEffect( () => {
		fetchEntries();
	}, [ fetchEntries ] );

	const [ detailsEntry, setDetailsEntry ] = useState< WebhookLogItem | null >( null );
	const [ isDetailsOpen, setIsDetailsOpen ] = useState( false );
	// The entry outlives a close, so the drawer keeps its content while it slides out.
	const openDetails = useCallback( ( item: WebhookLogItem ) => {
		setDetailsEntry( item );
		setIsDetailsOpen( true );
	}, [] );

	const endpointElements = useMemo( () => endpoints.map( ( { endpoint } ) => ( { value: endpoint, label: endpoint } ) ), [ endpoints ] );

	const fields = useMemo< Field< WebhookLogItem >[] >(
		() => [
			{
				id: 'updated_at',
				label: __( 'Received', 'newspack-plugin' ),
				render: ( { item } ) => (
					<DetailsLink onClick={ () => openDetails( item ) }>
						<span className="newspack-dataviews__date">{ formatTimestamp( item.updated_at ) }</span>
					</DetailsLink>
				),
				enableSorting: true,
				enableHiding: false,
			},
			{
				id: 'endpoint',
				label: __( 'Endpoint', 'newspack-plugin' ),
				getValue: ( { item } ) => item.endpoint,
				enableSorting: false,
				elements: endpointElements,
				filterBy: { isPrimary: true, operators: [ 'is' ] },
			},
			{
				id: 'status',
				label: __( 'Status', 'newspack-plugin' ),
				render: ( { item } ) => {
					const mapped = WEBHOOK_LOG_STATUS_MAP[ item.status ];
					return mapped ? (
						<StatusBadge status={ mapped.status } tone={ mapped.tone }>
							{ mapped.label }
						</StatusBadge>
					) : (
						item.status
					);
				},
				enableSorting: false,
				elements: STATUS_FILTER_ELEMENTS,
				filterBy: { isPrimary: true, operators: [ 'is' ] },
			},
			{
				id: 'result',
				label: __( 'Result', 'newspack-plugin' ),
				render: ( { item } ) => {
					const label = getWebhookResultLabel( item );
					return (
						<DetailsLink onClick={ () => openDetails( item ) } title={ label }>
							{ label }
						</DetailsLink>
					);
				},
				enableSorting: false,
			},
			{
				id: 'http_status',
				label: __( 'Response', 'newspack-plugin' ),
				getValue: ( { item } ) => item.http_status,
				enableSorting: false,
			},
			{
				id: 'method',
				label: __( 'Method', 'newspack-plugin' ),
				getValue: ( { item } ) => item.method,
				enableSorting: false,
			},
			{
				id: 'duration_ms',
				label: __( 'Duration (ms)', 'newspack-plugin' ),
				getValue: ( { item } ) => item.duration_ms,
				enableSorting: false,
			},
		],
		[ openDetails, endpointElements ]
	);

	const actions = useMemo< Action< WebhookLogItem >[] >(
		() => [
			{
				id: 'view-details',
				label: __( 'View details', 'newspack-plugin' ),
				callback: items => openDetails( items[ 0 ] ),
			},
		],
		[ openDetails ]
	);

	const paginationInfo = useMemo(
		() => ( {
			totalItems: total,
			totalPages: Math.ceil( total / ( view.perPage || 25 ) ),
		} ),
		[ total, view.perPage ]
	);

	if ( ! hasLoadedOnce ) {
		return (
			<Stack justify="center" align="center">
				<Spinner />
			</Stack>
		);
	}

	return (
		<>
			<DataViews
				fitColumns={ FIT_COLUMNS }
				countLabel={ ( count, formatted ) =>
					sprintf(
						/* translators: %s: number of webhook requests. */
						_n( '%s request', '%s requests', count, 'newspack-plugin' ),
						formatted
					)
				}
				className="newspack-integration-logs"
				data={ data }
				fields={ fields }
				actions={ actions }
				view={ view }
				onChangeView={ setView }
				paginationInfo={ paginationInfo }
				defaultLayouts={ { table: {} } }
				isLoading={ isLoading }
				getItemId={ item => String( item.id ) }
				empty={
					<p>
						{ hasFailed ? __( 'The webhook requests did not load.', 'newspack-plugin' ) : getWebhookEmptyMessage( view, retentionDays ) }
					</p>
				}
				search
				searchLabel={ __( 'Search by reader email', 'newspack-plugin' ) }
				config={ PER_PAGE_CONFIG }
				inlineFilters
			/>
			<Drawer.Root isOpen={ isDetailsOpen } size="large" onRequestClose={ () => setIsDetailsOpen( false ) }>
				<Drawer.Header>
					<Drawer.Title>{ __( 'Request Details', 'newspack-plugin' ) }</Drawer.Title>
					<Drawer.CloseIcon />
				</Drawer.Header>
				<Drawer.Content>{ null !== detailsEntry ? <WebhookDetails entry={ detailsEntry } /> : null }</Drawer.Content>
			</Drawer.Root>
		</>
	);
};
