// @jest-environment jsdom

/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';

const mockSetHeaderData = jest.fn();

jest.mock( '@wordpress/data', () => {
	const dispatch = { setHeaderData: ( ...args ) => mockSetHeaderData( ...args ) };
	return { useDispatch: () => dispatch };
} );

jest.mock( '../../../../../packages/components/src/wizard/store', () => ( {
	WIZARD_STORE_NAMESPACE: 'newspack/wizards',
} ) );

jest.mock( '../../../../../packages/components/src/proxied-imports/router', () => ( {
	Redirect: ( { to } ) => `Redirect to ${ to }`,
} ) );

// The breadcrumb reads the real settings rule from the settings field module,
// whose controls never render here.
jest.mock( '@wordpress/components', () => ( {} ) );
jest.mock( '../../../../../packages/components/src', () => ( {} ) );

jest.mock( './sync-activity', () => ( { SyncActivity: ( { integrationId } ) => `Sync activity of ${ integrationId }` } ) );
jest.mock( './scheduled-actions', () => ( { ScheduledActions: ( { integrationId } ) => `Scheduled actions of ${ integrationId }` } ) );
jest.mock( './webhooks', () => ( {
	Webhooks: ( { integrationId, endpoints } ) => `Webhooks of ${ integrationId }: ${ endpoints.map( ( { endpoint } ) => endpoint ).join( ', ' ) }`,
} ) );

import { LogsView, getLogsTabs } from './logs-view';

const integrations = { sample: { name: 'Sample', settings: [ { key: 'api_key', type: 'text' } ] } };
const matchFor = tab => ( { params: { integrationId: 'sample', tab } } );
const withWebhooks = {
	sample: {
		...integrations.sample,
		webhooks: [ { endpoint: 'contact-updated', url: 'https://example.test/wp-json/newspack/v1/integrations/sample/webhooks/contact-updated' } ],
	},
};

describe( 'LogsView', () => {
	beforeEach( () => {
		mockSetHeaderData.mockClear();
	} );

	it( 'opens on the sync activity', () => {
		render( <LogsView integrations={ integrations } match={ matchFor() } /> );

		expect( screen.getByText( 'Sync activity of sample' ) ).toBeTruthy();
		expect( screen.queryByText( 'Scheduled actions of sample' ) ).toBeNull();
	} );

	it( 'shows the scheduled actions on their route', () => {
		render( <LogsView integrations={ integrations } match={ matchFor( 'scheduled-actions' ) } /> );

		expect( screen.getByText( 'Scheduled actions of sample' ) ).toBeTruthy();
		expect( screen.queryByText( 'Sync activity of sample' ) ).toBeNull();
	} );

	it( 'renders the Webhooks view when its tab is selected', () => {
		render( <LogsView integrations={ withWebhooks } match={ matchFor( 'webhooks' ) } /> );

		expect( screen.getByText( 'Webhooks of sample: contact-updated' ) ).toBeTruthy();
		expect( screen.queryByText( 'Sync activity of sample' ) ).toBeNull();
	} );

	// An integration with no endpoint has no such tab, so its route leads back.
	it( 'sends the Webhooks route back to Logs for an integration without endpoints', () => {
		render( <LogsView integrations={ integrations } match={ matchFor( 'webhooks' ) } /> );

		expect( screen.getByText( 'Redirect to /settings/sample/logs' ) ).toBeTruthy();
	} );

	it( 'sends an unknown tab back to the Logs route', () => {
		render( <LogsView integrations={ integrations } match={ matchFor( 'nope' ) } /> );

		expect( screen.getByText( 'Redirect to /settings/sample/logs' ) ).toBeTruthy();
	} );

	it( 'keeps the Logs breadcrumb under the integration', () => {
		render( <LogsView integrations={ integrations } match={ matchFor() } /> );

		expect( mockSetHeaderData ).toHaveBeenCalledWith(
			expect.objectContaining( { sectionName: [ { label: 'Sample', url: '#/settings/sample' }, { label: 'Logs' } ] } )
		);
	} );

	// Its settings page would be empty, so the name leads nowhere.
	it( 'leaves the integration unlinked when it has no setting to show', () => {
		const withoutSettings = { sample: { name: 'Sample', settings: [ { key: 'token', type: 'hidden' } ] } };
		render( <LogsView integrations={ withoutSettings } match={ matchFor() } /> );

		expect( mockSetHeaderData ).toHaveBeenCalledWith( expect.objectContaining( { sectionName: [ { label: 'Sample' }, { label: 'Logs' } ] } ) );
	} );

	// Webhook endpoints are listed on the settings page, so it is not empty.
	it( 'links the integration when its settings page only lists webhook endpoints', () => {
		const onlyWebhooks = { sample: { ...withWebhooks.sample, settings: [ { key: 'token', type: 'hidden' } ] } };
		render( <LogsView integrations={ onlyWebhooks } match={ matchFor() } /> );

		expect( mockSetHeaderData ).toHaveBeenCalledWith(
			expect.objectContaining( { sectionName: [ { label: 'Sample', url: '#/settings/sample' }, { label: 'Logs' } ] } )
		);
	} );

	it( 'renders nothing for an integration it does not know', () => {
		const { container } = render( <LogsView integrations={ {} } match={ matchFor() } /> );

		expect( container.innerHTML ).toBe( '' );
	} );
} );

describe( 'getLogsTabs', () => {
	it( 'shows the Webhooks tab only for an integration with registered endpoints', () => {
		const labels = tabs => tabs.map( ( { label } ) => label );

		expect( labels( getLogsTabs( { integrationId: 'sample' }, withWebhooks ) ) ).toEqual( [ 'Sync Activity', 'Webhooks', 'Scheduled Actions' ] );
		expect( getLogsTabs( { integrationId: 'sample' }, withWebhooks )[ 1 ] ).toEqual( {
			label: 'Webhooks',
			path: '/settings/sample/logs/webhooks',
			exact: true,
		} );
		expect( labels( getLogsTabs( { integrationId: 'sample' }, integrations ) ) ).toEqual( [ 'Sync Activity', 'Scheduled Actions' ] );
		expect( labels( getLogsTabs( { integrationId: 'sample' }, { sample: { ...integrations.sample, webhooks: [] } } ) ) ).toEqual( [
			'Sync Activity',
			'Scheduled Actions',
		] );
	} );

	it( 'routes each tab under the integration, sync activity first', () => {
		expect( getLogsTabs( { integrationId: 'sample' } ) ).toEqual( [
			{ label: 'Sync Activity', path: '/settings/sample/logs', exact: true },
			{ label: 'Scheduled Actions', path: '/settings/sample/logs/scheduled-actions', exact: true },
		] );
	} );
} );
