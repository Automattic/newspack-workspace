/**
 * Opens the payment for a renewal order in the modal checkout, from a link in a
 * renewal email. A signed-out reader signs in first; the page then reloads so
 * the server can check the order is theirs before the payment opens.
 */

/**
 * Internal dependencies
 */
import { domReady } from '../../utils';

window.newspackRAS = window.newspackRAS || [];

/**
 * Remove the link's query args from the address bar.
 *
 * @param params Query args to remove.
 */
function removeLinkParams( params: string[] = [] ): void {
	const url = new URL( window.location.href );
	params.forEach( param => url.searchParams.delete( param ) );
	window.history.replaceState( null, '', url.href );
}

/**
 * Open the payment in the modal checkout, as My Account's Pay button does: request the
 * payment page first, so WooCommerce Subscriptions can put the renewal in the cart, and
 * open the page that request ends on.
 *
 * @param config The link's config.
 * @return Whether the modal checkout was ready to open.
 */
export function openPayment( config: NewspackRenewalPaymentLinkConfig ): boolean {
	const openModalCheckout = window.newspackOpenModalCheckout;
	if ( typeof openModalCheckout !== 'function' || ! config.paymentUrl ) {
		return false;
	}
	const actionType = config.actionType || 'pay_order';
	const open = ( url: string ) =>
		openModalCheckout( {
			url,
			title: null,
			actionType,
			onCheckoutComplete: () => {
				window.newspackRAS.push( [ actionType, { subscription_id: config.subscriptionId } ] );
			},
		} );
	const paymentUrl = config.paymentUrl;
	fetch( paymentUrl )
		.then( response => open( response.url || paymentUrl ) )
		.catch( () => open( paymentUrl ) );
	removeLinkParams( config.params );
	return true;
}

/**
 * Ask the reader to sign in, then reload the page to open the payment.
 */
export function signIn(): void {
	window.newspackRAS.push( readerActivation => {
		readerActivation.openAuthModal?.( {
			onSuccess: () => window.location.reload(),
			skipAuthenticatedCheck: true,
			skipSuccess: true,
			skipNewslettersSignup: true,
		} );
	} );
}

/**
 * Act on the link's config.
 *
 * @param config The link's config.
 */
export function init( config?: NewspackRenewalPaymentLinkConfig ): void {
	if ( ! config ) {
		return;
	}
	if ( config.signIn ) {
		signIn();
		return;
	}
	if ( ! config.paymentUrl ) {
		return;
	}
	// The modal checkout script loads async, so it may still be on its way.
	if ( ! openPayment( config ) && document.readyState !== 'complete' ) {
		window.addEventListener( 'load', () => openPayment( config ), { once: true } );
	}
}

domReady( () => init( window.newspackRenewalPaymentLink ) );
