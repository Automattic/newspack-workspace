const FIELD = 'newspack/cover-fees';

let state, notify, actions, requests, speak;

const change = changes => {
	state = { ...state, ...changes };
	notify();
};

const flush = () => new Promise( resolve => setTimeout( resolve ) );

const answer = async ( isSuccess = true ) => {
	const { resolve, reject } = requests.shift();
	if ( isSuccess ) {
		resolve();
	} else {
		reject( new Error() );
	}
	await flush();
};

const sent = ( ticked, paymentMethod ) => ( { additional_fields: { [ FIELD ]: ticked }, payment_method: paymentMethod } );

const load = ( settings = {} ) => {
	const hasFee = settings.is_ticked && state.available;
	window.newspack_cover_fees_checkout_block = {
		is_ticked: '',
		has_fee: hasFee ? '1' : '',
		payment_method: 'stripe',
		gateways_without_fee: [ 'cod' ],
		total_label: 'Total',
		...settings,
	};
	state.field = Boolean( window.newspack_cover_fees_checkout_block.is_ticked );
	require( './index' );
};

beforeEach( () => {
	jest.resetModules();
	state = { field: false, paymentMethod: 'stripe', isExpress: false, isIdle: true, available: true };
	requests = [];
	speak = jest.fn();
	actions = {
		disableCheckoutFor: jest.fn( callback => callback() ),
		setExtensionData: jest.fn(),
		setAdditionalFields: jest.fn( fields => change( { field: fields[ FIELD ] } ) ),
		updateDraftOrder: jest.fn( () => new Promise( ( resolve, reject ) => requests.push( { resolve, reject } ) ) ),
	};
	window.wc = { priceFormat: { formatPrice: price => `$${ price / 100 }`, getCurrencyFromPriceResponse: () => ( {} ) } };
	jest.doMock( '@wordpress/a11y', () => ( { speak } ) );
	jest.doMock( '@wordpress/data', () => ( {
		select: () => ( {
			getAdditionalFields: () => ( { [ FIELD ]: state.field } ),
			isIdle: () => state.isIdle,
			getActivePaymentMethod: () => state.paymentMethod,
			isExpressPaymentMethodActive: () => state.isExpress,
			getCartData: () => ( { extensions: { 'newspack-cover-fees': { available: state.available } } } ),
			getCartTotals: () => ( { total_price: state.field ? '1576' : '1500' } ),
		} ),
		dispatch: () => actions,
		subscribe: listener => ( notify = listener ),
	} ) );
} );

describe( 'cover fees in the Checkout block', () => {
	it( 'updates the total at once, holds the checkout meanwhile, and announces it', async () => {
		load();
		change( { field: true } );
		expect( actions.disableCheckoutFor ).toHaveBeenCalledTimes( 1 );
		expect( actions.updateDraftOrder ).toHaveBeenLastCalledWith( sent( true, 'stripe' ) );
		expect( speak ).not.toHaveBeenCalled();
		await answer();
		expect( speak ).toHaveBeenCalledWith( 'Total: $15.76' );
	} );

	it( 'sends one request at a time, then only the latest state', async () => {
		load();
		change( { field: true } );
		change( { field: false } );
		change( { field: true } );
		change( { field: false } );
		expect( actions.updateDraftOrder ).toHaveBeenCalledTimes( 1 );
		await answer();
		expect( actions.updateDraftOrder ).toHaveBeenCalledTimes( 2 );
		expect( actions.updateDraftOrder ).toHaveBeenLastCalledWith( sent( false, 'stripe' ) );
		await answer();
		expect( actions.updateDraftOrder ).toHaveBeenCalledTimes( 2 );
		expect( speak ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'keeps the tick through a payment method that hides the checkbox', async () => {
		load( { is_ticked: '1' } );
		change( { paymentMethod: 'cod' } );
		expect( actions.updateDraftOrder ).toHaveBeenLastCalledWith( sent( true, 'cod' ) );
		expect( actions.setExtensionData ).toHaveBeenLastCalledWith( 'newspack-cover-fees', { is_ticked: false } );
		await answer();
		change( { field: '' } );
		change( { paymentMethod: 'stripe' } );
		expect( state.field ).toBe( true );
		expect( actions.updateDraftOrder ).toHaveBeenLastCalledWith( sent( true, 'stripe' ) );
	} );

	it( 'keeps the tick through a coupon, and asks for the fee again', async () => {
		load( { is_ticked: '1' } );
		change( { available: false } );
		await answer();
		change( { field: '' } );
		actions.updateDraftOrder.mockClear();
		change( { available: true } );
		expect( state.field ).toBe( true );
		expect( actions.updateDraftOrder ).toHaveBeenCalledTimes( 1 );
		expect( actions.updateDraftOrder ).toHaveBeenCalledWith( sent( true, 'stripe' ) );
	} );

	it( 'asks for the fee when a cart that opened without the checkbox gets one', () => {
		state.available = false;
		load( { is_ticked: '1' } );
		change( {} );
		expect( actions.updateDraftOrder ).not.toHaveBeenCalled();
		change( { available: true } );
		expect( actions.updateDraftOrder ).toHaveBeenCalledWith( sent( true, 'stripe' ) );
	} );

	it( 'sends nothing while an order is placed', () => {
		load( { is_ticked: '1' } );
		change( { isIdle: false } );
		change( { available: false } );
		expect( actions.updateDraftOrder ).not.toHaveBeenCalled();
		change( { isIdle: true, available: true } );
		expect( actions.updateDraftOrder ).not.toHaveBeenCalled();
	} );

	it( 'waits for the cart before it sends anything', () => {
		load( { is_ticked: '1' } );
		change( { available: undefined } );
		change( { available: true } );
		expect( actions.updateDraftOrder ).not.toHaveBeenCalled();
	} );

	it( 'does not tick a box the reader left unticked', () => {
		load();
		change( { paymentMethod: 'cod', field: '' } );
		change( { paymentMethod: 'stripe' } );
		expect( actions.setAdditionalFields ).not.toHaveBeenCalled();
		expect( actions.updateDraftOrder ).not.toHaveBeenCalled();
	} );

	it( 'corrects the total when the page starts with another payment method than expected', () => {
		state.paymentMethod = '';
		load( { is_ticked: '1' } );
		change( {} );
		expect( actions.updateDraftOrder ).not.toHaveBeenCalled();
		change( { paymentMethod: 'cod' } );
		expect( actions.updateDraftOrder ).toHaveBeenCalledWith( sent( true, 'cod' ) );
	} );

	it( 'keeps the total an express button showed', () => {
		load( { is_ticked: '1' } );
		change( {} );
		change( { paymentMethod: 'cod', field: '', isExpress: true } );
		expect( actions.setExtensionData ).toHaveBeenCalledTimes( 1 );
		expect( actions.setExtensionData ).toHaveBeenCalledWith( 'newspack-cover-fees', { is_ticked: true } );
		change( { paymentMethod: 'stripe', isExpress: false } );
		expect( actions.updateDraftOrder ).not.toHaveBeenCalled();
	} );

	it( 'recovers from a failed request without announcing a total', async () => {
		load();
		change( { field: true } );
		await answer( false );
		expect( speak ).not.toHaveBeenCalled();
		change( {} );
		expect( actions.updateDraftOrder ).toHaveBeenCalledTimes( 1 );
		change( { field: false } );
		expect( actions.updateDraftOrder ).toHaveBeenLastCalledWith( sent( false, 'stripe' ) );
	} );
} );
