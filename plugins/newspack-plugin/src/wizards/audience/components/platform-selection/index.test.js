import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

import PlatformSelection, { OPTIONS, PLATFORM_PLUGINS } from './';

// The platform choice saves through the wizard store; any non-empty response counts as saved.
jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn( () => Promise.resolve( { platform_data: { platform: 'nrh' } } ) ),
} ) );

describe( 'PlatformSelection mapping', () => {
	it( 'offers the three platforms in order', () => {
		expect( OPTIONS.map( o => o.value ) ).toEqual( [ 'wc', 'nrh', 'other' ] );
	} );

	it( 'labels the nrh platform as RevEngine', () => {
		expect( OPTIONS.find( o => o.value === 'nrh' ).title ).toBe( 'RevEngine' );
	} );

	it( 'maps each platform to its required plugins', () => {
		expect( PLATFORM_PLUGINS.wc ).toEqual( [ 'woocommerce', 'woocommerce-subscriptions' ] );
		expect( PLATFORM_PLUGINS.nrh ).toEqual( [] );
		expect( PLATFORM_PLUGINS.other ).toEqual( [] );
	} );
} );

describe( 'choosing a platform without required plugins', () => {
	it( 'waits for the enabling save before completing', async () => {
		let finishSave;
		const saveConfig = jest.fn( () => new Promise( resolve => ( finishSave = resolve ) ) );
		const onComplete = jest.fn();
		render( <PlatformSelection config={ { enabled: false } } saveConfig={ saveConfig } onComplete={ onComplete } /> );

		fireEvent.click( screen.getAllByRole( 'button', { name: 'Select' } )[ 1 ] );
		await waitFor( () => expect( saveConfig ).toHaveBeenCalledWith( { enabled: true } ) );
		await act( async () => {} );
		expect( onComplete ).not.toHaveBeenCalled();

		await act( async () => finishSave() );
		expect( onComplete ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'completes without saving when Audience Management is already on', async () => {
		const saveConfig = jest.fn();
		const onComplete = jest.fn();
		render( <PlatformSelection config={ { enabled: true } } saveConfig={ saveConfig } onComplete={ onComplete } /> );

		fireEvent.click( screen.getAllByRole( 'button', { name: 'Select' } )[ 1 ] );
		await waitFor( () => expect( onComplete ).toHaveBeenCalledTimes( 1 ) );
		expect( saveConfig ).not.toHaveBeenCalled();
	} );
} );
