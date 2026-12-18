import colors from 'newspack-colors';

jest.mock( 'newspack-colors', () => ( { __esModule: true, default: { 'primary-400': '#3366ff' } } ) );

jest.mock( '@wordpress/block-editor', () => ( { InnerBlocks: { Content: () => null } } ) );
jest.mock( './edit', () => () => null );
jest.mock( '../content-loop-item/edit', () => () => null );
jest.mock( '../content-loop-category/edit', () => () => null );
jest.mock( '../content-loop-sponsor/edit', () => () => null );
jest.mock( '../content-loop-sponsor-byline/edit', () => () => null );
jest.mock( '../content-loop-tag-labels/edit', () => () => null );

describe.each( [
	'content-loop',
	'content-loop-item',
	'content-loop-category',
	'content-loop-sponsor',
	'content-loop-sponsor-byline',
	'content-loop-tag-labels',
] )( '%s block icon', dir => {
	it( 'uses the Newspack primary 400 colour', () => {
		const { settings } = require( `../${ dir }` );

		expect( settings.icon.foreground ).toBe( colors[ 'primary-400' ] );
		expect( settings.icon.src ).toBeDefined();
	} );
} );
