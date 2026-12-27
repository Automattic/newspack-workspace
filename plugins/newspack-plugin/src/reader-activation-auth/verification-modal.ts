/* globals newspack_ras_config, newspack_reader_activation_labels */

/**
 * Internal dependencies.
 */
import { sendVerificationOTP } from './inline-verification';
import { isButtonLoading, setButtonLoading } from '../utils';

/**
 * Helpers for the post-registration verification modal rendered in wp_footer
 * by Reader_Activation::render_verification_modal().
 */

const MODAL_ID = 'newspack-my-account__newspack-reader-verification';

/**
 * Module-level handle on the current invocation's AbortController so a later
 * openVerificationModal() call can drop the previous invocation's listeners
 * before attaching its own. Without this, repeated calls would stack click and
 * closeModal handlers on the same DOM nodes — clicking "Send code" would fire
 * one POST per stacked handler.
 *
 * @type {AbortController|null}
 */
let currentController: AbortController | null = null;

/**
 * Open the post-registration verification modal.
 *
 * @param {Object}   config
 * @param {string}   config.email             Email to display in the modal copy.
 * @param {string}   config.verificationNonce Nonce authorizing the OTP request (typically the fresh nonce returned by the register response).
 * @param {boolean}  [config.newAccount]      Whether the email has just become a new account. Shows the note that tells a
 *                                            reader who already subscribes with another email to sign in with that one.
 * @param {Function} [config.setOTPTimer]     Called when the OTP send succeeds, to mark the OTP timer. Typically `readerActivation.setOTPTimer`. When omitted the helper is a no-op for timing.
 * @param {Function} [config.onSendCode]      Called once the OTP request succeeds, after the modal closes.
 * @param {Function} [config.onDismiss]       Called when the modal closes without a successful OTP request.
 *
 * @return {boolean} Whether the modal was found and opened.
 */
export function openVerificationModal( config: NewspackVerificationModalConfig = {} ) {
	const modal = document.getElementById( MODAL_ID );
	const sendOtpButton = modal?.querySelector< HTMLButtonElement >( '[data-send-otp]' );
	if ( ! modal || ! sendOtpButton ) {
		if ( typeof config.onDismiss === 'function' ) {
			config.onDismiss();
		}
		return false;
	}

	// Abort any listeners attached by a previous openVerificationModal() call so the
	// "Send code" button can't fan out multiple POSTs and so dismiss handlers don't
	// fire for stale invocations.
	if ( currentController ) {
		currentController.abort();
	}
	const controller = new AbortController();
	currentController = controller;
	const { signal } = controller;

	const emailNode = modal.querySelector( '.email-address' );
	if ( emailNode && config.email ) {
		emailNode.textContent = config.email;
	}

	// Every opener shares this element, so each open sets the note and the description, and clears the error.
	const newAccountNote = modal.querySelector< HTMLElement >( '[data-new-account-note]' );
	if ( newAccountNote ) {
		newAccountNote.hidden = ! config.newAccount;
	}

	// A screen reader reads the description when the dialog opens. A hidden element still counts once it
	// is referenced, so the note joins only on an open that shows it.
	const lead = modal.querySelector< HTMLElement >( '[data-verification-lead]' );
	const describedBy = [ lead?.id, newAccountNote && ! newAccountNote.hidden ? newAccountNote.id : '' ].filter( Boolean ).join( ' ' );
	if ( describedBy ) {
		modal.setAttribute( 'aria-describedby', describedBy );
	} else {
		modal.removeAttribute( 'aria-describedby' );
	}

	const errorParagraph = modal.querySelector< HTMLElement >( '[data-error-target]' );
	if ( errorParagraph ) {
		errorParagraph.textContent = '';
		errorParagraph.hidden = true;
	}

	let codeSent = false;
	const releaseController = () => {
		if ( currentController && currentController.signal === signal ) {
			currentController = null;
		}
	};

	function handleSendClick() {
		if ( isButtonLoading( sendOtpButton! ) ) {
			return;
		}
		setButtonLoading( sendOtpButton!, true );
		sendVerificationOTP( { url: newspack_ras_config.verification_url, nonce: config.verificationNonce } )
			.then( () => {
				codeSent = true;
				if ( typeof config.setOTPTimer === 'function' ) {
					config.setOTPTimer();
				}
				modal!.setAttribute( 'data-state', 'closed' );
				currentController?.abort();
				releaseController();
				if ( typeof config.onSendCode === 'function' ) {
					config.onSendCode();
				}
			} )
			.catch( error => {
				setButtonLoading( sendOtpButton!, false );
				sendOtpButton!.textContent = sendOtpButton!.textContent!.trim();
				const errorP = modal!.querySelector< HTMLElement >( '[data-error-target]' );
				if ( ! errorP ) {
					return;
				}
				// The server's own wording wherever there is one — the refusal readers
				// actually hit is the one-minute resend limit, which has to read as "a code
				// is already on its way" rather than as a failure.
				const message = error?.isServerMessage ? error.message : newspack_reader_activation_labels?.verification_error || '';
				if ( ! message ) {
					return;
				}
				// A status region announces text written into it once it is on the page, so the paragraph
				// shows empty first and takes the message a moment later.
				errorP.textContent = '';
				errorP.hidden = false;
				window.setTimeout( () => {
					errorP.textContent = message;
				}, 100 );
			} );
	}

	function handleClose() {
		if ( codeSent ) {
			return;
		}
		// The modal element stays in the page and is closed again whenever another script
		// closes every modal at once, as modal checkout does when a purchase completes. Stop
		// listening after the first dismissal so onDismiss, and the flow waiting on it, runs once.
		controller.abort();
		releaseController();
		if ( typeof config.onDismiss === 'function' ) {
			config.onDismiss();
		}
	}

	setButtonLoading( sendOtpButton, false );
	sendOtpButton.addEventListener( 'click', handleSendClick, { signal } );
	modal.addEventListener( 'closeModal', handleClose, { signal } );

	modal.setAttribute( 'data-state', 'open' );
	return true;
}
