/**
 * Open the gift plan picker and the "Start gift" confirmation.
 */

/**
 * Internal dependencies.
 */
import { domReady } from '../../utils';

domReady( () => {
	document.querySelectorAll< HTMLElement >( '[data-newspack-gift-modal]' ).forEach( trigger => {
		const modal = document.getElementById( `newspack-my-account__${ trigger.dataset.newspackGiftModal }` );
		if ( ! modal ) {
			return;
		}
		trigger.addEventListener( 'click', event => {
			event.preventDefault();
			modal.setAttribute( 'data-state', 'open' );
		} );
	} );
} );
