/**
 * Tests for the Audience Management setup screen.
 */

/**
 * External dependencies
 */
import { act, fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import Setup from './setup';
import SignInSettings from './sign-in-settings';

// The screen fetches the ESP on mount; Newspack Newsletters may not be installed,
// so the component already tolerates a rejection — resolve empty to keep it quiet.
jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn( () => Promise.resolve( { settings: {} } ) ),
} ) );

const baseProps = {
	config: {
		enabled: true,
		use_custom_lists: true,
		newsletter_lists: [],
		newsletter_list_initial_size: 3,
	},
	prerequisites: {
		esp: { active: true, plugins: { 'newspack-newsletters': true } },
	},
	requiredPlugins: {},
	espSyncErrors: [],
	fetchConfig: () => {},
	updateConfig: () => {},
	saveConfig: () => {},
	getSharedProps: () => ( {} ),
	inFlight: false,
};

// Awaited so the on-mount ESP fetch settles inside act().
const renderSetup = async initialSize => {
	await act( async () => {
		render( <Setup { ...baseProps } config={ { ...baseProps.config, newsletter_list_initial_size: initialSize } } /> );
	} );
};

describe( 'Audience setup: initial list size', () => {
	beforeEach( () => {
		global.newspack_aux_data = { is_debug_mode: false };
		global.newspackAudience = {
			available_newsletter_lists: [],
			can_use_salesforce: false,
		};
	} );

	const slider = () => screen.getByRole( 'slider', { name: 'Initial list size' } );

	it( 'shows the configured size when the value is a number', async () => {
		await renderSetup( 3 );
		expect( slider() ).toHaveValue( '3' );
	} );

	// Options read from the database come back as numeric strings (NPPM-3073).
	// RangeControl discards any value that is not `typeof 'number'` and silently
	// falls back to its initial position, so the publisher sees 2 whatever is saved.
	it( 'shows the configured size when the value is a numeric string', async () => {
		await renderSetup( '3' );
		expect( slider() ).toHaveValue( '3' );
	} );

	// With nothing saved yet, the control should fall back to its own
	// initialPosition rather than to a value hardcoded at the call site.
	it( 'falls back to the default size when no value is set', async () => {
		await renderSetup( undefined );
		expect( slider() ).toHaveValue( '2' );
	} );
} );

describe( 'Audience setup: My Account settings', () => {
	beforeEach( () => {
		global.newspack_aux_data = { is_debug_mode: false };
		global.newspackAudience = {
			available_newsletter_lists: [],
			can_use_salesforce: false,
			can_use_reader_avatars: true,
			show_avatars: true,
			my_account_links_menus: [ { value: '7', label: 'Account links' } ],
		};
	} );

	it( 'leaves them to the My Account tab, and out of its save', async () => {
		const saveConfig = jest.fn();
		await act( async () => {
			render( <Setup { ...baseProps } saveConfig={ saveConfig } /> );
		} );
		expect( screen.queryByText( 'Reader Profile Photos' ) ).not.toBeInTheDocument();
		expect( screen.queryByRole( 'combobox', { name: /Links/ } ) ).not.toBeInTheDocument();

		await act( async () => {
			screen.getByRole( 'button', { name: 'Save Settings' } ).click();
		} );
		const payload = saveConfig.mock.calls[ 0 ][ 0 ];
		[ 'my_account_avatar_upload', 'my_account_links_menu' ].forEach( key => expect( payload ).not.toHaveProperty( key ) );
	} );
} );

