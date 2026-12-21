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

const renderPicker = ( { checked = [ true, false, false ], selectAll = true } = {} ) => {
	const statusLabels = JSON.stringify( [ 'No newsletters selected', '1 newsletter selected', '2 newsletters selected', '3 newsletters selected' ] );
	const buttonLabels = JSON.stringify( [ 'Subscribe', 'Subscribe to 1', 'Subscribe to 2', 'Subscribe to 3' ] );
	const rows = checked
		.map( ( isChecked, index ) => `<li><input type="checkbox" name="lists[]" value="list-${ index }" ${ isChecked ? 'checked' : '' } /></li>` )
		.join( '' );
	document.body.innerHTML = `
		<div class="newspack-newsletters-subscribe" data-success-message="Thanks.">
			<form method="post">
				<div class="newspack-newsletters-lists">
					<div class="newspack-newsletters-lists__toolbar">
						<p class="newspack-newsletters-lists__status" role="status" data-labels='${ statusLabels }'>Server text</p>
						${
							selectAll
								? '<button type="button" class="newspack-newsletters-lists__select-all newspack-newsletters-lists__select-all--pending" data-select-label="Select all" data-clear-label="Clear all">Select all</button>'
								: ''
						}
					</div>
					<ul>
						${ rows }
						<li class="is-gated"><input type="checkbox" disabled /></li>
					</ul>
				</div>
				<input id="field-email" type="email" name="npe" />
				<button type="submit" data-labels='${ buttonLabels }'><span class="submit">Subscribe</span></button>
			</form>
			<div class="newspack-newsletters-subscribe__response">
				<div class="newspack-newsletters-subscribe__message"></div>
			</div>
		</div>
	`;
	jest.isolateModules( () => {
		require( './view' );
	} );
	return {
		checkboxes: [ ...document.querySelectorAll( 'input[name="lists[]"]' ) ],
		status: document.querySelector( '.newspack-newsletters-lists__status' ),
		selectAll: document.querySelector( '.newspack-newsletters-lists__select-all' ),
		submitLabel: document.querySelector( 'button[type="submit"] .submit' ),
	};
};

describe( 'subscribe block list picker', () => {
	it( 'reveals the select all button once the script wires it up', () => {
		const { selectAll } = renderPicker();

		expect( selectAll.classList.contains( 'newspack-newsletters-lists__select-all--pending' ) ).toBe( false );
	} );

	it( 'selects every list the reader can join, then clears them', () => {
		const { checkboxes, selectAll, submitLabel, status } = renderPicker();
		const gated = document.querySelector( '.is-gated input' );

		selectAll.click();
		expect( checkboxes.every( checkbox => checkbox.checked ) ).toBe( true );
		expect( gated.checked ).toBe( false );
		expect( selectAll.textContent ).toBe( 'Clear all' );
		expect( submitLabel.textContent ).toBe( 'Subscribe to 3' );
		expect( status.textContent ).toBe( '3 newsletters selected' );

		selectAll.click();
		expect( checkboxes.some( checkbox => checkbox.checked ) ).toBe( false );
		expect( selectAll.textContent ).toBe( 'Select all' );
		expect( submitLabel.textContent ).toBe( 'Subscribe' );
		expect( status.textContent ).toBe( 'No newsletters selected' );
	} );

	it( 'follows the reader ticking lists one at a time', () => {
		const { checkboxes, selectAll, submitLabel, status } = renderPicker();

		checkboxes[ 1 ].checked = true;
		checkboxes[ 1 ].dispatchEvent( new Event( 'change' ) );
		expect( submitLabel.textContent ).toBe( 'Subscribe to 2' );
		expect( status.textContent ).toBe( '2 newsletters selected' );
		expect( selectAll.textContent ).toBe( 'Select all' );

		checkboxes[ 2 ].checked = true;
		checkboxes[ 2 ].dispatchEvent( new Event( 'change' ) );
		expect( selectAll.textContent ).toBe( 'Clear all' );
	} );

	it( 'finishes a partial selection rather than clearing it', () => {
		const { checkboxes, selectAll } = renderPicker( { checked: [ true, true, false ] } );

		selectAll.click();
		expect( checkboxes.every( checkbox => checkbox.checked ) ).toBe( true );
	} );

	it( 'keeps the count without a select all button', () => {
		const { checkboxes, submitLabel, status } = renderPicker( { selectAll: false } );

		checkboxes[ 0 ].checked = false;
		checkboxes[ 0 ].dispatchEvent( new Event( 'change' ) );
		expect( submitLabel.textContent ).toBe( 'Subscribe' );
		expect( status.textContent ).toBe( 'No newsletters selected' );
	} );
} );
