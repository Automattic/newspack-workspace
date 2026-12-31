/**
 * The subscriber list publishes its row count to the wizard header. A read still
 * in flight, or one that never landed, has no count to publish: "(0)" would
 * assert the site has no readers.
 */

/**
 * External dependencies
 */
import { render, act, screen, fireEvent } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { createReduxStore, register } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import SubscriberList from './SubscriberList';
import { resetSavedListView } from '../data/list-view-state';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

jest.mock( '../../../../packages/components/src/wizard/store', () => ( { WIZARD_STORE_NAMESPACE: 'test/subscriber-list' } ) );

// DataViews renders nothing; it only captures the props it was handed, so a
// column's render function can be exercised without a table. The list reads the
// router at module scope, so the proxy has to answer here too.
let mockDataViewsProps = null;
jest.mock( '../../../../packages/components/src', () => ( {
	CellList: jest.requireActual( '../../../../packages/components/src/cell-list' ).default,
	DataViews: props => {
		mockDataViewsProps = props;
		return null;
	},
	// A real button, because the focus restoration needs a host node to land on.
	Button: require( 'react' ).forwardRef( ( { children, ...props }, ref ) =>
		require( 'react' ).createElement( 'button', { ...props, ref }, children )
	),
	Notice: () => null,
	StatusBadge: ( { status, children } ) => require( 'react' ).createElement( 'span', { 'data-status': status }, children ),
	Waiting: () => null,
	Router: { useHistory: () => ( { push: jest.fn() } ), useLocation: () => ( { pathname: '/' } ) },
} ) );

jest.mock( '../flows/ExportReadersFlow', () => () => require( 'react' ).createElement( 'div', null, 'Export readers' ) );

jest.mock( '../data/use-avatars', () => ( { SHOW_AVATARS: false, useAvatars: () => ( { avatars: {}, loading: false } ) } ) );

let headerCalls = [];

register(
	createReduxStore( 'test/subscriber-list', {
		reducer: ( state = {} ) => state,
		actions: {
			setHeaderData: data => {
				headerCalls.push( data );
				return { type: 'NOOP' };
			},
		},
	} )
);

const subscriber = id => ( {
	id,
	name: `Reader ${ id }`,
	email: `reader${ id }@example.com`,
	status: 'active',
	groups: [],
	subscriptions: [],
	memberSince: '2026-01-01T00:00:00Z',
	lastPayment: null,
} );

const page = total => ( { items: Array.from( { length: total }, ( _, i ) => subscriber( i + 1 ) ), total, pages: 1 } );

/** The leaf of the last header payload that named the section. */
const publishedSection = () => {
	const named = headerCalls.filter( data => data.sectionName );
	return named[ named.length - 1 ].sectionName[ 0 ];
};

const lastHeaderCall = () => headerCalls[ headerCalls.length - 1 ];

// The list keeps its last view at module scope, so one test's view change would
// otherwise carry into the next.
beforeEach( () => {
	resetSavedListView();
} );

describe( 'the subscriber list header count', () => {
	beforeEach( () => {
		headerCalls = [];
		apiFetch.mockReset();
	} );

	it( 'publishes the count once the readers land', async () => {
		apiFetch.mockResolvedValue( page( 2 ) );
		await act( async () => {
			render( <SubscriberList /> );
		} );

		expect( publishedSection().label ).toBe( 'Readers' );
		expect( publishedSection().count ).toBe( 2 );
	} );

	it( 'publishes no count while the read is in flight', async () => {
		let land;
		apiFetch.mockReturnValue(
			new Promise( resolve => {
				land = resolve;
			} )
		);
		render( <SubscriberList /> );

		expect( publishedSection().label ).toBe( 'Readers' );
		expect( publishedSection().count ).toBeUndefined();

		await act( async () => {
			land( page( 1 ) );
		} );

		expect( publishedSection().count ).toBe( 1 );
	} );

	it( 'publishes no count when the read fails', async () => {
		apiFetch.mockRejectedValue( new Error( 'nope' ) );
		await act( async () => {
			render( <SubscriberList /> );
		} );

		expect( publishedSection().label ).toBe( 'Readers' );
		expect( publishedSection().count ).toBeUndefined();
	} );

	it( 'inflects the spoken count phrase', async () => {
		apiFetch.mockResolvedValue( page( 1 ) );
		await act( async () => {
			render( <SubscriberList /> );
		} );
		expect( publishedSection().countLabel ).toBe( '1 reader' );

		headerCalls = [];
		apiFetch.mockResolvedValue( page( 2 ) );
		await act( async () => {
			render( <SubscriberList /> );
		} );
		expect( publishedSection().countLabel ).toBe( '2 readers' );
	} );
} );

describe( 'the subscriber list width override', () => {
	beforeEach( () => {
		headerCalls = [];
		apiFetch.mockReset();
	} );

	it( 'leaves the section width alone once the readers land', async () => {
		apiFetch.mockResolvedValue( page( 1 ) );
		await act( async () => {
			render( <SubscriberList /> );
		} );

		// Presence, not just the value: only an explicit `undefined` clears a `false`.
		expect( 'fullWidth' in lastHeaderCall() ).toBe( true );
		expect( lastHeaderCall().fullWidth ).toBeUndefined();
	} );

	it( 'narrows the width when the read fails', async () => {
		apiFetch.mockRejectedValue( new Error( 'nope' ) );
		await act( async () => {
			render( <SubscriberList /> );
		} );

		expect( lastHeaderCall().fullWidth ).toBe( false );
	} );
} );

