/**
 * Internal dependencies
 */
import { getKnownDarkColors, getLightColors, getLightPicks, withPick } from './palette';

const PREFIX = 'block_theme_palette_';

const THEME_COLORS = [
	{ theme_mod_name: 'primary_color_hex', label: 'Primary', default: '#123456' },
	{ theme_mod_name: `${ PREFIX }accent`, label: 'Accent', default: '#003DA5' },
	{ theme_mod_name: `${ PREFIX }base`, label: 'Base', default: '#ffffff' },
	{ theme_mod_name: `${ PREFIX }contrast`, label: 'Contrast', default: '#1e1e1e' },
];

const DATA = { colorPrefix: PREFIX, palettes: [ { title: 'Harbor', colors: { base: '#eaf3fb', contrast: '#1E1E1E' } } ] };

const MAIN_DARK = { accent: '#00e5ff', base: '#1e1e1e', contrast: '#ffffff' };

const brandWith = ( meta: Partial< Brand[ 'meta' ] > ) =>
	( { id: 1, name: 'The Riverbend Weekend', meta: { _theme_colors: [], ...meta } } ) as unknown as Brand;

describe( 'brand palettes', () => {
	it( 'reads the palette colors the brand picked, and no other theme colors', () => {
		const brand = brandWith( {
			_theme_colors: [
				{ name: 'primary_color_hex', color: '#abcdef' },
				{ name: `${ PREFIX }accent`, color: '#b3261e' },
			],
		} );
		expect( getLightPicks( brand, PREFIX ) ).toEqual( { accent: '#b3261e' } );
	} );

	it( 'puts the brand’s picks over its style variation, over the main site’s colors', () => {
		const brand = brandWith( { _block_theme_palette: 'Harbor', _theme_colors: [ { name: `${ PREFIX }base`, color: '#fff4e6' } ] } );
		expect( getLightColors( brand, THEME_COLORS, DATA ) ).toEqual( [
			{ slug: 'accent', name: 'Accent', start: '#003DA5', color: '#003DA5', main: '#003DA5' },
			{ slug: 'base', name: 'Base', start: '#eaf3fb', color: '#fff4e6', main: '#ffffff' },
			{ slug: 'contrast', name: 'Contrast', start: '#1E1E1E', color: '#1E1E1E', main: '#1e1e1e' },
		] );
	} );

	it( 'takes the main site’s dark colors for the light ones the brand left alone only', () => {
		const colors = getLightColors( brandWith( { _block_theme_palette: 'Harbor' } ), THEME_COLORS, DATA );
		expect( getKnownDarkColors( colors, MAIN_DARK, {} ) ).toEqual( { accent: '#00e5ff', contrast: '#ffffff' } );
	} );

	it( 'measures the other colors on the dark base the brand picked', () => {
		const colors = getLightColors( brandWith( {} ), THEME_COLORS, DATA );
		expect( getKnownDarkColors( colors, MAIN_DARK, { base: '#000000', accent: '#ff00aa' } ) ).toEqual( {
			accent: '#00e5ff',
			base: '#000000',
			contrast: '#ffffff',
		} );
	} );

	it( 'keeps only the colors that differ from the starting one', () => {
		const picks = { accent: '#b3261e' };
		expect( withPick( picks, 'base', '#000000', '#1e1e1e' ) ).toEqual( { accent: '#b3261e', base: '#000000' } );
		expect( withPick( picks, 'accent', '#00E5FF', '#00e5ff' ) ).toEqual( {} );
		expect( withPick( picks, 'accent', '' ) ).toEqual( {} );
		expect( picks ).toEqual( { accent: '#b3261e' } );
	} );

	it( 'keeps a color whose starting one is unknown', () => {
		expect( withPick( { base: '#000000' }, 'base', '#111111', undefined ) ).toEqual( { base: '#111111' } );
	} );
} );
