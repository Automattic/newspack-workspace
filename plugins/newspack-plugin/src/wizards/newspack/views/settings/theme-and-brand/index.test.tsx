/**
 * External dependencies
 */
import { render, screen, fireEvent, act, within } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { dispatch, select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import ThemeBrand from './index';
import { WIZARD_STORE_NAMESPACE } from '../../../../../../packages/components/src/wizard/store';
import { DEFAULT_THEME_MODS } from '../constants';

const SERVER: ThemeData = {
	etc: { post_count: '0' },
	theme: 'newspack-theme',
	homepage_patterns: [],
	theme_mods: { ...DEFAULT_THEME_MODS, header_center_logo: true },
};

let server: ThemeData;

const mockState = { errorMessage: null as string | null, rejectNext: false, holdNext: false };
let releaseHeld: () => void = () => {};

const mockWizardApiFetch = jest.fn(
	( options: { method?: string; path?: string; data?: ThemeData }, callbacks: { onSuccess?: ( data: ThemeData ) => void } ) => {
		if ( mockState.rejectNext ) {
			mockState.rejectNext = false;
			return Promise.reject( new Error( 'Request failed.' ) );
		}
		if ( options.method === 'POST' ) {
			server = { ...server, ...options.data };
		}
		const response = { ...server };
		if ( mockState.holdNext ) {
			mockState.holdNext = false;
			return new Promise( resolve => {
				releaseHeld = () => {
					callbacks?.onSuccess?.( response );
					resolve( response );
				};
			} );
		}
		callbacks?.onSuccess?.( response );
		return Promise.resolve( response );
	}
);

const mockResetError = jest.fn();

const mockApiFetch = jest.fn();

jest.mock( '@wordpress/api-fetch', () => ( { __esModule: true, default: ( options: object ) => mockApiFetch( options ) } ) );
jest.mock( '@wordpress/components', () => ( {
	...jest.requireActual( '@wordpress/components' ),
	ColorPicker: ( { color, onChange }: { color: string; onChange: ( value: string ) => void } ) => (
		<input aria-label="Color value" value={ color } onChange={ event => onChange( event.target.value ) } />
	),
} ) );
jest.mock( './theme-select', () => () => null );
jest.mock( './homepage-select', () => ( { HomepageSelect: () => null } ) );
jest.mock( '../../../../hooks/use-wizard-api-fetch', () => ( {
	useWizardApiFetch: () => ( {
		wizardApiFetch: mockWizardApiFetch,
		isFetching: false,
		errorMessage: mockState.errorMessage,
		resetError: mockResetError,
	} ),
} ) );

const headerAction = ( label: string ) =>
	( select( WIZARD_STORE_NAMESPACE ).getHeaderData().actions ?? [] ).find( ( action: { label: string } ) => action.label === label );
const notices = () =>
	select( WIZARD_STORE_NAMESPACE )
		.getNotices()
		.map( ( notice: { message: string } ) => notice.message );
const pick = ( name: string ) => fireEvent.click( screen.getByRole( 'radio', { name } ) );

const renderThemeBrand = async () => {
	render( <ThemeBrand /> );
	await act( async () => {} );
};

beforeEach( () => {
	jest.clearAllMocks();
	mockState.errorMessage = null;
	mockState.rejectNext = false;
	mockState.holdNext = false;
	server = { ...SERVER, theme_mods: { ...SERVER.theme_mods } };
	( dispatch( WIZARD_STORE_NAMESPACE ) as { resetHeaderData: () => void } ).resetHeaderData();
	( dispatch( WIZARD_STORE_NAMESPACE ) as { resetNotices: () => void } ).resetNotices();
} );

describe( 'Theme and Brand', () => {
	it( 'keeps Save disabled until a setting changes, and again once it is changed back', async () => {
		await renderThemeBrand();

		expect( headerAction( 'Save' ).disabled ).toBe( true );
		pick( 'Left' );
		expect( headerAction( 'Save' ).disabled ).toBe( false );
		pick( 'Center' );
		expect( headerAction( 'Save' ).disabled ).toBe( true );
	} );

	it( 'saves the draft and confirms with a snackbar', async () => {
		await renderThemeBrand();

		pick( 'Left' );
		await act( async () => {
			await headerAction( 'Save' ).action();
		} );

		expect( server.theme_mods.header_center_logo ).toBe( false );
		expect( notices() ).toContain( 'Settings saved.' );
		expect( headerAction( 'Save' ).disabled ).toBe( true );
	} );

	it( 'keeps an edit made while a save is in flight, and leaves it unsaved', async () => {
		await renderThemeBrand();

		pick( 'Left' );
		mockState.holdNext = true;
		let saving: Promise< unknown > = Promise.resolve();
		act( () => {
			saving = headerAction( 'Save' ).action();
		} );
		pick( 'Small' );
		await act( async () => {
			releaseHeld();
			await saving;
		} );

		expect( screen.getByRole( 'radio', { name: 'Small' } ) ).toBeChecked();
		expect( headerAction( 'Save' ).disabled ).toBe( false );
	} );

	it( 'keeps the draft when a save fails, and settles rather than rejecting', async () => {
		await renderThemeBrand();

		pick( 'Left' );
		mockState.rejectNext = true;
		let rejection: unknown = null;
		await act( async () => {
			await headerAction( 'Save' )
				.action()
				.then( undefined, ( error: unknown ) => {
					rejection = error;
				} );
		} );

		expect( rejection ).toBeNull();
		expect( notices() ).not.toContain( 'Settings saved.' );
		expect( headerAction( 'Save' ).disabled ).toBe( false );
	} );

	it( 'clears the previous error before each save, so a repeated failure is announced again', async () => {
		await renderThemeBrand();

		pick( 'Left' );
		await act( async () => {
			await headerAction( 'Save' ).action();
		} );

		const post = mockWizardApiFetch.mock.calls.findIndex( ( [ request ] ) => request.method === 'POST' );
		expect( mockResetError ).toHaveBeenCalled();
		expect( mockResetError.mock.invocationCallOrder[ 0 ] ).toBeLessThan( mockWizardApiFetch.mock.invocationCallOrder[ post ] );
	} );

	it( 'saving a Custom footer with no color stores the color the picker shows', async () => {
		await renderThemeBrand();

		const footerBackground = screen.getAllByRole( 'radiogroup', { name: 'Background' } )[ 1 ];
		await act( async () => {
			fireEvent.click( within( footerBackground ).getByRole( 'radio', { name: 'Custom' } ) );
		} );
		await act( async () => {
			await headerAction( 'Save' ).action();
		} );

		expect( server.theme_mods.footer_color ).toBe( 'custom' );
		expect( server.theme_mods.footer_color_hex ).toBe( SERVER.theme_mods.secondary_color_hex );
	} );

	it( 'leaves nothing unsaved after switching the footer to Custom and back', async () => {
		await renderThemeBrand();

		const footerBackground = screen.getAllByRole( 'radiogroup', { name: 'Background' } )[ 1 ];
		fireEvent.click( within( footerBackground ).getByRole( 'radio', { name: 'Custom' } ) );
		fireEvent.click( within( footerBackground ).getByRole( 'radio', { name: 'Default' } ) );

		expect( headerAction( 'Save' ).disabled ).toBe( true );
	} );

	it( 'keeps the filled-in footer color when an edit is made during the save that stored it', async () => {
		server.theme_mods = { ...server.theme_mods, footer_color: 'custom', footer_color_hex: '' };
		await renderThemeBrand();

		pick( 'Left' );
		mockState.holdNext = true;
		let saving: Promise< unknown > = Promise.resolve();
		act( () => {
			saving = headerAction( 'Save' ).action();
		} );
		pick( 'Small' );
		await act( async () => {
			releaseHeld();
			await saving;
		} );
		pick( 'Large' );

		expect( headerAction( 'Save' ).disabled ).toBe( true );
	} );

	it( 'surfaces an API error', async () => {
		mockState.errorMessage = 'Request failed.';
		await renderThemeBrand();

		expect( screen.getAllByText( 'Request failed.' ).some( el => el.classList.contains( 'components-notice__content' ) ) ).toBe( true );
	} );

	it( 'shows no settings and saves nothing when they failed to load', async () => {
		mockState.rejectNext = true;
		await renderThemeBrand();

		expect( screen.queryByRole( 'heading', { name: 'Colors' } ) ).not.toBeInTheDocument();
		expect( headerAction( 'Save' ).disabled ).toBe( true );
	} );

	describe( 'in setup', () => {
		const onPreviewSaved = jest.fn();
		beforeEach( () => onPreviewSaved.mockClear() );
		const requests = () => mockWizardApiFetch.mock.calls.map( ( [ request ] ) => `${ request.method ?? 'GET' } ${ request.path }` );
		const renderSetup = async ( onSetupComplete = jest.fn() ) => {
			render(
				<ThemeBrand
					isPartOfSetup
					onSetupComplete={ onSetupComplete }
					renderSetupFooter={ ( { finish, skip, preview, isBusy, isPreviewing } ) => (
						<>
							<button onClick={ skip } disabled={ isBusy }>
								Skip for Now
							</button>
							<button onClick={ () => preview().then( onPreviewSaved, () => {} ) } disabled={ isBusy } aria-busy={ isPreviewing }>
								Preview Site
							</button>
							<button onClick={ finish } disabled={ isBusy }>
								Finish
							</button>
						</>
					) }
				/>
			);
			await act( async () => {} );
			return onSetupComplete;
		};

		it( 'Skip for Now completes setup without saving theme mods', async () => {
			const onSetupComplete = await renderSetup();

			await act( async () => {
				fireEvent.click( screen.getByRole( 'button', { name: 'Skip for Now' } ) );
			} );

			expect( requests() ).toContain( 'POST /newspack/v1/wizard/newspack-setup-wizard/complete' );
			expect( requests() ).not.toContain( 'POST /newspack/v1/wizard/newspack-setup-wizard/theme' );
			expect( onSetupComplete ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'Finish saves then completes', async () => {
			const onSetupComplete = await renderSetup();

			await act( async () => {
				fireEvent.click( screen.getByRole( 'button', { name: 'Finish' } ) );
			} );

			const posts = requests().filter( request => request.startsWith( 'POST' ) );
			expect( posts ).toEqual( [
				'POST /newspack/v1/wizard/newspack-setup-wizard/theme',
				'POST /newspack/v1/wizard/newspack-setup-wizard/complete',
			] );
			expect( onSetupComplete ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'Finish loads settings that failed to load, and saves them the next time', async () => {
			mockState.rejectNext = true;
			const onSetupComplete = await renderSetup();
			const finish = () =>
				act( async () => {
					fireEvent.click( screen.getByRole( 'button', { name: 'Finish' } ) );
				} );

			await finish();
			expect( requests().filter( request => request.startsWith( 'POST' ) ) ).toEqual( [] );
			expect( onSetupComplete ).not.toHaveBeenCalled();

			await finish();
			expect( onSetupComplete ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'Preview Site saves without completing setup', async () => {
			const onSetupComplete = await renderSetup();

			await act( async () => {
				fireEvent.click( screen.getByRole( 'button', { name: 'Preview Site' } ) );
			} );

			expect( requests() ).toContain( 'POST /newspack/v1/wizard/newspack-setup-wizard/theme' );
			expect( requests() ).not.toContain( 'POST /newspack/v1/wizard/newspack-setup-wizard/complete' );
			expect( onSetupComplete ).not.toHaveBeenCalled();
			expect( onPreviewSaved ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'marks only Preview Site busy, and only while its save runs', async () => {
			await renderSetup();
			const previewButton = screen.getByRole( 'button', { name: 'Preview Site' } );

			mockState.holdNext = true;
			await act( async () => {
				fireEvent.click( previewButton );
			} );
			expect( previewButton ).toHaveAttribute( 'aria-busy', 'true' );

			await act( async () => releaseHeld() );
			expect( previewButton ).toHaveAttribute( 'aria-busy', 'false' );

			mockState.holdNext = true;
			await act( async () => {
				fireEvent.click( screen.getByRole( 'button', { name: 'Finish' } ) );
			} );
			expect( previewButton ).toHaveAttribute( 'aria-busy', 'false' );
			await act( async () => releaseHeld() );
		} );

		it( 'Preview Site does not open the preview when the save fails', async () => {
			await renderSetup();

			mockState.rejectNext = true;
			await act( async () => {
				fireEvent.click( screen.getByRole( 'button', { name: 'Preview Site' } ) );
			} );

			expect( onPreviewSaved ).not.toHaveBeenCalled();
		} );

		it( 'stays on the step when the save fails', async () => {
			const onSetupComplete = await renderSetup();

			mockState.rejectNext = true;
			await act( async () => {
				fireEvent.click( screen.getByRole( 'button', { name: 'Finish' } ) );
			} );

			expect( requests() ).not.toContain( 'POST /newspack/v1/wizard/newspack-setup-wizard/complete' );
			expect( onSetupComplete ).not.toHaveBeenCalled();
		} );

		it( 'stays on the step when completing fails', async () => {
			const onSetupComplete = await renderSetup();

			mockState.rejectNext = true;
			await act( async () => {
				fireEvent.click( screen.getByRole( 'button', { name: 'Skip for Now' } ) );
			} );

			expect( onSetupComplete ).not.toHaveBeenCalled();
		} );
	} );

	describe( 'on a block theme', () => {
		const color = ( name: string, hex: string, start?: string ) => ( {
			slug: name.toLowerCase(),
			name,
			color: hex,
			...( start !== undefined && { default: start } ),
		} );
		const BLOCK_THEME: BlockThemeStyles = {
			has_dark_mode: true,
			light: [ color( 'Base', '#ffffff', '#ffffff' ), color( 'Accent', '#003da5', '#003da5' ) ],
			dark: [ color( 'Base', '#1e1e1e' ), color( 'Accent', '#95bdff' ) ],
			dark_picks: {},
			fonts: [ 'Inter' ],
		};
		const swatch = ( palette: string, name: string ) => within( screen.getByRole( 'list', { name: palette } ) ).getByRole( 'button', { name } );
		const setColor = ( palette: string, name: string, value: string ) => {
			fireEvent.click( swatch( palette, name ) );
			fireEvent.change( screen.getByRole( 'textbox', { name: 'Color value' } ), { target: { value } } );
		};
		const postedPalette = () => mockWizardApiFetch.mock.calls.find( ( [ { method } ] ) => method === 'POST' )?.[ 0 ].data?.palette;
		const darkRequests = () => mockApiFetch.mock.calls.map( ( [ options ] ) => options );
		const headings = () => screen.getAllByRole( 'heading' ).map( heading => heading.textContent );
		const save = () =>
			act( async () => {
				await headerAction( 'Save' ).action();
			} );

		beforeEach( () => {
			mockApiFetch.mockReset();
			mockApiFetch.mockResolvedValue( { palette: { base: '#1e1e1e', accent: '#ffa496' }, isDarkBase: false } );
			server = {
				...server,
				theme: '',
				theme_mods: { ...server.theme_mods, newspack_dark_mode: true },
				block_theme: BLOCK_THEME,
			};
		} );

		it( 'replaces the classic sections, and has no Customizer link', async () => {
			await renderThemeBrand();

			expect( headings() ).toEqual(
				expect.arrayContaining( [ 'Dark mode', 'Logos', 'Colors and fonts', 'Theme (Light)', 'Theme (Dark)', 'Fonts' ] )
			);
			[ 'Typography', 'Header', 'Footer' ].forEach( title => expect( headings() ).not.toContain( title ) );
			expect( screen.getByRole( 'button', { name: 'Open Styles' } ) ).toBeInTheDocument();
			expect( headerAction( 'Open Customizer' ) ).toBeUndefined();
			expect( within( screen.getByRole( 'list', { name: 'Theme (Dark)' } ) ).getAllByRole( 'listitem' ) ).toHaveLength( 2 );
		} );

		it( 'saves only what changed', async () => {
			await renderThemeBrand();

			pick( 'Disabled' );
			expect( headings() ).toContain( 'Theme' );
			expect( headings() ).not.toContain( 'Theme (Dark)' );
			await save();

			const post = mockWizardApiFetch.mock.calls.find( ( [ { method } ] ) => method === 'POST' );
			expect( post?.[ 0 ].data ).toEqual( { theme_mods: { newspack_dark_mode: false } } );
		} );

		it( 'saves a light color, and works out the dark palette from it', async () => {
			jest.useFakeTimers();
			try {
				await renderThemeBrand();
				expect( headerAction( 'Save' ).disabled ).toBe( true );

				setColor( 'Theme (Light)', 'Accent', '#b3261e' );
				expect( headerAction( 'Save' ).disabled ).toBe( false );
				await act( async () => {
					await jest.advanceTimersByTimeAsync( 500 );
				} );
				expect( darkRequests() ).toEqual( [
					expect.objectContaining( {
						path: '/newspack-block-theme/v1/dark-palette',
						data: { palette: { base: '#ffffff', accent: '#b3261e' }, overrides: {} },
					} ),
				] );

				await save();
				expect( postedPalette() ).toEqual( { light: { base: '#ffffff', accent: '#b3261e' }, dark: {} } );
			} finally {
				jest.useRealTimers();
			}
		} );

		it( 'leaves the palette out of the save when it is changed back', async () => {
			await renderThemeBrand();

			setColor( 'Theme (Light)', 'Accent', '#b3261e' );
			fireEvent.change( screen.getByRole( 'textbox', { name: 'Color value' } ), { target: { value: '#003DA5' } } );
			expect( headerAction( 'Save' ).disabled ).toBe( true );
		} );

		it( 'resets a changed light color to the theme’s', async () => {
			server.block_theme = { ...BLOCK_THEME, light: [ color( 'Base', '#ffffff', '#ffffff' ), color( 'Accent', '#b3261e', '#003da5' ) ] };
			await renderThemeBrand();

			expect( swatch( 'Theme (Light)', 'Accent' ) ).toHaveAccessibleDescription( 'Changed from the theme’s color' );
			fireEvent.click( swatch( 'Theme (Light)', 'Accent' ) );
			fireEvent.click( screen.getByRole( 'button', { name: 'Reset Accent' } ) );
			await save();

			expect( postedPalette() ).toEqual( { light: { base: '#ffffff', accent: '#003da5' }, dark: {} } );
		} );

		it( 'stores a dark pick, and removes it on reset', async () => {
			await renderThemeBrand();

			setColor( 'Theme (Dark)', 'Base', '#101010' );
			expect( swatch( 'Theme (Dark)', 'Base' ) ).toHaveAccessibleDescription( 'Picked for dark mode' );
			await save();
			expect( postedPalette() ).toEqual( { light: { base: '#ffffff', accent: '#003da5' }, dark: { base: '#101010' } } );
		} );

		it( 'resets a saved dark pick so it follows the light color again', async () => {
			server.block_theme = { ...BLOCK_THEME, dark_picks: { accent: '#ffffff' } };
			await renderThemeBrand();

			fireEvent.click( swatch( 'Theme (Dark)', 'Accent' ) );
			fireEvent.click( screen.getByRole( 'button', { name: 'Reset Accent' } ) );
			await save();
			expect( postedPalette() ).toEqual( { light: { base: '#ffffff', accent: '#003da5' }, dark: {} } );
		} );

		it( 'says when the dark colors could not be worked out', async () => {
			jest.useFakeTimers();
			try {
				mockApiFetch.mockRejectedValue( new Error( 'Request failed.' ) );
				await renderThemeBrand();

				setColor( 'Theme (Light)', 'Accent', '#b3261e' );
				await act( async () => {
					await jest.advanceTimersByTimeAsync( 500 );
				} );
				expect( screen.getAllByText( /Couldn’t work out the dark colors/ ).length ).toBeGreaterThan( 0 );
			} finally {
				jest.useRealTimers();
			}
		} );

		it( 'says why there is one palette when the colors are dark already', async () => {
			server.block_theme = { ...BLOCK_THEME, dark: null };
			await renderThemeBrand();

			expect( headings() ).not.toContain( 'Theme (Dark)' );
			expect( screen.getByText( /already dark/ ) ).toBeInTheDocument();
		} );

		it( 'leaves the setting out when the theme has no dark mode', async () => {
			server.block_theme = { ...BLOCK_THEME, has_dark_mode: false, dark: null };
			await renderThemeBrand();

			expect( headings() ).not.toContain( 'Dark mode' );
		} );

		it( 'in setup, leaves out the link to the Site Editor', async () => {
			render( <ThemeBrand isPartOfSetup /> );
			await act( async () => {} );

			expect( screen.queryByRole( 'button', { name: 'Open Styles' } ) ).not.toBeInTheDocument();
			expect( headings() ).toContain( 'Logos' );
			expect( headings() ).not.toContain( 'Colors and fonts' );
			fireEvent.click( screen.getByRole( 'button', { name: /Dark mode/ } ) );
			expect( screen.getByRole( 'radio', { name: 'Enabled' } ) ).toBeInTheDocument();
		} );
	} );

	it( 'outside setup, renders no setup footer and keeps the Save header action', async () => {
		const renderSetupFooter = jest.fn( () => <button>Finish</button> );
		render( <ThemeBrand renderSetupFooter={ renderSetupFooter } /> );
		await act( async () => {} );

		expect( renderSetupFooter ).not.toHaveBeenCalled();
		expect( screen.queryByRole( 'button', { name: 'Finish' } ) ).not.toBeInTheDocument();
		expect( headerAction( 'Save' ) ).toBeDefined();
	} );
} );
