/**
 * Escape is a way to close the newsletters modal, so it runs the same teardown and
 * onDismiss as the modal's own close buttons, once per open. It relies on the modal
 * script handling Escape first, so both run here.
 */

import { openNewslettersSignupModal, refreshNewslettersSignupModal } from './newsletters-modal';

const nextTask = () => new Promise( resolve => setTimeout( resolve, 0 ) );

const nativeDialog = {};

beforeAll( () => {
	[ 'showModal', 'show', 'close' ].forEach( method => {
		nativeDialog[ method ] = HTMLDialogElement.prototype[ method ];
	} );
	HTMLDialogElement.prototype.showModal = function () {
		this.setAttribute( 'open', '' );
	};
	HTMLDialogElement.prototype.show = HTMLDialogElement.prototype.showModal;
	HTMLDialogElement.prototype.close = function () {
		this.removeAttribute( 'open' );
	};
} );

afterAll( () => {
	Object.assign( HTMLDialogElement.prototype, nativeDialog );
} );

afterEach( () => {
	document.body.innerHTML = '';
} );

/**
 * Render the newsletters signup modal and load the modal script.
 *
 * @param {string} content Extra markup inside the form.
 */
function renderModal( content = '' ) {
	document.body.innerHTML = `
		<dialog class="newspack-ui newspack-ui__modal-container newspack-newsletters-signup-modal" data-state="closed">
			<header class="newspack-ui__modal__header"><h2>Newsletters</h2><button class="newspack-ui__modal__close">Close</button></header>
			<div class="newspack-newsletters-signup"><form>${ content }</form></div>
		</dialog>
	`;
	jest.isolateModules( () => {
		require( '../newspack-ui/js/modals' );
	} );
	return document.querySelector( '.newspack-newsletters-signup-modal' );
}

/**
 * Open the modal and let the modal script open its dialog.
 *
 * @param {Object} config Modal config.
 */
async function open( config ) {
	openNewslettersSignupModal( config );
	await nextTask();
}

const pressEscape = modal => modal.dispatchEvent( new Event( 'cancel', { cancelable: true } ) );

describe( 'newsletters signup modal', () => {
	it( 'dismisses on Escape', async () => {
		const modal = renderModal();
		const onDismiss = jest.fn();
		await open( { onDismiss } );

		pressEscape( modal );

		expect( onDismiss ).toHaveBeenCalledTimes( 1 );
		expect( modal.dataset.state ).toBe( 'closed' );
	} );

	it( 'stays open on Escape while a signup is in flight', async () => {
		const modal = renderModal( '<button type="submit" aria-busy="true">Sign up</button>' );
		const onDismiss = jest.fn();
		await open( { onDismiss } );

		pressEscape( modal );

		expect( onDismiss ).not.toHaveBeenCalled();
		expect( modal.dataset.state ).toBe( 'open' );
	} );

	it( 'dismisses when the browser closes it on a repeated Escape mid-signup', async () => {
		const modal = renderModal( '<button type="submit" aria-busy="true">Sign up</button>' );
		const onDismiss = jest.fn();
		await open( { onDismiss } );

		modal.dispatchEvent( new Event( 'cancel', { cancelable: false } ) );

		expect( onDismiss ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'dismisses once after being opened more than once', async () => {
		const modal = renderModal();
		const onDismiss = jest.fn();
		await open( { onDismiss } );
		await open( { onDismiss } );

		modal.querySelector( '.newspack-ui__modal__close' ).click();

		expect( onDismiss ).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'newsletters signup modal refresh', () => {
	const originalFetch = window.fetch;
	const box = checked => `<input type="checkbox" name="lists[]" value="premium"${ checked ? ' checked' : '' }>`;
	const listsResponse = html => ( {
		ok: true,
		status: 200,
		json: async () => ( { html: `<div class="newspack-newsletters-signup"><form>${ html }</form></div>` } ),
	} );
	const nonceResponse = { ok: true, status: 200, json: async () => ( { nonce: 'fresh', user_id: 5 } ) };

	afterEach( () => {
		window.fetch = originalFetch;
		window.newspack_reader_data = {};
	} );

	/**
	 * The page has no nonce when the checkout frame took the one-time session hydration,
	 * and a stale one when verifying an email started a new session.
	 */
	it.each( [
		[ 'no nonce', undefined ],
		[ 'a nonce from an earlier session', 'stale' ],
	] )( 'shows the reader their own lists when the page has %s', async ( _, nonce ) => {
		const modal = renderModal();
		Object.assign( window.newspack_reader_data, { nonce, user_id: 5, nonce_url: '/nonce' } );
		window.fetch = jest.fn( async ( url, { headers } ) => {
			if ( '/nonce' === url ) {
				return nonceResponse;
			}
			if ( 'stale' === headers[ 'X-WP-Nonce' ] ) {
				return { ok: false, status: 403 };
			}
			return listsResponse( 'fresh' === headers[ 'X-WP-Nonce' ] ? box( true ) : '' );
		} );

		await refreshNewslettersSignupModal();

		expect( modal.querySelector( '[value="premium"]' ) ).not.toBeNull();
	} );

	it( 'opens with the refreshed lists, and keeps the signup method of the opener', async () => {
		const modal = renderModal();
		window.newspack_reader_data.nonce = 'current';
		let respond;
		window.fetch = jest.fn( () => new Promise( resolve => ( respond = resolve ) ) );
		refreshNewslettersSignupModal();

		await open( { signupMethod: 'reader-registration' } );
		expect( modal.dataset.state ).toBe( 'closed' );
		respond( listsResponse( box( true ) ) );
		await nextTask();

		expect( modal.dataset.state ).toBe( 'open' );
		expect( modal.querySelector( '[value="premium"]' ).checked ).toBe( true );
		expect( modal.querySelector( 'form' ).dataset.signupMethod ).toBe( 'reader-registration' );
	} );

	it( 'opens without the refreshed lists when they take too long, and never swaps them in', async () => {
		const modal = renderModal( '<p>As printed</p>' );
		window.newspack_reader_data.nonce = 'current';
		let respond;
		window.fetch = jest.fn( () => new Promise( resolve => ( respond = resolve ) ) );
		const refresh = refreshNewslettersSignupModal();
		jest.useFakeTimers();
		openNewslettersSignupModal();
		await jest.advanceTimersByTimeAsync( 5000 );
		jest.useRealTimers();
		expect( modal.dataset.state ).toBe( 'open' );

		respond( listsResponse( box( true ) ) );
		await refresh;

		expect( modal.textContent ).toContain( 'As printed' );
	} );

	it( 'ignores an older response that arrives last', async () => {
		const modal = renderModal();
		window.newspack_reader_data.nonce = 'current';
		const respond = [];
		window.fetch = jest.fn( () => new Promise( resolve => respond.push( resolve ) ) );
		const refreshes = [ refreshNewslettersSignupModal(), refreshNewslettersSignupModal() ];
		await nextTask();

		respond[ 1 ]( listsResponse( box( true ) ) );
		await nextTask();
		respond[ 0 ]( listsResponse( '' ) );
		await Promise.all( refreshes );

		expect( modal.querySelector( '[value="premium"]' ) ).not.toBeNull();
	} );
} );
