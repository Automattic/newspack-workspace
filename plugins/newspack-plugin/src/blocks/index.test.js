/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';

jest.mock( '@wordpress/blocks', () => ( { registerBlockType: jest.fn() } ) );

const OTHER_BLOCKS = [
	'correction-box',
	'correction-item',
	'avatar',
	'byline',
	'featured-image-caption',
	'author-profile-social',
	'author-social-link',
	'collections',
	'content-gate/countdown',
	'content-gate/countdown-box',
	'copyright',
	'overlay-menu',
	'overlay-menu/trigger',
	'overlay-menu/panel',
	'overlay-search',
	'color-scheme-switch',
	'comments-panel',
	'comments-panel/trigger',
	'comments-panel/content',
	'responsive-container',
	'responsive-container/breakpoint',
	'site-logo',
];

// Only the registration rules are under test, so every block is a stand-in.
beforeAll( () => {
	[ 'reader-registration', 'my-account-button' ].forEach( block => jest.doMock( `./${ block }`, () => ( { name: `newspack/${ block }` } ) ) );
	[ ...OTHER_BLOCKS, 'core-image', 'core-post-date', 'site-logo/core-site-logo' ].forEach( block => jest.doMock( `./${ block }`, () => ( {} ) ) );
} );

afterAll( () => {
	delete window.newspack_blocks;
} );

/**
 * Names of the blocks the editor script registers.
 *
 * @param {Object} data Data the server gives the script.
 * @return {string[]} Block names.
 */
const getRegisteredBlocks = data => {
	registerBlockType.mockClear();
	window.newspack_blocks = { is_block_theme: '1', ...data };
	jest.isolateModules( () => {
		jest.doMock( '@wordpress/blocks', () => ( { registerBlockType } ) );
		require( './index' );
	} );
	return registerBlockType.mock.calls.map( ( [ block ] ) => block.name );
};

describe( 'block registration', () => {
	it( "registers the My Account button by the site's My Account, not by Reader Activation", () => {
		const blocks = getRegisteredBlocks( { has_reader_activation: '', has_newspack_account: '1' } );
		expect( blocks ).toContain( 'newspack/my-account-button' );
		expect( blocks ).not.toContain( 'newspack/reader-registration' );
	} );

	it( "leaves the My Account button out on sites with WooCommerce's own My Account", () => {
		expect( getRegisteredBlocks( { has_reader_activation: '', has_newspack_account: '' } ) ).not.toContain( 'newspack/my-account-button' );
	} );

	it( 'leaves the My Account button out on classic themes', () => {
		expect( getRegisteredBlocks( { has_reader_activation: '1', has_newspack_account: '1', is_block_theme: '' } ) ).not.toContain(
			'newspack/my-account-button'
		);
	} );
} );
