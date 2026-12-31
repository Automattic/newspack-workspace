/**
 * Deleting an institution drops the fetched option list the gate pickers name institutions from.
 */

/**
 * External dependencies
 */
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

/**
 * Internal dependencies
 */
import Institutions from './index';

// mock-prefixed so Jest's hoisted jest.mock factories may close over them.
const mockApiFetch = jest.fn();
const mockInvalidate = jest.fn();
const mockDataViewsProps = { current: null };

jest.mock( '@wordpress/api-fetch', () => ( { __esModule: true, default: ( ...args ) => mockApiFetch( ...args ) } ) );

// One object for the life of the suite: the list's fetch callback closes over these, and
// a fresh object per render would re-run the fetch effect on every render.
const mockSetHeaderData = jest.fn();
jest.mock( '@wordpress/data', () => {
	const dispatch = {
		setHeaderData: ( ...args ) => mockSetHeaderData( ...args ),
		addNotice: jest.fn(),
	};
	return { useDispatch: () => dispatch };
} );

// The real @wordpress/components and @wordpress/dataviews cannot load in this
// jsdom env (data-store side effects throw at import); the behavior under
// test does not touch either.
jest.mock( '@wordpress/components', () => {
	const React = require( 'react' );
	const Passthrough = ( { children } ) => React.createElement( 'div', null, children );
	// A real button, so the delete confirmation's click handler can be exercised.
	const Button = ( { children, onClick, disabled } ) => React.createElement( 'button', { onClick, disabled }, children );
	// The tooltip's text is left out, as it is until the pointer is over the count.
	const Tooltip = ( { children } ) => children;
	const VisuallyHidden = ( { children } ) => React.createElement( 'span', null, children );
	return { Button, Notice: Passthrough, Spinner: Passthrough, Tooltip, VisuallyHidden };
} );

jest.mock( '@wordpress/dataviews', () => ( {
	filterSortAndPaginate: data => ( { data, paginationInfo: { totalItems: data.length, totalPages: 1 } } ),
} ) );

// DataViews and the router are irrelevant to the behavior under test.
jest.mock( '../../../../../../packages/components/src', () => {
	const React = require( 'react' );
	return {
		// Captured rather than rendered: the row actions are declared here and rendered
		// by the real DataViews, which cannot load in this jsdom env.
		DataViews: props => {
			mockDataViewsProps.current = props;
			return React.createElement( 'div', null, 'DataViews' );
		},
		Router: { useHistory: () => ( { push: jest.fn() } ) },
		formatCount: count => count.toLocaleString( 'en-US' ),
		formatSiteDate: seconds => new Date( seconds * 1000 ).toISOString().slice( 0, 10 ),
		formatSiteDateTime: seconds => new Date( seconds * 1000 ).toISOString(),
	};
} );

jest.mock( '../../../../../content-gate/access-rule-option-sources', () => ( {
	INSTITUTION_RULE_SLUG: 'institution',
	invalidateAccessRuleOptions: ( ...args ) => mockInvalidate( ...args ),
} ) );

jest.mock( '../../../../../../packages/components/src/wizard/store', () => ( {
	WIZARD_STORE_NAMESPACE: 'newspack/wizards',
} ) );

jest.mock( '../consts', () => ( {
	AUDIENCE_CONTENT_GATES_WIZARD_SLUG: 'newspack-audience-access-control',
} ) );

jest.mock( './onboarding', () => () => null );

describe( 'Institutions list — fetched option list invalidation', () => {
	// The gate pickers and summaries name institutions from a list fetched once per app
	// lifetime, so a deletion here has to drop it, or a deleted institution stays named
	// and selectable wherever a gate is inspected.
	it( 'drops the cached list when an institution is deleted', async () => {
		mockInvalidate.mockClear();
		mockApiFetch.mockResolvedValue( [ { id: 1, title: { raw: 'City Library' }, meta: {} } ] );

		render( <Institutions /> );
		await waitFor( () => expect( mockDataViewsProps.current ).not.toBeNull() );

		const { RenderModal } = mockDataViewsProps.current.actions.find( action => action.id === 'delete' );
		render( <RenderModal items={ [ { id: 1 } ] } closeModal={ () => {} } /> );

		await act( async () => {
			fireEvent.click( screen.getByText( 'Delete' ) );
		} );

		expect( mockInvalidate ).toHaveBeenCalledWith( 'institution' );
	} );
} );

