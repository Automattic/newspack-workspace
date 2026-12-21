/**
 * Internal dependencies
 */
import { getLayoutAttributes, getLayoutPatterns, hasItemLayout, withItem, withLoadMore } from './layout';

const item = ( innerBlocks = [] ) => ( { name: 'newspack-blocks/content-loop-item', innerBlocks } );
const heading = { name: 'core/heading', innerBlocks: [] };

describe( 'Content Loop v2 layout helpers', () => {
	it( 'needs a layout until the item template holds blocks', () => {
		expect( hasItemLayout( [] ) ).toBe( false );
		expect( hasItemLayout( [ heading, item() ] ) ).toBe( false );
		expect( hasItemLayout( [ heading, item( [ { name: 'core/post-title', innerBlocks: [] } ] ) ] ) ).toBe( true );
	} );

	it( 'offers only patterns made of one Content Loop', () => {
		const loop = { name: 'newspack-blocks/content-loop', attributes: {}, innerBlocks: [] };
		const patterns = [
			{ name: 'one-loop', blocks: [ loop ] },
			{ name: 'two-loops', blocks: [ loop, loop ] },
			{ name: 'columns', blocks: [ { name: 'core/columns', attributes: {}, innerBlocks: [ loop ] } ] },
		];
		expect( getLayoutPatterns( patterns ).map( pattern => pattern.name ) ).toEqual( [ 'one-loop' ] );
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
