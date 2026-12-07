/**
 * Change password disclosure on Account settings.
 *
 * The toggle and Cancel are links, so the row also opens and closes without
 * scripts. With scripts, they show and hide the form in place.
 */

/**
 * Run an action on click, and on Space, since a link with a button role only
 * responds to Enter by default.
 *
 * @param element Link acting as a button.
 * @param action  What it does.
 */
const onActivate = ( element: HTMLElement, action: () => void ) => {
	element.addEventListener( 'click', event => {
		event.preventDefault();
		action();
	} );
	element.addEventListener( 'keydown', event => {
		if ( ' ' === event.key ) {
			event.preventDefault();
			action();
		}
	} );
};

/**
 * Set up the disclosure inside a container.
 *
 * @param root Element holding the toggle and the form.
 */
export function setupPasswordDisclosure( root: ParentNode ): void {
	const toggle = root.querySelector< HTMLElement >( '[data-password-toggle]' );
	const formId = toggle?.getAttribute( 'aria-controls' );
	const form = formId ? root.querySelector< HTMLFormElement >( `#${ formId }` ) : null;
	if ( ! toggle || ! form ) {
		return;
	}
	const cancel = form.querySelector< HTMLElement >( '[data-password-cancel]' );

	onActivate( toggle, () => {
		form.hidden = false;
		toggle.hidden = true;
		toggle.setAttribute( 'aria-expanded', 'true' );
		form.querySelector< HTMLInputElement >( 'input:not([type="hidden"])' )?.focus();
	} );

	if ( cancel ) {
		onActivate( cancel, () => {
			form.reset();
			form.querySelectorAll( '[data-password-field-error]' ).forEach( error => error.remove() );
			form.querySelectorAll( '[aria-invalid="true"]' ).forEach( input => {
				input.removeAttribute( 'aria-invalid' );
				input.removeAttribute( 'aria-describedby' );
			} );
			form.hidden = true;
			toggle.hidden = false;
			toggle.setAttribute( 'aria-expanded', 'false' );
			toggle.focus();
		} );
	}
}
