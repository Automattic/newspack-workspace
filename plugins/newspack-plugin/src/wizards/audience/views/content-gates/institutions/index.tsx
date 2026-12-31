/**
 * Institutions list view using DataViews.
 */

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { Fragment, useState, useEffect, useCallback, useMemo } from '@wordpress/element';
import { useDispatch } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';
import { filterSortAndPaginate } from '@wordpress/dataviews';
import type { Action, Field, View } from '@wordpress/dataviews';
import { Button, Notice, Spinner, Tooltip, VisuallyHidden } from '@wordpress/components';
import { Badge, Stack } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { DataViews, Router, formatCount, formatSiteDate, formatSiteDateTime } from '../../../../../../packages/components/src';
import { WIZARD_STORE_NAMESPACE } from '../../../../../../packages/components/src/wizard/store';
import { INSTITUTION_RULE_SLUG, invalidateAccessRuleOptions } from '../../../../../content-gate/access-rule-option-sources';
import { hasNoInstitutionRules } from '../../../../../content-gate/utils/institution-rules';
import InstitutionsOnboarding from './onboarding';
import InstitutionsAdvancedSettings from './advanced-settings';

const { useHistory } = Router;

const API_PATH = '/wp/v2/np_institution';

/**
 * Shows a list such as `a.edu,b.edu` or `org=a;role=b` with one space after
 * each separator, however it was saved, and keeps each item on one line where
 * it fits, so the list wraps between items rather than inside one, such as at
 * the hyphen of an IP range. Only the separator the field's access rule splits
 * on counts, so a comma inside a reader data value stays part of that value.
 *
 * @param value     The stored list.
 * @param separator The character the field's access rule splits the list on.
 * @return The value's items, separated by a space.
 */
const withBreakOpportunities = ( value: string, separator: ',' | ';' ) =>
	value.split( separator === ',' ? /(?<=,)/ : /(?<=;)/ ).map( ( part, index ) => (
		<Fragment key={ index }>
			{ index > 0 && ' ' }
			<span className="newspack-institutions__list-item">{ part.trim() }</span>
		</Fragment>
	) );

// How often the list asks again while a reader count is being refreshed, and
// how many times, so a count that never arrives does not keep the page asking.
const REFRESH_POLL_MS = 5000;
const REFRESH_POLL_LIMIT = 120;

// The days the Usage column covers. Until counting has run that long, the note
// above the list says when it started, so a low count does not read as a broken
// IP range.
const USAGE_DAYS = 30;

const FIT_COLUMNS = [ 'readers', 'usage' ];

/**
 * The Readers list, filtered to one institution.
 *
 * @param id The institution's ID.
 * @return The URL, or null when the page does not know where the Readers list is.
 */
const readersUrl = ( id: number ): string | null => {
	const base = window.newspackAudience?.readers_url;
	return base ? `${ base }#/?institution=${ id }` : null;
};

const DEFAULT_VIEW: View = {
	type: 'table',
	page: 1,
	perPage: 25,
	sort: { field: 'title', direction: 'asc' },
	search: '',
	fields: [ 'email_domain', 'ip_range', 'reader_data', 'readers', 'usage' ],
	filters: [],
	layout: {},
	titleField: 'title',
	descriptionField: 'description',
};

