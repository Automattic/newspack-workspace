jest.mock( './utils', () => ( {
	registerModalCheckoutButton: jest.fn(),
} ) );

const load = search => {
	window.history.replaceState( null, '', `/my-account/subscriptions/${ search }` );
	document.body.innerHTML = `
		<button type="button" data-newspack-gift-modal="confirm-start-gift-41">Start gift</button>
		<dialog id="newspack-my-account__confirm-start-gift-41" data-state="closed"></dialog>
		<button type="button" data-newspack-gift-modal="confirm-start-gift-42">Start gift</button>
		<dialog id="newspack-my-account__confirm-start-gift-42" data-state="closed"></dialog>
	`;
	jest.isolateModules( () => {
		require( './gift-subscriptions' );
	} );
	return id => document.getElementById( `newspack-my-account__confirm-start-gift-${ id }` ).getAttribute( 'data-state' );
};

describe( 'gift start confirmation after sign-in', () => {
	it( 'opens the confirmation of the gift named in the address, and takes the flag off it', () => {
		const state = load( '?newspack_gift_id=42&newspack_gift_start=42' );

		expect( state( 42 ) ).toBe( 'open' );
		expect( state( 41 ) ).toBe( 'closed' );
		expect( window.location.search ).toBe( '?newspack_gift_id=42' );
	} );

	it( 'opens nothing without the flag', () => {
		const state = load( '?newspack_gift_id=42' );

		expect( state( 42 ) ).toBe( 'closed' );
	} );

	it( 'opens nothing for a flag that is not a gift ID', () => {
		const state = load( '?newspack_gift_start=42"]' );

		expect( state( 42 ) ).toBe( 'closed' );
		expect( window.location.search ).toBe( '' );
	} );
} );
