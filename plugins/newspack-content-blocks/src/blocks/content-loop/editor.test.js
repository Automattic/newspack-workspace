jest.mock( '@wordpress/blocks', () => ( { registerBlockType: jest.fn() } ) );
jest.mock( '@wordpress/block-editor', () => ( { InnerBlocks: { Content: () => null } } ) );
jest.mock( './edit', () => () => null );
jest.mock( '../content-loop-item/edit', () => () => null );

const loadEditors = isEnabled => {
	window.newspack_content_blocks_data = { content_loop_v2: isEnabled };
	let registerBlockType;
	jest.isolateModules( () => {
		registerBlockType = require( '@wordpress/blocks' ).registerBlockType;
		require( './editor' );
		require( '../content-loop-item/editor' );
	} );
	return Object.fromEntries( registerBlockType.mock.calls.map( ( [ metadata ] ) => [ metadata.name, metadata ] ) );
};

describe( 'Content Loop v2 editor registration', () => {
	afterEach( () => {
		delete window.newspack_content_blocks_data;
	} );

	it( 'hides the blocks from the inserter when content_loop_v2 is false', () => {
		const registered = loadEditors( false );

		expect( Object.keys( registered ).sort() ).toEqual( [ 'newspack-blocks/content-loop', 'newspack-blocks/content-loop-item' ] );
		expect( registered[ 'newspack-blocks/content-loop' ].supports.inserter ).toBe( false );
		expect( registered[ 'newspack-blocks/content-loop-item' ].supports.inserter ).toBe( false );
	} );

	it( 'offers the parent block in the inserter when content_loop_v2 is true', () => {
		const registered = loadEditors( true );

		expect( registered[ 'newspack-blocks/content-loop' ].supports.inserter ).not.toBe( false );
	} );
} );
