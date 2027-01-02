import notices from '../newspack-ui/js/notices';
import { goToSignInPage, isPageMode } from '../reader-activation-auth/sign-in-page';

jest.mock( '../reader-activation-auth/sign-in-page', () => ( { goToSignInPage: jest.fn(), isPageMode: jest.fn( () => false ) } ) );

const POST_ID = 41;
const INTENT_KEY = 'newspack_save_story_intent';
const LABELS = {
	saved: 'Added to Saved stories.',
	removed: 'Removed from your saved stories.',
	undo: 'Undo',
	save_failed: 'Could not save.',
	remove_failed: 'Could not remove.',
	signed_out: 'Signed out.',
	account_changed: 'Different account.',
	sign_in_title: 'Sign in to save',
	sign_in_text: 'Find it in My Account.',
};

let ras;
let listeners;
let reader;
let overlays;

const flush = async ( ms = 0 ) => {
	await jest.advanceTimersByTimeAsync( ms );
};
const reply = ( body, status = 200 ) => Promise.resolve( { ok: status < 400, status, json: () => Promise.resolve( body ) } );
const button = () => document.querySelector( '[data-newspack-save-story]' );
const pressed = () => button().getAttribute( 'aria-pressed' );
const snackbars = () =>
	[ ...document.querySelectorAll( '.newspack-ui__snackbar__item.active .newspack-ui__snackbar__content' ) ].map( el => el.textContent );
const undo = () => document.querySelector( '.newspack-ui__snackbar__item.active a[role="button"]' );
const requests = () => global.fetch.mock.calls.map( ( [ url, { method = 'GET' } ] ) => `${ method } ${ url }` );
const storedIntent = () => JSON.parse( window.localStorage.getItem( INTENT_KEY ) || '{}' )[ POST_ID ];
const askedForInAnotherTab = ( email, time = Date.now() ) =>
	window.localStorage.setItem( INTENT_KEY, JSON.stringify( { [ POST_ID ]: { email, time } } ) );
const emitReader = authenticated => {
	reader = { ...reader, authenticated };
	listeners.reader.forEach( callback => callback( { detail: reader } ) );
};

/**
 * Load the script on a story page.
 */
const load = ( { isSaved = '', signedIn = true, nonce = signedIn ? 'nonce' : undefined } = {} ) => {
	document.body.innerHTML = `
		<dialog class="newspack-reader-auth-modal"><div class="newspack-reader-auth"></div></dialog>
		<a href="https://example.test/story/" role="button" aria-pressed="false" aria-label="Save for later" data-newspack-save-story="${ POST_ID }"><span class="newspack-save-story__label">Save</span></a>`;
	listeners = { reader: [], session: [] };
	reader = signedIn ? { email: 'reader@example.test', authenticated: true } : {};
	overlays = [];
	ras = {
		getReader: () => reader,
		setAuthenticated: jest.fn( emitReader ),
		overlays: { get: () => overlays },
		openAuthModal: jest.fn(),
		on: ( event, callback ) => listeners[ event ].push( callback ),
	};
	window.newspack_ras_config = { is_logged_in: signedIn };
	window.newspack_reader_activation_labels = { signin: { title: 'Sign in or register' }, register: { title: 'Register' } };
	window.newspack_reader_data = { nonce, nonce_url: 'https://example.test/nonce', user_id: signedIn ? '7' : undefined };
	window.newspack_saved_stories = {
		api_url: 'https://example.test/wp-json/newspack/v1/saved-stories',
		post_id: String( POST_ID ),
		is_saved: isSaved,
		button: { save: 'Save', saved: 'Saved', save_name: 'Save for later', saved_name: 'Saved for later' },
		labels: LABELS,
	};
	window.newspackUI = { notices };
	window.newspackRAS = { push: callback => callback( ras ) };
	jest.isolateModules( () => require( './index' ) );
};

