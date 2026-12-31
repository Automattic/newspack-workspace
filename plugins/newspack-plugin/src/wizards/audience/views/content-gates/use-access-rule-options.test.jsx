/**
 * The wizard's reader of fetched rule options: what it shows before the server answers,
 * and how a failed request is announced.
 *
 * The gates landing page renders a `ContentGateSettings` per gate and each one calls this
 * hook, so a site with six gates has six readers of one request. The wizard store appends
 * notices unconditionally and `WizardSnackbar` announces `error` assertively, so a failure
 * must be announced once per request, not once per reader.
 */

/**
 * External dependencies
 */
import { act, render, waitFor } from '@testing-library/react';

// mock-prefixed so Jest's hoisted jest.mock factories may close over them.
const mockAddNotice = jest.fn();
const mockNamed = new Map();
let mockRequest;

// The hook imports the wizard store's namespace, and that module registers the store at
// import time – so the mock has to satisfy registration as well as the hook's own use.
jest.mock( '@wordpress/data', () => ( {
	useDispatch: () => ( { addNotice: ( ...args ) => mockAddNotice( ...args ) } ),
	createReduxStore: ( name, config ) => ( { name, ...config } ),
	register: () => {},
} ) );

// The source hands every reader of a value the same request, which is what makes one
// rejection reach N readers, so the mock reproduces that rather than fetching per call.
jest.mock( '../../../../content-gate/access-rule-option-sources', () => ( {
	OPTIONS_PER_PAGE: 20,
	nameAccessRuleValues: () => mockRequest,
	getNamedAccessRuleOption: ( slug, value ) => mockNamed.get( String( value ) ),
	onAccessRuleOptionsInvalidated: () => () => {},
} ) );

// Only its value normaliser is used here, and the component beside it pulls in
// `@wordpress/components`, which the `@wordpress/data` mock above cannot serve.
jest.mock( '../../../../content-gate/components/one-time-purchase-rule-control', () => ( {
	normalizeOneTimePurchaseValue: value => value,
} ) );

const { useAccessRuleOptionLists } = require( './use-access-rule-options' );

const gateNaming = institutionIds => [ { custom_access: { access_rules: [ [ { slug: 'institution', value: institutionIds } ] ] } } ];

const failingRequest = () => {
	const request = Promise.reject( new Error( 'network' ) );
	request.catch( () => {} ); // Keep the shared rejection from tripping the unhandled-rejection guard.
	return request;
};

let lists;
function Reader( { institutionIds = [ 1 ] } ) {
	lists = useAccessRuleOptionLists( gateNaming( institutionIds ) );
	return null;
}

describe( 'useAccessRuleOptionLists', () => {
	beforeEach( () => {
		mockAddNotice.mockClear();
		mockNamed.clear();
		window.newspackAudienceContentGates = {
			available_access_rules: { institution: { has_remote_options: true }, email_domain: {} },
		};
	} );

	// "Not listed" invites a publisher to remove a value that may still grant access, so a
	// value is never shown that way before the server has said it cannot name it.
	it( 'holds a stand-in for a stored value until the server answers, then its name, or nothing for a value it cannot name', async () => {
		let answer;
		mockRequest = new Promise( resolve => ( answer = resolve ) );
		render( <Reader institutionIds={ [ 1, 2 ] } /> );

		expect( lists.options.institution ).toEqual( [
			// The value as the gate stores it, so an edit made now saves the same IDs.
			{ value: 1, label: 'Loading…' },
			{ value: 2, label: 'Loading…' },
		] );
		expect( lists.fetchedOptions ).toEqual( {} );

		mockNamed.set( '1', { value: 1, label: 'City Library' } );
		mockNamed.set( '2', null );
		answer();

		await waitFor( () => expect( lists.options.institution ).toEqual( [ { value: 1, label: 'City Library' } ] ) );
		expect( lists.fetchedOptions.institution ).toEqual( [ { value: 1, label: 'City Library' } ] );
	} );

	it( 'announces a failed request once however many readers share it, and again when a later one fails', async () => {
		mockRequest = failingRequest();
		const { rerender } = render(
			<>
				<Reader />
				<Reader />
				<Reader />
			</>
		);

		await waitFor( () => expect( mockAddNotice ).toHaveBeenCalled() );
		expect( mockAddNotice ).toHaveBeenCalledTimes( 1 );
		expect( lists.options.institution ).toEqual( [ { value: 1, label: '(name not loaded)' } ] );

		mockNamed.set( '2', { value: 2, label: 'State University' } );
		mockRequest = Promise.resolve();
		rerender( <Reader institutionIds={ [ 2 ] } /> );
		await waitFor( () => expect( lists.fetchedOptions.institution ).toHaveLength( 1 ) );

		mockRequest = failingRequest();
		rerender( <Reader institutionIds={ [ 3 ] } /> );

		await waitFor( () => expect( mockAddNotice ).toHaveBeenCalledTimes( 2 ) );
	} );

	// A gate with no institution rule has nothing to ask, so it cannot say the rule was
	// answered and let the next gate's failure be announced again.
	it( 'keeps a failure announced once when another gate does not use the rule', async () => {
		// Answered in full first, so the failure that follows is news whatever ran before.
		mockNamed.set( '1', { value: 1, label: 'City Library' } );
		mockRequest = Promise.resolve();
		const { rerender } = render( <Reader /> );
		await waitFor( () => expect( lists.fetchedOptions.institution ).toHaveLength( 1 ) );
		mockRequest = failingRequest();
		rerender( <Reader institutionIds={ [ 2 ] } /> );
		await waitFor( () => expect( mockAddNotice ).toHaveBeenCalledTimes( 1 ) );

		rerender(
			<>
				<Reader institutionIds={ [ 2 ] } />
				<Reader institutionIds={ [] } />
				<Reader institutionIds={ [ 3 ] } />
			</>
		);
		await act( async () => {} );

		expect( mockAddNotice ).toHaveBeenCalledTimes( 1 );
	} );
} );
