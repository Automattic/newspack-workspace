/* globals newspack_newsletters_subscribe_block */
/**
 * Internal dependencies
 */
import './style.scss';

/** Activity metadata echoed back by the subscribe endpoint. */
interface SubscribeMetadata {
	newspack_popup_id?: string | number;
	gate_post_id?: string | number;
	newsletters_subscription_method?: string;
	registration_method?: string;
	registered?: boolean;
	[ key: string ]: unknown;
}

/** Finalizes a subscribe request: renders the message and, on success, the activity. */
type SubscribeEndFlow = ( message: string, status?: number, wasSubscribed?: boolean, metadata?: SubscribeMetadata, isEmailError?: boolean ) => void;

/** The subscribe form, extended at runtime with `endFlow` and carrying the honeypot `npe` field. */
type SubscribeForm = HTMLFormElement & {
	endFlow: SubscribeEndFlow;
	npe?: { value?: string };
};

/** The subscribe endpoint's JSON response. */
interface SubscribeResponse {
	message?: string;
	code?: string;
	newspack_newsletters_subscribed?: boolean;
	newspack_newsletters_subscribe?: string;
	metadata?: SubscribeMetadata;
	registered?: boolean;
	verified?: boolean;
	verification_nonce?: string;
	email?: string;
}

let nonce: string | undefined;

/**
 * Specify a function to execute when the DOM is fully loaded.
 *
 * @see https://github.com/WordPress/gutenberg/blob/trunk/packages/dom-ready/
 *
 * @param {Function} callback A function to execute after the DOM is ready.
 * @return {void}
 */
function domReady( callback: () => void ) {
	if ( typeof document === 'undefined' ) {
		return;
	}
	if (
		document.readyState === 'complete' || // DOMContentLoaded + Images/Styles/etc loaded, so we call directly.
		document.readyState === 'interactive' // DOMContentLoaded fires at this point, so we call directly.
	) {
		return void callback();
	}
	// DOMContentLoaded has not fired yet, delay callback until then.
	document.addEventListener( 'DOMContentLoaded', callback );
}

/**
 * After a successful subscribe, optionally present a "Continue" button that
 * redirects the reader. This mirrors the Checkout Button block's afterSuccess
 * behavior (click-through, not auto-redirect): 'custom' goes to a publisher-set
 * URL, 'referrer' goes back to the previous page. An empty/absent behavior just
 * leaves the success message in place, as before.
 *
 * The Checkout Button implements this inside the modal-checkout iframe
 * (thankyou.php button + modal.js close handler); the subscription form has no
 * modal, so it is re-implemented natively here against the AJAX success path.
 *
 * @param {HTMLElement} container         The block container holding the data-after-success-* config.
 * @param {HTMLElement} responseContainer The success response container to append the button to.
 * @param {HTMLElement} submitButton      The original form submit button, used to copy color styling.
 * @param {string}      messageId         The id of the success message, which describes the button.
 * @return {boolean} Whether the button was rendered.
 */
function maybeRenderAfterSuccessButton(
	container: HTMLElement,
	responseContainer: HTMLElement,
	submitButton: HTMLElement,
	messageId: string
): boolean {
	const behavior = container.getAttribute( 'data-after-success-behavior' );
	if ( ! behavior ) {
		return false;
	}
	const url = container.getAttribute( 'data-after-success-url' );
	// Match the Checkout Button: a 'custom' redirect with no URL is a no-op.
	if ( 'custom' === behavior && ! url ) {
		return false;
	}
	// Idempotency guard. endFlow runs once per submit and the success branch
	// detaches the form, so this can't be reached twice today — but bail if a
	// Continue button already exists so a future control-flow change can't
	// append a duplicate.
	if ( responseContainer.querySelector( '.newspack-newsletters-subscribe__continue' ) ) {
		return false;
	}
	const label = container.getAttribute( 'data-after-success-label' ) || 'Continue';
	const button = document.createElement( 'button' );
	button.type = 'button';
	button.setAttribute( 'aria-describedby', messageId );
	button.textContent = label;
	// Inherit the form button's classes and inline color styling for full visual
	// parity (block-theme `wp-element-button`, named-palette `has-*` color classes,
	// and custom hex styles). The spinner is a child node, and `in-progress` lives
	// on the form, so the submit button carries no transient classes to strip.
	button.className = 'newspack-newsletters-subscribe__continue ' + ( submitButton?.className || 'submit-button' );
	const submitStyle = submitButton?.getAttribute( 'style' );
	if ( submitStyle ) {
		button.setAttribute( 'style', submitStyle );
	}
	button.addEventListener( 'click', () => {
		if ( 'custom' === behavior ) {
			// `behavior === 'custom'` is only reached past the guard above, which
			// returns when the URL is empty, so `url` is a non-empty string here.
			window.location.href = url!;
		} else if ( 'referrer' === behavior ) {
			goToPreviousPage();
		}
	} );
	responseContainer.appendChild( button );
	// Move focus to the new control. The success branch replaces the form, so
	// focus would otherwise be left on the now-detached submit button; since the
	// whole point of this button is to move the reader onward, focusing it helps
	// keyboard and screen-reader users act on it.
	button.focus();
	return true;
}

