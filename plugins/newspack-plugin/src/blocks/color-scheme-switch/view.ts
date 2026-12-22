/**
 * Light and Dark Switch Block: front-end script.
 *
 * The theme's `window.newspackDarkMode` holds the choice, so every switch on the page, the admin bar's and
 * the ones in other tabs show the same one. The stylesheet already shows the scheme on screen; this script
 * sets the same state on the controls, for screen readers too.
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
		element.querySelectorAll< HTMLInputElement >( '.newspack-color-scheme-switch__input' ).forEach( input => {
			input.checked = 'dark' === scheme;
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
		element.addEventListener( 'click', event => {
			if ( ( event.target as HTMLElement ).closest( '.newspack-color-scheme-switch__button' ) ) {
				darkMode.set( 'dark' === darkMode.get() ? 'light' : 'dark' );
			}
		} );
		element.addEventListener( 'change', event => {
			const input = event.target as HTMLInputElement;
			if ( input.matches( '.newspack-color-scheme-switch__input' ) ) {
				darkMode.set( input.checked ? 'dark' : 'light' );
			}
		} );
	} );
} );
