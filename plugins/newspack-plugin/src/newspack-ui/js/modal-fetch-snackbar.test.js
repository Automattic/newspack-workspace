const nextTask = () => new Promise( resolve => setTimeout( resolve, 0 ) );

const nativeDialog = {
	showModal: HTMLDialogElement.prototype.showModal,
	show: HTMLDialogElement.prototype.show,
	close: HTMLDialogElement.prototype.close,
};

beforeAll( () => {
	HTMLDialogElement.prototype.showModal = function () {
		this.setAttribute( 'open', '' );
	};
	HTMLDialogElement.prototype.show = HTMLDialogElement.prototype.showModal;
	HTMLDialogElement.prototype.close = function () {
		this.removeAttribute( 'open' );
	};
	Element.prototype.checkVisibility = function () {
		return ! this.closest( '[inert], [hidden]' );
	};
} );

afterAll( () => {
	Object.assign( HTMLDialogElement.prototype, nativeDialog );
	delete Element.prototype.checkVisibility;
} );

afterEach( () => {
	jest.restoreAllMocks();
	delete global.fetch;
	document.body.innerHTML = '';
} );

/**
 * Render a modal whose action shows a snackbar on success, and load the modal script.
 *
 * @param {Object} overrides Fetch options to change.
 * @return {HTMLElement} The modal.
 */
function renderModal( overrides = {} ) {
	const fetchData = JSON.stringify( {
		url: 'https://example.test/wp-json/delete',
		method: 'POST',
		nonce: 'abc',
		snackbar: 'Check reader@yourgroovydomain.com for a link.',
		...overrides,
	} );
	document.body.innerHTML = `
		<dialog id="newspack-my-account__delete" class="newspack-ui__modal-container" data-state="closed">
			<div class="newspack-ui__modal">
				<header class="newspack-ui__modal__header"><h2>Delete account</h2></header>
				<section class="newspack-ui__modal__content">
					<button type="submit" id="confirm" data-fetch='${ fetchData }'><span>Delete account</span></button>
				</section>
			</div>
		</dialog>
	`;
	jest.isolateModules( () => {
		require( './modals' );
	} );
	return document.getElementById( 'newspack-my-account__delete' );
}

/**
 * Open the modal and confirm its action.
 *
 * @param {HTMLElement} modal    The modal.
 * @param {Object}      response The fetch response.
 */
async function confirm( modal, response ) {
	global.fetch = jest.fn( () => Promise.resolve( response ) );
	modal.setAttribute( 'data-state', 'open' );
	await nextTask();
	modal.querySelector( '#confirm' ).click();
	await nextTask();
	await nextTask();
	await new Promise( resolve => requestAnimationFrame( () => resolve() ) );
	await nextTask();
}

describe( 'newspack-ui modal fetch snackbar', () => {
	it( 'closes the modal and shows the snackbar when the request succeeds', async () => {
		const modal = renderModal();
		await confirm( modal, { ok: true, json: () => Promise.resolve( true ) } );

		expect( modal.dataset.state ).toBe( 'closed' );
		const notice = document.querySelector( '.newspack-ui__snackbar__item' );
		expect( notice.textContent ).toContain( 'Check reader@yourgroovydomain.com for a link.' );
	} );

	it( 'keeps the modal open and shows the error in it when the request fails', async () => {
		const modal = renderModal();
		await confirm( modal, { ok: false, json: () => Promise.resolve( { code: 'failed', message: 'Nope.', data: { status: 500 } } ) } );

		expect( modal.dataset.state ).toBe( 'open' );
		expect( modal.querySelector( '.newspack-ui__notice--error' ).textContent.trim() ).toBe( 'Nope.' );
		expect( document.querySelector( '.newspack-ui__snackbar__item' ) ).toBeNull();
	} );

	it( 'sends a GET request with its params in the URL and no body', async () => {
		const modal = renderModal( { url: 'https://example.test/?rest_route=/status', method: 'GET', params: { user_id: 7 } } );
		await confirm( modal, { ok: true, json: () => Promise.resolve( true ) } );

		const [ url, options ] = global.fetch.mock.calls[ 0 ];
		expect( new URL( url ).searchParams.get( 'rest_route' ) ).toBe( '/status' );
		expect( new URL( url ).searchParams.get( 'user_id' ) ).toBe( '7' );
		expect( options.body ).toBeUndefined();
	} );

	it( 'sends a POST request with a JSON body', async () => {
		const modal = renderModal( { body: { user_id: 7 } } );
		await confirm( modal, { ok: true, json: () => Promise.resolve( true ) } );

		expect( global.fetch.mock.calls[ 0 ][ 1 ].body ).toBe( '{"user_id":7}' );
	} );
} );
