/**
 * Open the gift plan picker and the "Start gift" confirmation, and the checkout behind a
 * gift recipient's Subscribe button, which the link in the gift's ending email opens. A
 * recipient sent to sign in from the gift link lands with that confirmation open.
 */

/**
 * Internal dependencies.
 */
import { domReady } from '../../utils';
import { registerModalCheckoutButton } from './utils';

const SUBSCRIBE_QUERY_ARG = 'newspack_gift_subscribe';
const START_QUERY_ARG = 'newspack_gift_start';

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

	const subscribeButtons = document.querySelectorAll< HTMLElement >( '.newspack-my-account__gift-subscribe' );
	subscribeButtons.forEach( button => {
		registerModalCheckoutButton( button, button.dataset.title || null, 'gift_subscribe' );
	} );

	const params = new URLSearchParams( window.location.search );
	const subscribe = params.has( SUBSCRIBE_QUERY_ARG );
	const startGift = params.get( START_QUERY_ARG );
	if ( ! subscribe && null === startGift ) {
		return;
	}
	params.delete( SUBSCRIBE_QUERY_ARG );
	params.delete( START_QUERY_ARG );
	const query = params.toString();
	window.history.replaceState( null, '', window.location.pathname + ( query ? `?${ query }` : '' ) + window.location.hash );
	if ( subscribe ) {
		subscribeButtons[ 0 ]?.click();
	} else if ( startGift && /^\d+$/.test( startGift ) ) {
		document.querySelector< HTMLElement >( `[data-newspack-gift-modal="confirm-start-gift-${ startGift }"]` )?.click();
	}
} );
