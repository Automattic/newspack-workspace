/**
 * A reader who creates an account with the Reader Registration block is signed
 * in by a cookie that comes with the response headers, before the block reads
 * the response body. The reader-activation library checks for that cookie every
 * second, so it can report the reader as signed in while the block still waits.
 * The block has to finish with its own response then, or nothing tells the page,
 * a content gate included, that a reader registered.
 */

import './view';

const VERIFICATION_MODAL_ID = 'newspack-my-account__newspack-reader-verification';

/**
 * What the register request resolves with for a new reader.
 */
const REGISTERED = {
	email: 'reader@example.test',
	authenticated: true,
	existing_user: false,
	verified: false,
	verification_nonce: 'nonce-123',
};

const PAGE = `
	<div class="newspack-registration">
		<form id="newspack-register-1" method="post">
			<input type="email" name="npe" />
			<input type="hidden" name="gate_post_id" value="42" />
			<button type="submit">Sign up</button>
			<div class="newspack-registration__response newspack-registration--hidden"></div>
		</form>
		<div class="newspack-registration__registration-success newspack-registration--hidden">
			<p>Thank you for registering!</p>
		</div>
	</div>
	<div id="${ VERIFICATION_MODAL_ID }" class="newspack-ui__modal-container" data-state="closed">
		<button type="button" data-send-otp>Send code</button>
	</div>
`;

/**
 * A stand-in for the reader-activation library with the part the block leans
 * on here: every change to the reader is announced to its listeners.
 *
 * @return {Object} The reader-activation stand-in.
 */
function createReaderActivation() {
	const listeners = [];
	let reader = { email: '', authenticated: false };
	const update = changes => {
		reader = { ...reader, ...changes };
		listeners.forEach( listener => listener( { detail: reader } ) );
	};
	return {
		on: ( event, listener ) => 'reader' === event && listeners.push( listener ),
		getReader: () => reader,
		setReaderEmail: email => update( { email } ),
		setAuthenticated: authenticated => update( { authenticated: Boolean( authenticated ) } ),
		dispatchActivity: jest.fn(),
		getOTPHash: () => null,
		setOTPTimer: jest.fn(),
	};
}

/**
 * Render the block, start its script and fill in the email address.
 *
 * @return {HTMLFormElement} The block's form.
 */
function renderBlock() {
	document.body.innerHTML = PAGE;
	window.newspackReaderActivation = createReaderActivation();
	window.newspackRAS.forEach( callback => callback( window.newspackReaderActivation ) );
	const form = document.querySelector( '.newspack-registration form' );
	const email = form.querySelector( 'input[name="npe"]' );
	email.value = REGISTERED.email;
	// jsdom has no named access to form controls.
	Object.defineProperty( form, 'npe', { value: email, configurable: true } );
	return form;
}

/**
 * The page's cookie check finding the auth cookie.
 */
function findAuthCookie() {
	window.newspackReaderActivation.setReaderEmail( REGISTERED.email );
	window.newspackReaderActivation.setAuthenticated( true );
}

const flush = () => new Promise( resolve => setTimeout( resolve, 0 ) );

