/**
 * A checkout whose cart holds a gift takes the gift title the checkout prints, so a
 * gift bought from a Checkout Button is titled like one bought from My Account and
 * the title always matches the checkout under it. Any other checkout keeps the
 * default title, even right after a gift.
 */

const button = () => `
	<div class="wp-block-newspack-blocks-checkout-button">
		<form data-checkout='{"product_id":"12"}'>
			<input type="hidden" name="newspack_checkout" value="1">
			<button type="submit">Buy</button>
		</form>
	</div>
`;

const PAGE = `
	<dialog id="newspack_modal_checkout" class="newspack-ui__modal-container" data-state="closed">
		<div class="newspack-ui__modal">
			<div class="newspack-ui__modal__header">
				<h2></h2>
				<button class="newspack-ui__modal__close">Close</button>
			</div>
			<div class="newspack-ui__modal__content">
				<div class="newspack-ui__spinner"></div>
			</div>
		</div>
	</dialog>
	${ button() }
	${ button() }
`;

describe( 'modal checkout title from a Checkout Button', () => {
	const nativeDialog = {};
	let checkout;
	let loads = 0;

	beforeAll( () => {
		[ 'showModal', 'close' ].forEach( method => {
			nativeDialog[ method ] = HTMLDialogElement.prototype[ method ];
		} );
		HTMLDialogElement.prototype.showModal = function () {
			this.setAttribute( 'open', '' );
		};
		HTMLDialogElement.prototype.close = function () {
			this.removeAttribute( 'open' );
		};
		document.body.innerHTML = PAGE;
		window.newspackBlocksModal = {
			newspack_class_prefix: 'newspack-ui',
			ajax_url: '/wp-admin/admin-ajax.php',
			labels: { checkout_modal_title: 'Complete your transaction', thankyou_modal_title: 'Thank you' },
			processing_payment_messages: [],
		};
		window.newspackRAS = [];
		window.fetch = jest.fn().mockResolvedValue( { ok: true } );
		jest.spyOn( console, 'warn' ).mockImplementation( () => {} );
		jest.isolateModules( () => {
			require( './modal' );
		} );
		checkout = document.getElementById( 'newspack_modal_checkout' );
	} );

	afterAll( () => {
		Object.assign( HTMLDialogElement.prototype, nativeDialog );
		delete window.fetch;
		jest.restoreAllMocks();
	} );

	afterEach( () => {
		if ( 'open' === checkout.dataset.state ) {
			window.newspackCloseModalCheckout();
		}
	} );

	/**
	 * Submit a Checkout Button form and load a checkout screen into the iframe.
	 *
	 * @param {HTMLFormElement} form      The button's form, or null when the checkout is already open.
	 * @param {string}          giftTitle The title the checkout prints when its cart holds a gift.
	 *
	 * @return {Promise<string>} The modal title once the checkout shows.
	 */
	async function checkoutFrom( form, giftTitle = '' ) {
		if ( form ) {
			form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		}
		const iframe = checkout.querySelector( 'iframe' );
		const doc = iframe.contentDocument;
		doc.open();
		const titleAttr = giftTitle ? ` data-modal-title="${ giftTitle }"` : '';
		doc.write( `<html><body><div id="newspack_modal_checkout_container"${ titleAttr }><input id="billing_first_name" /></div></body></html>` );
		doc.close();
		Object.defineProperty( doc, 'URL', { configurable: true, value: `http://localhost/checkout/?load=${ ++loads }` } );
		iframe.contentWindow.Element.prototype.getClientRects = () => [ {} ];
		await new Promise( resolve => setTimeout( resolve, 100 ) );
		doc.getElementById( 'newspack_modal_checkout_container' ).dispatchEvent( new CustomEvent( 'checkout-ready' ) );
		return checkout.querySelector( '.newspack-ui__modal__header h2' ).innerText;
	}

	it( 'titles a gift checkout with the gift title, and a regular one after it with the default', async () => {
		const [ giftForm, regularForm ] = document.querySelectorAll( '.wp-block-newspack-blocks-checkout-button form' );

		expect( await checkoutFrom( giftForm, 'Give a subscription' ) ).toBe( 'Give a subscription' );
		window.newspackCloseModalCheckout();
		expect( await checkoutFrom( regularForm ) ).toBe( 'Complete your transaction' );
	} );

	it( 'gives a regular button the default title after a gift bought from the plan picker', async () => {
		const regularForm = document.querySelectorAll( '.wp-block-newspack-blocks-checkout-button form' )[ 1 ];

		window.newspackOpenModalCheckout( { url: 'about:blank', title: 'Give a subscription' } );
		expect( await checkoutFrom( null, 'Give a subscription' ) ).toBe( 'Give a subscription' );
		window.newspackCloseModalCheckout();
		expect( await checkoutFrom( regularForm ) ).toBe( 'Complete your transaction' );
	} );

	it( 'follows "This is a gift" back to the default title when it is unticked in the same checkout', async () => {
		const regularForm = document.querySelectorAll( '.wp-block-newspack-blocks-checkout-button form' )[ 1 ];

		expect( await checkoutFrom( regularForm ) ).toBe( 'Complete your transaction' );
		expect( await checkoutFrom( null, 'Give a subscription' ) ).toBe( 'Give a subscription' );
		expect( await checkoutFrom( null ) ).toBe( 'Complete your transaction' );

		const container = checkout.querySelector( 'iframe' ).contentDocument.getElementById( 'newspack_modal_checkout_container' );
		container.dispatchEvent( new CustomEvent( 'checkout-complete' ) );
		expect( checkout.querySelector( '.newspack-ui__modal__header h2' ).innerText ).toBe( 'Complete your transaction' );
	} );

	it( 'keeps the gift title when a gift order from a Checkout Button comes back without a thank-you screen', async () => {
		const giftForm = document.querySelector( '.wp-block-newspack-blocks-checkout-button form' );

		await checkoutFrom( giftForm, 'Give a subscription' );
		const container = checkout.querySelector( 'iframe' ).contentDocument.getElementById( 'newspack_modal_checkout_container' );
		container.dispatchEvent( new CustomEvent( 'checkout-complete' ) );

		expect( checkout.querySelector( '.newspack-ui__modal__header h2' ).innerText ).toBe( 'Give a subscription' );
	} );
} );
