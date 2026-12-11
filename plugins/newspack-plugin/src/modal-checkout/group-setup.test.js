import { initGroupSetup } from './group-setup';

const markup = ( steps = [ 'name', 'invite' ] ) => `
	<div class="woocommerce-order">
		<div class="modal-checkout-thankyou"><h2 id="modal-checkout-product-details" tabindex="-1"></h2></div>
		<div class="newspack-group-setup" hidden data-subscription-id="7" data-rest-url="https://example.test/wp-json/group" data-nonce="abc"
			data-error-text="Something went wrong." data-unfinished-text="Unfinished." data-copied-text="Copied." data-copy-failed-text="No link." data-copy-blocked-text="Blocked." data-invalid-email-text="Invalid.">
			${
				steps.includes( 'name' )
					? `<section class="newspack-group-setup__step" data-step="name"><h3 tabindex="-1"></h3>
					<form><input type="text" name="name"><span class="newspack-group-setup__error hidden"><span class="newspack-group-setup__error-text"></span></span>
					<button type="submit"><span>Save name</span></button><button type="button" data-skip>Skip</button></form></section>`
					: ''
			}
			${
				steps.includes( 'invite' )
					? `<section class="newspack-group-setup__step" data-step="invite" ${
							steps.includes( 'name' ) ? 'hidden' : ''
					  }><h3 tabindex="-1"></h3>
					<form><textarea name="emails"></textarea><span class="newspack-group-setup__error hidden"><span class="newspack-group-setup__error-text"></span></span>
					<button type="submit" data-single-label="Send invitation" data-several-label="Send invitations"><span>Send invitation</span></button>
					<button type="button" class="newspack-group-setup__copy-link">Copy invite link</button>
					<span class="newspack-group-setup__copy-error hidden"><span class="newspack-group-setup__error-text"></span></span>
					<input type="text" class="newspack-group-setup__copy-fallback hidden" readonly>
					<button type="button" data-skip>Skip</button></form></section>`
					: ''
			}
		</div>
		<form onsubmit="return false"><button id="checkout-after-success" onclick="window.continued = ( window.continued || 0 ) + 1">Continue</button></form>
	</div>`;

const flush = () => new Promise( resolve => setTimeout( resolve, 0 ) );
const respond = ( body, ok = true ) => Promise.resolve( { ok, status: ok ? 200 : 400, json: () => Promise.resolve( body ) } );
const isShown = selector => ! document.querySelector( selector ).hidden;
const submit = selector => document.querySelector( selector ).dispatchEvent( new Event( 'submit', { cancelable: true } ) );
const pressContinue = () => document.getElementById( 'checkout-after-success' ).click();

