/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import metadata from './block.json';
import deprecated from './deprecated';
import Edit from './edit';

// The block editor package can't load in this suite, so these stand in for the
// parts the editor view uses. The shadow helper returns what core's returns.
jest.mock( '@wordpress/block-editor', () => ( {
	InspectorControls: () => null,
	RichText: ( { style, value } ) => <button style={ style }>{ value }</button>,
	useBlockProps: () => ( { style: {} } ),
	__experimentalUseBorderProps: () => ( {} ),
	__experimentalUseColorProps: () => ( {} ),
	__experimentalGetSpacingClassesAndStyles: () => ( {} ),
	__experimentalGetShadowClassesAndStyles: ( { style } ) => ( { style: { boxShadow: style?.shadow } } ),
} ) );

describe( 'Checkout Button shadow support', () => {
	beforeAll( () => {
		window.newspack_blocks_data = {};
	} );

	// The editor draws the shadow on the button, the way the front end does, so
	// the block wrapper must not get it too.
	it( 'keeps the shadow off the block wrapper', () => {
		expect( metadata.supports.shadow ).toEqual( { __experimentalSkipSerialization: true } );
	} );

	// With the wrapper's shadow off, the button is the only place left to show it.
	it( 'draws the shadow on the button in the editor', () => {
		render( <Edit attributes={ { text: 'Subscribe', style: { shadow: '6px 6px 0px #000000' } } } setAttributes={ jest.fn() } /> );
		expect( screen.getByRole( 'button', { name: 'Subscribe' } ) ).toHaveStyle( { boxShadow: '6px 6px 0px #000000' } );
	} );

	// Content saved with the old markup has the shadow on the wrapper. The
	// deprecation must still put it there, or that content fails validation.
	it( 'keeps the shadow on the wrapper for content saved with the old markup', () => {
		const [ v1 ] = deprecated;
		expect( v1.supports.shadow ).toBe( true );
		expect( v1.supports.color ).toEqual( metadata.supports.color );
	} );
} );
