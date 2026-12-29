/**
 * WordPress dependencies
 */
import { registerBlockType, unregisterBlockType } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import { addDarkAttribute, getColorRowSupport, readColorRowSupport } from './block-support';

describe( 'readColorRowSupport', () => {
	it( 'is null without color support and for Cover', () => {
		expect( readColorRowSupport( 'core/image', undefined, undefined ) ).toBeNull();
		expect( readColorRowSupport( 'core/cover', { text: true, background: false }, undefined ) ).toBeNull();
	} );

	it( 'is null when the block paints its colors on an inner element', () => {
		expect( readColorRowSupport( 'core/search', { gradients: true, __experimentalSkipSerialization: true }, undefined ) ).toBeNull();
		expect( readColorRowSupport( 'core/calendar', { __experimentalSkipSerialization: [ 'text', 'background' ] }, undefined ) ).toBeNull();
	} );

	it( 'covers Button', () => {
		const skip = { __experimentalSkipSerialization: true };
		expect( readColorRowSupport( 'core/button', { ...skip, gradients: true }, { ...skip, gradient: true } ) ).toMatchObject( {
			text: true,
			background: true,
			gradient: true,
		} );
	} );

	it( 'covers a block that opts in as a button', () => {
		const color = { gradients: true, __experimentalSkipSerialization: true };
		const background = { gradient: true, __experimentalSkipSerialization: true };
		expect( readColorRowSupport( 'newspack/button', color, background, 'button' ) ).toEqual(
			readColorRowSupport( 'core/button', color, background )
		);
		expect( readColorRowSupport( 'newspack/button', color, background, 'button' ) ).not.toBeNull();
		expect( readColorRowSupport( 'newspack/button', color, background, true ) ).toBeNull();
		expect( readColorRowSupport( 'newspack/button', undefined, undefined, 'button' ) ).toBeNull();
	} );

	it( 'follows what the block supports', () => {
		expect( readColorRowSupport( 'core/buttons', { text: false, gradients: true }, { gradient: true } ) ).toMatchObject( {
			text: false,
			background: true,
			gradient: true,
			textGradient: false,
		} );
		expect( readColorRowSupport( 'core/heading', { gradients: true }, { gradient: true, backgroundClip: true } ).textGradient ).toBe( true );
		expect( readColorRowSupport( 'core/audio', { text: false, background: false, link: true }, undefined ) ).toBeNull();
	} );
} );

describe( 'getColorRowSupport', () => {
	const register = ( name, supports ) =>
		registerBlockType( name, {
			apiVersion: 3,
			title: 'Test button',
			category: 'design',
			supports: { color: { __experimentalSkipSerialization: true }, ...supports },
			save: () => null,
		} );

	afterEach( () => {
		[ 'newspack-test/button', 'newspack-test/plain' ].forEach( unregisterBlockType );
	} );

	it( 'reads the opt-in from the registered block', () => {
		register( 'newspack-test/button', { newspackDarkColors: 'button' } );
		register( 'newspack-test/plain' );
		expect( getColorRowSupport( 'newspack-test/button' ) ).toMatchObject( { text: true, background: true } );
		expect( getColorRowSupport( 'newspack-test/plain' ) ).toBeNull();
	} );
} );

describe( 'addDarkAttribute', () => {
	it( 'adds the attribute to blocks with color support only', () => {
		const attributes = { url: { type: 'string' } };
		expect( addDarkAttribute( { supports: { color: true }, attributes } ).attributes ).toEqual( {
			...attributes,
			newspackDark: { type: 'object' },
		} );
		const settings = { supports: {}, attributes };
		expect( addDarkAttribute( settings ) ).toBe( settings );
	} );

	it( 'keeps a definition the block has already', () => {
		const attributes = { newspackDark: { type: 'object', default: { text: '#fff' } } };
		expect( addDarkAttribute( { supports: { color: true }, attributes } ).attributes ).toEqual( attributes );
	} );
} );
