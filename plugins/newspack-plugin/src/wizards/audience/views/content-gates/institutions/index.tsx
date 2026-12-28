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
import { Button, Spinner } from '@wordpress/components';
import { Badge, Stack } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { DataViews, Router } from '../../../../../../packages/components/src';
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

const DEFAULT_VIEW: View = {
	type: 'table',
	page: 1,
	perPage: 25,
	sort: { field: 'title', direction: 'asc' },
	search: '',
	fields: [ 'email_domain', 'ip_range', 'reader_data' ],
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

	const fetchData = useCallback( () => {
		setIsLoading( true );
		// The table paginates, sorts and searches client-side, so it needs the whole
		// collection. `per_page=-1` is apiFetch's unbounded form — fetchAllMiddleware walks
		// the `Link: rel="next"` headers and resolves to every page merged. A fixed page
		// size put the institutions past it out of reach entirely: not listed, and so not
		// editable. The value is apiFetch's, not the REST API's: the posts controller caps
		// `per_page` at 100 and would reject -1 outright.
		apiFetch< Institution[] >( { path: `${ API_PATH }?per_page=-1&context=edit` } )
			.then( institutions => {
				setData( institutions );
			} )
			.catch( () => {
				addNotice( {
					message: __( 'Failed to load institutions. Please refresh the page.', 'newspack-plugin' ),
					type: 'error',
					id: 'institutions-fetch-error',
				} );
			} )
			.finally( () => setIsLoading( false ) );
	}, [ addNotice ] );

	useEffect( () => {
		fetchData();
	}, [ fetchData ] );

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
