import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import { dispatch } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import LocalListModal from './local-list-modal';
import * as extensions from '../../../wizard-bridge/extensions';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '../../../wizard-bridge/extensions', () => ( {
	getLocalListModalExtensions: jest.fn( () => [] ),
} ) );

describe( 'LocalListModal', () => {
	beforeEach( () => {
		apiFetch.mockReset();
		extensions.getLocalListModalExtensions.mockReturnValue( [] );
	} );

	it( 'passes the saved list and mode to onSaved on create', async () => {
		const saved = { db_id: 42, title: 'New list', description: '', type: 'local' };
		apiFetch.mockImplementation( opts => {
			if ( opts.path === '/newspack-newsletters/v1/lists/audiences' ) {
				return Promise.resolve( { audiences: [], audience_label: 'List', help_before_save: '' } );
			}
			return Promise.resolve( saved );
		} );
		const onSaved = jest.fn();
		const onClose = jest.fn();
		render( <LocalListModal list={ null } onClose={ onClose } onSaved={ onSaved } /> );
		await waitFor( () => expect( screen.getByLabelText( /List title/ ) ).toBeInTheDocument() );
		fireEvent.change( screen.getByLabelText( /List title/ ), { target: { value: 'New list' } } );
		fireEvent.click( screen.getByRole( 'button', { name: /^Add list$/ } ) );
		await waitFor( () => expect( onSaved ).toHaveBeenCalled() );
		expect( onSaved ).toHaveBeenCalledWith( { list: saved, mode: 'add', kind: 'local' } );
	} );

	it( 'passes the saved list and mode to onSaved on edit', async () => {
		const list = { db_id: 9, title: 'Existing', description: '', audience: '', type: 'local' };
		const saved = { ...list, title: 'Renamed' };
		apiFetch.mockImplementation( opts => {
			if ( opts.path === '/newspack-newsletters/v1/lists/audiences' ) {
				return Promise.resolve( { audiences: [], audience_label: 'List', help_before_save: '' } );
			}
			return Promise.resolve( saved );
		} );
		const onSaved = jest.fn();
		render( <LocalListModal list={ list } onClose={ jest.fn() } onSaved={ onSaved } /> );
		await waitFor( () => expect( screen.getByLabelText( /List title/ ) ).toBeInTheDocument() );
		fireEvent.change( screen.getByLabelText( /List title/ ), { target: { value: 'Renamed' } } );
		fireEvent.click( screen.getByRole( 'button', { name: /^Save changes$/ } ) );
		await waitFor( () => expect( onSaved ).toHaveBeenCalled() );
		expect( onSaved ).toHaveBeenCalledWith( { list: saved, mode: 'edit', kind: 'local' } );
	} );
} );

