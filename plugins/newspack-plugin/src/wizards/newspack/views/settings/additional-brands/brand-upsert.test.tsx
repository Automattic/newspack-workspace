/**
 * External dependencies
 */
import { act, fireEvent, render, screen } from '@testing-library/react';
import * as React from 'react';
import * as ReactDOM from 'react-dom';

const PREFIX = 'block_theme_palette_';

const BLOCK_THEME = {
	slots: [],
	parts: {},
	menus: [],
	palettes: [],
	colorPrefix: PREFIX,
	darkMode: { enabled: true, palette: { accent: '#95bdff', base: '#1e1e1e' } },
	hasLogoSet: true,
};

const BRAND = {
	id: 7,
	name: 'The Riverbend Weekend',
	slug: 'weekend',
	meta: {
		_logo: { id: 1, url: 'logo.png' },
		_theme_colors: [ { name: `${ PREFIX }accent`, color: '#b3261e' } ],
		_menus: [],
		_block_theme_dark_palette: { base: '#101010' },
		_dark_mode: 'yes',
	},
} as unknown as Brand;

const mockApiFetch = jest.fn();

jest.mock( '@wordpress/api-fetch', () => ( { __esModule: true, default: ( options: object ) => mockApiFetch( options ) } ) );
jest.mock( '../theme-and-brand/site-logos', () => ( { themeMods, onUpdate }: { themeMods: object; onUpdate: ( changes: object ) => void } ) => (
	<button onClick={ () => onUpdate( { newspack_logo_reversed: { id: 2, url: 'reversed.png' } } ) }>{ JSON.stringify( themeMods ) }</button>
) );

// Only the screen is loaded again for each test: loading these again too takes seconds per test.
const SHARED_MODULES = Object.entries( {
	react: React,
	'react-dom': ReactDOM,
	'@wordpress/a11y': require( '@wordpress/a11y' ),
	'@wordpress/components': require( '@wordpress/components' ),
	'@wordpress/compose': require( '@wordpress/compose' ),
	'@wordpress/data': require( '@wordpress/data' ),
	'@wordpress/element': require( '@wordpress/element' ),
	'@wordpress/i18n': require( '@wordpress/i18n' ),
	'@wordpress/icons': require( '@wordpress/icons' ),
	'@wordpress/ui': require( '@wordpress/ui' ),
	'@wordpress/url': require( '@wordpress/url' ),
	'../../../../../../packages/components/src': require( '../../../../../../packages/components/src' ),
	'../../../../../../packages/components/src/wizard/store': require( '../../../../../../packages/components/src/wizard/store' ),
} );

/**
 * Render the brand screen. The page's data is read when the module loads, so it is loaded again for each test.
 *
 * @param options            Options.
 * @param options.blockTheme The page's block theme data, or null on a classic theme.
 * @param options.siteOption The site's dark mode setting on the server.
 * @param options.isDarkBase Whether the server says the brand's base is dark.
 * @param options.brand      The brand.
 */
const renderScreen = async ( {
	blockTheme = BLOCK_THEME as object | null,
	siteOption = true,
	isDarkBase = false,
	brand = BRAND,
}: { blockTheme?: object | null; siteOption?: boolean; isDarkBase?: boolean; brand?: Brand } = {} ) => {
	mockApiFetch.mockImplementation( ( { path }: { path: string } ) =>
		Promise.resolve(
			path.startsWith( '/wp/v2/settings' )
				? { newspack_dark_mode: siteOption }
				: { palette: { accent: '#ffa496', base: '#101010' }, isDarkBase }
		)
	);
	( window as unknown as Record< string, unknown > ).newspackSettings = {
		'additional-brands': {
			sections: {
				additionalBrands: {
					themeColors: [
						{ theme_mod_name: `${ PREFIX }accent`, label: 'Accent', default: '#003da5' },
						{ theme_mod_name: `${ PREFIX }base`, label: 'Base', default: '#ffffff' },
					],
					menuLocations: {},
					menus: [],
					blockTheme,
				},
			},
		},
	};
	jest.resetModules();
	SHARED_MODULES.forEach( ( [ name, module ] ) => jest.doMock( name, () => module ) );
	const BrandUpsert = require( './brand-upsert' ).default;
	const { Router } = require( '../../../../../../packages/components/src' );
	const { select } = require( '@wordpress/data' );
	const { WIZARD_STORE_NAMESPACE } = require( '../../../../../../packages/components/src/wizard/store' );
	const upsertBrand = jest.fn();
	const fetchLogos = jest.fn();
	const screenFor = ( current: Brand ) => (
		<Router.MemoryRouter initialEntries={ [ '/additional-brands/7' ] }>
			<Router.Route path="/additional-brands/:brandId">
				<BrandUpsert brands={ [ current ] } upsertBrand={ upsertBrand } fetchLogos={ fetchLogos } wizardApiFetch={ jest.fn() } />
			</Router.Route>
		</Router.MemoryRouter>
	);

	const { rerender } = render( screenFor( brand ) );
	await act( async () => {
		await jest.advanceTimersByTimeAsync( 500 );
	} );
	const save = () => {
		act( () => select( WIZARD_STORE_NAMESPACE ).getHeaderData().actions[ 0 ].action() );
		return upsertBrand.mock.calls.at( -1 )[ 1 ] as Brand;
	};
	return { save, fetchLogos, update: ( current: Brand ) => rerender( screenFor( current ) ) };
};

