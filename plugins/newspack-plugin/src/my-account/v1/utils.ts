/* global newspackMyAccountV1 */

import { getPaymentReturnUrl, onOverlaysClose, queuePageReload } from '../../reader-activation/utils';
import { fetchCartSetup } from '../../utils';

window.newspackRAS = window.newspackRAS || [];

let modalCheckoutRedirectUrl: string | null = null;

const PAYMENT_RETURN_ACTIONS = [ 'resubscribe', 'renewal_early', 'donation_renewal', 'subscription_renewal', 'pay_order' ];

/**
 * Where to send the reader once a modal checkout closes. A payment toward a donation or
 * subscription returns through My Account, which leads to what was paid for and says
 * what changed. Otherwise: the subscription it paid for, the Donations page after a
 * donation is restarted or bought again, or the order's page. Null reloads the current page instead,
 * as after paying for a donation the reader is already on.
 *
 * @param data       The order details object.
 * @param actionType The action of the button that opened the checkout.
 * @return The URL, or null to reload.
 */
export function getCheckoutRedirectUrl( data: NewspackModalCheckoutOrderDetails, actionType: string ): string | null {
	const { subscription_renewal, subscription_ids, order_id, product_type } = data;
	if ( order_id && newspackMyAccountV1.paymentReturnUrl && PAYMENT_RETURN_ACTIONS.includes( actionType ) ) {
		return getPaymentReturnUrl( newspackMyAccountV1.paymentReturnUrl, order_id );
	}
	if ( subscription_ids?.length ) {
		return `${ newspackMyAccountV1.myAccountUrl }/view-subscription/${ subscription_ids[ 0 ] }`;
	}
	if ( subscription_renewal ) {
		return `${ newspackMyAccountV1.myAccountUrl }/view-subscription/${ subscription_renewal }`;
	}
	if ( ! order_id ) {
		return null;
	}
	if ( 'donation' !== product_type ) {
		return `${ newspackMyAccountV1.myAccountUrl }/view-order/${ order_id }`;
	}
	return [ 'resubscribe', 'order_again' ].includes( actionType ) ? newspackMyAccountV1.donationsUrl : null;
}

/**
 * Handle the modal close event.
 */
function handleClose() {
	// If there's a redirect URL, navigate to it; otherwise reload the page.
	if ( modalCheckoutRedirectUrl ) {
		const redirectUrl = modalCheckoutRedirectUrl;
		modalCheckoutRedirectUrl = null;
		onOverlaysClose( () => {
			window.location.href = redirectUrl;
		} );
	} else {
		queuePageReload();
	}
}

/**
 * Register a modal checkout button.
 *
 * Must receive a link element with a `href` attribute that points to a cart
 * generation URL.
 *
 * @param element               The element to register.
 * @param title                 The modal title.
 * @param actionType            The action type.
 * @param onCheckoutComplete    The function to call when the checkout is complete.
 * @param onClose               The function to call when the modal is closed. Default is `handleClose`.
 * @param redirectToResponseUrl Whether to redirect to the response URL. Default is `true`.
 */
export function registerModalCheckoutButton(
	element: Element,
	title: string | null,
	actionType: string,
	onCheckoutComplete?: ( data: NewspackModalCheckoutOrderDetails ) => void,
	onClose?: ( () => void ) | null,
	redirectToResponseUrl = true
) {
	const spinner = document.createElement( 'div' );
	spinner.classList.add( 'newspack-ui' );
	spinner.innerHTML = '<div class="newspack-ui__spinner"><span></span></div>';

	const openCheckout = async ( url: string ) => {
		const response = await fetchCartSetup( url );
		window.newspackOpenModalCheckout!( {
			url: redirectToResponseUrl ? response.url : null,
			title,
			actionType,
			onCheckoutComplete: ( data?: unknown ) => {
				// The modal-checkout API types its payload as `unknown`; it dispatches
				// the order details these callbacks read.
				const orderDetails = data as NewspackModalCheckoutOrderDetails;
				modalCheckoutRedirectUrl = getCheckoutRedirectUrl( orderDetails, actionType );
				if ( onCheckoutComplete ) {
					onCheckoutComplete( orderDetails );
				}
			},
			onClose: onClose || handleClose,
		} );
	};

	element.addEventListener( 'click', ev => {
		document.body.appendChild( spinner );

		const url = element.getAttribute( 'href' );
		if ( ! url ) {
			return;
		}

		try {
			openCheckout( url );
			ev.preventDefault();
		} catch ( error ) {
			document.body.removeChild( spinner );
			console.error( error ); // eslint-disable-line no-console
		}
	} );
}
