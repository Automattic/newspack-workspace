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

const PASSWORD_FIELDS = [ 'current_password', 'password_1', 'password_2' ];
const ERROR_ID = new RegExp( `^(${ PASSWORD_FIELDS.join( '|' ) })-error(-\\d+)?$` );

/**
 * Remove a password input's invalid state and its references to the password
 * fields' error messages, keeping any other description it has.
 *
 * @param form Change password form.
 * @param id   Input ID.
 */
const clearFieldError = ( form: HTMLFormElement, id: string ) => {
	const input = form.querySelector< HTMLInputElement >( `#${ id }` );
	if ( ! input ) {
		return;
	}
	input.removeAttribute( 'aria-invalid' );
	const describedBy = ( input.getAttribute( 'aria-describedby' ) ?? '' ).split( /\s+/ ).filter( token => token && ! ERROR_ID.test( token ) );
	if ( describedBy.length ) {
		input.setAttribute( 'aria-describedby', describedBy.join( ' ' ) );
	} else {
		input.removeAttribute( 'aria-describedby' );
	}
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
			PASSWORD_FIELDS.forEach( id => clearFieldError( form, id ) );
			form.hidden = true;
			toggle.hidden = false;
			toggle.setAttribute( 'aria-expanded', 'false' );
			toggle.focus();
		} );
	}
}
