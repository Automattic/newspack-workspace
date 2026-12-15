/**
 * Open the gift plan picker and the "Start gift" confirmation, and the checkout behind a
 * gift recipient's Subscribe button, which the link in the gift's ending email opens. A
 * recipient sent to sign in from the gift link lands with that confirmation open. Also
 * refreshes the Give section behind the gift confirmation once a gift checkout completes,
 * and copies the link a giver hands over themselves.
 */

/**
 * Internal dependencies.
 */
import { domReady } from '../../utils';
import { registerModalCheckoutButton } from './utils';

const SUBSCRIBE_QUERY_ARG = 'newspack_gift_subscribe';
const START_QUERY_ARG = 'newspack_gift_start';
const CHECKOUT_IFRAME_NAME = 'newspack_modal_checkout_iframe';
const CHECKOUT_CONTAINER_ID = 'newspack_modal_checkout_container';
const GIVE_SECTION_SELECTOR = '.newspack-my-account__subscriptions--give';

const GIFT_THANK_YOU_SELECTOR = '.modal-checkout-thankyou--gift';

const copyText = async ( text: string ): Promise< boolean > => {
	try {
		await navigator.clipboard.writeText( text );
		return true;
	} catch {
		return false;
	}
};

const copyGiftLink = async ( button: HTMLElement ) => {
	const link = button.dataset.newspackGiftLink || '';
	const fallback = button.parentElement?.querySelector< HTMLElement >( '.newspack-my-account__gift-link-fallback' );
	const field = fallback?.querySelector( 'input' );
	const notices = typeof newspackUI !== 'undefined' ? newspackUI?.notices : undefined;
	if ( link && ( await copyText( link ) ) ) {
		if ( fallback ) {
			fallback.hidden = true;
		}
		notices?.createNotice?.( button.dataset.copiedText || '', 'success' );
		return;
	}
	notices?.createNotice?.( button.dataset.copyFailedText || '', 'error' );
	if ( fallback && field ) {
		field.value = link;
		fallback.hidden = false;
		field.focus();
		field.select();
	}
};

const refreshGiveSection = async () => {
	try {
		const response = await fetch( window.location.href, { credentials: 'same-origin', cache: 'no-store' } );
		if ( ! response.ok ) {
			return;
		}
		const fetched = new DOMParser().parseFromString( await response.text(), 'text/html' ).querySelector( GIVE_SECTION_SELECTOR );
		const current = document.querySelector( GIVE_SECTION_SELECTOR );
		if ( fetched && current ) {
			current.replaceWith( document.importNode( fetched, true ) );
		}
	} catch {
		// Closing the completed checkout reloads the page.
	}
};

const watchCheckout = ( frame: HTMLIFrameElement ) => {
	if ( ! document.querySelector( GIVE_SECTION_SELECTOR ) ) {
		return;
	}
	let container: ( HTMLElement & { checkoutComplete?: boolean } ) | null = null;
	try {
		container = frame.contentDocument?.getElementById( CHECKOUT_CONTAINER_ID ) ?? null;
	} catch {
		return;
	}
	if ( ! container ) {
		return;
	}
	const target = container;
	const refreshAfterGift = () => {
		if ( target.querySelector( GIFT_THANK_YOU_SELECTOR ) ) {
			refreshGiveSection();
		}
	};
	if ( target.checkoutComplete ) {
		refreshAfterGift();
		return;
	}
	target.addEventListener( 'checkout-complete', refreshAfterGift, { once: true } );
};

domReady( () => {
	document.addEventListener( 'click', event => {
		const copyButton = ( event.target as Element | null )?.closest< HTMLElement >( '[data-newspack-gift-link]' );
		if ( copyButton ) {
			event.preventDefault();
			copyGiftLink( copyButton );
			return;
		}
		const trigger = ( event.target as Element | null )?.closest< HTMLElement >( '[data-newspack-gift-modal]' );
		if ( ! trigger ) {
			return;
		}
		const modal = document.getElementById( `newspack-my-account__${ trigger.dataset.newspackGiftModal }` );
		if ( ! modal ) {
			return;
		}
		event.preventDefault();
		modal.setAttribute( 'data-state', 'open' );
	} );

	document.addEventListener(
		'load',
		event => {
			const frame = event.target;
			if ( frame instanceof HTMLIFrameElement && frame.name === CHECKOUT_IFRAME_NAME ) {
				watchCheckout( frame );
			}
		},
		true
	);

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
