import init from './subscription-tiers-form';
import { onOverlaysClose, queuePageReload } from './utils';

jest.mock( './utils', () => ( {
	...jest.requireActual( './utils' ),
	onOverlaysClose: jest.fn(),
	queuePageReload: jest.fn(),
} ) );

/**
 * Build a tiers form the way Subscriptions_Tiers::render_form() does.
 *
 * @param {Object}  options                  Form options.
 * @param {boolean} options.flatIsCurrent    Whether the flat tier wears the "current" badge.
 * @param {boolean} options.flatIsSelected   Whether the flat tier starts out checked.
 * @param {string}  options.seatsValue       Initial seats value.
 * @param {string}  options.originalValue    Seats the reader already pays for, if any.
 * @param {number}  options.seatsFloor       Seats already in use, which the field cannot go below.
 * @param {string}  options.paymentReturnUrl The return URL My Account gives the form, if any.
 */
function renderForm( {
	flatIsCurrent = false,
	flatIsSelected = true,
	seatsValue = '3',
	originalValue = '',
	seatsFloor = 0,
	paymentReturnUrl = '',
} = {} ) {
	const hidden = flatIsSelected ? ' hidden' : '';
	const disabled = flatIsSelected ? ' disabled' : '';
	const returnAttribute = paymentReturnUrl ? ` data-payment-return-url="${ paymentReturnUrl }"` : '';
	document.body.innerHTML = `
		<form class="newspack__subscription-tiers__form"${ returnAttribute }>
			<label class="newspack-ui__input-card${ flatIsCurrent ? ' current' : '' }">
				<input type="radio" name="product_id" value="311"${ flatIsSelected ? ' checked' : '' }>
			</label>
			<label class="newspack-ui__input-card${ flatIsCurrent ? '' : ' current' }">
				<input type="radio" name="product_id" value="312"${ flatIsSelected ? '' : ' checked' } data-per-seat="1" data-seats-min="3" data-seats-max="6">
			</label>
			<p class="newspack__subscription-tiers__seats" data-seats-floor="${ seatsFloor }"${ hidden }>
				<label for="newspack-group-seats-item-554">Number of team seats</label>
				<input type="number" name="quantity" id="newspack-group-seats-item-554" step="1" min="3" value="${ seatsValue }" data-original-value="${ originalValue }"${ disabled }>
			</p>
			<button type="submit">Change subscription</button>
		</form>
	`;
	init();
	return {
		seats: document.querySelector( '.newspack__subscription-tiers__seats input[name="quantity"]' ),
		field: document.querySelector( '.newspack__subscription-tiers__seats' ),
		flat: document.querySelector( 'input[value="311"]' ),
		perSeat: document.querySelector( 'input[value="312"]' ),
		submit: document.querySelector( 'button[type="submit"]' ),
	};
}

/**
 * Check one tier's radio and fire the event the form listens for.
 *
 * @param {HTMLInputElement} radio The radio to check.
 */
function selectTier( radio ) {
	document.querySelectorAll( 'input[name="product_id"]' ).forEach( input => ( input.checked = input === radio ) );
	radio.dispatchEvent( new Event( 'change' ) );
}

describe( 'subscription tiers form seats field', () => {
	it( 'shows the field and applies the tier bounds when a per-seat tier is picked', () => {
		const { field, seats, perSeat } = renderForm();

		selectTier( perSeat );

		expect( field.hidden ).toBe( false );
		expect( seats.disabled ).toBe( false );
		expect( seats.getAttribute( 'min' ) ).toBe( '3' );
		expect( seats.getAttribute( 'max' ) ).toBe( '6' );
	} );

	it( 'hides the field again when the reader goes back to a flat tier', () => {
		const { field, seats, flat, perSeat } = renderForm();

		selectTier( perSeat );
		selectTier( flat );

		expect( field.hidden ).toBe( true );
		expect( seats.disabled ).toBe( true );
	} );

	it( 'clamps a seat count the newly chosen tier cannot sell', () => {
		const { seats, perSeat } = renderForm( { seatsValue: '9' } );

		selectTier( perSeat );

		expect( seats.value ).toBe( '6' );
	} );

	it( 'drops the max attribute for a tier with no ceiling', () => {
		const { seats, perSeat } = renderForm();
		perSeat.dataset.seatsMax = '';

		selectTier( perSeat );

		expect( seats.hasAttribute( 'max' ) ).toBe( false );
	} );

	it( 'leaves the reader mid-edit alone: typing is not clamped', () => {
		const { seats } = renderForm( { flatIsSelected: false } );

		seats.value = '1';
		seats.dispatchEvent( new Event( 'input' ) );

		expect( seats.value ).toBe( '1' );
	} );

	it( 'treats a changed seat count on the current tier as a real change', () => {
		const { seats, submit } = renderForm( {
			flatIsSelected: false,
			seatsValue: '4',
			originalValue: '4',
		} );

		// An edit that lands on the count they already pay for is not a change.
		seats.dispatchEvent( new Event( 'input' ) );
		expect( submit.disabled ).toBe( true );

		seats.value = '5';
		seats.dispatchEvent( new Event( 'input' ) );

		expect( submit.disabled ).toBe( false );
	} );

	it( 'will not let the field go below the seats already in use', () => {
		// The per-seat tier sells from 3; six people are already seated.
		const { seats, flat, perSeat } = renderForm( { flatIsSelected: false, seatsValue: '7', seatsFloor: 6 } );

		expect( seats.min ).toBe( '6' );

		// The floor belongs to the group, so a round trip through another tier and
		// back leaves it in place.
		selectTier( flat );
		selectTier( perSeat );

		expect( seats.min ).toBe( '6' );
		expect( seats.value ).toBe( '6' );
	} );
} );

