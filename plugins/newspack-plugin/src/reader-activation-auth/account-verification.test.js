/**
 * A signed-in reader who asked for My Account and has not verified their email
 * gets a code and the modal's code step, and is taken to the page they asked
 * for once they verify. If no code can be sent they go to the account page and
 * its own verification prompt, never back to the page that sent them.
 */

jest.mock( './auth-modal', () => ( { openAuthModal: jest.fn(), getModalContainer: jest.fn() } ) );
jest.mock( './inline-verification', () => ( { sendVerificationOTP: jest.fn() } ) );

import { getModalContainer, openAuthModal } from './auth-modal';
import { sendVerificationOTP } from './inline-verification';
import { openAccountVerification } from './account-verification';

const RETURN_URL = 'https://example.test/my-account/edit-account/';

const flush = () => new Promise( resolve => setTimeout( resolve ) );

describe( 'openAccountVerification()', () => {
	let readerActivation;
	const originalLocation = window.location;

	beforeEach( () => {
		jest.clearAllMocks();
		delete window.location;
		window.location = { assign: jest.fn(), replace: jest.fn() };
		readerActivation = { setOTPTimer: jest.fn(), getOTPTimeRemaining: jest.fn( () => 0 ) };
		window.newspack_reader_activation_labels = {
			signin: { title: 'Sign in or register', success_title: 'Success! You’re signed in.' },
			verify_modal: { title: 'Verify your email address', success_title: 'Your email address is verified.' },
		};
		window.newspack_ras_config = {
			is_logged_in: true,
			verification_url: 'https://example.test/wp-admin/admin-ajax.php',
			account_return_url: RETURN_URL,
			account_verification_nonce: 'nonce-123',
		};
		sendVerificationOTP.mockResolvedValue( { success: true } );
	} );

	afterEach( () => {
		window.location = originalLocation;
	} );

	it( 'sends a code that returns the emailed link to the account page, then opens the code step', async () => {
		openAccountVerification( readerActivation );
		await flush();

		expect( sendVerificationOTP ).toHaveBeenCalledWith( {
			url: 'https://example.test/wp-admin/admin-ajax.php',
			nonce: 'nonce-123',
			redirectUrl: RETURN_URL,
		} );
		expect( readerActivation.setOTPTimer ).toHaveBeenCalled();
		expect( openAuthModal ).toHaveBeenCalledWith(
			expect.objectContaining( { skipAuthenticatedCheck: true, initialState: 'otp', closeOnSuccess: true } )
		);
	} );

	it( 'titles the modal for verifying the email address, not for signing in', async () => {
		openAccountVerification( readerActivation );
		await flush();

		const { labels } = openAuthModal.mock.calls[ 0 ][ 0 ];
		expect( labels.signin.title ).toBe( 'Verify your email address' );
		expect( labels.signin.success_title ).toBe( 'Your email address is verified.' );
	} );

	it( 'takes the reader to the page they asked for, once, after they verify', async () => {
		openAccountVerification( readerActivation );
		await flush();
		const { onSuccess } = openAuthModal.mock.calls[ 0 ][ 0 ];

		onSuccess();
		onSuccess();

		expect( window.location.assign ).toHaveBeenCalledTimes( 1 );
		expect( window.location.assign ).toHaveBeenCalledWith( RETURN_URL );
	} );

	it( 'leaves the reader where they are when they close the modal without verifying', async () => {
		openAccountVerification( readerActivation );
		await flush();

		expect( openAuthModal.mock.calls[ 0 ][ 0 ].onDismiss ).toBeUndefined();
		expect( window.location.assign ).not.toHaveBeenCalled();
	} );

	it( 'opens the code step without sending another code while one is still valid', () => {
		readerActivation.getOTPTimeRemaining.mockReturnValue( 120 );

		openAccountVerification( readerActivation );

		expect( sendVerificationOTP ).not.toHaveBeenCalled();
		expect( openAuthModal ).toHaveBeenCalledWith( expect.objectContaining( { initialState: 'otp' } ) );
	} );

	it( 'sends the reader to the account page with its verification prompt when no code can be sent', async () => {
		sendVerificationOTP.mockRejectedValue( new Error( 'nope' ) );

		openAccountVerification( readerActivation );
		await flush();

		expect( openAuthModal ).not.toHaveBeenCalled();
		const url = new URL( window.location.replace.mock.calls[ 0 ][ 0 ] );
		expect( url.origin + url.pathname ).toBe( RETURN_URL );
		expect( url.search ).not.toBe( '' );
	} );

	it( 'sends a reader with no code to send to the verify prompt, never back to the page that sent them', () => {
		delete window.newspack_ras_config.account_verification_nonce;

		openAccountVerification( readerActivation );

		const url = new URL( window.location.replace.mock.calls[ 0 ][ 0 ] );
		expect( url.origin + url.pathname ).toBe( RETURN_URL );
		expect( url.search ).not.toBe( '' );
		expect( window.location.assign ).not.toHaveBeenCalled();
		expect( sendVerificationOTP ).not.toHaveBeenCalled();
		expect( openAuthModal ).not.toHaveBeenCalled();
	} );

	it( 'falls back to the verify prompt when opening the modal throws after the code is sent', async () => {
		openAuthModal.mockImplementationOnce( () => {
			throw new Error( 'no modal' );
		} );

		openAccountVerification( readerActivation );
		await flush();

		expect( window.location.replace ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'marks the modal as verifying an account', async () => {
		openAccountVerification( readerActivation );
		await flush();

		expect( openAuthModal.mock.calls[ 0 ][ 0 ].verifyingAccount ).toBe( true );
	} );

	describe( 'when the modal is closed', () => {
		const closeAtStep = async step => {
			getModalContainer.mockReturnValue( { querySelector: () => ( { value: step } ) } );
			openAccountVerification( readerActivation );
			await flush();
			openAuthModal.mock.calls[ 0 ][ 0 ].onClose();
		};

		it( 'takes a reader who has verified to the page they asked for', async () => {
			await closeAtStep( 'success' );

			expect( window.location.assign ).toHaveBeenCalledWith( RETURN_URL );
		} );

		it( 'leaves a reader who has not verified where they are', async () => {
			await closeAtStep( 'otp' );

			expect( window.location.assign ).not.toHaveBeenCalled();
		} );

		it( 'goes once when the modal also reports success', async () => {
			await closeAtStep( 'success' );
			openAuthModal.mock.calls[ 0 ][ 0 ].onSuccess();

			expect( window.location.assign ).toHaveBeenCalledTimes( 1 );
		} );
	} );

	it( 'does nothing for a signed-in reader with no page to return to', () => {
		delete window.newspack_ras_config.account_return_url;

		openAccountVerification( readerActivation );

		expect( openAuthModal ).not.toHaveBeenCalled();
		expect( window.location.replace ).not.toHaveBeenCalled();
	} );

	it( 'opens the sign-in modal for a signed-out reader', () => {
		window.newspack_ras_config.is_logged_in = false;

		openAccountVerification( readerActivation );

		expect( sendVerificationOTP ).not.toHaveBeenCalled();
		expect( openAuthModal ).toHaveBeenCalledWith( expect.objectContaining( { closeOnSuccess: true } ) );
	} );
} );
