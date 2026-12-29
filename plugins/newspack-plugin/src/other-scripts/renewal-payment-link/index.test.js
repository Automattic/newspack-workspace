import { init, openPayment } from './index';

const PAYMENT_URL = 'https://example.test/checkout/order-pay/71/?pay_for_order=true&key=wc_order_abc';
const CHECKOUT_URL = 'https://example.test/checkout/';
const PARAMS = [ 'np_pay_order', 'np_order_key' ];
const RELOAD_KEY = 'newspack-renewal-payment-link-reload-71';
const settle = () => new Promise( resolve => setTimeout( resolve ) );
const spinner = () => document.querySelector( '.newspack-ui__spinner' );

/**
 * Replace window.location with a copy whose navigation methods are mocks.
 *
 * @return {Function} Restores the real location.
 */
function mockNavigation() {
	const { location } = window;
	delete window.location;
	window.location = Object.assign( new URL( location.href ), { assign: jest.fn(), reload: jest.fn() } );
	return () => {
		window.location = location;
	};
}

describe( 'renewal-payment-link', () => {
	let pushed;

	beforeEach( () => {
		pushed = [];
		global.fetch = jest.fn( () => Promise.resolve( { url: CHECKOUT_URL } ) );
		window.newspackRAS = { push: item => pushed.push( item ) };
		delete window.newspackOpenModalCheckout;
		window.sessionStorage.clear();
		document.body.innerHTML = '';
		window.history.replaceState( null, '', '/?np_pay_order=71&np_order_key=wc_order_abc&utm_source=email' );
	} );

	it( 'opens the page the payment link ends on in the modal checkout, as My Account does, and drops the link args', async () => {
		window.newspackOpenModalCheckout = jest.fn();
		init( {
			paymentUrl: PAYMENT_URL,
			actionType: 'subscription_renewal',
			subscriptionId: '60',
			params: PARAMS,
		} );
		await settle();
		expect( global.fetch ).toHaveBeenCalledWith( PAYMENT_URL, { headers: { 'X-Newspack-Cart-Setup': '1' } } );
		expect( window.newspackOpenModalCheckout ).toHaveBeenCalledWith(
			expect.objectContaining( { url: CHECKOUT_URL, title: null, actionType: 'subscription_renewal' } )
		);
		expect( window.location.search ).toBe( '?utm_source=email' );

		window.newspackOpenModalCheckout.mock.calls[ 0 ][ 0 ].onCheckoutComplete();
		expect( pushed ).toEqual( [ [ 'subscription_renewal', { subscription_id: '60' } ] ] );
	} );

	it( 'opens the payment page itself when requesting it fails', async () => {
		global.fetch = jest.fn( () => Promise.reject( new Error( 'offline' ) ) );
		window.newspackOpenModalCheckout = jest.fn();
		init( { paymentUrl: PAYMENT_URL, params: PARAMS } );
		await settle();
		expect( window.newspackOpenModalCheckout ).toHaveBeenCalledWith( expect.objectContaining( { url: PAYMENT_URL } ) );
	} );

	it( 'waits for the modal checkout script when it has not loaded yet', async () => {
		const readyState = jest.spyOn( document, 'readyState', 'get' ).mockReturnValue( 'interactive' );
		init( { paymentUrl: PAYMENT_URL, params: PARAMS } );
		expect( window.location.search ).toContain( 'np_pay_order=71' );

		window.newspackOpenModalCheckout = jest.fn();
		window.dispatchEvent( new Event( 'load' ) );
		await settle();
		expect( window.newspackOpenModalCheckout ).toHaveBeenCalledWith( expect.objectContaining( { url: CHECKOUT_URL, actionType: 'pay_order' } ) );
		readyState.mockRestore();
	} );

	it( 'goes to the payment page when the modal checkout never loads', () => {
		const restore = mockNavigation();
		const readyState = jest.spyOn( document, 'readyState', 'get' ).mockReturnValue( 'interactive' );
		init( { paymentUrl: PAYMENT_URL, params: PARAMS } );
		expect( window.location.assign ).not.toHaveBeenCalled();

		window.dispatchEvent( new Event( 'load' ) );
		expect( window.location.assign ).toHaveBeenCalledWith( PAYMENT_URL );
		readyState.mockRestore();
		restore();
	} );

	it( 'goes to the payment page when the page has loaded without the modal checkout', () => {
		const restore = mockNavigation();
		init( { paymentUrl: PAYMENT_URL, params: PARAMS } );
		expect( window.location.assign ).toHaveBeenCalledWith( PAYMENT_URL );
		restore();
	} );

	it( 'shows a spinner while the payment page loads', async () => {
		let respond;
		global.fetch = jest.fn( () => new Promise( resolve => ( respond = resolve ) ) );
		window.newspackOpenModalCheckout = jest.fn();
		init( { paymentUrl: PAYMENT_URL, params: PARAMS, loadingLabel: 'Opening your payment…' } );
		expect( spinner() ).not.toBeNull();
		expect( document.querySelector( '[role="status"]' ).textContent ).toBe( 'Opening your payment…' );
		expect( window.newspackOpenModalCheckout ).not.toHaveBeenCalled();

		respond( { url: CHECKOUT_URL } );
		await settle();
		expect( window.newspackOpenModalCheckout ).toHaveBeenCalled();
		expect( spinner() ).toBeNull();
	} );

	it( 'does not open anything without the modal checkout', () => {
		expect( openPayment( { paymentUrl: PAYMENT_URL } ) ).toBe( false );
		expect( window.location.search ).toContain( 'np_pay_order=71' );
	} );

	it( 'asks a signed-out reader to sign in, then reloads once to open the payment', () => {
		const restore = mockNavigation();
		window.newspackOpenModalCheckout = jest.fn();
		const readerActivation = { openAuthModal: jest.fn() };
		init( { signIn: '1', params: PARAMS } );
		expect( window.newspackOpenModalCheckout ).not.toHaveBeenCalled();
		expect( pushed ).toHaveLength( 1 );

		pushed[ 0 ]( readerActivation );
		const config = readerActivation.openAuthModal.mock.calls[ 0 ][ 0 ];
		expect( config ).toEqual( expect.objectContaining( { skipAuthenticatedCheck: true, skipSuccess: true } ) );
		expect( window.location.search ).toContain( 'np_pay_order=71' );
		config.onSuccess();
		expect( window.location.reload ).toHaveBeenCalledTimes( 1 );

		init( { signIn: '1', params: PARAMS } );
		expect( pushed ).toHaveLength( 1 );
		expect( window.sessionStorage.getItem( RELOAD_KEY ) ).toBeNull();
		restore();
	} );

	it( 'asks for a sign-in again on a later visit once the payment has opened', () => {
		window.sessionStorage.setItem( RELOAD_KEY, '1' );
		window.newspackOpenModalCheckout = jest.fn();
		init( { paymentUrl: PAYMENT_URL, params: PARAMS } );
		expect( window.sessionStorage.getItem( RELOAD_KEY ) ).toBeNull();

		window.history.replaceState( null, '', '/?np_pay_order=71&np_order_key=wc_order_abc' );
		init( { signIn: '1', params: PARAMS } );
		expect( pushed ).toHaveLength( 1 );
	} );
} );
