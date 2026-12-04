// @jest-environment jsdom

/**
 * External dependencies
 */
import { render, screen, fireEvent } from '@testing-library/react';

const mockCopied = [];

jest.mock( '@wordpress/components', () => {
	const React = require( 'react' );
	return {
		Button: React.forwardRef( ( { children, onClick, href, 'aria-label': ariaLabel }, ref ) =>
			href
				? React.createElement( 'a', { href, ref }, children )
				: React.createElement( 'button', { type: 'button', onClick, ref, 'aria-label': ariaLabel }, children )
		),
		TextControl: ( { label, value, readOnly, hideLabelFromVision } ) =>
			React.createElement(
				'label',
				null,
				hideLabelFromVision ? React.createElement( 'span', { className: 'screen-reader-text' }, label ) : label,
				React.createElement( 'input', { type: 'text', value, readOnly, onChange: () => {} } )
			),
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

jest.mock( '@wordpress/ui', () => {
	const React = require( 'react' );
	return {
		Stack: ( { children } ) => React.createElement( 'div', null, children ),
		Badge: ( { children } ) => React.createElement( 'span', null, children ),
	};
} );

import { WebhookEndpoints } from './webhook-endpoints';

const endpoints = [
	{
		endpoint: 'contact-updated',
		url: 'https://example.test/wp-json/newspack/v1/integrations/sample/webhooks/contact-updated',
		methods: [ 'POST' ],
		description: 'Sent when a contact changes.',
		example: '{\n    "event": "updated"\n}',
	},
	{
		endpoint: 'ping',
		url: 'https://example.test/wp-json/newspack/v1/integrations/sample/webhooks/ping',
		methods: [ 'GET', 'POST' ],
		description: '',
		example: '',
	},
];

describe( 'WebhookEndpoints', () => {
	beforeEach( () => {
		mockCopied.length = 0;
	} );

	it( 'lists each endpoint with its URL, methods and a copy button', () => {
		render( <WebhookEndpoints integrationId="sample" endpoints={ endpoints } /> );

		expect( screen.getByRole( 'heading', { name: 'contact-updated' } ) ).toBeTruthy();
		expect( screen.getByRole( 'heading', { name: 'ping' } ) ).toBeTruthy();
		endpoints.forEach( ( { url } ) => expect( screen.getByDisplayValue( url ).readOnly ).toBe( true ) );
		expect( screen.getByText( 'POST' ) ).toBeTruthy();
		expect( screen.getByText( 'GET, POST' ) ).toBeTruthy();
		// Each button is named for the endpoint it copies, so two of them can be told apart.
		expect( screen.getByRole( 'button', { name: 'Copy the URL of contact-updated' } ).textContent ).toBe( 'Copy' );
		const pingButton = screen.getByRole( 'button', { name: 'Copy the URL of ping' } );

		fireEvent.click( pingButton );

		expect( mockCopied ).toEqual( [ endpoints[ 1 ].url ] );
		expect( pingButton.textContent ).toBe( 'Copied' );
	} );

	it( 'documents an endpoint with its description and example payload', () => {
		const { container } = render( <WebhookEndpoints integrationId="sample" endpoints={ endpoints } /> );

		expect( screen.getByText( 'Sent when a contact changes.' ) ).toBeTruthy();
		const examples = container.querySelectorAll( 'pre' );
		expect( examples ).toHaveLength( 1 );
		expect( examples[ 0 ].textContent ).toBe( '{\n    "event": "updated"\n}' );
		expect( screen.getAllByText( 'Example payload' ) ).toHaveLength( 1 );
	} );

	it( 'links to the requests the endpoints received', () => {
		render( <WebhookEndpoints integrationId="sample" endpoints={ endpoints } /> );

		expect( screen.getByRole( 'link', { name: 'View received requests' } ).getAttribute( 'href' ) ).toBe( '#/settings/sample/logs/webhooks' );
	} );

	it( 'renders nothing without endpoints', () => {
		const { container } = render( <WebhookEndpoints integrationId="sample" endpoints={ [] } /> );

		expect( container.innerHTML ).toBe( '' );
	} );
} );