describe( 'LocalListModal — ESP mode', () => {
	beforeEach( () => {
		apiFetch.mockReset();
		extensions.getLocalListModalExtensions.mockReturnValue( [] );
	} );

	it( 'submits to PATCH /lists/{db_id} with title + description (no audience)', async () => {
		const list = { db_id: 17, title: 'Newsletter A', description: 'old desc', type: 'remote' };
		const saved = { ...list, title: 'Newsletter A — renamed', description: 'fresh desc' };
		apiFetch.mockResolvedValue( saved );

		const onSaved = jest.fn();
		const onClose = jest.fn();
		render( <LocalListModal list={ list } kind="esp" onClose={ onClose } onSaved={ onSaved } /> );

		expect( screen.getByText( /Edit subscription list/ ) ).toBeInTheDocument();

		fireEvent.change( screen.getByLabelText( /List title/ ), { target: { value: 'Newsletter A — renamed' } } );
		fireEvent.change( screen.getByLabelText( /List description/ ), { target: { value: 'fresh desc' } } );
		fireEvent.click( screen.getByRole( 'button', { name: /^Save changes$/ } ) );

		await waitFor( () => expect( onSaved ).toHaveBeenCalled() );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/newspack-newsletters/v1/lists/17',
			method: 'PATCH',
			data: { title: 'Newsletter A — renamed', description: 'fresh desc', category: '', frequency: '', section_id: 0, image_id: 0 },
		} );
		expect( onSaved ).toHaveBeenCalledWith( { list: saved, mode: 'edit', kind: 'esp' } );
		expect( onClose ).toHaveBeenCalled();
	} );

	it( 'sends category, frequency, the chosen section and image with the PATCH and offers image actions', async () => {
		const list = {
			db_id: 17,
			title: 'A',
			description: '',
			category: 'Local',
			frequency: 'Weekly',
			section_id: 3,
			image_id: 5,
			image_url: 'http://x/a.jpg',
		};
		apiFetch.mockImplementation( opts =>
			Promise.resolve(
				opts.path === '/newspack-newsletters/v1/lists/sections'
					? [
							{ id: 3, name: 'News', description: '', order: 1 },
							{ id: 4, name: 'Sports', description: '', order: 2 },
					  ]
					: list
			)
		);
		render( <LocalListModal list={ list } kind="esp" onClose={ jest.fn() } onSaved={ jest.fn() } /> );

		expect( await screen.findByLabelText( /Frequency/ ) ).toHaveValue( 'Weekly' );
		expect( screen.getByLabelText( /^Category$/ ) ).toHaveValue( 'Local' );
		await screen.findByRole( 'option', { name: 'Sports' } );
		expect( screen.getByLabelText( /^Section$/ ) ).toHaveValue( '3' );
		expect( screen.getByRole( 'option', { name: 'No section' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: /^Replace Image$/ } ) ).toBeInTheDocument();

		fireEvent.change( screen.getByLabelText( /^Category$/ ), { target: { value: ' Politics ' } } );
		fireEvent.change( screen.getByLabelText( /Frequency/ ), { target: { value: ' Daily ' } } );
		fireEvent.change( screen.getByLabelText( /^Section$/ ), { target: { value: '4' } } );
		fireEvent.click( screen.getByRole( 'button', { name: /^Remove Image$/ } ) );
		expect( screen.getByRole( 'button', { name: /^Upload Image$/ } ) ).toBeInTheDocument();
		fireEvent.click( screen.getByRole( 'button', { name: /^Save changes$/ } ) );

		await waitFor( () =>
			expect( apiFetch ).toHaveBeenCalledWith( {
				path: '/newspack-newsletters/v1/lists/17',
				method: 'PATCH',
				data: { title: 'A', description: '', category: 'Politics', frequency: 'Daily', section_id: 4, image_id: 0 },
			} )
		);
	} );

	it( 'keeps the section picker disabled until the sections load, and the list in its section when they fail', async () => {
		const list = { db_id: 17, title: 'A', description: '', frequency: '', section_id: 3, image_id: 0 };
		let failSections;
		apiFetch.mockImplementation( opts =>
			opts.path === '/newspack-newsletters/v1/lists/sections'
				? new Promise( ( resolve, reject ) => {
						failSections = reject;
				  } )
				: Promise.resolve( list )
		);
		render( <LocalListModal list={ list } kind="esp" onClose={ jest.fn() } onSaved={ jest.fn() } /> );

		await screen.findByLabelText( /Frequency/ );
		expect( screen.getByLabelText( /^Section$/ ) ).toBeDisabled();
		expect( screen.queryByRole( 'option', { name: 'No section' } ) ).not.toBeInTheDocument();

		failSections( { message: 'Sections are unavailable.' } );
		await screen.findByRole( 'option', { name: 'Couldn’t load the sections' } );
		expect( screen.getByLabelText( /^Section$/ ) ).toBeDisabled();

		fireEvent.click( screen.getByRole( 'button', { name: /^Save changes$/ } ) );
		await waitFor( () =>
			expect( apiFetch ).toHaveBeenCalledWith(
				expect.objectContaining( { method: 'PATCH', data: expect.objectContaining( { section_id: 3 } ) } )
			)
		);
	} );

	it( 'never fetches the audiences endpoint in ESP mode', async () => {
		apiFetch.mockResolvedValue( { db_id: 17, title: 'X' } );
		render( <LocalListModal list={ { db_id: 17, title: 'X', description: '' } } kind="esp" onClose={ jest.fn() } onSaved={ jest.fn() } /> );
		await waitFor( () => expect( screen.getByText( /Edit subscription list/ ) ).toBeInTheDocument() );
		const audiencesCall = apiFetch.mock.calls.find( call => call[ 0 ]?.path === '/newspack-newsletters/v1/lists/audiences' );
		expect( audiencesCall ).toBeUndefined();
	} );

	it( 'queries the registry with kind=esp so local-only extensions are filtered out', async () => {
		apiFetch.mockResolvedValue( { db_id: 17, title: 'X' } );
		render( <LocalListModal list={ { db_id: 17, title: 'X', description: '' } } kind="esp" onClose={ jest.fn() } onSaved={ jest.fn() } /> );
		await waitFor( () => expect( screen.getByText( /Edit subscription list/ ) ).toBeInTheDocument() );
		expect( extensions.getLocalListModalExtensions ).toHaveBeenCalledWith( 'esp' );
	} );

	it( 'surfaces the ESP-specific fallback error when the PATCH fails', async () => {
		apiFetch.mockRejectedValue( new Error( '' ) );
		render( <LocalListModal list={ { db_id: 17, title: 'X', description: '' } } kind="esp" onClose={ jest.fn() } onSaved={ jest.fn() } /> );
		fireEvent.click( screen.getByRole( 'button', { name: /^Save changes$/ } ) );
		await waitFor( () =>
			expect(
				// Scope to the notice — wp's a11y-speak live region mirrors the same text into another node.
				document.querySelector( '.components-notice__content' )
			).toHaveTextContent( /Could not update subscription list/ )
		);
	} );
} );

