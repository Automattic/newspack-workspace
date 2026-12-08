jest.mock( './style.scss', () => ( {} ), { virtual: true } );

global.newspack_newsletters_subscribe_block = { invalid_email: 'Invalid email.' };

const renderBlock = ( attributes = '' ) => {
	document.body.innerHTML = `
		<div class="newspack-newsletters-subscribe" data-success-message="Thanks for subscribing." ${ attributes }>
			<form method="post">
				<input id="field-email" type="email" name="npe" />
				<input class="nphp" tabindex="-1" aria-hidden="true" name="email" type="email" />
				<button type="submit"><span class="submit">Subscribe</span></button>
			</form>
			<div class="newspack-newsletters-subscribe__response">
				<div class="newspack-newsletters-subscribe__icon"></div>
				<div class="newspack-newsletters-subscribe__message"></div>
			</div>
		</div>
	`;
	jest.isolateModules( () => {
		require( './view' );
	} );
	return document.querySelector( 'form' );
};

const submitSuccessfully = async form => {
	global.fetch = jest.fn( () =>
		Promise.resolve( {
			status: 200,
			json: () => Promise.resolve( { message: 'ok', newspack_newsletters_subscribed: true } ),
		} )
	);
	const email = form.querySelector( 'input[name="npe"]' );
	email.value = 'reader@example.com';
	form.npe = email;
	form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
	await new Promise( resolve => setTimeout( resolve, 0 ) );
};

describe( 'subscribe block success', () => {
	it( 'focuses the success message when no Continue button renders', async () => {
		const form = renderBlock();
		await submitSuccessfully( form );
		const message = document.querySelector( '.newspack-newsletters-subscribe__message p' );
		expect( message.textContent ).toBe( 'Thanks for subscribing.' );
		expect( document.activeElement ).toBe( message );
	} );

	it( 'focuses the Continue button and describes it with the message', async () => {
		const form = renderBlock( 'data-after-success-behavior="custom" data-after-success-url="https://example.com/"' );
		let describedByAtFocus = null;
		document.addEventListener(
			'focus',
			event => {
				describedByAtFocus = event.target.getAttribute( 'aria-describedby' );
			},
			true
		);
		await submitSuccessfully( form );
		const message = document.querySelector( '.newspack-newsletters-subscribe__message p' );
		const button = document.querySelector( '.newspack-newsletters-subscribe__continue' );
		expect( document.activeElement ).toBe( button );
		expect( button.getAttribute( 'aria-describedby' ) ).toBe( message.id );
		expect( describedByAtFocus ).toBe( message.id );
		expect( message.id ).toBe( 'field-email-message' );
	} );
} );