describe( 'Save button', () => {
	beforeEach( () => {
		jest.useFakeTimers();
		window.sessionStorage.clear();
		window.localStorage.clear();
		document.cookie = 'np_auth_reader=; max-age=0; path=/';
		goToSignInPage.mockClear();
		isPageMode.mockReturnValue( false );
		global.fetch = jest.fn( ( url, { method } = {} ) =>
			reply( { id: POST_ID, saved: 'POST' === method, saved_at: 1234, created: 'POST' === method } )
		);
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'shows what the server says for a signed-in reader', () => {
		load( { isSaved: '1' } );
		expect( pressed() ).toBe( 'true' );
		expect( button().textContent ).toBe( 'Saved' );
		expect( button().getAttribute( 'aria-label' ) ).toBe( 'Saved for later' );
	} );

	it( 'saves at once and offers Undo, which removes the story', async () => {
		load();
		button().focus();
		button().click();
		expect( pressed() ).toBe( 'true' );
		await flush();
		expect( snackbars() ).toEqual( [ 'Added to Saved stories. Undo' ] );
		expect( document.activeElement ).toBe( button() );

		undo().click();
		await flush();
		expect( pressed() ).toBe( 'false' );
		expect( document.activeElement ).toBe( button() );
		expect( requests() ).toEqual( [
			`POST https://example.test/wp-json/newspack/v1/saved-stories/${ POST_ID }`,
			`DELETE https://example.test/wp-json/newspack/v1/saved-stories/${ POST_ID }`,
		] );
	} );

	it( 'confirms a story that was saved before without offering Undo, which would delete it', async () => {
		load();
		global.fetch.mockImplementation( () => reply( { id: POST_ID, saved: true, saved_at: 1234, created: false } ) );
		button().click();
		await flush();
		expect( pressed() ).toBe( 'true' );
		expect( snackbars() ).toEqual( [ 'Added to Saved stories.' ] );
	} );

	it( 'replaces the last message, whose Undo stops working', async () => {
		load();
		button().click();
		await flush();
		const oldUndo = undo();
		oldUndo.focus();
		button().click();
		expect( snackbars() ).toEqual( [] );
		expect( document.activeElement ).toBe( button() );
		await flush( 100 );
		expect( snackbars() ).toEqual( [ LABELS.removed + ' Undo' ] );
		expect( document.getElementById( 'newspack-ui__sr-live-polite' ).textContent ).toContain( LABELS.removed );

		oldUndo.click();
		await flush();
		expect( requests() ).toHaveLength( 2 );
		expect( pressed() ).toBe( 'false' );
	} );

	it( 'puts a removed story back with its first saved date', async () => {
		load( { isSaved: '1' } );
		button().click();
		await flush();
		expect( pressed() ).toBe( 'false' );
		undo().click();
		await flush();
		expect( pressed() ).toBe( 'true' );
		expect( requests()[ 1 ] ).toContain( 'saved_at=1234' );
	} );

	it( 'acts on a second click made while the first is on its way', async () => {
		load();
		button().click();
		button().click();
		await flush( 10 );
		expect( requests() ).toHaveLength( 2 );
		expect( pressed() ).toBe( 'false' );
	} );

	it( 'works with the space key', async () => {
		load();
		button().dispatchEvent( new KeyboardEvent( 'keydown', { key: ' ', bubbles: true, cancelable: true } ) );
		await flush();
		expect( pressed() ).toBe( 'true' );
	} );

	it( 'returns to its state on failure, and announces a repeated failure again', async () => {
		load();
		global.fetch.mockImplementation( () => reply( {}, 500 ) );
		const announced = () => document.getElementById( 'newspack-ui__sr-live-assertive' )?.textContent || '';
		button().click();
		await flush( 100 );
		expect( pressed() ).toBe( 'false' );
		expect( snackbars() ).toEqual( [ LABELS.save_failed ] );
		expect( announced() ).toBe( LABELS.save_failed );
		await flush( 2000 );
		expect( announced() ).toBe( '' );

		button().click();
		await flush( 100 );
		expect( snackbars() ).toEqual( [ LABELS.save_failed ] );
		expect( announced() ).toBe( LABELS.save_failed );
	} );

	it( 'shows why the server refused', async () => {
		load();
		global.fetch.mockImplementation( () => reply( { code: 'newspack_saved_stories_limit', message: 'Limit reached.' }, 409 ) );
		button().click();
		await flush();
		expect( pressed() ).toBe( 'false' );
		expect( snackbars() ).toEqual( [ 'Limit reached.' ] );
	} );

	it( 'saves with a new nonce when the page has an expired one', async () => {
		load();
		global.fetch
			.mockImplementationOnce( () => reply( { code: 'rest_cookie_invalid_nonce' }, 403 ) )
			.mockImplementationOnce( () => reply( { nonce: 'fresh', user_id: 7 } ) );
		button().click();
		await flush();
		expect( pressed() ).toBe( 'true' );
		expect( global.fetch.mock.calls[ 2 ][ 1 ].headers[ 'X-WP-Nonce' ] ).toBe( 'fresh' );
	} );

	it( 'does not save to another account that signed in elsewhere', async () => {
		load();
		global.fetch
			.mockImplementationOnce( () => reply( { code: 'rest_cookie_invalid_nonce' }, 403 ) )
			.mockImplementationOnce( () => reply( { nonce: 'other', user_id: 8 } ) );
		button().click();
		await flush();
		expect( pressed() ).toBe( 'false' );
		expect( snackbars() ).toEqual( [ LABELS.account_changed ] );
		expect( global.fetch ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'clears when the reader signs out', () => {
		load( { isSaved: '1' } );
		emitReader( false );
		expect( pressed() ).toBe( 'false' );
	} );

	it( 'clears a page brought back after the reader changed', () => {
		document.cookie = 'np_auth_reader=reader@example.test; path=/';
		load( { isSaved: '1' } );
		window.dispatchEvent( new Event( 'pagehide' ) );
		const back = () => window.dispatchEvent( Object.assign( new Event( 'pageshow' ), { persisted: true } ) );
		back();
		expect( pressed() ).toBe( 'true' );
		document.cookie = 'np_auth_reader=other@example.test; path=/';
		back();
		expect( pressed() ).toBe( 'false' );
	} );

	it( 'shows a saved story as saved on a page brought back after signing in elsewhere', async () => {
		load( { signedIn: false } );
		window.dispatchEvent( new Event( 'pagehide' ) );
		document.cookie = 'np_auth_reader=reader@example.test; path=/';
		global.fetch.mockImplementation( url => reply( url.endsWith( '/nonce' ) ? { nonce: 'fresh', user_id: 7 } : { saved: true } ) );
		window.dispatchEvent( Object.assign( new Event( 'pageshow' ), { persisted: true } ) );
		await flush();
		expect( pressed() ).toBe( 'true' );
	} );

	it( 'keeps no saved state in the browser', async () => {
		load();
		button().click();
		await flush();
		expect( window.localStorage ).toHaveLength( 0 );
		expect( window.sessionStorage ).toHaveLength( 0 );
	} );

	describe( 'signed out', () => {
		const signIn = async () => {
			global.fetch.mockImplementationOnce( () => reply( { nonce: 'fresh', user_id: 7 } ) );
			reader = { email: 'reader@example.test' };
			emitReader( true );
			await flush();
		};

		it( 'asks the reader to sign in, and saves nothing if they close the modal', async () => {
			load( { signedIn: false } );
			button().click();
			const config = ras.openAuthModal.mock.calls[ 0 ][ 0 ];
			expect( config.labels.signin.title ).toBe( LABELS.sign_in_title );
			expect( config.content ).toContain( LABELS.sign_in_text );
			expect( pressed() ).toBe( 'false' );

			expect( storedIntent() ).toBeDefined();
			config.onDismiss();
			expect( storedIntent() ).toBeUndefined();
			emitReader( true );
			await flush( 1000 );
			expect( global.fetch ).not.toHaveBeenCalled();
			expect( pressed() ).toBe( 'false' );
		} );

		it( 'saves once they sign in, and says so when the modals are gone', async () => {
			load( { signedIn: false } );
			button().click();
			overlays.push( 'auth-modal' );
			await signIn();
			expect( pressed() ).toBe( 'true' );
			await flush( 1000 );
			expect( snackbars() ).toEqual( [] );

			overlays.pop();
			await flush( 1000 );
			expect( snackbars() ).toEqual( [ 'Added to Saved stories. Undo' ] );
			await flush( 2000 );
			expect( storedIntent() ).toBeUndefined();
		} );

		it( 'tells them on the next page when signing in reloads this one', async () => {
			load( { signedIn: false } );
			button().click();
			overlays.push( 'auth-modal' );
			await signIn();
			jest.clearAllTimers();

			global.fetch.mockClear();
			load( { isSaved: '1' } );
			await flush( 1000 );
			expect( snackbars() ).toEqual( [ 'Added to Saved stories. Undo' ] );
			expect( requests()[ 0 ] ).toMatch( /tried_ago=[1-9]/ );
			await flush( 2000 );
			expect( storedIntent() ).toBeUndefined();
		} );

		it( 'leaves the message to the next page while this one is reloading', async () => {
			load( { signedIn: false } );
			button().click();
			overlays.push( 'auth-modal' );
			await signIn();
			overlays.pop();
			window.dispatchEvent( new Event( 'beforeunload' ) );
			await flush( 1000 );
			expect( snackbars() ).toEqual( [] );
			expect( storedIntent() ).toBeDefined();
		} );

		it( 'asks the server about a page kept from before the reader signed in', async () => {
			document.cookie = 'np_auth_reader=reader@example.test; path=/';
			global.fetch
				.mockImplementationOnce( () => reply( { nonce: 'fresh', user_id: 7 } ) )
				.mockImplementationOnce( () => reply( { saved: true } ) );
			load( { signedIn: false } );
			await flush();
			expect( pressed() ).toBe( 'true' );
		} );

		it( 'offers no Undo after signing in when the story was saved before', async () => {
			load( { signedIn: false } );
			button().click();
			global.fetch.mockImplementation( () => reply( { saved: true, saved_at: 1234, created: false } ) );
			await signIn();
			await flush( 1000 );
			expect( snackbars() ).toEqual( [ 'Added to Saved stories.' ] );
		} );

		it( 'saves in the tab the emailed link opens, for the address it was sent to', async () => {
			load( { signedIn: false } );
			button().click();
			reader = { email: 'Reader@example.test' };
			emitReader( false );
			window.sessionStorage.clear();

			load();
			await flush( 1000 );
			expect( requests() ).toEqual( [ `POST https://example.test/wp-json/newspack/v1/saved-stories/${ POST_ID }` ] );
			expect( snackbars() ).toEqual( [ 'Added to Saved stories. Undo' ] );
			await flush( 2000 );
			expect( storedIntent() ).toBeUndefined();
		} );

		it.each( [
			[ 'another reader asked for', 'other@example.test', 0 ],
			[ 'nobody gave an address for', '', 0 ],
			[ 'expired', 'reader@example.test', 31 * 60 * 1000 ],
		] )( 'never makes a save %s in another tab', async ( _, email, age ) => {
			askedForInAnotherTab( email, Date.now() - age );
			load();
			await flush( 1000 );
			expect( global.fetch ).not.toHaveBeenCalled();
			expect( pressed() ).toBe( 'false' );
		} );

		it.each( [
			[ 'for another address', 'other@example.test' ],
			[ 'before any address was given', '' ],
		] )( 'drops a save left behind in this tab %s', async ( _, email ) => {
			askedForInAnotherTab( email );
			window.sessionStorage.setItem( INTENT_KEY, String( POST_ID ) );
			load();
			await flush( 1000 );
			expect( global.fetch ).not.toHaveBeenCalled();
			expect( storedIntent() ).toBeUndefined();
		} );

		it( 'never makes a save asked for on another story', async () => {
			window.localStorage.setItem( INTENT_KEY, JSON.stringify( { 99: { email: 'reader@example.test', time: Date.now() } } ) );
			load();
			await flush( 1000 );
			expect( global.fetch ).not.toHaveBeenCalled();
		} );

		it( 'does not save again when another tab finished the save', async () => {
			load( { signedIn: false } );
			button().click();
			window.localStorage.removeItem( INTENT_KEY );
			window.dispatchEvent( new StorageEvent( 'storage', { key: INTENT_KEY } ) );
			emitReader( true );
			await flush( 1000 );
			expect( global.fetch ).not.toHaveBeenCalled();
		} );

		it( 'leaves alone a save another tab is signing in for', () => {
			askedForInAnotherTab( 'reader@example.test' );
			load( { signedIn: false } );
			expect( storedIntent() ).toBeDefined();
		} );

		it( 'forgets every save when the reader signs out', () => {
			load();
			askedForInAnotherTab( 'reader@example.test' );
			emitReader( false );
			expect( storedIntent() ).toBeUndefined();
		} );

		it( 'leaves the save to the next page when the reload cuts it short', async () => {
			load( { signedIn: false } );
			button().click();
			global.fetch.mockImplementation( () => {
				window.dispatchEvent( new Event( 'beforeunload' ) );
				return Promise.reject( new TypeError( 'Failed to fetch' ) );
			} );
			await signIn();
			await flush( 1000 );
			expect( snackbars() ).toEqual( [] );
			expect( storedIntent() ).toBeDefined();
		} );

		it( 'takes the save back when it fails', async () => {
			load( { signedIn: false } );
			button().click();
			global.fetch.mockImplementation( () => reply( {}, 500 ) );
			await signIn();
			await flush( 1000 );
			expect( pressed() ).toBe( 'false' );
			expect( snackbars() ).toEqual( [ LABELS.save_failed ] );
			expect( storedIntent() ).toBeUndefined();
		} );

		it( 'remembers the story when signing in has its own page, and forgets it if they come back signed out', () => {
			isPageMode.mockReturnValue( true );
			load( { signedIn: false } );
			button().click();
			expect( goToSignInPage ).toHaveBeenCalled();
			expect( ras.openAuthModal ).not.toHaveBeenCalled();
			expect( storedIntent() ).toBeDefined();

			window.dispatchEvent( Object.assign( new Event( 'pageshow' ), { persisted: true } ) );
			expect( storedIntent() ).toBeUndefined();

			button().click();
			load( { signedIn: false } );
			expect( storedIntent() ).toBeUndefined();
		} );

		it( 'shows a story saved before, for a reader who signs in another way', () => {
			load( { signedIn: false } );
			listeners.session.forEach( callback => callback( { detail: { saved_stories: [ POST_ID ] } } ) );
			expect( pressed() ).toBe( 'true' );
		} );

		it( 'asks a reader whose session ended to sign in again', async () => {
			load();
			global.fetch
				.mockImplementationOnce( () => reply( { code: 'rest_cookie_invalid_nonce' }, 403 ) )
				.mockImplementationOnce( () => Promise.resolve( { ok: false, status: 400, text: () => Promise.resolve( '0' ) } ) );
			window.newspack_reader_data.nonce_url = '/nonce';
			button().click();
			await flush();
			expect( pressed() ).toBe( 'false' );
			expect( ras.openAuthModal ).toHaveBeenCalled();
		} );

		it( 'says a story was not removed when the session ended', async () => {
			load( { isSaved: '1' } );
			global.fetch
				.mockImplementationOnce( () => reply( { code: 'rest_cookie_invalid_nonce' }, 403 ) )
				.mockImplementationOnce( () => Promise.resolve( { ok: false, status: 400, text: () => Promise.resolve( '0' ) } ) );
			window.newspack_reader_data.nonce_url = '/nonce';
			button().click();
			await flush();
			expect( pressed() ).toBe( 'false' );
			expect( snackbars() ).toEqual( [ LABELS.signed_out ] );
		} );
	} );
} );
