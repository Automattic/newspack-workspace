// @jest-environment jsdom

/**
 * External dependencies
 */
import { render, screen, waitFor, fireEvent } from '@testing-library/react';

const mockApiFetch = jest.fn();
const mockAddNotice = jest.fn();
const mockDataViewsProps = { current: null };
const mockCopied = [];

jest.mock( '@wordpress/api-fetch', () => ( { __esModule: true, default: ( ...args ) => mockApiFetch( ...args ) } ) );

// One object for the life of the suite: the fetch callback closes over these,
// and a fresh object per render would re-run the fetch effect on every render.
jest.mock( '@wordpress/data', () => {
	const dispatch = { addNotice: ( ...args ) => mockAddNotice( ...args ), removeNotice: jest.fn() };
	return { useDispatch: () => dispatch };
} );

jest.mock( '@wordpress/components', () => {
	const React = require( 'react' );
	return {
		Spinner: () => 'Loading',
		Button: React.forwardRef( ( { children, onClick, 'aria-label': ariaLabel }, ref ) =>
			React.createElement( 'button', { type: 'button', onClick, ref, 'aria-label': ariaLabel }, children )
		),
		TextControl: ( { label, value, readOnly } ) =>
			React.createElement( 'label', null, label, React.createElement( 'input', { type: 'text', value, readOnly, onChange: () => {} } ) ),
	};
} );

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

// The real hook needs a clipboard; this records what a click would copy.
jest.mock( '@wordpress/compose', () => ( {
	useCopyToClipboard: ( text, onSuccess ) => node => {
		if ( node ) {
			node.onclick = () => {
				mockCopied.push( text );
				onSuccess();
			};
		}
	},
} ) );

// A passthrough: the real package does not load in this jsdom env.
jest.mock( '@wordpress/ui', () => {
	const React = require( 'react' );
	return { Stack: ( { children } ) => React.createElement( 'div', null, children ) };
} );

// Captured rather than rendered: the real DataViews cannot load in this jsdom env.
jest.mock( '../../../../../packages/components/src', () => {
	const React = require( 'react' );
	return {
		DataViews: props => {
			mockDataViewsProps.current = props;
			const rows = ( props.data || [] ).map( item =>
				React.createElement(
					'tr',
					{ key: item.id },
					props.fields.map( field =>
						React.createElement( 'td', { key: field.id }, field.render ? field.render( { item } ) : String( field.getValue( { item } ) ) )
					)
				)
			);
			return React.createElement( 'div', null, React.createElement( 'table', null, React.createElement( 'tbody', null, rows ) ), props.empty );
		},
		StatusBadge: ( { children } ) => React.createElement( 'span', null, children ),
		Drawer: {
			Root: ( { isOpen, children } ) => ( isOpen ? React.createElement( 'div', { role: 'dialog' }, children ) : null ),
			Header: ( { children } ) => React.createElement( 'div', null, children ),
			Title: ( { children } ) => React.createElement( 'h2', null, children ),
			CloseIcon: () => null,
			Content: ( { children } ) => React.createElement( 'div', null, children ),
		},
	};
} );

jest.mock( '../../../../../packages/components/src/wizard/store', () => ( {
	WIZARD_STORE_NAMESPACE: 'newspack/wizards',
} ) );

jest.mock( './webhook-details', () => ( { WebhookDetails: ( { entry } ) => `Details of ${ entry.id }` } ) );

import { Webhooks } from './webhooks';

const endpoints = [
	{ endpoint: 'contact-updated', url: 'https://example.test/wp-json/newspack/v1/integrations/sample/webhooks/contact-updated' },
	{ endpoint: 'ping', url: 'https://example.test/wp-json/newspack/v1/integrations/sample/webhooks/ping' },
];

const storedItem = {
	id: 57,
	endpoint: 'contact-updated',
	method: 'POST',
	status: 'success',
	http_status: 200,
	action: 'store',
	email: 'reader@example.test',
	user_id: 12,
	reader_created: 0,
	readers_count: 0,
	readers_unknown: 0,
	fields: [ 'level' ],
	error_code: '',
	error_message: '',
	repeat_count: 0,
	duration_ms: 12,
	created_at: '2026-12-01 10:00:00',
	updated_at: '2026-12-01 10:00:30',
};