describe( 'LocalListModal — extensions', () => {
	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockImplementation( opts => {
			if ( opts.path === '/newspack-newsletters/v1/lists/audiences' ) {
				return Promise.resolve( { audiences: [], audience_label: 'List', help_before_save: '' } );
			}
			return Promise.resolve( { db_id: 1 } );
		} );
		extensions.getLocalListModalExtensions.mockReturnValue( [] );
	} );

	it( 'renders extension JSX after the built-in fields, in registration order', async () => {
		extensions.getLocalListModalExtensions.mockReturnValue( [
			{ render: () => <span data-testid="ext-a">A</span> },
			{ render: () => <span data-testid="ext-b">B</span> },
		] );
		render( <LocalListModal list={ null } onClose={ jest.fn() } onSaved={ jest.fn() } /> );
		await waitFor( () => expect( screen.getByTestId( 'ext-a' ) ).toBeInTheDocument() );
		expect( screen.getByTestId( 'ext-b' ) ).toBeInTheDocument();
	} );

	it( 'awaits extension onSave callbacks after a successful POST and includes their rejections in error notices', async () => {
		const createErrorNotice = jest.fn();
		jest.spyOn( dispatch( noticesStore ), 'createErrorNotice' ).mockImplementation( createErrorNotice );

		const onSaveResolved = jest.fn().mockResolvedValue( undefined );
		const onSaveRejected = jest.fn().mockRejectedValue( new Error( 'image upload failed' ) );

		extensions.getLocalListModalExtensions.mockReturnValue( [
			{ render: () => null, onSave: onSaveResolved },
			{ render: () => null, onSave: onSaveRejected },
		] );

		const onSaved = jest.fn();
		const onClose = jest.fn();
		render( <LocalListModal list={ null } onClose={ onClose } onSaved={ onSaved } /> );
		await waitFor( () => expect( screen.getByLabelText( /List title/ ) ).toBeInTheDocument() );
		fireEvent.change( screen.getByLabelText( /List title/ ), { target: { value: 'X' } } );
		fireEvent.click( screen.getByRole( 'button', { name: /^Add list$/ } ) );

		await waitFor( () => expect( onSaved ).toHaveBeenCalled() );
		expect( onSaveResolved ).toHaveBeenCalled();
		expect( onSaveRejected ).toHaveBeenCalled();
		expect( createErrorNotice ).toHaveBeenCalledWith(
			expect.stringContaining( 'image upload failed' ),
			expect.objectContaining( { type: 'snackbar' } )
		);
		// Rejection does not block close.
		expect( onClose ).toHaveBeenCalled();
	} );

	it( 'treats a synchronous throw inside an extension onSave as a rejection, not a list-save failure', async () => {
		const createErrorNotice = jest.fn();
		jest.spyOn( dispatch( noticesStore ), 'createErrorNotice' ).mockImplementation( createErrorNotice );

		const onSaveSyncThrow = jest.fn( () => {
			throw new Error( 'extension blew up sync' );
		} );

		extensions.getLocalListModalExtensions.mockReturnValue( [ { render: () => null, onSave: onSaveSyncThrow } ] );

		const onSaved = jest.fn();
		const onClose = jest.fn();
		render( <LocalListModal list={ null } onClose={ onClose } onSaved={ onSaved } /> );
		await waitFor( () => expect( screen.getByLabelText( /List title/ ) ).toBeInTheDocument() );
		fireEvent.change( screen.getByLabelText( /List title/ ), { target: { value: 'Y' } } );
		fireEvent.click( screen.getByRole( 'button', { name: /^Add list$/ } ) );

		await waitFor( () => expect( onSaved ).toHaveBeenCalled() );
		expect( onSaveSyncThrow ).toHaveBeenCalled();
		expect( createErrorNotice ).toHaveBeenCalledWith(
			expect.stringContaining( 'extension blew up sync' ),
			expect.objectContaining( { type: 'snackbar' } )
		);
		expect( onClose ).toHaveBeenCalled();
		expect( screen.queryByText( /Could not (create|update) local list/ ) ).not.toBeInTheDocument();
	} );

	it( 'runs extensions registered after the modal mounted', async () => {
		const onSave = jest.fn().mockResolvedValue( undefined );
		// Modal mounts with no extensions.
		extensions.getLocalListModalExtensions.mockReturnValue( [] );
		render( <LocalListModal list={ null } onClose={ jest.fn() } onSaved={ jest.fn() } /> );
		await waitFor( () => expect( screen.getByLabelText( /List title/ ) ).toBeInTheDocument() );
		// Late registration — modal must read the registry at submit time.
		extensions.getLocalListModalExtensions.mockReturnValue( [ { render: () => null, onSave } ] );
		fireEvent.change( screen.getByLabelText( /List title/ ), { target: { value: 'Z' } } );
		fireEvent.click( screen.getByRole( 'button', { name: /^Add list$/ } ) );
		await waitFor( () => expect( onSave ).toHaveBeenCalled() );
	} );
} );
