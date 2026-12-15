/**
 * Style dependencies
 */
import './checkout.scss';

/**
 * Internal dependencies
 */
import { manageCheckoutAttempt, manageCheckoutSuccess, manageLoaded, managePagination, registerExpressCheckoutAttempt } from './analytics';
import {
	afterDeferredScripts,
	domReady,
	getFieldErrors,
	getFirstField,
	getGiftModeUrl,
	getNextGiftStep,
	getPaymentFocus,
	getTabbableElements,
	isPaymentChallengeShown,
	isSameDocumentRedirect,
	keepHelperTextDescribed,
	onCheckoutPlaceOrderProcessing,
	placeOrderSummary,
	requestGiftMode,
	restoreCheckoutFields,
	restorePaymentFocus,
	setExpressCheckoutHidden,
	setReadableBackground,
	stashCheckoutFields,
	syncGiftDelivery,
} from './utils';
import type { CheckoutContainer, GiftStep } from './utils';
import { initGroupSetup } from './group-setup';
import { initGiftLink } from './gift-link';

/**
 * Minimal jQuery typings for this checkout-page bootstrap script. No `@types/jquery`
 * package is installed in this workspace (jQuery is loaded as a WordPress-enqueued
 * global here, not an npm dependency), and this is the only file in the plugin that
 * uses it, so only the surface actually called below is typed, rather than adding a
 * project-wide dependency for one file.
 */
interface JQueryEventHandlerEntry {
	handler: ( ...args: unknown[] ) => void;
	selector?: string;
}

/**
 * A jQuery event handler. `A` is the extra parameters the event's trigger passes after the event.
 */
type JQueryEventHandler< A extends unknown[] > = ( this: HTMLElement, event: Event, ...args: A ) => void;

/**
 * The `wp_send_json_success()` / `wp_send_json_error()` response envelope.
 */
interface AjaxEnvelope< D > {
	success: boolean;
	data: D;
}

interface JQueryXHR {
	abort: () => void;
}

/**
 * `R` is the response shape the caller expects from the endpoint it requests.
 */
interface JQueryAjaxSettings< R = unknown > {
	url?: string;
	type?: string;
	method?: string;
	dataType?: string;
	data?: unknown;
	success?: ( response: R ) => void;
	error?: ( jqXHR: JQueryXHR, textStatus: string, errorThrown: string ) => void;
	complete?: () => void;
}

interface JQueryInstance< T extends Element = HTMLElement > {
	[ index: number ]: T;
	length: number;
	get: ( () => T[] ) & ( ( index: number ) => T | undefined );
	each: ( callback: ( this: T, index: number, element: T ) => void ) => this;
	first: () => JQueryInstance< T >;
	find: ( selector: string ) => JQueryInstance< HTMLElement >;
	children: ( selector?: string ) => JQueryInstance< HTMLElement >;
	closest: ( selector: string ) => JQueryInstance< HTMLElement >;
	prop: ( ( name: string ) => unknown ) & ( ( name: string, value: unknown ) => this );
	stop: ( clearQueue?: boolean, jumpToEnd?: boolean ) => this;
	filter: ( ( selector: string ) => JQueryInstance< T > ) & ( ( callback: ( index: number, element: T ) => boolean ) => JQueryInstance< T > );
	clone: () => JQueryInstance< T >;
	is: ( selector: string ) => boolean;
	has: ( selector: string | Element | JQueryInstance ) => JQueryInstance< T >;
	hasClass: ( className: string ) => boolean;
	addClass: ( className: string ) => this;
	removeClass: ( className: string ) => this;
	toggleClass: ( className: string, state?: boolean ) => this;
	attr: ( ( name: string ) => string | undefined ) &
		( ( name: string, value: string | number | boolean | null | ( ( index: number, attr: string ) => string | number | boolean ) ) => this ) &
		( ( attributes: Record< string, string | number | boolean | null > ) => this );
	removeAttr: ( name: string ) => this;
	val: ( () => string | number | string[] | undefined ) & ( ( value: string | number | string[] ) => this );
	text: ( () => string ) & ( ( value: string ) => this );
	html: ( () => string ) & ( ( value: string ) => this );
	append: ( content: string | JQueryInstance | Node | ( string | JQueryInstance | Node )[] ) => this;
	appendTo: ( target: string | JQueryInstance | Element ) => this;
	prepend: ( content: string | JQueryInstance | Element ) => this;
	after: ( content: string | JQueryInstance ) => this;
	remove: () => this;
	empty: () => this;
	hide: () => this;
	show: () => this;
	focus: () => this;
	change: ( handler: () => void ) => this;
	on: ( < A extends unknown[] = [] >( event: string, handler: JQueryEventHandler< A > ) => this ) &
		( < A extends unknown[] = [] >( event: string, selector: string, handler: JQueryEventHandler< A > ) => this );
	off: < A extends unknown[] = [] >( event: string, handler?: JQueryEventHandler< A > ) => this;
	trigger: ( event: string, extraParams?: unknown ) => this;
	triggerHandler: ( event: string, extraParams?: unknown ) => unknown;
	data: ( ( key: string ) => unknown ) & ( ( key: string, value: unknown ) => this );
	offset: () => { top: number; left: number } | undefined;
	serialize: () => string;
	serializeArray: () => { name: string; value: string }[];
	hasOwnProperty: ( key: string ) => boolean;
	/** jQuery UI "block" plugin (loaded by WooCommerce), used to unblock a cloned order-review table. */
	unblock: () => this;
	ready: ( handler: () => void ) => this;
}

interface JQueryStatic {
	( selector: string | Document | Element | JQueryInstance | null ): JQueryInstance;
	( selector: string, context: JQueryInstance | Element ): JQueryInstance;
	( nodes: Node[] ): JQueryInstance;
	_data: ( element: Element, key: string ) => Record< string, JQueryEventHandlerEntry[] > | undefined;
	ajax: < R = unknown >( settings: JQueryAjaxSettings< R > ) => JQueryXHR;
	parseHTML: ( data: string, context?: Document | null, keepScripts?: boolean ) => Node[];
}

declare const jQuery: JQueryStatic;

/**
 * Newspack's reCAPTCHA client, exposed by newspack-plugin's `src/other-scripts/recaptcha`
 * on `window.newspack_grecaptcha` (mirrors `NewspackGrecaptchaClient` in
 * newspack-plugin/src/reader-activation/globals.d.ts, not resolvable from this plugin's
 * tsconfig -- see the `newspackReaderActivation` note in src/types/index.d.ts).
 */
declare global {
	interface Window {
		newspack_grecaptcha?: {
			version?: string;
			render?: (
				forms?: HTMLElement[],
				onSuccess?: ( ( message?: string ) => void ) | null,
				onError?: ( ( message?: string ) => void ) | null
			) => void;
			destroy?: ( forms?: HTMLElement[] ) => void;
		};
		// newspack-ui's live-region announcer, exposed by newspack-plugin.
		newspackUI?: { announce?: ( message: string, assertive?: boolean ) => void };
		// WooCommerce's coupon-field helper, present when coupons are enabled.
		hide_non_applicable_coupons?: () => void;
		// Closes the checkout modal from the parent frame (defined by the outer modal script).
		newspackCloseModalCheckout: () => void;
	}
}

/**
 * PHP-injected modal checkout page configuration global (localized on the
 * checkout page itself, distinct from the outer modal's `newspackBlocksModal`).
 */
declare const newspackBlocksModalCheckout: {
	newspack_class_prefix: string;
	is_checkout_complete: boolean;
	is_error: boolean;
	divider_text: string;
	ajax_url: string;
	nyp_nonce: string;
	quantity_error: string;
	quantity_nonce: string;
	gift_mode_nonce: string;
	error_icon?: string;
	labels: {
		complete_button: string;
		critical_error: string;
		billing_details: string;
		shipping_details: string;
		gift_recipient: string;
		gift_for: string;
		gift_first_name_required: string;
		gift_last_name_required: string;
		gift_email_required: string;
		gift_email_invalid: string;
		gift_send_date_required: string;
		gift_delivery_address: string;
	};
};

/**
 * WooCommerce's checkout page configuration global.
 */
declare const wc_checkout_params: {
	apply_coupon_nonce: string;
	wc_ajax_url: string;
	checkout_url: string;
	i18n_checkout_error: string;
};

