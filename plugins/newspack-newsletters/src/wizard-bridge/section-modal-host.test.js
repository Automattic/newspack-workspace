import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import SectionModalHost from './section-modal-host';
import { EVENTS } from './events';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const dispatchEvent = ( name, detail ) => {
	act( () => {
		document.dispatchEvent( new CustomEvent( name, { detail } ) );
	} );
};

const listenFor = name => {
	const listener = jest.fn();
	document.addEventListener( name, listener );
	return listener;
};

describe( 'SectionModalHost', () => {
	beforeEach( () => {
		apiFetch.mockReset();
	} );

	it( 'creates a section and reports it to the wizard', async () => {
		apiFetch.mockResolvedValue( { id: 9, name: 'Sports', description: 'Scores.', order: 1 } );
		const saved = listenFor( EVENTS.SECTION_SAVED );
		render( <SectionModalHost /> );

		dispatchEvent( EVENTS.OPEN_SECTION_MODAL, {} );
		fireEvent.change( screen.getByLabelText( 'Name' ), { target: { value: ' Sports ' } } );
		fireEvent.change( screen.getByLabelText( 'Description' ), { target: { value: 'Scores.' } } );
		fireEvent.click( screen.getByRole( 'button', { name: 'Add Section' } ) );

		await waitFor( () => expect( saved ).toHaveBeenCalled() );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/newspack-newsletters/v1/lists/sections',
			method: 'POST',
			data: { name: 'Sports', description: 'Scores.' },
		} );
		expect( saved.mock.calls[ 0 ][ 0 ].detail ).toEqual( { section: expect.objectContaining( { id: 9 } ), mode: 'add' } );
		expect( screen.queryByLabelText( 'Name' ) ).not.toBeInTheDocument();
		document.removeEventListener( EVENTS.SECTION_SAVED, saved );
	} );

	it( 'edits the section it is given', async () => {
		apiFetch.mockResolvedValue( { id: 4, name: 'Food and drink', description: '', order: 1 } );
		render( <SectionModalHost /> );

		dispatchEvent( EVENTS.OPEN_SECTION_MODAL, { section: { id: 4, name: 'Food', description: 'Recipes.', order: 1 } } );
		expect( screen.getByLabelText( 'Description' ) ).toHaveValue( 'Recipes.' );
		fireEvent.change( screen.getByLabelText( 'Name' ), { target: { value: 'Food and drink' } } );
		fireEvent.click( screen.getByRole( 'button', { name: 'Save' } ) );

		await waitFor( () =>
			expect( apiFetch ).toHaveBeenCalledWith( {
				path: '/newspack-newsletters/v1/lists/sections/4',
				method: 'PATCH',
				data: { name: 'Food and drink', description: 'Recipes.' },
			} )
		);
	} );

	it( 'keeps the modal open with the reason when a save fails', async () => {
		apiFetch.mockRejectedValue( { message: 'A section with this name already exists. Enter a different name.' } );
		render( <SectionModalHost /> );

		dispatchEvent( EVENTS.OPEN_SECTION_MODAL, {} );
		fireEvent.change( screen.getByLabelText( 'Name' ), { target: { value: 'Sports' } } );
		fireEvent.click( screen.getByRole( 'button', { name: 'Add Section' } ) );

		expect( await screen.findByText( /already exists/, { selector: '.components-notice__content' } ) ).toBeInTheDocument();
		expect( screen.getByLabelText( 'Name' ) ).toHaveValue( 'Sports' );
	} );

	it( 'deletes a section only after confirmation, then reports it', async () => {
		apiFetch.mockResolvedValue( { deleted: true } );
		const deleted = listenFor( EVENTS.SECTION_DELETED );
		render( <SectionModalHost /> );

		dispatchEvent( EVENTS.OPEN_SECTION_CONFIRM_DELETE, { section: { id: 4, name: 'Food', description: '', order: 1 } } );
		expect( screen.getByText( /Delete “Food”\?/ ) ).toBeInTheDocument();
		expect( apiFetch ).not.toHaveBeenCalled();
		fireEvent.click( screen.getByRole( 'button', { name: 'Delete Section' } ) );

		await waitFor( () => expect( deleted ).toHaveBeenCalled() );
		expect( apiFetch ).toHaveBeenCalledWith( { path: '/newspack-newsletters/v1/lists/sections/4', method: 'DELETE' } );
		expect( deleted.mock.calls[ 0 ][ 0 ].detail ).toEqual( { sectionId: 4 } );
		document.removeEventListener( EVENTS.SECTION_DELETED, deleted );
	} );
} );
