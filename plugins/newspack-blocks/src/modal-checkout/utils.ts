/**
 * An iframe element augmented with the modal checkout's readiness bookkeeping.
 */
export interface CheckoutIframe extends HTMLIFrameElement {
	_ready?: boolean;
	_readyTimer?: ReturnType< typeof setTimeout >;
	_observer?: MutationObserver;
	_locationObserver?: ReturnType< typeof setInterval >;
}

/**
 * The checkout container element inside the iframe document, augmented with the
 * lifecycle flags dispatched from the checkout script.
 */
export interface CheckoutContainer extends HTMLElement {
	checkoutReady?: boolean;
	checkoutComplete?: boolean;
	checkoutPlaceOrderStart?: boolean;
	checkoutPlaceOrderProcessing?: boolean;
	checkoutPlaceOrderError?: boolean;
	checkoutPlaceOrderCriticalError?: boolean;
}

/**
 * Checkout data assembled from a form and/or a `data-checkout` attribute.
 */
export type CheckoutData = Record< string, string >;

/**
 * A checkout lifecycle callback. Invoked either directly (no event) or as a DOM
 * event listener (with the dispatched event).
 */
export type CheckoutEventCallback = ( event?: Event ) => void;

/**
 * Specify a function to execute when the DOM is fully loaded.
 *
 * @see https://github.com/WordPress/gutenberg/blob/trunk/packages/dom-ready/
 *
 * @param {Function} callback A function to execute after the DOM is ready.
 * @return {void}
 */
export function domReady( callback: () => void ): void {
	if ( typeof document === 'undefined' || typeof callback !== 'function' ) {
		return;
	}
	if (
		document.readyState === 'complete' || // DOMContentLoaded + Images/Styles/etc loaded, so we call directly.
		document.readyState === 'interactive' // DOMContentLoaded fires at this point, so we call directly.
	) {
		return void callback();
	}
	// DOMContentLoaded has not fired yet, delay callback until then.
	document.addEventListener( 'DOMContentLoaded', callback );
}

/**
 * Run a callback once every deferred script on the page has executed.
 *
 * Deferred scripts run after parsing ends and before DOMContentLoaded, and
 * this bundle is async, so it can execute in between — domReady() only waits
 * for parsing. readyState is `interactive` on both sides of DOMContentLoaded,
 * so in that state navigation timing settles whether the event already fired.
 *
 * @param {Function} callback The function to run.
 * @return {void}
 */
export function afterDeferredScripts( callback: () => void ): void {
	const { readyState } = document;
	if ( readyState === 'complete' || ( readyState === 'interactive' && hasDomContentLoadedFired() ) ) {
		return void callback();
	}
	document.addEventListener( 'DOMContentLoaded', callback, { once: true } );
}

/**
 * Whether DOMContentLoaded has fired, according to navigation timing.
 *
 * Without a navigation entry there is nothing to consult, and waiting would
 * risk an event that never comes: report it as fired, which degrades to
 * running immediately.
 *
 * @return {boolean} Whether the event has fired.
 */
function hasDomContentLoadedFired(): boolean {
	const [ navigation ] = ( window.performance?.getEntriesByType?.( 'navigation' ) || [] ) as PerformanceNavigationTiming[];
	return ! navigation || navigation.domContentLoadedEventStart > 0;
}

// The focus rules of newspack-ui's modals (newspack-plugin's focus.js), which this
// plugin can't depend on.
const FOCUSABLE = 'a[href], button, iframe, input, select, textarea, [tabindex]';
const FIELDS = 'input:not([type="button"], [type="submit"], [type="reset"], [type="image"], [readonly]), select, textarea:not([readonly])';

/**
 * The elements Tab can reach inside an element, in order.
 *
 * @param {HTMLElement} root The element to look in.
 *
 * @return {HTMLElement[]} The reachable elements.
 */
export function getTabbableElements( root: HTMLElement ): HTMLElement[] {
	const view = root.ownerDocument.defaultView!;
	return [ ...root.querySelectorAll< HTMLElement >( FOCUSABLE ) ].filter( element => {
		// `disabled`/`type` exist only on form controls; reading them off a plain
		// HTMLElement yields undefined, which is the historical behaviour.
		const control = element as HTMLElement & { disabled?: boolean; type?: string };
		return (
			! control.disabled &&
			'hidden' !== control.type &&
			element.tabIndex >= 0 &&
			! element.closest( '[inert], [aria-hidden="true"]' ) &&
			element.getClientRects().length > 0 &&
			'hidden' !== view.getComputedStyle( element ).visibility
		);
	} );
}

