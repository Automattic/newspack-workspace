// @jest-environment jsdom

/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';

jest.mock( '@wordpress/ui', () => {
	const React = require( 'react' );
	return {
		Stack: ( { children } ) => React.createElement( 'div', null, children ),
		Badge: ( { children } ) => React.createElement( 'span', null, children ),
	};
} );

import { WebhookDetails } from './webhook-details';

const entry = {
	id: 5,
	endpoint: 'contact-updated',
	method: 'POST',
	status: 'failed',
	http_status: 500,
	action: 'store',
	email: 'reader@example.com',
	user_id: 7,
	reader_created: 0,
	readers_count: 0,
	readers_unknown: 0,
	fields: [ 'level', 'plan' ],
	error_code: 'reader_data_write_failed',
	error_message: 'Failed storing 1 of 2 reader data item(s).',
	repeat_count: 0,
	duration_ms: 48,
	created_at: '2026-12-01 10:00:00',
	updated_at: '2026-12-01 10:00:00',
};

describe( 'WebhookDetails', () => {
	it( 'shows field keys, response code, duration and the error message', () => {
		render( <WebhookDetails entry={ entry } /> );

		expect( screen.getByText( 'level' ) ).toBeTruthy();
		expect( screen.getByText( 'plan' ) ).toBeTruthy();
		expect( screen.getByText( '500' ) ).toBeTruthy();
		expect( screen.getByText( '48 ms' ) ).toBeTruthy();
		expect( screen.getByText( 'reader_data_write_failed' ) ).toBeTruthy();
		expect( screen.getByText( 'Failed storing 1 of 2 reader data item(s).' ) ).toBeTruthy();
		expect( screen.getByText( 'contact-updated' ) ).toBeTruthy();
		expect( screen.getByText( 'Failed' ) ).toBeTruthy();
	} );

	it( 'does not render a payload section', () => {
		const { container } = render( <WebhookDetails entry={ entry } /> );

		expect( screen.queryByText( /payload/i ) ).toBeNull();
		expect( container.querySelector( 'pre' ) ).toBeNull();
		expect( screen.getByText( 'Field values are not kept in the log.' ) ).toBeTruthy();
	} );

	it( 'says how many identical requests a rejected row stands for', () => {
		render(
			<WebhookDetails
				entry={ { ...entry, status: 'rejected', http_status: 401, action: '', email: '', fields: [], repeat_count: 3, error_message: '' } }
			/>
		);

		expect( screen.getByText( 'Received 4 times' ) ).toBeTruthy();
		expect( screen.queryByText( 'Fields changed' ) ).toBeNull();
	} );

	it( 'shows the counts of a batch', () => {
		render(
			<WebhookDetails
				entry={ {
					...entry,
					status: 'queued',
					http_status: 200,
					action: 'queue_pull',
					email: '',
					fields: [],
					readers_count: 3,
					readers_unknown: 1,
					error_code: '',
					error_message: '',
				} }
			/>
		);

		expect( screen.getByText( 'Readers queued' ).nextSibling.textContent ).toBe( '3' );
		expect( screen.getByText( 'Not matched' ).nextSibling.textContent ).toBe( '1' );
	} );

	it( 'says when a store changed nothing', () => {
		render( <WebhookDetails entry={ { ...entry, status: 'success', http_status: 200, fields: [], error_code: '', error_message: '' } } /> );

		expect( screen.getByText( 'No stored value changed.' ) ).toBeTruthy();
	} );
} );
