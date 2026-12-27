/**
 * Opens the payment for a renewal order in the modal checkout, from a link in a
 * renewal email. A signed-out reader signs in first; the page then reloads so
 * the server can check the order is theirs before the payment opens.
 */

/**
 * Internal dependencies
 */
import { domReady, fetchCartSetup } from '../../utils';

window.newspackRAS = window.newspackRAS || [];

const RELOAD_KEY = 'newspack-renewal-payment-link-reload';

/**
 * The session storage key that marks the reload after a sign-in, for the link's order.
 *
 * @param params The link's query args, the order first.
 */
function getReloadKey( params: string[] = [] ): string {
	const orderId = new URL( window.location.href ).searchParams.get( params[ 0 ] || '' ) || '';
	return `${ RELOAD_KEY }-${ orderId }`;
}

/**
 * Whether the page reloaded after a sign-in for this link, forgetting it so the next
 * visit starts over.
 *
 * @param params The link's query args.
 */
function takeReloadMark( params: string[] = [] ): boolean {
	try {
		const key = getReloadKey( params );
		const isMarked = window.sessionStorage.getItem( key ) !== null;
		window.sessionStorage.removeItem( key );
		return isMarked;
	} catch {
		return false;
	}
}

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
	const spinner = document.createElement( 'div' );
	spinner.classList.add( 'newspack-ui' );
	spinner.setAttribute( 'role', 'status' );
	const spinnerIcon = document.createElement( 'div' );
	spinnerIcon.classList.add( 'newspack-ui__spinner' );
	spinnerIcon.appendChild( document.createElement( 'span' ) );
	spinner.appendChild( spinnerIcon );
	if ( config.loadingLabel ) {
		const label = document.createElement( 'span' );
		label.classList.add( 'screen-reader-text' );
		label.textContent = config.loadingLabel;
		spinner.appendChild( label );
	}
	document.body.appendChild( spinner );
	const open = ( url: string ) => {
		openModalCheckout( {
			url,
			title: null,
			actionType,
			onCheckoutComplete: () => {
				window.newspackRAS.push( [ actionType, { subscription_id: config.subscriptionId } ] );
			},
		} );
		spinner.remove();
	};
	const paymentUrl = config.paymentUrl;
	fetchCartSetup( paymentUrl )
		.then( response => open( response.url || paymentUrl ) )
		.catch( () => open( paymentUrl ) );
	removeLinkParams( config.params );
	return true;
}

/**
 * Ask the reader to sign in, then reload the page to open the payment. The page
 * reloads once per link, so a sign-in that reports success at once, such as where
 * the site doesn't render the sign-in modal, cannot reload it again and again.
 *
 * @param params The link's query args.
 */
export function signIn( params: string[] = [] ): void {
	if ( takeReloadMark( params ) ) {
		return;
	}
	window.newspackRAS.push( readerActivation => {
		readerActivation.openAuthModal?.( {
			onSuccess: () => {
				try {
					window.sessionStorage.setItem( getReloadKey( params ), '1' );
				} catch {
					return;
				}
				window.location.reload();
			},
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
		signIn( config.params );
		return;
	}
	const paymentUrl = config.paymentUrl;
	if ( ! paymentUrl ) {
		return;
	}
	takeReloadMark( config.params );
	if ( openPayment( config ) ) {
		return;
	}
	const goToPaymentPage = () => window.location.assign( paymentUrl );
	if ( document.readyState === 'complete' ) {
		goToPaymentPage();
		return;
	}
	// The modal checkout script loads async, so it may still be on its way.
	window.addEventListener(
		'load',
		() => {
			if ( ! openPayment( config ) ) {
				goToPaymentPage();
			}
		},
		{ once: true }
	);
}

domReady( () => init( window.newspackRenewalPaymentLink ) );
