/**
 * Change password disclosure on Account settings.
 *
 * The toggle and Cancel are links, so the row also opens and closes without
 * scripts. With scripts, they show and hide the form in place.
 */

/**
 * External dependencies
 */
import { DURATION_REVEAL, prefersReducedMotion, travelDuration } from 'newspack-motion';

/**
 * Internal dependencies
 */
import { getTransitionTime } from '../../newspack-ui/js/utils';

const COLLAPSE = '--newspack-my-account-password-collapse';
const DURATION = '--newspack-my-account-password-duration';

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
		if ( event.repeat ) {
			return;
		}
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
 * The vertical space an element takes, margins included, or 0 when it doesn't render.
 *
 * @param element Element to measure.
 * @return Height in pixels.
 */
const spaceOf = ( element: HTMLElement | null ): number => {
	if ( ! element || ! element.getClientRects().length ) {
		return 0;
	}
	const style = window.getComputedStyle( element );
	return element.getBoundingClientRect().height + ( parseFloat( style.marginTop ) || 0 ) + ( parseFloat( style.marginBottom ) || 0 );
};

/**
 * Open and close the form's space by its height. The form keeps its full size
 * while a negative bottom margin cancels the part of its space that is closed
 * and a clip hides what sits in it, so the content below moves with the space.
 *
 * The space starts from the height the toggle row and form took before the
 * change, so the toggle leaving or returning doesn't move anything, and a
 * change partway through carries on from where the space is.
 *
 * @param form   The password form.
 * @param toggle The Change password toggle.
 * @return Functions to call before a change, which measure the row and hold the
 *         form in its closed pose, and after it, which run the motion.
 */
const createSpaceMotion = ( form: HTMLFormElement, toggle: HTMLElement ) => {
	let settleTimer: number | undefined;
	let reveals = 0;

	const revealToggle = () => {
		const reveal = ++reveals;
		toggle.dataset.passwordMotion = 'enter';
		const fades = ( toggle.getAnimations?.() ?? [] ).filter( animation => 'animationName' in animation );
		Promise.allSettled( fades.map( fade => fade.finished ) ).then( () => {
			if ( reveal === reveals ) {
				delete toggle.dataset.passwordMotion;
			}
		} );
	};

	const settle = () => {
		window.clearTimeout( settleTimer );
		delete form.dataset.passwordMotion;
		form.removeAttribute( 'inert' );
		form.style.removeProperty( COLLAPSE );
		form.style.removeProperty( DURATION );
	};

	return {
		prepare: (): number => {
			const from = spaceOf( toggle.parentElement ) + spaceOf( form );
			form.dataset.passwordMotion = 'closed';
			return from;
		},
		play: ( from: number ) => {
			window.clearTimeout( settleTimer );
			const opening = ! form.hidden;
			form.toggleAttribute( 'inert', ! opening );
			const reduce = prefersReducedMotion();
			if ( ! opening ) {
				revealToggle();
			}
			if ( ! opening && reduce ) {
				settle();
				return;
			}
			const full = form.getBoundingClientRect().height + ( parseFloat( window.getComputedStyle( form ).marginTop ) || 0 );
			const start = reduce ? 0 : Math.min( full, Math.max( 0, full - ( from - spaceOf( toggle.parentElement ) ) ) );
			const target = opening ? 0 : full;
			form.style.setProperty( DURATION, '0s' );
			form.style.setProperty( COLLAPSE, `${ start }px` );
			void form.offsetHeight;
			form.dataset.passwordMotion = opening ? 'open' : 'closed';
			form.style.setProperty( DURATION, start === target ? '0s' : `${ travelDuration( Math.abs( target - start ), DURATION_REVEAL ) }ms` );
			form.style.setProperty( COLLAPSE, `${ target }px` );
			settleTimer = window.setTimeout( settle, getTransitionTime( form ) );
		},
	};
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
	const motion = createSpaceMotion( form, toggle );

	onActivate( toggle, () => {
		const from = motion.prepare();
		form.hidden = false;
		toggle.hidden = true;
		toggle.setAttribute( 'aria-expanded', 'true' );
		motion.play( from );
		form.querySelector< HTMLInputElement >( 'input:not([type="hidden"])' )?.focus();
	} );

	if ( cancel ) {
		onActivate( cancel, () => {
			const from = motion.prepare();
			form.reset();
			form.querySelectorAll( '[data-password-field-error]' ).forEach( error => error.remove() );
			PASSWORD_FIELDS.forEach( id => clearFieldError( form, id ) );
			form.hidden = true;
			toggle.hidden = false;
			toggle.setAttribute( 'aria-expanded', 'false' );
			motion.play( from );
			toggle.focus();
		} );
	}
}
