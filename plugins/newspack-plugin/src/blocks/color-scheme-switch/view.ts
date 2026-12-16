/**
 * Light and Dark Switch Block: front-end script.
 *
 * The theme's `window.newspackDarkMode` holds the choice, so every switch on the page, the admin bar's and
 * the ones in other tabs show the same one.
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
		const option = element.querySelector< HTMLInputElement >( `input[value="${ scheme }"]` );
		if ( option ) {
			option.checked = true;
		}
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

	getSwitches().forEach( element =>
		element.addEventListener( 'change', event => darkMode.set( ( event.target as HTMLInputElement ).value as ColorScheme ) )
	);
} );
