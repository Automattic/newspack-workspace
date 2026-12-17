/**
 * Light and Dark Switch Block: front-end script.
 *
 * The theme's `window.newspackDarkMode` holds the choice, so every switch on the page, the admin bar's and
 * the ones in other tabs show the same one. The stylesheet already shows the scheme on screen; this script
 * gives screen readers the same state.
 */

/**
 * WordPress dependencies
 */
import domReady from '@wordpress/dom-ready';

/**
 * Internal dependencies
 */
import type { ColorScheme } from './types';
import './style.scss';

const CHANGE_EVENT = 'newspack-dark-mode-change';

const getSwitches = () => document.querySelectorAll< HTMLElement >( '.newspack-color-scheme-switch' );

const show = ( scheme: ColorScheme ) =>
	getSwitches().forEach( element => {
		element.querySelectorAll< HTMLButtonElement >( '.newspack-color-scheme-switch__button' ).forEach( button => {
			const target = 'dark' === scheme ? 'light' : 'dark';
			const label = button.querySelector( `.newspack-color-scheme-switch__to-${ target } .screen-reader-text` )?.textContent?.trim();
			if ( label ) {
				button.setAttribute( 'aria-label', label );
				button.title = label;
			}
		} );
		element
			.querySelectorAll( '.newspack-color-scheme-switch__toggle' )
			.forEach( toggle => toggle.setAttribute( 'aria-checked', String( 'dark' === scheme ) ) );
		element.querySelectorAll< HTMLInputElement >( 'input[type="radio"]' ).forEach( input => {
			input.checked = input.value === scheme;
			input.closest( 'label' )?.classList.toggle( 'selected', input.checked );
		} );
	} );

domReady( () => {
	const darkMode = window.newspackDarkMode;

	// The theme left this page without a dark version, so there is nothing to switch.
	if ( ! darkMode ) {
		getSwitches().forEach( element => element.remove() );
		return;
	}

	show( darkMode.get() );
	document.addEventListener( CHANGE_EVENT, () => show( darkMode.get() ) );

	getSwitches().forEach( element => {
		element.addEventListener( 'change', event => {
			const input = event.target as HTMLInputElement;
			if ( 'radio' === input.type ) {
				darkMode.set( input.value as ColorScheme );
			}
		} );
		element.addEventListener( 'click', event => {
			if ( ( event.target as HTMLElement ).closest( '.newspack-color-scheme-switch__button, .newspack-color-scheme-switch__toggle' ) ) {
				darkMode.set( 'dark' === darkMode.get() ? 'light' : 'dark' );
			}
		} );
	} );
} );
