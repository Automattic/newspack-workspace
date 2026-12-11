/**
 * The account link's existing click handler steps aside when the page has the My
 * Account drawer, so a signed-in reader's click opens the drawer. Without the
 * drawer, a signed-out visitor's click still opens the sign-in modal. A visitor who
 * signs in on the page gets the drawer added, so their next click opens it too.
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

const { connectDrawerTrigger, openDrawer } = jest.requireActual( '../newspack-ui/js/drawers' );
window.newspackUI = { connectDrawerTrigger, openDrawer };

const ACCOUNT_URL = 'https://example.test/my-account/';

/**
 * Render the account link, and the drawer for a signed-in reader, then load the
 * reader-auth script.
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
		${
			signedIn
				? `<div id="newspack-reader-account-drawer" class="newspack-ui__modal-container newspack-ui__modal-container--drawer" data-state="closed" data-side="right" data-drawer-ready>
			<div class="newspack-ui__modal"></div>
		</div>`
				: ''
		}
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
	delete window.newspackUI.setupModal;
	delete window.newspack_reader_data;
	delete global.fetch;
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
	it( 'opens the drawer for a signed-in reader instead of the sign-in flow', () => {
		const authModal = boot( true );
		const event = clickAccountLink();
		expect( event.defaultPrevented ).toBe( true );
		expect( document.getElementById( 'newspack-reader-account-drawer' ).dataset.state ).toBe( 'open' );
		expect( authModal.openAuthModal ).not.toHaveBeenCalled();
	} );

	it( 'still opens the sign-in modal for a signed-out visitor, without loading the drawer', () => {
		const authModal = boot( false );
		window.newspack_ras_config.account_drawer_url = 'https://example.test/wp-json/newspack/v1/my-account/drawer';
		window.newspack_reader_data = { nonce_url: 'https://example.test/wp-admin/admin-ajax.php?action=newspack_reader_nonce' };
		window.newspackUI.setupModal = jest.fn();
		global.fetch = jest.fn();
		const onReader = window.newspackReaderActivation.on.mock.calls.find( ( [ name ] ) => 'reader' === name )[ 1 ];
		onReader();
		expect( global.fetch ).not.toHaveBeenCalled();

		const event = clickAccountLink();
		expect( event.defaultPrevented ).toBe( true );
		expect( authModal.openAuthModal ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'opens the drawer for a reader who signed in on the page, not the My Account page', async () => {
		const authModal = boot( false );
		window.newspack_ras_config.account_drawer_url = 'https://example.test/wp-json/newspack/v1/my-account/drawer';
		window.newspack_reader_data = { nonce_url: 'https://example.test/wp-admin/admin-ajax.php?action=newspack_reader_nonce' };
		window.newspackUI.setupModal = jest.fn( modal => modal.setAttribute( 'data-drawer-ready', '' ) );
		global.fetch = jest.fn( url =>
			Promise.resolve(
				url === window.newspack_reader_data.nonce_url
					? { ok: true, status: 200, json: () => Promise.resolve( { nonce: 'reader-nonce', user_id: 7 } ) }
					: {
							ok: true,
							status: 200,
							json: () =>
								Promise.resolve( {
									html: '<dialog id="newspack-reader-account-drawer" class="newspack-ui__modal-container newspack-ui__modal-container--drawer" data-state="closed"><div class="newspack-ui__modal"></div></dialog>',
								} ),
					  }
			)
		);

		window.newspackReaderActivation.getReader = () => ( { authenticated: true } );
		const onReader = window.newspackReaderActivation.on.mock.calls.find( ( [ name ] ) => 'reader' === name )[ 1 ];
		onReader();
		jest.useRealTimers();
		await new Promise( resolve => setTimeout( resolve, 0 ) );

		const event = clickAccountLink();
		expect( event.defaultPrevented ).toBe( true );
		expect( document.getElementById( 'newspack-reader-account-drawer' ).dataset.state ).toBe( 'open' );
		expect( authModal.openAuthModal ).not.toHaveBeenCalled();
	} );
} );
