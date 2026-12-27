const { getLoadMoreParams, MAX_EXCLUDE_IDS } = require( './load-more-params' );

const block = ( ids, currentPostId = 0 ) =>
	`<div class="wp-block-newspack-blocks-homepage-articles"><div data-posts data-current-post-id="${ currentPostId }">${ ids
		.map( id => `<article data-post-id="${ id }"></article>` )
		.join( '' ) }</div></div>`;

const params = query => Object.fromEntries( new URLSearchParams( query ) );

describe( 'getLoadMoreParams', () => {
	afterEach( () => {
		document.body.innerHTML = '';
	} );

	it( 'excludes only posts shown outside the block, and counts the block’s own', () => {
		document.body.innerHTML = block( [ 11, 12 ], 5 ) + block( [ 21, 22, 23 ], 5 ) + block( [ 12, 31 ], 5 );
		const blockEl = document.body.children[ 1 ];

		expect( params( getLoadMoreParams( blockEl ) ) ).toEqual( {
			exclude_ids: '5,11,12,31',
			shown_count: '3',
			last_shown_id: '23',
		} );
	} );

	it( 'leaves out the current post the block itself names', () => {
		document.body.innerHTML = block( [ 11, 12 ], 5 ) + block( [ 21, 22 ], 7 );

		const query = params( getLoadMoreParams( document.body.children[ 1 ] ) );

		expect( query.exclude_ids ).toBe( '7,11,12' );
	} );

	it( 'keeps the exclusions within what the endpoint accepts however many posts other blocks show', () => {
		const otherIds = Array.from( { length: MAX_EXCLUDE_IDS + 50 }, ( _, i ) => 1000 + i );
		document.body.innerHTML = block( [ 1, 2, 3 ] ) + block( otherIds );

		const query = params( getLoadMoreParams( document.body.children[ 0 ] ) );

		expect( query.exclude_ids.split( ',' ) ).toHaveLength( MAX_EXCLUDE_IDS );
		expect( query.shown_count ).toBe( '3' );
	} );
} );
