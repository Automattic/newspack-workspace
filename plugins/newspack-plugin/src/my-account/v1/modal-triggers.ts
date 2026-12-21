/**
 * Open a My Account dialog from the button that names it. The gift attribute is an alias
 * kept for markup rendered before the neutral one.
 */

/**
 * Internal dependencies.
 */
import { domReady } from '../../utils';

const TRIGGER_SELECTOR = '[data-newspack-my-account-modal], [data-newspack-gift-modal]';

/**
 * The button that opens a My Account dialog.
 *
 * @param id ID of the dialog, without its `newspack-my-account__` prefix.
 */
export const getModalTrigger = ( id: string ): HTMLElement | null =>
	document.querySelector< HTMLElement >( `[data-newspack-my-account-modal="${ id }"], [data-newspack-gift-modal="${ id }"]` );

domReady( () => {
	document.addEventListener( 'click', event => {
		const trigger = ( event.target as Element | null )?.closest< HTMLElement >( TRIGGER_SELECTOR );
		if ( ! trigger ) {
			return;
		}
		const id = trigger.dataset.newspackMyAccountModal || trigger.dataset.newspackGiftModal;
		const modal = id ? document.getElementById( `newspack-my-account__${ id }` ) : null;
		if ( ! modal ) {
			return;
		}
		event.preventDefault();
		modal.setAttribute( 'data-state', 'open' );
	} );
} );
