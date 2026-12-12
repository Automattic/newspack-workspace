/**
 * For a signed-in reader, a plain click on an account link opens the My Account
 * drawer. Modified clicks, and every click when the page has no drawer or the
 * drawer isn't set up, follow the link. The reader's account pages load once, when
 * the reader reaches for a trigger or opens the drawer, and a link to the My Account
 * page stands in when they can't be loaded.
 */

import { initAccountDrawer, isPlainClick, loadAccountItems } from './account-drawer';
import { connectDrawerTrigger, openDrawer } from '../newspack-ui/js/drawers';

window.newspackUI = { connectDrawerTrigger, openDrawer };

const ACCOUNT_URL = 'https://example.test/my-account/';

/**
 * Render the account links, and the drawer when the reader is signed in.
 *
 * @param {boolean} withDrawer Whether the page has the drawer.
 * @param {boolean} ready      Whether the newspack-ui script has set the drawer up.
 */
function renderPage( withDrawer, ready = true ) {
	document.body.innerHTML = `
		<a class="newspack-reader__account-link" href="${ ACCOUNT_URL }">My Account</a>
		<a class="wp-block-button__link newspack-reader__account-link wp-block-newspack-my-account-button" href="${ ACCOUNT_URL }">My Account</a>
		<a id="menu-link" href="${ ACCOUNT_URL }">My account</a>
		<a id="other-link" href="https://example.test/about/">About</a>
		${
			withDrawer
				? `<dialog id="newspack-reader-account-drawer" class="newspack-ui__modal-container newspack-ui__modal-container--drawer" data-state="closed" data-side="right"${
						ready ? ' data-drawer-ready' : ''
				  }>
			<div class="newspack-ui__modal"><a id="inside" href="${ ACCOUNT_URL }">Account settings</a></div>
		</dialog>`
				: ''
		}
	`;
}

/**
 * Click an element the way a reader would.
 *
 * @param {HTMLElement} element The element.
 * @param {Object}      init    Mouse event options.
 * @return {MouseEvent} The event, to check whether it was handled.
 */
function click( element, init = {} ) {
	const event = new MouseEvent( 'click', { bubbles: true, cancelable: true, button: 0, ...init } );
	element.dispatchEvent( event );
	return event;
}

const getDrawer = () => document.getElementById( 'newspack-reader-account-drawer' );

const ITEMS_URL = 'https://example.test/wp-json/newspack/v1/my-account/drawer-items';

/**
 * Render a ready drawer whose account pages are still to load, and its triggers.
 */
function renderLazyPage() {
	document.body.innerHTML = `
		<a class="newspack-reader__account-link" href="${ ACCOUNT_URL }">My Account</a>
		<a id="menu-link" href="${ ACCOUNT_URL }">My account</a>
		<dialog id="newspack-reader-account-drawer" class="newspack-ui__modal-container newspack-ui__modal-container--drawer" data-state="closed" data-side="right" data-drawer-ready>
			<div class="newspack-ui__modal">
				<div class="newspack-reader-account-drawer__alert" hidden></div>
				<nav class="newspack-reader-account-drawer__nav" aria-label="Account pages" data-items-url="${ ITEMS_URL }" data-nonce="nonce-123" data-account-url="${ ACCOUNT_URL }" data-account-label="My Account">
					<div class="newspack-ui__spinner"><span></span></div>
				</nav>
				<template class="newspack-reader-account-drawer__alert-template" data-type="warning"><div class="newspack-ui__notice newspack-my-account__alert newspack-ui__notice--warning"><svg></svg><div><p></p><div><a class="newspack-ui__button newspack-ui__button--outline" href=""></a></div></div></div></template>
				<template class="newspack-reader-account-drawer__list-template"><ul class="newspack-my-account__navigation-list newspack-ui__stack"><li class="woocommerce-MyAccount-navigation-link"><a href="" class="newspack-ui__button newspack-ui__button--ghost"></a></li></ul></template>
				<div class="newspack-my-account__navigation-footer"><div class="newspack-my-account__account"><a class="newspack-my-account__sign-out-link" href="https://example.test/sign-out/"><span class="newspack-my-account__sign-out-label">Sign <span class="newspack-my-account__sign-out-link-end">out<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" style="fill:none" stroke="currentColor" stroke-width="1.5" aria-hidden="true" focusable="false" class="newspack-ui__svg-icon--logout"><path d="M16.25 6.5V6C16.25 5.30964 15.6904 4.75 15 4.75H6C5.30964 4.75 4.75 5.30964 4.75 6V18C4.75 18.6904 5.30964 19.25 6 19.25H15C15.6904 19.25 16.25 18.6904 16.25 18V17.5M9.5 12H19M16 9L19 12L16 15" /></svg></span></span></a></div></div>
			</div>
		</dialog>
	`;
}

