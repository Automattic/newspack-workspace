/**
 * External dependencies
 */
import { fireEvent, isInaccessible, render, screen } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { DropdownMenu, MenuItem, Modal } from '@wordpress/components';

/**
 * Internal dependencies
 */
import WebPreview from './';

describe( 'WebPreview', () => {
	it.each( [
		[ 'its title', { title: 'Homepage' }, 'Homepage' ],
		[ 'a default name', {}, 'Preview' ],
	] )( 'opens in a dialog with %s', ( _, props, name ) => {
		render( <WebPreview url="about:blank" label="Open" { ...props } /> );
		fireEvent.click( screen.getByRole( 'button', { name: 'Open' } ) );
		expect( screen.getByRole( 'dialog', { name } ) ).toBeInTheDocument();
	} );

	const openPreview = () => {
		const opener = screen.getByRole( 'button', { name: 'Open' } );
		opener.focus();
		fireEvent.click( opener );
		return { opener, dialog: screen.getByRole( 'dialog' ) };
	};

	it( 'moves focus to the dialog and marks the page behind as unavailable', () => {
		render( <WebPreview url="about:blank" label="Open" /> );
		const { opener, dialog } = openPreview();
		expect( dialog ).toHaveFocus();
		expect( dialog ).toHaveAttribute( 'aria-modal', 'true' );
		expect( isInaccessible( opener ) ).toBe( true );
		expect( isInaccessible( dialog ) ).toBe( false );

		fireEvent.keyDown( dialog, { key: 'Escape' } );
		expect( isInaccessible( opener ) ).toBe( false );
	} );

	it( 'keeps focus in place when the page finishes loading', () => {
		const onLoad = jest.fn();
		render( <WebPreview url="about:blank" label="Open" onLoad={ onLoad } /> );
		openPreview();
		const closeButton = screen.getByRole( 'button', { name: 'Close Preview' } );
		closeButton.focus();
		fireEvent.load( screen.getByTitle( 'web-preview' ) );
		expect( onLoad ).toHaveBeenCalled();
		expect( closeButton ).toHaveFocus();
	} );

	it( 'returns focus to the dialog when it moves past the end of the preview', () => {
		render( <WebPreview url="about:blank" label="Open" /> );
		const { dialog } = openPreview();
		screen.getByRole( 'button', { name: 'Close Preview' } ).focus();
		dialog.nextElementSibling.focus();
		expect( dialog ).toHaveFocus();
	} );

	it.each( [
		[ 'Escape on the dialog', dialog => fireEvent.keyDown( dialog, { key: 'Escape' } ) ],
		[
			'Escape in the toolbar',
			() => {
				const button = screen.getByRole( 'button', { name: 'Preview Size' } );
				button.focus();
				fireEvent.keyDown( button, { key: 'Escape' } );
			},
		],
		[
			'the close button',
			() => {
				const button = screen.getByRole( 'button', { name: 'Close Preview' } );
				button.focus();
				fireEvent.click( button );
			},
		],
	] )( 'closes with %s and returns focus to the opener', ( _, dismiss ) => {
		const onClose = jest.fn();
		render( <WebPreview url="about:blank" label="Open" onClose={ onClose } /> );
		const { opener, dialog } = openPreview();
		dismiss( dialog );
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( onClose ).toHaveBeenCalledTimes( 1 );
		expect( opener ).toHaveFocus();
	} );

	it( 'returns focus to the menu button when opened from a menu item', async () => {
		render(
			<WebPreview
				url="about:blank"
				renderButton={ ( { showPreview } ) => (
					<DropdownMenu label="Actions">
						{ ( { onClose } ) => (
							<MenuItem
								onClick={ () => {
									onClose();
									showPreview();
								} }
							>
								Preview item
							</MenuItem>
						) }
					</DropdownMenu>
				) }
			/>
		);
		const toggle = screen.getByRole( 'button', { name: 'Actions' } );
		toggle.focus();
		fireEvent.click( toggle );
		const item = await screen.findByRole( 'menuitem', { name: 'Preview item' } );
		item.focus();
		fireEvent.click( item );
		const dialog = screen.getByRole( 'dialog', { name: 'Preview' } );
		expect( dialog ).toHaveFocus();
		fireEvent.keyDown( dialog, { key: 'Escape' } );
		expect( toggle ).toHaveFocus();
	} );

	it( 'closes on Escape without closing the modal it was opened from', () => {
		const onRequestClose = jest.fn();
		render(
			<Modal title="Parent" onRequestClose={ onRequestClose }>
				<WebPreview url="about:blank" label="Open" />
			</Modal>
		);
		const opener = screen.getByRole( 'button', { name: 'Open' } );
		opener.focus();
		fireEvent.click( opener );
		const dialog = screen.getByRole( 'dialog', { name: 'Preview' } );
		fireEvent.keyDown( dialog, { key: 'Escape' } );
		expect( dialog ).not.toBeInTheDocument();
		expect( onRequestClose ).not.toHaveBeenCalled();
		expect( opener ).toHaveFocus();
	} );
} );
