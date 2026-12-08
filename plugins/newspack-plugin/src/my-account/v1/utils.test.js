/**
 * Where a modal checkout opened from My Account sends the reader once it closes.
 */

import { getCheckoutRedirectUrl } from './utils';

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
