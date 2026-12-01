/**
 * Profile photo: one button opens the file picker, and choosing a photo uploads it.
 * Without JavaScript the form keeps its visible file field and submit button.
 */

/**
 * Internal dependencies.
 */
import { domReady, setButtonLoading } from '../../utils';

export function enhanceAvatarForm( form: HTMLFormElement ): void {
	const input = form.querySelector< HTMLInputElement >( 'input[type="file"]' );
	const button = form.querySelector< HTMLButtonElement >( 'button[value="upload"]' );
	if ( ! input || ! button ) {
		return;
	}

	form.classList.add( 'is-enhanced' );
	input.tabIndex = -1;
	input.setAttribute( 'aria-hidden', 'true' );
	const hintId = input.getAttribute( 'aria-describedby' );
	if ( hintId ) {
		button.setAttribute( 'aria-describedby', hintId );
	}

	button.addEventListener( 'click', event => {
		event.preventDefault();
		if ( form.getAttribute( 'aria-busy' ) !== 'true' ) {
			input.click();
		}
	} );

	input.addEventListener( 'change', () => {
		if ( ! input.files?.length ) {
			return;
		}
		form.setAttribute( 'aria-busy', 'true' );
		setButtonLoading( button, true );
		const removeButton = form.querySelector< HTMLButtonElement >( 'button[value="remove"]' );
		if ( removeButton ) {
			removeButton.disabled = true;
		}
		form.requestSubmit( button );
	} );
}

domReady( () => {
	document.querySelectorAll< HTMLFormElement >( '.newspack-my-account__avatar-form' ).forEach( enhanceAvatarForm );
} );
