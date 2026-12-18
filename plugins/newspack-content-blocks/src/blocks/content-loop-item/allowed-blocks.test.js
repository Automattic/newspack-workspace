/**
 * Internal dependencies
 */
import { canInsertInItem, getItemTemplate } from './allowed-blocks';

jest.mock( '@wordpress/blocks', () => ( {
	getBlockType: name => ( [ 'core/post-title', 'core/post-date' ].includes( name ) ? { name } : undefined ),
} ) );

const tree = {
	item: { name: 'newspack-blocks/content-loop-item', parents: [ 'loop' ] },
	group: { name: 'core/group', parents: [ 'loop', 'item' ] },
	elsewhere: { name: 'core/group', parents: [] },
};
const selectors = {
	getBlock: clientId => ( tree[ clientId ] ? { name: tree[ clientId ].name } : null ),
	getBlockParentsByBlockName: ( clientId, name ) => ( tree[ clientId ]?.parents ?? [] ).filter( id => tree[ id ]?.name === name ),
};

describe( 'Content Loop v2 item allowed blocks', () => {
	beforeEach( () => {
		window.newspack_content_blocks_data = { content_loop_allowed_blocks: [ 'core/post-title', 'core/group' ] };
	} );
	afterEach( () => {
		delete window.newspack_content_blocks_data;
	} );

	it( 'allows a listed block in the item and in blocks nested inside it', () => {
		expect( canInsertInItem( true, { name: 'core/post-title' }, 'item', selectors ) ).toBe( true );
		expect( canInsertInItem( true, { name: 'core/post-title' }, 'group', selectors ) ).toBe( true );
	} );

	it( 'refuses an unlisted block in the item and in blocks nested inside it', () => {
		expect( canInsertInItem( true, { name: 'core/quote' }, 'item', selectors ) ).toBe( false );
		expect( canInsertInItem( true, { name: 'core/quote' }, 'group', selectors ) ).toBe( false );
	} );

	it( 'leaves blocks outside an item alone', () => {
		expect( canInsertInItem( true, { name: 'core/quote' }, 'elsewhere', selectors ) ).toBe( true );
		expect( canInsertInItem( true, { name: 'core/quote' }, undefined, selectors ) ).toBe( true );
	} );

	it( 'keeps a refusal made before it', () => {
		expect( canInsertInItem( false, { name: 'core/post-title' }, 'item', selectors ) ).toBe( false );
	} );

	it( 'builds the default item from registered blocks only', () => {
		window.newspack_content_blocks_data.content_loop_allowed_blocks = [ 'core/post-title', 'core/post-date', 'newspack/byline' ];
		expect( getItemTemplate().map( ( [ name ] ) => name ) ).toEqual( [ 'core/post-title', 'core/post-date' ] );
	} );

	it( "binds the default Post Date to each post's publish date", () => {
		window.newspack_content_blocks_data.content_loop_allowed_blocks = [];
		const [ , attributes ] = getItemTemplate().find( ( [ name ] ) => name === 'core/post-date' );
		expect( attributes?.metadata?.bindings?.datetime ).toEqual( { source: 'core/post-data', args: { field: 'date' } } );
	} );
} );