export default function Institutions() {
	const history = useHistory();
	const { setHeaderData, addNotice } = useDispatch( WIZARD_STORE_NAMESPACE );
	const [ data, setData ] = useState< Institution[] >( [] );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ view, setView ] = useState< View >( DEFAULT_VIEW );
	const [ showAdvancedSettings, setShowAdvancedSettings ] = useState( false );

	useEffect( () => {
		const actions: HeaderAction[] = [];
		if ( data.length !== 0 ) {
			actions.push( {
				type: 'primary',
				label: __( 'Add Institution', 'newspack-plugin' ),
				mobileIcon: 'plus',
				href: '#/institutions/new',
			} );
			const usageUrl = window.newspackAudience?.institution_usage_url;
			if ( usageUrl && data.some( item => item.ip_usage ) ) {
				actions.push( {
					type: 'more',
					label: __( 'Download monthly pageviews (CSV)', 'newspack-plugin' ),
					href: usageUrl,
				} );
			}
			actions.push( {
				type: 'more',
				label: __( 'Advanced Settings', 'newspack-plugin' ),
				action: () => setShowAdvancedSettings( true ),
			} );
		}
		setHeaderData( {
			actions,
			subTitle: __(
				'Give members of universities, libraries, and other organizations access by email domain, IP range, or reader data.',
				'newspack-plugin'
			),
		} );
	}, [ setHeaderData, data, isLoading ] );

	const fetchData = useCallback(
		( { isQuiet = false } = {} ) => {
			// A quiet fetch updates the reader counts under a list that stays in place.
			if ( ! isQuiet ) {
				setIsLoading( true );
			}
			// The table paginates, sorts and searches client-side, so it needs the whole
			// collection. `per_page=-1` is apiFetch's unbounded form — fetchAllMiddleware walks
			// the `Link: rel="next"` headers and resolves to every page merged. A fixed page
			// size put the institutions past it out of reach entirely: not listed, and so not
			// editable. The value is apiFetch's, not the REST API's: the posts controller caps
			// `per_page` at 100 and would reject -1 outright.
			return apiFetch< Institution[] >( { path: `${ API_PATH }?per_page=-1&context=edit` } )
				.then( institutions => {
					setData( institutions );
				} )
				.catch( () => {
					if ( isQuiet ) {
						return;
					}
					addNotice( {
						message: __( 'Failed to load institutions. Please refresh the page.', 'newspack-plugin' ),
						type: 'error',
						id: 'institutions-fetch-error',
					} );
				} )
				.finally( () => setIsLoading( false ) );
		},
		[ addNotice ]
	);

	useEffect( () => {
		fetchData();
	}, [ fetchData ] );

	// A count is refreshed in the background, so the list asks again until none
	// is still being refreshed. The next wait starts when an answer is in, so two
	// requests never overlap.
	const isRefreshing = data.some( item => item.readers?.is_refreshing );
	const [ pollsLeft, setPollsLeft ] = useState( REFRESH_POLL_LIMIT );
	useEffect( () => {
		if ( ! isRefreshing || pollsLeft <= 0 ) {
			return;
		}
		const timer = setTimeout( () => {
			fetchData( { isQuiet: true } ).finally( () => setPollsLeft( left => left - 1 ) );
		}, REFRESH_POLL_MS );
		return () => clearTimeout( timer );
	}, [ isRefreshing, pollsLeft, fetchData ] );
	// Each refresh gets its own allowance of polls.
	useEffect( () => {
		if ( ! isRefreshing ) {
			setPollsLeft( REFRESH_POLL_LIMIT );
		}
	}, [ isRefreshing ] );

	// The oldest count on the list, so the note never claims a count is newer than it is.
	const countedAt = useMemo( () => {
		const times = data.map( item => item.readers?.counted_at ).filter( ( time ): time is number => Boolean( time ) );
		return times.length ? Math.min( ...times ) : null;
	}, [ data ] );

	// Every institution carries the same times, so any one of them will do.
	const usage = data.find( item => item.ip_usage )?.ip_usage;
	const isUsagePartial = usage && Date.now() / 1000 - usage.started_at < USAGE_DAYS * 86400;

	const fields: Field< Institution >[] = useMemo(
		() => [
			{
				id: 'id',
				label: __( 'ID', 'newspack-plugin' ),
				// The integer type gives numeric sorting; suppress its default filter so ID stays a
				// searchable, sortable column without adding a lone numeric filter to the toolbar.
				type: 'integer',
				filterBy: false,
				enableGlobalSearch: true,
				getValue: ( { item }: { item: Institution } ) => item.id,
				render: ( { item }: { item: Institution } ) => item.id,
			},
			{
				id: 'title',
				label: __( 'Title', 'newspack-plugin' ),
				enableGlobalSearch: true,
				getValue: ( { item }: { item: Institution } ) => item.title.raw,
				render: ( { item }: { item: Institution } ) => (
					<Stack direction="row" gap="sm" wrap="wrap" align="center">
						<span>{ item.title.raw }</span>
						{ hasNoInstitutionRules( item.meta ) && <Badge intent="high">{ __( 'No access rules', 'newspack-plugin' ) }</Badge> }
					</Stack>
				),
			},
			{
				id: 'description',
				label: __( 'Description', 'newspack-plugin' ),
				enableGlobalSearch: true,
				getValue: ( { item }: { item: Institution } ) => item.excerpt.raw,
				render: ( { item }: { item: Institution } ) => item.excerpt.raw || null,
			},
			{
				id: 'email_domain',
				label: __( 'Email domain', 'newspack-plugin' ),
				getValue: ( { item }: { item: Institution } ) => item.meta?.np_institution_email_domain || '',
				render: ( { item }: { item: Institution } ) => {
					const val = item.meta?.np_institution_email_domain;
					return val ? <span>{ withBreakOpportunities( val, ',' ) }</span> : <span className="newspack-institutions__empty">&mdash;</span>;
				},
			},
			{
				id: 'ip_range',
				label: __( 'IP range', 'newspack-plugin' ),
				getValue: ( { item }: { item: Institution } ) => item.meta?.np_institution_ip_range || '',
				render: ( { item }: { item: Institution } ) => {
					const val = item.meta?.np_institution_ip_range;
					return val ? <span>{ withBreakOpportunities( val, ',' ) }</span> : <span className="newspack-institutions__empty">&mdash;</span>;
				},
			},
			{
				id: 'reader_data',
				label: __( 'Reader data', 'newspack-plugin' ),
				getValue: ( { item }: { item: Institution } ) => item.meta?.np_institution_reader_data || '',
				render: ( { item }: { item: Institution } ) => {
					const val = item.meta?.np_institution_reader_data;
					return val ? <span>{ withBreakOpportunities( val, ';' ) }</span> : <span className="newspack-institutions__empty">&mdash;</span>;
				},
			},
			{
				id: 'readers',
				label: __( 'Readers', 'newspack-plugin' ),
				// How many readers the institution covers through its email domain and
				// reader data rules, as of the last refresh. IP rules match a visit, not
				// a reader, so an institution with only those has no count, and one that
				// has them next to a counted rule shows its count as a minimum.
				type: 'integer',
				filterBy: false,
				getValue: ( { item }: { item: Institution } ) => item.readers?.count ?? -1,
				render: ( { item }: { item: Institution } ) => {
					const { readers } = item;
					if ( ! readers ) {
						return <span className="newspack-institutions__empty">&mdash;</span>;
					}
					if ( null === readers.count ) {
						return <span className="newspack-institutions__status">{ __( 'Counting…', 'newspack-plugin' ) }</span>;
					}
					const label = sprintf(
						/* translators: %s: number of readers. */
						_n( '%s reader', '%s readers', readers.count, 'newspack-plugin' ),
						formatCount( readers.count )
					);
					const url = readers.count > 0 ? readersUrl( item.id ) : null;
					const hasIpRanges = Boolean( item.meta?.np_institution_ip_range?.trim() );
					// "At least 0 readers" says nothing, so a count of zero stays plain.
					const isMinimum = hasIpRanges && readers.count > 0;
					/* translators: %s: a number of readers, such as "3 readers". */
					const shownLabel = isMinimum ? sprintf( __( '≥ %s', 'newspack-plugin' ), label ) : label;
					/* translators: %s: a number of readers, such as "3 readers". */
					const spokenLabel = isMinimum ? sprintf( __( 'At least %s', 'newspack-plugin' ), label ) : label;
					const ipNote = __(
						'Readers who get access through the IP ranges are not counted here. Usage shows their pageviews.',
						'newspack-plugin'
					);
					const count = url ? (
						<a
							href={ url }
							aria-label={ sprintf(
								/* translators: 1: a number of readers, such as "3 readers" or "At least 3 readers". 2: institution name. */
								__( '%1$s matching %2$s', 'newspack-plugin' ),
								spokenLabel,
								item.title.raw
							) }
						>
							{ shownLabel }
						</a>
					) : (
						<span>{ shownLabel }</span>
					);
					return (
						<Stack direction="column" gap="xs" align="flex-end">
							{ hasIpRanges ? (
								<>
									<Tooltip text={ ipNote }>{ count }</Tooltip>
									{ /* The tooltip is for the pointer. This copy is always in the cell for screen readers. */ }
									<VisuallyHidden>{ ipNote }</VisuallyHidden>
								</>
							) : (
								count
							) }
							{ readers.is_refreshing && (
								<span className="newspack-institutions__status">{ __( 'Updating…', 'newspack-plugin' ) }</span>
							) }
						</Stack>
					);
				},
			},
			{
				id: 'usage',
				label: __( 'Usage', 'newspack-plugin' ),
				// Pageviews the IP ranges opened. An institution without IP ranges has none to count.
				type: 'integer',
				filterBy: false,
				getValue: ( { item }: { item: Institution } ) => item.ip_usage?.pageviews ?? -1,
				render: ( { item }: { item: Institution } ) =>
					item.ip_usage ? (
						<span>
							{ sprintf(
								/* translators: %s: number of pageviews. */
								_n( '%s pageview', '%s pageviews', item.ip_usage.pageviews, 'newspack-plugin' ),
								formatCount( item.ip_usage.pageviews )
							) }
						</span>
					) : (
						<span className="newspack-institutions__empty">&mdash;</span>
					),
			},
		],
		[]
	);

	const actions: Action< Institution >[] = useMemo(
		() => [
			{
				id: 'edit',
				label: __( 'Edit', 'newspack-plugin' ),
				isPrimary: true,
				callback: ( items: Institution[] ) => {
					history.push( `/institutions/${ items[ 0 ].id }` );
				},
			},
			{
				id: 'copy-url',
				label: __( 'Copy access page URL', 'newspack-plugin' ),
				callback: ( items: Institution[] ) => {
					const baseUrl = window.newspackAudience?.institutional_access_url;
					const url = baseUrl ? `${ baseUrl }/${ items[ 0 ].slug }/` : '';
					if ( url ) {
						navigator.clipboard.writeText( url ).then(
							() => {
								addNotice( {
									message: __( 'URL copied to clipboard.', 'newspack-plugin' ),
									type: 'success',
									id: 'institution-url-copied',
								} );
							},
							() => {
								addNotice( {
									message: __( 'Failed to copy URL. Please copy it manually.', 'newspack-plugin' ),
									type: 'error',
									id: 'institution-url-copy-error',
								} );
							}
						);
					}
				},
			},
			{
				id: 'delete',
				label: __( 'Delete', 'newspack-plugin' ),
				RenderModal: ( { items, closeModal }: { items: Institution[]; closeModal?: () => void } ) => {
					const item = items[ 0 ];
					const [ isDeleting, setIsDeleting ] = useState( false );
					return (
						<div>
							<p>{ __( 'This will permanently delete this institution. This action cannot be undone.', 'newspack-plugin' ) }</p>
							<div style={ { display: 'flex', gap: '8px', justifyContent: 'flex-end' } }>
								<Button variant="tertiary" onClick={ closeModal } disabled={ isDeleting }>
									{ __( 'Cancel', 'newspack-plugin' ) }
								</Button>
								<Button
									variant="primary"
									isDestructive
									isBusy={ isDeleting }
									disabled={ isDeleting }
									onClick={ () => {
										setIsDeleting( true );
										apiFetch( { path: `${ API_PATH }/${ item.id }?force=true`, method: 'DELETE' } )
											.then( () => {
												// The gate pickers and summaries name institutions
												// from a list fetched once per session, so a
												// deletion has to drop it.
												invalidateAccessRuleOptions( INSTITUTION_RULE_SLUG );
												fetchData();
												closeModal?.();
											} )
											.catch( () => {
												setIsDeleting( false );
												closeModal?.();
												addNotice( {
													message: __( 'Failed to delete institution. Please try again.', 'newspack-plugin' ),
													type: 'error',
													id: 'institution-delete-error',
												} );
											} );
									} }
								>
									{ __( 'Delete', 'newspack-plugin' ) }
								</Button>
							</div>
						</div>
					);
				},
			},
		],
		[ addNotice, fetchData, history ]
	);

	const { data: processedData, paginationInfo } = useMemo( () => filterSortAndPaginate( data, view, fields ), [ data, view, fields ] );

	if ( isLoading ) {
		return (
			<div style={ { display: 'flex', justifyContent: 'center', alignItems: 'center' } }>
				<Spinner />
			</div>
		);
	}

	if ( ! isLoading && data.length === 0 ) {
		return <InstitutionsOnboarding />;
	}

	return (
		<>
			{ /* Standing state, so it is not announced on each visit. */ }
			{ ( data.some( item => item.readers ) || usage ) && (
				<Notice className="newspack-institutions__note" status="info" isDismissible={ false } spokenMessage="">
					{ data.some( item => item.readers ) && (
						<p>
							{ __(
								'Reader counts are not live. They update once a day and when an institution is saved, and leave out IP range rules.',
								'newspack-plugin'
							) }{ ' ' }
							{ countedAt &&
								sprintf(
									/* translators: %s: date and time. */
									__( 'Last updated: %s.', 'newspack-plugin' ),
									formatSiteDateTime( countedAt )
								) }
						</p>
					) }
					{ usage && (
						<p>
							{ __(
								'Usage is the number of pageviews in the last 30 days that were gated and opened only because of an IP range. It is not live.',
								'newspack-plugin'
							) }{ ' ' }
							{ sprintf(
								/* translators: %s: date and time. */
								__( 'Last updated: %s.', 'newspack-plugin' ),
								formatSiteDateTime( usage.updated_at )
							) }{ ' ' }
							{ isUsagePartial &&
								sprintf(
									/* translators: %s: date. */
									__( 'Counting started on %s.', 'newspack-plugin' ),
									formatSiteDate( usage.started_at )
								) }
						</p>
					) }
				</Notice>
			) }
			<DataViews
				countLabel={ ( count, formatted ) =>
					sprintf(
						/* translators: %s: number of institutions. */
						_n( '%s institution', '%s institutions', count, 'newspack-plugin' ),
						formatted
					)
				}
				className="newspack-institutions"
				data={ processedData }
				fields={ fields }
				fitColumns={ FIT_COLUMNS }
				view={ view }
				onChangeView={ setView }
				actions={ actions }
				paginationInfo={ paginationInfo }
				defaultLayouts={ { table: {} } }
				isLoading={ isLoading }
				getItemId={ ( item: Institution ) => String( item.id ) }
				search
				inlineFilters
			/>
			{ showAdvancedSettings && <InstitutionsAdvancedSettings closeModal={ () => setShowAdvancedSettings( false ) } /> }
		</>
	);
}