/**
 * The first field Tab can reach inside an element.
 *
 * @param {HTMLElement} root The element to look in.
 *
 * @return {HTMLElement|null} The field.
 */
export function getFirstField( root: HTMLElement ): HTMLElement | null {
	return getTabbableElements( root ).find( element => element.matches( FIELDS ) ) || null;
}

/**
 * Where focus lands in a checkout screen: its first field, else its first action.
 *
 * @param {HTMLElement} root The element to look in.
 *
 * @return {HTMLElement|null} The element to focus.
 */
export function getInitialFocus( root: HTMLElement ): HTMLElement | null {
	return getFirstField( root ) || getTabbableElements( root )[ 0 ] || null;
}

// Payment providers put card fields on the page too. Only their overlays, fixed over it,
// are challenges. Matches the frames newspack-ui's modals step down for.
const PAYMENT_FRAMES = 'iframe[src*="js.stripe.com"], iframe[src*="hooks.stripe.com"], iframe[src*="paypal.com"]';

/**
 * Whether a payment challenge, like 3D Secure, is showing over a page.
 *
 * @param {Document} doc The page's document.
 *
 * @return {boolean} Whether one is showing.
 */
export function isPaymentChallengeShown( doc: Document ): boolean {
	const view = doc.defaultView!;
	const isInFixedLayer = ( element: Element ): boolean => {
		for ( let node: Element | null = element; node && node !== doc.body; node = node.parentElement ) {
			if ( 'fixed' === view.getComputedStyle( node ).position ) {
				return true;
			}
		}
		return false;
	};
	return [ ...doc.querySelectorAll( PAYMENT_FRAMES ) ].some(
		frame => frame.getClientRects().length > 0 && 'hidden' !== view.getComputedStyle( frame ).visibility && isInFixedLayer( frame )
	);
}

const PAYMENT_SECTION = '.woocommerce-checkout-payment';

/**
 * Note the payment control that has focus, so it can be found again once a checkout
 * refresh has replaced the payment section.
 *
 * @param {Document} doc The page's document.
 *
 * @return {{id: string, name: string}|null} The control's id, and its group's name if it is a radio. Null when focus is elsewhere.
 */
export function getPaymentFocus( doc: Document ): { id: string; name: string } | null {
	const { activeElement } = doc;
	if ( ! activeElement?.closest?.( PAYMENT_SECTION ) ) {
		return null;
	}
	const control = activeElement as HTMLInputElement;
	return {
		id: activeElement.id || '',
		name: 'radio' === control.type ? control.name : '',
	};
}

/**
 * Return focus to the payment control noted before a checkout refresh, if the refresh
 * dropped it to the body. A radio goes to the checked one in its group; otherwise the
 * control with the same id, then the checked payment method.
 *
 * @param {Document} doc          The page's document.
 * @param {Object}   focused      What getPaymentFocus() noted.
 * @param {string}   focused.id   The control's id.
 * @param {string}   focused.name The radio group's name, if the control is a radio.
 *
 * @return {HTMLElement|null} The control that took focus.
 */
export function restorePaymentFocus( doc: Document, { id, name }: { id: string; name: string } ): HTMLElement | null {
	const { activeElement } = doc;
	if ( activeElement && activeElement !== doc.body ) {
		return null;
	}
	const candidates = [
		name &&
			[ ...doc.querySelectorAll< HTMLInputElement >( `${ PAYMENT_SECTION } input[type="radio"]:checked` ) ].find(
				input => input.name === name
			),
		id && doc.getElementById( id ),
		doc.querySelector< HTMLElement >( 'input[name="payment_method"]:checked' ),
	];
	for ( const candidate of candidates ) {
		if ( candidate ) {
			candidate.focus( { preventScroll: true } );
			if ( doc.activeElement === candidate ) {
				return candidate;
			}
		}
	}
	return null;
}

