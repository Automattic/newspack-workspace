/**
 * Shared wiring for inline "send me a verification code" boxes — the registration
 * block's box for a logged-in unverified reader, and the content gate's
 * verification prompt. Both send the same OTP request and then hand the reader to
 * the auth modal's OTP state; only what happens after they verify differs.
 */

import { isButtonLoading, setButtonLoading } from '../utils';

/**
 * An OTP send failure. `isServerMessage` marks a rejection whose `message` is the
 * server's own localized wording and so can be shown to the reader.
 */
interface VerificationOTPError extends Error {
	isServerMessage?: boolean;
}

/**
 * Send the verification OTP email.
 *
 * @param {Object} config
 * @param {string} config.url           The admin-ajax URL to POST to.
 * @param {string} config.nonce         Nonce authorizing the OTP request.
 * @param {string} [config.redirectUrl] My Account URL the emailed link returns the reader to.
 *
 * @return {Promise<any>} Resolves with the JSON response on success, rejects on failure.
 *                        A rejection carrying `isServerMessage` has the server's own
 *                        localized wording in `message`.
 */
export function sendVerificationOTP( { url, nonce, redirectUrl }: { url?: string; nonce?: string; redirectUrl?: string } ) {
	const body = new FormData();
	body.set( 'action', 'newspack_reader_registration_verification' );
	body.set( 'nonce', nonce as string );
	if ( redirectUrl ) {
		body.set( 'redirect', redirectUrl );
	}
	return fetch( url as string, {
		method: 'POST',
		headers: { Accept: 'application/json' },
		body,
	} )
		.then( res => {
			if ( ! res.ok ) {
				throw new Error( res.statusText );
			}
			return res.json();
		} )
		.then( json => {
			// wp_send_json_error() returns HTTP 200 with { success: false }. Reject so the
			// caller's .catch() runs and the button is re-enabled, instead of advancing to
			// OTP entry for a code that was never sent.
			if ( ! json?.success ) {
				const isServerMessage = typeof json?.data === 'string' && !! json.data;
				const error: VerificationOTPError = new Error( isServerMessage ? json.data : 'Failed to send verification code.' );
				// The handler answers every refusal with a localized string, so that message
				// can be shown to the reader. An unexpected exception's message cannot, which
				// is what this flag lets the caller tell apart.
				error.isServerMessage = isServerMessage;
				throw error;
			}
			return json;
		} );
}

/**
 * Wire an inline verification box's "Send code" button.
 *
 * `onSent` may throw or return false to report that it could not take the reader
 * onward — the code is already in their inbox by then, so the box has to come back
 * to a state they can act on rather than leaving them a dead button.
 *
 * @param {HTMLElement} box                The box element.
 * @param {Object}      config
 * @param {string}      config.url         The admin-ajax URL to POST to.
 * @param {string}      config.nonce       Nonce authorizing the OTP request.
 * @param {Function}    config.onSent      Called once the code is on its way. Return false if it could not proceed.
 * @param {string}      [config.errorText] Message to show in the box when the send fails for a reason the server did not name.
 *
 * @return {boolean} Whether the box was wired.
 */
export function wireInlineVerificationBox(
	box: HTMLElement,
	{ url, nonce, onSent, errorText }: { url?: string; nonce?: string; onSent?: () => unknown; errorText?: string }
) {
	const button = box?.querySelector< HTMLButtonElement >( '[data-send-otp]' );
	// A box can be reachable from more than one script on the page; wiring it twice
	// would fire one POST per handler on a single click.
	if ( ! button || button.dataset.otpWired ) {
		return false;
	}
	button.dataset.otpWired = '1';

	// The box marks its own error element. Deriving one structurally would land on a
	// different paragraph in each of the markups that use this.
	const showError = ( error?: VerificationOTPError ) => {
		setButtonLoading( button, false );
		button.textContent = button.textContent!.trim();
		const errorEl = box.querySelector< HTMLElement >( '[data-error-target]' );
		if ( ! errorEl ) {
			return;
		}
		// The server's own wording wherever there is one. The refusal readers actually
		// hit is the one-minute resend limit, which has to read as "a code is already on
		// its way" rather than as a failure.
		const message = error?.isServerMessage ? error.message : errorText;
		if ( ! message ) {
			return;
		}
		errorEl.textContent = message;
		errorEl.hidden = false;
	};

	button.addEventListener( 'click', () => {
		if ( isButtonLoading( button ) ) {
			return;
		}
		setButtonLoading( button, true );
		sendVerificationOTP( { url, nonce } )
			.then( () => {
				if ( typeof onSent !== 'function' ) {
					return;
				}
				if ( onSent() === false ) {
					showError();
				}
			} )
			.catch( showError );
	} );
	return true;
}
