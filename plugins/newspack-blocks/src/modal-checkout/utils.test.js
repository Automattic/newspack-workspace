/**
 * Tests for modal-checkout utils.
 */

import {
	afterDeferredScripts,
	afterModalExit,
	getCheckoutData,
	getFieldErrors,
	GIFT_RECIPIENT_ERROR_IDS,
	getFirstField,
	getGiftModeUrl,
	getInitialFocus,
	getNextGiftStep,
	getPaymentFocus,
	hasFrameProcessingScreen,
	isPaymentChallengeShown,
	isSameDocumentRedirect,
	keepHelperTextDescribed,
	mountFrameProcessingScreen,
	placeOrderSummary,
	preventDisabledCloseClicks,
	removeFrameProcessingScreen,
	requestGiftMode,
	restoreCheckoutFields,
	restorePaymentFocus,
	setExpressCheckoutHidden,
	setReadableBackground,
	stashCheckoutFields,
	syncGiftDelivery,
} from './utils';

afterEach( () => {
	document.body.innerHTML = '';
} );

describe( 'afterDeferredScripts()', () => {
	let readyState;
	let navigationEntries;

	beforeEach( () => {
		readyState = 'complete';
		navigationEntries = [];
		Object.defineProperty( document, 'readyState', { configurable: true, get: () => readyState } );
		Object.defineProperty( window.performance, 'getEntriesByType', {
			configurable: true,
			value: type => ( type === 'navigation' ? navigationEntries : [] ),
		} );
	} );

	afterEach( () => {
		delete document.readyState;
		delete window.performance.getEntriesByType;
	} );

	// Images still loading keep readyState at `interactive` after DOMContentLoaded,
	// so a bundle arriving then must not wait for an event that will not repeat.
	// Missing navigation timing leaves nothing to consult, and the trigger
	// degrades to running immediately rather than to never running.
	it.each( [
		[ 'the document is complete', 'complete', [] ],
		[ 'DOMContentLoaded already fired and images keep the document interactive', 'interactive', [ { domContentLoadedEventStart: 850 } ] ],
		[ 'navigation timing is unavailable', 'interactive', [] ],
	] )( 'runs at once when %s', ( _, state, entries ) => {
		readyState = state;
		navigationEntries = entries;
		const callback = jest.fn();

		afterDeferredScripts( callback );
		expect( callback ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'waits for DOMContentLoaded, once, when parsing has ended but the event has not fired', () => {
		// The window an async bundle lands in when it beats the deferred scripts:
		// readyState is already `interactive`, DOMContentLoaded is still pending.
		readyState = 'interactive';
		navigationEntries = [ { domContentLoadedEventStart: 0 } ];
		const callback = jest.fn();

		afterDeferredScripts( callback );
		expect( callback ).not.toHaveBeenCalled();

		document.dispatchEvent( new Event( 'DOMContentLoaded' ) );
		document.dispatchEvent( new Event( 'DOMContentLoaded' ) );
		expect( callback ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'waits for DOMContentLoaded while the document is still loading, without consulting timing', () => {
		// `loading` alone says the event is ahead; the empty navigation timing
		// must not be read as permission to run.
		readyState = 'loading';
		navigationEntries = [];
		const callback = jest.fn();

		afterDeferredScripts( callback );
		expect( callback ).not.toHaveBeenCalled();

		document.dispatchEvent( new Event( 'DOMContentLoaded' ) );
		expect( callback ).toHaveBeenCalledTimes( 1 );
	} );
} );

/**
 * Build a checkout-button-style form: a `quantity` hidden input (as view.php
 * emits when a block's default seat count is above 1) plus a `data-checkout`
 * attribute carrying the server-computed checkout data.
 *
 * @param {Object} checkoutData Object to JSON-encode into data-checkout.
 * @return {HTMLFormElement} The form element.
 */
const formWithQuantityField = checkoutData => {
	document.body.innerHTML = `<form data-checkout='${ JSON.stringify(
		checkoutData
	) }'><input type="hidden" name="quantity" value="3"><button type="submit">Buy</button></form>`;
	return document.body.querySelector( 'form' );
};

describe( 'getCheckoutData()', () => {
	it( 'carries the quantity from a hidden form field when data-checkout omits it', () => {
		// Mirrors a product source: Checkout_Data::get_checkout_data() omits
		// `quantity` entirely for a bare product, so the only value with a seat
		// count to report is the DOM's own hidden `quantity` input.
		const form = formWithQuantityField( { product_id: '42', amount: '10' } );

		const data = getCheckoutData( form );

		expect( data.quantity ).toBe( '3' );
	} );

	it( 'lets data-checkout win when it does carry a quantity (cart/order sources)', () => {
		// Mirrors a cart or order source: Checkout_Data::get_checkout_data() sets
		// a real `quantity` there, and the merge order in getCheckoutData() must
		// keep letting that JSON value win over whatever the DOM field says —
		// this test exists to pin that merge order, not to change it.
		const form = formWithQuantityField( { product_id: '42', amount: '10', quantity: 5 } );

		const data = getCheckoutData( form );

		expect( data.quantity ).toBe( 5 );
	} );
} );

describe( 'focus in a checkout screen', () => {
	// jsdom lays nothing out, so an element counts as rendered unless it, or an ancestor, is hidden.
	beforeAll( () => {
		jest.spyOn( Element.prototype, 'getClientRects' ).mockImplementation( function () {
			return this.closest( '[hidden]' ) ? [] : [ {} ];
		} );
	} );

	afterAll( () => {
		jest.restoreAllMocks();
	} );

	it( 'lands on the first field, past links and buttons before it', () => {
		document.body.innerHTML = '<a href="#terms">Terms</a><button type="button">Edit</button><input type="hidden" /><input id="name" />';

		expect( getInitialFocus( document.body ).id ).toBe( 'name' );
	} );

	it( 'lands on the first action when there are no fields', () => {
		document.body.innerHTML = '<p>Thank you.</p><input type="submit" value="Go" id="go" /><button id="continue">Continue</button>';

		expect( getInitialFocus( document.body ).id ).toBe( 'go' );
	} );

	it( 'skips fields that are hidden, disabled or out of the tab order', () => {
		document.body.innerHTML =
			'<div hidden><input /></div><input disabled /><select tabindex="-1"></select><input readonly /><textarea id="note"></textarea>';

		expect( getInitialFocus( document.body ).id ).toBe( 'note' );
	} );

	it( 'finds nothing on a screen with nothing to reach', () => {
		document.body.innerHTML = '<p>Processing.</p>';

		expect( getInitialFocus( document.body ) ).toBeNull();
	} );

	it( 'finds no field to open a dialog on when it only has actions', () => {
		document.body.innerHTML = '<button id="continue">Continue</button><input type="submit" value="Go" />';

		expect( getFirstField( document.body ) ).toBeNull();
	} );
} );

describe( 'isPaymentChallengeShown()', () => {
	beforeAll( () => {
		jest.spyOn( Element.prototype, 'getClientRects' ).mockImplementation( function () {
			return this.closest( '[hidden]' ) ? [] : [ {} ];
		} );
	} );

	afterAll( () => {
		jest.restoreAllMocks();
	} );

	it( 'ignores card fields in the form', () => {
		document.body.innerHTML = '<form><iframe src="https://js.stripe.com/v3/elements-inner-card.html"></iframe></form>';

		expect( isPaymentChallengeShown( document ) ).toBe( false );
	} );

	it( 'ignores hidden frames fixed over the page', () => {
		document.body.innerHTML =
			'<div style="position: fixed; visibility: hidden"><iframe src="https://js.stripe.com/v3/controller.html"></iframe></div>';

		expect( isPaymentChallengeShown( document ) ).toBe( false );
	} );

	it( 'sees a 3D Secure challenge fixed over the page', () => {
		document.body.innerHTML = '<div style="position: fixed"><iframe src="https://js.stripe.com/v3/three-ds-2-challenge.html"></iframe></div>';

		expect( isPaymentChallengeShown( document ) ).toBe( true );
	} );
} );

describe( 'placeOrderSummary()', () => {
	const paymentBox = methods =>
		`<div id="payment" class="woocommerce-checkout-payment">${
			methods ? '<ul class="wc_payment_methods payment_methods methods"></ul>' : ''
		}<div class="form-row place-order"></div></div>`;
	const reviewTable = total =>
		`<table class="woocommerce-checkout-review-order-table"><tr><td class="order-total">${ total }</td></tr><tr><td><input type="radio" id="shipping_method_0_flat_rate1"></td></tr></table>`;
	const summaryBox = total => `<div class="order-review-wrapper">${ reviewTable( total ) }</div>`;
	const summaryTotal = () => document.querySelector( '.order-review-wrapper .order-total' )?.textContent;
	const replacePaymentBox = ( methods = true ) => {
		document.getElementById( 'payment' ).outerHTML = paymentBox( methods );
	};

	/**
	 * Refresh the checkout the way WooCommerce applies `update_order_review`
	 * fragments: the review table first, then the whole payment box.
	 */
	const refreshCheckout = ( { total, methods = true } ) => {
		document.querySelector( '.woocommerce-checkout-review-order-table' ).outerHTML = reviewTable( total );
		replacePaymentBox( methods );
	};

	describe( 'with the summary rendered before the payment box', () => {
		let summary;

		beforeEach( () => {
			document.body.innerHTML = `<div id="after_customer_details">${ summaryBox( '$20.00' ) }${ paymentBox( true ) }</div>`;
			summary = placeOrderSummary( document, null );
		} );

		it( 'puts the summary between the payment methods and the place order button', () => {
			expect( document.querySelector( '.payment_methods' ).nextElementSibling ).toBe( summary );
			expect( summary.nextElementSibling.classList.contains( 'place-order' ) ).toBe( true );
		} );

		it( 'keeps the summary, with current totals, when the payment box is replaced', () => {
			refreshCheckout( { total: '$18.00' } );
			placeOrderSummary( document, summary );

			expect( document.querySelector( '.payment_methods' ).nextElementSibling ).toBe( summary );
			expect( summaryTotal() ).toBe( '$18.00' );
		} );

		it( "brings a detached summary back with the update's review table when WooCommerce missed it", () => {
			replacePaymentBox();
			placeOrderSummary( document, summary, reviewTable( '$25.75' ) );

			expect( document.querySelector( '.payment_methods' ).nextElementSibling ).toBe( summary );
			expect( summaryTotal() ).toBe( '$25.75' );
		} );

		it.each( [
			[ 'a paid', true ],
			[ 'a free', false ],
		] )( 'leaves a summary already in place untouched on %s order, so focus inside it survives', ( label, methods ) => {
			if ( ! methods ) {
				refreshCheckout( { total: '$0.00', methods } );
				placeOrderSummary( document, summary );
			}
			const radio = document.getElementById( 'shipping_method_0_flat_rate1' );
			radio.focus();
			placeOrderSummary( document, summary, reviewTable( '$20.00' ) );

			expect( document.activeElement ).toBe( radio );
		} );

		it( 'keeps the summary above the place order button when the order needs no payment', () => {
			refreshCheckout( { total: '$0.00', methods: false } );
			placeOrderSummary( document, summary );

			expect( summary.nextElementSibling.id ).toBe( 'payment' );
			expect( summaryTotal() ).toBe( '$0.00' );
		} );
	} );

	it( "puts the summary above the place order button on a free order's first load in a block theme", () => {
		document.body.innerHTML = `<div id="after_customer_details">${ paymentBox( false ) }${ summaryBox( '$0.00' ) }</div>`;
		const summary = placeOrderSummary( document, null );

		expect( summary.nextElementSibling.id ).toBe( 'payment' );
	} );

	it.each( [
		[ 'with payment methods', true ],
		[ 'without payment methods', false ],
	] )( 'leaves a summary that holds the payment box where it is (%s)', ( label, methods ) => {
		document.body.innerHTML = `<div id="after_customer_details"><div class="order-review-wrapper"><div id="order_review">${ reviewTable(
			'$20.00'
		) }${ paymentBox( methods ) }</div></div></div>`;
		const wrapper = document.querySelector( '.order-review-wrapper' );

		expect( placeOrderSummary( document, null ) ).toBe( wrapper );
		expect( wrapper.parentElement.id ).toBe( 'after_customer_details' );
	} );
} );

describe( 'isSameDocumentRedirect()', () => {
	const checkoutUrl = 'https://example.test/checkout/?modal_checkout=1';

	// A gateway that needs the shopper (3D Secure, a voucher, a wallet QR code)
	// answers the place-order request with a fragment on the checkout page
	// itself, and its own script takes over in place.
	it.each( [
		[ 'a Stripe confirm hash', '#wc-stripe-confirm-pi:82:pi_123_secret_456:abc123' ],
		[ 'a Stripe setup-intent hash', '#wc-stripe-confirm-si:82:seti_123_secret_456:abc123' ],
		[ 'a Stripe voucher hash', '#wc-stripe-voucher-82:boleto:pi_123_secret_456:https%3A%2F%2Fexample.test' ],
		[ 'a WooPayments confirm hash', '#wcpay-confirm-pi:82:pi_123_secret_456:abc123' ],
		[ 'the full checkout URL with a fragment', `${ checkoutUrl }#confirm-pi-pi_123_secret_456:https%3A%2F%2Fexample.test` ],
	] )( 'is true for %s', ( _, redirect ) => {
		expect( isSameDocumentRedirect( redirect, checkoutUrl ) ).toBe( true );
	} );

	// Anything that leaves the checkout page is an ordinary redirect, not a gateway step.
	it.each( [
		[ 'the order-received page', 'https://example.test/checkout/order-received/80/?key=wc_order_abc&modal_checkout=1' ],
		[ 'an off-site authentication page', 'https://hooks.stripe.test/redirect/authenticate/src_123' ],
		[ 'the checkout page with a different query and a fragment', 'https://example.test/checkout/?modal_checkout=1&retry=1#step' ],
		[ 'another page on the same site with a fragment', 'https://example.test/other/?modal_checkout=1#step' ],
		[ 'the checkout path on another site with a fragment', 'https://elsewhere.test/checkout/?modal_checkout=1#step' ],
		[ 'the checkout page without a fragment', checkoutUrl ],
		[ 'an empty fragment', '#' ],
		[ 'an empty string', '' ],
		[ 'undefined', undefined ],
		[ 'a non-string value', { redirect: '#wc-stripe-confirm-pi:1:2:3' } ],
	] )( 'is false for %s', ( _, redirect ) => {
		expect( isSameDocumentRedirect( redirect, checkoutUrl ) ).toBe( false );
	} );
} );

describe( 'mountFrameProcessingScreen()', () => {
	let frameDocument;

	beforeEach( () => {
		frameDocument = document.implementation.createHTMLDocument( 'checkout' );
	} );

	it( 'mounts the processing screen in the checkout document with the live message', () => {
		const message = document.createElement( 'p' );
		message.textContent = 'Finalizing transaction...';

		const screen = mountFrameProcessingScreen( frameDocument, 'newspack-ui__spinner', message );

		expect( screen.ownerDocument ).toBe( frameDocument );
		expect( screen.parentNode ).toBe( frameDocument.body );
		expect( screen.classList.contains( 'newspack-ui__spinner' ) ).toBe( true );
		expect( screen.contains( message ) ).toBe( true );
		// The message keeps updating after the move, so later text shows here too.
		message.textContent = 'Verifying details...';
		expect( screen.textContent ).toBe( 'Verifying details...' );
	} );

	it( 'reuses one screen per document when mounted again', () => {
		const first = mountFrameProcessingScreen( frameDocument, 'newspack-ui__spinner', document.createElement( 'p' ) );
		const second = mountFrameProcessingScreen( frameDocument, 'newspack-ui__spinner', document.createElement( 'p' ) );

		expect( second ).toBe( first );
		expect( frameDocument.querySelectorAll( '.newspack-ui__spinner' ) ).toHaveLength( 1 );
		// A second mount replaces the message rather than stacking a duplicate under it.
		expect( first.querySelectorAll( 'p' ) ).toHaveLength( 1 );
	} );

	it( 'does nothing without a document to mount into', () => {
		expect( mountFrameProcessingScreen( null, 'newspack-ui__spinner', document.createElement( 'p' ) ) ).toBeNull();
	} );

	it( 'is removed by removeFrameProcessingScreen()', () => {
		mountFrameProcessingScreen( frameDocument, 'newspack-ui__spinner', document.createElement( 'p' ) );

		removeFrameProcessingScreen( frameDocument );

		expect( frameDocument.querySelector( '.newspack-ui__spinner' ) ).toBeNull();
		expect( () => removeFrameProcessingScreen( null ) ).not.toThrow();
	} );

	it( 'is reported by hasFrameProcessingScreen() while mounted', () => {
		expect( hasFrameProcessingScreen( frameDocument ) ).toBe( false );
		mountFrameProcessingScreen( frameDocument, 'newspack-ui__spinner', document.createElement( 'p' ) );
		expect( hasFrameProcessingScreen( frameDocument ) ).toBe( true );
		removeFrameProcessingScreen( frameDocument );
		expect( hasFrameProcessingScreen( frameDocument ) ).toBe( false );
		expect( hasFrameProcessingScreen( null ) ).toBe( false );
	} );
} );

describe( 'preventDisabledCloseClicks()', () => {
	// Other scripts (newspack-ui's shared modal handler) close the modal from their own
	// listener on the close button, so the guard must stop the click before it gets there.
	let modal, button, otherCloseHandler;

	beforeEach( () => {
		document.body.innerHTML = '<div id="modal"><header><button class="newspack-ui__modal__close">Close</button></header></div>';
		modal = document.getElementById( 'modal' );
		button = modal.querySelector( 'button' );
		otherCloseHandler = jest.fn();
		button.addEventListener( 'click', otherCloseHandler );
		preventDisabledCloseClicks( modal, '.newspack-ui__modal__close' );
	} );

	it( 'keeps a click on a disabled close button from reaching any close handler', () => {
		button.setAttribute( 'aria-disabled', 'true' );

		button.click();

		expect( otherCloseHandler ).not.toHaveBeenCalled();
	} );

	it( 'lets the click through once the close button is enabled again', () => {
		button.setAttribute( 'aria-disabled', 'true' );
		button.removeAttribute( 'aria-disabled' );

		button.click();

		expect( otherCloseHandler ).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'payment focus across a checkout refresh', () => {
	const renderPayment = ( { checked = 'stripe', coverFees = true } = {} ) => {
		document.body.innerHTML = `
			<input id="billing_email" type="email" />
			<div id="payment" class="woocommerce-checkout-payment">
				<ul>
					<li><input id="payment_method_stripe" type="radio" name="payment_method" value="stripe" ${ 'stripe' === checked ? 'checked' : '' } /></li>
					<li><input id="payment_method_ppcp" type="radio" name="payment_method" value="ppcp" ${ 'ppcp' === checked ? 'checked' : '' } /></li>
				</ul>
				${ coverFees ? '<input id="newspack-wc-pay-fees_stripe" type="checkbox" name="newspack-wc-pay-fees" />' : '' }
			</div>`;
	};

	const refresh = options => {
		document.activeElement?.blur();
		renderPayment( options );
	};

	it( 'notes nothing when focus is outside the payment section', () => {
		renderPayment();
		document.getElementById( 'billing_email' ).focus();

		expect( getPaymentFocus( document ) ).toBeNull();
	} );

	it( 'returns focus to the checked payment method after arrowing to it', () => {
		renderPayment();
		document.getElementById( 'payment_method_ppcp' ).focus();
		const focused = getPaymentFocus( document );
		expect( focused ).toEqual( { id: 'payment_method_ppcp', name: 'payment_method' } );

		refresh( { checked: 'ppcp' } );
		restorePaymentFocus( document, focused );

		expect( document.activeElement.id ).toBe( 'payment_method_ppcp' );
	} );

	it( 'returns focus to a toggled checkbox by its id', () => {
		renderPayment();
		document.getElementById( 'newspack-wc-pay-fees_stripe' ).focus();
		const focused = getPaymentFocus( document );
		expect( focused ).toEqual( { id: 'newspack-wc-pay-fees_stripe', name: '' } );

		refresh();
		restorePaymentFocus( document, focused );

		expect( document.activeElement.id ).toBe( 'newspack-wc-pay-fees_stripe' );
	} );

	it( 'falls back to the checked payment method when the control is gone', () => {
		renderPayment();
		document.getElementById( 'newspack-wc-pay-fees_stripe' ).focus();
		const focused = getPaymentFocus( document );

		refresh( { coverFees: false } );
		restorePaymentFocus( document, focused );

		expect( document.activeElement.id ).toBe( 'payment_method_stripe' );
	} );

	it( 'leaves focus alone when it has already moved off the body', () => {
		renderPayment();
		document.getElementById( 'newspack-wc-pay-fees_stripe' ).focus();
		const focused = getPaymentFocus( document );

		refresh();
		document.getElementById( 'billing_email' ).focus();

		expect( restorePaymentFocus( document, focused ) ).toBeNull();
		expect( document.activeElement.id ).toBe( 'billing_email' );
	} );
} );

describe( 'afterModalExit()', () => {
	/**
	 * A transition whose end the test decides.
	 *
	 * @param {number} endTime When it ends, in milliseconds.
	 * @return {Object} The transition, and a function that ends it.
	 */
	const createTransition = ( endTime = 400 ) => {
		let end;
		const finished = new Promise( resolve => {
			end = resolve;
		} );
		return { effect: { getComputedTiming: () => ( { endTime } ) }, finished, end };
	};

	const flushPromises = () => new Promise( resolve => setTimeout( resolve, 0 ) );

	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'runs straight away when nothing is transitioning', () => {
		const modal = document.createElement( 'div' );
		modal.getAnimations = () => [];
		const callback = jest.fn();

		afterModalExit( modal, callback );

		expect( callback ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'runs straight away without animation support', () => {
		const callback = jest.fn();

		afterModalExit( document.createElement( 'div' ), callback );

		expect( callback ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'waits for every transition to finish', async () => {
		const overlay = createTransition( 250 );
		const visibility = createTransition( 400 );
		const modal = document.createElement( 'div' );
		modal.getAnimations = () => [ overlay, visibility ];
		const callback = jest.fn();

		afterModalExit( modal, callback );
		overlay.end();
		await flushPromises();
		expect( callback ).not.toHaveBeenCalled();

		visibility.end();
		await flushPromises();
		expect( callback ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'does not wait for a looping animation', () => {
		const modal = document.createElement( 'div' );
		modal.getAnimations = () => [ createTransition( Infinity ) ];
		const callback = jest.fn();

		afterModalExit( modal, callback );

		expect( callback ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'runs once the transitions should have ended, even without hearing they did', () => {
		jest.useFakeTimers();
		const modal = document.createElement( 'div' );
		modal.getAnimations = () => [ createTransition( 400 ) ];
		const callback = jest.fn();

		afterModalExit( modal, callback );
		jest.advanceTimersByTime( 400 );
		expect( callback ).not.toHaveBeenCalled();

		jest.advanceTimersByTime( 100 );
		expect( callback ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'runs early when asked, and only once', async () => {
		const transition = createTransition( 400 );
		const modal = document.createElement( 'div' );
		modal.getAnimations = () => [ transition ];
		const callback = jest.fn();

		const finish = afterModalExit( modal, callback );
		finish();
		expect( callback ).toHaveBeenCalledTimes( 1 );

		transition.end();
		await flushPromises();
		finish();
		expect( callback ).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'setReadableBackground()', () => {
	// A stand-in 2D context that, like a real canvas, starts with a black fill,
	// ignores a fill it can't parse, and returns the pixel for whatever fill it
	// last accepted. The black start is what makes a missing transparent reset
	// show up as an opaque black background.
	const mockCanvas = pixels => {
		jest.spyOn( HTMLCanvasElement.prototype, 'getContext' ).mockImplementation( () => {
			let fill = '#000000';
			return {
				set fillStyle( value ) {
					if ( value in pixels ) {
						fill = value;
					}
				},
				get fillStyle() {
					return fill;
				},
				fillRect: () => {},
				getImageData: () => ( { data: pixels[ fill ] ?? [ 0, 0, 0, 255 ] } ),
			};
		} );
	};
	const mockBackground = value => jest.spyOn( window, 'getComputedStyle' ).mockReturnValue( { backgroundColor: value } );

	afterEach( () => {
		jest.restoreAllMocks();
	} );

	it( 'restates a color Stripe cannot parse as rgb()', () => {
		const element = document.createElement( 'div' );
		mockBackground( 'oklab(0.969 0 0)' );
		mockCanvas( { transparent: [ 0, 0, 0, 0 ], 'oklab(0.969 0 0)': [ 245, 245, 245, 255 ] } );
		setReadableBackground( element );
		expect( element.style.backgroundColor ).toBe( 'rgb(245, 245, 245)' );
	} );

	it( 'leaves the element alone when the canvas cannot parse the color either', () => {
		const element = document.createElement( 'div' );
		mockBackground( 'oklab(0.969 0 0)' );
		mockCanvas( { transparent: [ 0, 0, 0, 0 ] } );
		setReadableBackground( element );
		expect( element.style.backgroundColor ).toBe( '' );
	} );

	it( 'leaves an rgb() background alone', () => {
		const element = document.createElement( 'div' );
		mockBackground( 'rgb(255, 255, 255)' );
		mockCanvas( { transparent: [ 0, 0, 0, 0 ], 'rgb(255, 255, 255)': [ 0, 0, 0, 255 ] } );
		setReadableBackground( element );
		expect( element.style.backgroundColor ).toBe( '' );
	} );
} );

describe( 'keepHelperTextDescribed()', () => {
	const flush = () => new Promise( resolve => setTimeout( resolve, 0 ) );

	it( 'keeps the helper text after an error replaces it and after the error clears', async () => {
		document.body.innerHTML = `
			<p class="form-row">
				<input id="email" aria-describedby="email_help" data-helper-text="email_help" />
				<span id="email_help">We'll email them a link to their gift.</span>
			</p>
		`;
		const field = document.getElementById( 'email' );
		keepHelperTextDescribed( document.body );

		field.setAttribute( 'aria-describedby', 'email_description' );
		await flush();
		expect( field.getAttribute( 'aria-describedby' ) ).toBe( 'email_description email_help' );

		field.removeAttribute( 'aria-describedby' );
		await flush();
		expect( field.getAttribute( 'aria-describedby' ) ).toBe( 'email_help' );
	} );
} );

describe( 'getFieldErrors', () => {
	const messages =
		'\n<ul class="woocommerce-error" role="alert">' +
		'<li data-id="wcsg_gift_recipients_email">Enter someone else’s email address.</li>' +
		'<li data-id="billing_first_name"><strong>Billing First name</strong> is a required field.</li>' +
		'<li>A gift can’t be free.</li>' +
		'</ul>\n';

	it( 'keeps only the errors about the given fields', () => {
		const errors = getFieldErrors( messages, [ 'wcsg_gift_recipients_email', 'newspack_gift_recipient_first_name' ] );
		const list = document.createElement( 'div' );
		list.innerHTML = errors;
		const items = list.querySelectorAll( 'ul.woocommerce-error > li' );
		expect( items ).toHaveLength( 1 );
		expect( items[ 0 ].dataset.id ).toBe( 'wcsg_gift_recipients_email' );
		expect( items[ 0 ].textContent ).toBe( 'Enter someone else’s email address.' );
	} );

	it( 'keeps the gift limit with the recipient step’s errors', () => {
		const errors = getFieldErrors(
			'<ul class="woocommerce-error"><li data-id="newspack_gift_limit">You’ve given as many gifts as you can for now.</li>' +
				'<li data-id="billing_first_name">Billing First name is a required field.</li></ul>',
			GIFT_RECIPIENT_ERROR_IDS
		);
		const list = document.createElement( 'div' );
		list.innerHTML = errors;
		const items = list.querySelectorAll( 'li' );
		expect( items ).toHaveLength( 1 );
		expect( items[ 0 ].dataset.id ).toBe( 'newspack_gift_limit' );
	} );

	it( 'returns nothing when no error is about the given fields', () => {
		expect( getFieldErrors( messages, [ 'newspack_gift_note' ] ) ).toBe( '' );
	} );

	it( 'returns nothing for no messages or messages without a list', () => {
		expect( getFieldErrors( '', [ 'billing_first_name' ] ) ).toBe( '' );
		expect( getFieldErrors( undefined, [ 'billing_first_name' ] ) ).toBe( '' );
		expect( getFieldErrors( '<div class="woocommerce-error">Something went wrong.</div>', [ 'billing_first_name' ] ) ).toBe( '' );
	} );

	it( 'does not run anything in the messages while reading them', () => {
		window.fieldErrorsRan = false;
		getFieldErrors( '<ul><li data-id="x"><img src="x" onerror="window.fieldErrorsRan = true"></li></ul>', [ 'x' ] );
		expect( window.fieldErrorsRan ).toBe( false );
	} );
} );

describe( 'gift mode switch', () => {
	afterEach( () => {
		delete global.fetch;
		window.sessionStorage.clear();
		document.body.innerHTML = '';
	} );

	it( 'asks the server to switch, and reports whether it did', async () => {
		global.fetch = jest.fn( () => Promise.resolve( { ok: true, json: () => Promise.resolve( { success: true } ) } ) );
		await expect( requestGiftMode( '/wp-admin/admin-ajax.php', 'nonce', true ) ).resolves.toBe( true );
		const [ url, options ] = global.fetch.mock.calls[ 0 ];
		expect( url ).toBe( '/wp-admin/admin-ajax.php' );
		expect( options.method ).toBe( 'POST' );
		expect( Object.fromEntries( options.body ) ).toEqual( {
			action: 'newspack_modal_checkout_gift_mode',
			_ajax_nonce: 'nonce',
			gift: '1',
		} );

		await requestGiftMode( '/wp-admin/admin-ajax.php', 'nonce', false );
		expect( global.fetch.mock.calls[ 1 ][ 1 ].body.get( 'gift' ) ).toBe( '0' );
	} );

	it( 'reports no switch when the server refuses or fails', async () => {
		global.fetch = jest.fn( () => Promise.resolve( { ok: true, json: () => Promise.resolve( { success: false } ) } ) );
		await expect( requestGiftMode( '/ajax', 'nonce', true ) ).resolves.toBe( false );
		global.fetch = jest.fn( () => Promise.resolve( { ok: false } ) );
		await expect( requestGiftMode( '/ajax', 'nonce', true ) ).resolves.toBe( false );
		global.fetch = jest.fn( () => Promise.reject( new Error( 'offline' ) ) );
		await expect( requestGiftMode( '/ajax', 'nonce', true ) ).resolves.toBe( false );
	} );

	it( 'loads the checkout at a URL that differs from the current one', () => {
		const href = 'https://example.com/checkout/?modal_checkout=1';
		const gift = getGiftModeUrl( href, true );
		expect( gift ).toBe( 'https://example.com/checkout/?modal_checkout=1&newspack_gift_mode=1' );
		expect( getGiftModeUrl( gift, false ) ).toBe( 'https://example.com/checkout/?modal_checkout=1&newspack_gift_mode=0' );
	} );

	it( 'keeps typed billing and shipping fields across the reload, once', () => {
		document.body.innerHTML = `
			<div id="before">
				<input name="billing_first_name" value="Olivia" />
				<input name="shipping_city" value="Riverbend" />
				<input name="wcsg_gift_recipients_email" value="daniel.brooks@yourgroovydomain.com" />
				<textarea name="newspack_gift_note">Happy reading</textarea>
				<select name="billing_country"><option value="US">US</option><option value="GB" selected>GB</option></select>
				<input type="password" name="account_password" value="secret" />
				<input type="hidden" name="newspack_wcsg_is_gift" value="1" />
				<input type="checkbox" name="newspack_wcsg_is_gift" checked />
			</div>`;
		stashCheckoutFields( document.getElementById( 'before' ) );
		const stashed = window.sessionStorage.getItem( 'newspack-modal-checkout-gift-mode' );
		expect( stashed ).toContain( 'Riverbend' );
		[ 'secret', 'daniel.brooks', 'Happy reading' ].forEach( value => expect( stashed ).not.toContain( value ) );

		document.body.innerHTML = `
			<div id="after">
				<input name="billing_first_name" value="" />
				<select name="billing_country"><option value="US" selected>US</option><option value="GB">GB</option></select>
				<input name="newspack_gift_recipient_first_name" value="" />
			</div>`;
		const after = document.getElementById( 'after' );
		const onChange = jest.fn();
		after.addEventListener( 'change', onChange );

		expect( restoreCheckoutFields( after ) ).toBe( true );
		expect( after.querySelector( '[name="billing_first_name"]' ).value ).toBe( 'Olivia' );
		expect( after.querySelector( '[name="billing_country"]' ).value ).toBe( 'GB' );
		expect( after.querySelector( '[name="newspack_gift_recipient_first_name"]' ).value ).toBe( '' );
		expect( onChange ).toHaveBeenCalledTimes( 2 );
		expect( restoreCheckoutFields( after ) ).toBe( false );
	} );

	it( 'ignores fields kept too long ago', () => {
		document.body.innerHTML = '<div id="root"><input name="billing_first_name" value="Olivia" /></div>';
		const root = document.getElementById( 'root' );
		stashCheckoutFields( root );
		root.querySelector( 'input' ).value = '';
		expect( restoreCheckoutFields( root, window.sessionStorage, Date.now() + 61 * 1000 ) ).toBe( false );
		expect( root.querySelector( 'input' ).value ).toBe( '' );
	} );
} );

describe( 'setExpressCheckoutHidden', () => {
	it( 'hides the express buttons for a gift and shows them again after', () => {
		setExpressCheckoutHidden( document.body, true );
		expect( document.body.classList.contains( 'newspack-gift-no-express' ) ).toBe( true );
		setExpressCheckoutHidden( document.body, true );
		setExpressCheckoutHidden( document.body, false );
		expect( document.body.classList.contains( 'newspack-gift-no-express' ) ).toBe( false );
	} );
} );

describe( 'getNextGiftStep', () => {
	it( 'goes from the recipient to the delivery address only when the gift ships', () => {
		expect( getNextGiftStep( 'recipient', true ) ).toBe( 'delivery' );
		expect( getNextGiftStep( 'delivery', true ) ).toBe( 'billing' );
		expect( getNextGiftStep( 'recipient', false ) ).toBe( 'billing' );
	} );
} );

describe( 'syncGiftDelivery', () => {
	const render = () => {
		document.body.innerHTML = `
			<div id="root">
				<span id="wcsg_gift_recipients_email_help" data-self="We use this to set up their gift.">We’ll email them a link to their gift.</span>
				<input type="radio" name="newspack_gift_delivery" value="now" checked />
				<input type="radio" name="newspack_gift_delivery" value="date" />
				<input type="radio" name="newspack_gift_delivery" value="self" />
				<p id="newspack_gift_send_date_field" hidden><input type="date" id="newspack_gift_send_date" disabled /></p>
			</div>`;
		return document.getElementById( 'root' );
	};
	const choose = ( root, value ) => {
		root.querySelector( `input[value="${ value }"]` ).checked = true;
		syncGiftDelivery( root );
	};

	it( 'shows and sends the date only for a gift sent on a date', () => {
		const root = render();
		const field = root.querySelector( '#newspack_gift_send_date_field' );
		const input = root.querySelector( '#newspack_gift_send_date' );
		syncGiftDelivery( root );
		expect( field.hidden ).toBe( true );
		expect( input.disabled ).toBe( true );
		choose( root, 'date' );
		expect( field.hidden ).toBe( false );
		expect( input.disabled ).toBe( false );
		choose( root, 'self' );
		expect( field.hidden ).toBe( true );
		expect( input.disabled ).toBe( true );
	} );

	it( 'says what the email address is for', () => {
		const root = render();
		const help = root.querySelector( '#wcsg_gift_recipients_email_help' );
		choose( root, 'self' );
		expect( help.textContent ).toBe( 'We use this to set up their gift.' );
		choose( root, 'date' );
		expect( help.textContent ).toBe( 'We’ll email them a link to their gift.' );
	} );
} );
