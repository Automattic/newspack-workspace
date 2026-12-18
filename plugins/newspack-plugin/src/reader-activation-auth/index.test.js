/**
 * The reader-auth script's hash routes, and the account link's click handler, which
 * sends every click through the sign-in modal: it signs a visitor in, and sends a
 * signed-in reader on to the link.
 */

const mockGetModalContainer = jest.fn( () => null );
const mockOpenAuthModal = jest.fn();
const mockOpenAccountVerification = jest.fn();

jest.mock( './auth-modal', () => ( {
	SIGN_IN_MODAL_HASHES: [ 'signin_modal', 'register_modal' ],
	VERIFY_MODAL_HASH: 'verify_modal',
	getModalContainer: mockGetModalContainer,
	openAuthModal: mockOpenAuthModal,
} ) );
jest.mock( './account-verification', () => ( { openAccountVerification: mockOpenAccountVerification } ) );
jest.mock( './verification-modal', () => ( { openVerificationModal: jest.fn() } ) );
jest.mock( './auth-form', () => ( {} ) );

const ACCOUNT_URL = 'https://example.test/my-account/';

/**
 * Render the account link, then load the reader-auth script.
 *
 * @param {boolean} signedIn Whether the reader is signed in.
 * @return {Object} The auth-modal mock.
 */
function boot( signedIn ) {
	document.body.innerHTML = `
		<a class="newspack-reader__account-link" data-newspack-reader-account-link data-labels='{"signedin":"My Account","signedout":"Sign in"}' href="${
			signedIn ? ACCOUNT_URL : '#'
		}">
			<span class="newspack-reader__account-link__label">My Account</span>
		</a>
	`;
	window.newspack_ras_config = { account_url: ACCOUNT_URL };
	window.newspackReaderActivation = { on: jest.fn(), getReader: () => ( { authenticated: signedIn } ) };
	window.newspackRAS = [];
	let authModal;
	jest.isolateModules( () => {
		authModal = require( './auth-modal' );
		require( './index' );
	} );
	window.newspackRAS.forEach( callback => callback( { getReader: () => ( {} ), setOTPTimer: jest.fn(), dispatchActivity: jest.fn() } ) );
	return authModal;
}

/**
 * Click the account link the way a reader would.
 *
 * @return {MouseEvent} The event.
 */
function clickAccountLink() {
	const event = new MouseEvent( 'click', { bubbles: true, cancelable: true, button: 0 } );
	document.querySelector( '.newspack-reader__account-link' ).dispatchEvent( event );
	return event;
}

beforeEach( () => {
	jest.useFakeTimers();
} );

afterEach( () => {
	jest.useRealTimers();
	document.body.innerHTML = '';
	jest.clearAllMocks();
} );

describe( 'reader-auth hash routes', () => {
	const bootAt = hash => {
		window.location.hash = hash;
		mockGetModalContainer.mockReturnValue( { setFormAction: jest.fn() } );
		boot( true );
		jest.runOnlyPendingTimers();
	};

	afterEach( () => {
		window.location.hash = '';
		mockGetModalContainer.mockReturnValue( null );
		jest.clearAllMocks();
	} );

	it( 'verifies the reader in the modal for #verify_modal, and does not open the sign-in modal', () => {
		bootAt( '#verify_modal' );

		expect( mockOpenAccountVerification ).toHaveBeenCalled();
		expect( mockOpenAuthModal ).not.toHaveBeenCalled();
	} );

	it( 'still opens the sign-in modal for #signin_modal, without verifying anyone', () => {
		bootAt( '#signin_modal' );

		expect( mockOpenAuthModal ).toHaveBeenCalled();
		expect( mockOpenAccountVerification ).not.toHaveBeenCalled();
	} );
} );

describe( 'reader-auth account link', () => {
	it.each( [
		[ 'a signed-in reader', true, ACCOUNT_URL ],
		[ 'a signed-out visitor', false, '#' ],
	] )( 'sends %s through the sign-in modal', ( _, signedIn, href ) => {
		const authModal = boot( signedIn );
		const event = clickAccountLink();
		expect( event.defaultPrevented ).toBe( true );
		expect( authModal.openAuthModal ).toHaveBeenCalledTimes( 1 );
		const [ config ] = authModal.openAuthModal.mock.calls[ 0 ];
		expect( config.closeOnSuccess ).toBe( true );
		expect( typeof config.onSuccess ).toBe( '#' === href ? 'undefined' : 'function' );
	} );
} );