describe( 'reader registration block', () => {
	let respondWithHeaders;
	let respondWithBody;
	let failToReadBody;

	/**
	 * Submit the form, then let the response headers arrive while the body is still on its way.
	 *
	 * @param {HTMLFormElement} form   The block's form.
	 * @param {number}          status The response status.
	 */
	const submitAndReceiveHeaders = async ( form, status = 200 ) => {
		form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await flush();
		const body = new Promise( ( resolve, reject ) => {
			respondWithBody = resolve;
			failToReadBody = reject;
		} );
		respondWithHeaders( { status, json: () => body } );
		await flush();
	};

	beforeEach( () => {
		window.newspack_ras_config = {};
		window.reader_registration_block_config = { verification_url: '', verification_nonce: '' };
		global.fetch = jest.fn( () => new Promise( resolve => ( respondWithHeaders = resolve ) ) );
	} );

	afterEach( () => {
		delete global.fetch;
		delete window.newspackReaderActivation;
	} );

	it( 'reports the registration when the cookie check finds the reader before the response is read', async () => {
		const form = renderBlock();
		await submitAndReceiveHeaders( form );

		findAuthCookie();
		respondWithBody( { message: 'Thank you for registering!', data: REGISTERED } );
		await flush();

		expect( window.newspackReaderActivation.dispatchActivity ).toHaveBeenCalledWith(
			'reader_registered',
			expect.objectContaining( { email: REGISTERED.email, gate_post_id: '42' } )
		);
		const success = document.querySelector( '.newspack-registration__registration-success' );
		expect( success.classList.contains( 'newspack-registration--hidden' ) ).toBe( false );
	} );

	it( 'opens the verification modal when the cookie check finds the reader before the response is read', async () => {
		window.newspack_ras_config = { verify_new_reader_accounts: true };
		const form = renderBlock();
		await submitAndReceiveHeaders( form );

		findAuthCookie();
		respondWithBody( { message: 'Thank you for registering!', data: REGISTERED } );
		await flush();

		expect( document.getElementById( VERIFICATION_MODAL_ID ).getAttribute( 'data-state' ) ).toBe( 'open' );
	} );

	it( 'still finishes for a reader who signs in elsewhere without submitting the form', () => {
		renderBlock();

		findAuthCookie();

		expect( document.querySelector( '.newspack-registration' ).classList.contains( 'newspack-registration--success' ) ).toBe( true );
	} );

	it( 'still finishes for a reader who signs in elsewhere after a failed registration', async () => {
		const form = renderBlock();
		await submitAndReceiveHeaders( form, 400 );
		respondWithBody( { message: 'Something went wrong.', data: {} } );
		await flush();

		findAuthCookie();

		expect( document.querySelector( '.newspack-registration' ).classList.contains( 'newspack-registration--success' ) ).toBe( true );
	} );

	it( 'finishes for a reader who signs in elsewhere while the registration is pending and then fails', async () => {
		const form = renderBlock();
		await submitAndReceiveHeaders( form, 400 );

		findAuthCookie();
		respondWithBody( { message: 'Something went wrong.', data: {} } );
		await flush();

		const container = document.querySelector( '.newspack-registration' );
		expect( container.classList.contains( 'newspack-registration--success' ) ).toBe( true );
		expect( container.classList.contains( 'newspack-registration--error' ) ).toBe( false );
		expect( form.querySelector( '.newspack-registration__response' ).classList.contains( 'newspack-registration--hidden' ) ).toBe( true );
	} );

	it( 'shows an error when the body of a successful response cannot be read', async () => {
		const form = renderBlock();
		await submitAndReceiveHeaders( form );

		failToReadBody( new SyntaxError( 'Unexpected end of JSON input' ) );
		await flush();

		const container = document.querySelector( '.newspack-registration' );
		expect( container.classList.contains( 'newspack-registration--success' ) ).toBe( false );
		expect( container.classList.contains( 'newspack-registration--error' ) ).toBe( true );
		const response = form.querySelector( '.newspack-registration__response' );
		expect( response.classList.contains( 'newspack-registration--hidden' ) ).toBe( false );
		expect( response.textContent ).toContain( 'An error occurred.' );
	} );

	it( 'reports a Google registration when the cookie check finds the reader before the response is read', () => {
		const form = renderBlock();
		form.startLoginFlow();
		form.markRegistrationPending();

		findAuthCookie();
		form.endLoginFlow( 'Thank you for registering!', 200, {
			...REGISTERED,
			sso: true,
			metadata: { registration_method: 'google' },
		} );

		expect( window.newspackReaderActivation.dispatchActivity ).toHaveBeenCalledWith(
			'reader_registered',
			expect.objectContaining( { email: REGISTERED.email, registration_method: 'google', sso: true } )
		);
	} );
} );
