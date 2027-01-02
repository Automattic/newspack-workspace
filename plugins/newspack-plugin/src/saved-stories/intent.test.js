import { claimIntent, followSignInPage, rememberIntent } from './intent';

const POST_ID = 41;
const EMAIL = 'reader@example.test';
const STORY = window.location.origin + '/story/?p=41';
const AUTH_FORM = '<div class="newspack-reader-auth"><form><input name="npe"></form></div>';
const LOST_PASSWORD_FORM = '<form class="lost_reset_password"><input name="user_login"></form>';

let listeners;

/**
 * Open the sign-in page in the tab the save was asked for in.
 *
 * @param {string}  returnUrl      Where the page returns to, if anywhere.
 * @param {boolean} isLostPassword Whether it shows the lost password form.
 */
const openSignInPage = ( returnUrl, isLostPassword = false ) => {
	window.history.replaceState( {}, '', '/my-account/' + ( returnUrl ? '?redirect=' + encodeURIComponent( returnUrl ) : '' ) );
	document.body.innerHTML = isLostPassword ? LOST_PASSWORD_FORM : AUTH_FORM;
	listeners = { reader: [], activity: [] };
	followSignInPage( { on: ( event, callback ) => listeners[ event ].push( callback ), getReader: () => ( { email: EMAIL } ) }, isLostPassword );
};

const submit = email => {
	document.querySelector( 'input' ).value = email;
	document.querySelector( 'form' ).dispatchEvent( new Event( 'submit', { bubbles: true, cancelable: true } ) );
};

const emit = ( event, detail ) => listeners[ event ].forEach( callback => callback( { detail } ) );

describe( 'A save that goes through the sign-in page', () => {
	beforeEach( () => {
		window.localStorage.clear();
		window.sessionStorage.clear();
		window.history.replaceState( {}, '', STORY );
		rememberIntent( POST_ID );
	} );

	/** Whether the save goes to a reader in a tab that shares only the lasting storage. */
	const goesTo = email => {
		window.sessionStorage.clear();
		return claimIntent( POST_ID, email );
	};

	it.each( [
		[ EMAIL, true ],
		[ 'other@example.test', false ],
	] )( 'goes only to the reader whose address was given there: %s, %s', ( email, isTheirs ) => {
		openSignInPage( STORY );
		submit( EMAIL );
		expect( goesTo( email ) ).toBe( isTheirs );
	} );

	it( 'goes to the reader who signs in with Google there', () => {
		openSignInPage( STORY );
		emit( 'activity', { action: 'reader_logged_in', data: { email: EMAIL, sso: true } } );
		expect( goesTo( EMAIL ) ).toBe( true );
	} );

	it( 'does not go to a reader who signs in from another tab', () => {
		openSignInPage( STORY );
		emit( 'reader', { email: EMAIL, authenticated: true } );
		expect( goesTo( EMAIL ) ).toBe( false );
	} );

	it( 'outlasts a password reset, whose later steps lose the return address', () => {
		openSignInPage( STORY, true );
		submit( EMAIL );
		openSignInPage( '', true );
		expect( goesTo( EMAIL ) ).toBe( true );
	} );

	it.each( [
		[ 'another page', window.location.origin + '/other-story/', false ],
		[ 'My Account', '', false ],
		[ 'another page, from the lost password form', window.location.origin + '/other-story/', true ],
	] )( 'is dropped when the reader signs in for %s', ( _, returnUrl, isLostPassword ) => {
		openSignInPage( returnUrl, isLostPassword );
		submit( EMAIL );
		expect( goesTo( EMAIL ) ).toBe( false );
		expect( window.localStorage ).toHaveLength( 0 );
	} );
} );