/**
 * Put the order summary between the payment methods and the place order button,
 * or above the payment box when the order needs no payment.
 *
 * A checkout update replaces `#payment` whole, taking a summary placed inside it
 * along. A detached summary goes back with the update's review table, because
 * WooCommerce only refreshes the table while it is in the document. A summary
 * already in place, or one that holds `#payment` itself (classic themes other
 * than Newspack's), is not moved, so focus inside it survives the update.
 *
 * @param {Document}     doc           The checkout document.
 * @param {Element|null} summary       The summary placed last time, if any.
 * @param {string}       [reviewTable] The update's review table fragment, if any.
 *
 * @return {Element|null} The summary, or null when the checkout has none.
 */
export function placeOrderSummary( doc: Document, summary: Element | null, reviewTable?: string ): Element | null {
	const attached = doc.querySelector( '.order-review-wrapper' );
	const current = attached || summary;
	if ( ! current ) {
		return null;
	}
	if ( ! attached && reviewTable ) {
		const table = current.querySelector( '.woocommerce-checkout-review-order-table' );
		if ( table ) {
			table.outerHTML = reviewTable;
		}
	}
	const paymentMethods = doc.querySelector( '.payment_methods' );
	if ( paymentMethods ) {
		if ( paymentMethods.nextElementSibling !== current && ! current.contains( paymentMethods ) ) {
			paymentMethods.after( current );
		}
		return current;
	}
	const payment = doc.querySelector( '#payment' );
	if ( payment && payment.previousElementSibling !== current && ! current.contains( payment ) ) {
		payment.before( current );
	}
	return current;
}

/**
 * Restate an element's computed background as an inline `rgb()`/`rgba()` value.
 *
 * Stripe picks its light or dark card form from the first opaque background
 * around the form, and parses it with tinycolor, which reads modern color
 * syntax (`oklab()`, `color()`, what `color-mix()` computes to) as black. The
 * color drawn is unchanged; only its notation moves to one Stripe can read,
 * so the form still follows the theme's own light or dark surface. It has to
 * run before Stripe mounts, since Stripe caches its theme for the page.
 *
 * @param {HTMLElement|null} element The element whose background Stripe reads.
 *
 * @return {void}
 */