describe( 'the SubscriberList load-failure announcement', () => {
	beforeEach( () => {
		headerCalls = [];
		apiFetch.mockReset();
		speak.mockClear();
	} );

	it( 'announces the failure assertively', async () => {
		apiFetch.mockRejectedValue( new Error( 'nope' ) );
		await act( async () => {
			render( <SubscriberList /> );
		} );

		expect( speak ).toHaveBeenCalledWith( 'Could not load readers: nope', 'assertive' );
	} );

	it( 'says nothing when the read succeeds', async () => {
		apiFetch.mockResolvedValue( page( 1 ) );
		await act( async () => {
			render( <SubscriberList /> );
		} );

		expect( speak ).not.toHaveBeenCalled();
	} );
} );

describe( 'the SubscriberList retry affordance', () => {
	beforeEach( () => {
		headerCalls = [];
		apiFetch.mockReset();
	} );

	it( 'returns focus to Retry when a retry fails again', async () => {
		apiFetch.mockRejectedValue( new Error( 'nope' ) );
		await act( async () => {
			render( <SubscriberList /> );
		} );

		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Retry' } ) );
		} );

		expect( screen.getByRole( 'button', { name: 'Retry' } ) ).toHaveFocus();
	} );

	it( 'leaves focus where the reader moved it while the retry was in flight', async () => {
		apiFetch.mockRejectedValue( new Error( 'nope' ) );
		await act( async () => {
			render( <SubscriberList /> );
		} );

		const elsewhere = document.createElement( 'button' );
		document.body.appendChild( elsewhere );

		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Retry' } ) );
			elsewhere.focus();
		} );

		expect( elsewhere ).toHaveFocus();
		elsewhere.remove();
	} );

	it( 'leaves focus alone on the first failure', async () => {
		apiFetch.mockRejectedValue( new Error( 'nope' ) );
		await act( async () => {
			render( <SubscriberList /> );
		} );

		expect( screen.getByRole( 'button', { name: 'Retry' } ) ).not.toHaveFocus();
	} );
} );

/**
 * A refetch with rows already showing covers the screen with a spinner overlay
 * that blocks clicks until the read settles. DataViews' own spinner sits below
 * the table there, where it's easy to miss, so it's kept only for a refetch with
 * no rows to cover.
 */
describe( 'the subscriber list loading overlay', () => {
	beforeEach( () => {
		headerCalls = [];
		mockDataViewsProps = null;
		apiFetch.mockReset();
	} );

	// The overlay renders outside the list, so look for it in the whole document.
	const overlay = () => document.querySelector( '.newspack-subscribers__loading-overlay' );
	const listIn = container => container.querySelector( '.newspack-subscribers__clickable-rows' );

	/** Mount once `rows` subscribers have landed. */
	const mountWith = async rows => {
		apiFetch.mockResolvedValue( page( rows ) );
		let container;
		await act( async () => {
			( { container } = render( <SubscriberList /> ) );
		} );
		return container;
	};

	/** Mount, then start a refetch that settles only when `land` or `fail` is called. */
	const mountThenRefetch = async rows => {
		const container = await mountWith( rows );
		let land, fail;
		apiFetch.mockReturnValue(
			new Promise( ( resolve, reject ) => {
				land = resolve;
				fail = reject;
			} )
		);
		await act( async () => {
			mockDataViewsProps.onChangeView( { ...mockDataViewsProps.view, search: 'reader' } );
		} );
		return { container, land, fail };
	};

	it( 'covers the rows while a refetch is in flight, and clears once it lands', async () => {
		const { container, land } = await mountThenRefetch( 2 );

		expect( overlay() ).not.toBeNull();
		expect( listIn( container ) ).toHaveAttribute( 'aria-busy', 'true' );
		expect( mockDataViewsProps.isLoading ).toBe( false );

		await act( async () => {
			land( page( 2 ) );
		} );

		expect( overlay() ).toBeNull();
		expect( listIn( container ) ).not.toHaveAttribute( 'aria-busy' );
	} );

	// Inside the list, any ancestor that starts its own stacking context or
	// containing block would keep the overlay under popovers, or pin it to the
	// list instead of the screen.
	it( 'renders the overlay at the top level of the document', async () => {
		await mountThenRefetch( 2 );

		expect( overlay().parentElement ).toBe( document.body );
	} );

	// A press that moved focus would close an open filter popover, and take the
	// search box away from a reader still typing in it.
	it( 'keeps focus where it is when the overlay is pressed', async () => {
		await mountThenRefetch( 2 );

		// jsdom never moves focus on a press, so check the cancelled press that keeps
		// it in place in a browser: fireEvent returns false when it was cancelled.
		expect( fireEvent.mouseDown( overlay() ) ).toBe( false );
	} );

	// The overlay blocks clicks, so a read that fails must never leave it up.
	it( 'clears the overlay when the refetch fails', async () => {
		const { fail } = await mountThenRefetch( 2 );

		await act( async () => {
			fail( new Error( 'nope' ) );
		} );

		expect( overlay() ).toBeNull();
	} );

	it( "leaves a refetch with no rows to DataViews' own spinner", async () => {
		await mountThenRefetch( 0 );

		expect( overlay() ).toBeNull();
		expect( mockDataViewsProps.isLoading ).toBe( true );
	} );
} );

