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
			<button type="button" data-newspack-my-account-modal="gift-picker">Choose a plan</button>
			<table><tbody>${ rows }</tbody></table>
		</section>
	`;
	const flush = () => new Promise( resolve => setTimeout( resolve, 0 ) );

	const GIFT = '<div class="modal-checkout-thankyou modal-checkout-thankyou--gift"></div>';
	const response = rows => ( {
		ok: true,
		text: () => Promise.resolve( `<html><body>${ section( rows ) }</body></html>` ),
	} );

	const setup = ( { complete = true, thankYou = GIFT } = {} ) => {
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
		container.checkoutComplete = complete;
		container.innerHTML = thankYou;
		frame.contentDocument.body.appendChild( container );
		frame.dispatchEvent( new Event( 'load' ) );
		return container;
	};
	const giveText = () => document.querySelector( '.newspack-my-account__subscriptions--give' ).textContent;

	afterEach( () => {
		delete global.fetch;
	} );

	it( 'replaces the section when the page loads with a completed gift checkout', async () => {
		global.fetch = jest.fn().mockResolvedValue( response( '<tr><td>New gift</td></tr>' ) );
		setup();
		await flush();

		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		expect( giveText() ).toContain( 'New gift' );
		expect( giveText() ).not.toContain( 'Old gift' );
	} );

	it( 'replaces the section when the gift thank-you appears and the checkout completes later', async () => {
		global.fetch = jest.fn().mockResolvedValue( response( '<tr><td>New gift</td></tr>' ) );
		const container = setup( { complete: false, thankYou: '' } );
		container.innerHTML = GIFT;
		container.dispatchEvent( new CustomEvent( 'checkout-complete' ) );
		await flush();

		expect( giveText() ).toContain( 'New gift' );
	} );

	it( 'does not fetch after a completed checkout that is not a gift', async () => {
		global.fetch = jest.fn();
		const container = setup( { thankYou: '<div class="modal-checkout-thankyou"></div>' } );
		container.dispatchEvent( new CustomEvent( 'checkout-complete' ) );
		await flush();

		expect( global.fetch ).not.toHaveBeenCalled();
	} );

	it( 'still opens the plan picker from a trigger in the replaced markup', async () => {
		global.fetch = jest.fn().mockResolvedValue( response( '<tr><td>New gift</td></tr>' ) );
		setup();
		await flush();
		document.querySelector( '[data-newspack-my-account-modal]' ).click();

		expect( document.getElementById( 'newspack-my-account__gift-picker' ).getAttribute( 'data-state' ) ).toBe( 'open' );
	} );

	it( 'leaves the section as it was when the response is not ok', async () => {
		global.fetch = jest.fn().mockResolvedValue( { ...response( '<tr><td>New gift</td></tr>' ), ok: false } );
		setup();
		await flush();

		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		expect( giveText() ).toContain( 'Old gift' );
		expect( giveText() ).not.toContain( 'New gift' );
	} );
} );

describe( 'copying a gift link', () => {
	const flush = () => new Promise( resolve => setTimeout( resolve, 0 ) );
	const render = () => {
		document.body.innerHTML = `
			<div>
				<button type="button" data-newspack-gift-link="https://example.test/gift?k=1" data-copied-text="Link copied." data-copy-failed-text="We couldn't copy the link.">Copy gift link</button>
				<div class="newspack-my-account__gift-link-fallback" hidden><input type="text" readonly></div>
			</div>
		`;
		jest.isolateModules( () => {
			require( './gift-subscriptions' );
		} );
	};
	let createNotice;

	beforeEach( () => {
		window.history.replaceState( null, '', '/my-account/subscriptions/' );
		createNotice = jest.fn();
		global.newspackUI = { notices: { createNotice } };
	} );

	afterEach( () => {
		delete global.newspackUI;
		delete navigator.clipboard;
	} );

	it( 'writes the link to the clipboard and announces it', async () => {
		const writeText = jest.fn().mockResolvedValue( undefined );
		Object.defineProperty( navigator, 'clipboard', { value: { writeText }, configurable: true } );
		render();

		document.querySelector( '[data-newspack-gift-link]' ).click();
		await flush();

		expect( writeText ).toHaveBeenCalledWith( 'https://example.test/gift?k=1' );
		expect( createNotice ).toHaveBeenCalledWith( 'Link copied.', 'success' );
		expect( document.querySelector( '.newspack-my-account__gift-link-fallback' ).hidden ).toBe( true );
	} );

	it( 'shows the link in a field when the browser cannot copy it', async () => {
		Object.defineProperty( navigator, 'clipboard', {
			value: { writeText: jest.fn().mockRejectedValue( new Error( 'denied' ) ) },
			configurable: true,
		} );
		render();

		document.querySelector( '[data-newspack-gift-link]' ).click();
		await flush();

		const field = document.querySelector( '.newspack-my-account__gift-link-fallback input' );
		const wrapper = document.querySelector( '.newspack-my-account__gift-link-fallback' );
		expect( createNotice ).toHaveBeenCalledWith( "We couldn't copy the link.", 'error' );
		expect( wrapper.hidden ).toBe( false );
		expect( field.value ).toBe( 'https://example.test/gift?k=1' );
	} );
} );