export function setReadableBackground( element: HTMLElement | null ): void {
	if ( ! element ) {
		return;
	}
	const background = window.getComputedStyle( element ).backgroundColor;
	if ( ! background || /^(rgba?\(|#)/.test( background ) ) {
		return;
	}
	const context = document.createElement( 'canvas' ).getContext?.( '2d', { willReadFrequently: true } );
	if ( ! context ) {
		return;
	}
	// A canvas ignores a color it can't parse and keeps its previous fill, so
	// start from transparent: an unreadable color then draws nothing and is
	// skipped below, rather than painting the element black.
	context.fillStyle = 'transparent';
	context.fillStyle = background;
	context.fillRect( 0, 0, 1, 1 );
	const [ r, g, b, a ] = context.getImageData( 0, 0, 1, 1 ).data;
	if ( a === 0 ) {
		return;
	}
	element.style.backgroundColor =
		a === 255 ? `rgb(${ r }, ${ g }, ${ b })` : `rgba(${ r }, ${ g }, ${ b }, ${ Math.round( ( a / 255 ) * 100 ) / 100 })`;
}

/**
 * Create a hidden input field.
 *
 * @param {string} name  The name of the input field.
 * @param {string} value The value of the input field. Optional.
 *
 * @return {HTMLInputElement} The hidden input element.
 */
export function createHiddenInput( name: string, value: string | null = null ): HTMLInputElement {
	const input = document.createElement( 'input' );
	input.type = 'hidden';
	input.name = name;

	// Set the value if provided.
	if ( value ) {
		input.value = value;
	}

	return input;
}

/**
 * Run a callback when an iframe is ready.
 *
 * @param {HTMLIFrameElement} iframe  The iframe element.
 * @param {Function}          cb      The callback to execute when the iframe is ready.
 * @param {Function}          onReset The callback to execute when the iframe is reset.
 *
 * @return {void}
 */
export function iframeReady( iframe: CheckoutIframe, cb: () => void, onReset?: () => void ): void {
	iframe._ready = false;
	if ( iframe._readyTimer ) {
		clearTimeout( iframe._readyTimer );
	}
	let fired = false;
	let lastLocation = '';

	function ready( this: Document ) {
		if ( ! fired ) {
			fired = true;
			clearTimeout( iframe._readyTimer );
			cb.call( this );
		}
	}

	function readyState( this: Document ) {
		if ( this.readyState === 'complete' ) {
			ready.call( this );
		}
	}

	function cleanup() {
		iframe._ready = false;
		if ( onReset ) {
			onReset();
		}
		if ( iframe._readyTimer ) {
			clearTimeout( iframe._readyTimer );
		}
		const doc = iframe.contentDocument || iframe.contentWindow?.document;
		if ( doc ) {
			doc.removeEventListener( 'DOMContentLoaded', ready );
			doc.removeEventListener( 'readystatechange', readyState );
		}
	}

	function checkLoaded() {
		if ( iframe._ready ) {
			cleanup();
			return;
		}
		const doc = iframe.contentDocument || iframe.contentWindow?.document;
		if ( doc && doc.URL.indexOf( 'about:' ) !== 0 ) {
			if ( doc?.readyState === 'complete' ) {
				ready.call( doc );
			} else {
				doc.addEventListener( 'DOMContentLoaded', ready );
				doc.addEventListener( 'readystatechange', readyState );
			}
		} else {
			iframe._readyTimer = setTimeout( checkLoaded, 10 );
		}
	}

	function handleLocationChange() {
		const doc = iframe.contentDocument || iframe.contentWindow?.document;
		if ( doc && doc.URL !== lastLocation ) {
			lastLocation = doc.URL;
			fired = false;
			cleanup();
			checkLoaded();
		}
	}

	// Set up MutationObserver to watch for src changes
	if ( ! iframe._observer ) {
		iframe._observer = new MutationObserver( mutations => {
			mutations.forEach( mutation => {
				if ( mutation.type === 'attributes' && mutation.attributeName === 'src' ) {
					fired = false;
					cleanup();
					checkLoaded();
				}
			} );
		} );
		iframe._observer.observe( iframe, { attributes: true } );
	}

	// Set up location change detection
	if ( ! iframe._locationObserver ) {
		iframe._locationObserver = setInterval( handleLocationChange, 50 );
	}

	checkLoaded();
}

/**
 * Run a callback when the checkout is ready.
 *
 * @param {Object}   container The container element inside the iframe document.
 * @param {Function} callback  The callback to execute when the checkout is ready.
 */
export function onCheckoutReady( container: CheckoutContainer, callback: CheckoutEventCallback ) {
	if ( container.checkoutReady ) {
		callback();
	} else {
		container.addEventListener( 'checkout-ready', callback );
	}
}

/**
 * Run a callback when the checkout place order starts.
 *
 * @param {Object}   container The container element inside the iframe document.
 * @param {Function} callback  The callback to execute when the checkout place order starts.
 */
export function onCheckoutPlaceOrderStart( container: CheckoutContainer, callback: CheckoutEventCallback ) {
	if ( container.checkoutPlaceOrderStart ) {
		callback();
	} else {
		container.addEventListener( 'checkout-place-order-start', callback );
	}
}

/**
 * Run a callback when the checkout place order is processing.
 *
 * @param {Object}   container The container element inside the iframe document.
 * @param {Function} callback  The callback to execute when the checkout place order is processing.
 */
export function onCheckoutPlaceOrderProcessing( container: CheckoutContainer, callback: CheckoutEventCallback ) {
	if ( container.checkoutPlaceOrderProcessing ) {
		callback();
	} else {
		container.addEventListener( 'checkout-place-order-processing', callback );
	}
}

/**
 * Run a callback when the order is placed and the gateway shows its own step in place.
 *
 * @param {Object}   container The container element inside the iframe document.
 * @param {Function} callback  The callback to execute when the gateway takes over.
 */
export function onCheckoutPlaceOrderGatewayAction( container: CheckoutContainer, callback: CheckoutEventCallback ) {
	container.addEventListener( 'checkout-place-order-gateway-action', callback );
}

/**
 * Run a callback when the checkout place order fails.
 *
 * @param {Object}   container The container element inside the iframe document.
 * @param {Function} callback  The callback to execute when the checkout place order fails.
 */
export function onCheckoutPlaceOrderError( container: CheckoutContainer, callback: CheckoutEventCallback ) {
	if ( container.checkoutPlaceOrderError ) {
		callback();
	} else {
		container.addEventListener( 'checkout-place-order-error', callback );
	}
}

/**
 * Run a callback when the checkout place order fails in an unrecoverable state.
 *
 * @param {Object}   container The container element inside the iframe document.
 * @param {Function} callback  The callback to execute when the checkout place order fails in an unrecoverable state.
 */
export function onCheckoutPlaceOrderCriticalError( container: CheckoutContainer, callback: CheckoutEventCallback ) {
	if ( container.checkoutPlaceOrderCriticalError ) {
		callback();
	} else {
		container.addEventListener( 'checkout-place-order-critical-error', callback );
	}
}

/**
 * Run a callback when the checkout is complete.
 *
 * @param {Object}   container The container element inside the iframe document.
 * @param {Function} callback  The callback to execute when the checkout is complete.
 */
export function onCheckoutComplete( container: CheckoutContainer, callback: CheckoutEventCallback ) {
	if ( container.checkoutComplete ) {
		callback();
	} else {
		container.addEventListener( 'checkout-complete', callback );
	}
}

/**
 * Trigger a form submit.
 *
 * @param {HTMLFormElement} form The form element.
 *
 * @return {void}
 */
export function triggerFormSubmit( form: HTMLFormElement ): void {
	// form.submit does not trigger submit event listener, so we use requestSubmit.
	form.requestSubmit( form.querySelector< HTMLButtonElement >( 'button[type="submit"]' ) );
}

/**
 * Get checkout data from an element or its ID.
 *
 * @param {HTMLElement|string} element HTML element or its ID to get checkout data from.
 *
 * @return {Object} Checkout data.
 */
export function getCheckoutData( element: HTMLElement | string | null | undefined ): CheckoutData {
	const container = typeof element === 'string' ? document.getElementById( element ) : element;
	if ( ! container ) {
		console.warn( 'No container found for checkout data' ); // eslint-disable-line no-console
		return {};
	}

	let data: CheckoutData = {};
	// If the element is a form, get the form data.
	if ( container.tagName === 'FORM' ) {
		const formData = new FormData( container as HTMLFormElement );
		data = Object.fromEntries( formData ) as CheckoutData;
	}

	const json = container.dataset.checkout;
	if ( ! json ) {
		console.warn( 'No checkout data found' ); // eslint-disable-line no-console
		return data;
	}

	try {
		data = {
			...data,
			...JSON.parse( json ),
		};
	} catch ( error ) {
		console.warn( 'Error parsing checkout data' ); // eslint-disable-line no-console
	}

	// Overwrite the action type with the value from the URL.
	const url = new URL( container.ownerDocument.defaultView!.location.href );
	if ( url.searchParams.get( 'action_type' ) ) {
		data.action_type = url.searchParams.get( 'action_type' )!;
	}

	return data;
}

/**
 * Get formatted amount for price summary display.
 *
 * @param {number} amount   The amount to format.
 * @param {string} currency The currency to format the amount in.
 *
 * @return {string} The formatted amount.
 */
export function getFormattedAmount( amount: string, currency: string = 'USD' ): string {
	return parseFloat( amount ).toLocaleString( document.documentElement.lang, {
		style: 'currency',
		currency,
		currencyDisplay: 'narrowSymbol',
	} );
}

/**
 * Whether a place-order redirect keeps the shopper on the checkout page.
 *
 * Gateways that need the shopper for another step (a 3D Secure challenge, a
 * voucher, a wallet QR code) answer a successful place-order request with a
 * fragment on the current page, and their own script then shows that step in
 * place. Any other redirect leaves the checkout.
 *
 * @param {string} redirect   The `redirect` value from the place-order response.
 * @param {string} currentUrl The checkout page URL.
 *
 * @return {boolean} Whether the redirect only changes the fragment.
 */
export function isSameDocumentRedirect( redirect: unknown, currentUrl: string ): boolean {
	if ( ! redirect || typeof redirect !== 'string' ) {
		return false;
	}
	let target, current;
	try {
		target = new URL( redirect, currentUrl );
		current = new URL( currentUrl );
	} catch ( error ) {
		return false;
	}
	return target.hash.length > 1 && target.origin === current.origin && target.pathname === current.pathname && target.search === current.search;
}

const FRAME_PROCESSING_SCREEN_ATTRIBUTE = 'data-newspack-processing-screen';

/**
 * Show the processing screen inside the checkout document.
 *
 * Stripe.js draws its in-place steps (e.g. a 3D Secure challenge) in a layer
 * above everything else in the checkout document, so a processing screen
 * mounted here stays behind them without covering them. Reuses the screen
 * already in the document, if any, and replaces its message.
 *
 * @param {Document} doc       The checkout document.
 * @param {string}   className The spinner class name.
 * @param {Node}     content   The processing message node, moved into the screen.
 *
 * @return {HTMLElement|null} The screen, or null without a document.
 */
export function mountFrameProcessingScreen( doc: Document, className: string, content: Node ): HTMLElement | null {
	if ( ! doc?.body ) {
		return null;
	}
	let screen = doc.querySelector< HTMLElement >( `[${ FRAME_PROCESSING_SCREEN_ATTRIBUTE }]` );
	if ( ! screen ) {
		screen = doc.createElement( 'div' );
		screen.className = className;
		screen.setAttribute( FRAME_PROCESSING_SCREEN_ATTRIBUTE, '' );
		screen.appendChild( doc.createElement( 'span' ) );
		doc.body.appendChild( screen );
	}
	if ( content ) {
		[ ...screen.children ].filter( child => child.tagName !== 'SPAN' ).forEach( child => child.remove() );
		screen.appendChild( content );
	}
	return screen;
}

/**
 * Whether the checkout document is showing the processing screen.
 *
 * @param {Document} doc The checkout document.
 *
 * @return {boolean} Whether the screen is mounted.
 */
export function hasFrameProcessingScreen( doc: Document ): boolean {
	return !! doc?.querySelector( `[${ FRAME_PROCESSING_SCREEN_ATTRIBUTE }]` );
}

/**
 * Remove the processing screen from the checkout document.
 *
 * @param {Document} doc The checkout document.
 */
export function removeFrameProcessingScreen( doc: Document ): void {
	doc?.querySelector( `[${ FRAME_PROCESSING_SCREEN_ATTRIBUTE }]` )?.remove();
}

/**
 * Keep clicks on a disabled close button from reaching any close handler.
 *
 * Other scripts close the modal from their own listeners on the button (the
 * newspack-ui modal handler sets the modal's state directly), so the click is
 * stopped on its way down, before any of them run.
 *
 * @param {HTMLElement} root     The modal.
 * @param {string}      selector The close button selector.
 */
export function preventDisabledCloseClicks( root: HTMLElement, selector: string ): void {
	root.addEventListener(
		'click',
		ev => {
			if ( ( ev.target as Element | null )?.closest?.( selector )?.getAttribute( 'aria-disabled' ) === 'true' ) {
				ev.preventDefault();
				ev.stopPropagation();
			}
		},
		true
	);
}

/**
 * Disable or re-enable the modal close buttons.
 *
 * Uses `aria-disabled` rather than `disabled` so the button stays in the focus
 * order the modal's focus trap relies on.
 *
 * @param {NodeList|Array} buttons  The close buttons.
 * @param {boolean}        disabled Whether to disable them.
 */
export function setCloseButtonsDisabled( buttons: { forEach: ( callback: ( button: Element ) => void ) => void }, disabled: boolean ): void {
	buttons.forEach( button => {
		if ( disabled ) {
			button.setAttribute( 'aria-disabled', 'true' );
		} else {
			button.removeAttribute( 'aria-disabled' );
		}
	} );
}

/**
 * Run a callback once a modal that was just closed has finished transitioning out.
 * It runs straight away when nothing in the modal is transitioning. Looping
 * animations, such as a spinner's, are not waited for.
 *
 * @param {HTMLElement} el       The modal container, already closed.
 * @param {Function}    callback The callback.
 * @return {Function} Runs the callback now, if it hasn't run yet.
 */
export function afterModalExit( el: HTMLElement, callback: () => void ): () => void {
	let done = false;
	// eslint-disable-next-line prefer-const -- forward reference: `finish` reads `timer` and `timer` is set to setTimeout( finish ).
	let timer: ReturnType< typeof setTimeout > | undefined;
	const finish = () => {
		if ( ! done ) {
			done = true;
			clearTimeout( timer );
			callback();
		}
	};
	const getEndTime = ( animation: Animation ) => animation.effect?.getComputedTiming().endTime;
	const animations = ( typeof el.getAnimations === 'function' ? el.getAnimations( { subtree: true } ) : [] ).filter( animation =>
		Number.isFinite( getEndTime( animation ) )
	);
	if ( ! animations.length ) {
		finish();
		return finish;
	}
	timer = setTimeout( finish, Math.max( ...( animations.map( getEndTime ) as number[] ) ) + 100 );
	Promise.allSettled( animations.map( animation => animation.finished ) ).then( finish );
	return finish;
}

/**
 * Keep every field with a `data-helper-text` attribute described by that helper text.
 * WooCommerce's checkout validation sets a field's `aria-describedby` to its error alone
 * and removes it once the field is valid, which would drop the helper text.
 *
 * @param root Element holding the fields.
 */
export function keepHelperTextDescribed( root: HTMLElement ): void {
	const describe = ( field: Element ) => {
		const helperId = field.getAttribute( 'data-helper-text' );
		if ( ! helperId ) {
			return;
		}
		const ids = ( field.getAttribute( 'aria-describedby' ) || '' ).split( /\s+/ ).filter( Boolean );
		if ( ! ids.includes( helperId ) ) {
			field.setAttribute( 'aria-describedby', [ ...ids, helperId ].join( ' ' ) );
		}
	};
	root.querySelectorAll( '[data-helper-text]' ).forEach( describe );
	new MutationObserver( records => records.forEach( record => describe( record.target as Element ) ) ).observe( root, {
		subtree: true,
		attributes: true,
		attributeFilter: [ 'aria-describedby' ],
	} );
}

/**
 * Ids of the checkout errors a gift's recipient step shows: its fields' errors, and the
 * limit on how many gifts a giver can give, which no field fixes.
 */
export const GIFT_RECIPIENT_ERROR_IDS = [
	'newspack_gift_recipient_first_name',
	'newspack_gift_recipient_last_name',
	'wcsg_gift_recipients_email',
	'newspack_gift_note',
	'newspack_gift_send_date',
	'newspack_gift_limit',
];

/**
 * Pick the errors about some fields out of WooCommerce's checkout error notices.
 *
 * @param messages HTML of the error notices.
 * @param fieldIds Ids of the fields whose errors to keep.
 *
 * @return An error list holding only those fields' errors, or '' when there are none.
 */
export function getFieldErrors( messages: string, fieldIds: string[] ): string {
	if ( ! messages ) {
		return '';
	}
	// An inert document, so parsing the notices runs nothing in them.
	const wrapper = document.implementation.createHTMLDocument( '' ).createElement( 'div' );
	wrapper.innerHTML = messages;
	const items = [ ...wrapper.querySelectorAll( 'li[data-id]' ) ].filter( item => fieldIds.includes( item.getAttribute( 'data-id' ) || '' ) );
	if ( ! items.length ) {
		return '';
	}
	return '<ul class="woocommerce-error" role="alert">' + items.map( item => item.outerHTML ).join( '' ) + '</ul>';
}

const GIFT_MODE_STASH_KEY = 'newspack-modal-checkout-gift-mode';
const GIFT_MODE_STASH_TTL = 60 * 1000;
const STASHED_FIELD_NAME = /^(billing|shipping)_/;
const STASHED_FIELDS =
	'input[name]:not([type="hidden"], [type="password"], [type="checkbox"], [type="radio"], [type="file"], [type="submit"], [type="button"]), select[name], textarea[name]';

/**
 * Ask the server to turn the checkout's item into a gift, or back.
 *
 * @param ajaxUrl The admin-ajax URL.
 * @param nonce   The gift mode nonce.
 * @param gift    Whether the item becomes a gift.
 *
 * @return Whether the cart changed as asked.
 */
export function requestGiftMode( ajaxUrl: string, nonce: string, gift: boolean ): Promise< boolean > {
	const body = new URLSearchParams( {
		action: 'newspack_modal_checkout_gift_mode',
		_ajax_nonce: nonce,
		gift: gift ? '1' : '0',
	} );
	return fetch( ajaxUrl, { method: 'POST', credentials: 'same-origin', body } )
		.then( response => ( response.ok ? response.json() : null ) )
		.then( data => Boolean( data?.success ) )
		.catch( () => false );
}

/**
 * The checkout's URL after switching gift mode. It differs from the current one, so the
 * modal treats the reload as a new checkout screen and shows its loading state.
 *
 * @param href The checkout's current URL.
 * @param gift Whether the checkout becomes a gift.
 *
 * @return The URL to load.
 */
export function getGiftModeUrl( href: string, gift: boolean ): string {
	const url = new URL( href );
	url.searchParams.set( 'newspack_gift_mode', gift ? '1' : '0' );
	return url.toString();
}

/**
 * Keep what the reader typed in the billing and shipping fields across the reload that
 * switches gift mode. The recipient's details are left out: they shouldn't outlive the gift.
 *
 * @param root    The element holding the fields.
 * @param storage Where to keep them for the reload.
 */
export function stashCheckoutFields( root: HTMLElement, storage: Storage = window.sessionStorage ): void {
	const fields: Record< string, string > = {};
	root.querySelectorAll< HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement >( STASHED_FIELDS ).forEach( field => {
		if ( STASHED_FIELD_NAME.test( field.name ) ) {
			fields[ field.name ] = field.value;
		}
	} );
	try {
		storage.setItem( GIFT_MODE_STASH_KEY, JSON.stringify( { time: Date.now(), fields } ) );
	} catch ( e ) {
		// Without storage, the reload keeps only what the server prefills.
	}
}

/**
 * Put back the fields kept across a gift mode switch, and forget them.
 *
 * @param root    The element holding the fields.
 * @param storage Where they were kept.
 * @param now     The current time, in milliseconds.
 *
 * @return Whether the checkout just switched gift mode.
 */
export function restoreCheckoutFields( root: HTMLElement, storage: Storage = window.sessionStorage, now: number = Date.now() ): boolean {
	let stash: { time?: number; fields?: Record< string, string > } | null = null;
	try {
		stash = JSON.parse( storage.getItem( GIFT_MODE_STASH_KEY ) || 'null' );
		storage.removeItem( GIFT_MODE_STASH_KEY );
	} catch ( e ) {
		return false;
	}
	if ( ! stash?.fields || ! stash.time || now - stash.time > GIFT_MODE_STASH_TTL ) {
		return false;
	}
	const { fields } = stash;
	root.querySelectorAll< HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement >( STASHED_FIELDS ).forEach( field => {
		if (
			STASHED_FIELD_NAME.test( field.name ) &&
			Object.prototype.hasOwnProperty.call( fields, field.name ) &&
			field.value !== fields[ field.name ]
		) {
			field.value = fields[ field.name ];
			field.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
	} );
	return true;
}

/**
 * Hide the express checkout buttons, or show them again. A gift checkout hides them until
 * its recipient step has passed, since express checkout never sends the recipient's details.
 * A class rather than inline styles, so a gateway showing its buttons later can't undo it.
 *
 * @param body   The checkout's body element.
 * @param hidden Whether to hide them.
 */
export function setExpressCheckoutHidden( body: HTMLElement, hidden: boolean ): void {
	body.classList.toggle( 'newspack-gift-no-express', hidden );
}

export type GiftStep = 'recipient' | 'delivery' | 'billing';

/**
 * The gift step after this one: who it's for, then where it ships when the plan ships,
 * then the billing details.
 *
 * @param {string}  step        The step showing.
 * @param {boolean} hasDelivery Whether the gift has a delivery address step.
 *
 * @return {string} The next step.
 */
export function getNextGiftStep( step: GiftStep, hasDelivery: boolean ): GiftStep {
	if ( 'recipient' === step && hasDelivery ) {
		return 'delivery';
	}
	return 'billing';
}

/**
 * Match the gift fields to how the gift reaches its recipient: the date field shows,
 * and is sent, only for a gift sent on a date, and the email field says what the
 * address is for.
 *
 * @param {HTMLElement} root The gift fields.
 */
export function syncGiftDelivery( root: HTMLElement ): void {
	const choice = root.querySelector< HTMLInputElement >( 'input[name="newspack_gift_delivery"]:checked' );
	const delivery = choice ? choice.value : 'now';
	const dateField = root.querySelector< HTMLElement >( '#newspack_gift_send_date_field' );
	const dateInput = root.querySelector< HTMLInputElement >( '#newspack_gift_send_date' );
	if ( dateField && dateInput ) {
		dateField.hidden = 'date' !== delivery;
		dateInput.disabled = 'date' !== delivery;
	}
	const emailHelp = root.querySelector< HTMLElement >( '#wcsg_gift_recipients_email_help' );
	if ( emailHelp && emailHelp.dataset.self ) {
		if ( undefined === emailHelp.dataset.default ) {
			emailHelp.dataset.default = emailHelp.textContent || '';
		}
		emailHelp.textContent = 'self' === delivery ? emailHelp.dataset.self : emailHelp.dataset.default;
	}
}
