import notices from '../newspack-ui/js/notices';

const row = ( id, savedAt ) =>
	`<li data-story-id="${ id }" data-saved-at="${ savedAt }"><a href="#" data-story-link>Story ${ id }</a><button data-remove-story>Remove</button></li>`;
const reply = ( body, status = 200 ) => Promise.resolve( { ok: status < 400, status, json: () => Promise.resolve( body ) } );
const ids = () => [ ...document.querySelectorAll( '[data-story-id]' ) ].map( item => item.dataset.storyId );
const headline = id => document.querySelector( `[data-story-id="${ id }"] [data-story-link]` );
const remove = id => document.querySelector( `[data-story-id="${ id }"] [data-remove-story]` );
const get = name => document.querySelector( `[data-saved-stories-${ name }]` );
const undo = () => document.querySelector( '.newspack-ui__snackbar__item.active a[role="button"]' );
const flush = () => jest.advanceTimersByTimeAsync( 0 );

const load = ( stories, total = stories.length ) => {
	document.body.innerHTML = `
		<div data-saved-stories data-order="newest" data-per-page="2" data-total="${ total }">
			<div data-saved-stories-list>
				<div data-saved-stories-sort></div>
				<ul data-saved-stories-rows>${ stories.map( story => row( ...story ) ).join( '' ) }</ul>
				${ total > stories.length ? '<a href="?saved_show=4" data-saved-stories-more>Load more</a>' : '' }
			</div>
			<div data-saved-stories-empty tabindex="-1" hidden></div>
		</div>`;
	window.newspack_reader_data = { nonce: 'nonce' };
	window.newspack_saved_stories = {
		api_url: 'https://example.test/?rest_route=/newspack/v1/saved-stories',
		labels: {
			removed: 'Removed.',
			undo: 'Undo',
			save_failed: 'Could not save.',
			remove_failed: 'Could not remove.',
			load_failed: 'Could not load.',
		},
	};
	window.newspackUI = { notices };
	jest.isolateModules( () => require( './page' ) );
};

describe( 'Saved stories page', () => {
	beforeEach( () => {
		jest.useFakeTimers();
		global.fetch = jest.fn( () => reply( { saved_at: 2000 } ) );
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'removes a story, moves focus to the next one, and puts it back in place on Undo', async () => {
		load( [
			[ 3, 3000 ],
			[ 2, 2000 ],
			[ 1, 1000 ],
		] );
		remove( 2 ).click();
		expect( ids() ).toEqual( [ '3', '1' ] );
		expect( document.activeElement ).toBe( headline( 1 ) );
		await flush();

		undo().click();
		await flush();
		expect( ids() ).toEqual( [ '3', '2', '1' ] );
		expect( document.activeElement ).toBe( headline( 2 ) );
		expect( decodeURIComponent( global.fetch.mock.calls[ 1 ][ 0 ] ) ).toBe(
			'https://example.test/?rest_route=/newspack/v1/saved-stories/2&saved_at=2000'
		);
	} );

	it( 'forgets a save still pending for a removed story, and no other', () => {
		const pending = { email: 'reader@example.test', time: Date.now() };
		window.localStorage.setItem( 'newspack_save_story_intent', JSON.stringify( { 2: pending, 9: pending } ) );
		load( [ [ 2, 2000 ] ] );
		remove( 2 ).click();
		expect( Object.keys( JSON.parse( window.localStorage.getItem( 'newspack_save_story_intent' ) ) ) ).toEqual( [ '9' ] );
		window.localStorage.clear();
	} );

	it( 'keeps a message with its own Undo for each removal', async () => {
		load( [
			[ 3, 3000 ],
			[ 2, 2000 ],
			[ 1, 1000 ],
		] );
		remove( 3 ).click();
		await flush();
		const undoFirst = undo();
		remove( 2 ).click();
		await flush();
		expect( document.querySelectorAll( '.newspack-ui__snackbar__item.active' ) ).toHaveLength( 2 );
		undoFirst.click();
		await flush();
		expect( ids() ).toEqual( [ '3', '1' ] );
	} );

	it( 'puts the story back when it cannot be removed', async () => {
		load( [
			[ 2, 2000 ],
			[ 1, 1000 ],
		] );
		global.fetch.mockImplementation( () => reply( {}, 500 ) );
		remove( 1 ).click();
		await flush();
		expect( ids() ).toEqual( [ '2', '1' ] );
		expect( document.querySelector( '.newspack-ui__snackbar__item.active' ).textContent ).toContain( 'Could not remove.' );
	} );

	it( 'hides the sort menu for one story, and shows the empty state after the last', async () => {
		load( [
			[ 2, 2000 ],
			[ 1, 1000 ],
		] );
		remove( 2 ).click();
		await flush();
		expect( get( 'sort' ).hidden ).toBe( true );
		remove( 1 ).click();
		await flush();
		expect( get( 'list' ).hidden ).toBe( true );
		expect( get( 'empty' ).hidden ).toBe( false );
		expect( document.activeElement ).toBe( get( 'empty' ) );
	} );

	it( 'loads more after pending removals, skipping what is shown', async () => {
		load(
			[
				[ 5, 5000 ],
				[ 4, 4000 ],
			],
			5
		);
		remove( 5 ).click();
		global.fetch.mockImplementation( () => reply( { total: 4, stories: [ 4, 3, 2 ].map( id => ( { id, html: row( id, id * 1000 ) } ) ) } ) );
		get( 'more' ).click();
		await flush();
		expect( global.fetch.mock.calls[ 1 ][ 0 ] ).toContain( 'offset=1' );
		expect( ids() ).toEqual( [ '4', '3', '2' ] );
		expect( document.activeElement.textContent ).toBe( 'Story 3' );
		expect( get( 'more' ).hidden ).toBe( false );
	} );

	it( 'waits for every removal before loading more', async () => {
		load(
			[
				[ 5, 5000 ],
				[ 4, 4000 ],
				[ 3, 3000 ],
			],
			5
		);
		const finish = [];
		global.fetch.mockImplementation( () => new Promise( resolve => finish.push( () => resolve( reply( { saved_at: 1 } ) ) ) ) );
		remove( 5 ).click();
		remove( 4 ).click();
		get( 'more' ).click();
		finish[ 1 ]();
		await flush();
		expect( global.fetch ).toHaveBeenCalledTimes( 2 );
		finish[ 0 ]();
		await flush();
		expect( global.fetch.mock.calls[ 2 ][ 0 ] ).toContain( 'offset=1' );
	} );

	it( 'says so when more stories cannot be loaded, and lets the reader try again', async () => {
		load( [ [ 2, 2000 ] ], 2 );
		global.fetch.mockImplementation( () => reply( {}, 500 ) );
		get( 'more' ).click();
		await flush();
		expect( document.querySelector( '.newspack-ui__snackbar__item.active' ).textContent ).toContain( 'Could not load.' );
		expect( get( 'more' ).getAttribute( 'aria-busy' ) ).toBeNull();
	} );
} );
