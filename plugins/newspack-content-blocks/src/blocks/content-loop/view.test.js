/**
 * Internal dependencies
 */
import { getLoadMoreParams } from '../homepage-articles/load-more-params';
import { setUpLoadMore } from './view';

const params = query => Object.fromEntries( new URLSearchParams( query ) );

const v1Block = ids =>
	`<div class="wp-block-newspack-blocks-homepage-articles has-more-button"><div data-posts data-current-post-id="0">${ ids
		.map( id => `<article data-post-id="${ id }"></article>` )
		.join( '' ) }</div><button data-next="https://example.test/v1?a=1"></button></div>`;

const v2Block = ( ids, next = 'https://example.test/wp-json/newspack-content-blocks/v1/content-loop?loop_id=zz' ) =>
	`<div class="alignwide wp-block-newspack-blocks-content-loop has-more-button"><div data-posts data-current-post-id="0"><div class="wp-block-newspack-blocks-content-loop-item is-layout-grid">${ ids
		.map( id => `<article data-post-id="${ id }" class="newspack-content-loop__item"></article>` )
		.join(
			''
		) }</div></div><div class="wp-block-newspack-blocks-content-loop-load-more"><div class="wp-block-buttons"><div class="wp-block-button"><button type="button" class="wp-block-button__link wp-element-button" data-next="${ next }"><span class="label">More</span><span class="loading"></span></button></div></div><p class="error"></p></div></div>`;

const flush = () => new Promise( resolve => setTimeout( resolve, 0 ) );

describe( 'Content Loop v2 Load more', () => {
	afterEach( () => {
		document.body.innerHTML = '';
		delete global.fetch;
		delete window.newspackBlocksIsFetching;
		delete window.newspackBlocksFetchQueue;
	} );

	it( 'v1 load more excludes posts shown by a v2 block whose class does not come first', () => {
		document.body.innerHTML = v1Block( [ 1, 2 ] ) + v2Block( [ 3, 4 ] );

		expect( params( getLoadMoreParams( document.body.children[ 0 ] ) ).exclude_ids ).toBe( '3,4' );
	} );

	it( 'leaves out posts of elements whose class only contains the block prefix', () => {
		document.body.innerHTML = v1Block( [ 1 ] ) + '<div class="x not-wp-block-newspack-blocks-thing"><article data-post-id="9"></article></div>';

		expect( params( getLoadMoreParams( document.body.children[ 0 ] ) ).exclude_ids ).toBe( '' );
	} );

	it( 'appends the next posts to the item layout and asks to continue after its posts', async () => {
		document.body.innerHTML = v1Block( [ 1 ] ) + v2Block( [ 3, 4 ] );
		global.fetch = jest.fn( () =>
			Promise.resolve( {
				ok: true,
				json: () =>
					Promise.resolve( {
						items: [ { html: '<article data-post-id="5" class="newspack-content-loop__item"></article>' } ],
						next: 'https://example.test/next?loop_id=zz',
					} ),
			} )
		);
		const blockEl = document.body.children[ 1 ];
		setUpLoadMore( blockEl );

		blockEl.querySelector( 'button' ).click();
		await flush();

		const url = new URL( global.fetch.mock.calls[ 0 ][ 0 ] );
		expect( url.searchParams.get( 'loop_id' ) ).toBe( 'zz' );
		expect( url.searchParams.get( 'shown_count' ) ).toBe( '2' );
		expect( url.searchParams.get( 'last_shown_id' ) ).toBe( '4' );
		expect( url.searchParams.get( 'exclude_ids' ) ).toBe( '1' );
		const ids = Array.from( blockEl.querySelectorAll( '.wp-block-newspack-blocks-content-loop-item > article' ), el => el.dataset.postId );
		expect( ids ).toEqual( [ '3', '4', '5' ] );
		expect( blockEl.querySelector( 'button' ).getAttribute( 'data-next' ) ).toBe( 'https://example.test/next?loop_id=zz' );
		expect( blockEl.classList.contains( 'has-more-button' ) ).toBe( true );
	} );

	it( 'does not retry a request the route turned down', async () => {
		document.body.innerHTML = v2Block( [ 3 ] );
		global.fetch = jest.fn( () => Promise.resolve( { ok: false, status: 400, json: () => Promise.resolve( {} ) } ) );
		const blockEl = document.body.children[ 0 ];
		setUpLoadMore( blockEl );

		blockEl.querySelector( 'button' ).click();
		await flush();

		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		expect( blockEl.classList.contains( 'is-error' ) ).toBe( true );
	} );

	it( 'retries after a server error or a network failure', async () => {
		document.body.innerHTML = v2Block( [ 3 ] );
		global.fetch = jest
			.fn()
			.mockImplementationOnce( () => Promise.resolve( { ok: false, status: 503, json: () => Promise.resolve( {} ) } ) )
			.mockImplementationOnce( () => Promise.reject( new TypeError( 'Failed to fetch' ) ) )
			.mockImplementation( () => Promise.resolve( { ok: true, status: 200, json: () => Promise.resolve( { items: [], next: '' } ) } ) );
		const blockEl = document.body.children[ 0 ];
		setUpLoadMore( blockEl );

		blockEl.querySelector( 'button' ).click();
		await flush();

		expect( global.fetch ).toHaveBeenCalledTimes( 3 );
		expect( blockEl.classList.contains( 'is-error' ) ).toBe( false );
	} );

	it( 'removes the button once there is nothing more to load', async () => {
		document.body.innerHTML = v2Block( [ 3 ] );
		global.fetch = jest.fn( () => Promise.resolve( { ok: true, json: () => Promise.resolve( { items: [], next: '' } ) } ) );
		const blockEl = document.body.children[ 0 ];
		setUpLoadMore( blockEl );

		blockEl.querySelector( 'button' ).click();
		await flush();

		expect( blockEl.classList.contains( 'has-more-button' ) ).toBe( false );
	} );

	it( 'shows the error after retrying a server error fails', async () => {
		document.body.innerHTML = v2Block( [ 3 ] );
		global.fetch = jest.fn( () => Promise.resolve( { ok: false, status: 502 } ) );
		const blockEl = document.body.children[ 0 ];
		setUpLoadMore( blockEl );

		blockEl.querySelector( 'button' ).click();
		await flush();
		await flush();

		expect( global.fetch ).toHaveBeenCalledTimes( 4 );
		expect( blockEl.classList.contains( 'is-error' ) ).toBe( true );
		expect( blockEl.classList.contains( 'is-loading' ) ).toBe( false );
	} );
} );
