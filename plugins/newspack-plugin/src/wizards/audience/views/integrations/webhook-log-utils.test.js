/**
 * Internal dependencies
 */
import { buildWebhookLogQuery, getWebhookResultLabel, getWebhookEmptyMessage } from './webhook-log-utils';

const view = ( overrides = {} ) => ( {
	type: 'table',
	page: 2,
	perPage: 50,
	sort: { field: 'updated_at', direction: 'asc' },
	search: '',
	filters: [],
	...overrides,
} );

const item = ( overrides = {} ) => ( {
	id: 1,
	endpoint: 'contact-updated',
	method: 'POST',
	status: 'success',
	http_status: 200,
	action: 'store',
	email: 'reader@example.com',
	user_id: 7,
	reader_created: 0,
	readers_count: 0,
	readers_unknown: 0,
	fields: [ 'level' ],
	error_code: '',
	error_message: '',
	repeat_count: 0,
	duration_ms: 12,
	created_at: '2026-12-01 10:00:00',
	updated_at: '2026-12-01 10:00:00',
	...overrides,
} );

describe( 'buildWebhookLogQuery', () => {
	it( 'maps status, endpoint and search filters into the query', () => {
		expect(
			buildWebhookLogQuery(
				view( {
					search: 'reader@',
					filters: [
						{ field: 'status', operator: 'is', value: 'failed' },
						{ field: 'endpoint', operator: 'is', value: 'ping' },
					],
				} )
			)
		).toEqual( { page: 2, per_page: 50, order: 'ASC', search: 'reader@', status: 'failed', endpoint: 'ping' } );
	} );

	it( 'leaves unset filters out and sorts newest first by default', () => {
		expect( buildWebhookLogQuery( view( { sort: undefined } ) ) ).toEqual( {
			page: 2,
			per_page: 50,
			order: 'DESC',
			search: undefined,
			status: undefined,
			endpoint: undefined,
		} );
	} );
} );

describe( 'getWebhookResultLabel', () => {
	it( 'labels a store row with the reader email', () => {
		expect( getWebhookResultLabel( item() ) ).toBe( 'Stored · reader@example.com' );
	} );

	it( 'labels a created reader', () => {
		expect( getWebhookResultLabel( item( { reader_created: 1 } ) ) ).toBe( 'Created reader · reader@example.com' );
	} );

	it( 'labels a pull, and a pull left for the queue', () => {
		expect( getWebhookResultLabel( item( { action: 'pull' } ) ) ).toBe( 'Pulled · reader@example.com' );
		expect( getWebhookResultLabel( item( { action: 'pull', status: 'queued', error_code: 'timeout' } ) ) ).toBe(
			'Pull queued · reader@example.com'
		);
	} );

	it( 'labels a batch row with the queued count', () => {
		const batch = { action: 'queue_pull', status: 'queued', email: '', user_id: 0 };
		expect( getWebhookResultLabel( item( { ...batch, readers_count: 3 } ) ) ).toBe( '3 readers queued' );
		expect( getWebhookResultLabel( item( { ...batch, readers_count: 3, readers_unknown: 1 } ) ) ).toBe( '3 readers queued, 1 unknown' );
		expect( getWebhookResultLabel( item( { ...batch, readers_count: 1 } ) ) ).toBe( '1 reader queued' );
	} );

	it( 'labels a rejected row with its repeat count', () => {
		const rejected = { status: 'rejected', action: '', email: '', error_code: 'bad_signature' };
		expect( getWebhookResultLabel( item( { ...rejected, repeat_count: 3 } ) ) ).toBe( 'Rejected ×4' );
		expect( getWebhookResultLabel( item( rejected ) ) ).toBe( 'Rejected' );
	} );

	it( 'names the reason when nothing was done', () => {
		expect( getWebhookResultLabel( item( { status: 'ignored', email: '', error_code: 'reader_not_found' } ) ) ).toBe(
			'Not stored · reader_not_found'
		);
		expect( getWebhookResultLabel( item( { status: 'failed', action: 'pull', error_code: 'invalid_pull_payload' } ) ) ).toBe(
			'Not pulled · reader@example.com'
		);
		expect( getWebhookResultLabel( item( { status: 'ignored', action: '', email: '', error_code: 'ping' } ) ) ).toBe( 'ping' );
		expect( getWebhookResultLabel( item( { status: 'failed', action: '', email: '', error_code: '' } ) ) ).toBe( '—' );
	} );
} );

describe( 'getWebhookEmptyMessage', () => {
	it( 'says the log is empty, filtered to nothing, or has no such reader', () => {
		expect( getWebhookEmptyMessage( view() ) ).toBe( 'No requests received yet.' );
		expect( getWebhookEmptyMessage( view( { filters: [ { field: 'status', operator: 'is', value: 'failed' } ] } ) ) ).toBe(
			'No requests match these filters.'
		);
		expect( getWebhookEmptyMessage( view( { search: 'read' } ) ) ).toBe( 'No address in the log starts with “read”.' );
		expect( getWebhookEmptyMessage( view( { search: 'reader@example.com' } ), { success: 30, failed: 90 } ) ).toBe(
			'No requests recorded for this reader. Requests are kept for 30 days, and for 90 days when they were rejected or failed.'
		);
	} );
} );
