import { initGroupSetup } from './group-setup';

const markup = ( steps = [ 'name', 'invite' ] ) => `
	<h2 id="modal-checkout-product-details" tabindex="-1"></h2>
	<div class="newspack-group-setup" data-subscription-id="7" data-rest-url="https://example.test/wp-json/group" data-nonce="abc"
		data-error-text="Something went wrong." data-unfinished-text="Unfinished." data-copied-text="Copied." data-copy-failed-text="No copy." data-invalid-email-text="Invalid.">
		${
			steps.includes( 'name' )
				? `<section class="newspack-group-setup__step" data-step="name"><h3 tabindex="-1"></h3>
				<form><input type="text" name="name"><span class="newspack-group-setup__error hidden"></span>
				<button type="submit"><span>Save name</span></button><button type="button" data-skip>Skip</button></form></section>`
				: ''
		}
		${
			steps.includes( 'invite' )
				? `<section class="newspack-group-setup__step" data-step="invite" ${
						steps.includes( 'name' ) ? 'hidden' : ''
				  }><h3 tabindex="-1"></h3>
				<form><textarea name="emails"></textarea><span class="newspack-group-setup__error hidden"></span>
				<input type="file" hidden><button type="button" class="newspack-group-setup__upload">Upload</button>
				<span class="newspack-group-setup__csv-help"></span>
				<div class="newspack-group-setup__file-row hidden"><span class="newspack-group-setup__filename"></span><button type="button" class="newspack-group-setup__remove-file">Remove</button></div>
				<span class="newspack-group-setup__file-status" data-template="%s attached."></span>
				<button type="submit" data-single-label="Send invitation" data-several-label="Send invitations"><span>Send invitation</span></button>
				<button type="button" data-skip>Skip</button>
				<button type="button" class="newspack-group-setup__copy-link"><span>Copy invite link</span></button></form></section>`
				: ''
		}
		<div class="newspack-group-setup__outcome hidden"><p></p></div>
	</div>
	<form id="continue"></form>`;

const flush = () => new Promise( resolve => setTimeout( resolve, 0 ) );
const respond = ( body, ok = true ) => Promise.resolve( { ok, status: ok ? 200 : 400, json: () => Promise.resolve( body ) } );
const visible = selector => ! document.querySelector( selector ).hidden;

describe( 'group setup steps', () => {
	beforeEach( () => {
		global.fetch = jest.fn();
	} );

	it( 'saves the name without overwriting and moves on to the invite step', async () => {
		document.body.innerHTML = markup();
		global.fetch.mockReturnValue( respond( { name: 'Desk' } ) );
		initGroupSetup();
		document.querySelector( 'input[name="name"]' ).value = 'Desk';
		document.querySelector( '[data-step="name"] form' ).dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await flush();

		const [ url, options ] = global.fetch.mock.calls[ 0 ];
		expect( url ).toBe( 'https://example.test/wp-json/group/name' );
		expect( options.headers[ 'X-WP-Nonce' ] ).toBe( 'abc' );
		expect( JSON.parse( options.body ) ).toEqual( { subscription_id: 7, name: 'Desk', keep_existing: true } );
		expect( visible( '[data-step="invite"]' ) ).toBe( true );
		expect( visible( '[data-step="name"]' ) ).toBe( false );
	} );

	it( 'skips both steps without any request and releases the Continue button', () => {
		document.body.innerHTML = markup();
		initGroupSetup();
		document.querySelector( '[data-step="name"] [data-skip]' ).click();
		document.querySelector( '[data-step="invite"] [data-skip]' ).click();

		expect( global.fetch ).not.toHaveBeenCalled();
		expect( document.querySelector( '.newspack-group-setup' ).classList.contains( 'is-complete' ) ).toBe( true );
	} );

	it( 'sends a list to the bulk endpoint and confirms a clean send', async () => {
		document.body.innerHTML = markup( [ 'invite' ] );
		global.fetch.mockReturnValue( respond( { to_invite: [ 'a', 'b' ], outcome: '2 people invited.' } ) );
		initGroupSetup();
		const textarea = document.querySelector( 'textarea' );
		textarea.value = 'a@example.com, b@example.com';
		textarea.dispatchEvent( new Event( 'input' ) );
		expect( document.querySelector( 'button[type="submit"] span' ).textContent ).toBe( 'Send invitations' );
		document.querySelector( '[data-step="invite"] form' ).dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await flush();

		expect( global.fetch.mock.calls[ 0 ][ 0 ] ).toBe( 'https://example.test/wp-json/group/invite-bulk' );
		expect( JSON.parse( global.fetch.mock.calls[ 0 ][ 1 ].body ).confirm ).toBe( true );
		const outcome = document.querySelector( '.newspack-group-setup__outcome' );
		expect( outcome.textContent ).toBe( '2 people invited.' );
		expect( outcome.classList.contains( 'newspack-ui__notice--success' ) ).toBe( true );
		expect( document.querySelector( '.newspack-group-setup' ).classList.contains( 'is-complete' ) ).toBe( true );
	} );

	it( 'keeps the step open and shows the seat refusal', async () => {
		document.body.innerHTML = markup( [ 'invite' ] );
		global.fetch.mockReturnValue(
			respond( { message: 'Not enough seats.', data: { shortfall: 'You entered 3 new addresses, but your group has 1 free seat.' } }, false )
		);
		initGroupSetup();
		document.querySelector( 'textarea' ).value = 'a@example.com b@example.com c@example.com';
		document.querySelector( '[data-step="invite"] form' ).dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await flush();

		expect( document.querySelector( '.newspack-group-setup__error' ).textContent ).toContain( '1 free seat' );
		expect( document.querySelector( '.newspack-group-setup' ).classList.contains( 'is-complete' ) ).toBe( false );
	} );

	it( 'does nothing on a page without the steps', () => {
		document.body.innerHTML = '';
		expect( () => initGroupSetup() ).not.toThrow();
	} );
} );
