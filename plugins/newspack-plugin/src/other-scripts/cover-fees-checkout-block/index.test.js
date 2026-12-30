const FIELD = 'newspack/cover-fees';

let state, notify, actions;

const change = changes => {
	state = { ...state, ...changes };
	notify();
};

beforeEach( () => {
	jest.resetModules();
	state = { ticked: false, paymentMethod: 'stripe', isExpress: false };
	actions = {
		disableCheckoutFor: jest.fn( callback => callback() ),
		updateDraftOrder: jest.fn( () => Promise.resolve() ),
	};
	jest.doMock( '@wordpress/data', () => ( {
		select: () => ( {
			getAdditionalFields: () => ( { [ FIELD ]: state.ticked } ),
			getActivePaymentMethod: () => state.paymentMethod,
			isExpressPaymentMethodActive: () => state.isExpress,
		} ),
		dispatch: () => actions,
		subscribe: listener => ( notify = listener ),
	} ) );
} );

describe( 'cover fees in the Checkout block', () => {
	it( 'updates the total at once when the checkbox changes, and holds the checkout meanwhile', () => {
		require( './index' );
		change( { ticked: true } );
		change( {} );
		expect( actions.disableCheckoutFor ).toHaveBeenCalledTimes( 1 );
		expect( actions.updateDraftOrder ).toHaveBeenLastCalledWith( {
			additional_fields: { [ FIELD ]: true },
			payment_method: 'stripe',
		} );
		change( { ticked: false } );
		expect( actions.updateDraftOrder ).toHaveBeenLastCalledWith( {
			additional_fields: { [ FIELD ]: false },
			payment_method: 'stripe',
		} );
	} );

	it( 'updates the total when the payment method changes while the checkbox is ticked', () => {
		state.ticked = true;
		require( './index' );
		change( { paymentMethod: 'cod' } );
		expect( actions.updateDraftOrder ).toHaveBeenCalledWith( {
			additional_fields: { [ FIELD ]: true },
			payment_method: 'cod',
		} );
	} );

	it( 'leaves changes that do not affect the fee to the Checkout block', () => {
		state.paymentMethod = '';
		state.ticked = true;
		require( './index' );
		change( { paymentMethod: 'stripe' } );
		expect( actions.updateDraftOrder ).not.toHaveBeenCalled();
	} );

	it( 'keeps the total an express button showed', () => {
		state.ticked = true;
		require( './index' );
		change( { paymentMethod: 'express', isExpress: true } );
		change( { paymentMethod: 'stripe', isExpress: false } );
		expect( actions.updateDraftOrder ).not.toHaveBeenCalled();
	} );

	it( 'does not throw when the request fails', async () => {
		actions.updateDraftOrder.mockReturnValue( Promise.reject( new Error() ) );
		require( './index' );
		change( { ticked: true } );
		await Promise.resolve();
		expect( actions.updateDraftOrder ).toHaveBeenCalledTimes( 1 );
	} );
} );
