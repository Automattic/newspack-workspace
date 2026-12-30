/**
 * WordPress dependencies
 */
import { dispatch, select, subscribe } from '@wordpress/data';

const CHECKOUT_STORE = 'wc/store/checkout';
const PAYMENT_STORE = 'wc/store/payment';
const FIELD = 'newspack/cover-fees';

interface CheckoutActions {
	disableCheckoutFor: ( callback: () => Promise< unknown > ) => Promise< unknown >;
	updateDraftOrder: ( data: { additional_fields: Record< string, boolean >; payment_method?: string } ) => Promise< unknown >;
}

const isTicked = (): boolean => Boolean( select( CHECKOUT_STORE ).getAdditionalFields()[ FIELD ] );
const getPaymentMethod = (): string => select( PAYMENT_STORE ).getActivePaymentMethod();

let ticked = isTicked();
let paymentMethod = getPaymentMethod();

/**
 * Updates the total as soon as the fee changes. The Checkout block sends the same change
 * itself, but only after a pause, in which an order placed at once would be refused
 * because its total no longer matches.
 */
subscribe( () => {
	if ( select( PAYMENT_STORE ).isExpressPaymentMethodActive() ) {
		return;
	}
	const previous = { ticked, paymentMethod };
	ticked = isTicked();
	paymentMethod = getPaymentMethod();

	const isMethodChanged = '' !== previous.paymentMethod && paymentMethod !== previous.paymentMethod;
	if ( ticked === previous.ticked && ! ( ticked && isMethodChanged ) ) {
		return;
	}
	const { disableCheckoutFor, updateDraftOrder } = dispatch( CHECKOUT_STORE ) as CheckoutActions;
	disableCheckoutFor( () =>
		updateDraftOrder( {
			additional_fields: { [ FIELD ]: ticked },
			...( paymentMethod ? { payment_method: paymentMethod } : {} ),
		} )
	).catch( () => {
		// The Checkout block repeats the request, and shows the error if it fails again.
	} );
} );