/**
 * Opening a profile unmounts the list. Coming back by any route (back button,
 * the profile's back link, an edited URL) remounts it, and the reader should find
 * the filters, search, sort and page they left.
 */
describe( 'the subscriber list view across profile visits', () => {
	beforeEach( () => {
		headerCalls = [];
		mockDataViewsProps = null;
		apiFetch.mockReset();
		// Enough pages that a restored page 3 is still inside the list.
		apiFetch.mockResolvedValue( { ...page( 2 ), pages: 5 } );
	} );

	/** Change the list's view, then unmount it, as opening a profile does. */
	const leaveWith = async changes => {
		let unmount;
		await act( async () => {
			( { unmount } = render( <SubscriberList /> ) );
		} );
		const changedView = { ...mockDataViewsProps.view, ...changes };
		await act( async () => {
			mockDataViewsProps.onChangeView( changedView );
		} );
		unmount();
		return changedView;
	};

	it( 'restores the view the reader left when the list remounts', async () => {
		const changedView = await leaveWith( {
			page: 3,
			perPage: 50,
			sort: { field: 'name', direction: 'asc' },
			search: 'reader',
			filters: [ { field: 'status', operator: 'isAny', value: [ 'active' ] } ],
		} );

		apiFetch.mockClear();
		await act( async () => {
			render( <SubscriberList /> );
		} );

		expect( mockDataViewsProps.view ).toEqual( changedView );
		// The remount's first subscribers read asks for the restored view, not the
		// default one.
		const subscriberReads = apiFetch.mock.calls
			.map( ( [ { path } ] ) => decodeURIComponent( path ) )
			.filter( path => path.includes( '/subscribers?' ) );
		const requestedPath = subscriberReads[ 0 ];
		expect( subscriberReads ).toHaveLength( 1 );
		expect( requestedPath ).toContain( 'page=3' );
		expect( requestedPath ).toContain( 'per_page=50' );
		expect( requestedPath ).toContain( 'orderby=name' );
		expect( requestedPath ).toContain( 'order=asc' );
		expect( requestedPath ).toContain( 'search=reader' );
		expect( requestedPath ).toContain( 'status[0]=active' );
	} );

	// DataViews drops a filter whose field has no options, so with the plan list
	// unavailable a restored Subscription filter would narrow the list with no chip
	// to show it or clear it.
	it( 'keeps a restored Subscription filter visible when the plan list fails to load', async () => {
		await leaveWith( { filters: [ { field: 'plans', operator: 'isAny', value: [ 'Gold' ] } ] } );

		apiFetch.mockImplementation( ( { path } ) =>
			path.includes( '/plans' ) ? Promise.reject( new Error( 'nope' ) ) : Promise.resolve( page( 2 ) )
		);
		await act( async () => {
			render( <SubscriberList /> );
		} );

		const plansField = mockDataViewsProps.fields.find( field => 'plans' === field.id );
		expect( plansField.elements ).toEqual( [ { value: 'Gold', label: 'Gold' } ] );
	} );

	it( 'moves a restored page back inside the list when the list has shrunk', async () => {
		await leaveWith( { page: 3 } );

		// The list now has two pages, so page 3 comes back empty.
		apiFetch.mockImplementation( ( { path } ) =>
			Promise.resolve( /[?&]page=3(&|$)/.test( path ) ? { items: [], total: 30, pages: 2 } : { ...page( 2 ), total: 30, pages: 2 } )
		);
		await act( async () => {
			render( <SubscriberList /> );
		} );

		expect( mockDataViewsProps.view.page ).toBe( 2 );
	} );

	// Until the new page's own response lands, the page count on hand is the
	// previous view's, which says nothing about whether the new page exists.
	it( 'leaves a newly picked page alone until its own response lands', async () => {
		apiFetch.mockResolvedValue( { ...page( 2 ), pages: 1 } );
		await act( async () => {
			render( <SubscriberList /> );
		} );

		apiFetch.mockReturnValue( new Promise( () => {} ) );
		await act( async () => {
			mockDataViewsProps.onChangeView( { ...mockDataViewsProps.view, page: 2 } );
		} );

		expect( mockDataViewsProps.view.page ).toBe( 2 );
	} );
} );

/**
 * The Newsletters column shows what the site records a reader as subscribed to.
 * The endpoint sends `{ id, title }` per list and reports an unresolved one — a
 * list the site holds no definition for, routinely an ESP's own ID — as a null
 * title, leaving the wording to this column.
 */
describe( 'the newsletters column', () => {
	beforeEach( () => {
		headerCalls = [];
		mockDataViewsProps = null;
		apiFetch.mockReset();
	} );

	/** Mount the list, then render the newsletters cell for one reader. */
	const renderNewsletters = async newsletters => {
		apiFetch.mockResolvedValue( { items: [ { ...subscriber( 1 ), newsletters } ], total: 1, pages: 1 } );
		await act( async () => {
			render( <SubscriberList /> );
		} );
		const column = mockDataViewsProps.fields.find( field => 'newsletters' === field.id );
		return render( column.render( { item: { newsletters } } ) ).container.textContent;
	};

	it( 'names a resolved list by its title and an unresolved one by the ID a filter would match on', async () => {
		const cell = await renderNewsletters( [
			{ id: 'newspack-42', title: 'Daily Brief' },
			{ id: 'abc123def', title: null },
		] );

		expect( cell ).toBe( 'Daily Brief, Unknown list (abc123def)' );
	} );
} );

