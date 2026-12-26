jest.mock( '@wordpress/blocks', () => ( { registerBlockType: jest.fn(), createBlock: jest.fn() } ) );
jest.mock( '.', () => ( { name: 'homepage-articles', settings: { title: 'Content Loop', supports: { html: false, align: [ 'wide', 'full' ] } } } ) );
jest.mock( './store', () => ( { QUERY_BLOCK_NAMES: [], registerQueryStore: jest.fn() } ) );
jest.mock( './standalone-pagination', () => ( {} ) );
jest.mock( 'newspack-colors', () => ( {} ) );
jest.mock( './edit', () => () => null );
jest.mock( '@wordpress/i18n', () => ( { __: text => text, _x: text => text } ) );

const loadEditor = isEnabled => {
	window.newspack_content_blocks_data = { content_loop_v2: isEnabled };
	let blocks;
	jest.isolateModules( () => {
		blocks = require( '@wordpress/blocks' );
		require( './editor' );
	} );
	return blocks.registerBlockType.mock.calls[ 0 ];
};

describe( 'Content Loop v1 editor registration', () => {
	afterEach( () => {
		delete window.newspack_content_blocks_data;
		jest.clearAllMocks();
	} );

	it( 'offers the block in the inserter when v2 is not available', () => {
		const [ name, settings ] = loadEditor( false );

		expect( name ).toBe( 'newspack-blocks/homepage-articles' );
		expect( settings.supports.inserter ).not.toBe( false );
	} );

	it( 'hides the block from the inserter when v2 is available', () => {
		const [ , settings ] = loadEditor( true );

		expect( settings.supports.inserter ).toBe( false );
		expect( settings.supports.align ).toEqual( [ 'wide', 'full' ] );
	} );

	it( 'titles the block "Content Loop (Legacy)" when v2 is available', () => {
		const [ , settings ] = loadEditor( true );

		expect( settings.title ).toBe( 'Content Loop (Legacy)' );
	} );

	it( 'keeps the title "Content Loop" when v2 is not available', () => {
		const [ , settings ] = loadEditor( false );

		expect( settings.title ).toBe( 'Content Loop' );
	} );
} );

describe( 'Content Loop v1 transform to v2', () => {
	const loadTransform = isAvailable => {
		window.newspack_content_blocks_data = { content_loop_v2: isAvailable };
		let settings;
		jest.isolateModules( () => {
			settings = jest.requireActual( '.' ).settings;
		} );
		return settings.transforms.to.find( ( { blocks } ) => blocks.includes( 'newspack-blocks/content-loop' ) );
	};

	afterEach( () => {
		delete window.newspack_content_blocks_data;
	} );

	it( 'is offered when v2 is available', () => {
		expect( loadTransform( true ).isMatch( {} ) ).toBe( true );
	} );

	it( 'is not offered when v2 is not available', () => {
		expect( loadTransform( false ).isMatch( {} ) ).toBe( false );
	} );

	it( 'is not offered for a block that shows the full content', () => {
		expect( loadTransform( true ).isMatch( { showFullContent: true } ) ).toBe( false );
	} );
} );
