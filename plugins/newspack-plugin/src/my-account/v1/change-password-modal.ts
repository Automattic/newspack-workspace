/**
 * Change password modal on Account settings.
 *
 * The Change password link is also the no-script way in, so with scripts it
 * opens the modal in its place. Closing the modal clears what was typed and any
 * errors, and returns focus to the link.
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

	toggle.addEventListener( 'click', event => {
		event.preventDefault();
		modal.setAttribute( 'data-state', 'open' );
	} );

	modal.addEventListener( 'closeModal', () => {
		const form = modal.querySelector< HTMLFormElement >( 'form' );
		form?.reset();
		modal.querySelectorAll( ERROR_SELECTOR ).forEach( error => error.remove() );
		modal.querySelectorAll( 'input[aria-invalid]' ).forEach( input => {
			input.removeAttribute( 'aria-invalid' );
			input.removeAttribute( 'aria-describedby' );
		} );
		modal.querySelectorAll( '[data-autofocus]' ).forEach( input => input.removeAttribute( 'data-autofocus' ) );
		const active = document.activeElement;
		if ( ! active || active === document.body || ! active.isConnected || modal.contains( active ) ) {
			toggle.focus();
		}
	} );
}