describe( 'subscription tiers form checkout', () => {
	let ras;

	beforeEach( () => {
		ras = { getReader: jest.fn( () => null ), openAuthModal: jest.fn(), setPendingCheckout: jest.fn() };
		window.newspackReaderActivation = {};
		window.newspackRAS = { push: callback => callback( ras ) };
		window.newspackOpenModalCheckout = jest.fn();
	} );

	afterEach( () => {
		delete window.newspackReaderActivation;
		delete window.newspackOpenModalCheckout;
		window.newspackRAS = [];
	} );

	const submit = () => {
		const { submit: button } = renderForm();
		button.closest( 'form' ).requestSubmit( button );
	};

	it( 'asks a logged-out reader to sign in, then opens checkout', () => {
		submit();
		expect( ras.openAuthModal ).toHaveBeenCalledTimes( 1 );
		expect( ras.openAuthModal.mock.calls[ 0 ][ 0 ].skipVerification ).toBe( true );
		expect( window.newspackOpenModalCheckout ).not.toHaveBeenCalled();
		ras.openAuthModal.mock.calls[ 0 ][ 0 ].onSuccess();
		expect( window.newspackOpenModalCheckout ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'saves the checkout before sign-in, so a reader returning from an emailed link resumes it', () => {
		submit();
		const checkoutUrl = ras.setPendingCheckout.mock.calls[ 0 ][ 0 ];
		expect( new URL( checkoutUrl ).searchParams.get( 'product_id' ) ).toBe( '311' );
		// A reader who asks for a sign-in link closes the dialog to go read it, so closing keeps the checkout.
		ras.openAuthModal.mock.calls[ 0 ][ 0 ].onDismiss();
		expect( ras.setPendingCheckout ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'opens checkout straight away for a signed-in reader', () => {
		ras.getReader.mockReturnValue( { authenticated: true } );
		submit();
		expect( ras.openAuthModal ).not.toHaveBeenCalled();
		expect( window.newspackOpenModalCheckout ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'opens checkout when Audience Management is off', () => {
		delete window.newspackReaderActivation;
		submit();
		expect( ras.openAuthModal ).not.toHaveBeenCalled();
		expect( window.newspackOpenModalCheckout ).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'subscription tiers form after a completed checkout', () => {
	let checkout;

	beforeEach( () => {
		jest.clearAllMocks();
		window.newspackOpenModalCheckout = jest.fn( options => ( checkout = options ) );
	} );

	afterEach( () => {
		delete window.newspackOpenModalCheckout;
	} );

	it( 'returns through My Account to what was paid for when My Account opened the form', () => {
		const { submit } = renderForm( { paymentReturnUrl: 'https://example.test/my-account/' } );

		submit.click();
		checkout.onCheckoutComplete( { order_id: 90 } );
		checkout.onClose();

		expect( queuePageReload ).not.toHaveBeenCalled();
		expect( onOverlaysClose ).toHaveBeenCalledTimes( 1 );
		const { location } = window;
		delete window.location;
		window.location = { href: '' };
		try {
			onOverlaysClose.mock.calls[ 0 ][ 0 ]();
			expect( window.location.href ).toBe( 'https://example.test/my-account/?newspack_payment_return=90' );
		} finally {
			window.location = location;
		}
	} );

	it( 'reloads the page when the form came from anywhere else', () => {
		const { submit } = renderForm();

		submit.click();
		checkout.onCheckoutComplete( { order_id: 91 } );
		checkout.onClose();

		expect( onOverlaysClose ).not.toHaveBeenCalled();
		expect( queuePageReload ).toHaveBeenCalledTimes( 1 );
	} );
} );