( ( $: JQueryStatic ) => {
	const getScrollBehavior = () => ( window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ? 'auto' : 'smooth' );

	domReady( () => {
		if ( ! $ ) {
			console.warn( 'jQuery is not available.' ); // eslint-disable-line no-console
			return;
		}

		// The container is assumed present: the script reads/writes it
		// unconditionally throughout, so it is treated as always found.
		const container = document.querySelector< CheckoutContainer >( '#newspack_modal_checkout_container' )!;

		// `#order_review` is the first opaque background Stripe finds around its card form.
		setReadableBackground( document.getElementById( 'order_review' ) );

		// The checkout scrolls inside this frame, under the modal's header, so the frame fades its top
		// edge to show that content continues beneath the header.
		if ( container ) {
			const updateScrollEdges = () => {
				container.classList.toggle( 'is-overflowing-start', document.scrollingElement!.scrollTop > 1 );
			};
			window.addEventListener( 'scroll', updateScrollEdges, { passive: true } );
			window.addEventListener( 'resize', updateScrollEdges );
			if ( window.ResizeObserver ) {
				new window.ResizeObserver( updateScrollEdges ).observe( container );
			}
			updateScrollEdges();
		}

		const CLASS_PREFIX = newspackBlocksModalCheckout.newspack_class_prefix;
		const ERROR_ICON = newspackBlocksModalCheckout.error_icon || '';
		const readyEvent = new CustomEvent( 'checkout-ready' );
		const completeEvent = new CustomEvent( 'checkout-complete' );
		const placeOrderStartEvent = new CustomEvent( 'checkout-place-order-start' );
		const placeOrderSuccessEvent = new CustomEvent( 'checkout-place-order-success' );
		const placeOrderGatewayActionEvent = new CustomEvent( 'checkout-place-order-gateway-action' );
		const placeOrderErrorEvent = new CustomEvent( 'checkout-place-order-error' );
		const placeOrderCriticalErrorEvent = new CustomEvent( 'checkout-place-order-critical-error' );

		function getEventHandlers( element: Element, event?: string ): JQueryEventHandlerEntry[] | Record< string, JQueryEventHandlerEntry[] > {
			const events = $._data( element, 'events' );
			if ( ! events ) {
				return [];
			}
			if ( ! event ) {
				return events;
			}
			return events[ event ] || [];
		}

		function clearNotices() {
			$( '.woocommerce-notices-wrapper' ).empty();
			$(
				`.woocommerce-NoticeGroup-checkout, .${ CLASS_PREFIX }__inline-error, .woocommerce-error, .woocommerce-message, .wc-block-components-notice-banner`
			).remove();
			$(
				'[aria-describedby="modal-checkout-coupon-result"], [aria-describedby="modal-checkout-nyp-result"], [aria-describedby="modal-checkout-quantity-result"]'
			).removeAttr( 'aria-invalid aria-describedby' );
			$(
				'form.modal_checkout_coupon h3, form.modal_checkout_coupon input[name="coupon_code"], form.modal_checkout_nyp h3, form.modal_checkout_nyp input[name="price"], form.modal_checkout_quantity h3, form.modal_checkout_quantity input[name="quantity"]'
			).removeClass( 'newspack-ui__field-error' );
		}

		/**
		 * Set the checkout as ready so the modal can resolve the loading state.
		 */
		function setReady( init_modal_opened = true ) {
			container.checkoutReady = true;
			container.dispatchEvent( readyEvent );
			if ( init_modal_opened ) {
				// Only fire this data event when the modal is being opened.
				manageLoaded();
			}
		}

		if ( newspackBlocksModalCheckout.is_checkout_complete ) {
			manageCheckoutSuccess();
			initGroupSetup();
			initGiftLink();

			/**
			 * Set the checkout as complete so the modal can resolve post checkout flows.
			 */
			if ( container ) {
				container.checkoutComplete = true;
				container.dispatchEvent( completeEvent );
			}
		} else {
			function init() {
				// If present, update the markup used for the WooPayments express checkout divider.
				$(
					'#wcpay-express-checkout-button-separator, #wc-stripe-payment-request-button-separator, #wc-stripe-express-checkout-button-separator'
				).after( '<div class="newspack-ui__word-divider">' + newspackBlocksModalCheckout.divider_text + '</div>' );

				let originalFormHandlers: JQueryEventHandlerEntry[] = [];

				const $form = $( 'form.checkout' );

				if ( ! $form.length ) {
					console.warn( 'Checkout form is not available' ); // eslint-disable-line no-console
					setReady();
					return;
				}

				const $coupon = $( 'form.modal_checkout_coupon' );
				const $nyp = $( 'form.modal_checkout_nyp' );
				const $quantity = $( 'form.modal_checkout_quantity' );
				const $checkout_continue = $( '#checkout_continue' );
				const $customer_details = $( '#customer_details' );
				const $after_customer_details = $( '#after_customer_details' );
				const $gift_options = $( '.newspack-wcsg--wrapper' );
				const $gift_recipient = $customer_details.children( '.newspack-wcsg--gift-mode' );
				const hasGiftSteps = Boolean( $gift_recipient.length && $( '#checkout_gift_continue' ).length );
				const $gift_delivery = $customer_details
					.children( '.woocommerce-shipping-fields' )
					.filter( ( i: number, element: HTMLElement ) => hasGiftSteps && !! element.querySelector( '.newspack-wcsg--delivery-heading' ) );
				const hasDeliveryStep = $gift_delivery.length > 0;
				const GIFT_RECIPIENT_FIELDS = [
					'newspack_gift_recipient_first_name',
					'newspack_gift_recipient_last_name',
					'wcsg_gift_recipients_email',
					'newspack_gift_note',
					'newspack_gift_send_date',
				];
				const GIFT_DELIVERY_FIELDS: string[] = $gift_delivery
					.find( '[name^="shipping_"]' )
					.get()
					.map( ( element: HTMLElement ) => element.getAttribute( 'name' ) || '' );
				let giftStep: GiftStep = 'recipient';

				/**
				 * Handle styling update for selected payment method.
				 */
				function handlePaymentMethodSelect() {
					const selected = $( 'input[name="payment_method"]:checked' ).val();
					$( '.wc_payment_method' ).removeClass( 'selected' );
					$( '.wc_payment_method.payment_method_' + selected ).addClass( 'selected' );
				}
				$( 'input[name="payment_method"]' ).change( handlePaymentMethodSelect );
				$( document ).on( 'payment_method_selected', handlePaymentMethodSelect );
				$( document ).on( 'updated_checkout', handlePaymentMethodSelect );
				handlePaymentMethodSelect();

				/**
				 * Changing a payment method or option can refresh the checkout, which replaces the
				 * payment section. Return focus to the same control so keyboard use can continue.
				 */
				const { ownerDocument } = $form.get( 0 )!;
				let paymentFocus: { id: string; name: string } | null = null;
				$( document.body ).on( 'update_checkout', function () {
					paymentFocus = getPaymentFocus( ownerDocument );
				} );
				$( document ).on( 'updated_checkout', function () {
					if ( ! paymentFocus ) {
						return;
					}
					const focused = paymentFocus;
					paymentFocus = null;
					restorePaymentFocus( ownerDocument, focused );
				} );

				/**
				 * Tell the modal when a payment challenge, like 3D Secure, shows or goes while
				 * an order is being placed, so its processing screen doesn't cover it.
				 */
				let challengeShown = false;
				let challengeFrame: number | null = null;
				const syncPaymentChallenge = () => {
					challengeFrame = null;
					const shown = isPaymentChallengeShown( document );
					if ( shown !== challengeShown ) {
						challengeShown = shown;
						container.dispatchEvent( new CustomEvent( 'checkout-payment-challenge', { detail: { shown } } ) );
					}
				};
				const challengeObserver = new MutationObserver( () => {
					if ( ! challengeFrame ) {
						challengeFrame = window.requestAnimationFrame( syncPaymentChallenge );
					}
				} );
				container.addEventListener( 'checkout-place-order-error', () => {
					challengeObserver.disconnect();
					challengeShown = false;
				} );

				/**
				 * Bubble up checkout place order event.
				 */
				let placedOrder = false;
				// Set while the gateway shows its own step in place after the order is placed (e.g. a 3D Secure challenge).
				let awaitingGatewayAction = false;
				$form.on( 'checkout_place_order', function () {
					if ( placedOrder ) {
						return;
					}
					placedOrder = true;
					awaitingGatewayAction = false;
					container.dispatchEvent( placeOrderStartEvent );
					challengeObserver.observe( document.body, {
						childList: true,
						subtree: true,
						attributes: true,
						attributeFilter: [ 'style', 'class' ],
					} );
				} );
				onCheckoutPlaceOrderProcessing( container, function () {
					if ( ! placedOrder ) {
						return;
					}
					// If the form stops processing before the `checkout_place_order_success` event is fired, dispatch an error event.
					if ( ! $form.is( '.processing' ) ) {
						placedOrder = false;
						container.dispatchEvent( placeOrderErrorEvent );
					}
				} );
				$form.on( 'checkout_place_order_success', function ( event, result?: { redirect?: string } ) {
					placedOrder = false;
					container.dispatchEvent( placeOrderSuccessEvent );
					if ( isSameDocumentRedirect( result?.redirect, window.location.href ) ) {
						awaitingGatewayAction = true;
						container.dispatchEvent( placeOrderGatewayActionEvent );
					}
				} );

				/**
				 * On the payment step, show checkout errors under the "Payment info" heading, so they sit
				 * next to the payment fields they are about.
				 *
				 * @param $notices The notice groups to place.
				 *
				 * @return Whether the notices were moved.
				 */
				function placeCheckoutNotices( $notices: JQueryInstance ): boolean {
					if ( ! $notices.length || ! $after_customer_details.length || ! $customer_details.is( ':hidden' ) ) {
						return false;
					}
					const $heading = $after_customer_details.children( 'h3' ).filter( ':visible' ).first();
					if ( $heading.length ) {
						$heading.after( $notices );
					} else {
						$after_customer_details.prepend( $notices );
					}
					// WooCommerce has already started scrolling to where the notice was.
					$( 'html, body' ).stop( true );
					return true;
				}

				/**
				 * Start each error in the notices with the error icon, as notices rendered on the server do.
				 *
				 * @param $notices The notice groups.
				 */
				function addErrorIcons( $notices: JQueryInstance ) {
					if ( ! ERROR_ICON ) {
						return;
					}
					$notices
						.find( '.woocommerce-error > li' )
						.filter( ( i: number, item: HTMLElement ) => ! $( item ).children( 'svg' ).length )
						.prepend( ERROR_ICON );
				}

				/**
				 * Place the notice groups WooCommerce prepends to the form, after a failed order or a
				 * failed checkout refresh.
				 */
				function placeFormNotices() {
					// A checkout refresh clears errors by their list, which leaves an emptied group behind.
					$after_customer_details
						.children( '.woocommerce-NoticeGroup' )
						.filter( ( i: number, group: HTMLElement ) => ! group.textContent!.trim() )
						.remove();
					const $notices = $form.children( '.woocommerce-NoticeGroup-checkout, .woocommerce-NoticeGroup-updateOrderReview' );
					if ( placeCheckoutNotices( $notices ) ) {
						const $refreshNotices = $notices.filter( '.woocommerce-NoticeGroup-updateOrderReview' );
						$refreshNotices.addClass( `${ CLASS_PREFIX }__notice ${ CLASS_PREFIX }__notice--error` );
						addErrorIcons( $refreshNotices );
					}
				}

				/**
				 * Place errors a gateway shows in the page's notices wrapper, such as Stripe's own card
				 * errors. Only the contents move: gateways look the wrapper up again for their next error.
				 */
				function placeWrapperNotices() {
					const $errors = $( '.woocommerce-notices-wrapper' ).first().children( '.woocommerce-error' );
					if ( ! $errors.length || ! $customer_details.is( ':hidden' ) ) {
						return;
					}
					const $group = $( '<div class="woocommerce-NoticeGroup woocommerce-NoticeGroup-checkout" data-wrapper-notice="new" />' );
					$after_customer_details.children( '.woocommerce-NoticeGroup-checkout' ).remove();
					if ( placeCheckoutNotices( $group ) ) {
						$group.append( $errors );
						addErrorIcons( $group );
						// Stripe can report an error from its own `updated_checkout` handler, before ours runs.
						setTimeout( () => $group.attr( 'data-wrapper-notice', 'placed' ) );
					}
				}

				/**
				 * Clear gateway errors on a checkout refresh. Gateways that still have one show it again.
				 */
				function clearWrapperNotices() {
					$after_customer_details.children( '[data-wrapper-notice="placed"]' ).remove();
				}

				$( document.body ).on( 'checkout_error', function () {
					placeWrapperNotices();
					placeFormNotices();
				} );

				$( document.body ).on( 'checkout_error', function ( event, errors?: string ) {
					// A gateway step that fails or is canceled reports its error here, after the order was placed.
					if ( ! placedOrder && ! awaitingGatewayAction ) {
						return;
					}
					placedOrder = false;
					awaitingGatewayAction = false;
					if ( errors && errors.indexOf( newspackBlocksModalCheckout.labels.critical_error ) >= 0 ) {
						container.dispatchEvent( placeOrderCriticalErrorEvent );
						return;
					}
					container.dispatchEvent( placeOrderErrorEvent );
					returnFocusToPlaceOrder();
				} );

				/**
				 * After a failed order, such as a declined payment, send focus to the place order button
				 * so the reader can retry, and announce the error. Errors tied to a checkout field keep
				 * WooCommerce's handling, which leads the reader to the field.
				 */
				function returnFocusToPlaceOrder() {
					const placeOrder = $form.find( '#place_order' ).get( 0 );
					if ( ! placeOrder ) {
						return;
					}
					const $notice = $form.find( '.woocommerce-NoticeGroup-checkout' ).first();
					if ( $notice.find( '[data-id]:not([data-id=""])' ).length ) {
						return;
					}
					const announce = window.newspackUI?.announce;
					if ( $notice.length && announce ) {
						$notice.find( '[role="alert"]' ).removeAttr( 'role' );
						announce( $notice.text().replace( /\s+/g, ' ' ).trim(), true );
					}
					placeOrder.focus( { preventScroll: true } );
				}
				$form.on( 'update_checkout', function () {
					if ( ! placedOrder ) {
						return;
					}
					placedOrder = false;
					container.dispatchEvent( placeOrderErrorEvent );
				} );

				/**
				 * Toggle "Payment info" title if there's no money transaction.
				 */
				$( document ).on( 'updated_checkout', function () {
					if ( $( '#payment .wc_payment_methods' ).length ) {
						$( '#after_customer_details > h3' ).show();
					} else {
						$( '#after_customer_details > h3' ).hide();
					}
				} );
				$( document ).on( 'updated_checkout', function () {
					clearWrapperNotices();
					placeFormNotices();
				} );

				/**
				 * Handle order review table appearance.
				 */
				let orderSummary: Element | null = null;
				$( document ).on( 'updated_checkout', function ( event, data?: { fragments?: Record< string, string > } ) {
					orderSummary = placeOrderSummary( document, orderSummary, data?.fragments?.[ '.woocommerce-checkout-review-order-table' ] );
					if ( ! orderSummary ) {
						return;
					}
					// WooCommerce Subscriptions runs this on body before this handler, when a replaced summary may still be detached.
					window.hide_non_applicable_coupons?.();

					const $wrapper = $( orderSummary );
					const $table = $wrapper.find( 'table' );

					// Toggle visibility according to table content.
					if ( $table.is( '.empty' ) ) {
						$wrapper.addClass( 'hidden' );
					} else {
						// WooCommerce blocks the order review table while updating.
						$table.unblock();
						$wrapper.removeClass( 'hidden' );
					}
				} );

				/**
				 * Serialize the checkout form for cart-recalculation AJAX requests.
				 */
				function getCheckoutPostData() {
					const $checkoutForm = $( 'form.checkout' );
					// Repeat-trial checks can only resolve once the checkout form includes a billing email.
					return $checkoutForm.length ? $checkoutForm.serialize() : '';
				}

				/**
				 * Get updated cart total to update the "Place Order" button.
				 */
				function getOrderReviewCartTotal() {
					return $( orderSummary ).find( 'tr.order-total:not(.recurring-total) .amount' ).first().text().replace( /\s+/g, ' ' ).trim();
				}
				let cartTotalRequest: JQueryXHR | false = false;
				function requestUpdatedCartTotal( cb: ( response?: string ) => void ) {
					if ( cartTotalRequest ) {
						cartTotalRequest.abort();
					}
					// The endpoint prints the formatted total as text.
					const request = $.ajax< string >( {
						url: newspackBlocksModalCheckout.ajax_url,
						method: 'POST',
						data: {
							action: 'get_cart_total',
							modal_checkout: 1,
							post_data: getCheckoutPostData(),
						},
						success: response => {
							if ( response && cartTotalRequest === request ) {
								cb( response );
							}
						},
						complete: () => {
							if ( cartTotalRequest === request ) {
								cartTotalRequest = false;
							}
						},
					} );
					cartTotalRequest = request;
				}

				/**
				 * Update Place Order button text.
				 */
				function syncPlaceOrderButton( cartTotal = getOrderReviewCartTotal() ) {
					// Update "Place Order" button to include current price.
					let processOrderText = newspackBlocksModalCheckout.labels.complete_button;
					if ( ! processOrderText ) {
						return;
					}
					if ( cartTotal && $( '#place_order' ).has( $( 'span.cart-price' ) ) ) {
						// Modify button text to include updated price.
						const tree = $( '<div>' + processOrderText + '</div>' );
						// Update the HTML in the .cart-price span with the new price, and return.
						tree.find( '.cart-price' ).html( cartTotal );
						processOrderText = tree.html();
					}
					$( '#place_order' ).html( processOrderText );
					$( '#place_order_clone' ).html( processOrderText );
					if ( ! cartTotal ) {
						requestUpdatedCartTotal( syncPlaceOrderButton );
					}
				}
				$( document ).on( 'updated_checkout', function () {
					syncPlaceOrderButton();
				} );

				/**
				 * Handle gift options.
				 */
				if ( $gift_options.length ) {
					const $gift_toggle = $gift_options.find( '.newspack-wcsg--gift-toggle input' );
					const $gift_email = $gift_options.find( '.newspack-wcsg--gift-email' );
					$gift_toggle.on( 'change', function () {
						if ( $gift_toggle.is( '[data-gift-mode]' ) ) {
							switchGiftMode( $gift_toggle.is( ':checked' ) );
							return;
						}
						if ( $gift_toggle.is( ':checked' ) ) {
							$gift_email.addClass( 'visible' );
						} else {
							$gift_email.removeClass( 'visible' );
						}
					} );

					/**
					 * Switch the checkout to gift mode, or back, and reload it so it renders as that mode.
					 *
					 * @param gift Whether the checkout becomes a gift.
					 */
					function switchGiftMode( gift: boolean ) {
						if ( ! blockForm( $form ) ) {
							$gift_toggle.prop( 'checked', ! gift );
							return;
						}
						const expressHidden = document.body.classList.contains( 'newspack-gift-no-express' );
						if ( gift ) {
							setExpressCheckoutHidden( document.body, true );
						}
						requestGiftMode( newspackBlocksModalCheckout.ajax_url, newspackBlocksModalCheckout.gift_mode_nonce, gift ).then( switched => {
							if ( switched ) {
								stashCheckoutFields( $customer_details[ 0 ] );
								window.location.replace( getGiftModeUrl( window.location.href, gift ) );
								return;
							}
							unblockForm( $form );
							$gift_toggle.prop( 'checked', ! gift );
							setExpressCheckoutHidden( document.body, expressHidden );
							handleFormError(
								`<div class="${ CLASS_PREFIX }__inline-error">${ ERROR_ICON }` + wc_checkout_params.i18n_checkout_error + '</div>',
								false
							);
						} );
					}
				}

				/**
				 * Fill the recipient's first name into the gift summary note.
				 */
				const $giftSummaryNote = $( '.newspack-wcsg--summary-note' );
				const $giftNameInput = $( '#newspack_gift_recipient_first_name' );
				if ( $giftSummaryNote.length && $giftNameInput.length ) {
					const syncGiftSummaryNote = () => {
						const firstName = String( $giftNameInput.val() || '' ).trim();
						const template = String( $giftSummaryNote.data( 'template' ) || '' );
						const unnamed = String( $giftSummaryNote.data( 'unnamed' ) || '' );
						$giftSummaryNote.text( firstName ? template.replace( '{name}', firstName ) : unnamed );
					};
					$giftNameInput.on( 'input', syncGiftSummaryNote );
					syncGiftSummaryNote();
				}

				keepHelperTextDescribed( document.body );

				const switchedGiftMode = $customer_details.length > 0 && restoreCheckoutFields( $customer_details[ 0 ] );

				// Express checkout never sends the recipient's details, so it waits until the recipient step has passed.
				if ( $gift_recipient.length ) {
					setExpressCheckoutHidden( document.body, true );
				}

				/**
				 * A gift checkout asks who the gift is for before the billing details.
				 */
				if ( hasGiftSteps ) {
					$( '#checkout_gift_continue, #checkout_edit_gift_actions' ).prop( 'hidden', false );
					syncGiftDelivery( $gift_recipient[ 0 ] );
					$gift_recipient.on( 'change', 'input[name="newspack_gift_delivery"]', () => syncGiftDelivery( $gift_recipient[ 0 ] ) );
					$form.on( 'click', '#checkout_edit_gift', function ( ev ) {
						ev.preventDefault();
						showGiftStep( 'recipient' );
					} );
				}

				/**
				 * Initialize the 2-step checkout form.
				 */
				if ( $checkout_continue.length ) {
					setEditingDetails( true );
					if ( ! $gift_options.length ) {
						// Perform initial validation so it can skip 1st step if possible.
						// `setReady` ignores its argument's type; validateForm calls the
						// callback with the parsed result, which setReady reads as truthy.
						validateForm( true, setReady as ( result?: unknown ) => void );
					} else {
						setReady();
					}
				} else {
					setReady();
				}

				// A gift checkout opens on its checkbox, where there is one, and stays on it after the switch.
				if ( switchedGiftMode || ( hasGiftSteps && $( '#newspack_wcsg_is_gift' ).length ) ) {
					$( '#newspack_wcsg_is_gift' ).trigger( 'focus' );
				}

				/**
				 * Handle form errors while editing billing/shipping fields.
				 *
				 * @param error_message
				 * @param validate      Whether to check the fields too. A failed gift mode switch
				 *                      leaves them untouched, so marking them would be noise.
				 */
				function handleFormError( error_message: string, validate = true ) {
					if ( validate ) {
						getStepFields().trigger( 'validate' ).trigger( 'blur' );
					}

					let $fieldToFocus: JQueryInstance | false = false;

					const genericErrors: JQueryInstance[] = [];

					/**
					 * If a field is found, append the error to it. Otherwise, add it to the
					 * generic errors array.
					 *
					 * @param $error
					 */
					const handleErrorItem = ( $error: JQueryInstance ) => {
						// Add errors to known fields.
						const $field = $( '#' + $error.data( 'id' ) + '_field' );
						if ( $field?.length ) {
							if ( ! $fieldToFocus ) {
								$fieldToFocus = $field;
							}
							const $existingError = $field.find( '.woocommerce-error' );
							if ( $existingError.length ) {
								$existingError.remove();
							}
							$field.addClass( 'woocommerce-invalid' ).removeClass( 'woocommerce-valid' );
							$field.append(
								$( '<span />' )
									.addClass( `${ CLASS_PREFIX }__inline-error` )
									.append( ERROR_ICON )
									.append( document.createTextNode( $error.text() ) )
							);
							$error.remove();
						} else {
							if ( ! $error.is( 'li' ) ) {
								$error = $( '<li />' ).append( $error );
							}
							genericErrors.push( $error );
						}
					};

					clearNotices();

					if ( error_message.trimStart().indexOf( '<' ) !== 0 ) {
						// If error_message is not an HTML string, wrap it in a <li />.
						handleErrorItem( $( '<li />' ).append( error_message ) );
					} else if ( ! error_message.includes( '<li' ) ) {
						// If not a list, handle as a single error.
						handleErrorItem( $( error_message ) );
					} else {
						// Handle multiple errors.
						const $errors = $( error_message );
						$errors.find( 'li' ).each( function () {
							handleErrorItem( $( this ) );
						} );
					}

					// Handle generic errors.
					if ( genericErrors.length ) {
						$fieldToFocus = false; // Don't focus a field if validation returned generic errors.
						const $notices = $( '<div class="woocommerce-NoticeGroup woocommerce-NoticeGroup-checkout"/>' ).append(
							$( '<ul class="woocommerce-error" role="alert" />' ).append( genericErrors )
						);
						$form.prepend( $notices );
						placeCheckoutNotices( $notices );
						$notices.get( 0 )!.scrollIntoView( { behavior: getScrollBehavior() } );
					}

					const focusTarget = $fieldToFocus as JQueryInstance | false;
					if ( focusTarget && focusTarget.length ) {
						window.scroll( { top: focusTarget.offset()!.top - 100, left: 0, behavior: getScrollBehavior() } );
						focusTarget.find( 'input.input-text, select, input:checkbox' ).trigger( 'focus' );
					}

					unblockForm( $form );

					$( document.body ).trigger( 'update_checkout' );
					$( document.body ).trigger( 'checkout_error', [ error_message ] );
				}

				/**
				 * Mark a field invalid and point it at its result message, or clear both.
				 *
				 * @param {jQuery}  $input    The field.
				 * @param {string}  resultId  The id of the field's result message.
				 * @param {boolean} isInvalid Whether the field holds an error.
				 */
				function setFieldInvalid( $input: JQueryInstance, resultId: string, isInvalid: boolean ) {
					if ( isInvalid ) {
						$input.attr( { 'aria-invalid': 'true', 'aria-describedby': resultId } );
					} else {
						$input.removeAttr( 'aria-invalid aria-describedby' );
					}
				}

				/**
				 * Handle coupon form submit.
				 *
				 * @param {Event} ev
				 */
				function handleCouponSubmit( ev: Event ) {
					ev.preventDefault();
					const blocked = blockForm( $coupon );
					if ( ! blocked ) {
						return false;
					}
					const data = {
						security: wc_checkout_params.apply_coupon_nonce,
						coupon_code: $coupon.find( 'input[name="coupon_code"]' ).val(),
					};
					// Ajax request.
					$.ajax< string >( {
						type: 'POST',
						url: wc_checkout_params.wc_ajax_url.toString().replace( '%%endpoint%%', 'apply_coupon' ),
						data,
						dataType: 'html',
						success: code => {
							clearNotices();
							$coupon.find( '.result' ).remove();
							if ( code ) {
								const isError = code.includes( 'error' );
								// Show only the notice's text.
								const noticeText = $( $.parseHTML( code, document.implementation.createHTMLDocument( '' ) ) ).text();
								$coupon.append(
									$( '<p />' )
										.attr( 'id', 'modal-checkout-coupon-result' )
										.addClass( `result ${ CLASS_PREFIX }__helper-text` )
										.toggleClass( `${ CLASS_PREFIX }__inline-error`, isError )
										.append( isError ? ERROR_ICON : '' )
										.append( document.createTextNode( noticeText ) )
								);
								if ( isError ) {
									$coupon.find( 'input[name="coupon_code"]' ).focus();
									$coupon.find( 'h3, input[name="coupon_code"]' ).addClass( 'newspack-ui__field-error' );
								} else {
									$coupon.find( 'input[name="coupon_code"]' ).focus();
									$coupon.find( 'h3, input[name="coupon_code"]' ).removeClass( 'newspack-ui__field-error' );
								}
								setFieldInvalid( $coupon.find( 'input[name="coupon_code"]' ), 'modal-checkout-coupon-result', isError );
								$( document.body ).trigger( 'applied_coupon_in_checkout', [ data.coupon_code ] );
								$( document.body ).trigger( 'update_checkout', { update_shipping_method: false } );
							}
						},
						complete: () => {
							unblockForm( $coupon );
						},
					} );
				}
				if ( $coupon.length ) {
					$coupon.on( 'submit', handleCouponSubmit );
					$( document.body ).on( 'removed_coupon_in_checkout', () => {
						clearNotices();
						$coupon.find( '.result' ).remove();
						setFieldInvalid( $coupon.find( 'input[name="coupon_code"]' ), 'modal-checkout-coupon-result', false );
						$coupon.find( 'input[name="coupon_code"]' ).val( '' ).focus();
					} );
				}

				/**
				 * Handle name your price submission.
				 *
				 * @param {Event} ev
				 */
				function handleNYPFormSubmit( ev: Event ) {
					ev.preventDefault();
					const blocked = blockForm( $nyp );
					if ( ! blocked ) {
						return false;
					}
					const input = $nyp.find( 'input[name="price"]' );
					input.prop( 'readOnly', true );
					const data = {
						_ajax_nonce: newspackBlocksModalCheckout.nyp_nonce,
						action: 'process_name_your_price_request',
						price: $nyp.find( 'input[name="price"]' ).val(),
						product_id: $nyp.find( 'input[name="product_id"]' ).val(),
						newspack_checkout_name_your_price: $nyp.find( 'input[name="newspack_checkout_name_your_price"]' ).val(),
					};
					$.ajax< AjaxEnvelope< { message?: string } > >( {
						type: 'POST',
						url: newspackBlocksModalCheckout.ajax_url,
						data,
						success: response => {
							const success = Boolean( response?.success );
							clearNotices();
							$nyp.find( '.result' ).remove();
							$nyp.append(
								`<p id="modal-checkout-nyp-result" class="result ${ CLASS_PREFIX }__helper-text ${
									! success ? CLASS_PREFIX + '__inline-error' : ''
								}">` +
									( success ? '' : ERROR_ICON ) +
									( response?.data?.message || newspackBlocksModalCheckout.quantity_error ) +
									'</p>'
							);
							if ( success ) {
								$nyp.find( 'h3, input[name="price"]' ).removeClass( 'newspack-ui__field-error' );
							} else {
								$nyp.find( 'input[name="price"]' ).focus();
								$nyp.find( 'h3, input[name="price"]' ).addClass( 'newspack-ui__field-error' );
							}
							setFieldInvalid( $nyp.find( 'input[name="price"]' ), 'modal-checkout-nyp-result', ! success );
							$( document.body ).trigger( 'update_checkout', { update_shipping_method: false } );
						},
						complete: () => {
							unblockForm( $nyp );
							input.prop( 'readOnly', false );
							input.focus();
						},
					} );
				}
				if ( $nyp.length ) {
					$nyp.on( 'submit', handleNYPFormSubmit );
				}

				/**
				 * Replace the quantity form's result line, and mark the field when the
				 * server refused the change.
				 *
				 * @param {boolean} success
				 * @param {string}  message
				 */
				function showQuantityResult( success: boolean, message: string ) {
					$quantity.find( '.result' ).remove();
					$quantity.append(
						`<p id="modal-checkout-quantity-result" class="result ${ CLASS_PREFIX }__helper-text ${
							! success ? CLASS_PREFIX + '__inline-error' : ''
						}">` +
							( success ? '' : ERROR_ICON ) +
							message +
							'</p>'
					);
					$quantity.find( 'h3, input[name="quantity"]' ).toggleClass( 'newspack-ui__field-error', ! success );
					setFieldInvalid( $quantity.find( 'input[name="quantity"]' ), 'modal-checkout-quantity-result', ! success );
				}

				/**
				 * Handle quantity form submission.
				 *
				 * On success the order review is refreshed to show the new total, and the
				 * `#modal-checkout-product-details` data carrier is rewritten from the
				 * response — `update_checkout` only replaces the review-order table and
				 * payment box, and the carrier sits outside both.
				 *
				 * On failure the server has already put the original line item back, so
				 * the review still matches the cart and must be left alone.
				 *
				 * @param {Event} ev
				 */
				function handleQuantityFormSubmit( ev: Event ) {
					ev.preventDefault();
					const blocked = blockForm( $quantity );
					if ( ! blocked ) {
						return false;
					}
					const input = $quantity.find( 'input[name="quantity"]' );
					input.prop( 'readOnly', true );
					const data = {
						_ajax_nonce: newspackBlocksModalCheckout.quantity_nonce,
						action: 'process_quantity_request',
						quantity: input.val(),
						product_id: $quantity.find( 'input[name="product_id"]' ).val(),
					};
					$.ajax< AjaxEnvelope< { message?: string; checkout_data?: Record< string, unknown > & { quantity?: number } } > | '0' >( {
						type: 'POST',
						url: newspackBlocksModalCheckout.ajax_url,
						data,
						success: response => {
							// A malformed request returns a bare `'0'`, so there is no envelope
							// to read and nothing the reader could act on.
							if ( ! response || typeof response !== 'object' || typeof response.success === 'undefined' ) {
								showQuantityResult( false, newspackBlocksModalCheckout.quantity_error );
								return;
							}
							const { success, data: res } = response;
							clearNotices();
							showQuantityResult( success, res?.message || newspackBlocksModalCheckout.quantity_error );
							if ( success ) {
								if ( res.checkout_data ) {
									$( '#modal-checkout-product-details' ).attr( 'data-checkout', JSON.stringify( res.checkout_data ) );
									// The server may accept a quantity other than the one asked
									// for — a product sold in bounds clamps to them. Show the
									// count the reader is about to pay for, not the one they typed.
									if ( res.checkout_data.quantity ) {
										input.val( res.checkout_data.quantity );
									}
								}
								$( document.body ).trigger( 'update_checkout', { update_shipping_method: false } );
							} else {
								input.focus();
							}
						},
						// An expired nonce dies with a 403, which never reaches success:.
						error: () => showQuantityResult( false, newspackBlocksModalCheckout.quantity_error ),
						complete: () => {
							unblockForm( $quantity );
							input.prop( 'readOnly', false );
							input.focus();
						},
					} );
				}
				if ( $quantity.length ) {
					$quantity.on( 'submit', handleQuantityFormSubmit );
				}

				/**
				 * Handle form 1st step submission.
				 *
				 * @param {Event} ev
				 */
				function handleFormSubmit( ev: Event ) {
					ev.preventDefault();
					ev.stopImmediatePropagation();
					if ( $form.is( '.modal-processing' ) ) {
						return;
					}
					if ( hasGiftSteps && 'recipient' === giftStep ) {
						const recipientErrors = getGiftRecipientErrors();
						if ( recipientErrors ) {
							handleFormError( recipientErrors );
						} else {
							validateForm();
						}
						return;
					}
					validateForm();
					managePagination( 'continue' ); // TODOGA4: this is firing whether or not the form validates.
				}

				/**
				 * The root of a gift step that shows only its own fields: who the gift is for, or
				 * where it ships. The billing step shows the rest.
				 *
				 * @param step The step.
				 * @return The step's root, if it has one of its own.
				 */
				function getGiftStepRoot( step: GiftStep ): HTMLElement | undefined {
					if ( 'recipient' === step ) {
						return $gift_recipient[ 0 ];
					}
					return 'delivery' === step ? $gift_delivery[ 0 ] : undefined;
				}

				/**
				 * Show one step of the gift details: who the gift is for, where it ships, or the
				 * billing details.
				 *
				 * @param step The step to show.
				 */
				function showGiftStep( step: GiftStep ) {
					giftStep = step;
					clearNotices();
					setExpressCheckoutHidden( document.body, 'billing' !== step );
					$customer_details.attr( 'data-gift-step', step );
					const root: HTMLElement = getGiftStepRoot( step ) || $customer_details[ 0 ];
					// Both steps start with "First name", so the step's heading is what tells a screen reader it changed.
					const heading = [ ...root.querySelectorAll< HTMLElement >( 'h3' ) ].find( element => element.getClientRects().length > 0 );
					heading?.setAttribute( 'tabindex', '-1' );
					( heading || getFirstField( root ) )?.focus( { preventScroll: true } );
					window.scroll( { top: 0, left: 0, behavior: getScrollBehavior() } );
				}

				/**
				 * The checkout fields to check for errors. With gift steps, the step that isn't
				 * showing is left out, so its fields aren't marked and announced as invalid.
				 *
				 * @return The fields.
				 */
				function getStepFields(): JQueryInstance {
					const $fields = $form.find( '.input-text, select, input:checkbox' );
					if ( ! hasGiftSteps ) {
						return $fields;
					}
					const shown = getGiftStepRoot( giftStep );
					const hiddenRoots: HTMLElement[] = shown
						? $customer_details
								.children()
								.get()
								.filter( ( element: HTMLElement ) => element !== shown )
						: [ $gift_recipient[ 0 ], $gift_delivery[ 0 ] ].filter( ( element ): element is HTMLElement => !! element );
					const hidden = hiddenRoots.flatMap( root => [
						...root.querySelectorAll< HTMLElement >( '.input-text, select, input[type="checkbox"]' ),
					] );
					return $fields.filter( ( i, element ) => ! hidden.includes( element ) );
				}

				/**
				 * Check the recipient fields before asking the server, so a missing or malformed
				 * value shows its error without a round trip.
				 *
				 * @return An error list for the recipient fields, or '' when they look valid.
				 */
				function getGiftRecipientErrors(): string {
					const { labels } = newspackBlocksModalCheckout;
					const errors: [ string, string ][] = [];
					const isEmpty = ( id: string ) => ! String( $( '#' + id ).val() || '' ).trim();
					if ( isEmpty( 'newspack_gift_recipient_first_name' ) ) {
						errors.push( [ 'newspack_gift_recipient_first_name', labels.gift_first_name_required ] );
					}
					if ( isEmpty( 'newspack_gift_recipient_last_name' ) ) {
						errors.push( [ 'newspack_gift_recipient_last_name', labels.gift_last_name_required ] );
					}
					const email = document.getElementById( 'wcsg_gift_recipients_email' ) as HTMLInputElement | null;
					if ( isEmpty( 'wcsg_gift_recipients_email' ) ) {
						errors.push( [ 'wcsg_gift_recipients_email', labels.gift_email_required ] );
					} else if ( email?.validity.typeMismatch ) {
						errors.push( [ 'wcsg_gift_recipients_email', labels.gift_email_invalid ] );
					}
					if (
						'date' === $gift_recipient.find( 'input[name="newspack_gift_delivery"]:checked' ).val() &&
						isEmpty( 'newspack_gift_send_date' )
					) {
						errors.push( [ 'newspack_gift_send_date', labels.gift_send_date_required ] );
					}
					if ( ! errors.length ) {
						return '';
					}
					const $list = $( '<ul class="woocommerce-error" role="alert" />' );
					errors.forEach( ( [ id, message ] ) => $list.append( $( '<li />' ).attr( 'data-id', id ).text( message ) ) );
					return String( $list.prop( 'outerHTML' ) );
				}

				/**
				 * Set the checkout state as editing billing/shipping fields or not.
				 *
				 * @param {boolean} isEditingDetails
				 */
				function setEditingDetails( isEditingDetails: boolean ) {
					const newspack_grecaptcha: NonNullable< Window[ 'newspack_grecaptcha' ] > = window.newspack_grecaptcha || {};
					clearNotices();
					// Clear checkout details.
					$( '#checkout_details' ).remove();
					if ( isEditingDetails ) {
						$form.attr( 'data-skip-recaptcha', '1' );
						$form.append( '<input name="is_validation_only" type="hidden" value="1" />' );
						// Destroy reCAPTCHA inputs so we don't trigger validation between checkout steps.
						if ( 'v3' === newspack_grecaptcha?.version ) {
							newspack_grecaptcha.destroy!( $form.get() );
						}
						if ( $coupon.length ) {
							$coupon.hide();
						}
						if ( $nyp.length ) {
							$nyp.hide();
						}
						if ( $quantity.length ) {
							$quantity.hide();
						}
						$customer_details.show();
						$after_customer_details.hide();
						if ( hasGiftSteps ) {
							showGiftStep( giftStep );
						} else {
							$customer_details.find( 'input' ).first().focus();
						}
						// Remove default form event handlers.
						originalFormHandlers = ( getEventHandlers( $form[ 0 ], 'submit' ) as JQueryEventHandlerEntry[] ).slice( 0 );
						originalFormHandlers.forEach( handler => {
							$form.off( 'submit', handler.handler );
						} );
						$form.on( 'submit', handleFormSubmit );
					} else {
						$form.removeAttr( 'data-skip-recaptcha' );
						const $validationOnlyField = $form.find( '[name="is_validation_only"]' );
						if ( $validationOnlyField.length ) {
							$validationOnlyField.remove();
						}

						// Initiate reCAPTCHA, if available.
						if ( newspack_grecaptcha?.render ) {
							$form.data( 'newspack-recaptcha', 'newspack_modal_checkout' );
							const onSuccess = () => {
								clearNotices();
								$form.get( 0 )!.scrollIntoView( { behavior: getScrollBehavior() } );
							};
							const onError = ( error?: string ) => handleFormError( error as string );
							newspack_grecaptcha.render( $form.get(), onSuccess, onError );
							// Refresh reCAPTCHAs on Woo checkout update and error.
							$( document ).on( 'updated_checkout', () => newspack_grecaptcha.render!( $form.get(), onSuccess, onError ) );
							$( document.body ).on( 'checkout_error', () => newspack_grecaptcha.render!( $form.get(), onSuccess, onError ) );
						}
						if ( $coupon.length ) {
							$coupon.show();
						}
						if ( $nyp.length ) {
							$nyp.show();
						}
						if ( $quantity.length ) {
							$quantity.show();
						}
						$customer_details.hide();
						$after_customer_details.show();
						renderCheckoutDetails();
						// Store event handlers.
						$form.off( 'submit', handleFormSubmit );
						originalFormHandlers.forEach( handler => {
							$form.on( 'submit', handler.handler );
						} );

						// Disable 'Place Order' button if Subscription Confirmation is required.
						handleSubscriptionConfirmation();
						$( document.body ).trigger( 'update_checkout', { update_shipping_method: false } );
					}
					$form.triggerHandler( 'editing_details', [ isEditingDetails ] );
					// Scroll to top.
					window.scroll( { top: 0, left: 0, behavior: getScrollBehavior() } );
				}

				/**
				 * Render the checkout billing/shipping details summary HTML.
				 */
				function renderCheckoutDetails() {
					$( '#checkout_details' ).remove();
					const data: Record< string, string > = {};
					$form.serializeArray().forEach( item => {
						data[ item.name ] = item.value;
					} );

					const classname = `${ newspackBlocksModalCheckout.newspack_class_prefix }__font--xs`;

					/**
					 * Build a summary paragraph from lines of text, separated by line breaks.
					 *
					 * @param lines Lines of text.
					 * @return The paragraph.
					 */
					const makeParagraph = ( lines: string[] ): JQueryInstance => {
						const $p = $( '<p />' ).addClass( classname );
						lines.forEach( ( line, i ) => {
							if ( i > 0 ) {
								$p.append( document.createElement( 'br' ) );
							}
							$p.append( document.createTextNode( line ) );
						} );
						return $p;
					};

					/**
					 * Get the lines of a billing or shipping address.
					 *
					 * @param prefix Field prefix, `billing` or `shipping`.
					 * @return The address lines, or null when there is no street address.
					 */
					const getAddressLines = ( prefix: string ): string[] | null => {
						const field = ( key: string ): string => data[ `${ prefix }_${ key }` ] || '';
						if ( ! field( 'address_1' ) && ! field( 'address_2' ) ) {
							return null;
						}
						let street = field( 'address_1' );
						if ( field( 'address_2' ) ) {
							street += ' ' + field( 'address_2' );
						}
						let locality = field( 'city' );
						if ( field( 'state' ) ) {
							locality += ', ' + field( 'state' );
						}
						if ( field( 'postcode' ) ) {
							locality += ' ' + field( 'postcode' );
						}
						return [ street, locality, field( 'country' ) ];
					};

					const $details = $( '<div id="checkout_details" />' );

					// Billing details.
					const $billing = $( '<div class="billing-details" />' ).appendTo( $details );
					$( '<h3 />' ).text( newspackBlocksModalCheckout.labels.billing_details ).appendTo( $billing );
					if ( data.billing_first_name || data.billing_last_name ) {
						$billing.append( makeParagraph( [ ( data.billing_first_name || '' ) + ' ' + ( data.billing_last_name || '' ) ] ) );
					}
					if ( data.billing_company ) {
						$billing.append( makeParagraph( [ data.billing_company ] ) );
					}
					const billingAddress = getAddressLines( 'billing' );
					if ( billingAddress ) {
						$billing.append( makeParagraph( billingAddress ) );
					}
					if ( data.billing_email ) {
						$billing.append( makeParagraph( [ data.billing_email ] ) );
					}

					// Shipping details.
					if ( data.hasOwnProperty( 'shipping_address_1' ) ) {
						const $shipping = $( '<div class="shipping-details" />' ).appendTo( $details );
						$( '<h3 />' )
							.text(
								hasDeliveryStep
									? newspackBlocksModalCheckout.labels.gift_delivery_address
									: newspackBlocksModalCheckout.labels.shipping_details
							)
							.appendTo( $shipping );
						const shippingAddress = data.ship_to_different_address ? getAddressLines( 'shipping' ) : billingAddress;
						if ( shippingAddress ) {
							$shipping.append( makeParagraph( shippingAddress ) );
						}
					}

					// WCSG Gift details.
					if ( data.hasOwnProperty( 'newspack_wcsg_is_gift' ) && data.hasOwnProperty( 'wcsg_gift_recipients_email' ) ) {
						if ( !! data.newspack_wcsg_is_gift && !! data.wcsg_gift_recipients_email ) {
							const $gift = $( '<div class="gift-details" />' ).appendTo( $details );
							const giftName = [ data.newspack_gift_recipient_first_name, data.newspack_gift_recipient_last_name ]
								.map( part => ( part || '' ).trim() )
								.filter( Boolean )
								.join( ' ' );
							$( '<h3 />' )
								.text(
									giftName
										? newspackBlocksModalCheckout.labels.gift_for.replace( '%s', giftName )
										: newspackBlocksModalCheckout.labels.gift_recipient
								)
								.appendTo( $gift );
							$gift.append( makeParagraph( [ data.wcsg_gift_recipients_email ] ) );
						}
					}

					// Anchor the summary to the hidden product-details carrier, falling back to
					// #after_customer_details when the carrier isn't present (e.g. multi-item carts).
					const $anchor = $( '#modal-checkout-product-details' ).length
						? $( '#modal-checkout-product-details' )
						: $( '#after_customer_details' );
					$anchor.after( $details );
				}

				/**
				 * Validate the checkout form using Woo's "update_totals" ajax request.
				 *
				 * @param {boolean}  silent Whether to show errors or not.
				 * @param {Function} cb     Callback function.
				 */
				function validateForm( silent = false, cb: ( result?: unknown ) => void = () => {} ) {
					const blocked = blockForm( $form );
					if ( ! blocked ) {
						console.warn( 'Unable to block the form' ); // eslint-disable-line no-console
						cb();
						return false;
					}
					clearNotices();

					// Remove generic errors.
					const $genericErrors = $form.find( '.woocommerce-NoticeGroup.woocommerce-NoticeGroup-checkout' );
					if ( $genericErrors.length ) {
						$genericErrors.remove();
					}

					const removeFromValidation = [ 'save_user_in_woopay' ];
					// Serialize form and remove fields that shouldn't be included for validation.
					const serializedForm = $form.serializeArray().filter( item => ! removeFromValidation.includes( item.name ) );
					// Add 'update totals' parameter so it just performs validation.
					serializedForm.push( { name: 'newspack_blocks_checkout_action', value: '1' } );
					// Ajax request.
					$.ajax< string >( {
						type: 'POST',
						url: wc_checkout_params.checkout_url,
						data: serializedForm,
						dataType: 'html',
						success: response => {
							let result;
							try {
								result = JSON.parse( response );
							} catch ( e ) {
								result = {
									messages: '<div class="woocommerce-error">' + wc_checkout_params.i18n_checkout_error + '</div>',
								};
							}

							// Reload page
							if ( ! silent && true === result.reload ) {
								window.location.reload();
								return;
							}

							unblockForm( $form );

							if ( hasGiftSteps && ! silent ) {
								// A recipient error, such as their email being the reader's own, is fixed on the recipient step.
								const recipientErrors = getFieldErrors( result.messages, GIFT_RECIPIENT_FIELDS );
								if ( recipientErrors ) {
									if ( 'recipient' !== giftStep ) {
										showGiftStep( 'recipient' );
									}
									handleFormError( recipientErrors );
									cb( result );
									return;
								}
								// The next step's errors wait for that step's own Continue.
								if ( 'recipient' === giftStep ) {
									showGiftStep( getNextGiftStep( giftStep, hasDeliveryStep ) );
									cb( result );
									return;
								}
								const deliveryErrors = hasDeliveryStep ? getFieldErrors( result.messages, GIFT_DELIVERY_FIELDS ) : '';
								if ( deliveryErrors ) {
									if ( 'delivery' !== giftStep ) {
										showGiftStep( 'delivery' );
									}
									handleFormError( deliveryErrors );
									cb( result );
									return;
								}
								if ( 'delivery' === giftStep ) {
									showGiftStep( 'billing' );
									cb( result );
									return;
								}
							}

							// Result will always be 'failure' from the server. We'll check for
							// 'messages' in the response to see if it was successful.
							const success = ! result.messages;
							if ( success ) {
								setEditingDetails( false );
								// If click #checkout_edit_billing event handler doesn't already exist add it to the form.
								if ( ! $._data( $form[ 0 ], 'events' )?.click?.some( handler => handler.selector === '#checkout_edit_billing' ) ) {
									$form.on( 'click', '#checkout_edit_billing', function ( ev ) {
										ev.preventDefault();
										setEditingDetails( true );
										managePagination( 'back' );
									} );
								}
							} else if ( ! silent ) {
								if ( result.messages ) {
									handleFormError( result.messages );
								} else {
									handleFormError(
										`<div class="${ CLASS_PREFIX }__inline-error">${ ERROR_ICON }` +
											wc_checkout_params.i18n_checkout_error +
											'</div>'
									);
								}
							}
							cb( result );
						},
						error: ( jqXHR, textStatus, errorThrown ) => {
							unblockForm( $form );
							let messages = '';
							if ( ! silent ) {
								messages = '<div class="woocommerce-error">' + ( errorThrown || wc_checkout_params.i18n_checkout_error ) + '</div>';
								handleFormError( messages );
							}
							cb( { messages } );
						},
					} );
				}

				// Attach handler to "Place Order" button.
				$form.on( 'click', '#place_order', function () {
					manageCheckoutAttempt();
				} );

				// Stripe's express checkout buttons submit without clicking it.
				afterDeferredScripts( registerExpressCheckoutAttempt );

				/**
				 * Blocks provided form.
				 *
				 * @param {jQuery} form
				 *
				 * @return {boolean} Whether the form was blocked or not.
				 */
				function blockForm( form: JQueryInstance ) {
					if ( form.is( '.modal-processing' ) ) {
						return false;
					}
					const buttons = form.find( 'button[type=submit]' );
					buttons.each( ( i, el ) => {
						$( el ).attr( 'aria-disabled', 'true' ).attr( 'aria-busy', 'true' ).addClass( `${ CLASS_PREFIX }__button--loading` );
					} );
					form.addClass( 'modal-processing' );
					return true;
				}

				/**
				 * Unblocks provided form.
				 *
				 * @param {jQuery} form
				 *
				 * @return {boolean} Whether the form was unblocked or not.
				 */
				function unblockForm( form: JQueryInstance ) {
					if ( ! form.is( '.modal-processing' ) ) {
						return false;
					}
					const buttons = form.find( 'button[type=submit]' );
					buttons.each( ( i, el ) => {
						$( el ).removeAttr( 'aria-disabled' ).removeAttr( 'aria-busy' ).removeClass( `${ CLASS_PREFIX }__button--loading` );
					} );
					form.removeClass( 'modal-processing' );
					return true;
				}

				/**
				 * Watch for Express Checkout errors added to the checkout container.
				 * Express Checkout (GPay/Apple Pay) uses the Store API which doesn't trigger
				 * the standard WooCommerce checkout_error event.
				 */
				function observeExpressCheckoutErrors() {
					if ( ! container ) {
						return;
					}

					const ERROR_HANDLED_ATTR = 'data-newspack-error-handled';

					const handleExpressCheckoutError = ( errorNode: Element ) => {
						if ( errorNode.hasAttribute( ERROR_HANDLED_ATTR ) ) {
							return;
						}
						errorNode.setAttribute( ERROR_HANDLED_ATTR, 'true' );

						$( errorNode ).addClass( `${ CLASS_PREFIX }__notice ${ CLASS_PREFIX }__notice--error` );
						container.dispatchEvent( placeOrderErrorEvent );
						errorNode.scrollIntoView( { behavior: getScrollBehavior(), block: 'center' } );
					};

					const isErrorNode = ( node: Node ) => {
						const el = node as Element;
						if ( el.classList?.contains( 'woocommerce-error' ) ) {
							return true;
						}
						if ( el.classList?.contains( 'wc-block-components-notice-banner' ) && el.classList?.contains( 'is-error' ) ) {
							return true;
						}
						return false;
					};

					const observer = new MutationObserver( mutations => {
						for ( const mutation of mutations ) {
							for ( const node of mutation.addedNodes ) {
								if ( node.nodeType !== Node.ELEMENT_NODE ) {
									continue;
								}
								if ( isErrorNode( node ) ) {
									handleExpressCheckoutError( node as Element );
									return;
								}
								const nestedError = ( node as Element ).querySelector?.(
									'.woocommerce-error, .wc-block-components-notice-banner.is-error'
								);
								if ( nestedError ) {
									handleExpressCheckoutError( nestedError );
									return;
								}
							}
						}
					} );

					observer.observe( container, { childList: true, subtree: true } );
					return observer;
				}

				const expressCheckoutErrorObserver = observeExpressCheckoutErrors();
				if ( expressCheckoutErrorObserver ) {
					const disconnect = () => expressCheckoutErrorObserver.disconnect();
					container.addEventListener( 'checkout-complete', disconnect );
					window.addEventListener( 'beforeunload', disconnect );
				}
			}
			init();
		}

		/**
		 * Block form submission when Subscription Confirmation is required.
		 * This is enabled under Newspack > Audience > Configuration > Checkout & Payment, and only appears when there's a subscription product in the cart.
		 */
		function handleSubscriptionConfirmation() {
			const $subscription_confirmation = $( '#newspack_subscription_terms_confirmation, #newspack_subscription_confirmation' );
			if ( $subscription_confirmation.length ) {
				const $form = $( 'form.checkout' );
				const $buttons = $form.find( 'button#place_order, button#place_order_clone' );

				// Toggle button state based on checkbox.
				function toggleButtonState() {
					const isChecked = $subscription_confirmation.is( ':checked' );
					$buttons.each( ( i, el ) => {
						$( el ).attr( 'disabled', ! isChecked );
					} );
				}

				// Initial state.
				toggleButtonState();

				// Watch for checkbox changes.
				$subscription_confirmation.on( 'change', toggleButtonState );

				// Prevent form submission if the Subscription Confirmation or Terms & Conditions checkbox is not checked.
				$form.on( 'submit', function ( e ) {
					if ( ! $subscription_confirmation.is( ':checked' ) ) {
						e.preventDefault();
						e.stopPropagation();
						return false;
					}
				} );
			}
		}
		// Listen to various WooCommerce events.
		$( document.body ).on( 'updated_checkout payment_method_selected checkout_error', handleSubscriptionConfirmation );
		// Also handle initial load.
		$( document ).ready( handleSubscriptionConfirmation );

		/**
		 * Handle modal checkout error events.
		 */
		$( document.body ).on( 'checkout_error', function () {
			// Apply newspack styling to default Woo checkout errors.
			const $errors = $( '.woocommerce-NoticeGroup-checkout, .woocommerce-notices-wrapper:not(:empty)' );
			if ( $errors.length ) {
				$errors.each( ( _, error ) => $( error ).addClass( `${ CLASS_PREFIX }__notice ${ CLASS_PREFIX }__notice--error` ) );
			}
			// Handle "Back" button click.
			const $checkout_error_back = $( '#checkout_error_back' );
			if ( $checkout_error_back.length ) {
				$checkout_error_back.on( 'click', ev => {
					ev.preventDefault();
					parent.newspackCloseModalCheckout();
				} );
			}
			// Trigger ready state.
			setReady( false );
		} );

		// The checkout dialog can't see keys pressed in here. Escape reaches it as the
		// dialog's own cancel, so a payment in progress keeps it open, and Tab from the
		// last control wraps to the dialog's first.
		document.addEventListener( 'keydown', function ( ev ) {
			const dialog = window.frameElement?.closest( 'dialog' );
			if ( ev.key === 'Escape' ) {
				// An open dropdown, like the country field's, closes on its own Escape.
				if ( ev.defaultPrevented || ( ev.target as Element | null )?.closest?.( '.select2-dropdown, .select2-container--open' ) ) {
					return;
				}
				if ( dialog ) {
					dialog.dispatchEvent( new Event( 'cancel', { cancelable: true } ) );
				} else {
					parent.newspackCloseModalCheckout();
				}
				return;
			}
			if ( ev.key !== 'Tab' || ev.defaultPrevented || ! dialog ) {
				return;
			}
			const tabbable = getTabbableElements( document.body );
			const elements = [ ...document.body.querySelectorAll( '*' ) ];
			const position = elements.indexOf( ev.target as Element );
			const first = getTabbableElements( dialog )[ 0 ];
			// With the title bar hidden, as on the thank-you screen, the frame is all the dialog has, so Tab wraps inside it.
			const frameOnly = first === window.frameElement;
			if ( ev.shiftKey ) {
				if ( frameOnly && tabbable.length && ! tabbable.some( element => elements.indexOf( element ) < position ) ) {
					ev.preventDefault();
					tabbable[ tabbable.length - 1 ].focus();
				}
				return;
			}
			if ( ! first || tabbable.some( element => elements.indexOf( element ) > position ) ) {
				return;
			}
			const next = frameOnly ? tabbable[ 0 ] : first;
			if ( next ) {
				ev.preventDefault();
				next.focus();
			}
		} );

		if ( newspackBlocksModalCheckout.is_error ) {
			$( document.body ).trigger( 'checkout_error' );
		}
	} );
} )( jQuery );