describe( 'Institutions list — address lists', () => {
	const renderCell = async ( fieldId, meta ) => {
		mockApiFetch.mockResolvedValue( [] );
		render( <Institutions /> );
		await waitFor( () => expect( mockDataViewsProps.current ).not.toBeNull() );
		const field = mockDataViewsProps.current.fields.find( ( { id } ) => id === fieldId );
		return render( field.render( { item: { id: 1, title: { raw: 'City Library' }, meta } } ) ).container;
	};

	it( 'shows one space after a separator saved with one', async () => {
		const cell = await renderCell( 'email_domain', { np_institution_email_domain: 'a.edu, b.edu' } );

		expect( cell.textContent ).toBe( 'a.edu, b.edu' );
		expect( [ ...cell.querySelectorAll( '.newspack-institutions__list-item' ) ].map( item => item.textContent ) ).toEqual( [
			'a.edu,',
			'b.edu',
		] );
	} );

	it( 'splits reader data on semicolons only', async () => {
		const cell = await renderCell( 'reader_data', { np_institution_reader_data: 'org=Acme,Inc;role=staff' } );

		expect( cell.textContent ).toBe( 'org=Acme,Inc; role=staff' );
	} );

	it( 'adds a space where none follows the separator', async () => {
		const cell = await renderCell( 'ip_range', { np_institution_ip_range: '192.0.2.0/24,198.51.100.10-198.51.100.40' } );

		expect( cell.textContent ).toBe( '192.0.2.0/24, 198.51.100.10-198.51.100.40' );
	} );
} );

describe( 'Institutions list — no access rules', () => {
	it( 'marks an institution with no access rules, and only that one', async () => {
		mockApiFetch.mockResolvedValue( [] );
		render( <Institutions /> );
		await waitFor( () => expect( mockDataViewsProps.current ).not.toBeNull() );
		const title = mockDataViewsProps.current.fields.find( ( { id } ) => id === 'title' );
		const meta = { np_institution_email_domain: '', np_institution_ip_range: '', np_institution_reader_data: '' };
		const renderTitle = rules => render( title.render( { item: { id: 1, title: { raw: 'City Library' }, meta: { ...meta, ...rules } } } ) );

		renderTitle( { np_institution_email_domain: 'library.org' } );
		expect( screen.queryByText( 'No access rules' ) ).not.toBeInTheDocument();

		renderTitle( {} );
		expect( screen.getByText( 'No access rules' ) ).toBeInTheDocument();
	} );
} );

describe( 'Institutions list — readers', () => {
	const institution = ( readers, ipRange = '' ) => ( {
		id: 7,
		title: { raw: 'City Library' },
		meta: { np_institution_email_domain: 'library.org', np_institution_ip_range: ipRange },
		readers,
	} );
	const IP_NOTE = 'Readers who get access through the IP ranges are not counted here. Usage shows their pageviews.';

	beforeEach( () => {
		window.newspackAudience = { readers_url: 'https://example.test/wp-admin/admin.php?page=readers' };
	} );

	afterEach( () => {
		delete window.newspackAudience;
		jest.useRealTimers();
	} );

	const renderReaders = async ( readers, ipRange ) => {
		mockApiFetch.mockResolvedValue( [] );
		render( <Institutions /> );
		await waitFor( () => expect( mockDataViewsProps.current ).not.toBeNull() );
		const field = mockDataViewsProps.current.fields.find( ( { id } ) => id === 'readers' );
		return render( field.render( { item: institution( readers, ipRange ) } ) ).container;
	};

	it( 'links the count to the Readers list, filtered to the institution', async () => {
		await renderReaders( { count: 1200, counted_at: 1798545600, is_refreshing: false } );

		expect( screen.getByRole( 'link', { name: '1,200 readers matching City Library' } ) ).toHaveAttribute(
			'href',
			'https://example.test/wp-admin/admin.php?page=readers#/?institution=7'
		);
	} );

	it.each( [
		[ 'no link for an institution that covers no reader', { count: 0, counted_at: 1798545600, is_refreshing: false }, '0 readers' ],
		[ 'no count for an institution without an email domain or reader data rule', null, '—' ],
		[ 'a placeholder until the first count is in', { count: null, counted_at: null, is_refreshing: true }, 'Counting…' ],
	] )( 'shows %s', async ( _, readers, text ) => {
		const cell = await renderReaders( readers );

		expect( cell.textContent ).toBe( text );
		expect( cell.querySelector( 'a' ) ).toBeNull();
	} );

	it( 'shows the count as a minimum when the institution also has IP ranges, whose readers are not counted', async () => {
		const cell = await renderReaders( { count: 1200, counted_at: 1798545600, is_refreshing: true }, '203.0.113.0/24' );

		expect( cell.textContent ).toBe( `≥ 1,200 readers${ IP_NOTE }Updating…` );
		// The symbol is spelled out for screen readers, and the link is kept.
		expect( screen.getByRole( 'link', { name: 'At least 1,200 readers matching City Library' } ) ).toHaveAttribute(
			'href',
			'https://example.test/wp-admin/admin.php?page=readers#/?institution=7'
		);
	} );

	it( 'shows a count of zero without the minimum sign, and still says IP ranges are not counted', async () => {
		const cell = await renderReaders( { count: 0, counted_at: 1798545600, is_refreshing: false }, '203.0.113.0/24' );

		expect( cell.textContent ).toBe( `0 readers${ IP_NOTE }` );
	} );

	it( 'says the counts are not live and when they were taken, and asks again while one is being refreshed', async () => {
		jest.useFakeTimers();
		const counted = { count: 3, counted_at: 1798545600, is_refreshing: false };
		mockApiFetch.mockReset();
		mockApiFetch
			.mockResolvedValueOnce( [ institution( { ...counted, is_refreshing: true } ) ] )
			.mockResolvedValueOnce( [ institution( { ...counted, count: 4 } ) ] );

		render( <Institutions /> );
		await act( async () => {} );
		expect( screen.getByText( /Reader counts are not live/ ) ).toHaveTextContent( /Last updated: .*2026/ );
		expect( mockApiFetch ).toHaveBeenCalledTimes( 1 );

		await act( async () => {
			jest.advanceTimersByTime( 5000 );
		} );
		expect( mockApiFetch ).toHaveBeenCalledTimes( 2 );

		// The refresh is over, so the list stops asking.
		await act( async () => {
			jest.advanceTimersByTime( 60000 );
		} );
		expect( mockApiFetch ).toHaveBeenCalledTimes( 2 );
	} );
} );