/**
 * Replace fetch with one whose response the test settles.
 *
 * @return {{ resolve: Function, fail: Function, reject: Function }} Settles the pending request: with a body, with an error status, or with a network error.
 */
function deferFetch() {
	const control = {};
	global.fetch = jest.fn(
		() =>
			new Promise( ( resolve, reject ) => {
				control.resolve = body => resolve( { ok: true, json: () => Promise.resolve( body ) } );
				control.fail = status => resolve( { ok: false, status, json: () => Promise.resolve( {} ) } );
				control.reject = reject;
			} )
	);
	return control;
}

const getNavLinks = () => [ ...document.querySelectorAll( '.newspack-reader-account-drawer__nav a' ) ];

afterEach( () => {
	document.body.innerHTML = '';
	delete global.fetch;
} );

describe( 'isPlainClick', () => {
	it( 'is true only for an unmodified primary click', () => {
		expect( isPlainClick( new MouseEvent( 'click', { button: 0 } ) ) ).toBe( true );
		expect( isPlainClick( new MouseEvent( 'click', { button: 1 } ) ) ).toBe( false );
		[ 'metaKey', 'ctrlKey', 'shiftKey', 'altKey' ].forEach( key => {
			expect( isPlainClick( new MouseEvent( 'click', { button: 0, [ key ]: true } ) ) ).toBe( false );
		} );
	} );
} );

