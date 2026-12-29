import notices from '../newspack-ui/js/notices';
import { goToSignInPage, isPageMode } from '../reader-activation-auth/sign-in-page';

jest.mock( '../reader-activation-auth/sign-in-page', () => ( { goToSignInPage: jest.fn(), isPageMode: jest.fn( () => false ) } ) );

const POST_ID = 41;
const INTENT_KEY = 'newspack_save_story_intent';
const LABELS = {
	saved: 'Saved to My Account.',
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
		<a href="https://example.test/story/" role="button" aria-pressed="false" aria-label="Save this story" data-newspack-save-story="${ POST_ID }"><span class="newspack-save-story__label">Save</span></a>`;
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
		button: { save: 'Save', saved: 'Saved', save_name: 'Save this story', saved_name: 'Saved story' },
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
		document.cookie = 'np_auth_reader=; max-age=0; path=/';
		goToSignInPage.mockClear();
		isPageMode.mockReturnValue( false );
		global.fetch = jest.fn( ( url, { method } = {} ) => reply( { id: POST_ID, saved: 'POST' === method, saved_at: 1234 } ) );
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'shows what the server says for a signed-in reader', () => {
		load( { isSaved: '1' } );
		expect( pressed() ).toBe( 'true' );
		expect( button().textContent ).toBe( 'Saved' );
		expect( button().getAttribute( 'aria-label' ) ).toBe( 'Saved story' );
	} );

	it( 'saves at once and offers Undo, which removes the story', async () => {
		load();
		button().focus();
		button().click();
		expect( pressed() ).toBe( 'true' );
		await flush();
		expect( snackbars() ).toEqual( [ 'Saved to My Account. Undo' ] );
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

			config.onDismiss();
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
			expect( snackbars() ).toEqual( [ 'Saved to My Account. Undo' ] );
			await flush( 2000 );
			expect( window.sessionStorage.getItem( INTENT_KEY ) ).toBeNull();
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
			expect( snackbars() ).toEqual( [ 'Saved to My Account. Undo' ] );
			expect( global.fetch ).not.toHaveBeenCalled();
			await flush( 2000 );
			expect( window.sessionStorage.getItem( INTENT_KEY ) ).toBeNull();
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
			expect( JSON.parse( window.sessionStorage.getItem( INTENT_KEY ) ).done ).toBe( true );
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

		it( 'finishes a save the reload cut short', async () => {
			window.sessionStorage.setItem( INTENT_KEY, JSON.stringify( { postId: POST_ID, done: false, time: Date.now() } ) );
			load();
			await flush( 1000 );
			expect( requests()[ 0 ] ).toContain( 'POST' );
			expect( pressed() ).toBe( 'true' );
			expect( snackbars() ).toEqual( [ 'Saved to My Account. Undo' ] );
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
			expect( JSON.parse( window.sessionStorage.getItem( INTENT_KEY ) ).done ).toBe( false );
		} );

		it( 'takes the save back when it fails', async () => {
			load( { signedIn: false } );
			button().click();
			global.fetch.mockImplementation( () => reply( {}, 500 ) );
			await signIn();
			await flush( 1000 );
			expect( pressed() ).toBe( 'false' );
			expect( snackbars() ).toEqual( [ LABELS.save_failed ] );
			expect( window.sessionStorage.getItem( INTENT_KEY ) ).toBeNull();
		} );

		it( 'remembers the story when signing in has its own page, and forgets it if they come back signed out', () => {
			isPageMode.mockReturnValue( true );
			load( { signedIn: false } );
			button().click();
			expect( goToSignInPage ).toHaveBeenCalled();
			expect( ras.openAuthModal ).not.toHaveBeenCalled();
			expect( JSON.parse( window.sessionStorage.getItem( INTENT_KEY ) ).postId ).toBe( POST_ID );

			load( { signedIn: false } );
			expect( window.sessionStorage.getItem( INTENT_KEY ) ).toBeNull();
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
