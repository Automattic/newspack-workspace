import '../../shared/js/public-path';

/**
 * WordPress dependencies
 */
import { speak } from '@wordpress/a11y';
import { dispatch, select, subscribe } from '@wordpress/data';

const CART_STORE = 'wc/store/cart';
const CHECKOUT_STORE = 'wc/store/checkout';
const PAYMENT_STORE = 'wc/store/payment';
const FIELD = 'newspack/cover-fees';
const EXTENSION = 'newspack-cover-fees';

interface CheckoutActions {
	disableCheckoutFor: ( callback: () => Promise< unknown > ) => Promise< unknown >;
	setAdditionalFields: ( fields: Record< string, unknown > ) => void;
	setExtensionData: ( namespace: string, data: Record< string, unknown > ) => void;
	updateDraftOrder: ( data: { additional_fields: Record< string, boolean >; payment_method: string } ) => Promise< unknown >;
}

interface PriceFormat {
	formatPrice: ( price: string, currency: unknown ) => string;
	getCurrencyFromPriceResponse: ( totals: unknown ) => unknown;
}

const settings = window.newspack_cover_fees_checkout_block;

/**
 * The reader's choice, which the field itself loses while it is hidden.
 */
let ticked = Boolean( settings.is_ticked );
let paymentMethod = settings.payment_method;
let isSending = false;
let reported: boolean;

/**
 * Whether the page shows the box ticked, which takes a cart and a payment method that offer it.
 */
let isShownTicked = Boolean( settings.has_fee );
let sent = { isShownTicked, paymentMethod };

const isUpToDate = () => isShownTicked === sent.isShownTicked && ( ! isShownTicked || paymentMethod === sent.paymentMethod );

const announceTotal = () => {
	const totals = select( CART_STORE ).getCartTotals();
	const { formatPrice, getCurrencyFromPriceResponse } = ( window as unknown as { wc: { priceFormat: PriceFormat } } ).wc.priceFormat;
	speak( `${ settings.total_label }: ${ formatPrice( totals.total_price, getCurrencyFromPriceResponse( totals ) ) }` );
};

/**
 * Updates the total as soon as the fee changes, one request at a time. The Checkout block
 * sends the same change itself, but only after a pause, in which an order placed at once
 * would be refused because its total no longer matches.
 */
const updateTotal = async () => {
	if ( isSending || isUpToDate() ) {
		return;
	}
	isSending = true;
	const { disableCheckoutFor, updateDraftOrder } = dispatch( CHECKOUT_STORE ) as CheckoutActions;
	try {
		await disableCheckoutFor( async () => {
			while ( ! isUpToDate() ) {
				sent = { isShownTicked, paymentMethod };
				await updateDraftOrder( {
					additional_fields: { [ FIELD ]: ticked },
					payment_method: paymentMethod,
				} );
			}
		} );
		announceTotal();
	} catch {
		// The Checkout block's own request follows, and shows the error if it fails too.
	}
	isSending = false;
};

subscribe( () => {
	// While an order is placed, its emptied cart looks like one without the checkbox.
	if ( ! select( CHECKOUT_STORE ).isIdle() ) {
		return;
	}
	const activePaymentMethod = select( PAYMENT_STORE ).getActivePaymentMethod();
	if ( ! activePaymentMethod || select( PAYMENT_STORE ).isExpressPaymentMethodActive() ) {
		return;
	}
	paymentMethod = activePaymentMethod;

	const isAvailable: boolean | undefined = select( CART_STORE ).getCartData().extensions?.[ EXTENSION ]?.available;
	if ( undefined === isAvailable ) {
		return;
	}
	const isOffered = isAvailable && ! settings.gateways_without_fee.includes( paymentMethod );
	if ( isOffered ) {
		const fields = select( CHECKOUT_STORE ).getAdditionalFields();
		if ( ticked && '' === fields[ FIELD ] ) {
			( dispatch( CHECKOUT_STORE ) as CheckoutActions ).setAdditionalFields( { ...fields, [ FIELD ]: true } );
			return;
		}
		ticked = Boolean( fields[ FIELD ] );
	}
	isShownTicked = isOffered && ticked;
	if ( reported !== isShownTicked ) {
		reported = isShownTicked;
		( dispatch( CHECKOUT_STORE ) as CheckoutActions ).setExtensionData( EXTENSION, { is_ticked: isShownTicked } );
	}
	updateTotal();
} );
