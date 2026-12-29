const NAME = 'Gift this article';
const MARKED_NAME = NAME + '\u{2060}';
const tile = ( name, logo = 'share' ) => `<button type="button"><svg class="social-logo social-logo-${ logo }"><path /></svg>${ name }</button>`;
const submit = `<button type="submit"><svg class="social-logo social-logo-share"></svg>${ MARKED_NAME }</button><button type="submit">${ NAME }</button>`;
const tilesWithIcon = () =>
	[ ...document.querySelectorAll( 'button' ) ].filter( button => button.querySelector( '[data-icon]' ) ).map( button => button.textContent );

describe( "The Save service on Jetpack's sharing settings screen", () => {
	it( 'gets its icon, and a submit button or a service with the same words does not', () => {
		let onChange;
		window.MutationObserver = class {
			constructor( callback ) {
				onChange = callback;
			}
			observe() {}
		};
		document.body.innerHTML = `
			<template id="newspack-saved-stories-icon" data-service-name="${ MARKED_NAME }"><svg data-icon></svg></template>
			<div>${ tile( NAME ) + tile( MARKED_NAME ) + tile( 'Email', 'mail' ) }</div>${ submit }`;
		jest.isolateModules( () => require( './sharing-admin' ) );
		expect( tilesWithIcon() ).toEqual( [ MARKED_NAME ] );

		document.querySelector( 'div' ).innerHTML = tile( MARKED_NAME ) + tile( NAME );
		onChange();
		expect( tilesWithIcon() ).toEqual( [ MARKED_NAME ] );
		expect( document.querySelectorAll( '[data-icon]' ) ).toHaveLength( 1 );
	} );
} );
