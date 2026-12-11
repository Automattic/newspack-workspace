/**
 * A Checkout Button form can name its checkout's modal title, as a gift button does,
 * so a gift bought from the block is titled like one bought from My Account. Every
 * other button keeps the default title, even after a titled checkout.
 */

const button = ( title = '' ) => `
	<div class="wp-block-newspack-blocks-checkout-button">
		<form${ title ? ` data-title="${ title }"` : '' } data-checkout='{"product_id":"12"}'>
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
	${ button( 'Give a subscription' ) }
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
	 * @param {HTMLFormElement} form The button's form.
	 *
	 * @return {Promise<string>} The modal title once the checkout shows.
	 */
	async function checkoutFrom( form ) {
		form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		const iframe = checkout.querySelector( 'iframe' );
		const doc = iframe.contentDocument;
		doc.open();
		doc.write( '<html><body><div id="newspack_modal_checkout_container"><input id="billing_first_name" /></div></body></html>' );
		doc.close();
		Object.defineProperty( doc, 'URL', { configurable: true, value: `http://localhost/checkout/?load=${ ++loads }` } );
		iframe.contentWindow.Element.prototype.getClientRects = () => [ {} ];
		await new Promise( resolve => setTimeout( resolve, 100 ) );
		doc.getElementById( 'newspack_modal_checkout_container' ).dispatchEvent( new CustomEvent( 'checkout-ready' ) );
		return checkout.querySelector( '.newspack-ui__modal__header h2' ).innerText;
	}

	it( 'titles a gift checkout with the title its form carries, and a regular one after it with the default', async () => {
		const [ giftForm, regularForm ] = document.querySelectorAll( '.wp-block-newspack-blocks-checkout-button form' );

		expect( await checkoutFrom( giftForm ) ).toBe( 'Give a subscription' );
		window.newspackCloseModalCheckout();
		expect( await checkoutFrom( regularForm ) ).toBe( 'Complete your transaction' );
	} );
} );
