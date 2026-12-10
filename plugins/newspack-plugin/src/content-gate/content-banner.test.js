jest.mock( '@wordpress/dom-ready', () => callback => callback() );

const flush = () => new Promise( resolve => setTimeout( resolve, 0 ) );

describe( 'content gifting modal', () => {
	beforeAll( () => {
		document.body.innerHTML = `
			<div id="newspack-content-gifting-modal">
				<div class="newspack-ui__spinner"></div>
				<div class="newspack-content-gifting__info"></div>
				<div class="newspack-ui__notice--error"></div>
				<div class="newspack-content-gifting__link-container">
					<input id="content-gifting-url" />
					<button data-copy-button>Copy link</button>
				</div>
			</div>
			<button class="newspack-content-gifting__gift-button">Gift</button>`;
		global.newspack_content_gifting = { ajax_url: '/ajax', post_id: '1', copied_label: 'Copied', expiration_time: '3600' };
		require( './content-banner' );
	} );

	// Each click fetches a fresh link, so one modal can show an unavailable link
	// and then an available one. The available link must be clickable again.
	it( 'makes the link clickable again after an unavailable link', async () => {
		const urlInput = document.getElementById( 'content-gifting-url' );
		const giftButton = document.querySelector( '.newspack-content-gifting__gift-button' );
		global.fetch = jest
			.fn()
			.mockResolvedValueOnce( { json: () => ( { body: 'No gifts left.', url: '', key: '' } ) } )
			.mockResolvedValueOnce( { json: () => ( { body: 'Share this link.', url: 'https://example.test/?content_key=abc', key: 'abc' } ) } );

		giftButton.click();
		await flush();
		expect( urlInput.style.pointerEvents ).toBe( 'none' );

		giftButton.click();
		await flush();
		expect( urlInput.style.pointerEvents ).toBe( '' );
	} );
} );
