/* eslint-disable no-bitwise */
/**
 * L0 — Subscriber list (DataViews, full-width).
 *
 * Server-paginated: filtering, sorting, search and paging run against the REST
 * endpoint (via useSubscribers), not a client-side array, so the table scales to
 * large reader bases. Each row's group memberships arrive embedded on the item
 * (item.groups), so the Plan status/Subscription/Group-role columns resolve without a
 * second lookup. Click targets follow the rule both tabs share: the row (and the
 * subscriber name in it) opens that person, while a plan name in the Subscription
 * column opens that subscription. The person now resolves in-wizard to their
 * profile; the plan name still opens the native subscription edit screen, since
 * nothing in the wizard replaces it yet.
 */

/**
 * WordPress dependencies.
 */
import { useEffect, useLayoutEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { useDispatch } from '@wordpress/data';
import { Notice, __experimentalHStack as HStack, __experimentalVStack as VStack } from '@wordpress/components'; // eslint-disable-line @wordpress/no-unsafe-wp-apis
import { Badge, Stack } from '@wordpress/ui';

/**
 * Internal dependencies.
 */
import { Button, CellList, DataViews, Router, StatusBadge, Waiting } from '../../../../packages/components/src';
import { formatCount } from '../../../../packages/components/src/breadcrumbs/format-count';
import './style.scss';
import LoadFailureNotice from '../components/LoadFailureNotice';
import RefreshOverlay, { useAnnounceRefresh } from '../components/RefreshOverlay';
import ExportReadersFlow from '../flows/ExportReadersFlow';
import { useRetryFocus } from '../use-retry-focus';
import { fmtRelative, fmtDate } from '../format';
import { SHOW_AVATARS, useAvatars } from '../data/use-avatars';
import { getSavedListView, saveListView } from '../data/list-view-state';
import { usePlans } from '../data/use-plans';
import { useSubscribers } from '../data/use-subscribers';
import { WIZARD_STORE_NAMESPACE } from '../../../../packages/components/src/wizard/store';
import { GROUP_LABEL, ROLE_LABELS, groupRoleLabel } from '../labels';
import { SubscriptionLink } from '../links';
import { STATUS_INDICATORS, STATUS_LABELS, SUPPORT_INDICATORS, SUPPORT_LABELS, displayStatuses, statusRank } from '../status';
import type { MouseEvent } from 'react';
import type { Field, View } from '../../../../packages/components/src/dataviews';
import type { Operator } from '@wordpress/dataviews';
import type { DonationRef, EndedRef, GroupMembershipRef, SubscriberRow } from '../types';

const FIT_COLUMNS = [ 'support', 'status' ];

// The columns a site can do without, and the setting that says so. Read at call time, so tests can change it.
const COLUMN_SETTINGS: Record< string, 'hasPlans' | 'tracksDonations' > = { plans: 'hasPlans', donation: 'tracksDonations' };
const hasColumn = ( id: string ): boolean =>
	'institutions' === id
		? Boolean( window.newspackSubscribers?.institutions?.length )
		: window.newspackSubscribers?.[ COLUMN_SETTINGS[ id ] ] !== false;

// The `plans` filter value for readers who never had a plan. Matches Subscribers_Wizard::NEVER_SUBSCRIBED.
const NEVER_SUBSCRIBED = 'newspack-never-subscribed';

// The `newsletters` filter value for readers with no stored newsletter signups. Matches Subscribers_Wizard::NO_NEWSLETTERS.
const NO_NEWSLETTERS = 'newspack-no-newsletters';

// The name the Newsletters column and filter give a list: its title, or a label
// around the ID when the site holds no definition for it.
const newsletterName = ( id: string | number, title?: string | null ): string =>
	// Nullish, not falsy: unresolved is the null the endpoint sends, not every
	// title JavaScript reads as empty.
	title ??
	/* translators: %s: the email service provider's identifier for a list the site has no local record of. */
	sprintf( __( 'Unknown list (%s)', 'newspack-plugin' ), String( id ) );

// Whether a view filters by the given field.
const filtersBy = ( view: View, field: string ): boolean => Boolean( view.filters?.find( f => field === f.field )?.value?.length );

// The rule of an institution that covers a reader, as the Institution column names it.
const INSTITUTION_RULE_LABELS: Record< string, string > = {
	email_domain: __( 'Email domain', 'newspack-plugin' ),
	reader_data: __( 'Reader data', 'newspack-plugin' ),
};

// The filters that show their column when they are turned on, so each row shows why it matched.
const REVEALING_FILTERS = [ 'newsletters', 'institutions' ];

/**
 * The institution a link to this list asks for, as `?institution=<id>` on the
 * route. The Institutions list links each reader count this way.
 *
 * @return The institution's ID, or null when the link names none.
 */
const linkedInstitution = (): string | null => {
	const id = new URLSearchParams( window.location.hash.split( '?' )[ 1 ] || '' ).get( 'institution' );
	return id && /^\d+$/.test( id ) ? id : null;
};

/**
 * The view a visit to the list starts with: the default one, filtered to the
 * linked institution when there is one.
 *
 * @return The DataViews view.
 */
const initialView = (): View => {
	const fields = DEFAULT_VIEW.fields?.filter( hasColumn ) || [];
	const institution = hasColumn( 'institutions' ) ? linkedInstitution() : null;
	return institution
		? {
				...DEFAULT_VIEW,
				fields: [ 'institutions', ...fields ],
				filters: [ { field: 'institutions', operator: 'isAny', value: [ institution ] } ],
		  }
		: { ...DEFAULT_VIEW, fields };
};

const DONATION_LABELS: Record< string, string > = {
	'one-time': __( 'One-time', 'newspack-plugin' ),
	recurring: __( 'Recurring', 'newspack-plugin' ),
	former: __( 'Former', 'newspack-plugin' ),
	never: __( 'Never donated', 'newspack-plugin' ),
};

// A subscriber's group membership reshaped for the column helpers.
interface GroupEntry {
	group: GroupMembershipRef;
	role?: string;
}

// One plan entry in the Subscription column: a group cohort or an individual plan.
interface PlanEntry {
	id?: number | string;
	plan?: string;
	planName?: string;
	status?: string;
	ended?: EndedRef | null;
	editUrl?: string;
	isComplimentary?: boolean;
	isDonation?: boolean;
	role?: string | null;
	site?: string | null;
}

// A subscriber's group memberships, in the shape the column helpers expect
// ([{ group, role }]). The endpoint embeds them flat on the item as
// item.groups = [{ id, plan, planName, status, ended, role, editUrl, isComplimentary }]:
// `plan` is the group's own name, `planName` the plan its members subscribe to.
const groupEntriesOf = ( item: SubscriberRow ): GroupEntry[] =>
	( item.groups || [] ).map( g => ( {
		group: { ...g, planName: g.planName || g.plan, isComplimentary: !! g.isComplimentary },
		role: g.role,
	} ) );

// Every subscription a subscriber has, group and individual alike: cohorts they
// own or belong to (tagged by role) plus their own individual subscriptions.
// Each entry carries its own status so the column can show them independently.
// `groupEntries` is the subscriber's [{ group, role }] memberships.
const planEntries = ( item: SubscriberRow, groupEntries: GroupEntry[] ): PlanEntry[] => {
	const cohorts = ( groupEntries || [] ).map( ( { group, role } ) => ( {
		id: group.id,
		plan: group.planName,
		planName: group.planName,
		status: group.status,
		ended: group.ended,
		editUrl: group.editUrl,
		isComplimentary: group.isComplimentary,
		role,
	} ) );
	const individual = ( item.subscriptions || [] ).map( s => ( {
		id: s.id,
		plan: s.plan,
		planName: s.planName || s.plan,
		site: s.managedOn?.name || null,
		status: s.status,
		ended: s.ended,
		editUrl: s.editUrl,
		isComplimentary: !! s.isComplimentary,
		isDonation: s.isDonation,
		role: null,
	} ) );
	// By status, then newest first: by end date once ended, by ID until then.
	return [ ...cohorts, ...individual ].sort(
		( a, b ) =>
			statusRank( a.status ) - statusRank( b.status ) ||
			( b.ended?.date || '' ).localeCompare( a.ended?.date || '' ) ||
			Number( b.id ) - Number( a.id )
	);
};

// Plan entries to show in the Subscription column: a cancelled plan is dropped
// whenever the reader still has a live one, since it's no longer what they're
// paying for. A fully churned reader keeps their cancelled plans. This is one of
// the four copies of that invariant — see the SOURCE OF TRUTH note on
// displayStatuses in status.js before changing it.
const visiblePlanEntries = ( entries: PlanEntry[] ): PlanEntry[] => {
	// Donations have their own column.
	const plans = entries.filter( e => ! e.isDonation );
	const hasLive = plans.some( e => e.status !== 'cancelled' );
	return hasLive ? plans.filter( e => e.status !== 'cancelled' ) : plans;
};

// The status badge(s) a subscriber gets in the list: every distinct status
// across all their subscriptions, active-first, with cancelled hidden when any
// live plan remains. See displayStatuses.
const subscriberStatuses = ( item: SubscriberRow, groupEntries: GroupEntry[] ): string[] =>
	displayStatuses(
		planEntries( item, groupEntries ).map( e => e.status ),
		item.status
	);

// The `managed_on` filter value for subscriptions this site manages; network
// sites go by their names. Matches Subscribers_Wizard::MANAGED_ON_THIS_SITE.
const THIS_SITE = 'this-site';
const THIS_SITE_LABEL = __( 'This site', 'newspack-plugin' );

// Where the subscriptions the Subscription column shows are managed, as Managed
// on filter values: this site first, without repeats.
const managedOnValues = ( item: SubscriberRow ): string[] => {
	const sites = visiblePlanEntries( planEntries( item, groupEntriesOf( item ) ) ).map( e => e.site );
	const network = [ ...new Set( sites.filter( Boolean ) as string[] ) ];
	return sites.some( site => ! site ) ? [ THIS_SITE, ...network ] : network;
};

const { useHistory, useLocation } = Router;

// The line under a plan's name: when it ended, or a live status other than Active.
const PlanNote = ( { status, ended }: PlanEntry ) => {
	let note = ended ? SUPPORT_LABELS[ ended.reason ] : STATUS_LABELS[ status as string ];
	if ( ended?.date ) {
		note =
			'lapsed' === ended.reason
				? /* translators: %s: the date a subscription expired. */
				  sprintf( __( 'Lapsed %s', 'newspack-plugin' ), fmtDate( ended.date ) )
				: /* translators: %s: the date a subscription was cancelled. */
				  sprintf( __( 'Canceled %s', 'newspack-plugin' ), fmtDate( ended.date ) );
	}
	return note && 'active' !== status ? <div className="newspack-subscribers__muted">{ note }</div> : null;
};

/**
 * The Donation cell: the kind, linked to its order or subscription, over its date or "On hold".
 */
const DonationEntry = ( { kind, date, onHold, editUrl }: DonationRef ) => {
	const day = fmtDate( date );
	let label: string = __( 'Recurring donation, view subscription', 'newspack-plugin' );
	let note = onHold ? STATUS_LABELS[ 'on-hold' ] : '';
	if ( 'one-time' === kind ) {
		label = __( 'One-time donation, view order', 'newspack-plugin' );
		if ( day ) {
			/* translators: %s: the date of the donation. */
			label = sprintf( __( 'One-time donation, %s, view order', 'newspack-plugin' ), day );
			note = day;
		}
	} else if ( 'former' === kind ) {
		label = __( 'Former donation, view subscription', 'newspack-plugin' );
		if ( day ) {
			/* translators: %s: the date the donation ended. */
			label = sprintf( __( 'Former donation, ended %s, view subscription', 'newspack-plugin' ), day );
			/* translators: %s: the date the donation ended. */
			note = sprintf( __( 'Ended %s', 'newspack-plugin' ), day );
		}
	}
	return (
		<div>
			<div>
				<SubscriptionLink href={ editUrl } label={ label }>
					{ DONATION_LABELS[ kind ] }
				</SubscriptionLink>
			</div>
			{ note && <div className="newspack-subscribers__muted">{ note }</div> }
		</div>
	);
};

/**
 * The Subscription cell: a subscriber's plans, the first two shown, with a
 * toggle for the rest.
 *
 * A group entry is tagged "(Group)"; the subscriber's role in it is L1
 * information (profile card, group members table). The plan name links to that
 * subscription while the row resolves to the person, so the two affordances stay
 * distinct — see links.jsx.
 *
 * The open rows live in `expandedIds`, outside the cell: DataViews remounts every
 * cell when the fields are rebuilt (avatars and plans arrive after the first paint),
 * which would otherwise fold an open row back up.
 *
 * `entries` are the plan entries to list (already filtered), `expandedIds` the
 * ids of the rows that are open, and `id` this row's id.
 */
const PlanEntries = ( { entries, expandedIds, id }: { entries: PlanEntry[]; expandedIds: Set< string | number >; id: string | number } ) => (
	<CellList defaultExpanded={ expandedIds.has( id ) } onToggle={ isExpanded => ( isExpanded ? expandedIds.add( id ) : expandedIds.delete( id ) ) }>
		{ entries.map( ( e, i ) => (
			<div key={ i }>
				<div>
					<SubscriptionLink href={ e.editUrl }>{ e.planName || e.plan }</SubscriptionLink>
					{ e.role && <>&nbsp;{ `(${ GROUP_LABEL })` }</> }
					{ e.site && <>&nbsp;{ `(${ e.site })` }</> }
				</div>
				<PlanNote { ...e } />
			</div>
		) ) }
	</CellList>
);

const DEFAULT_VIEW: View = {
	type: 'table',
	page: 1,
	perPage: 20,
	sort: { field: 'memberSince', direction: 'desc' },
	search: '',
	fields: [ 'support', 'plans', 'donation', 'lastPayment', 'memberSince' ],
	filters: [],
	layout: {},
	titleField: 'name',
	descriptionField: 'email',
	...( SHOW_AVATARS ? { mediaField: 'avatar' } : {} ),
};

export default function SubscriberList() {
	// Opening a profile unmounts the list; the saved view brings the reader back
	// to the filters, search, sort and page they left.
	const [ view, setView ] = useState< View >( () => ( getSavedListView() as View | null ) || initialView() );
	const expandedPlans = useRef< Set< string | number > >( new Set() );
	useEffect( () => {
		saveListView( view );
	}, [ view ] );
	const history = useHistory();
	const location = useLocation();

	const { setHeaderData } = useDispatch( WIZARD_STORE_NAMESPACE );
	const [ showExport, setShowExport ] = useState( false );
	const canExport = Boolean( window.newspackSubscribers?.canExport );

	// The data hook's documented contract; typed here at the boundary until the hook is typed.
	const { plans, sites, failed: plansFailed } = usePlans() as { plans: string[]; sites: string[]; failed: boolean };

	// The server owns filter/sort/paginate; this page's rows come back already
	// narrowed. Group-role and tag filters arrive in later slices; sorting is
	// name / member-since.
	// The data hook's documented contract; typed here at the boundary until the hook is typed.
	const {
		items,
		total,
		pages,
		loading: subscribersLoading,
		settled,
		error,
		reload,
	} = useSubscribers( view ) as {
		items: SubscriberRow[];
		total: number;
		pages: number;
		loading: boolean;
		settled: boolean;
		error: string;
		reload: () => void;
	};

	// A restored page sits past the end if the list shrank while the reader was on
	// a profile; step back to the last page rather than show "No results". Only an
	// empty response counts: right after a view change the new read hasn't started,
	// so `loading` and `pages` both still describe the previous view, and DataViews
	// never offers a page past `pages`. Before paint, so the past-the-end page
	// itself never shows.
	useLayoutEffect( () => {
		const lastPage = Math.max( pages, 1 );
		if ( ! subscribersLoading && ! error && items.length === 0 && ( view.page as number ) > lastPage ) {
			setView( current => ( { ...current, page: lastPage } ) );
		}
	}, [ subscribersLoading, error, items.length, pages, view.page ] );

	// Filter options for the Subscription column: every plan on the site, not just
	// the ones on this page. Plans the view already filters by stay options even if
	// the plan list fails to load: DataViews drops a filter with no options, which
	// would leave a restored filter applied with no chip to clear it.
	const selectedPlans = view.filters?.find( f => 'plans' === f.field )?.value;
	const planElements = useMemo( () => {
		const names = new Set< string >( [ ...plans, ...( selectedPlans || [] ) ] );
		// With no plan list the filter is unavailable, as the notice says, so "Never subscribed" stays only if selected.
		const offersNever = names.delete( NEVER_SUBSCRIBED ) || ! plansFailed;
		const elements = [ ...names ].map( name => ( { value: name, label: name } ) );
		return offersNever ? [ ...elements, { value: NEVER_SUBSCRIBED, label: __( 'Never subscribed', 'newspack-plugin' ) } ] : elements;
	}, [ plans, selectedPlans, plansFailed ] );

	// Only a site on a network has anywhere else to manage a subscription. Sites the
	// view already filters by stay options, for the same reason as the plans above.
	const selectedSites = view.filters?.find( f => 'managedOn' === f.field )?.value;
	const managedOnElements = useMemo( () => {
		const names = [ ...new Set( [ ...sites, ...( selectedSites || [] ) ] ) ].filter( name => name !== THIS_SITE );
		if ( names.length === 0 && ! selectedSites?.length ) {
			return [];
		}
		return [ { value: THIS_SITE, label: THIS_SITE_LABEL }, ...names.map( name => ( { value: name, label: name } ) ) ];
	}, [ sites, selectedSites ] );

	// The site's newsletter lists, then "No newsletters". Without the Newsletters
	// plugin there are no lists and so no filter. Lists the view already filters
	// by stay options, for the same reason as the plans above.
	const selectedNewsletters = view.filters?.find( f => 'newsletters' === f.field )?.value;
	const newsletterElements = useMemo( () => {
		const lists = window.newspackSubscribers?.newsletterLists || [];
		const titles = new Map< string, string | null >( lists.map( ( { id, title } ) => [ String( id ), title ] ) );
		( ( selectedNewsletters || [] ) as string[] ).forEach( id => {
			if ( ! titles.has( id ) && NO_NEWSLETTERS !== id ) {
				titles.set( id, null );
			}
		} );
		if ( titles.size === 0 && ! selectedNewsletters?.length ) {
			return [];
		}
		return [
			...[ ...titles ].map( ( [ id, title ] ) => ( { value: id, label: newsletterName( id, title ) } ) ),
			{ value: NO_NEWSLETTERS, label: __( 'No newsletters', 'newspack-plugin' ) },
		];
	}, [ selectedNewsletters ] );

	// The institutions that count readers. A site with none gets no filter and no column.
	const institutionElements = useMemo(
		() => ( window.newspackSubscribers?.institutions || [] ).map( ( { id, title } ) => ( { value: String( id ), label: title } ) ),
		[]
	);

	// Turning the Newsletters or Institution filter on shows its column, so each
	// row shows why it matched. Only at that moment: the column can be hidden
	// again afterwards.
	const changeView = ( next: View ) =>
		setView( current => {
			const revealed = REVEALING_FILTERS.filter(
				field => filtersBy( next, field ) && ! filtersBy( current, field ) && ! next.fields?.includes( field )
			);
			return revealed.length ? { ...next, fields: [ ...( next.fields || [] ), ...revealed ] } : next;
		} );

	// Resolve avatar URLs for the current page, keyed by subscriber id. The table
	// renders immediately with the avatar placeholder and each avatar fills in as
	// it resolves — blanking the whole table on every page/sort/filter change
	// would be a far heavier flash than the one it avoids.
	const emails = useMemo( () => items.map( s => s.email ), [ items ] );
	const { avatars: avatarsByEmail } = useAvatars( emails ) as { avatars: Record< string, string > };
	const avatars = useMemo( () => {
		const byId: Record< string, string > = {};
		items.forEach( s => {
			byId[ s.id ] = avatarsByEmail[ s.email ];
		} );
		return byId;
	}, [ items, avatarsByEmail ] );

	// Clicking a person opens their in-wizard profile. The current list route
	// travels as `from` so the profile's back-nav and breadcrumb return here
	// rather than guessing: HashRouter drops location.state on reload, so the
	// origin has to survive in the URL.
	const openSubscriber = ( item?: SubscriberRow ) => {
		if ( item?.id ) {
			history.push( `/subscribers/${ item.id }?from=${ encodeURIComponent( `#${ location.pathname }` ) }` );
		}
	};

	const fields = useMemo< Field< SubscriberRow >[] >(
		() => [
			{
				id: 'name',
				label: __( 'Reader', 'newspack-plugin' ),
				enableGlobalSearch: true,
				enableSorting: true,
				// The avatar takes its accessible name from this field, and row clicks find the reader through it.
				enableHiding: false,
				getValue: ( { item } ) => item.name,
				render: ( { item } ) => <span data-subscriber-id={ item.id }>{ item.name }</span>,
			},
			{
				id: 'email',
				label: __( 'Email', 'newspack-plugin' ),
				enableGlobalSearch: true,
				enableSorting: false,
				getValue: ( { item } ) => item.email,
				render: ( { item } ) => <span className="newspack-subscribers__email">{ item.email }</span>,
			},
			...( SHOW_AVATARS
				? [
						{
							id: 'avatar',
							label: __( 'Avatar', 'newspack-plugin' ),
							enableSorting: false,
							render: ( { item }: { item: SubscriberRow } ) =>
								avatars[ item.id ] ? (
									<img className="newspack-subscribers__avatar" src={ avatars[ item.id ] } alt="" width={ 32 } height={ 32 } />
								) : (
									<span className="newspack-subscribers__avatar" aria-hidden="true" />
								),
						},
				  ]
				: [] ),
			{
				id: 'support',
				label: __( 'Support', 'newspack-plugin' ),
				elements: Object.entries( SUPPORT_LABELS ).map( ( [ value, label ] ) => ( { value, label } ) ),
				filterBy: { operators: [ 'isAny', 'isNone' ] as Operator[] },
				enableSorting: false,
				render: ( { item } ) => <StatusBadge status={ SUPPORT_INDICATORS[ item.support ] }>{ SUPPORT_LABELS[ item.support ] }</StatusBadge>,
			},
			{
				id: 'status',
				label: __( 'Plan status', 'newspack-plugin' ),
				elements: Object.entries( STATUS_LABELS ).map( ( [ value, label ] ) => ( { value, label } ) ),
				filterBy: { operators: [ 'isAny' ] as Operator[] },
				enableSorting: false,
				// The Cancelled filter means fully churned: the endpoint resolves it
				// against the same reduced display set the badges use, so cancelled is
				// hidden while any active or on-hold plan remains.
				getValue: ( { item } ) => subscriberStatuses( item, groupEntriesOf( item ) ),
				// A subscriber can hold several statuses at once, so they stack rather
				// than sitting on one line, where two icon-and-label pairs would run
				// together into one phrase.
				render: ( { item } ) => {
					const statuses = subscriberStatuses( item, groupEntriesOf( item ) );
					// A reader may have no subscription, and an empty cell would read as missing
					// data. "No subscription" is not a subscription status, so it stays out of
					// STATUS_LABELS (the filter options) and its badge has no intent. The class
					// gives it the column layout StatusBadge gets.
					return (
						<Stack direction="column" align="flex-start" gap="sm">
							{ statuses.length === 0 && (
								<Badge intent="none" className="newspack-status-badge">
									{ __( 'No subscription', 'newspack-plugin' ) }
								</Badge>
							) }
							{ statuses.map( status => (
								<StatusBadge key={ status } status={ STATUS_INDICATORS[ status ] }>
									{ STATUS_LABELS[ status ] }
								</StatusBadge>
							) ) }
						</Stack>
					);
				},
			},
			{
				id: 'plans',
				label: __( 'Subscription', 'newspack-plugin' ),
				// Options come from the plans endpoint rather than the loaded rows:
				// this list is server-paginated, so the plans on the current page are
				// not the plans on the site. Filtering is server-side too — see
				// viewToParams, which sends this field's value as `plan` or `plan_exclude`.
				elements: planElements,
				filterBy: { operators: [ 'isAny', 'isNone' ] as Operator[] },
				getValue: ( { item } ) => visiblePlanEntries( planEntries( item, groupEntriesOf( item ) ) ).map( e => e.plan ),
				enableSorting: false,
				render: ( { item } ) => {
					const entries = visiblePlanEntries( planEntries( item, groupEntriesOf( item ) ) );
					if ( entries.length === 0 ) {
						return <span>—</span>;
					}
					return <PlanEntries entries={ entries } expandedIds={ expandedPlans.current } id={ item.id } />;
				},
			},
			{
				id: 'donation',
				label: __( 'Donation', 'newspack-plugin' ),
				elements: Object.entries( DONATION_LABELS ).map( ( [ value, label ] ) => ( { value, label } ) ),
				filterBy: { operators: [ 'isAny', 'isNone' ] as Operator[] },
				enableSorting: false,
				render: ( { item } ) => ( item.donation ? <DonationEntry { ...item.donation } /> : <span>—</span> ),
			},
			{
				id: 'access',
				label: __( 'Access', 'newspack-plugin' ),
				// Hidden by default. Filtered server-side, like the plan filter: the
				// `access` param matches readers whose Subscription column shows a
				// complimentary subscription.
				elements: [ { value: 'complimentary', label: __( 'Complimentary', 'newspack-plugin' ) } ],
				filterBy: { operators: [ 'is' ] as Operator[] },
				enableSorting: false,
				getValue: ( { item } ) =>
					visiblePlanEntries( planEntries( item, groupEntriesOf( item ) ) ).some( e => e.isComplimentary ) ? 'complimentary' : '',
				render: ( { item } ) =>
					visiblePlanEntries( planEntries( item, groupEntriesOf( item ) ) ).some( e => e.isComplimentary ) ? (
						<span>{ __( 'Complimentary', 'newspack-plugin' ) }</span>
					) : (
						<span>—</span>
					),
			},
			...( managedOnElements.length
				? [
						{
							id: 'managedOn',
							label: __( 'Managed on', 'newspack-plugin' ),
							// Hidden by default. Filtered server-side: the `managed_on` param
							// matches readers by where the subscriptions their Subscription
							// column shows are managed.
							elements: managedOnElements,
							filterBy: { operators: [ 'isAny' ] as Operator[] },
							enableSorting: false,
							getValue: ( { item }: { item: SubscriberRow } ) => managedOnValues( item ),
							render: ( { item }: { item: SubscriberRow } ) => {
								const values = managedOnValues( item );
								if ( values.length === 0 ) {
									return <span>—</span>;
								}
								return (
									<VStack spacing={ 2 } alignment="left">
										{ values.map( value => (
											<div key={ value }>{ THIS_SITE === value ? THIS_SITE_LABEL : value }</div>
										) ) }
									</VStack>
								);
							},
						},
				  ]
				: [] ),
			{
				id: 'groupRole',
				label: groupRoleLabel(),
				// Hidden by default (not in DEFAULT_VIEW fields). Display-only until
				// the endpoint gains a group-role filter (NPPD-2111). One line per
				// group, plan-qualified only when the reader belongs to more than one.
				enableSorting: false,
				render: ( { item } ) => {
					const entries = groupEntriesOf( item );
					if ( entries.length === 0 ) {
						return <span>—</span>;
					}
					return (
						<VStack spacing={ 2 } alignment="left">
							{ entries.map( ( e, i ) => (
								<div key={ i }>
									{ entries.length > 1
										? `${ ROLE_LABELS[ e.role as string ] } (${ e.group.plan })`
										: ROLE_LABELS[ e.role as string ] }
								</div>
							) ) }
						</VStack>
					);
				},
			},
			{
				id: 'lastPayment',
				label: __( 'Last payment', 'newspack-plugin' ),
				// Not server-sortable in this slice.
				enableSorting: false,
				render: ( { item } ) => <span className="newspack-dataviews__date">{ item.lastPayment ? fmtDate( item.lastPayment ) : '—' }</span>,
			},
			{
				id: 'memberSince',
				label: __( 'Registered', 'newspack-plugin' ),
				enableSorting: true,
				getValue: ( { item } ) => item.memberSince,
				render: ( { item } ) =>
					item.memberSince ? (
						<div>
							<div>
								<span className="newspack-dataviews__date">{ fmtDate( item.memberSince ) }</span>
							</div>
							<div className="newspack-subscribers__muted">{ fmtRelative( item.memberSince ) }</div>
						</div>
					) : (
						<span>—</span>
					),
			},
			{
				id: 'lastSeen',
				label: __( 'Last seen', 'newspack-plugin' ),
				// The reader's most recent page view, from the activity record the site
				// keeps for them — reading, not signing in, so a reader on a long-lived
				// auth cookie who visits daily is last seen today and logging out does
				// not erase it. Hidden by default; not server-sortable in this slice.
				enableSorting: false,
				render: ( { item } ) =>
					item.lastSeen ? (
						<div>
							<div>
								<span className="newspack-dataviews__date">{ fmtDate( item.lastSeen ) }</span>
							</div>
							<div className="newspack-subscribers__muted">{ fmtRelative( item.lastSeen ) }</div>
						</div>
					) : (
						<span>—</span>
					),
			},
			{
				id: 'tags',
				label: __( 'Tags', 'newspack-plugin' ),
				// The labels stored on the reader here on the site. Hidden by default;
				// display-only until there is a way to filter on them server-side.
				enableSorting: false,
				// The em-dash empty state matches every other column: an empty cell
				// reads as a rendering fault rather than as "nothing to show".
				render: ( { item } ) => {
					const tags = item.tags || [];
					if ( tags.length === 0 ) {
						return <span>—</span>;
					}
					return (
						<HStack spacing={ 1 } justify="flex-start" wrap>
							{ tags.map( t => (
								<Badge key={ t } intent="none">
									{ t }
								</Badge>
							) ) }
						</HStack>
					);
				},
			},
			{
				id: 'newsletters',
				label: __( 'Newsletters', 'newspack-plugin' ),
				// The lists the site records this reader as subscribed to. Each arrives
				// as `{ id, title }`, with a null title for a list the site holds no
				// definition for — routinely the ESP's own IDs, which are never
				// mirrored locally. The unresolved wording is composed here rather
				// than server-side so the ID stays machine-readable for the filter,
				// and so this string sits in the same bundle as the column heading
				// above it. Showing the bare ID is not an option: `abc123def`
				// in a publisher-facing column reads as a newsletter name.
				// Hidden by default, and shown when its filter is turned on (see
				// changeView). Filtered server-side: the `newsletter` param matches
				// readers by list ID.
				elements: newsletterElements,
				filterBy: { operators: [ 'isAny' ] as Operator[] },
				getValue: ( { item } ) => ( item.newsletters || [] ).map( list => String( list.id ) ),
				enableSorting: false,
				render: ( { item } ) => {
					const newsletters = item.newsletters || [];
					if ( newsletters.length === 0 ) {
						return <span>—</span>;
					}
					return <div>{ newsletters.map( list => newsletterName( list.id, list.title ) ).join( ', ' ) }</div>;
				},
			},
			{
				id: 'institutions',
				label: __( 'Institution', 'newspack-plugin' ),
				// The institutions that cover this reader through their email domain
				// and reader data rules, from the record the site refreshes daily.
				// Hidden by default, and shown when its filter is turned on (see
				// changeView). Filtered server-side: the `institution` param matches
				// readers by institution ID.
				elements: institutionElements,
				filterBy: { operators: [ 'isAny' ] as Operator[] },
				getValue: ( { item } ) => ( item.institutions || [] ).map( institution => String( institution.id ) ),
				enableSorting: false,
				render: ( { item } ) => {
					const institutions = item.institutions || [];
					if ( institutions.length === 0 ) {
						return <span>—</span>;
					}
					const institutionsUrl = window.newspackSubscribers?.institutionsUrl;
					// Each institution's name over the rule that covers the reader, as Registered stacks its two lines.
					return (
						<VStack spacing={ 2 } alignment="left">
							{ institutions.map( institution => (
								<div key={ institution.id }>
									<div>
										{ institutionsUrl ? (
											<a href={ `${ institutionsUrl }/${ institution.id }` }>{ institution.title }</a>
										) : (
											institution.title
										) }
									</div>
									{ institution.rule && (
										<div className="newspack-subscribers__muted">{ INSTITUTION_RULE_LABELS[ institution.rule ] }</div>
									) }
								</div>
							) ) }
						</VStack>
					);
				},
			},
		],
		[ avatars, planElements, managedOnElements, newsletterElements, institutionElements ]
	);
	const shownFields = useMemo( () => fields.filter( ( { id } ) => hasColumn( id ) ), [ fields ] );

	// DataViews only makes the title cell and the avatar clickable; delegate
	// clicks from the rest of the row to the same target, ignoring genuinely
	// interactive elements (the title and avatar buttons, selection checkbox,
	// links).
	//
	// DEPENDS ON DATAVIEWS INTERNAL MARKUP: the row is located by the
	// `dataviews-view-table__row` class, which DataViews owns and could rename on
	// upgrade — whole-row click-through would then silently stop working (grep for
	// "DEPENDS ON DATAVIEWS INTERNAL MARKUP" when bumping @wordpress/dataviews).
	// Keyboard users are unaffected either way: the title cell is a real button
	// wired to the same handler, which is the accessible path here.
	const onRowClick = ( event: MouseEvent< HTMLDivElement > ) => {
		const target = event.target as HTMLElement;
		if ( target.closest( 'a, button, input, label, [role="button"], [role="checkbox"]' ) ) {
			return;
		}
		const row = target.closest( 'tbody tr.dataviews-view-table__row' );
		if ( ! row ) {
			return;
		}
		// Resolve by the id stamped on the name cell, not the row's DOM position.
		const id = row.querySelector( '[data-subscriber-id]' )?.getAttribute( 'data-subscriber-id' );
		const item = items.find( s => String( s.id ) === String( id ) );
		if ( item ) {
			openSubscriber( item );
		}
	};

	// Surface the reader count in the header breadcrumb, e.g. "/ Readers (85)".
	// Before paint: this carries the width override, and an error arrives outside a
	// React event, so a passive effect would paint full-bleed for one frame first.
	useLayoutEffect( () => {
		setHeaderData( {
			// Header data is merged, so the explicit `undefined` is what clears a
			// previous `false`; a retry never changes the route, so nothing else would.
			fullWidth: error ? false : undefined,
			// Same reason: an explicit `undefined` clears the action when it no longer applies.
			actions: canExport
				? [
						{
							type: 'secondary',
							label: __( 'Export', 'newspack-plugin' ),
							action: () => setShowExport( true ),
							disabled: subscribersLoading || Boolean( error ),
						},
				  ]
				: undefined,
			sectionName: [
				{
					label: __( 'Readers', 'newspack-plugin' ),
					count: subscribersLoading || error ? undefined : total,
					countLabel: sprintf(
						/* translators: %s: number of readers matching the current view. */
						_n( '%s reader', '%s readers', total, 'newspack-plugin' ),
						formatCount( total )
					),
				},
			],
		} );
	}, [ setHeaderData, total, subscribersLoading, error, canExport ] );

	const { retryRef, retry } = useRetryFocus( { settled: ! subscribersLoading, failed: Boolean( error ), reload } );

	// Only the load that has nothing to show blanks the screen. Filtering and
	// sorting are server-side, so every filter toggle and every debounced keystroke
	// is a refetch — unmounting DataViews for those would take the search box's
	// focus with it and flash the applied filter chips away mid-interaction. Once a
	// response has settled, a refetch keeps DataViews mounted and shows its loading
	// state in place, for the same reason avatars fill in
	// progressively rather than holding the table back.
	//
	// A refetch with rows showing covers the screen with a spinner and blocks clicks
	// until it settles: DataViews' own one renders below the table, out of sight on
	// a long page. Keys still reach the controls underneath on purpose, so a reader
	// can keep typing in the search box. With no rows to cover, DataViews' spinner
	// stands in for the empty state, so it keeps that case. A failed read lands on
	// the error notice below, which never renders the overlay, so a failure can't
	// leave it stuck. Each refetch that settles announces the new count.
	const isRefreshing = subscribersLoading && items.length > 0;
	useAnnounceRefresh(
		isRefreshing,
		sprintf(
			/* translators: %s: number of readers matching the current view. */
			_n( '%s reader', '%s readers', total, 'newspack-plugin' ),
			formatCount( total )
		)
	);

	if ( subscribersLoading && ! settled ) {
		return (
			<div className="newspack-subscribers__loading">
				<Waiting isCenter />
			</div>
		);
	}

	// A failed read must not read as "this site has no readers": say so, and
	// offer a retry.
	if ( error ) {
		const message = sprintf(
			/* translators: %s: the error message returned by the server. */
			__( 'Could not load readers: %s', 'newspack-plugin' ),
			error
		);
		return (
			<LoadFailureNotice
				message={ message }
				action={
					<Button variant="link" ref={ retryRef } onClick={ retry }>
						{ __( 'Retry', 'newspack-plugin' ) }
					</Button>
				}
			/>
		);
	}

	return (
		// eslint-disable-next-line jsx-a11y/no-static-element-interactions, jsx-a11y/click-events-have-key-events
		<div className="newspack-subscribers__clickable-rows" onClick={ onRowClick } aria-busy={ isRefreshing || undefined }>
			{ /* The two reads fail independently, so a failed /plans is otherwise
			     silent: DataViews drops a filter whose `elements` is empty, so the
			     Subscription filter is simply absent (unless the view already
			     filters by a plan) and reads as a site that sells no plans. The
			     table itself is unaffected, hence a warning beside it
			     rather than the error notice that replaces the screen. */ }
			{ plansFailed && hasColumn( 'plans' ) && (
				<LoadFailureNotice
					status="warning"
					message={ __(
						'Could not load the plan list, so the Subscription filter is unavailable. Reload the page to try again.',
						'newspack-plugin'
					) }
				/>
			) }
			{ /* The filter reads what the site has stored, which can trail the email
			     service provider, so its rows are not that provider's audience. A
			     standing note, so it is not announced on each visit. */ }
			{ filtersBy( view, 'newsletters' ) && (
				<Notice className="newspack-subscribers__list-note" status="info" isDismissible={ false } spokenMessage="">
					{ __(
						'The Newsletters filter uses the sign-ups this site has stored for each reader. A change made at the email service provider shows here after the reader next logs in.',
						'newspack-plugin'
					) }
				</Notice>
			) }
			{ /* The filter and the column read a record the site refreshes daily,
			     so a reader who verified an email address today is not in it yet. */ }
			{ filtersBy( view, 'institutions' ) && (
				<Notice className="newspack-subscribers__list-note" status="info" isDismissible={ false } spokenMessage="">
					{ __(
						'The Institution filter uses a record of the readers each institution covers through its email domain and reader data rules. The record updates once a day and when an institution is saved.',
						'newspack-plugin'
					) }
				</Notice>
			) }
			<DataViews
				fitColumns={ FIT_COLUMNS }
				countLabel={ ( count, formatted ) =>
					sprintf(
						/* translators: %s: number of readers. */
						_n( '%s reader', '%s readers', count, 'newspack-plugin' ),
						formatted
					)
				}
				data={ items }
				fields={ shownFields }
				view={ view }
				onChangeView={ changeView }
				isLoading={ subscribersLoading && ! isRefreshing }
				paginationInfo={ { totalItems: total, totalPages: pages } }
				defaultLayouts={ { table: {} } }
				getItemId={ item => item.id as string }
				onClickItem={ openSubscriber }
				search
				inlineFilters
			/>
			{ isRefreshing && <RefreshOverlay /> }
			{ showExport && <ExportReadersFlow view={ view } total={ total } onClose={ () => setShowExport( false ) } /> }
		</div>
	);
}
