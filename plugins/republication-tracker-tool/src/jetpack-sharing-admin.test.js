/**
 * The Republish icon on Jetpack's sharing settings screen (16.3 and later).
 *
 * The markup follows Jetpack's own: every service it has no logo for gets
 * `svg.social-logo-share` inside a button labelled with the service name, as
 * text or, for "Icon only", as an aria-label.
 */

const genericLogo = '<svg class="social-logo social-logo-share" viewBox="0 0 24 24"><g><path d="M0 0"></path></g></svg>';
const button = ( name, { iconOnly = false } = {} ) =>
	iconOnly ? `<button aria-label="${ name }">${ genericLogo }</button>` : `<button>${ genericLogo }${ name }</button>`;

const observers = [];
const RealMutationObserver = window.MutationObserver;

beforeEach( () => {
	window.MutationObserver = class extends RealMutationObserver {
		constructor( callback ) {
			super( callback );
			observers.push( this );
		}
	};
} );

afterEach( () => {
	observers.splice( 0 ).forEach( observer => observer.disconnect() );
	window.MutationObserver = RealMutationObserver;
	document.body.innerHTML = '';
} );

const loadScript = markup => {
	document.body.innerHTML = `
		<div id="app">${ markup }</div>
		<template id="republication-tracker-tool-jetpack-icon" data-service-name="Republish"><svg class="republish-icon"></svg></template>`;
	jest.isolateModules( () => {
		require( '../assets/jetpack-sharing-admin' );
	} );
};

const logoOf = name =>
	[ ...document.querySelectorAll( 'button' ) ]
		.find( el => ( el.getAttribute( 'aria-label' ) || el.textContent.trim() ) === name )
		.querySelector( 'svg.social-logo' );

const flushMutations = () => new Promise( resolve => setTimeout( resolve ) );

describe( 'Republish icon on the Jetpack sharing settings screen', () => {
	it( 'gives the Republish button its icon, with and without its label', () => {
		loadScript( button( 'Republish' ) + button( 'Republish', { iconOnly: true } ) );

		document.querySelectorAll( 'button' ).forEach( el => {
			expect( el.querySelectorAll( 'svg.social-logo > svg.republish-icon' ) ).toHaveLength( 1 );
		} );
	} );

	it( "leaves other services' generic logo alone", () => {
		loadScript( button( 'Republish' ) + button( 'Other service' ) );

		expect( logoOf( 'Other service' ).querySelector( '.republish-icon' ) ).toBeNull();
		expect( logoOf( 'Other service' ).hasAttribute( 'data-republication-tracker-tool-icon' ) ).toBe( false );
	} );

	it( 'gives the icon to a button added later, such as in the picker, only once', async () => {
		loadScript( '' );

		document.getElementById( 'app' ).insertAdjacentHTML( 'beforeend', button( 'Republish' ) );
		await flushMutations();
		document.getElementById( 'app' ).insertAdjacentHTML( 'beforeend', '<span></span>' );
		await flushMutations();

		expect( logoOf( 'Republish' ).querySelectorAll( '.republish-icon' ) ).toHaveLength( 1 );
	} );

	it( "keeps Jetpack's own drawing in place for React", () => {
		loadScript( button( 'Republish' ) );

		expect( logoOf( 'Republish' ).querySelector( 'g' ) ).not.toBeNull();
	} );
} );