const renderLoaded = async ( response = { items: [ storedItem ], total: 1, retention_days: { success: 30, failed: 90 } } ) => {
	mockApiFetch.mockResolvedValue( response );
	render( <Webhooks integrationId="sample" endpoints={ endpoints } /> );
	await waitFor( () => expect( mockDataViewsProps.current ).not.toBeNull() );
};

const lastPath = () => mockApiFetch.mock.calls[ mockApiFetch.mock.calls.length - 1 ][ 0 ].path;

describe( 'Webhooks', () => {
	beforeEach( () => {
		mockApiFetch.mockReset();
		mockAddNotice.mockClear();
		mockDataViewsProps.current = null;
		mockCopied.length = 0;
	} );

	it( 'lists each endpoint URL with a copy button', async () => {
		await renderLoaded();

		endpoints.forEach( ( { url } ) => expect( screen.getByDisplayValue( url ) ).toBeTruthy() );
		expect( screen.getByDisplayValue( endpoints[ 0 ].url ).readOnly ).toBe( true );
		// Each button is named for the endpoint it copies, so two of them can be told apart.
		expect( screen.getByRole( 'button', { name: 'Copy the URL of contact-updated' } ).textContent ).toBe( 'Copy' );
		const pingButton = screen.getByRole( 'button', { name: 'Copy the URL of ping' } );

		fireEvent.click( pingButton );

		expect( mockCopied ).toEqual( [ endpoints[ 1 ].url ] );
		expect( pingButton.textContent ).toBe( 'Copied' );
	} );

	it( 'requests the log with the view filters and renders rows', async () => {
		await renderLoaded();

		expect( lastPath() ).toContain( '/settings/sample/webhook-log?' );
		expect( lastPath() ).toContain( 'per_page=25' );
		expect( lastPath() ).toContain( 'order=DESC' );
		expect( screen.getByText( 'Stored · reader@example.test' ) ).toBeTruthy();
		expect( screen.getByText( 'Success' ) ).toBeTruthy();
		expect( screen.getByText( '200' ) ).toBeTruthy();
		expect( mockDataViewsProps.current.view.fields ).toEqual( [ 'updated_at', 'endpoint', 'status', 'result', 'http_status' ] );
		expect( mockDataViewsProps.current.paginationInfo ).toEqual( { totalItems: 1, totalPages: 1 } );

		const { act } = require( '@testing-library/react' );
		await act( async () => {
			mockDataViewsProps.current.onChangeView( {
				...mockDataViewsProps.current.view,
				search: 'reader@',
				filters: [
					{ field: 'status', operator: 'is', value: 'failed' },
					{ field: 'endpoint', operator: 'is', value: 'ping' },
				],
			} );
		} );

		await waitFor( () => expect( lastPath() ).toContain( 'status=failed' ) );
		expect( lastPath() ).toContain( 'endpoint=ping' );
		expect( lastPath() ).toContain( 'search=reader%40' );
	} );

	it( 'offers the declared endpoints and every status as filters', async () => {
		await renderLoaded();

		const byId = id => mockDataViewsProps.current.fields.find( field => field.id === id );
		expect( byId( 'endpoint' ).elements ).toEqual( [
			{ value: 'contact-updated', label: 'contact-updated' },
			{ value: 'ping', label: 'ping' },
		] );
		expect( byId( 'status' ).elements.map( element => element.value ) ).toEqual( [ 'success', 'queued', 'ignored', 'rejected', 'failed' ] );
	} );

	it( 'reports a failed load instead of an empty table', async () => {
		mockApiFetch.mockRejectedValue( new Error( 'nope' ) );
		render( <Webhooks integrationId="sample" endpoints={ endpoints } /> );
		await waitFor( () => expect( mockDataViewsProps.current ).not.toBeNull() );

		expect( screen.getByText( 'The webhook requests did not load.' ) ).toBeTruthy();
		expect( screen.queryByText( 'No requests received yet.' ) ).toBeNull();
		expect( mockAddNotice ).toHaveBeenCalledWith( expect.objectContaining( { type: 'error' } ) );
	} );

	it( 'says so when no request has arrived', async () => {
		await renderLoaded( { items: [], total: 0 } );

		expect( screen.getByText( 'No requests received yet.' ) ).toBeTruthy();
	} );

	it( 'opens the details drawer for a row', async () => {
		await renderLoaded();
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();

		fireEvent.click( screen.getByText( 'Stored · reader@example.test' ) );

		expect( screen.getByRole( 'dialog' ).textContent ).toContain( 'Details of 57' );
	} );
} );
