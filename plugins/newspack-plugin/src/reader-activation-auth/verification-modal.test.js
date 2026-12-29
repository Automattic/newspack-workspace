/**
 * The verification modal hands control back to its opener once: a reader who
 * dismisses it carries on with whatever was waiting on them, such as a checkout.
 * The modal element stays in the page afterwards and is closed again whenever
 * another script closes every modal at once, so these pin that a dismissal is
 * reported for the open it belongs to and never a second time.
 */

import { openVerificationModal } from './verification-modal';
import { sendVerificationOTP } from './inline-verification';

jest.mock( './inline-verification', () => ( { sendVerificationOTP: jest.fn() } ) );

const MODAL_ID = 'newspack-my-account__newspack-reader-verification';

/**
 * Render the modal in the shape Reader_Activation::render_verification_modal() prints.
 *
 * @return {HTMLElement} The modal element.
 */
function renderModal() {
	document.body.innerHTML = `
		<div id="${ MODAL_ID }" class="newspack-ui__modal-container" data-state="closed">
			<p id="verification-lead" data-verification-lead>We'll send a verification code to <strong class="email-address"></strong>.</p>
			<p id="verification-new-account-note" data-new-account-note hidden>This is a new account.</p>
			<p data-error-target role="status" hidden></p>
			<button type="button" data-send-otp>Send code</button>
		</div>
	`;
	return document.getElementById( MODAL_ID );
}

/**
 * Close a modal the way the newspack-ui modals script reports it: the state
 * attribute is written, then a closeModal event follows. The event follows every
 * write of "closed", including one to a modal that was already closed.
 *
 * @param {HTMLElement} modal The modal element.
 */
function closeModal( modal ) {
	modal.setAttribute( 'data-state', 'closed' );
	modal.dispatchEvent( new CustomEvent( 'closeModal' ) );
}

describe( 'openVerificationModal() dismissal', () => {
	it( 'reports the dismissal once when the closed modal is closed a second time', () => {
		const modal = renderModal();
		const onDismiss = jest.fn();
		openVerificationModal( { email: 'reader@example.test', verificationNonce: 'nonce-123', onDismiss } );

		closeModal( modal );
		closeModal( modal );

		expect( onDismiss ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'reports a later dismissal to the open it belongs to', () => {
		const modal = renderModal();
		const firstDismiss = jest.fn();
		const secondDismiss = jest.fn();
		openVerificationModal( { email: 'reader@example.test', verificationNonce: 'nonce-123', onDismiss: firstDismiss } );
		closeModal( modal );

		openVerificationModal( { email: 'reader@example.test', verificationNonce: 'nonce-456', onDismiss: secondDismiss } );
		closeModal( modal );

		expect( firstDismiss ).toHaveBeenCalledTimes( 1 );
		expect( secondDismiss ).toHaveBeenCalledTimes( 1 );
	} );
} );

/**
 * One modal element serves every opener. Only the email-first sign-in form opens it
 * for an email that has just become a new account, so the note telling the reader the
 * account is new has to show for that open and be gone again for the next one.
 */
describe( 'openVerificationModal() new-account note', () => {
	it( 'shows the note only for an open that says the account is new', () => {
		const modal = renderModal();
		const newAccountNote = modal.querySelector( '[data-new-account-note]' );

		openVerificationModal( { email: 'reader@example.test', verificationNonce: 'nonce-123', newAccount: true } );
		expect( newAccountNote.hidden ).toBe( false );
		closeModal( modal );

		openVerificationModal( { email: 'reader@example.test', verificationNonce: 'nonce-456' } );
		expect( newAccountNote.hidden ).toBe( true );
	} );
} );

/**
 * A screen reader announces what describes a dialog when it opens. The line
 * naming the address always describes it. The note joins only on an open that
 * shows it, because a hidden element still counts once it is referenced.
 */
describe( 'openVerificationModal() description', () => {
	it( 'describes the dialog with the address line, and with the note only while it shows', () => {
		const modal = renderModal();

		openVerificationModal( { email: 'reader@example.test', verificationNonce: 'nonce-123', newAccount: true } );
		expect( modal.getAttribute( 'aria-describedby' ) ).toBe( 'verification-lead verification-new-account-note' );
		closeModal( modal );

		openVerificationModal( { email: 'reader@example.test', verificationNonce: 'nonce-456' } );
		expect( modal.getAttribute( 'aria-describedby' ) ).toBe( 'verification-lead' );
	} );
} );

describe( 'openVerificationModal() send error', () => {
	it( 'opens without the error a failed send left on an earlier open', () => {
		const modal = renderModal();
		const errorParagraph = modal.querySelector( '[data-error-target]' );
		openVerificationModal( { email: 'reader@example.test', verificationNonce: 'nonce-123' } );
		// The state a refused send leaves behind, such as the one-minute resend limit.
		errorParagraph.textContent = 'Please wait a minute before requesting another code.';
		errorParagraph.hidden = false;
		closeModal( modal );

		openVerificationModal( { email: 'reader@example.test', verificationNonce: 'nonce-456' } );

		expect( errorParagraph.hidden ).toBe( true );
		expect( errorParagraph.textContent ).toBe( '' );
	} );
} );

/**
 * A screen reader announces a status message only when the region holding it is
 * already on the page, so a refused send shows the empty region before writing
 * the message into it.
 */
describe( 'openVerificationModal() refused send', () => {
	it( 'shows the empty error region first, then writes the message into it', async () => {
		jest.useFakeTimers();
		sendVerificationOTP.mockRejectedValue( { isServerMessage: true, message: 'A code is already on its way.' } );
		window.newspack_ras_config = { verification_url: 'https://example.test/verify' };
		const modal = renderModal();
		const errorParagraph = modal.querySelector( '[data-error-target]' );
		openVerificationModal( { email: 'reader@example.test', verificationNonce: 'nonce-123' } );

		modal.querySelector( '[data-send-otp]' ).click();
		await Promise.resolve();
		await Promise.resolve();

		expect( errorParagraph.hidden ).toBe( false );
		expect( errorParagraph.textContent ).toBe( '' );
		jest.advanceTimersByTime( 100 );
		expect( errorParagraph.textContent ).toBe( 'A code is already on its way.' );
		jest.useRealTimers();
	} );
} );
