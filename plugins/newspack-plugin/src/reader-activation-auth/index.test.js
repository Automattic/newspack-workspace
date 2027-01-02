/**
 * The reader-auth script's hash routes, and the account link's click handler, which
 * sends every click through the sign-in modal: it signs a visitor in, and sends a
 * signed-in reader on to the link.
 */

const mockGetModalContainer = jest.fn( () => null );
const mockOpenAuthModal = jest.fn();
const mockOpenAccountVerification = jest.fn();
const mockGoToSignInPage = jest.fn();
const mockStartPageVerification = jest.fn();
const mockFollowSignInPage = jest.fn();

jest.mock( './auth-modal', () => ( {
	SIGN_IN_MODAL_HASHES: [ 'signin_modal', 'register_modal' ],
	VERIFY_MODAL_HASH: 'verify_modal',
	getModalContainer: mockGetModalContainer,
	openAuthModal: mockOpenAuthModal,
} ) );
jest.mock( './account-verification', () => ( { openAccountVerification: mockOpenAccountVerification } ) );
jest.mock( './verification-modal', () => ( { openVerificationModal: jest.fn() } ) );
jest.mock( './auth-form', () => ( {} ) );
jest.mock( '../saved-stories/intent', () => ( { followSignInPage: mockFollowSignInPage } ) );
jest.mock( './sign-in-page', () => ( {
	...jest.requireActual( './sign-in-page' ),
	goToSignInPage: mockGoToSignInPage,
	startPageVerification: mockStartPageVerification,
} ) );

const ACCOUNT_URL = 'https://example.test/my-account/';

/**
 * Render the account link, then load the reader-auth script.
 *
 * @param {boolean} signedIn Whether the reader is signed in.
 * @param {Object}  config   Overrides for the reader-auth config.
 * @param {string}  href     The account link's href, when it differs from the default.
 * @param {string}  extra    Extra markup to render after the account link.
 * @return {Object} The auth-modal mock.
 */
