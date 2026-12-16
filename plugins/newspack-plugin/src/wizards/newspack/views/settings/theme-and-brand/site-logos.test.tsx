/**
 * External dependencies
 */
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import SiteLogos from './site-logos';
import selectImage from '../../../../../shared/logos/select-image';

jest.mock( '../../../../../shared/logos/select-image' );
jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

const logo = { id: 1, url: 'logo.png', width: 400, height: 100 };
const icon = { id: 3, url: 'icon.png', width: 64, height: 64 };

const openMenu = ( name: string ) => fireEvent.click( screen.getByRole( 'button', { name: `Actions for ${ name }` } ) );

describe( 'SiteLogos', () => {
	const onUpdate = jest.fn();

	beforeEach( () => {
		jest.clearAllMocks();
		( selectImage as jest.Mock ).mockImplementation( onSelect => onSelect( icon ) );
	} );

	it( 'says which logo an empty one shows', () => {
		render( <SiteLogos themeMods={ { custom_logo: logo, newspack_logo_reversed: '' } } onUpdate={ onUpdate } /> );
		expect( screen.getByRole( 'img', { name: 'Logo' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'img', { name: 'Logo, reversed, not set, shows Logo' } ) ).toBeInTheDocument();
	} );

	it( 'uploads to the setting of the logo', () => {
		render( <SiteLogos themeMods={ { custom_logo: logo } } onUpdate={ onUpdate } /> );
		openMenu( 'Logo, reversed' );
		fireEvent.click( screen.getByRole( 'menuitem', { name: 'Upload' } ) );
		expect( onUpdate ).toHaveBeenCalledWith( { newspack_logo_reversed: icon } );
	} );

	it( 'offers no way to remove the main logo', () => {
		render( <SiteLogos themeMods={ { custom_logo: logo } } onUpdate={ onUpdate } /> );
		openMenu( 'Logo' );
		expect( screen.getByRole( 'menuitem', { name: 'Replace' } ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'menuitem', { name: 'Remove' } ) ).not.toBeInTheDocument();
	} );

	it( 'removes the main logo where it is optional, as for a brand', () => {
		render( <SiteLogos isLogoOptional themeMods={ { custom_logo: logo } } onUpdate={ onUpdate } /> );
		openMenu( 'Logo' );
		fireEvent.click( screen.getByRole( 'menuitem', { name: 'Remove' } ) );
		fireEvent.click( within( screen.getByRole( 'dialog' ) ).getByRole( 'button', { name: 'Remove' } ) );
		expect( onUpdate ).toHaveBeenCalledWith( { custom_logo: null } );
	} );

	it( 'adds an alt logo, and takes it away without asking while it is empty', async () => {
		render( <SiteLogos themeMods={ { custom_logo: logo } } onUpdate={ onUpdate } /> );
		expect( screen.queryByText( /Alt logo/ ) ).not.toBeInTheDocument();
		fireEvent.click( screen.getByRole( 'button', { name: 'Add alt logo' } ) );
		expect( screen.getByText( 'Alt logo (not set)' ) ).toBeInTheDocument();
		await waitFor( () => expect( screen.getByRole( 'button', { name: 'Actions for Alt logo' } ) ).toHaveFocus() );
		fireEvent.click( screen.getByRole( 'button', { name: 'Remove alt logo' } ) );
		expect( screen.queryByText( 'Alt logo (not set)' ) ).not.toBeInTheDocument();
		await waitFor( () => expect( screen.getByRole( 'button', { name: 'Add alt logo' } ) ).toHaveFocus() );
		expect( onUpdate ).not.toHaveBeenCalled();
	} );

	it( 'asks before it removes both alt logos', () => {
		render( <SiteLogos themeMods={ { custom_logo: logo, newspack_logo_alt: icon } } onUpdate={ onUpdate } /> );
		fireEvent.click( screen.getByRole( 'button', { name: 'Remove alt logo' } ) );
		expect( onUpdate ).not.toHaveBeenCalled();
		fireEvent.click( within( screen.getByRole( 'dialog' ) ).getByRole( 'button', { name: 'Remove' } ) );
		expect( onUpdate ).toHaveBeenCalledWith( { newspack_logo_alt: null, newspack_logo_alt_reversed: null } );
	} );
} );
