jest.mock( 'newspack-colors', () => ( { __esModule: true, default: { 'primary-400': '#3366ff' } } ) );
jest.mock( '@wordpress/blocks', () => ( { registerBlockType: jest.fn(), registerBlockVariation: jest.fn(), registerBlockStyle: jest.fn() } ) );
jest.mock( '@wordpress/hooks', () => ( { addFilter: jest.fn(), addAction: jest.fn() } ) );
jest.mock( '@wordpress/block-editor', () => ( { InnerBlocks: { Content: () => null } } ) );
jest.mock( './edit', () => () => null );
jest.mock( '../content-loop-item/edit', () => () => null );

const loadEditors = isEnabled => {
	window.newspack_content_blocks_data = { content_loop_v2: isEnabled };
	let blocks;
	let hooks;
	jest.isolateModules( () => {
		blocks = require( '@wordpress/blocks' );
		hooks = require( '@wordpress/hooks' );
		require( './editor' );
		require( '../content-loop-item/editor' );
	} );
	const registered = Object.fromEntries( blocks.registerBlockType.mock.calls.map( ( [ metadata ] ) => [ metadata.name, metadata ] ) );
	return { registered, blocks, hooks };
};

describe( 'Content Loop v2 editor registration', () => {
	afterEach( () => {
		delete window.newspack_content_blocks_data;
		jest.clearAllMocks();
	} );

	it( 'keeps saved v2 blocks editable when v2 is not available', () => {
		const { blocks, hooks } = loadEditors( false );

		expect( blocks.registerBlockType ).toHaveBeenCalledTimes( 2 );
		expect( blocks.registerBlockVariation ).toHaveBeenCalled();
		expect( hooks.addFilter.mock.calls.map( ( [ hook ] ) => hook ) ).toEqual(
			expect.arrayContaining( [ 'blockEditor.__unstableCanInsertBlockType', 'editor.BlockListBlock' ] )
		);
	} );

	it( 'hides the blocks from the inserter when v2 is not available', () => {
		const { registered } = loadEditors( false );

		expect( Object.keys( registered ).sort() ).toEqual( [ 'newspack-blocks/content-loop', 'newspack-blocks/content-loop-item' ] );
		expect( registered[ 'newspack-blocks/content-loop' ].supports.inserter ).toBe( false );
		expect( registered[ 'newspack-blocks/content-loop-item' ].supports.inserter ).toBe( false );
	} );

	it( 'offers the parent block in the inserter when v2 is available', () => {
		const { registered } = loadEditors( true );

		expect( registered[ 'newspack-blocks/content-loop' ].supports.inserter ).not.toBe( false );
	} );
} );