function boot( signedIn, config = {}, href = undefined, extra = '' ) {
	document.body.innerHTML = `
		<a class="newspack-reader__account-link" data-newspack-reader-account-link data-labels='{"signedin":"My Account","signedout":"Sign in"}' href="${
			href ?? ( signedIn ? ACCOUNT_URL : '#' )
		}">
			<span class="newspack-reader__account-link__label">My Account</span>
		</a>
		${ extra }
	`;
	window.newspack_ras_config = { account_url: ACCOUNT_URL, ...config };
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

describe( 'reader-auth in Page mode', () => {
	const PAGE_MODE = { sign_in_display: 'page' };
	const bootAt = ( hash, config = PAGE_MODE, extra = '' ) => {
		window.location.hash = hash;
		mockGetModalContainer.mockReturnValue( { setFormAction: jest.fn() } );
		boot( false, config, undefined, extra );
		jest.runOnlyPendingTimers();
	};

	afterEach( () => {
		window.location.hash = '';
		mockGetModalContainer.mockReturnValue( null );
	} );

	it.each( [ '#signin_modal', '#register_modal' ] )( '%s in Page mode goes to the sign-in page and does not open the modal', hash => {
		bootAt( hash );

		expect( mockGoToSignInPage ).toHaveBeenCalledWith( 'http://localhost/' );
		expect( window.location.hash ).toBe( '' );
		expect( mockOpenAuthModal ).not.toHaveBeenCalled();
	} );

	it( 'follows a story being saved on the sign-in page, and leaves other pages alone', () => {
		mockFollowSignInPage.mockClear();
		boot( false );
		expect( mockFollowSignInPage ).not.toHaveBeenCalled();
		boot( false, { sign_in_display: 'page', sign_in_page: '1' } );
		expect( mockFollowSignInPage ).toHaveBeenLastCalledWith( expect.anything(), false );
		boot( false, { sign_in_display: 'page', sign_in_page: '1', sign_in_lost_password: '1' } );
		expect( mockFollowSignInPage ).toHaveBeenLastCalledWith( expect.anything(), true );
	} );

	it( '#signin_modal on the sign-in page focuses the inline email field instead of navigating', () => {
		bootAt(
			'#signin_modal',
			{ ...PAGE_MODE, sign_in_page: '1' },
			'<div class="newspack-reader-auth"><form><input type="email" name="npe" /></form></div>'
		);

		expect( document.activeElement ).toBe( document.querySelector( 'input[name="npe"]' ) );
		expect( mockGoToSignInPage ).not.toHaveBeenCalled();
		expect( mockOpenAuthModal ).not.toHaveBeenCalled();
	} );

	describe( '#verify_modal', () => {
		const originalLocation = window.location;
		const mockAssign = jest.fn();

		beforeEach( () => {
			Object.defineProperty( window, 'location', {
				configurable: true,
				value: {
					...originalLocation,
					hash: '#verify_modal',
					href: 'http://localhost/story/',
					pathname: '/story/',
					search: '',
					assign: mockAssign,
				},
			} );
		} );

		afterEach( () => {
			Object.defineProperty( window, 'location', { configurable: true, value: originalLocation } );
		} );

		it( '#verify_modal on the sign-in page clears the hash and leaves verifying to the page', () => {
			const replaceState = jest.spyOn( window.history, 'replaceState' ).mockImplementation( () => {} );
			boot( true, { ...PAGE_MODE, sign_in_page: '1', is_logged_in: true, account_verification_nonce: 'nonce-123' } );

			expect( replaceState ).toHaveBeenCalledWith( window.history.state, '', '/story/' );
			expect( mockStartPageVerification ).toHaveBeenCalled();
			expect( mockAssign ).not.toHaveBeenCalled();
			expect( mockOpenAccountVerification ).not.toHaveBeenCalled();
			replaceState.mockRestore();
		} );

		it( '#verify_modal in Page mode goes to the account page', () => {
			mockGetModalContainer.mockReturnValue( { setFormAction: jest.fn() } );
			boot( true, PAGE_MODE );

			expect( mockAssign ).toHaveBeenCalledWith( ACCOUNT_URL );
			expect( mockGoToSignInPage ).not.toHaveBeenCalled();
			expect( mockStartPageVerification ).not.toHaveBeenCalled();
			expect( mockOpenAccountVerification ).not.toHaveBeenCalled();
		} );
	} );

	it( 'a signed-out click on a cached "#" account link goes to the page in Page mode', () => {
		boot( false, PAGE_MODE );
		const event = clickAccountLink();

		expect( event.defaultPrevented ).toBe( true );
		expect( mockGoToSignInPage ).toHaveBeenCalled();
		expect( mockOpenAuthModal ).not.toHaveBeenCalled();
	} );

	it( 'a "#" account link with a data-redirect returns the reader there in Page mode', () => {
		boot( false, PAGE_MODE );
		document.querySelector( '.newspack-reader__account-link' ).setAttribute( 'data-redirect', 'https://example.test/donate/' );
		clickAccountLink();

		expect( mockGoToSignInPage ).toHaveBeenCalledWith( 'https://example.test/donate/' );
	} );

	it( 'a cached "#" account link clicked on the sign-in page focuses the email field and keeps the page', () => {
		boot(
			false,
			{ ...PAGE_MODE, sign_in_page: '1' },
			undefined,
			'<div class="newspack-reader-auth"><form><input type="email" name="npe" /></form></div>'
		);
		const event = clickAccountLink();

		expect( event.defaultPrevented ).toBe( true );
		expect( document.activeElement ).toBe( document.querySelector( 'input[name="npe"]' ) );
		expect( mockGoToSignInPage ).not.toHaveBeenCalled();
		expect( mockOpenAuthModal ).not.toHaveBeenCalled();
	} );

	it( 'links to the account URL are not intercepted in Page mode', () => {
		boot( false, PAGE_MODE, `${ ACCOUNT_URL }?redirect=https%3A%2F%2Fexample.test%2Fstory%2F` );
		const event = clickAccountLink();

		expect( event.defaultPrevented ).toBe( false );
		expect( mockGoToSignInPage ).not.toHaveBeenCalled();
		expect( mockOpenAuthModal ).not.toHaveBeenCalled();
	} );
} );

describe( 'reader-auth in Modal mode', () => {
	it( 'a Page-mode href clicked in Modal mode opens the modal and stays put on success', () => {
		const authModal = boot( false, { sign_in_display: 'modal' }, `${ ACCOUNT_URL }?redirect=https%3A%2F%2Fexample.test%2Fstory%2F` );
		const event = clickAccountLink();

		expect( event.defaultPrevented ).toBe( true );
		expect( authModal.openAuthModal ).toHaveBeenCalledTimes( 1 );
		expect( authModal.openAuthModal.mock.calls[ 0 ][ 0 ].onSuccess ).toBeUndefined();
	} );
} );