describe( 'Audience setup: sign-in settings', () => {
	beforeEach( () => {
		global.newspack_aux_data = { is_debug_mode: false };
		global.newspackAudience = {
			available_newsletter_lists: [],
			can_use_salesforce: false,
		};
	} );

	const renderWithSignIn = async ( signInConfig, props = {} ) => {
		await act( async () => {
			render(
				<Setup
					{ ...baseProps }
					config={ { ...baseProps.config, ...signInConfig } }
					signInMedia={ { logo: null, image: null } }
					{ ...props }
				/>
			);
		} );
	};

	it( 'offers the modal or the page, and no images while the modal is chosen', async () => {
		await renderWithSignIn( { sign_in_display: 'modal' } );
		expect( screen.getByRole( 'radio', { name: 'Modal' } ) ).toBeChecked();
		expect( screen.getByRole( 'radio', { name: 'Page' } ) ).not.toBeChecked();
		expect( screen.queryByRole( 'button', { name: 'Upload Logo' } ) ).not.toBeInTheDocument();
		expect( screen.queryByRole( 'button', { name: 'Upload Image' } ) ).not.toBeInTheDocument();
	} );

	it( 'offers a logo and an image for the page', async () => {
		await renderWithSignIn( { sign_in_display: 'page', sign_in_logo: 0, sign_in_image: 0 } );
		expect( screen.getByRole( 'button', { name: 'Upload Logo' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'Upload Image' } ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'radio', { name: 'Left' } ) ).not.toBeInTheDocument();
	} );

	it( 'offers the image position once an image is set', async () => {
		const image = { id: 12, url: 'https://example.test/image.jpg' };
		await renderWithSignIn(
			{ sign_in_display: 'page', sign_in_image: 12, sign_in_image_position: 'left' },
			{ signInMedia: { logo: null, image } }
		);
		expect( screen.getByRole( 'button', { name: 'Remove Image' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'radio', { name: 'Left' } ) ).toBeChecked();
		expect( screen.getByRole( 'radio', { name: 'Right' } ) ).not.toBeChecked();
	} );

	it( 'saves all four settings', async () => {
		const saveConfig = jest.fn();
		const signInConfig = { sign_in_display: 'page', sign_in_logo: 7, sign_in_image: 12, sign_in_image_position: 'left' };
		await renderWithSignIn( signInConfig, { saveConfig } );

		await act( async () => {
			screen.getByRole( 'button', { name: 'Save Settings' } ).click();
		} );
		expect( saveConfig.mock.calls[ 0 ][ 0 ] ).toEqual( expect.objectContaining( signInConfig ) );
	} );
} );

describe( 'Sign-in settings: images', () => {
	const pageConfig = { sign_in_display: 'page', sign_in_logo: 0, sign_in_image: 12, sign_in_image_position: 'right' };

	afterEach( () => {
		delete global.wp;
	} );

	it( 'stores the chosen attachment id', () => {
		const updateConfig = jest.fn();
		global.wp = {
			media: () => {
				let onSelect;
				return {
					on: ( event, handler ) => {
						onSelect = handler;
					},
					open: () => onSelect(),
					state: () => ( { get: () => ( { first: () => ( { toJSON: () => ( { id: 34, url: 'https://example.test/logo.png' } ) } ) } ) } ),
				};
			},
		};
		render( <SignInSettings config={ pageConfig } updateConfig={ updateConfig } media={ { logo: null, image: null } } /> );
		act( () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Upload Logo' } ) );
		} );
		expect( updateConfig ).toHaveBeenCalledWith( 'sign_in_logo', 34 );
		expect( screen.getByRole( 'button', { name: 'Remove Logo' } ) ).toBeInTheDocument();
	} );

	it( 'stores 0 and hides the image position when the image is removed', () => {
		const updateConfig = jest.fn();
		const image = { id: 12, url: 'https://example.test/image.jpg' };
		render( <SignInSettings config={ pageConfig } updateConfig={ updateConfig } media={ { logo: null, image } } /> );
		expect( screen.getByRole( 'radio', { name: 'Left' } ) ).toBeInTheDocument();
		act( () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Remove Image' } ) );
		} );
		expect( updateConfig ).toHaveBeenCalledWith( 'sign_in_image', 0 );
		expect( screen.queryByRole( 'radio', { name: 'Left' } ) ).not.toBeInTheDocument();
	} );

	it( 'hides the image position when the saved image no longer exists', () => {
		render( <SignInSettings config={ pageConfig } updateConfig={ jest.fn() } media={ { logo: null, image: null } } /> );
		expect( screen.getByRole( 'button', { name: 'Upload Image' } ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'radio', { name: 'Left' } ) ).not.toBeInTheDocument();
	} );
} );
