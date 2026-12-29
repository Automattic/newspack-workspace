import { claimIntent, followSignInPage, rememberIntent } from './intent';

const POST_ID = 41;
const EMAIL = 'reader@example.test';
const STORY = window.location.origin + '/story/?p=41';

/**
 * Ask to save the story, then open the sign-in page in the same tab and give an address there.
 *
 * @param {string} returnUrl Where the sign-in page returns to, if anywhere.
 */
const signInOnPage = returnUrl => {
	window.history.replaceState( {}, '', STORY );
	rememberIntent( POST_ID );
	window.history.replaceState( {}, '', '/my-account/' + ( returnUrl ? '?redirect=' + encodeURIComponent( returnUrl ) : '' ) );
	const listeners = [];
	followSignInPage( { on: ( _, callback ) => listeners.push( callback ), getReader: () => ( { email: EMAIL } ) } );
	listeners.forEach( callback => callback() );
	// The emailed link opens a tab that shares only the lasting storage.
	window.sessionStorage.clear();
};

describe( 'A save that goes through the sign-in page', () => {
	afterEach( () => {
		window.localStorage.clear();
		window.sessionStorage.clear();
	} );

	it( 'goes to the reader whose address was given there, in any tab', () => {
		signInOnPage( STORY );
		expect( claimIntent( POST_ID, 'other@example.test' ) ).toBe( false );
		signInOnPage( STORY );
		expect( claimIntent( POST_ID, EMAIL ) ).toBe( true );
	} );

	it.each( [
		[ 'another page', window.location.origin + '/other-story/' ],
		[ 'My Account', '' ],
	] )( 'is dropped when the reader signs in for %s', ( _, returnUrl ) => {
		signInOnPage( returnUrl );
		expect( claimIntent( POST_ID, EMAIL ) ).toBe( false );
		expect( window.localStorage ).toHaveLength( 0 );
	} );
} );
