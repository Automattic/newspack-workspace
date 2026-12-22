/**
 * WordPress dependencies
 */
import { select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { canInsertSubtitle } from './can-insert';

jest.mock( '@wordpress/data', () => ( { select: jest.fn() } ) );

const SUBTITLE = { name: 'newspack-block-theme/article-subtitle' };

const BLOCKS = {
	group: { name: 'core/group', parents: [] },
	loop: { name: 'newspack-blocks/content-loop', parents: [] },
	item: { name: 'newspack-blocks/content-loop-item', parents: [ 'loop' ] },
	itemGroup: { name: 'core/group', parents: [ 'loop', 'item' ] },
	query: { name: 'core/query', parents: [] },
	postTemplate: { name: 'core/post-template', parents: [ 'query' ] },
	templateGroup: { name: 'core/group', parents: [ 'query', 'postTemplate' ] },
};

const selectors = {
	getBlock: clientId => BLOCKS[ clientId ] ?? null,
	getBlockParentsByBlockName: ( clientId, names ) =>
		( BLOCKS[ clientId ]?.parents ?? [] ).filter( parent => [].concat( names ).includes( BLOCKS[ parent ].name ) ),
};

const canInsert = ( rootClientId, blockType = SUBTITLE, allowed = true ) => canInsertSubtitle( allowed, blockType, rootClientId, selectors );

const setPostType = postType => select.mockReturnValue( { getCurrentPostType: () => postType } );

describe( 'canInsertSubtitle', () => {
	it.each( [ 'post', 'page', 'custom_type' ] )( 'offers the block only inside a loop in a %s', postType => {
		setPostType( postType );
		[ undefined, 'group', 'loop', 'query' ].forEach( root => expect( canInsert( root ) ).toBe( false ) );
		[ 'item', 'itemGroup', 'postTemplate', 'templateGroup' ].forEach( root => expect( canInsert( root ) ).toBe( true ) );
	} );

	it.each( [ 'wp_template', 'wp_template_part', 'wp_block' ] )( 'offers the block anywhere in a %s', postType => {
		setPostType( postType );
		[ undefined, 'group', 'item' ].forEach( root => expect( canInsert( root ) ).toBe( true ) );
	} );

	it( 'offers the block only inside a loop in an editor without the post store', () => {
		select.mockReturnValue( undefined );
		expect( canInsert( undefined ) ).toBe( false );
		expect( canInsert( 'item' ) ).toBe( true );
	} );

	it( 'leaves other blocks alone', () => {
		setPostType( 'post' );
		expect( canInsert( undefined, { name: 'core/paragraph' } ) ).toBe( true );
	} );

	it( 'never allows what was already refused', () => {
		setPostType( 'wp_template' );
		expect( canInsert( 'item', SUBTITLE, false ) ).toBe( false );
	} );
} );
