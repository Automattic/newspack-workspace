/**
 * Internal dependencies
 */
import { getCounterpart, hasAltLogo, resolveSlot } from './slots';

const logo = { id: 1, url: 'logo.png' };
const reversed = { id: 2, url: 'logo-reversed.png' };
const alt = { id: 3, url: 'icon.png' };

describe( 'logo slots', () => {
	it( 'shows the closest logo that is set', () => {
		expect( resolveSlot( { logo }, 'alt-reversed' ) ).toBe( 'logo' );
		expect( resolveSlot( { 'logo-reversed': reversed }, 'logo' ) ).toBe( 'logo-reversed' );
		expect( resolveSlot( { logo, alt }, 'alt-reversed' ) ).toBe( 'alt' );
		expect( resolveSlot( { logo, 'logo-reversed': reversed, alt }, 'alt-reversed' ) ).toBe( 'logo-reversed' );
		expect( resolveSlot( { logo: null }, 'logo' ) ).toBeUndefined();
	} );

	it( 'pairs each logo with its other version', () => {
		expect( getCounterpart( 'logo' ) ).toBe( 'logo-reversed' );
		expect( getCounterpart( 'alt-reversed' ) ).toBe( 'alt' );
	} );

	it( 'knows whether either alt logo is set', () => {
		expect( hasAltLogo( { logo } ) ).toBe( false );
		expect( hasAltLogo( { 'alt-reversed': alt } ) ).toBe( true );
	} );
} );
