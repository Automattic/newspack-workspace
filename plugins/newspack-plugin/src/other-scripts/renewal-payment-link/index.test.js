import { init, openPayment } from './index';

const PAYMENT_URL = 'https://example.test/checkout/order-pay/71/?pay_for_order=true&key=wc_order_abc';
const CHECKOUT_URL = 'https://example.test/checkout/';
const settle = () => new Promise( resolve => setTimeout( resolve ) );

describe( 'renewal-payment-link', () => {
	let pushed;

	beforeEach( () => {
		pushed = [];
		global.fetch = jest.fn( () => Promise.resolve( { url: CHECKOUT_URL } ) );
		window.newspackRAS = { push: item => pushed.push( item ) };
		delete window.newspackOpenModalCheckout;
		window.history.replaceState( null, '', '/?pay_order=71&order_key=wc_order_abc&utm_source=email' );
	} );

	it( 'opens the page the payment link ends on in the modal checkout, as My Account does, and drops the link args', async () => {
		window.newspackOpenModalCheckout = jest.fn();
		init( {
			paymentUrl: PAYMENT_URL,
			actionType: 'subscription_renewal',
			subscriptionId: '60',
			params: [ 'pay_order', 'order_key' ],
		} );
		await settle();
		expect( global.fetch ).toHaveBeenCalledWith( PAYMENT_URL );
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
		init( { paymentUrl: PAYMENT_URL, params: [ 'pay_order', 'order_key' ] } );
		await settle();
		expect( window.newspackOpenModalCheckout ).toHaveBeenCalledWith( expect.objectContaining( { url: PAYMENT_URL } ) );
	} );

	it( 'waits for the modal checkout script when it has not loaded yet', async () => {
		const readyState = jest.spyOn( document, 'readyState', 'get' ).mockReturnValue( 'interactive' );
		init( { paymentUrl: PAYMENT_URL, params: [ 'pay_order', 'order_key' ] } );
		expect( window.location.search ).toContain( 'pay_order=71' );

		window.newspackOpenModalCheckout = jest.fn();
		window.dispatchEvent( new Event( 'load' ) );
		await settle();
		expect( window.newspackOpenModalCheckout ).toHaveBeenCalledWith( expect.objectContaining( { url: CHECKOUT_URL, actionType: 'pay_order' } ) );
		readyState.mockRestore();
	} );

	it( 'does not open anything without the modal checkout', () => {
		expect( openPayment( { paymentUrl: PAYMENT_URL } ) ).toBe( false );
		expect( window.location.search ).toContain( 'pay_order=71' );
	} );

	it( 'asks a signed-out reader to sign in, then reloads to open the payment', () => {
		window.newspackOpenModalCheckout = jest.fn();
		const readerActivation = { openAuthModal: jest.fn() };
		init( { signIn: '1', params: [ 'pay_order', 'order_key' ] } );
		expect( window.newspackOpenModalCheckout ).not.toHaveBeenCalled();
		expect( pushed ).toHaveLength( 1 );

		pushed[ 0 ]( readerActivation );
		const config = readerActivation.openAuthModal.mock.calls[ 0 ][ 0 ];
		expect( config ).toEqual( expect.objectContaining( { skipAuthenticatedCheck: true, skipSuccess: true } ) );
		expect( window.location.search ).toContain( 'pay_order=71' );
	} );
} );
