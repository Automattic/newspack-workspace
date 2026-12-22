/**
 * WordPress dependencies.
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';

/**
 * Whether dark mode is on for the site.
 *
 * Asks the server, because the Theme and Brand tab changes the setting without reloading the page.
 *
 * @param initial The setting when the page loaded, or undefined when the theme has no dark mode.
 */
export default function useSiteDarkMode( initial?: boolean ) {
	const [ isEnabled, setIsEnabled ] = useState( initial ?? false );

	useEffect( () => {
		if ( initial === undefined ) {
			return;
		}
		let isCurrent = true;
		apiFetch< { newspack_dark_mode?: boolean } >( { path: '/wp/v2/settings?_fields=newspack_dark_mode' } )
			.then( ( { newspack_dark_mode: setting } ) => isCurrent && setting !== undefined && setIsEnabled( setting ) )
			.catch( () => {} );
		return () => {
			isCurrent = false;
		};
	}, [ initial ] );

	return isEnabled;
}
