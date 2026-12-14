jest.mock( './utils', () => ( {
	registerModalCheckoutButton: jest.fn(),
} ) );

beforeEach( () => {
	jest.spyOn( document, 'addEventListener' );
} );

afterEach( () => {
	document.addEventListener.mock.calls.forEach( ( [ type, listener, options ] ) => document.removeEventListener( type, listener, options ) );
	jest.restoreAllMocks();
} );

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

describe( 'give section after a completed gift checkout', () => {
	const section = rows => `
		<section class="newspack-my-account__subscriptions--give">
			<button type="button" data-newspack-gift-modal="gift-picker">Choose a plan</button>
			<table><tbody>${ rows }</tbody></table>
		</section>
	`;
	const flush = () => new Promise( resolve => setTimeout( resolve, 0 ) );

	const setup = () => {
		window.history.replaceState( null, '', '/my-account/subscriptions/' );
		document.body.innerHTML = `${ section(
			'<tr><td>Old gift</td></tr>'
		) }<dialog id="newspack-my-account__gift-picker" data-state="closed"></dialog><iframe name="newspack_modal_checkout_iframe"></iframe>`;
		jest.isolateModules( () => {
			require( './gift-subscriptions' );
		} );
		const frame = document.querySelector( 'iframe' );
		const container = frame.contentDocument.createElement( 'div' );
		container.id = 'newspack_modal_checkout_container';
		frame.contentDocument.body.appendChild( container );
		frame.dispatchEvent( new Event( 'load' ) );
		return container;
	};

	afterEach( () => {
		delete global.fetch;
	} );

	it( 'replaces the section with the fetched markup when the checkout completes', async () => {
		global.fetch = jest.fn().mockResolvedValue( {
			ok: true,
			text: () => Promise.resolve( `<html><body>${ section( '<tr><td>New gift</td></tr>' ) }</body></html>` ),
		} );
		const container = setup();

		container.dispatchEvent( new CustomEvent( 'checkout-complete' ) );
		await flush();

		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		expect( document.querySelector( '.newspack-my-account__subscriptions--give' ).textContent ).toContain( 'New gift' );
		expect( document.querySelector( '.newspack-my-account__subscriptions--give' ).textContent ).not.toContain( 'Old gift' );
	} );

	it( 'still opens the plan picker from a trigger in the replaced markup', async () => {
		global.fetch = jest.fn().mockResolvedValue( {
			ok: true,
			text: () => Promise.resolve( `<html><body>${ section( '<tr><td>New gift</td></tr>' ) }</body></html>` ),
		} );
		const container = setup();

		container.dispatchEvent( new CustomEvent( 'checkout-complete' ) );
		await flush();
		document.querySelector( '[data-newspack-gift-modal]' ).click();

		expect( document.getElementById( 'newspack-my-account__gift-picker' ).getAttribute( 'data-state' ) ).toBe( 'open' );
	} );

	it( 'leaves the section as it was when the fetch fails', async () => {
		global.fetch = jest.fn().mockRejectedValue( new Error( 'offline' ) );
		const container = setup();

		container.dispatchEvent( new CustomEvent( 'checkout-complete' ) );
		await flush();

		expect( document.querySelector( '.newspack-my-account__subscriptions--give' ).textContent ).toContain( 'Old gift' );
	} );
} );
