/**
 * For a signed-in reader, a plain click on an account link opens the My Account
 * drawer. Modified clicks, and every click when the page has no drawer or the
 * drawer isn't set up, follow the link.
 */

import { initAccountDrawer, isPlainClick } from './account-drawer';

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
				? `<dialog id="newspack-reader-account-drawer" class="newspack-ui__modal-container newspack-ui__modal-container--drawer" data-state="closed"${
						ready ? ' data-side="right" data-drawer-ready' : ''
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

afterEach( () => {
	document.body.innerHTML = '';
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