/**
 * Navigate to the reader's previous page for the 'referrer' behavior.
 *
 * `window.history.back()` is a no-op when there's no in-session history entry
 * (reader landed directly, opened in a new tab, or the previous entry is
 * cross-origin), leaving the reader stuck with no feedback. Prefer the
 * same-origin `document.referrer` when we have one and fall back to
 * `history.back()` otherwise.
 *
 * @return {void}
 */
function goToPreviousPage(): void {
	const referrer = document.referrer;
	if ( referrer ) {
		try {
			if ( new URL( referrer ).origin === window.location.origin ) {
				window.location.href = referrer;
				return;
			}
		} catch ( e ) {
			// Malformed referrer — fall through to history.back().
		}
	}
	window.history.back();
}

domReady( function () {
	const successEvent = new Event( 'newspack-newsletters-subscribe-success' );
	document.querySelectorAll< HTMLElement >( '.newspack-newsletters-subscribe' ).forEach( container => {
		const form = container.querySelector( 'form' ) as SubscribeForm | null;
		if ( ! form ) {
			// No form means there is nothing to wire up. Either the reader is already
			// subscribed (render_block emits the block with data-status="200" and no
			// form), or the block shows only premium lists this reader can't join.
			// By design the Continue button only appears for the reader
			// who just subscribed in this page view — a returning/already-subscribed
			// reader (including one who reloads after subscribing) sees the plain
			// success message, matching the "redirect the reader who just engaged"
			// intent. Adding it here would require SSR'ing the button in the
			// no-form render.
			return;
		}
		// These elements are always present inside a rendered form; dereferenced
		// unconditionally as in the original, so a missing one throws just the same.
		const responseContainer = container.querySelector< HTMLElement >( '.newspack-newsletters-subscribe__response' )!;
		const messageContainer = container.querySelector< HTMLElement >( '.newspack-newsletters-subscribe__message' )!;
		const emailInput = container.querySelector< HTMLInputElement >( 'input[type="email"]' )!;
		const submit = container.querySelector< HTMLButtonElement >( 'button[type="submit"]' )!;
		const spinner = document.createElement( 'span' );
		spinner.classList.add( 'spinner' );
		const messageId = `${ emailInput.id }-message`;

		const setEmailError = ( hasError: boolean ) => {
			if ( hasError ) {
				emailInput.setAttribute( 'aria-invalid', 'true' );
				emailInput.setAttribute( 'aria-describedby', messageId );
			} else {
				emailInput.removeAttribute( 'aria-invalid' );
				emailInput.removeAttribute( 'aria-describedby' );
			}
		};

		form.endFlow = (
			message: string,
			status: number = 500,
			wasSubscribed: boolean = false,
			metadata: SubscribeMetadata = {},
			isEmailError: boolean = false
		) => {
			container.setAttribute( 'data-status', String( status ) );
			const messageNode = document.createElement( 'p' );
			emailInput.readOnly = false;
			submit.removeChild( spinner );
			submit.removeAttribute( 'aria-disabled' );
			submit.removeAttribute( 'aria-busy' );
			form.classList.remove( 'in-progress' );
			messageNode.innerHTML = wasSubscribed ? container.getAttribute( 'data-success-message' )! : message;
			messageNode.className = `message status-${ status }`;
			messageNode.id = messageId;
			if ( status !== 200 ) {
				messageNode.setAttribute( 'role', 'alert' );
			}
			messageContainer.appendChild( messageNode );
			setEmailError( isEmailError );
			if ( status === 200 ) {
				container.replaceChild( responseContainer, form );
				form.dispatchEvent( successEvent );
				if ( ! maybeRenderAfterSuccessButton( container, responseContainer, submit, messageId ) ) {
					// A status message inserted along with its text is often not announced, and the form
					// that held focus is gone, so focus the message instead.
					messageNode.tabIndex = -1;
					messageNode.focus();
				}
				window.newspackRAS = window.newspackRAS || [];
				const formData = new FormData( form );
				const lists = formData.getAll( 'lists[]' );
				const baseActivity: { email: string; [ key: string ]: unknown } = { email: emailInput.value };
				if ( metadata?.newspack_popup_id ) {
					baseActivity.newspack_popup_id = metadata.newspack_popup_id;
				}
				if ( metadata?.gate_post_id ) {
					baseActivity.gate_post_id = metadata.gate_post_id;
				}
				if ( lists.length && wasSubscribed ) {
					window.newspackRAS.push( function ( ras ) {
						ras.dispatchActivity( 'newsletter_signup', {
							...baseActivity,
							lists,
							newsletters_subscription_method: metadata?.newsletters_subscription_method || 'newsletters-subscription-block',
						} );
					} );
				}
				if ( metadata?.registered ) {
					window.newspackRAS.push( function ( ras ) {
						ras.dispatchActivity( 'reader_registered', {
							...baseActivity,
							registration_method: metadata?.registration_method || 'newsletters-subscription',
						} );
					} );
				}
			}
		};
		// The button and field stay focusable while the request runs, so the busy state
		// is announced and focus stays put. A second press does nothing: cancelling the
		// click also cancels a submit from Enter in the field, before reCAPTCHA sees it.
		submit.addEventListener(
			'click',
			ev => {
				if ( form.classList.contains( 'in-progress' ) ) {
					ev.preventDefault();
					ev.stopImmediatePropagation();
				}
			},
			true
		);
		form.addEventListener( 'submit', ev => {
			ev.preventDefault();
			if ( form.classList.contains( 'in-progress' ) ) {
				return;
			}
			messageContainer.innerHTML = '';
			setEmailError( false );
			form.classList.add( 'in-progress' );
			submit.setAttribute( 'aria-disabled', 'true' );
			submit.setAttribute( 'aria-busy', 'true' );
			submit.appendChild( spinner );

			if ( ! form.npe?.value ) {
				return form.endFlow( newspack_newsletters_subscribe_block.invalid_email, 400, false, {}, true );
			}

			const body = new FormData( form );
			if ( ! body.has( 'npe' ) || ! body.get( 'npe' ) ) {
				return form.endFlow( newspack_newsletters_subscribe_block.invalid_email, 400, false, {}, true );
			}
			if ( nonce ) {
				body.set( 'newspack_newsletters_subscribe', nonce );
			}
			emailInput.readOnly = true;

			const submitSubscribe = () => {
				fetch( form.getAttribute( 'action' ) || window.location.pathname, {
					method: 'POST',
					headers: {
						Accept: 'application/json',
					},
					body,
				} ).then( res => {
					res.json().then( ( data: SubscribeResponse ) => {
						const { message, code, newspack_newsletters_subscribed: wasSubscribed, newspack_newsletters_subscribe, metadata } = data;
						nonce = newspack_newsletters_subscribe;
						// `message` is optional on the response but always present on the paths
						// that reach here; passed through unchanged, as in the original.
						form.endFlow( message!, res.status, wasSubscribed, metadata, 'invalid_email' === code );

						// Post-registration email verification. When newspack-plugin signals that the
						// freshly registered reader needs to verify, hand off to the verification modal
						// exposed on window.newspackReaderActivation. The flow:
						//   1. Verification prompt → reader clicks "Send code" or dismisses.
						//   2. On Send code: auth modal opens in OTP state (newsletters signup is skipped
						//      because the reader just subscribed via this form).
						// Degrades gracefully when running against an older newspack-plugin that doesn't
						// expose the helpers.
						if ( res.status === 200 && data?.registered && data?.verified !== true && data?.verification_nonce ) {
							window.newspackRAS = window.newspackRAS || [];
							window.newspackRAS.push( ras => {
								if ( typeof ras?.openVerificationModal !== 'function' ) {
									return;
								}
								ras.openVerificationModal( {
									email: data.email,
									verificationNonce: data.verification_nonce,
									onSendCode: () => {
										if ( typeof ras?.openAuthModal !== 'function' ) {
											return;
										}
										ras.openAuthModal( {
											skipAuthenticatedCheck: true,
											skipNewslettersSignup: true,
											backButtonClosesModal: true,
											initialState: 'otp',
											closeOnSuccess: true,
											onClose: null,
										} );
									},
								} );
							} );
						}
					} );
				} );
			};

			submitSubscribe();
		} );
	} );
} );