describe( 'group setup steps', () => {
	let createNotice;

	beforeEach( () => {
		global.fetch = jest.fn();
		window.continued = 0;
		createNotice = jest.fn();
		window.newspackUI = { notices: { createNotice } };
	} );

	afterEach( () => {
		delete window.newspackUI;
	} );

	it( 'leaves Continue as it is until it is pressed', () => {
		document.body.innerHTML = markup();
		initGroupSetup();

		expect( document.querySelector( '.newspack-group-setup' ).hidden ).toBe( true );
		expect( window.continued ).toBe( 0 );
	} );

	it( 'opens the first step on Continue instead of continuing', () => {
		document.body.innerHTML = markup();
		initGroupSetup();
		pressContinue();

		expect( window.continued ).toBe( 0 );
		expect( document.querySelector( '.newspack-group-setup' ).hidden ).toBe( false );
		expect( document.querySelector( '.woocommerce-order' ).classList.contains( 'newspack-group-setup-open' ) ).toBe( true );
		expect( isShown( '[data-step="name"]' ) ).toBe( true );
		expect( document.activeElement ).toBe( document.querySelector( '[data-step="name"] h3' ) );
	} );

	it( 'continues as usual when the setup fails before it can take Continue over', () => {
		document.body.innerHTML = markup().replace( '<form><input type="text" name="name">', '<form>' );
		expect( () => initGroupSetup() ).not.toThrow();
		pressContinue();

		expect( window.continued ).toBe( 1 );
		expect( document.querySelector( '.newspack-group-setup' ).hidden ).toBe( true );
	} );

	it( 'saves the name without overwriting and moves on to the invite step', async () => {
		document.body.innerHTML = markup();
		global.fetch.mockReturnValue( respond( { name: 'Desk', kept: false } ) );
		initGroupSetup();
		pressContinue();
		document.querySelector( 'input[name="name"]' ).value = 'Desk';
		submit( '[data-step="name"] form' );
		await flush();

		const [ url, options ] = global.fetch.mock.calls[ 0 ];
		expect( url ).toBe( 'https://example.test/wp-json/group/name' );
		expect( options.headers[ 'X-WP-Nonce' ] ).toBe( 'abc' );
		expect( JSON.parse( options.body ) ).toEqual( { subscription_id: 7, name: 'Desk', keep_existing: true } );
		expect( isShown( '[data-step="invite"]' ) ).toBe( true );
		expect( isShown( '[data-step="name"]' ) ).toBe( false );
		expect( createNotice ).not.toHaveBeenCalled();
	} );

	it( 'moves on without claiming the name when an existing one was kept', async () => {
		document.body.innerHTML = markup();
		global.fetch.mockReturnValue( respond( { name: 'Chosen Earlier', kept: true } ) );
		initGroupSetup();
		pressContinue();
		document.querySelector( 'input[name="name"]' ).value = 'Typed';
		submit( '[data-step="name"] form' );
		await flush();

		expect( isShown( '[data-step="invite"]' ) ).toBe( true );
		expect( document.querySelector( 'input[name="name"]' ).value ).toBe( '' );
		expect( createNotice ).not.toHaveBeenCalled();
	} );

	it( 'keeps the name step open and shows the error when saving fails', async () => {
		document.body.innerHTML = markup();
		global.fetch.mockReturnValue( respond( { message: 'Name is too long.' }, false ) );
		initGroupSetup();
		pressContinue();
		document.querySelector( 'input[name="name"]' ).value = 'Desk';
		submit( '[data-step="name"] form' );
		await flush();

		const error = document.querySelector( '[data-step="name"] .newspack-group-setup__error' );
		expect( error.textContent ).toBe( 'Name is too long.' );
		expect( error.classList.contains( 'hidden' ) ).toBe( false );
		expect( isShown( '[data-step="name"]' ) ).toBe( true );
		expect( window.continued ).toBe( 0 );
	} );

	it( 'skips the name step without a request and goes on to the invite step', () => {
		document.body.innerHTML = markup();
		initGroupSetup();
		pressContinue();
		document.querySelector( '[data-step="name"] [data-skip]' ).click();

		expect( global.fetch ).not.toHaveBeenCalled();
		expect( isShown( '[data-step="invite"]' ) ).toBe( true );
		expect( window.continued ).toBe( 0 );
	} );

	it( 'continues as usual when the last step is skipped', () => {
		document.body.innerHTML = markup();
		initGroupSetup();
		pressContinue();
		document.querySelector( '[data-step="name"] [data-skip]' ).click();
		document.querySelector( '[data-step="invite"] [data-skip]' ).click();

		expect( global.fetch ).not.toHaveBeenCalled();
		expect( window.continued ).toBe( 1 );
	} );

	it( 'continues as usual once the name is saved and there is no invite step', async () => {
		document.body.innerHTML = markup( [ 'name' ] );
		global.fetch.mockReturnValue( respond( { name: 'Desk', kept: false } ) );
		initGroupSetup();
		pressContinue();
		document.querySelector( 'input[name="name"]' ).value = 'Desk';
		submit( '[data-step="name"] form' );
		await flush();

		expect( window.continued ).toBe( 1 );
	} );

	it( 'sends a list to the bulk endpoint, confirms it in a snackbar and continues', async () => {
		document.body.innerHTML = markup( [ 'invite' ] );
		global.fetch.mockReturnValue( respond( { to_invite: [ 'a', 'b' ], outcome: '2 people invited.' } ) );
		initGroupSetup();
		pressContinue();
		const textarea = document.querySelector( 'textarea' );
		textarea.value = 'a@example.com, b@example.com';
		textarea.dispatchEvent( new Event( 'input' ) );
		expect( document.querySelector( 'button[type="submit"] span' ).textContent ).toBe( 'Send invitations' );
		submit( '[data-step="invite"] form' );
		await flush();

		expect( global.fetch.mock.calls[ 0 ][ 0 ] ).toBe( 'https://example.test/wp-json/group/invite-bulk' );
		expect( JSON.parse( global.fetch.mock.calls[ 0 ][ 1 ].body ).confirm ).toBe( true );
		expect( createNotice ).toHaveBeenCalledWith( '2 people invited.', 'success' );
		expect( window.continued ).toBe( 1 );
	} );

	it( 'warns in the snackbar when some invitations were not sent', async () => {
		document.body.innerHTML = markup( [ 'invite' ] );
		global.fetch.mockReturnValue( respond( { to_invite: [ 'a' ], failed: [ 'b' ], outcome: '1 invited, 1 failed.' } ) );
		initGroupSetup();
		pressContinue();
		document.querySelector( 'textarea' ).value = 'a@example.com b@example.com';
		submit( '[data-step="invite"] form' );
		await flush();

		expect( createNotice ).toHaveBeenCalledWith( '1 invited, 1 failed.', 'warning' );
		expect( window.continued ).toBe( 1 );
	} );

	it( 'asks for a valid address inline and keeps the step open', async () => {
		document.body.innerHTML = markup( [ 'invite' ] );
		initGroupSetup();
		pressContinue();
		document.querySelector( 'textarea' ).value = 'not-an-email';
		submit( '[data-step="invite"] form' );
		await flush();

		expect( global.fetch ).not.toHaveBeenCalled();
		expect( document.querySelector( '.newspack-group-setup__error' ).textContent ).toBe( 'Invalid.' );
		expect( window.continued ).toBe( 0 );
	} );

	it( 'keeps the step open and shows the seat refusal inline', async () => {
		document.body.innerHTML = markup( [ 'invite' ] );
		global.fetch.mockReturnValue(
			respond( { message: 'Not enough seats.', data: { shortfall: 'You entered 3 new addresses, but your group has 1 free seat.' } }, false )
		);
		initGroupSetup();
		pressContinue();
		document.querySelector( 'textarea' ).value = 'a@example.com b@example.com c@example.com';
		submit( '[data-step="invite"] form' );
		await flush();

		expect( document.querySelector( '.newspack-group-setup__error' ).textContent ).toContain( '1 free seat' );
		expect( createNotice ).not.toHaveBeenCalled();
		expect( window.continued ).toBe( 0 );
	} );

	it( 'copies the invite link, confirms in a snackbar and stays on the step', async () => {
		document.body.innerHTML = markup( [ 'invite' ] );
		global.fetch.mockReturnValue( respond( { url: 'https://example.test/join/abc' } ) );
		const writeText = jest.fn().mockResolvedValue();
		Object.assign( navigator, { clipboard: { writeText } } );
		initGroupSetup();
		pressContinue();
		document.querySelector( '.newspack-group-setup__copy-link' ).click();
		await flush();

		expect( writeText ).toHaveBeenCalledWith( 'https://example.test/join/abc' );
		expect( createNotice ).toHaveBeenCalledWith( 'Copied.', 'success' );
		expect( window.continued ).toBe( 0 );
	} );

	it( 'shows the link in a read-only field when the clipboard refuses it', async () => {
		document.body.innerHTML = markup( [ 'invite' ] );
		global.fetch.mockReturnValue( respond( { url: 'https://example.test/join/abc' } ) );
		Object.assign( navigator, { clipboard: { writeText: jest.fn().mockRejectedValue( new Error( 'denied' ) ) } } );
		initGroupSetup();
		pressContinue();
		document.querySelector( '.newspack-group-setup__copy-link' ).click();
		await flush();

		const fallback = document.querySelector( '.newspack-group-setup__copy-fallback' );
		expect( fallback.value ).toBe( 'https://example.test/join/abc' );
		expect( fallback.classList.contains( 'hidden' ) ).toBe( false );
		expect( document.querySelector( '.newspack-group-setup__copy-error' ).textContent ).toBe( 'Blocked.' );
		expect( document.querySelector( 'textarea' ).hasAttribute( 'aria-invalid' ) ).toBe( false );
	} );

	it( 'reports a failed link request in a snackbar, not on the email field', async () => {
		document.body.innerHTML = markup( [ 'invite' ] );
		global.fetch.mockReturnValue( respond( { message: 'No.' }, false ) );
		initGroupSetup();
		pressContinue();
		document.querySelector( '.newspack-group-setup__copy-link' ).click();
		await flush();

		expect( createNotice ).toHaveBeenCalledWith( 'No link.', 'error' );
		expect( document.querySelector( '.newspack-group-setup__error' ).classList.contains( 'hidden' ) ).toBe( true );
	} );

	it( 'does nothing on a page without the steps', () => {
		document.body.innerHTML = '';
		expect( () => initGroupSetup() ).not.toThrow();
	} );
} );
