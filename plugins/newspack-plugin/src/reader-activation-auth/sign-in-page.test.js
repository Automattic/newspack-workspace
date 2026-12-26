jest.mock( './inline-verification', () => ( { sendVerificationOTP: jest.fn() } ) );

import { sendVerificationOTP } from './inline-verification';
import { getSignInPageUrl, isPageMode, isStaleSignInHref, startPageVerification } from './sign-in-page';

const ACCOUNT_URL = 'https://example.test/my-account/';

beforeEach( () => {
	window.newspack_ras_config = { account_url: ACCOUNT_URL };
} );

afterEach( () => {
	delete window.newspack_ras_config;
} );

describe( 'isPageMode', () => {
	it( 'is true only when the sign-in display is the page', () => {
		expect( isPageMode() ).toBe( false );
		window.newspack_ras_config.sign_in_display = 'modal';
		expect( isPageMode() ).toBe( false );
		window.newspack_ras_config.sign_in_display = 'page';
		expect( isPageMode() ).toBe( true );
	} );
} );

describe( 'getSignInPageUrl', () => {
	it( 'adds the page as the return URL, without its hash', () => {
		expect( getSignInPageUrl( 'https://example.test/story/#signin_modal' ) ).toBe(
			'https://example.test/my-account/?redirect=https%3A%2F%2Fexample.test%2Fstory%2F'
		);
	} );

	it( 'drops an off-site return URL', () => {
		expect( getSignInPageUrl( 'https://evil.test/' ) ).toBe( ACCOUNT_URL );
	} );

	it( 'drops a non-http return URL', () => {
		expect( getSignInPageUrl( 'javascript:alert(1)' ) ).toBe( ACCOUNT_URL );
	} );

	it( 'does not return a reader to the account page itself', () => {
		expect( getSignInPageUrl( ACCOUNT_URL ) ).toBe( ACCOUNT_URL );
		expect( getSignInPageUrl( `${ ACCOUNT_URL }#verify_modal` ) ).toBe( ACCOUNT_URL );
	} );
} );

describe( 'isStaleSignInHref', () => {
	it( 'is true for an account link that carries a return URL', () => {
		expect( isStaleSignInHref( 'https://example.test/my-account/?redirect=x' ) ).toBe( true );
	} );

	it( 'is false for a page whose URL only starts like the account URL', () => {
		expect( isStaleSignInHref( 'https://example.test/my-account/group/?redirect=x' ) ).toBe( false );
		expect( isStaleSignInHref( 'https://example.test/my-account-help/?redirect=x' ) ).toBe( false );
		expect( isStaleSignInHref( 'https://other.test/my-account/?redirect=x' ) ).toBe( false );
	} );

	it( 'is false for the modal link and the plain account URL', () => {
		expect( isStaleSignInHref( '#' ) ).toBe( false );
		expect( isStaleSignInHref( ACCOUNT_URL ) ).toBe( false );
	} );
} );

describe( 'startPageVerification', () => {
	const STORY = 'https://example.test/story/';
	const originalLocation = window.location;
	const flush = () => new Promise( resolve => setTimeout( resolve ) );
	let readerActivation;
	let container;

	beforeEach( () => {
		jest.clearAllMocks();
		delete window.location;
		window.location = { assign: jest.fn() };
		document.body.innerHTML = `
			<div class="newspack-sign-in-page">
				<div class="newspack-reader-auth">
					<h2 data-action="signin">Sign in or register</h2>
					<button type="button" data-back data-back-target="signin">Use a different email</button>
				</div>
			</div>`;
		container = document.querySelector( '.newspack-reader-auth' );
		container.setFormAction = jest.fn( action => container.formActionCallback?.( action ) );
		readerActivation = { setOTPTimer: jest.fn(), getOTPTimeRemaining: jest.fn( () => 0 ) };
		window.newspack_reader_activation_labels = {
			signin: { title: 'Sign in or register', success_title: 'Success! You’re signed in.' },
			verify_modal: { title: 'Verify your email address', success_title: 'Your email address is verified.' },
		};
		window.newspack_ras_config = {
			account_url: ACCOUNT_URL,
			verification_url: 'https://example.test/wp-admin/admin-ajax.php',
			account_verification_nonce: 'nonce-123',
			sign_in_return_url: STORY,
		};
		sendVerificationOTP.mockResolvedValue( { success: true } );
	} );

	afterEach( () => {
		window.location = originalLocation;
		document.body.innerHTML = '';
	} );

	it( 'sends a code whose emailed link returns the reader where they were headed', async () => {
		startPageVerification( readerActivation );
		await flush();

		expect( sendVerificationOTP ).toHaveBeenCalledWith( {
			url: 'https://example.test/wp-admin/admin-ajax.php',
			nonce: 'nonce-123',
			redirectUrl: STORY,
		} );
	} );

	it( 'shows the code step on the page, titled for verifying', async () => {
		startPageVerification( readerActivation );
		await flush();

		expect( readerActivation.setOTPTimer ).toHaveBeenCalled();
		expect( container.config ).toEqual( expect.objectContaining( { verifyingAccount: true, skipNewslettersSignup: true } ) );
		expect( container.config.labels.signin.title ).toBe( 'Verify your email address' );
		expect( container.config.labels.signin.success_title ).toBe( 'Your email address is verified.' );
		expect( container.setFormAction ).toHaveBeenCalledWith( 'otp', true );
		expect( container.querySelector( 'h2' ).textContent ).toBe( 'Verify your email address' );
		expect( container.querySelector( '[data-back-target]' ).hidden ).toBe( true );
	} );

	it( 'keeps the form hidden until the code step shows', async () => {
		startPageVerification( readerActivation );

		expect( container.hidden ).toBe( true );
		expect( container.setFormAction ).not.toHaveBeenCalled();

		await flush();

		expect( container.hidden ).toBe( false );
	} );

	it( 'takes the reader where they were headed once verified', async () => {
		startPageVerification( readerActivation );
		await flush();

		container.authCallback();

		expect( window.location.assign ).toHaveBeenCalledWith( STORY );
	} );

	it( 'sends the reader to the account page’s own prompt when no code can be sent', async () => {
		sendVerificationOTP.mockRejectedValue( new Error( 'nope' ) );

		startPageVerification( readerActivation );
		await flush();

		expect( window.location.assign ).toHaveBeenCalledWith( `${ ACCOUNT_URL }?verify=manual` );
		expect( container.setFormAction ).not.toHaveBeenCalled();
	} );

	it( 'reuses a code sent a moment ago instead of sending another', async () => {
		readerActivation.getOTPTimeRemaining.mockReturnValue( 30 );

		startPageVerification( readerActivation );
		await flush();

		expect( sendVerificationOTP ).not.toHaveBeenCalled();
		expect( container.setFormAction ).toHaveBeenCalledWith( 'otp', true );
	} );
} );
