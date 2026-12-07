/**
 * Change password disclosure on Account settings.
 *
 * The toggle and Cancel are links, so the row also opens and closes without
 * scripts. With scripts, they show and hide the form in place.
 */

/**
 * Set up the disclosure inside a container.
 *
 * @param root Element holding the toggle and the form.
 * @return Whether the disclosure was found and set up.
 */
export function setupPasswordDisclosure( root: ParentNode ): boolean {
	const toggle = root.querySelector< HTMLElement >( '[data-password-toggle]' );
	const formId = toggle?.getAttribute( 'aria-controls' );
	const form = formId ? root.querySelector< HTMLFormElement >( `#${ formId }` ) : null;
	if ( ! toggle || ! form ) {
		return false;
	}
	const cancel = form.querySelector< HTMLElement >( '[data-password-cancel]' );

	const open = () => {
		form.hidden = false;
		toggle.hidden = true;
		toggle.setAttribute( 'aria-expanded', 'true' );
		form.querySelector< HTMLInputElement >( 'input:not([type="hidden"])' )?.focus();
	};

	const close = () => {
		form.reset();
		form.hidden = true;
		toggle.hidden = false;
		toggle.setAttribute( 'aria-expanded', 'false' );
		toggle.focus();
	};

	toggle.addEventListener( 'click', event => {
		event.preventDefault();
		open();
	} );
	// The toggle is a link with a button role, so Space has to activate it as well.
	toggle.addEventListener( 'keydown', event => {
		if ( ' ' === event.key ) {
			event.preventDefault();
			open();
		}
	} );
	cancel?.addEventListener( 'click', event => {
		event.preventDefault();
		close();
	} );

	return true;
}