/**
 * The Newsletters filter offers the site's lists and "No newsletters". The lists
 * come with the page, so a site without the Newsletters plugin has none and gets
 * no filter.
 */
describe( 'the newsletters filter', () => {
	beforeEach( () => {
		headerCalls = [];
		mockDataViewsProps = null;
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( { items: [ subscriber( 1 ) ], total: 1, pages: 1 } );
	} );

	afterEach( () => {
		delete window.newspackSubscribers;
	} );

	/** Mount the list on a site with the given newsletter lists, and return the Newsletters field. */
	const mountWithLists = async newsletterLists => {
		window.newspackSubscribers = { newsletterLists };
		await act( async () => {
			render( <SubscriberList /> );
		} );
		return mockDataViewsProps.fields.find( field => 'newsletters' === field.id );
	};

	it( 'offers the lists of the site by title, then "No newsletters"', async () => {
		const field = await mountWithLists( [ { id: 'newspack-42', title: 'Daily Brief' } ] );

		expect( field.elements.map( ( { value, label } ) => [ value, label ] ) ).toEqual( [
			[ 'newspack-42', 'Daily Brief' ],
			[ 'newspack-no-newsletters', 'No newsletters' ],
		] );
		expect( field.getValue( { item: { newsletters: [ { id: 'newspack-42', title: 'Daily Brief' } ] } } ) ).toEqual( [ 'newspack-42' ] );
	} );

	it( 'offers nothing on a site with no lists, so DataViews shows no filter', async () => {
		const field = await mountWithLists( [] );

		expect( field.elements ).toEqual( [] );
	} );

	it( 'shows the Newsletters column when the filter is turned on, and lets it be hidden again', async () => {
		await mountWithLists( [ { id: 'newspack-42', title: 'Daily Brief' } ] );
		const filtered = {
			...mockDataViewsProps.view,
			filters: [ { field: 'newsletters', operator: 'isAny', value: [ 'newspack-42' ] } ],
		};
		expect( filtered.fields ).not.toContain( 'newsletters' );
		expect( screen.queryByText( /sign-ups this site has stored/ ) ).not.toBeInTheDocument();

		await act( async () => {
			mockDataViewsProps.onChangeView( filtered );
		} );
		expect( mockDataViewsProps.view.fields ).toContain( 'newsletters' );
		// The filter reads stored sign-ups, and says so while it is on.
		expect( screen.getByText( /sign-ups this site has stored/ ) ).toBeInTheDocument();

		await act( async () => {
			mockDataViewsProps.onChangeView( {
				...mockDataViewsProps.view,
				fields: mockDataViewsProps.view.fields.filter( field => field !== 'newsletters' ),
			} );
		} );
		expect( mockDataViewsProps.view.fields ).not.toContain( 'newsletters' );
	} );
} );

/**
 * The Institution filter and column. The Institutions list links each reader
 * count here with `?institution=<id>` on the route.
 */
describe( 'SubscriberList Institution filter', () => {
	beforeEach( () => {
		mockDataViewsProps = null;
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( { items: [ subscriber( 1 ) ], total: 1, pages: 1 } );
	} );

	afterEach( () => {
		delete window.newspackSubscribers;
		window.location.hash = '';
	} );

	/** Mount the list on a site with the given institutions, and return the Institution field DataViews gets. */
	const mountWithInstitutions = async institutions => {
		window.newspackSubscribers = { institutions, institutionsUrl: 'https://example.test/wp-admin/admin.php?page=access#/institutions' };
		await act( async () => {
			render( <SubscriberList /> );
		} );
		return mockDataViewsProps.fields.find( field => 'institutions' === field.id );
	};

	it( 'starts filtered to the linked institution, with its column first', async () => {
		window.location.hash = '#/?institution=84';
		const field = await mountWithInstitutions( [ { id: 84, title: 'Small College' } ] );

		expect( field.elements ).toEqual( [ { value: '84', label: 'Small College' } ] );
		expect( mockDataViewsProps.view.filters ).toEqual( [ { field: 'institutions', operator: 'isAny', value: [ '84' ] } ] );
		expect( mockDataViewsProps.view.fields[ 0 ] ).toBe( 'institutions' );
		// The filter reads a daily record, and says so while it is on.
		expect( screen.getByText( /updates once a day/ ) ).toBeInTheDocument();
	} );

	it( 'has no filter and no column on a site with no institution that counts readers', async () => {
		window.location.hash = '#/?institution=84';
		const field = await mountWithInstitutions( [] );

		expect( field ).toBeUndefined();
		expect( mockDataViewsProps.view.filters ).toEqual( [] );
	} );

	it( 'names each institution of a reader over the rule that covers them', async () => {
		const field = await mountWithInstitutions( [ { id: 84, title: 'Small College' } ] );
		render( field.render( { item: { institutions: [ { id: 84, title: 'Small College', rule: 'reader_data' } ] } } ) );

		expect( screen.getByRole( 'link', { name: 'Small College' } ) ).toHaveAttribute(
			'href',
			'https://example.test/wp-admin/admin.php?page=access#/institutions/84'
		);
		expect( screen.getByText( 'Reader data' ) ).toBeInTheDocument();
	} );
} );

