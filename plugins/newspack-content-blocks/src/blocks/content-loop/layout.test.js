/**
 * Internal dependencies
 */
import {
	getLayoutAttributes,
	getLayoutPatterns,
	getStoryCount,
	hasItemLayout,
	isSingleLoopPattern,
	withFirstLoop,
	withItem,
	withLoadMore,
	withoutPatternMetadata,
} from './layout';

const item = ( innerBlocks = [] ) => ( { name: 'newspack-blocks/content-loop-item', innerBlocks } );
const heading = { name: 'core/heading', innerBlocks: [] };

describe( 'Content Loop v2 layout helpers', () => {
	it( 'needs a layout until the item template holds blocks', () => {
		expect( hasItemLayout( [] ) ).toBe( false );
		expect( hasItemLayout( [ heading, item() ] ) ).toBe( false );
		expect( hasItemLayout( [ heading, item( [ { name: 'core/post-title', innerBlocks: [] } ] ) ] ) ).toBe( true );
	} );

	it( 'offers Content Loop patterns of one loop or several, and nothing else', () => {
		const loop = { name: 'newspack-blocks/content-loop', attributes: {}, innerBlocks: [] };
		const columns = { name: 'core/columns', attributes: {}, innerBlocks: [ { name: 'core/column', attributes: {}, innerBlocks: [ loop ] } ] };
		const patterns = [
			{ name: 'one-loop', blockTypes: [ 'newspack-blocks/content-loop' ], blocks: [ loop ] },
			{ name: 'rail', categories: [ 'newspack-content-loop-v2' ], blocks: [ columns ] },
			{ name: 'other-plugin-loop', categories: [ 'featured' ], blocks: [ columns ] },
			{ name: 'no-loop', categories: [ 'newspack-content-loop-v2' ], blocks: [ { name: 'core/heading', attributes: {}, innerBlocks: [] } ] },
		];
		expect( getLayoutPatterns( patterns ).map( pattern => pattern.name ) ).toEqual( [ 'one-loop', 'rail' ] );
		expect( isSingleLoopPattern( patterns[ 0 ] ) ).toBe( true );
		expect( isSingleLoopPattern( patterns[ 1 ] ) ).toBe( false );
	} );

	it( 'leaves out the Homepage Posts patterns, which share the category', () => {
		const loop = { name: 'newspack-blocks/content-loop', attributes: {}, innerBlocks: [] };
		const patterns = [ { name: 'newspack/homepage-posts-1', categories: [ 'newspack-content-loop-v2' ], blocks: [ loop ] } ];
		expect( getLayoutPatterns( patterns ) ).toEqual( [] );
	} );

	it( "counts the stories across all of a layout's loops, three where a loop sets none", () => {
		const loop = postsToShow => ( { name: 'newspack-blocks/content-loop', attributes: { postsToShow }, innerBlocks: [] } );
		expect( getStoryCount( { blocks: [ loop( 1 ) ] } ) ).toBe( 1 );
		expect( getStoryCount( { blocks: [ loop( undefined ) ] } ) ).toBe( 3 );
		expect( getStoryCount( { blocks: [ { name: 'core/columns', attributes: {}, innerBlocks: [ loop( 5 ), loop( 4 ) ] } ] } ) ).toBe( 9 );
	} );

	it( 'rebuilds only the first loop of a layout', () => {
		const loop = id => ( { name: 'newspack-blocks/content-loop', attributes: { id }, innerBlocks: [] } );
		const blocks = [ { name: 'core/columns', attributes: {}, innerBlocks: [ loop( 'a' ), loop( 'b' ) ] } ];
		const result = withFirstLoop( blocks, block => ( { ...block, attributes: { id: 'carried' } } ) );
		expect( result[ 0 ].innerBlocks.map( block => block.attributes.id ) ).toEqual( [ 'carried', 'b' ] );
	} );

	it( 'drops the metadata naming the pattern, and keeps the rest', () => {
		const pattern = { name: 'newspack/rail', title: 'Rail' };
		const block = metadata => ( { name: 'core/columns', attributes: { metadata }, innerBlocks: [] } );
		expect(
			withoutPatternMetadata( block( { patternName: 'newspack/rail', name: 'Rail', categories: [ 'x' ] } ), pattern ).attributes.metadata
		).toBeUndefined();
		expect(
			withoutPatternMetadata( block( { patternName: 'newspack/rail', name: 'Top stories', bindings: {} } ), pattern ).attributes.metadata
		).toEqual( {
			name: 'Top stories',
			bindings: {},
		} );
		expect( withoutPatternMetadata( block( { name: 'Mine' } ), pattern ).attributes.metadata ).toEqual( { name: 'Mine' } );
		expect( withoutPatternMetadata( block( { patternName: 'newspack/rail' } ), pattern ).attributes.metadata ).toBeUndefined();
		expect( withoutPatternMetadata( block( { patternName: 'newspack/rail', bindings: {} } ), pattern ).attributes.metadata ).toEqual( {
			bindings: {},
		} );
	} );

	it( "keeps the loop's query and ID when the layout changes, and takes the pattern's look", () => {
		const current = {
			categories: [ 7 ],
			postsToShow: 6,
			loopId: 'abc',
			align: 'wide',
			backgroundColor: 'accent',
			className: 'is-style-mosaic',
			metadata: { name: 'Top' },
		};
		const pattern = {
			categories: [],
			postsToShow: 4,
			loopId: '',
			align: 'full',
			className: 'is-style-ruled',
			style: { spacing: { padding: '1rem' } },
			metadata: { patternName: 'newspack/content-loop-v2-ruled-columns' },
		};

		expect( getLayoutAttributes( current, pattern, { isFirstLayout: false } ) ).toEqual( {
			align: 'full',
			backgroundColor: undefined,
			className: 'is-style-ruled',
			style: { spacing: { padding: '1rem' } },
		} );
	} );

	it( "takes the pattern's number of posts for a loop's first layout", () => {
		expect( getLayoutAttributes( { postsToShow: 3 }, { postsToShow: 4 }, { isFirstLayout: true } ) ).toEqual( { postsToShow: 4 } );
	} );

	it( "takes a single-story layout's one post when the layout changes", () => {
		expect( getLayoutAttributes( { postsToShow: 6 }, { postsToShow: 1 }, { isFirstLayout: false } ) ).toEqual( { postsToShow: 1 } );
		expect( getLayoutAttributes( { postsToShow: 6 }, { postsToShow: 4 }, { isFirstLayout: false } ) ).toEqual( {} );
		expect( getLayoutAttributes( { postsToShow: 1 }, { postsToShow: 7 }, { isFirstLayout: false } ) ).toEqual( { postsToShow: 7 } );
	} );

	it( 'swaps the item template in place and keeps the other blocks', () => {
		const newItem = item( [ { name: 'core/post-title', innerBlocks: [] } ] );
		expect( withItem( [ heading, item(), heading ], newItem ) ).toEqual( [ heading, newItem, heading ] );
		expect( withItem( [ heading ], newItem ) ).toEqual( [ heading, newItem ] );
	} );

	it( "carries the loop's Load more block after a new layout and drops the layout's own", () => {
		const loadMore = { name: 'newspack-blocks/content-loop-load-more', innerBlocks: [], id: 'current' };
		const patternLoadMore = { name: 'newspack-blocks/content-loop-load-more', innerBlocks: [], id: 'pattern' };
		const newItem = item( [ { name: 'core/post-title', innerBlocks: [] } ] );
		expect( withLoadMore( [ newItem ], [ heading, item(), loadMore ] ) ).toEqual( [ newItem, loadMore ] );
		expect( withLoadMore( [ newItem, patternLoadMore ], [ item(), loadMore ] ) ).toEqual( [ newItem, loadMore ] );
		expect( withLoadMore( [ newItem, patternLoadMore ], [ item() ] ) ).toEqual( [ newItem ] );
	} );
} );
