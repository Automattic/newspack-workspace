/**
 * Where a modal checkout opened from My Account sends the reader once it closes.
 */

import { getCheckoutRedirectUrl, registerModalCheckoutButton } from './utils';

const MY_ACCOUNT_URL = 'https://example.test/my-account';
const DONATIONS_URL = 'https://example.test/my-account/donations/';

beforeEach( () => {
	global.newspackMyAccountV1 = { myAccountUrl: MY_ACCOUNT_URL, donationsUrl: DONATIONS_URL, labels: {} };
} );

describe( 'getCheckoutRedirectUrl', () => {
	it( 'sends a restarted donation to the Donations page', () => {
		expect( getCheckoutRedirectUrl( { order_id: 70, product_type: 'donation' }, 'resubscribe' ) ).toBe( DONATIONS_URL );
	} );

	it( 'reloads the page after paying for a donation', () => {
		expect( getCheckoutRedirectUrl( { order_id: 71, product_type: 'donation' }, 'pay_order' ) ).toBeNull();
		expect( getCheckoutRedirectUrl( { order_id: 72, product_type: 'donation' }, 'renewal_early' ) ).toBeNull();
	} );

	it( 'sends any other order to its order page', () => {
		expect( getCheckoutRedirectUrl( { order_id: 73, product_type: 'product' }, 'order_again' ) ).toBe( `${ MY_ACCOUNT_URL }/view-order/73` );
	} );

	it( 'sends a subscription payment to its subscription', () => {
		expect( getCheckoutRedirectUrl( { order_id: 74, product_type: 'subscription', subscription_ids: [ 75 ] }, 'resubscribe' ) ).toBe(
			`${ MY_ACCOUNT_URL }/view-subscription/75`
		);
		expect( getCheckoutRedirectUrl( { order_id: 76, product_type: 'subscription', subscription_renewal: 77 }, 'pay_order' ) ).toBe(
			`${ MY_ACCOUNT_URL }/view-subscription/77`
		);
	} );

	it( 'reloads when the checkout names no order', () => {
		expect( getCheckoutRedirectUrl( {}, 'pay_order' ) ).toBeNull();
	} );
} );

describe( 'getCheckoutRedirectUrl when My Account handles the return', () => {
	const RETURN_URL = 'https://example.test/my-account/';

	beforeEach( () => {
		global.newspackMyAccountV1.paymentReturnUrl = RETURN_URL;
	} );

	it( 'returns every payment toward a donation or subscription through My Account', () => {
		[ 'resubscribe', 'renewal_early', 'donation_renewal', 'subscription_renewal', 'pay_order' ].forEach( actionType => {
			expect( getCheckoutRedirectUrl( { order_id: 80, product_type: 'donation' }, actionType ) ).toBe(
				`${ RETURN_URL }?newspack_payment_return=80`
			);
		} );
	} );

	it( 'keeps the previous destination for a checkout that pays for nothing the reader already has', () => {
		expect( getCheckoutRedirectUrl( { order_id: 81, product_type: 'donation' }, 'order_again' ) ).toBe( DONATIONS_URL );
		expect( getCheckoutRedirectUrl( { order_id: 82, product_type: 'subscription', subscription_ids: [ 83 ] }, 'change_payment_method' ) ).toBe(
			`${ MY_ACCOUNT_URL }/view-subscription/83`
		);
	} );
} );

describe( 'registerModalCheckoutButton', () => {
	it( 'opens the modal where the cart request ends, and marks the request so its errors are kept for the modal', async () => {
		global.fetch = jest.fn().mockResolvedValue( { url: 'https://example.test/cart/' } );
		window.newspackOpenModalCheckout = jest.fn();
		const link = document.createElement( 'a' );
		link.href = 'https://example.test/checkout/order-pay/71/';
		registerModalCheckoutButton( link, 'Pay', 'pay_order' );

		link.click();
		await new Promise( resolve => setTimeout( resolve ) );

		expect( global.fetch ).toHaveBeenCalledWith( link.href, { headers: { 'X-Newspack-Cart-Setup': '1' } } );
		expect( window.newspackOpenModalCheckout ).toHaveBeenCalledWith(
			expect.objectContaining( { url: 'https://example.test/cart/', actionType: 'pay_order' } )
		);
	} );
} );
