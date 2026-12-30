/**
 * Internal dependencies
 */
import metadata from './block.json';
import deprecated from './deprecated';

// The block editor package can't load in this suite, and only the supports
// settings are under test here.
jest.mock( '@wordpress/block-editor', () => ( {} ) );

describe( 'Checkout Button shadow support', () => {
	// The editor draws the shadow on the button, the way the front end does, so
	// the block wrapper must not get it too.
	it( 'keeps the shadow off the block wrapper', () => {
		expect( metadata.supports.shadow ).toEqual( { __experimentalSkipSerialization: true } );
	} );

	// Content saved with the old markup has the shadow on the wrapper. The
	// deprecation must still put it there, or that content fails validation.
	it( 'keeps the shadow on the wrapper for content saved with the old markup', () => {
		const [ v1 ] = deprecated;
		expect( v1.supports.shadow ).toBe( true );
		expect( v1.supports.color ).toEqual( metadata.supports.color );
	} );
} );