/**
 * Subscriptions other network sites manage sit in the list beside the local ones.
 * The site that manages each one is named after the plan rather than inside its
 * link, and the Managed on filter narrows the list by it.
 */
describe( 'the network subscription rows', () => {
	beforeEach( () => {
		headerCalls = [];
		mockDataViewsProps = null;
		apiFetch.mockReset();
	} );

	const networkSubscription = ( id, site, status = 'active' ) => ( {
		id,
		plan: `All-Access Premium (${ site })`,
		planName: 'All-Access Premium',
		status,
		editUrl: `https://${ id }.example.com/wp-admin/post.php?post=${ id }&action=edit`,
		isComplimentary: false,
		managedOn: { name: site, url: `https://${ id }.example.com` },
	} );

	const localSubscription = { id: 7, plan: 'Digital', status: 'active', editUrl: '/edit/7', isComplimentary: false };

	/** Mount the list with the given network sites and rows. */
	const mount = async ( { sites = [], items = [ subscriber( 1 ) ] } = {} ) => {
		apiFetch.mockImplementation( ( { path } ) =>
			Promise.resolve( path.includes( '/plans' ) ? { items: [], sites } : { items, total: items.length, pages: 1 } )
		);
		await act( async () => {
			render( <SubscriberList /> );
		} );
	};

	const field = id => mockDataViewsProps.fields.find( f => id === f.id );

	it( 'shows the filters beside the search', async () => {
		await mount();

		expect( mockDataViewsProps.inlineFilters ).toBe( true );
	} );

	it( 'names the managing site after the plan, outside its link', async () => {
		await mount();
		const item = { ...subscriber( 1 ), subscriptions: [ networkSubscription( 12, 'Riverbend Daily' ) ] };
		const { container } = render( field( 'plans' ).render( { item } ) );

		expect( container.querySelector( 'a' ).textContent ).toBe( 'All-Access Premium' );
		expect( container.textContent ).toBe( 'All-Access Premium\u00a0(Riverbend Daily)' );
	} );

	it( 'names a group membership by the plan it is sold on, not the group', async () => {
		await mount();
		const item = {
			...subscriber( 1 ),
			groups: [
				{ id: 5, plan: 'Acme Team', planName: 'Team Plan', status: 'active', role: 'member', editUrl: '/edit/5', isComplimentary: false },
			],
		};
		const { container } = render( field( 'plans' ).render( { item } ) );

		expect( container.querySelector( 'a' ).textContent ).toBe( 'Team Plan' );
		expect( container.textContent ).toBe( 'Team Plan\u00a0(Group)' );
		expect( field( 'plans' ).getValue( { item } ) ).toEqual( [ 'Team Plan' ] );
	} );

	it( 'shows two subscriptions and toggles the rest', async () => {
		await mount();
		const item = {
			...subscriber( 1 ),
			subscriptions: [ 7, 8, 9, 10 ].map( id => ( { ...localSubscription, id, plan: `Plan ${ id }`, editUrl: `/edit/${ id }` } ) ),
		};
		const { container, getByRole } = render( field( 'plans' ).render( { item } ) );
		const toggle = getByRole( 'button', { name: 'Show 2 more' } );

		expect( container.querySelectorAll( 'a' ) ).toHaveLength( 2 );
		expect( toggle.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		expect( container.querySelector( `#${ CSS.escape( toggle.getAttribute( 'aria-controls' ) ) }` ) ).not.toBeNull();

		fireEvent.click( toggle );

		expect( container.querySelectorAll( 'a' ) ).toHaveLength( 4 );
		expect( toggle.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		expect( toggle.textContent ).toBe( 'Show less' );
	} );

	it( 'keeps an open row open when DataViews remounts the cell', async () => {
		await mount();
		const item = {
			...subscriber( 1 ),
			subscriptions: [ 7, 8, 9, 10 ].map( id => ( { ...localSubscription, id, plan: `Plan ${ id }`, editUrl: `/edit/${ id }` } ) ),
		};
		const first = render( field( 'plans' ).render( { item } ) );
		fireEvent.click( first.getByRole( 'button', { name: 'Show 2 more' } ) );
		first.unmount();

		const { container } = render( field( 'plans' ).render( { item } ) );

		expect( container.querySelectorAll( 'a' ) ).toHaveLength( 4 );
	} );

	it( 'leaves the toggle out for two subscriptions or fewer', async () => {
		await mount();
		const item = { ...subscriber( 1 ), subscriptions: [ localSubscription, { ...localSubscription, id: 8, plan: 'Print' } ] };
		const { container } = render( field( 'plans' ).render( { item } ) );

		expect( container.querySelectorAll( 'a' ) ).toHaveLength( 2 );
		expect( container.querySelector( 'button' ) ).toBeNull();
	} );

	it( 'keeps the plan-and-site label as the value the Subscription filter matches', async () => {
		await mount();
		const item = { ...subscriber( 1 ), subscriptions: [ networkSubscription( 12, 'Riverbend Daily' ) ] };

		expect( field( 'plans' ).getValue( { item } ) ).toEqual( [ 'All-Access Premium (Riverbend Daily)' ] );
	} );

	it( 'offers This site, then each network site, as Managed on options', async () => {
		await mount( { sites: [ "Reader's News & Co", 'Riverbend Daily' ] } );

		expect( field( 'managedOn' ).elements ).toEqual( [
			{ value: 'this-site', label: 'This site' },
			{ value: "Reader's News & Co", label: "Reader's News & Co" },
			{ value: 'Riverbend Daily', label: 'Riverbend Daily' },
		] );
	} );

	it( 'leaves Managed on out on a site with no network subscriptions', async () => {
		await mount();

		expect( field( 'managedOn' ) ).toBeUndefined();
	} );

	it( 'keeps a restored Managed on filter clearable when the site list comes back empty', async () => {
		await mount();
		await act( async () => {
			mockDataViewsProps.onChangeView( {
				...mockDataViewsProps.view,
				filters: [ { field: 'managedOn', operator: 'isAny', value: [ 'this-site' ] } ],
			} );
		} );

		expect( field( 'managedOn' ).elements ).toEqual( [ { value: 'this-site', label: 'This site' } ] );
	} );

	it( "lists where a reader's subscriptions are managed, this site first and without repeats", async () => {
		await mount( { sites: [ 'Riverbend Daily' ] } );
		const item = {
			...subscriber( 1 ),
			subscriptions: [ networkSubscription( 12, 'Riverbend Daily' ), localSubscription, networkSubscription( 13, 'Riverbend Daily' ) ],
		};

		expect( field( 'managedOn' ).getValue( { item } ) ).toEqual( [ 'this-site', 'Riverbend Daily' ] );
		expect( render( field( 'managedOn' ).render( { item } ) ).container.textContent ).toBe( 'This siteRiverbend Daily' );
	} );

	it( 'leaves a cancelled subscription out of Managed on while a live one remains', async () => {
		await mount( { sites: [ 'Riverbend Daily' ] } );
		const item = { ...subscriber( 1 ), subscriptions: [ networkSubscription( 12, 'Riverbend Daily', 'cancelled' ), localSubscription ] };

		expect( field( 'managedOn' ).getValue( { item } ) ).toEqual( [ 'this-site' ] );
	} );
} );

describe( 'the subscriber column', () => {
	beforeEach( () => {
		headerCalls = [];
		mockDataViewsProps = null;
		apiFetch.mockReset();
	} );

	// The avatar setting is off in this file's mock, so DataViews must get no media
	// field: an empty slot would still take its square beside every name.
	it( 'shows the email under the name and leaves out the avatar slot when avatars are off', async () => {
		apiFetch.mockResolvedValue( page( 1 ) );
		await act( async () => {
			render( <SubscriberList /> );
		} );

		expect( mockDataViewsProps.view.descriptionField ).toBe( 'email' );
		expect( mockDataViewsProps.view.mediaField ).toBeUndefined();
		expect( mockDataViewsProps.fields.some( field => 'avatar' === field.id ) ).toBe( false );
	} );

	// The whole-row click resolves the reader from this id, wherever in the row the
	// click lands, so it has to stay on the name.
	it( 'stamps the subscriber id on the name the row click resolves', async () => {
		apiFetch.mockResolvedValue( page( 1 ) );
		await act( async () => {
			render( <SubscriberList /> );
		} );
		const name = mockDataViewsProps.fields.find( field => 'name' === field.id );
		const { container } = render( name.render( { item: subscriber( 4 ) } ) );

		expect( container.querySelector( '[data-subscriber-id="4"]' ).textContent ).toBe( 'Reader 4' );
	} );
} );

/**
 * The list holds every reader account, so most rows can be readers who never
 * subscribed. Their status cell says so: an empty one reads as missing data.
 */
describe( 'the status cell', () => {
	beforeEach( () => {
		headerCalls = [];
		mockDataViewsProps = null;
		apiFetch.mockReset();
	} );

	const renderStatusField = async () => {
		apiFetch.mockResolvedValue( page( 1 ) );
		await act( async () => {
			render( <SubscriberList /> );
		} );
		return mockDataViewsProps.fields.find( field => 'status' === field.id );
	};

	it( 'says "No subscription" only for a reader who holds none, not for a lapsed subscriber', async () => {
		const status = await renderStatusField();
		const statusText = item => render( status.render( { item } ) ).container.textContent;

		expect( statusText( { ...subscriber( 1 ), status: '' } ) ).toBe( 'No subscription' );
		expect( statusText( { ...subscriber( 2 ), status: 'active' } ) ).toBe( 'Active' );
		expect( statusText( { ...subscriber( 3 ), status: 'cancelled', subscriptions: [ { status: 'cancelled' } ] } ) ).toBe( 'Canceled' );
	} );

	it( 'filters by subscription statuses alone', async () => {
		const status = await renderStatusField();

		expect( status.elements.map( ( { label } ) => label ) ).toEqual( [ 'Active', 'Pending', 'On hold', 'Canceled' ] );
	} );
} );

describe( 'the Support, Subscription and Donation columns', () => {
	beforeEach( () => {
		headerCalls = [];
		mockDataViewsProps = null;
		apiFetch.mockReset();
	} );

	afterEach( () => {
		delete window.newspackSubscribers;
	} );

	const NEVER_SUBSCRIBED = 'newspack-never-subscribed';
	const PLAN_LIST = { items: [ 'Digital', 'Print' ], sites: [ 'Riverbend Daily' ] };

	/** Mount the list. No plan list means it fails to load. */
	const mount = async planList => {
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path.includes( '/plans' ) ) {
				return planList ? Promise.resolve( planList ) : Promise.reject( new Error( 'nope' ) );
			}
			return Promise.resolve( page( 1 ) );
		} );
		await act( async () => {
			render( <SubscriberList /> );
		} );
	};

	const field = id => mockDataViewsProps.fields.find( f => id === f.id );
	const renderCell = ( id, values ) => render( field( id ).render( { item: { ...subscriber( 1 ), ...values } } ) );

	/** A cell's links and the muted lines under them, in order. */
	const linesIn = container => [ ...container.querySelectorAll( 'a, .newspack-subscribers__muted' ) ].map( node => node.textContent );

	const plan = ( id, status = 'active', reason, date ) => ( {
		id,
		plan: `Plan ${ id }`,
		status,
		ended: reason ? { reason, date } : null,
		editUrl: `/edit/${ id }`,
		isDonation: false,
	} );

	it( 'shows the columns in order, with Plan status hidden', async () => {
		await mount( PLAN_LIST );

		expect( mockDataViewsProps.view.fields.map( id => field( id ).label ) ).toEqual( [
			'Support',
			'Subscription',
			'Donation',
			'Last payment',
			'Registered',
		] );
		expect( mockDataViewsProps.fitColumns ).toEqual( [ 'support', 'status' ] );
	} );

	// A site with no Subscription filter has no use for the notice about its options.
	it.each( [
		[ 'hasPlans', 'plans', 0 ],
		[ 'tracksDonations', 'donation', 1 ],
	] )( 'leaves a column out when %s is false', async ( setting, id, planNotices ) => {
		window.newspackSubscribers = { [ setting ]: false };
		await mount();
		const shown = [ 'support', 'plans', 'donation', 'lastPayment', 'memberSince' ].filter( column => column !== id );

		expect( mockDataViewsProps.view.fields ).toEqual( shown );
		expect( field( id ) ).toBeUndefined();
		expect( screen.queryAllByText( /Could not load the plan list/ ) ).toHaveLength( planNotices );
	} );

	it.each( [
		[ 'active', 'Active', 'active' ],
		[ 'cancelled', 'Canceled', 'cancelled' ],
		[ 'lapsed', 'Lapsed', 'attention' ],
	] )( 'shows %s support as one badge', async ( support, label, status ) => {
		await mount( PLAN_LIST );
		const { container } = renderCell( 'support', { support, subscriptions: [ plan( 1 ), plan( 2, 'on-hold' ) ] } );

		expect( container.textContent ).toBe( label );
		expect( container.querySelectorAll( `[data-status="${ status }"]` ) ).toHaveLength( 1 );
	} );

	it.each( [
		[
			'live plans by status, newest first, without the ended ones',
			[ plan( 3, 'on-hold' ), plan( 2, 'pending' ), plan( 5, 'on-hold' ), plan( 1 ), plan( 4 ), plan( 9, 'cancelled', 'cancelled' ) ],
			[ 'Plan 4', 'Plan 1', 'Plan 5', 'On hold', 'Plan 3', 'On hold', 'Plan 2', 'Pending' ],
		],
		[
			'ended plans, most recently ended first',
			[
				plan( 9, 'cancelled', 'lapsed', null ),
				plan( 3, 'cancelled', 'lapsed', '2025-12-31' ),
				plan( 8, 'cancelled', 'cancelled', null ),
				plan( 2, 'cancelled', 'cancelled', '2026-05-01' ),
			],
			[ 'Plan 2', 'Canceled May 1, 2026', 'Plan 3', 'Lapsed December 31, 2025', 'Plan 9', 'Lapsed', 'Plan 8', 'Canceled' ],
		],
	] )( 'lists %s', async ( _, subscriptions, lines ) => {
		await mount( PLAN_LIST );
		// A group sorts among the rest.
		const { container, getByRole } = renderCell( 'plans', { subscriptions: subscriptions.slice( 1 ), groups: subscriptions.slice( 0, 1 ) } );
		fireEvent.click( getByRole( 'button', { name: /^Show \d more$/ } ) );

		expect( linesIn( container ) ).toEqual( lines );
	} );

	it( 'leaves donations to the Donation column and Plan status', async () => {
		await mount( PLAN_LIST );
		const donation = { ...plan( 2 ), isComplimentary: true, isDonation: true };
		const ended = { ...plan( 1, 'cancelled', 'cancelled', '2026-05-01' ), managedOn: { name: 'Riverbend Daily' } };
		const item = { ...subscriber( 1 ), subscriptions: [ donation, ended ] };

		expect( linesIn( renderCell( 'plans', item ).container ) ).toEqual( [ 'Plan 1', 'Canceled May 1, 2026' ] );
		expect( field( 'plans' ).getValue( { item } ) ).toEqual( [ 'Plan 1' ] );
		expect( field( 'access' ).getValue( { item } ) ).toBe( '' );
		expect( field( 'managedOn' ).getValue( { item } ) ).toEqual( [ 'Riverbend Daily' ] );
		expect( field( 'status' ).getValue( { item } ) ).toEqual( [ 'active' ] );
		expect( renderCell( 'plans', { subscriptions: [ donation ] } ).container.textContent ).toBe( '—' );
	} );

	it.each( [
		[ { kind: 'one-time', date: '2026-06-01' }, 'One-time donation, June 1, 2026, view order', [ 'One-time', 'June 1, 2026' ] ],
		[ { kind: 'one-time', date: null }, 'One-time donation, view order', [ 'One-time' ] ],
		[ { kind: 'recurring', date: null, onHold: false }, 'Recurring donation, view subscription', [ 'Recurring' ] ],
		[ { kind: 'recurring', date: null, onHold: true }, 'Recurring donation, view subscription', [ 'Recurring', 'On hold' ] ],
		[ { kind: 'former', date: '2026-05-01' }, 'Former donation, ended May 1, 2026, view subscription', [ 'Former', 'Ended May 1, 2026' ] ],
		[ { kind: 'former', date: null }, 'Former donation, view subscription', [ 'Former' ] ],
	] )( 'shows and names the donation %j', async ( donation, name, lines ) => {
		await mount( PLAN_LIST );
		const linked = renderCell( 'donation', { donation: { ...donation, editUrl: '/edit/7' } } );

		expect( linked.getByRole( 'link', { name } ) ).toHaveAttribute( 'href', '/edit/7' );
		expect( linesIn( linked.container ) ).toEqual( lines );

		const unlinked = renderCell( 'donation', { donation: { ...donation, editUrl: '' } } );

		expect( unlinked.container.querySelector( 'a' ) ).toBeNull();
		expect( unlinked.container.textContent ).toBe( lines.join( '' ) );
	} );

	it( 'shows a dash for a reader who never donated', async () => {
		await mount( PLAN_LIST );

		expect( renderCell( 'donation', { donation: null } ).container.textContent ).toBe( '—' );
	} );

	it.each( [
		[ 'support', 'Support', { active: 'Active', cancelled: 'Canceled', lapsed: 'Lapsed', never: 'Never' }, [ 'isAny', 'isNone' ] ],
		[ 'plans', 'Subscription', { Digital: 'Digital', Print: 'Print', [ NEVER_SUBSCRIBED ]: 'Never subscribed' }, [ 'isAny', 'isNone' ] ],
		[
			'donation',
			'Donation',
			{ 'one-time': 'One-time', recurring: 'Recurring', former: 'Former', never: 'Never donated' },
			[ 'isAny', 'isNone' ],
		],
		[ 'status', 'Plan status', { active: 'Active', pending: 'Pending', 'on-hold': 'On hold', cancelled: 'Canceled' }, [ 'isAny' ] ],
	] )( 'filters by %s', async ( id, label, options, operators ) => {
		await mount( PLAN_LIST );

		expect( field( id ).label ).toBe( label );
		expect( field( id ).elements ).toEqual( Object.entries( options ).map( ( [ value, text ] ) => ( { value, label: text } ) ) );
		expect( field( id ).filterBy.operators ).toEqual( operators );
	} );

	it.each( [
		[ 'loads', PLAN_LIST, [ 'Digital', 'Print', 'Retired', NEVER_SUBSCRIBED ] ],
		[ 'fails to load', null, [ 'Retired', NEVER_SUBSCRIBED ] ],
	] )( 'keeps the options a Subscription filter selects when the plan list %s', async ( _, planList, values ) => {
		await mount( planList );
		await act( async () => {
			mockDataViewsProps.onChangeView( {
				...mockDataViewsProps.view,
				filters: [ { field: 'plans', operator: 'isNone', value: [ NEVER_SUBSCRIBED, 'Retired' ] } ],
			} );
		} );

		expect( field( 'plans' ).elements.map( ( { value } ) => value ) ).toEqual( values );
	} );
} );