const heading = ( name: string ) => screen.queryByRole( 'heading', { name } );
const darkRequests = () => mockApiFetch.mock.calls.map( ( [ options ] ) => options ).filter( ( { method } ) => method === 'POST' );

describe( 'Brand screen', () => {
	beforeEach( () => {
		jest.useFakeTimers();
		jest.clearAllMocks();
	} );
	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'shows both palettes, with the dark one from the server', async () => {
		await renderScreen();

		expect( heading( 'Dark mode' ) ).toBeInTheDocument();
		expect( heading( 'Theme (Light)' ) ).toBeInTheDocument();
		expect( heading( 'Theme (Dark)' ) ).toBeInTheDocument();
		// Base is unchanged but picked dark; Accent is the brand's own, so the main site's dark accent stays out.
		expect( darkRequests() ).toEqual( [
			expect.objectContaining( { data: { palette: { accent: '#b3261e', base: '#ffffff' }, overrides: { base: '#101010' } } } ),
		] );
	} );

	it( 'stores only the dark colors the brand changed', async () => {
		const { save } = await renderScreen();
		expect( save().meta._block_theme_dark_palette ).toEqual( { base: '#101010' } );

		fireEvent.click( screen.getByRole( 'button', { name: 'Reset all colors in Theme (Dark)' } ) );
		expect( save().meta._block_theme_dark_palette ).toEqual( {} );
		expect( save().meta._theme_colors ).toEqual( [ { name: `${ PREFIX }accent`, color: '#b3261e' } ] );
	} );

	it( 'drops the dark palette when the brand opts out', async () => {
		const { save } = await renderScreen();
		fireEvent.click( screen.getByRole( 'radio', { name: 'Disabled' } ) );

		expect( save().meta._dark_mode ).toBe( 'no' );
		expect( heading( 'Dark mode' ) ).toBeInTheDocument();
		expect( heading( 'Theme (Dark)' ) ).not.toBeInTheDocument();
		expect( heading( 'Theme' ) ).toBeInTheDocument();
	} );

	it( 'has no dark mode when it is off for the site', async () => {
		await renderScreen( { blockTheme: { ...BLOCK_THEME, darkMode: { ...BLOCK_THEME.darkMode, enabled: false } }, siteOption: false } );

		expect( heading( 'Dark mode' ) ).not.toBeInTheDocument();
		expect( heading( 'Theme (Dark)' ) ).not.toBeInTheDocument();
		expect( darkRequests() ).toEqual( [] );
	} );

	it( 'notices that dark mode was turned off since the page loaded', async () => {
		await renderScreen( { siteOption: false } );
		expect( heading( 'Dark mode' ) ).not.toBeInTheDocument();
	} );

	it( 'says that a brand with dark colors has nothing to switch to', async () => {
		await renderScreen( { isDarkBase: true } );
		expect( screen.getByText( /already dark/ ) ).toBeInTheDocument();
		expect( heading( 'Theme (Dark)' ) ).not.toBeInTheDocument();
	} );

	it( 'hands the brand’s logos to the shared logos and keeps what changes', async () => {
		const { save } = await renderScreen();
		const logos = screen.getByRole( 'button', { name: /custom_logo/ } );
		expect( JSON.parse( logos.textContent || '' ) ).toEqual( {
			custom_logo: { id: 1, url: 'logo.png' },
			newspack_logo_reversed: null,
			newspack_logo_alt: null,
			newspack_logo_alt_reversed: null,
		} );

		fireEvent.click( logos );
		expect( save().meta._logo_reversed ).toEqual( { id: 2, url: 'reversed.png' } );
		expect( save().meta._logo ).toEqual( { id: 1, url: 'logo.png' } );
	} );

	it( 'loads the images of logos that are still an ID', async () => {
		const { fetchLogos } = await renderScreen( {
			brand: { ...BRAND, meta: { ...BRAND.meta, _logo: 1, _logo_reversed: 2, _logo_alt: 0 } },
		} );
		expect( fetchLogos ).toHaveBeenCalledTimes( 1 );
		expect( fetchLogos ).toHaveBeenCalledWith( 7, { _logo: 1, _logo_reversed: 2, _logo_alt: 0, _logo_alt_reversed: 0 } );
	} );

	it( 'keeps edits made before the images arrive', async () => {
		const brand = { ...BRAND, meta: { ...BRAND.meta, _logo: 1 } } as unknown as Brand;
		const { save, update } = await renderScreen( { brand } );
		fireEvent.change( screen.getByRole( 'textbox', { name: /name/i } ), { target: { value: 'The Riverbend Sunday' } } );

		const image = { id: 1, url: 'logo.png' };
		update( { ...brand, meta: { ...brand.meta, _logo: image } } as unknown as Brand );

		expect( save().name ).toBe( 'The Riverbend Sunday' );
		expect( save().meta._logo ).toEqual( image );
	} );

	it.each( [
		[ 'a classic theme', null ],
		[ 'an older brands plugin', { ...BLOCK_THEME, darkMode: undefined, hasLogoSet: undefined } ],
	] )( 'keeps the single logo and asks for no dark colors on %s', async ( name, blockTheme ) => {
		await renderScreen( { blockTheme } );

		expect( heading( 'Logos' ) ).not.toBeInTheDocument();
		expect( heading( 'Dark mode' ) ).not.toBeInTheDocument();
		expect( screen.getByText( 'Logo' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Set your brand identity' ) ).toBeInTheDocument();
		expect( mockApiFetch ).not.toHaveBeenCalled();
	} );
} );
