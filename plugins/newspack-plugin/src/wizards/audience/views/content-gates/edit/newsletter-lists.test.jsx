/**
 * External dependencies
 */
import { render, screen, fireEvent, act, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { dispatch, select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { PREMIUM_NEWSLETTERS_WIZARD_SLUG } from '../../../../newsletters/views/premium-newsletters/consts';
import { WIZARD_STORE_NAMESPACE } from '../../../../../../packages/components/src/wizard/store';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

// The editor's modules read this global as they load.
window.newspackAudienceContentGates = {
	presave_checks_enabled: false,
	default_gate_status: 'publish',
	available_access_rules: {},
	available_content_rules: {
		newsletters: { name: 'Lists', default: [], endpoint: 'newspack-newsletters/v1/lists', include_only: true },
	},
	edit_gate_layout_url: 'https://example.test/wp-admin/post.php',
};
const Edit = require( './index' ).default;

jest.mock( './registration', () => () => null );
// A new gate has no access rule yet, and Save needs one.
jest.mock( './custom-access', () => ( { customAccess, onChange } ) => (
	<button onClick={ () => onChange( { ...customAccess, active: true, access_rules: [ [ { slug: 'email_domain', value: 'example.test' } ] ] } ) }>
		Set an access rule
	</button>
) );

const LISTS = [
	{ id: 'list-a', db_id: 11, name: 'List A' },
	{ id: 'list-b', db_id: 12, name: 'List B' },
];
const ALL_LISTS = [ { slug: 'newsletters', value: [] } ];
const ONE_LIST = [ { slug: 'newsletters', value: [ '11' ] } ];

const GATE = {
	id: 9,
	title: 'Stored title',
	priority: 0,
	status: 'publish',
	content_rules_match: 'all',
	archive_rules: [],
	auto_signup: 'default',
	hide_lists: false,
	registration: { active: false, metering: { enabled: false, count: 1, period: 'month' }, access_rules: [] },
	custom_access: {
		active: true,
		metering: { enabled: false, count: 1, period: 'month' },
		access_rules: [ [ { slug: 'email_domain', value: 'example.test' } ] ],
	},
};

const saveAction = () =>
	select( WIZARD_STORE_NAMESPACE )
		.getHeaderData()
		.actions.find( action => action.label === 'Save' );
const savedRules = async () => {
	await act( async () => saveAction().action() );
	return apiFetch.mock.calls.map( ( [ request ] ) => request ).find( request => request.method === 'POST' ).data.gate.content_rules;
};

const renderGate = async ( params, contentRules ) => {
	const data = { gates: contentRules ? [ { ...GATE, content_rules: contentRules } ] : [], config: {} };
	apiFetch.mockReset();
	apiFetch.mockImplementation( ( { method = 'GET', path, data: body } ) => {
		if ( method === 'POST' ) {
			return Promise.resolve( body.gate );
		}
		return Promise.resolve( path.includes( '/lists' ) ? LISTS : data );
	} );
	dispatch( WIZARD_STORE_NAMESPACE ).setAPIDataForWizard( { slug: PREMIUM_NEWSLETTERS_WIZARD_SLUG, data } );
	render(
		<MemoryRouter>
			<Edit match={ { params } } updateGatesData={ () => {} } slug={ PREMIUM_NEWSLETTERS_WIZARD_SLUG } isNewsletter />
		</MemoryRouter>
	);
	await act( async () => {} );
};
const renderStoredGate = contentRules => renderGate( { id: String( GATE.id ) }, contentRules );

const choose = async card => {
	fireEvent.click( screen.getByText( card ) );
	await act( async () => {} );
};
const pickList = async name => {
	// The suggestions open on a real focus, which fireEvent.focus() doesn't give.
	await act( async () => screen.getByRole( 'combobox' ).focus() );
	const option = await waitFor( () => screen.getByRole( 'option', { name: new RegExp( name ) } ) );
	fireEvent.click( option );
	await act( async () => {} );
};
// How the group of list settings is described to a screen reader, which is also what it shows.
const listsHelp = () => screen.queryByRole( 'group', { name: 'Lists', description: 'Choose at least one list.' } );
const clearPicks = async () => {
	screen.getAllByRole( 'button', { name: 'Remove item' } ).forEach( button => fireEvent.click( button ) );
	await act( async () => {} );
};

describe( 'Which lists a premium newsletter gate restricts', () => {
	it( 'can’t save Choose specific lists with no list picked, which would restrict every list', async () => {
		await renderStoredGate( ONE_LIST );

		expect( listsHelp() ).not.toBeInTheDocument();
		// On the page before it has anything to say, so that a screen reader announces the text.
		const status = within( screen.getByRole( 'group', { name: 'Lists' } ) ).getByRole( 'status' );
		expect( status ).toBeEmptyDOMElement();

		await clearPicks();
		expect( saveAction().disabled ).toBe( true );
		expect( listsHelp() ).toBeInTheDocument();
		expect( status ).toHaveTextContent( 'Choose at least one list.' );

		await pickList( 'List B' );
		expect( saveAction().disabled ).toBe( false );
		expect( listsHelp() ).not.toBeInTheDocument();
		expect( await savedRules() ).toEqual( [ { slug: 'newsletters', value: [ '12' ] } ] );
	} );

	it.each( [
		[ 'all lists', ALL_LISTS ],
		[ 'a named list', ONE_LIST ],
	] )( 'says why there is no list to choose on a gate storing %s when the email provider offers none', async ( stored, contentRules ) => {
		const offered = window.newspackAudienceContentGates.available_content_rules;
		const { newsletters } = offered;
		delete offered.newsletters;
		try {
			await renderStoredGate( contentRules );
			fireEvent.click( screen.getByRole( 'heading', { name: 'Choose specific lists' } ) );
			expect( screen.getByText( /Lists aren’t available from the email provider/ ) ).toBeInTheDocument();
			expect( screen.queryByText( 'Choose at least one list.' ) ).not.toBeInTheDocument();
		} finally {
			offered.newsletters = newsletters;
		}
	} );

	it( 'can’t save a new gate on Choose specific lists until a list is picked', async () => {
		await renderGate( { id: 'new', type: 'custom' } );
		fireEvent.change( screen.getByRole( 'textbox', { name: /premium newsletter name/i } ), { target: { value: 'New gate' } } );
		fireEvent.click( screen.getByRole( 'checkbox', { name: /Paid Access/ } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Set an access rule' } ) );
		expect( saveAction().disabled ).toBe( true );

		await pickList( 'List A' );
		expect( saveAction().disabled ).toBe( false );
	} );

	it( 'saves Restrict all lists after every pick is cleared', async () => {
		await renderStoredGate( ONE_LIST );

		await clearPicks();
		await choose( 'Restrict all lists' );

		expect( saveAction().disabled ).toBe( false );
		expect( await savedRules() ).toEqual( ALL_LISTS );
	} );

	describe( 'on a gate stored without its lists rule', () => {
		it( 'keeps the list picked under Choose specific lists', async () => {
			await renderStoredGate( [] );

			await choose( 'Choose specific lists' );
			await pickList( 'List A' );

			expect( saveAction().disabled ).toBe( false );
			expect( await savedRules() ).toEqual( ONE_LIST );
		} );

		it( 'saves Restrict all lists', async () => {
			await renderStoredGate( [] );
			expect( saveAction().disabled ).toBe( true );

			await choose( 'Restrict all lists' );

			expect( await savedRules() ).toEqual( ALL_LISTS );
		} );
	} );
} );
