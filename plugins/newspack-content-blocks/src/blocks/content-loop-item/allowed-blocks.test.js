/**
 * Internal dependencies
 */
import { canInsertInItem } from './allowed-blocks';

const tree = {
	loop: { name: 'newspack-blocks/content-loop', parents: [], inner: [ 'heading', 'item' ] },
	empty: { name: 'newspack-blocks/content-loop', parents: [], inner: [ 'heading' ] },
	heading: { name: 'core/heading', parents: [ 'loop' ] },
	item: { name: 'newspack-blocks/content-loop-item', parents: [ 'loop' ] },
	group: { name: 'core/group', parents: [ 'loop', 'item' ] },
	elsewhere: { name: 'core/group', parents: [] },
};
const selectors = {
	getBlock: clientId =>
		tree[ clientId ]
			? { name: tree[ clientId ].name, innerBlocks: ( tree[ clientId ].inner ?? [] ).map( id => ( { name: tree[ id ].name } ) ) }
			: null,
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

	it( 'refuses a second item template in a loop', () => {
		expect( canInsertInItem( true, { name: 'newspack-blocks/content-loop-item' }, 'loop', selectors ) ).toBe( false );
		expect( canInsertInItem( true, { name: 'newspack-blocks/content-loop-item' }, 'empty', selectors ) ).toBe( true );
	} );
} );
