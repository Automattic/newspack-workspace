import { domReady } from '../utils';
import { getPaymentReturnUrl, onOverlaysClose, queuePageReload } from './utils';

/**
 * After a completed checkout, return through My Account when the form came from there,
 * else reload the page.
 *
 * @param completed        Whether the checkout completed.
 * @param paymentReturnUrl The return URL My Account gave the form, if any.
 * @param orderId          The order the checkout created.
 */
function handleCheckoutClose( completed: boolean, paymentReturnUrl?: string, orderId?: number ) {
	if ( ! completed ) {
		return;
	}
	if ( paymentReturnUrl && orderId ) {
		const url = getPaymentReturnUrl( paymentReturnUrl, orderId );
		onOverlaysClose( () => {
			window.location.href = url;
		} );
		return;
	}
	queuePageReload();
}

window.newspackRAS = window.newspackRAS || [];

export default function init() {
	domReady( () => {
		const params = new URLSearchParams( window.location.search );
		const isSwitchingSubscription = params.get( 'upgrade-subscription' ) || params.get( 'switch' );

		// Remove modal query params from the URL.
		if ( params.get( 'upgrade-subscription' ) || params.get( 'tiers-modal' ) || params.get( 'switch' ) ) {
			const newParams = new URLSearchParams( params );
			newParams.delete( 'upgrade-subscription' );
			newParams.delete( 'tiers-modal' );
			newParams.delete( 'switch' );
			const newQueryString = newParams.toString() ? '?' + newParams.toString() : '';
			window.history.replaceState( {}, '', window.location.pathname + newQueryString );
		}

		// Handle authentication flow for switching subscriptions.
		window.newspackRAS.push( ras => {
			const reader = ras.getReader();
			if ( isSwitchingSubscription && ! reader?.authenticated ) {
				ras.openAuthModal!( {
					labels: {
						signin: {
							title: window.newspack_reader_activation_labels.sign_in_to_upgrade,
						},
						register: {
							title: window.newspack_reader_activation_labels.register_to_upgrade,
						},
					},
					skipSuccess: true,
					skipNewslettersSignup: true,
					closeOnSuccess: false,
					onSuccess: () => {
						window.location.href = window.location.pathname + '?' + params.toString();
					},
				} );
			}
		} );

		const forms = document.querySelectorAll< HTMLFormElement >( '.newspack__subscription-tiers__form' );
		if ( ! forms.length ) {
			return;
		}

		[ ...forms ].forEach( form => {
			const modal = form.closest( '.newspack-ui__modal-container' );
			const submitButton = form.querySelector< HTMLButtonElement >( 'button[type="submit"]' );
			const isNYP = form.classList.contains( 'nyp' );
			const originalSubmitButtonText = submitButton!.textContent;

			let isFormValid = false;

			// Seat bounds belong to the tier being bought, and each tier's radio
			// publishes its own. The single seats field follows whichever one is
			// checked: shown and bounded for a per-seat tier, hidden and disabled
			// otherwise — and a disabled input submits nothing, so a flat tier sends no
			// seat count at all. Without that, its price would be billed per seat.
			const seatsField = form.querySelector< HTMLElement >( '.newspack__subscription-tiers__seats' );
			// By name, not by id: one page can hold several switch modals, each with
			// its own seats field, and the id is unique per form for that reason.
			const seatsInput = seatsField?.querySelector< HTMLInputElement >( 'input[name="quantity"]' );
			let seatsTierId: string | null = null;
			const syncSeatsToTier = () => {
				if ( ! seatsField || ! seatsInput ) {
					return;
				}
				const tier = form.querySelector< HTMLInputElement >( 'input[name="product_id"]:checked' );
				const tierChanged = ( tier?.value || '' ) !== seatsTierId;
				seatsTierId = tier?.value || '';
				if ( ! tier?.dataset.perSeat ) {
					seatsField.hidden = true;
					seatsInput.disabled = true;
					return;
				}
				seatsField.hidden = false;
				seatsInput.disabled = false;
				// The plan's own minimum, raised to the seats already in use: a group can
				// never shrink below the people in it, and the server refuses it either
				// way. The floor belongs to the group, so it survives a tier change.
				const floor = parseInt( seatsField.dataset.seatsFloor as string, 10 ) || 0;
				const min = Math.max( parseInt( tier.dataset.seatsMin as string, 10 ) || 1, floor );
				const max = parseInt( tier.dataset.seatsMax as string, 10 ) || 0;
				seatsInput.min = String( min );
				if ( max > 0 ) {
					seatsInput.max = String( max );
				} else {
					seatsInput.removeAttribute( 'max' );
				}
				// Only a tier change may rewrite the value: clamping on every keystroke
				// would fight the reader as they type. A count the newly chosen tier
				// can't sell would otherwise only be rejected server-side.
				const value = parseInt( seatsInput.value, 10 );
				if ( ! tierChanged || Number.isNaN( value ) ) {
					return;
				}
				if ( value < min ) {
					seatsInput.value = String( min );
				} else if ( max > 0 && value > max ) {
					seatsInput.value = String( max );
				}
			};

			const attachInputListeners = () => {
				const inputs = form.querySelectorAll( 'input[type="radio"], input[type="number"], select' );
				inputs.forEach( input => {
					input.addEventListener( 'input', handleChange );
					input.addEventListener( 'change', handleChange );
				} );
				handleChange();
			};

			const handleChange = () => {
				// Update submit label.
				if ( isNYP ) {
					const amountInput = form.querySelector< HTMLInputElement >( '#nyp_amount' );
					if ( amountInput?.value ) {
						const amountText = parseFloat( amountInput.value ).toLocaleString( document.documentElement.lang, {
							style: 'currency',
							currency: amountInput.dataset.currency,
							currencyDisplay: 'narrowSymbol',
						} );
						submitButton!.textContent = originalSubmitButtonText + ': ' + amountText + ' / ' + amountInput.dataset.frequency;
					} else {
						submitButton!.textContent = originalSubmitButtonText;
					}
				}

				// Validate inputs.
				if ( isNYP ) {
					const amountInput = form.querySelector< HTMLInputElement >( '#nyp_amount.current' );
					// Compare numerically in minor units, matching the server-side guard:
					// a string comparison would treat "10.00" over an original "10" as a
					// change and let the submission through only to be rejected later.
					// The factor is sized by the store's price decimals (passed from
					// wc_get_price_decimals(), like the server side) so zero- and
					// three-decimal currencies keep a correct smallest step.
					const decimals = parseInt( amountInput?.dataset.priceDecimals as string, 10 );
					const factor = Math.pow( 10, Number.isNaN( decimals ) ? 2 : decimals );
					const toCents = ( value: string ) => Math.round( parseFloat( value ) * factor );
					if (
						amountInput &&
						( ! amountInput.value || toCents( amountInput.value ) === toCents( amountInput.dataset.originalValue as string ) )
					) {
						form.querySelector< HTMLButtonElement >( 'button[type="submit"]' )!.disabled = true;
						isFormValid = false;
					} else {
						form.querySelector< HTMLButtonElement >( 'button[type="submit"]' )!.disabled = false;
						isFormValid = true;
					}
				} else {
					syncSeatsToTier();
					// Buying more or fewer seats on the tier the reader already has is a
					// real change, so it can't count as re-selecting the same plan. A
					// disabled or empty field is not a change: like the amount above, it
					// would only be rejected server-side.
					const seats = seatsInput && ! seatsInput.disabled ? seatsInput : null;
					const seatsValue = seats ? parseInt( seats.value, 10 ) : NaN;
					const seatsChanged =
						! Number.isNaN( seatsValue ) &&
						!! seats!.dataset.originalValue &&
						seatsValue !== parseInt( seats!.dataset.originalValue as string, 10 );
					const selected = form.querySelector( '.current input[type="radio"]:checked' );
					const isNoOp = !! selected && ! seatsChanged;
					form.querySelector< HTMLButtonElement >( 'button[type="submit"]' )!.disabled = isNoOp;
					isFormValid = ! isNoOp;
				}
			};

			const control = form.querySelector( '.newspack-ui__segmented-control' );
			if ( control ) {
				control.addEventListener( 'content-selected', attachInputListeners );
			}
			attachInputListeners();

			handleChange();

			form.addEventListener( 'submit', ev => {
				if ( ! isFormValid ) {
					ev.preventDefault();
					return;
				}

				// Bail if this is a variation modal from the Checkout Button block,
				// as it has its own form submission logic.
				if ( modal?.classList.contains( 'newspack-blocks__modal-variation' ) ) {
					return;
				}
				// Bail if the modal checkout API is not available.
				if ( ! window.newspackOpenModalCheckout ) {
					return;
				}
				ev.preventDefault();
				let completed = false;
				let orderId: number | undefined;
				const formData = new FormData( form );
				modal?.setAttribute( 'data-state', 'closed' );
				const url = new URL( form.action );
				for ( const param of formData.entries() ) {
					url.searchParams.append( param[ 0 ], param[ 1 ] as string );
				}
				const openCheckout = () =>
					window.newspackOpenModalCheckout!( {
						url: url.toString(),
						title: form.dataset.title,
						onCheckoutComplete: ( data?: unknown ) => {
							completed = true;
							orderId = ( data as { order_id?: number } | undefined )?.order_id;
						},
						onClose: () => handleCheckoutClose( completed, form.dataset.paymentReturnUrl, orderId ),
					} );
				// A tier bills on a schedule, so checkout requires an account and turns away
				// an email that already has one. A logged-out reader signs in or registers
				// first, as the Checkout Button's own forms ask.
				if ( ! window.newspackReaderActivation ) {
					openCheckout();
					return;
				}
				window.newspackRAS.push( ras => {
					if ( ras.getReader()?.authenticated || ! ras.openAuthModal ) {
						openCheckout();
						return;
					}
					// A reader who signs in from an emailed link comes back on a new page load,
					// where onSuccess never runs; the saved checkout is what reopens it there.
					ras.setPendingCheckout?.( url.toString() );
					ras.openAuthModal( {
						skipSuccess: true,
						skipNewslettersSignup: true,
						// Paying verifies the reader, so a new one goes straight on to checkout.
						skipVerification: true,
						onSuccess: openCheckout,
						onDismiss: () => {
							ras.setPendingCheckout?.();
							modal?.setAttribute( 'data-state', 'open' );
						},
					} );
				} );
			} );

			const signinLink = form.querySelector( '.signin-link' );
			if ( signinLink ) {
				signinLink.addEventListener( 'click', ev => {
					ev.preventDefault();
					if ( modal ) {
						modal.setAttribute( 'data-state', 'closed' );
					}
					window.newspackRAS.push( ras => {
						ras.openAuthModal!( {
							skipSuccess: true,
							skipNewslettersSignup: true,
							onSuccess: () => {
								// Append the 'tiers-modal' query param to the URL.
								const urlParams = new URLSearchParams( window.location.search );
								urlParams.set( 'tiers-modal', form.dataset.productId || '' );
								if ( isSwitchingSubscription ) {
									urlParams.set( 'switch', '1' );
								}
								window.location.href = window.location.pathname + '?' + urlParams.toString();
							},
							onDismiss: () => {
								if ( modal ) {
									modal.setAttribute( 'data-state', 'open' );
								}
							},
						} );
					} );
				} );
			}
		} );
	} );
}
