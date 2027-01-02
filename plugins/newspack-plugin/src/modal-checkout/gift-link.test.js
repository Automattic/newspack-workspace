import { initGiftLink } from './gift-link';

const flush = () => new Promise( resolve => setTimeout( resolve, 0 ) );

describe( 'gift link on the gift confirmation', () => {
	let createNotice;

	beforeEach( () => {
		document.body.innerHTML = `
			<div class="modal-checkout-gift-link">
				<button type="button" data-newspack-gift-link="https://example.test/gift?k=1" data-copied-text="Link copied." data-copy-failed-text="We couldn't copy the link.">Copy gift link</button>
				<div class="modal-checkout-gift-link__fallback" hidden><input type="text" readonly></div>
			</div>
		`;
		createNotice = jest.fn();
		window.newspackUI = { notices: { createNotice } };
	} );

	afterEach( () => {
		delete window.newspackUI;
		delete navigator.clipboard;
	} );

	it( 'copies the link and announces it', async () => {
		const writeText = jest.fn().mockResolvedValue( undefined );
		Object.defineProperty( navigator, 'clipboard', { value: { writeText }, configurable: true } );
		initGiftLink();

		document.querySelector( 'button' ).click();
		await flush();

		expect( writeText ).toHaveBeenCalledWith( 'https://example.test/gift?k=1' );
		expect( createNotice ).toHaveBeenCalledWith( 'Link copied.', 'success' );
	} );

	it( 'shows the link in a field when it cannot copy', async () => {
		Object.defineProperty( navigator, 'clipboard', {
			value: { writeText: jest.fn().mockRejectedValue( new Error( 'denied' ) ) },
			configurable: true,
		} );
		initGiftLink();

		document.querySelector( 'button' ).click();
		await flush();

		const field = document.querySelector( '.modal-checkout-gift-link__fallback input' );
		const wrapper = document.querySelector( '.modal-checkout-gift-link__fallback' );
		expect( createNotice ).toHaveBeenCalledWith( "We couldn't copy the link.", 'error' );
		expect( wrapper.hidden ).toBe( false );
		expect( field.value ).toBe( 'https://example.test/gift?k=1' );
	} );
} );
