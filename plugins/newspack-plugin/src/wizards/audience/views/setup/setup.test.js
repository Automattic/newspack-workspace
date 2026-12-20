/**
 * Tests for the Audience Management setup screen.
 */

/**
 * External dependencies
 */
import { act, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import Setup from './setup';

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
		expect( screen.queryByRole( 'radio', { name: 'Modal' } ) ).not.toBeInTheDocument();

		await act( async () => {
			screen.getByRole( 'button', { name: 'Save Settings' } ).click();
		} );
		const payload = saveConfig.mock.calls[ 0 ][ 0 ];
		[ 'my_account_avatar_upload', 'my_account_links_menu', 'sign_in_display', 'sign_in_logo', 'sign_in_image', 'sign_in_image_position' ].forEach(
			key => expect( payload ).not.toHaveProperty( key )
		);
	} );
} );
