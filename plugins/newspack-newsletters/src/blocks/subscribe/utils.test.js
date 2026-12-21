/**
 * Internal dependencies
 */
import {
	getListColumns,
	hasGatedLists,
	isGridStyle,
	isListGated,
	listsToKeep,
	shouldOfferVerification,
	syncListOrder,
	usesSiteButtonStyle,
} from './utils';

describe( 'syncListOrder', () => {
	it( 'builds the order on first load: lists that are on first, in form order, then the rest', () => {
		expect( syncListOrder( [], [ 'c', 'a' ], [ 'a', 'b', 'c' ] ) ).toEqual( [ 'c', 'a', 'b' ] );
	} );

	it( 'returns the same array when it agrees with the block', () => {
		const order = [ 'a', 'b', 'c' ];
		expect( syncListOrder( order, [ 'a', 'c' ], [ 'a', 'b', 'c' ] ) ).toBe( order );
	} );

	it( 'rebuilds when the lists that are on come in a different order', () => {
		expect( syncListOrder( [ 'a', 'b', 'c' ], [ 'c', 'a' ], [ 'a', 'b', 'c' ] ) ).toEqual( [ 'c', 'a', 'b' ] );
	} );

	it( 'rebuilds when a list was added', () => {
		expect( syncListOrder( [ 'a', 'b' ], [ 'a' ], [ 'a', 'b', 'c' ] ) ).toEqual( [ 'a', 'b', 'c' ] );
	} );

	it( 'rebuilds when a list was removed', () => {
		expect( syncListOrder( [ 'a', 'b', 'c' ], [ 'a' ], [ 'a', 'c' ] ) ).toEqual( [ 'a', 'c' ] );
	} );

	it( 'rebuilds when one list was swapped for another, with the count unchanged', () => {
		expect( syncListOrder( [ 'a', 'b' ], [ 'a' ], [ 'a', 'c' ] ) ).toEqual( [ 'a', 'c' ] );
	} );

	it( 'ignores an enabled ID that no longer exists', () => {
		expect( syncListOrder( [], [ 'gone', 'a' ], [ 'a', 'b' ] ) ).toEqual( [ 'a', 'b' ] );
	} );

	it( 'does not mutate its inputs', () => {
		const order = [ 'a', 'b' ];
		const lists = [ 'c', 'a' ];
		const allIds = [ 'a', 'b', 'c' ];
		syncListOrder( order, lists, allIds );
		expect( order ).toEqual( [ 'a', 'b' ] );
		expect( lists ).toEqual( [ 'c', 'a' ] );
		expect( allIds ).toEqual( [ 'a', 'b', 'c' ] );
	} );
} );

describe( 'isListGated', () => {
	const listGates = { a: [ { id: 1, title: 'Members' } ], b: [] };

	it( 'is true for a list with at least one gate', () => {
		expect( isListGated( listGates, 'a' ) ).toBe( true );
	} );

	it( 'is false for a list with no gates, a missing list, or no map', () => {
		expect( isListGated( listGates, 'b' ) ).toBe( false );
		expect( isListGated( listGates, 'c' ) ).toBe( false );
		expect( isListGated( undefined, 'a' ) ).toBe( false );
		expect( isListGated( [], 'a' ) ).toBe( false );
	} );
} );

describe( 'listsToKeep', () => {
	it( 'drops the saved lists the config lacks', () => {
		expect( listsToKeep( [ 'a', 'gone', 'b' ], { a: {}, b: {} } ) ).toEqual( [ 'a', 'b' ] );
	} );

	it( 'keeps every saved list when the config holds none of them', () => {
		expect( listsToKeep( [ 'premium-1', 'premium-2' ], { a: {} } ) ).toEqual( [ 'premium-1', 'premium-2' ] );
	} );

	it.each( [
		[ 'an empty object', {} ],
		[ 'an empty array', [] ],
		[ 'nothing', undefined ],
	] )( 'keeps every saved list when the config is %s', ( _label, config ) => {
		expect( listsToKeep( [ 'premium-1' ], config ) ).toEqual( [ 'premium-1' ] );
	} );
} );