describe( 'Institutions list — usage', () => {
	const NOW = Date.UTC( 2027, 0, 31 );
	const DAY = 86400;
	const usage = ( pageviews, startedDaysAgo ) => ( {
		pageviews,
		updated_at: NOW / 1000,
		started_at: NOW / 1000 - startedDaysAgo * DAY,
	} );
	const institution = ( id, ipUsage ) => ( { id, title: { raw: 'City Library' }, meta: {}, readers: null, ip_usage: ipUsage } );

	beforeEach( () => {
		jest.spyOn( Date, 'now' ).mockReturnValue( NOW );
		window.newspackAudience = { institution_usage_url: 'https://example.test/usage.csv' };
		mockSetHeaderData.mockClear();
	} );

	afterEach( () => {
		jest.restoreAllMocks();
		delete window.newspackAudience;
	} );

	const renderList = async institutions => {
		mockApiFetch.mockReset();
		mockApiFetch.mockResolvedValue( institutions );
		render( <Institutions /> );
		await screen.findByText( 'DataViews' );
	};
	const headerLinks = () => mockSetHeaderData.mock.lastCall[ 0 ].actions.map( ( { href } ) => href );

	it( 'shows pageviews for an institution with IP ranges, and a dash for one without', async () => {
		await renderList( [ institution( 1, usage( 1200, 90 ) ), institution( 2, null ) ] );
		const { render: renderUsage } = mockDataViewsProps.current.fields.find( ( { id } ) => id === 'usage' );

		expect( render( renderUsage( { item: institution( 1, usage( 1200, 90 ) ) } ) ).container.textContent ).toBe( '1,200 pageviews' );
		expect( render( renderUsage( { item: institution( 2, null ) } ) ).container.textContent ).toBe( '—' );
	} );

	it( 'says when the numbers were updated, and when counting started until it covers the 30 days', async () => {
		await renderList( [ institution( 1, usage( 0, 3 ) ) ] );
		expect( screen.getByText( /Usage is the number of pageviews/ ) ).toHaveTextContent(
			'Last updated: 2027-01-31T00:00:00.000Z. Counting started on 2027-01-28.'
		);
	} );

	it( 'leaves the start out once counting covers the 30 days', async () => {
		await renderList( [ institution( 1, usage( 0, 31 ) ) ] );
		expect( screen.getByText( /Usage is the number of pageviews/ ) ).not.toHaveTextContent( 'Counting started' );
	} );

	it( 'offers the CSV only when an institution has usage to report', async () => {
		await renderList( [ institution( 1, usage( 5, 90 ) ) ] );
		expect( headerLinks() ).toContain( 'https://example.test/usage.csv' );

		await renderList( [ institution( 1, null ) ] );
		expect( headerLinks() ).not.toContain( 'https://example.test/usage.csv' );
	} );
} );
