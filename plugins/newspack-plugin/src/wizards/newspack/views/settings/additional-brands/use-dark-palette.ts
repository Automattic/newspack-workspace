/**
 * WordPress dependencies.
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';

/**
 * Internal dependencies.
 */
import type { Picks } from './palette';

// Dragging in the color picker changes the color many times a second.
const DELAY = 200;

export type DarkPaletteState = {
	palette: Picks | null;
	isDarkBase: boolean;
	hasError: boolean;
};

/**
 * The dark version of a palette. The theme works it out, so that the screen and the site agree.
 *
 * Holds the last palette while a new one is on its way.
 *
 * @param light     Light colors keyed by slug, or null to ask for nothing.
 * @param knownDark Dark colors to use as they are, keyed by slug.
 */
export default function useDarkPalette( light: Picks | null, knownDark: Picks ): DarkPaletteState {
	const [ state, setState ] = useState< DarkPaletteState >( { palette: null, isDarkBase: false, hasError: false } );
	const request = light && Object.keys( light ).length ? JSON.stringify( { palette: light, overrides: knownDark } ) : '';

	useEffect( () => {
		if ( ! request ) {
			return;
		}
		let isCurrent = true;
		const timeout = setTimeout( () => {
			apiFetch< { palette: Picks; isDarkBase: boolean } >( {
				path: '/newspack-block-theme/v1/dark-palette',
				method: 'POST',
				data: JSON.parse( request ),
			} )
				.then( ( { palette, isDarkBase } ) => isCurrent && setState( { palette, isDarkBase, hasError: false } ) )
				.catch( () => isCurrent && setState( current => ( { ...current, hasError: true } ) ) );
		}, DELAY );
		return () => {
			isCurrent = false;
			clearTimeout( timeout );
		};
	}, [ request ] );

	return state;
}