describe( 'hasGatedLists', () => {
	it( 'is true when any list has a gate', () => {
		expect( hasGatedLists( { a: [], b: [ { id: 1, title: 'Members' } ] } ) ).toBe( true );
	} );

	it( 'is false for an empty or missing map', () => {
		expect( hasGatedLists( {} ) ).toBe( false );
		expect( hasGatedLists( { a: [] } ) ).toBe( false );
		expect( hasGatedLists( undefined ) ).toBe( false );
		expect( hasGatedLists( [] ) ).toBe( false );
	} );
} );

describe( 'usesSiteButtonStyle', () => {
	it( 'is true when both colors are the defaults on a block theme', () => {
		expect( usesSiteButtonStyle( '#dd3333', '#ffffff', true ) ).toBe( true );
	} );

	it( 'treats a cleared color as its default', () => {
		expect( usesSiteButtonStyle( undefined, '#ffffff', true ) ).toBe( true );
		expect( usesSiteButtonStyle( '#dd3333', undefined, true ) ).toBe( true );
		expect( usesSiteButtonStyle( undefined, '#000000', true ) ).toBe( false );
	} );

	it( 'is false when either color was picked', () => {
		expect( usesSiteButtonStyle( '#6c6c6c', '#ffffff', true ) ).toBe( false );
		expect( usesSiteButtonStyle( '#dd3333', '#000000', true ) ).toBe( false );
	} );

	it( 'is false off a block theme', () => {
		expect( usesSiteButtonStyle( '#dd3333', '#ffffff', false ) ).toBe( false );
	} );
} );

describe( 'shouldOfferVerification', () => {
	const unverified = { registered: true, verified: false, verification_nonce: 'abc' };

	it( 'offers verification to a new unverified reader on a page with a gate', () => {
		expect( shouldOfferVerification( 200, unverified, true ) ).toBe( true );
	} );

	it( 'does not offer it on a page without a gate', () => {
		expect( shouldOfferVerification( 200, unverified, false ) ).toBe( false );
	} );

	it( 'does not offer it to a verified reader or when the site sends no nonce', () => {
		expect( shouldOfferVerification( 200, { ...unverified, verified: true }, true ) ).toBe( false );
		expect( shouldOfferVerification( 200, { ...unverified, verification_nonce: '' }, true ) ).toBe( false );
	} );
} );

describe( 'getListColumns', () => {
	it( 'returns the chosen count on the Modern Grid style', () => {
		expect( getListColumns( 'is-style-modern--grid', 4 ) ).toBe( 4 );
		expect( getListColumns( 'foo is-style-modern--grid bar', 2 ) ).toBe( 2 );
		expect( getListColumns( 'is-style-modern--grid', 3 ) ).toBe( 3 );
	} );

	it( 'is Auto on any other style', () => {
		expect( getListColumns( 'is-style-modern', 4 ) ).toBe( 0 );
		expect( getListColumns( 'is-style-legacy', 4 ) ).toBe( 0 );
		expect( getListColumns( undefined, 4 ) ).toBe( 0 );
	} );

	it( 'is Auto for a count outside 2 to 4', () => {
		[ 0, 1, 5, 6, -3, 2.5, 'abc', null, undefined, NaN ].forEach( value => {
			expect( getListColumns( 'is-style-modern--grid', value ) ).toBe( 0 );
		} );
	} );
} );

describe( 'isGridStyle', () => {
	it( 'is true when the grid style class is present', () => {
		expect( isGridStyle( 'is-style-modern--grid' ) ).toBe( true );
		expect( isGridStyle( 'foo is-style-modern--grid bar' ) ).toBe( true );
	} );

	it( 'is false for other styles, partial matches and no class', () => {
		expect( isGridStyle( 'is-style-modern' ) ).toBe( false );
		expect( isGridStyle( 'is-style-legacy' ) ).toBe( false );
		expect( isGridStyle( 'is-style-modern--grid-x' ) ).toBe( false );
		expect( isGridStyle( '' ) ).toBe( false );
		expect( isGridStyle( undefined ) ).toBe( false );
	} );
} );