describe( 'initAccountDrawer', () => {
	it( 'opens the drawer on a plain click of every account link', () => {
		renderPage( true );
		initAccountDrawer( ACCOUNT_URL );
		[ ...document.querySelectorAll( `a[href="${ ACCOUNT_URL }"]:not(#inside)` ) ].forEach( link => {
			getDrawer().dataset.state = 'closed';
			const event = click( link );
			expect( event.defaultPrevented ).toBe( true );
			expect( getDrawer().dataset.state ).toBe( 'open' );
		} );
	} );

	it( 'exposes the drawer on its triggers', () => {
		renderPage( true );
		initAccountDrawer( ACCOUNT_URL );
		const link = document.getElementById( 'menu-link' );
		expect( link.getAttribute( 'aria-controls' ) ).toBe( 'newspack-reader-account-drawer' );
		expect( link.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		expect( document.getElementById( 'other-link' ).hasAttribute( 'aria-controls' ) ).toBe( false );
		expect( document.getElementById( 'inside' ).hasAttribute( 'aria-controls' ) ).toBe( false );
	} );

	it( 'lets a modified click follow the link', () => {
		renderPage( true );
		initAccountDrawer( ACCOUNT_URL );
		const event = click( document.querySelector( '.newspack-reader__account-link' ), { metaKey: true } );
		expect( event.defaultPrevented ).toBe( false );
		expect( getDrawer().dataset.state ).toBe( 'closed' );
	} );

	it( 'follows the link while the drawer is not set up', () => {
		renderPage( true, false );
		initAccountDrawer( ACCOUNT_URL );
		const event = click( document.querySelector( '.newspack-reader__account-link' ) );
		expect( event.defaultPrevented ).toBe( false );
		expect( getDrawer().dataset.state ).toBe( 'closed' );
	} );

	it( 'leaves the links alone when the page has no drawer', () => {
		renderPage( false );
		initAccountDrawer( ACCOUNT_URL );
		const link = document.querySelector( '.newspack-reader__account-link' );
		expect( link.hasAttribute( 'aria-controls' ) ).toBe( false );
		expect( click( link ).defaultPrevented ).toBe( false );
	} );
} );

describe( 'account pages', () => {
	const ITEMS = [
		{ endpoint: 'edit-account', label: 'Account settings', url: `${ ACCOUNT_URL }edit-account/` },
		{ endpoint: 'donations', label: 'Donations', url: `${ ACCOUNT_URL }donations/` },
	];

	it.each( [ 'pointerenter', 'focus', 'touchstart' ] )( 'load once, when the reader first reaches for a trigger (%s)', async eventType => {
		renderLazyPage();
		const request = deferFetch();
		initAccountDrawer( ACCOUNT_URL );

		document.querySelector( '.newspack-reader__account-link' ).dispatchEvent( new Event( eventType ) );
		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		const [ url, options ] = global.fetch.mock.calls[ 0 ];
		expect( url ).toBe( ITEMS_URL );
		expect( options.headers[ 'X-WP-Nonce' ] ).toBe( 'nonce-123' );

		document.getElementById( 'menu-link' ).dispatchEvent( new Event( eventType ) );
		click( document.getElementById( 'menu-link' ) );
		expect( global.fetch ).toHaveBeenCalledTimes( 1 );

		request.resolve( { items: ITEMS } );
		await loadAccountItems( getDrawer() );
		expect( getNavLinks().map( link => [ link.textContent, link.getAttribute( 'href' ) ] ) ).toEqual( [
			[ 'Account settings', `${ ACCOUNT_URL }edit-account/` ],
			[ 'Donations', `${ ACCOUNT_URL }donations/` ],
		] );
		expect(
			[ ...document.querySelectorAll( '.newspack-reader-account-drawer__nav .newspack-my-account__navigation-list > li' ) ].map(
				item => item.className
			)
		).toEqual( [
			'woocommerce-MyAccount-navigation-link woocommerce-MyAccount-navigation-link--edit-account',
			'woocommerce-MyAccount-navigation-link woocommerce-MyAccount-navigation-link--donations',
		] );
	} );

	it( 'wait for the drawer to be set up before loading', () => {
		renderLazyPage();
		getDrawer().removeAttribute( 'data-drawer-ready' );
		deferFetch();
		initAccountDrawer( ACCOUNT_URL );

		document.querySelector( '.newspack-reader__account-link' ).dispatchEvent( new Event( 'pointerenter' ) );
		expect( global.fetch ).not.toHaveBeenCalled();
	} );

	it( 'load when the drawer opens first, and appear without moving focus', async () => {
		renderLazyPage();
		const request = deferFetch();
		const trigger = document.querySelector( '.newspack-reader__account-link' );
		trigger.focus();
		initAccountDrawer( ACCOUNT_URL );

		click( trigger );
		expect( getDrawer().dataset.state ).toBe( 'open' );
		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		expect( document.querySelector( '.newspack-ui__spinner' ) ).not.toBeNull();

		const drawer = getDrawer();
		drawer.setAttribute( 'tabindex', '-1' );
		drawer.focus();
		request.resolve( { items: ITEMS } );
		await loadAccountItems( getDrawer() );

		expect( getNavLinks() ).toHaveLength( 2 );
		expect( document.querySelector( '.newspack-ui__spinner' ) ).toBeNull();
		expect( document.activeElement ).toBe( drawer );
	} );

	it( 'announce the pages politely when they arrive with the drawer open, and only then', async () => {
		window.newspackUI.announce = jest.fn();
		renderLazyPage();
		let request = deferFetch();
		initAccountDrawer( ACCOUNT_URL );

		document.querySelector( '.newspack-reader__account-link' ).dispatchEvent( new Event( 'pointerenter' ) );
		request.resolve( { items: ITEMS } );
		await loadAccountItems( getDrawer() );
		expect( window.newspackUI.announce ).not.toHaveBeenCalled();

		renderLazyPage();
		request = deferFetch();
		initAccountDrawer( ACCOUNT_URL );
		click( document.querySelector( '.newspack-reader__account-link' ) );
		request.resolve( { items: ITEMS } );
		await loadAccountItems( getDrawer() );
		expect( window.newspackUI.announce ).toHaveBeenCalledWith( 'Account pages', false );
		delete window.newspackUI.announce;
	} );

	it( 'build each page from the list template the page prints', async () => {
		renderLazyPage();
		const request = deferFetch();
		initAccountDrawer( ACCOUNT_URL );
		click( document.querySelector( '.newspack-reader__account-link' ) );
		request.resolve( { items: ITEMS } );
		await loadAccountItems( getDrawer() );

		const links = getNavLinks();
		expect( links.map( link => link.className ) ).toEqual( [
			'newspack-ui__button newspack-ui__button--ghost',
			'newspack-ui__button newspack-ui__button--ghost',
		] );
		expect( getDrawer().querySelector( '.newspack-reader-account-drawer__nav ul' ).className ).toBe(
			'newspack-my-account__navigation-list newspack-ui__stack'
		);
	} );

	it.each( [
		[ 'relabels Sign out', { sign_out: 'Log out' }, 'Log out' ],
		[ 'removes Sign out', { sign_out: null }, null ],
		[ 'leaves Sign out alone without a label', {}, 'Sign out' ],
	] )( 'match the sidebar’s Sign out: %s', async ( _, extra, expected ) => {
		renderLazyPage();
		const request = deferFetch();
		initAccountDrawer( ACCOUNT_URL );
		click( document.querySelector( '.newspack-reader__account-link' ) );
		request.resolve( { items: ITEMS, ...extra } );
		await loadAccountItems( getDrawer() );

		const label = getDrawer().querySelector( '.newspack-my-account__sign-out-label' );
		expect( label ? label.textContent : null ).toBe( expected );
	} );

	it( 'keeps the Sign out icon after relabelling', async () => {
		renderLazyPage();
		const request = deferFetch();
		initAccountDrawer( ACCOUNT_URL );
		click( document.querySelector( '.newspack-reader__account-link' ) );
		request.resolve( { items: ITEMS, sign_out: 'Log out' } );
		await loadAccountItems( getDrawer() );

		const end = getDrawer().querySelector( '.newspack-my-account__sign-out-link-end' );
		expect( end.textContent ).toBe( 'out' );
		expect( end.querySelector( 'svg.newspack-ui__svg-icon--logout' ) ).not.toBeNull();
	} );

	it.each( [
		[ 'the request fails', request => request.reject( new Error( 'offline' ) ) ],
		[ 'the server refuses it', request => request.fail( 403 ) ],
		[ 'it lists no pages', request => request.resolve( { items: [] } ) ],
	] )( 'fall back to a link to the My Account page when %s', async ( _, settle ) => {
		renderLazyPage();
		const request = deferFetch();
		initAccountDrawer( ACCOUNT_URL );

		click( document.querySelector( '.newspack-reader__account-link' ) );
		settle( request );
		await loadAccountItems( getDrawer() );

		expect( getNavLinks().map( link => [ link.textContent, link.getAttribute( 'href' ) ] ) ).toEqual( [ [ 'My Account', ACCOUNT_URL ] ] );
	} );
	it.each( [
		[ 'fails', request => request.reject( new Error( 'offline' ) ), 2 ],
		[ 'is refused', request => request.fail( 403 ), 2 ],
		[ 'lists no pages', request => request.resolve( { items: [] } ), 1 ],
	] )( 'tries again on the next intent only when the request %s', async ( _, settle, expectedCalls ) => {
		renderLazyPage();
		const request = deferFetch();
		initAccountDrawer( ACCOUNT_URL );

		const trigger = document.querySelector( '.newspack-reader__account-link' );
		trigger.dispatchEvent( new Event( 'pointerenter' ) );
		settle( request );
		await loadAccountItems( getDrawer() );

		trigger.dispatchEvent( new Event( 'pointerenter' ) );
		expect( global.fetch ).toHaveBeenCalledTimes( expectedCalls );
	} );

	it( 'show the alert the drawer leads with above plain page links', async () => {
		renderLazyPage();
		const request = deferFetch();
		initAccountDrawer( ACCOUNT_URL );
		click( document.querySelector( '.newspack-reader__account-link' ) );
		request.resolve( {
			items: [
				{ endpoint: 'edit-account', label: 'Account settings', url: `${ ACCOUNT_URL }edit-account/` },
				{ endpoint: 'subscriptions', label: 'Subscriptions', url: `${ ACCOUNT_URL }subscriptions/` },
			],
			alert: {
				kind: 'payment',
				type: 'warning',
				message: 'We couldn’t take your <b>$12.00</b> payment.',
				url: 'https://example.test/pay/',
				label: 'Pay $12.00',
				context: 'Digital Subscription',
			},
		} );
		await loadAccountItems( getDrawer() );

		const alert = getDrawer().querySelector( '.newspack-reader-account-drawer__alert' );
		expect( alert.hidden ).toBe( false );
		expect( alert.querySelector( '.newspack-ui__notice--warning' ) ).not.toBeNull();
		expect( alert.querySelector( 'p' ).textContent ).toBe( 'We couldn’t take your <b>$12.00</b> payment.' );
		expect( alert.querySelector( 'p b' ) ).toBeNull();
		const button = alert.querySelector( 'a' );
		expect( button.getAttribute( 'href' ) ).toBe( 'https://example.test/pay/' );
		expect( button.textContent ).toBe( 'Pay $12.00 Digital Subscription' );
		expect( button.querySelector( '.screen-reader-text' ).textContent ).toBe( 'Digital Subscription' );
		expect( getDrawer().dataset.alertKind ).toBe( 'payment' );
		expect( getNavLinks().map( link => link.innerHTML ) ).toEqual( [ 'Account settings', 'Subscriptions' ] );
	} );

	it.each( [
		[ 'there is no problem', { alert: null } ],
		[ 'the response has no alert', {} ],
		[
			'the page has no notice for its type',
			{ alert: { kind: 'card', type: 'error', message: 'x', url: 'https://example.test/', label: 'Fix' } },
		],
	] )( 'keep the alert hidden when %s', async ( _, extra ) => {
		renderLazyPage();
		const request = deferFetch();
		initAccountDrawer( ACCOUNT_URL );
		click( document.querySelector( '.newspack-reader__account-link' ) );
		request.resolve( { items: ITEMS, ...extra } );
		await loadAccountItems( getDrawer() );

		const alert = getDrawer().querySelector( '.newspack-reader-account-drawer__alert' );
		expect( alert.hidden ).toBe( true );
		expect( alert.innerHTML ).toBe( '' );
	} );

	it.each( [
		[ 'payment', true ],
		[ 'card', false ],
	] )( 'hide the payment snackbar only while the open drawer leads with a %s alert asking for it', async ( kind, hides ) => {
		renderLazyPage();
		document.body.insertAdjacentHTML(
			'beforeend',
			'<div class="newspack-ui__snackbar"><div class="newspack-ui__snackbar__item" data-notice-group="payment-needed"></div><div class="newspack-ui__snackbar__item" id="other-notice"></div></div>'
		);
		const request = deferFetch();
		initAccountDrawer( ACCOUNT_URL );
		click( document.querySelector( '.newspack-reader__account-link' ) );
		request.resolve( {
			items: ITEMS,
			alert: { kind, type: 'warning', message: 'Pay it.', url: 'https://example.test/pay/', label: 'Pay $12.00' },
		} );
		await loadAccountItems( getDrawer() );

		const payment = document.querySelector( '[data-notice-group="payment-needed"]' );
		const other = document.getElementById( 'other-notice' );
		expect( payment.style.display ).toBe( hides ? 'none' : '' );
		expect( other.style.display ).toBe( '' );

		getDrawer().setAttribute( 'data-state', 'closed' );
		await Promise.resolve();
		expect( payment.style.display ).toBe( '' );

		getDrawer().setAttribute( 'data-state', 'open' );
		await Promise.resolve();
		expect( payment.style.display ).toBe( hides ? 'none' : '' );
	} );
} );

describe( 'drawer for a reader who signs in on the page', () => {
	const DRAWER_URL = 'https://example.test/wp-json/newspack/v1/my-account/drawer';
	const NONCE_URL = 'https://example.test/wp-admin/admin-ajax.php?action=newspack_reader_nonce';
	const DRAWER_HTML = `<dialog id="newspack-reader-account-drawer" class="newspack-ui__modal-container newspack-ui__modal-container--drawer" data-state="closed"><div class="newspack-ui__modal"></div></dialog>`;

	/**
	 * Answer the nonce request, then the drawer request.
	 *
	 * @param {Object} drawer The drawer response: its body, or a failing status.
	 */
	function mockRequests( drawer = { body: { html: DRAWER_HTML } } ) {
		global.fetch = jest.fn( url =>
			Promise.resolve(
				url === NONCE_URL
					? { ok: true, status: 200, json: () => Promise.resolve( { nonce: 'fresh-nonce', user_id: 7 } ) }
					: { ok: ! drawer.status, status: drawer.status || 200, json: () => Promise.resolve( drawer.body || {} ) }
			)
		);
	}

	let loadAccountDrawer;

	beforeEach( () => {
		jest.isolateModules( () => {
			( { loadAccountDrawer } = require( './account-drawer' ) );
		} );
		window.newspack_reader_data = { nonce_url: NONCE_URL, nonce: 'signed-out-nonce' };
		window.newspackUI.setupModal = jest.fn( modal => modal.setAttribute( 'data-drawer-ready', '' ) );
		document.body.innerHTML = `<a class="newspack-reader__account-link" href="${ ACCOUNT_URL }">My Account</a>`;
	} );

	afterEach( () => {
		delete window.newspackUI.setupModal;
		delete window.newspack_reader_data;
	} );

	it( 'adds the drawer with the reader’s nonce, sets it up, and opens it from the account link', async () => {
		mockRequests();
		const drawer = await loadAccountDrawer( DRAWER_URL, ACCOUNT_URL );

		expect( global.fetch ).toHaveBeenCalledTimes( 2 );
		expect( global.fetch.mock.calls[ 0 ][ 0 ] ).toBe( NONCE_URL );
		expect( global.fetch.mock.calls[ 1 ][ 0 ] ).toBe( `${ DRAWER_URL }?return_to=${ encodeURIComponent( window.location.href ) }` );
		expect( global.fetch.mock.calls[ 1 ][ 1 ].headers[ 'X-WP-Nonce' ] ).toBe( 'fresh-nonce' );
		expect( window.newspack_reader_data.nonce ).toBe( 'fresh-nonce' );
		expect( drawer ).toBe( getDrawer() );
		expect( window.newspackUI.setupModal ).toHaveBeenCalledWith( drawer );

		const event = click( document.querySelector( '.newspack-reader__account-link' ) );
		expect( event.defaultPrevented ).toBe( true );
		expect( drawer.dataset.state ).toBe( 'open' );
	} );

	it.each( [
		[ 'pretty', DRAWER_URL, '/wp-json/newspack/v1/my-account/drawer' ],
		[ 'plain', 'https://example.test/?rest_route=/newspack/v1/my-account/drawer', '/' ],
	] )( 'tells the %s markup route which page to return to after sign out', async ( _, drawerUrl, path ) => {
		mockRequests();
		await loadAccountDrawer( drawerUrl, ACCOUNT_URL );

		const requested = new URL( global.fetch.mock.calls[ 1 ][ 0 ] );
		expect( requested.pathname ).toBe( path );
		expect( requested.searchParams.get( 'return_to' ) ).toBe( window.location.href );
		expect( requested.searchParams.get( 'rest_route' ) ).toBe( path === '/' ? '/newspack/v1/my-account/drawer' : null );
	} );

	it( 'asks once while a request is out, and not at all once the page has the drawer', async () => {
		mockRequests();
		const first = loadAccountDrawer( DRAWER_URL, ACCOUNT_URL );
		const second = loadAccountDrawer( DRAWER_URL, ACCOUNT_URL );
		expect( second ).toBe( first );
		await first;
		await loadAccountDrawer( DRAWER_URL, ACCOUNT_URL );

		expect( global.fetch ).toHaveBeenCalledTimes( 2 );
		expect( document.querySelectorAll( '#newspack-reader-account-drawer' ) ).toHaveLength( 1 );
	} );

	it( 'leaves the account link going to the page when the drawer is off for the reader, and asks once', async () => {
		mockRequests( { body: { html: '' } } );
		expect( await loadAccountDrawer( DRAWER_URL, ACCOUNT_URL ) ).toBeNull();

		expect( getDrawer() ).toBeNull();
		expect( click( document.querySelector( '.newspack-reader__account-link' ) ).defaultPrevented ).toBe( false );

		global.fetch.mockClear();
		expect( await loadAccountDrawer( DRAWER_URL, ACCOUNT_URL ) ).toBeNull();
		expect( global.fetch ).not.toHaveBeenCalled();
	} );

	it( 'tries again after a failed request', async () => {
		mockRequests( { status: 403 } );
		expect( await loadAccountDrawer( DRAWER_URL, ACCOUNT_URL ) ).toBeNull();
		expect( getDrawer() ).toBeNull();

		mockRequests();
		expect( await loadAccountDrawer( DRAWER_URL, ACCOUNT_URL ) ).toBe( getDrawer() );
	} );

	it.each( [
		[ 'without a nonce', () => Promise.resolve( { user_id: 7 } ) ],
		[ 'as something other than JSON', () => Promise.reject( new SyntaxError( 'Unexpected token' ) ) ],
	] )( 'keeps the account link going to the page when the nonce response comes %s', async ( _, json ) => {
		global.fetch = jest.fn( () => Promise.resolve( { ok: true, status: 200, json } ) );
		expect( await loadAccountDrawer( DRAWER_URL, ACCOUNT_URL ) ).toBeNull();

		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		expect( getDrawer() ).toBeNull();
		expect( click( document.querySelector( '.newspack-reader__account-link' ) ).defaultPrevented ).toBe( false );
	} );

	it( 'asks for nothing without the newspack-ui script to set the drawer up', async () => {
		delete window.newspackUI.setupModal;
		mockRequests();
		expect( await loadAccountDrawer( DRAWER_URL, ACCOUNT_URL ) ).toBeNull();
		expect( global.fetch ).not.toHaveBeenCalled();
	} );
} );
