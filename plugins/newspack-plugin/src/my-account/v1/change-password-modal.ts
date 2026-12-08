/**
 * Change password modal on Account settings.
 *
 * The Change password link is also the no-script way in, so with scripts it
 * opens the modal in its place, and the modal opens on load when the page asks
 * for it. Closing the modal clears what was typed and any errors, and returns
 * focus to the link.
 */

const ERROR_SELECTOR = '[data-password-field-error]';

/**
 * Set up the modal and the link that opens it.
 *
 * @param root Element holding both.
 */
export function setupChangePasswordModal( root: ParentNode ): void {
	const toggle = root.querySelector< HTMLElement >( '[data-change-password-toggle]' );
	const modal = root.querySelector< HTMLElement >( '#newspack-my-account__change-password' );
	if ( ! toggle || ! modal ) {
		return;
	}

	const open = () => modal.setAttribute( 'data-state', 'open' );

	toggle.setAttribute( 'role', 'button' );
	toggle.setAttribute( 'aria-haspopup', 'dialog' );
	toggle.setAttribute( 'aria-controls', modal.id );

	toggle.addEventListener( 'click', event => {
		if ( event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
			return;
		}
		event.preventDefault();
		open();
	} );
	// A link with a button role only responds to Enter by default.
	toggle.addEventListener( 'keydown', event => {
		if ( ' ' !== event.key || event.repeat ) {
			return;
		}
		event.preventDefault();
		open();
	} );

	modal.addEventListener( 'closeModal', () => {
		const form = modal.querySelector< HTMLFormElement >( 'form' );
		form?.reset();
		// WooCommerce's strength meter only updates on input events, and keeps Save disabled for a weak password.
		modal.querySelector( '#password_1' )?.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		modal.querySelectorAll( ERROR_SELECTOR ).forEach( error => error.remove() );
		modal.querySelectorAll( 'input[aria-invalid], [data-autofocus][aria-describedby]' ).forEach( input => {
			input.removeAttribute( 'aria-invalid' );
			input.removeAttribute( 'aria-describedby' );
		} );
		modal.querySelectorAll( '[data-autofocus]' ).forEach( input => input.removeAttribute( 'data-autofocus' ) );
		const active = modal.ownerDocument.activeElement;
		if ( ! active || active === modal.ownerDocument.body || ! active.isConnected || modal.contains( active ) ) {
			toggle.focus();
		}
	} );

	if ( toggle.hasAttribute( 'data-open-on-load' ) ) {
		open();
	}
}
