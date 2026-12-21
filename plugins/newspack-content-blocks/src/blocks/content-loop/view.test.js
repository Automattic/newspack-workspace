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
		) }</div></div><div class="wp-block-newspack-blocks-content-loop-load-more"><div class="wp-block-buttons"><div class="wp-block-button"><button type="button" class="wp-block-button__link wp-element-button" data-next="${ next }"><span class="label">More</span><span class="loading"></span></button></div></div><p class="error" role="alert" data-message="Could not load more."></p><p class="status" role="status" aria-live="polite" data-loading="Loading more posts" data-loaded="More posts loaded" data-end="No more posts" data-loaded-end="More posts loaded. No more posts."></p></div></div>`;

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

	describe( 'accessibility', () => {
		const respond = ( count, next ) =>
			jest.fn( () =>
				Promise.resolve( {
					ok: true,
					json: () =>
						Promise.resolve( {
							items: Array.from( { length: count }, ( _, i ) => ( {
								html: `<article data-post-id="${ 10 + i }"><h2><a class="t" href="/p${ 10 + i }">P</a></h2></article>`,
							} ) ),
							next,
						} ),
				} )
			);
		const setUp = () => {
			document.body.innerHTML = v2Block( [ 3 ] );
			const blockEl = document.body.children[ 0 ];
			setUpLoadMore( blockEl );
			return { blockEl, button: blockEl.querySelector( 'button' ), status: blockEl.querySelector( '.status' ) };
		};
		const click = ( button, detail ) => button.dispatchEvent( new MouseEvent( 'click', { bubbles: true, detail } ) );

		it( 'marks the posts busy and announces progress while loading', async () => {
			global.fetch = respond( 2, 'https://example.test/n' );
			const { blockEl, button, status } = setUp();
			const posts = blockEl.querySelector( '[data-posts]' );

			click( button, 0 );
			expect( posts.getAttribute( 'aria-busy' ) ).toBe( 'true' );
			expect( button.hasAttribute( 'aria-busy' ) ).toBe( false );
			expect( button.disabled ).toBe( false );
			expect( status.textContent ).toBe( 'Loading more posts' );
			await flush();

			expect( posts.hasAttribute( 'aria-busy' ) ).toBe( false );
			expect( status.textContent ).toBe( 'More posts loaded' );
		} );

		it( 'moves focus to the first new item link after a keyboard activation', async () => {
			global.fetch = respond( 2, 'https://example.test/n' );
			const { button } = setUp();
			button.focus();

			click( button, 0 );
			await flush();

			expect( document.activeElement.getAttribute( 'href' ) ).toBe( '/p10' );
		} );

		it( 'keeps focus where it is after a mouse click', async () => {
			global.fetch = respond( 2, 'https://example.test/n' );
			const { button } = setUp();
			button.focus();

			click( button, 1 );
			await flush();

			expect( document.activeElement ).toBe( button );
		} );

		it( 'moves focus off the button before it is hidden on the last page', async () => {
			global.fetch = respond( 2, '' );
			const { blockEl, button, status } = setUp();
			button.focus();

			click( button, 1 );
			await flush();

			expect( document.activeElement.getAttribute( 'href' ) ).toBe( '/p10' );
			expect( blockEl.classList.contains( 'has-more-button' ) ).toBe( false );
			expect( status.textContent ).toBe( 'More posts loaded. No more posts.' );
		} );

		it( 'falls back to the posts container when nothing new can take focus', async () => {
			global.fetch = respond( 0, '' );
			const { blockEl, button, status } = setUp();
			button.focus();

			click( button, 0 );
			await flush();

			expect( document.activeElement ).toBe( blockEl.querySelector( '[data-posts]' ) );
			expect( status.textContent ).toBe( 'No more posts' );
		} );

		it( 'never takes focus in infinite scroll', async () => {
			let observe;
			window.IntersectionObserver = jest.fn( callback => {
				observe = () => callback( [ { isIntersecting: true } ] );
				return { observe: jest.fn() };
			} );
			global.fetch = respond( 2, 'https://example.test/n' );
			document.body.innerHTML = v2Block( [ 3 ] ).replace( 'data-next=', 'data-infinite-scroll="true" data-next=' );
			const blockEl = document.body.children[ 0 ];
			setUpLoadMore( blockEl );
			const input = document.createElement( 'input' );
			document.body.append( input );
			input.focus();

			observe();
			await flush();

			expect( document.activeElement ).toBe( input );
			delete window.IntersectionObserver;
		} );

		it( 'writes the error into the alert so it is announced, and clears it on the next try', async () => {
			global.fetch = jest.fn( () => Promise.resolve( { ok: false, status: 400 } ) );
			const { blockEl, button } = setUp();
			const alert = blockEl.querySelector( '.error' );
			expect( alert.textContent ).toBe( '' );

			click( button, 0 );
			await flush();

			expect( blockEl.classList.contains( 'is-error' ) ).toBe( true );
			expect( alert.getAttribute( 'role' ) ).toBe( 'alert' );
			expect( alert.textContent ).toBe( 'Could not load more.' );
			expect( blockEl.querySelector( '[data-posts]' ).hasAttribute( 'aria-busy' ) ).toBe( false );

			global.fetch = respond( 2, 'https://example.test/n' );
			click( button, 0 );
			expect( alert.textContent ).toBe( '' );
			await flush();
			expect( blockEl.classList.contains( 'is-error' ) ).toBe( false );
		} );

		it( 'announces the error again when a later try fails too', async () => {
			global.fetch = jest.fn( () => Promise.resolve( { ok: false, status: 400 } ) );
			const { blockEl, button } = setUp();
			const alert = blockEl.querySelector( '.error' );
			const writes = [];
			new MutationObserver( records => records.forEach( () => writes.push( alert.textContent ) ) ).observe( alert, { childList: true } );

			click( button, 0 );
			await flush();
			click( button, 0 );
			await flush();
			await flush();

			expect( writes.filter( Boolean ).length ).toBe( 2 );
		} );
	} );
} );
