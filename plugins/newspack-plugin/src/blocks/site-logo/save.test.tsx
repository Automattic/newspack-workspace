/**
 * WordPress dependencies
 */
import { createBlock, getSaveContent, parse, registerBlockType, serialize, switchToBlockType, unregisterBlockType } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import metadata from './block.json';
import save from './save';
import transforms from './transforms';

jest.mock( '@wordpress/block-editor', () => ( { useBlockProps: { save: () => ( {} ) } } ) );
jest.mock( './use-site-logos', () => ( {
	getEditorData: () => ( {
		site_name: 'The Riverbend Gazette',
		home_url: 'https://example.com/',
		logos: { logo: { id: 1, url: 'https://example.com/logo.png' } },
	} ),
} ) );

const fallback = { fallbackUrl: 'https://example.com/old.png', fallbackAlt: 'News & "views"', fallbackHref: 'https://example.com/' };

describe( 'Site Logo block markup', () => {
	beforeAll( () => {
		registerBlockType( 'core/site-logo', {
			apiVersion: 3,
			title: 'Site Logo',
			category: 'theme',
			attributes: { width: { type: 'number' }, isLink: { type: 'boolean', default: true }, linkTarget: { type: 'string', default: '_self' } },
		} );
		// eslint-disable-next-line @typescript-eslint/no-explicit-any
		registerBlockType( metadata as any, { edit: () => null, save, transforms } as any );
	} );

	afterAll( () => [ metadata.name, 'core/site-logo' ].forEach( name => unregisterBlockType( name ) ) );

	it.each( [
		[ 'nothing until a logo is known', {} ],
		[ 'a linked image', fallback ],
		[ 'a link to a new tab', { ...fallback, linkTarget: '_blank', width: 300 } ],
		[ 'an image without a link', { ...fallback, isLink: false } ],
	] )( 'stays valid when it holds %s', ( _, attributes ) => {
		const saved = serialize( createBlock( metadata.name, attributes ) );
		const [ block ] = parse( saved );
		expect( block.isValid ).toBe( true );
		expect( serialize( block ) ).toBe( saved );
	} );

	it( 'prints a plain linked image', () => {
		expect( getSaveContent( metadata.name, { ...createBlock( metadata.name ).attributes, ...fallback, width: 200 } ) ).toContain(
			'<a href="https://example.com/" rel="home"><img src="https://example.com/old.png"'
		);
	} );

	it( 'turns into core’s block and back', () => {
		const [ ours ] = switchToBlockType( createBlock( 'core/site-logo', { width: 90, isLink: false } ), metadata.name ) ?? [];
		expect( ours.attributes ).toMatchObject( { logo: 'logo', width: 90, isLink: false, fallbackUrl: 'https://example.com/logo.png' } );
		const [ core ] = switchToBlockType( ours, 'core/site-logo' ) ?? [];
		expect( core.attributes ).toEqual( { width: 90, isLink: false, linkTarget: '_self' } );
	} );
} );
