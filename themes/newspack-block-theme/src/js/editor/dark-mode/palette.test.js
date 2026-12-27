/**
 * Internal dependencies
 */
import { collectOverrides, findEditedList, getLightPalette, getOverrides, getThemeColors, withOverrides } from './palette';

const base = {
	color: {
		palette: {
			theme: [
				{ slug: 'accent', name: 'Accent', color: '#003da5' },
				{ slug: 'base', name: 'Base', color: '#ffffff' },
			],
		},
	},
};

describe( 'light palette', () => {
	it( 'uses the theme colors until the site changes them', () => {
		expect( getLightPalette( undefined, base ) ).toEqual( { accent: '#003da5', base: '#ffffff' } );
		const user = { color: { palette: { theme: [ { slug: 'accent', name: 'Accent', color: '#aa0000' } ] } } };
		expect( getThemeColors( user, base ) ).toEqual( user.color.palette.theme );
	} );

	it( 'adds custom colors', () => {
		const user = { color: { palette: { custom: [ { slug: 'custom-sky', name: 'Sky', color: '#00aaff' } ] } } };
		expect( getLightPalette( user, base ) ).toEqual( { accent: '#003da5', base: '#ffffff', 'custom-sky': '#00aaff' } );
	} );
} );

describe( 'dark overrides', () => {
	const shown = [
		{ slug: 'accent', name: 'Accent', color: '#95bdff' },
		{ slug: 'base', name: 'Base', color: '#1e1e1e' },
	];

	it( 'stores only what changed', () => {
		const edited = [ { ...shown[ 0 ], color: '#ffcc00' }, shown[ 1 ] ];
		expect( collectOverrides( {}, shown, edited ) ).toEqual( { accent: '#ffcc00' } );
		expect( collectOverrides( { base: '#1e1e1e' }, shown, edited ) ).toEqual( { base: '#1e1e1e', accent: '#ffcc00' } );
	} );

	it( 'drops the alpha channel', () => {
		expect( collectOverrides( {}, shown, [ { ...shown[ 0 ], color: '#ffcc0080' } ] ) ).toEqual( { accent: '#ffcc00' } );
	} );

	it( 'keeps the other custom settings', () => {
		const user = { custom: { className: 'arc' } };
		const next = withOverrides( user, { accent: '#ffcc00' } );
		expect( next ).toEqual( { custom: { className: 'arc', newspackDarkPalette: { accent: '#ffcc00' } } } );
		expect( getOverrides( next ) ).toEqual( { accent: '#ffcc00' } );
		expect( withOverrides( next, {} ) ).toEqual( user );
	} );

	it( 'leaves nothing behind after a reset', () => {
		expect( withOverrides( withOverrides( {}, { accent: '#ffcc00' } ), {} ) ).toEqual( {} );
	} );

	it( 'compares an edit with the list it was made from, after the server sent a new one', () => {
		const color = ( slug, hex ) => ( { slug, name: slug, color: hex } );
		const before = [ color( 'base', '#1e1e1e' ), color( 'accent', '#95bdff' ), color( 'accent-2', '#aaaaaa' ) ];
		const after = [ color( 'base', '#333333' ), color( 'accent', '#a5c8ff' ), color( 'accent-2', '#bbbbbb' ) ];
		const edited = [ before[ 0 ], before[ 1 ], color( 'accent-2', '#ffcc00' ) ];

		const list = findEditedList( [ after, before ], edited );
		expect( list ).toBe( before );
		expect( collectOverrides( {}, list, edited ) ).toEqual( { 'accent-2': '#ffcc00' } );
		expect( findEditedList( [ after, before ], after ) ).toBe( after );
	} );
} );