describe( 'the Export header action', () => {
	beforeEach( () => {
		headerCalls = [];
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( page( 2 ) );
	} );
	afterEach( () => {
		delete window.newspackSubscribers;
	} );

	it( 'offers Export only when canExport', async () => {
		window.newspackSubscribers = { canExport: true };
		await act( async () => {
			render( <SubscriberList /> );
		} );
		expect( lastHeaderCall().actions.map( a => a.label ) ).toEqual( [ 'Export' ] );

		headerCalls = [];
		delete window.newspackSubscribers;
		await act( async () => {
			render( <SubscriberList /> );
		} );
		expect( lastHeaderCall().actions ).toBeUndefined();
	} );

	it( 'disables Export while loading', async () => {
		window.newspackSubscribers = { canExport: true };
		apiFetch.mockReturnValue( new Promise( () => {} ) );
		render( <SubscriberList /> );
		expect( lastHeaderCall().actions[ 0 ].disabled ).toBe( true );
	} );

	it( 'disables Export when the read fails', async () => {
		window.newspackSubscribers = { canExport: true };
		apiFetch.mockRejectedValue( new Error( 'nope' ) );
		await act( async () => {
			render( <SubscriberList /> );
		} );
		expect( lastHeaderCall().actions[ 0 ].disabled ).toBe( true );
	} );

	it( 'opens the export modal from the action', async () => {
		window.newspackSubscribers = { canExport: true };
		await act( async () => {
			render( <SubscriberList /> );
		} );
		expect( lastHeaderCall().actions[ 0 ].disabled ).toBe( false );
		expect( screen.queryByText( 'Export readers' ) ).toBeNull();
		act( () => lastHeaderCall().actions[ 0 ].action() );
		expect( screen.getByText( 'Export readers' ) ).toBeInTheDocument();
	} );
} );
