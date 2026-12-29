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

	const loading = modal => !! modal.querySelector( '.newspack-newsletters-signup--loading' );

	/**
	 * Answer nonce requests at once, and hold each request for the lists.
	 *
	 * @param {Object|null} nonceAnswer Response with the nonce, or null for a failed request.
	 * @return {Function[]} Resolvers of the held requests.
	 */
	function holdLists( nonceAnswer = nonceResponse ) {
		const respond = [];
		Object.assign( window.newspack_reader_data, { nonce: 'stale', user_id: 5, nonce_url: '/nonce' } );
		window.fetch = jest.fn( url =>
			'/nonce' === url ? Promise.resolve( nonceAnswer || { ok: false, status: 500 } ) : new Promise( resolve => respond.push( resolve ) )
		);
		return respond;
	}

	/**
	 * Signing in and verifying an email start a session the page's nonce doesn't belong to.
	 */
	it( "asks for the reader's lists once, with a nonce for the current session", async () => {
		const modal = renderModal();
		const respond = holdLists();
		const refresh = refreshNewslettersSignupModal();
		await nextTask();
		respond[ 0 ]( listsResponse( box( true ) ) );
		await refresh;

		const listsRequests = window.fetch.mock.calls.filter( ( [ url ] ) => '/nonce' !== url );
		expect( listsRequests ).toHaveLength( 1 );
		expect( listsRequests[ 0 ][ 1 ].headers[ 'X-WP-Nonce' ] ).toBe( 'fresh' );
		expect( modal.querySelector( '[value="premium"]' ) ).not.toBeNull();
	} );

	it( 'opens at once in a loading state, then shows the lists of the reader', async () => {
		const modal = renderModal( '<p>As printed</p>' );
		const respond = holdLists();
		refreshNewslettersSignupModal();
		await open( { signupMethod: 'reader-registration' } );
		expect( modal.dataset.state ).toBe( 'open' );
		expect( loading( modal ) ).toBe( true );

		respond[ 0 ]( listsResponse( box( true ) ) );
		await nextTask();

		expect( loading( modal ) ).toBe( false );
		expect( modal.textContent ).not.toContain( 'As printed' );
		expect( modal.querySelector( '[value="premium"]' ).checked ).toBe( true );
		expect( modal.querySelector( 'form' ).dataset.signupMethod ).toBe( 'reader-registration' );
	} );

	it( 'leaves the lists alone once the reader sees them', async () => {
		const modal = renderModal( '<p>As printed</p>' );
		const respond = holdLists();
		await open();
		const refresh = refreshNewslettersSignupModal();
		await nextTask();
		respond[ 0 ]( listsResponse( box( true ) ) );
		await refresh;

		expect( modal.textContent ).toContain( 'As printed' );
	} );

	it( 'ends once when dismissed while loading, even if the lists then fail to load', async () => {
		const modal = renderModal();
		const respond = holdLists();
		const onDismiss = jest.fn();
		const onSuccess = jest.fn();
		refreshNewslettersSignupModal();
		await open( { onDismiss, onSuccess } );

		modal.querySelector( '.newspack-ui__modal__close' ).click();
		respond[ 0 ]( { ok: false, status: 500 } );
		await nextTask();

		expect( onDismiss ).toHaveBeenCalledTimes( 1 );
		expect( onSuccess ).not.toHaveBeenCalled();
		expect( modal.dataset.state ).toBe( 'closed' );
	} );

	it( 'uses the nonce of the page when a new one cannot be had', async () => {
		const modal = renderModal();
		const respond = holdLists( null );
		window.newspack_reader_data.nonce = 'current';
		const refresh = refreshNewslettersSignupModal();
		await nextTask();
		expect( window.fetch.mock.lastCall[ 1 ].headers[ 'X-WP-Nonce' ] ).toBe( 'current' );
		respond[ 0 ]( listsResponse( box( true ) ) );
		await refresh;

		expect( modal.querySelector( '[value="premium"]' ) ).not.toBeNull();
	} );

	/**
	 * A checkout that redirects keeps the modal open on success, but not one with nothing in it.
	 */
	it( 'tries again when the refresh had failed, and moves the reader on if it still fails', async () => {
		const modal = renderModal( '<p>As printed</p>' );
		const respond = holdLists();
		const refresh = refreshNewslettersSignupModal();
		await nextTask();
		respond[ 0 ]( { ok: false, status: 500 } );
		await refresh;
		const onSuccess = jest.fn();
		await open( { onSuccess, closeOnSuccess: false } );
		respond[ 1 ]( { ok: false, status: 500 } );
		await nextTask();

		expect( onSuccess ).toHaveBeenCalledTimes( 1 );
		expect( modal.dataset.state ).toBe( 'closed' );
		// The lists of a visitor stay hidden while the modal fades out.
		expect( loading( modal ) ).toBe( true );
	} );

	it( 'moves the reader on when the lists take too long', async () => {
		const modal = renderModal();
		holdLists();
		refreshNewslettersSignupModal();
		const onSuccess = jest.fn();
		jest.useFakeTimers();
		openNewslettersSignupModal( { onSuccess, closeOnSuccess: true } );
		await jest.advanceTimersByTimeAsync( 9900 );
		expect( onSuccess ).not.toHaveBeenCalled();
		await jest.advanceTimersByTimeAsync( 100 );
		jest.useRealTimers();

		expect( onSuccess ).toHaveBeenCalledTimes( 1 );
		expect( modal.dataset.state ).toBe( 'closed' );
	} );

	it( 'ignores an older response that arrives last', async () => {
		const modal = renderModal();
		const respond = holdLists();
		const refreshes = [ refreshNewslettersSignupModal(), refreshNewslettersSignupModal() ];
		await nextTask();

		respond[ 1 ]( listsResponse( box( true ) ) );
		await nextTask();
		respond[ 0 ]( listsResponse( '' ) );
		await Promise.all( refreshes );

		expect( modal.querySelector( '[value="premium"]' ) ).not.toBeNull();
	} );

	it( 'refreshes on a new session only when no sign-in flow has', async () => {
		renderModal();
		holdLists();
		window.newspackRAS = [];
		require( './index' );
		const { EVENTS, emit } = require( '../reader-activation/events' );
		const requests = () => window.fetch.mock.calls.filter( ( [ url ] ) => '/nonce' !== url ).length;

		emit( EVENTS.session, {} );
		await nextTask();
		expect( requests() ).toBe( 1 );

		emit( EVENTS.session, {} );
		await nextTask();
		expect( requests() ).toBe( 1 );
	} );
} );
