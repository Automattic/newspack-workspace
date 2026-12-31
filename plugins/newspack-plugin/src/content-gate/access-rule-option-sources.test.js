/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import {
	getNamedAccessRuleOption,
	invalidateAccessRuleOptions,
	nameAccessRuleValues,
	onAccessRuleOptionsInvalidated,
	searchAccessRuleOptions,
} from './access-rule-option-sources';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const RULE = 'one_time_purchase';

/**
 * Answers like the options route: an `include` request names every even ID asked for.
 */
const answerLikeTheRoute = ( { path } ) => {
	const query = new URL( path, 'https://example.test' ).searchParams;
	const included = [ ...query.entries() ].filter( ( [ key ] ) => key.startsWith( 'include' ) ).map( ( [ , value ] ) => Number( value ) );
	if ( included.length ) {
		return Promise.resolve( {
			options: included.filter( id => id % 2 === 0 ).map( id => ( { value: id, label: `Product ${ id }` } ) ),
			has_more: false,
		} );
	}
	return Promise.resolve( { options: [ { value: 7, label: `Match for ${ query.get( 'search' ) }` } ], has_more: true } );
};

describe( 'access rule option sources', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		invalidateAccessRuleOptions( RULE );
		apiFetch.mockImplementation( answerLikeTheRoute );
	} );

	// A gate can hold more products than one request may name, and every one of them has
	// to keep its name: an unnamed ID reads as "not listed", which invites removing it.
	it( 'names every stored value, a hundred to a request', async () => {
		const stored = Array.from( { length: 250 }, ( _, index ) => index + 1 );

		await nameAccessRuleValues( RULE, stored );

		expect( apiFetch ).toHaveBeenCalledTimes( 3 );
		expect( getNamedAccessRuleOption( RULE, 250 ) ).toEqual( { value: 250, label: 'Product 250' } );
		expect( getNamedAccessRuleOption( RULE, 249 ) ).toBeNull();
		expect( getNamedAccessRuleOption( RULE, 251 ) ).toBeUndefined();
	} );

	// A picker per rule, a summary per gate and a block inspector that remounts on every
	// selection all ask about the same values, and a page of gate cards asks about each
	// gate's own in one commit.
	it( 'sends what readers ask in one tick as one request, and asks about a value once', async () => {
		await Promise.all( [ nameAccessRuleValues( RULE, [ 2, 4 ] ), nameAccessRuleValues( RULE, [ 4, 6 ] ) ] );

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( getNamedAccessRuleOption( RULE, 6 ) ).toEqual( { value: 6, label: 'Product 6' } );

		await nameAccessRuleValues( RULE, [ 2, 6, 8 ] );

		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( decodeURIComponent( apiFetch.mock.calls[ 1 ][ 0 ].path ) ).toMatch( /include\[0\]=8$/ );
	} );

	// A reader re-renders when its request settles, so it must not settle before the
	// requests that will still bring names.
	it( 'waits for every request before reporting that one failed', async () => {
		apiFetch
			.mockImplementationOnce( answerLikeTheRoute )
			.mockRejectedValueOnce( new Error( 'Network error' ) )
			.mockImplementationOnce( request => new Promise( resolve => setTimeout( () => resolve( answerLikeTheRoute( request ) ), 10 ) ) );
		const stored = Array.from( { length: 250 }, ( _, index ) => index + 1 );

		await expect( nameAccessRuleValues( RULE, stored ) ).rejects.toThrow( 'Network error' );

		expect( getNamedAccessRuleOption( RULE, 250 ) ).toEqual( { value: 250, label: 'Product 250' } );
		expect( getNamedAccessRuleOption( RULE, 150 ) ).toBeUndefined();
	} );

	it( 'asks again about values whose request failed', async () => {
		apiFetch.mockRejectedValueOnce( new Error( 'Network error' ) );

		await expect( nameAccessRuleValues( RULE, [ 2 ] ) ).rejects.toThrow( 'Network error' );
		expect( getNamedAccessRuleOption( RULE, 2 ) ).toBeUndefined();

		await nameAccessRuleValues( RULE, [ 2 ] );
		expect( getNamedAccessRuleOption( RULE, 2 ) ).toEqual( { value: 2, label: 'Product 2' } );
	} );

	it( 'searches once per term, and names what a search offered so a picked option has a token', async () => {
		const [ first ] = await Promise.all( [ searchAccessRuleOptions( RULE, 'pass' ), searchAccessRuleOptions( RULE, ' pass ' ) ] );

		expect( first ).toEqual( { options: [ { value: 7, label: 'Match for pass' } ], hasMore: true } );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].path ).toContain( 'per_page=20' );
		expect( getNamedAccessRuleOption( RULE, 7 ) ).toEqual( { value: 7, label: 'Match for pass' } );
	} );

	it( 'drops what it fetched for a rule, and tells its readers, when the rule is invalidated', async () => {
		const listener = jest.fn();
		const stopListening = onAccessRuleOptionsInvalidated( listener );
		await searchAccessRuleOptions( RULE, 'pass' );

		invalidateAccessRuleOptions( RULE );

		expect( listener ).toHaveBeenCalledTimes( 1 );
		expect( getNamedAccessRuleOption( RULE, 7 ) ).toBeUndefined();
		await searchAccessRuleOptions( RULE, 'pass' );
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );

		stopListening();
		invalidateAccessRuleOptions( RULE );
		expect( listener ).toHaveBeenCalledTimes( 1 );
	} );
} );
