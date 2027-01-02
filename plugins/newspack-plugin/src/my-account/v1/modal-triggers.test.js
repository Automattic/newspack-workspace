afterEach( () => {
	document.addEventListener.mock?.calls.forEach( ( [ type, listener, options ] ) => document.removeEventListener( type, listener, options ) );
	jest.restoreAllMocks();
} );

const load = () => {
	jest.spyOn( document, 'addEventListener' );
	document.body.innerHTML = `
		<button type="button" data-newspack-my-account-modal="subscribe-picker">See plans</button>
		<dialog id="newspack-my-account__subscribe-picker" data-state="closed"></dialog>
		<button type="button" data-newspack-gift-modal="gift-picker">Choose a plan</button>
		<dialog id="newspack-my-account__gift-picker" data-state="closed"></dialog>
		<button type="button" data-newspack-my-account-modal="missing">Nothing</button>
	`;
	let module;
	jest.isolateModules( () => {
		module = require( './modal-triggers' );
	} );
	return module;
};
const state = id => document.getElementById( `newspack-my-account__${ id }` ).getAttribute( 'data-state' );

describe( 'My Account modal triggers', () => {
	it( 'opens the dialog a button names', () => {
		load();
		document.querySelector( '[data-newspack-my-account-modal="subscribe-picker"]' ).click();

		expect( state( 'subscribe-picker' ) ).toBe( 'open' );
		expect( state( 'gift-picker' ) ).toBe( 'closed' );
	} );

	it( 'still opens a dialog named by the gift attribute', () => {
		load();
		document.querySelector( '[data-newspack-gift-modal]' ).click();

		expect( state( 'gift-picker' ) ).toBe( 'open' );
	} );

	it( 'leaves a button alone when its dialog is missing', () => {
		load();
		const event = new MouseEvent( 'click', { bubbles: true, cancelable: true } );
		document.querySelector( '[data-newspack-my-account-modal="missing"]' ).dispatchEvent( event );

		expect( event.defaultPrevented ).toBe( false );
	} );

	it( 'finds a trigger by either attribute', () => {
		const { getModalTrigger } = load();

		expect( getModalTrigger( 'subscribe-picker' )?.textContent ).toBe( 'See plans' );
		expect( getModalTrigger( 'gift-picker' )?.textContent ).toBe( 'Choose a plan' );
	} );
} );
