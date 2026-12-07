/**
 * Internal dependencies
 */
import { setupPasswordDisclosure } from './password-disclosure';

const render = ( { open = false } = {} ) => {
	document.body.innerHTML = `
		<section id="account-password">
			<div>
				<h2>Password</h2>
				<a href="/account/?change-password=1#account-password" role="button" aria-expanded="${ open }" aria-controls="newspack-my-account__password-form" data-password-toggle ${
					open ? 'hidden' : ''
				}>Change password</a>
			</div>
			<form id="newspack-my-account__password-form" ${ open ? '' : 'hidden' }>
				<input type="password" id="current_password" />
				<input type="password" id="password_1" />
				<input type="hidden" name="action" value="newspack_my_account_reset_password" />
				<button type="submit">Save password</button>
				<a href="/account/#account-password" role="button" data-password-cancel>Cancel</a>
			</form>
		</section>
	`;
	const section = document.getElementById( 'account-password' );
	setupPasswordDisclosure( section );
	return {
		toggle: section.querySelector( '[data-password-toggle]' ),
		form: section.querySelector( 'form' ),
		cancel: section.querySelector( '[data-password-cancel]' ),
	};
};

const click = element => {
	const event = new MouseEvent( 'click', { bubbles: true, cancelable: true } );
	element.dispatchEvent( event );
	return event;
};

const pressSpace = element => {
	const event = new KeyboardEvent( 'keydown', { key: ' ', bubbles: true, cancelable: true } );
	element.dispatchEvent( event );
	return event;
};

describe( 'setupPasswordDisclosure', () => {
	it( 'opens the form in place and moves focus to the first field', () => {
		const { toggle, form } = render();
		const event = click( toggle );
		expect( event.defaultPrevented ).toBe( true );
		expect( form.hidden ).toBe( false );
		expect( toggle.hidden ).toBe( true );
		expect( toggle.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		expect( document.activeElement.id ).toBe( 'current_password' );
	} );

	it( 'opens with the Space key, as a button does', () => {
		const { toggle, form } = render();
		expect( pressSpace( toggle ).defaultPrevented ).toBe( true );
		expect( form.hidden ).toBe( false );
	} );

	it.each( [
		[ 'after opening it', false ],
		[ 'that the server rendered open after a failed save', true ],
	] )( 'closes a row %s on Cancel, clears what was typed and returns focus to the toggle', ( _, open ) => {
		const { toggle, form, cancel } = render( { open } );
		if ( ! open ) {
			click( toggle );
		}
		document.getElementById( 'current_password' ).value = 'typed';
		const event = click( cancel );
		expect( event.defaultPrevented ).toBe( true );
		expect( form.hidden ).toBe( true );
		expect( toggle.hidden ).toBe( false );
		expect( toggle.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		expect( document.getElementById( 'current_password' ).value ).toBe( '' );
		expect( document.activeElement ).toBe( toggle );
	} );

	it( 'clears the errors of a failed save on Cancel, so reopening starts clean', () => {
		const { toggle, form, cancel } = render( { open: true } );
		const input = document.getElementById( 'current_password' );
		input.setAttribute( 'aria-invalid', 'true' );
		input.setAttribute( 'aria-describedby', 'current_password-error' );
		input.insertAdjacentHTML( 'afterend', '<span id="current_password-error" data-password-field-error>That password didn’t work.</span>' );
		click( cancel );
		click( toggle );
		expect( form.querySelector( '[data-password-field-error]' ) ).toBeNull();
		expect( input.hasAttribute( 'aria-invalid' ) ).toBe( false );
		expect( input.hasAttribute( 'aria-describedby' ) ).toBe( false );
	} );

	it( 'leaves other descriptions and fields alone on Cancel', () => {
		const { cancel } = render( { open: true } );
		const input = document.getElementById( 'password_1' );
		input.setAttribute( 'aria-invalid', 'true' );
		input.setAttribute( 'aria-describedby', 'password-hint password_1-error password_1-error-2' );
		const other = document.createElement( 'input' );
		other.id = 'newsletter';
		other.setAttribute( 'aria-invalid', 'true' );
		other.setAttribute( 'aria-describedby', 'newsletter-error' );
		input.form.appendChild( other );
		const current = document.getElementById( 'current_password' );
		current.setAttribute( 'aria-describedby', 'password_1-error password_1-error-2' );
		click( cancel );
		expect( input.getAttribute( 'aria-describedby' ) ).toBe( 'password-hint' );
		expect( current.hasAttribute( 'aria-describedby' ) ).toBe( false );
		expect( input.hasAttribute( 'aria-invalid' ) ).toBe( false );
		expect( other.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( other.getAttribute( 'aria-describedby' ) ).toBe( 'newsletter-error' );
	} );

	it( 'closes with the Space key on Cancel, as a button does', () => {
		const { toggle, form, cancel } = render( { open: true } );
		expect( pressSpace( cancel ).defaultPrevented ).toBe( true );
		expect( form.hidden ).toBe( true );
		expect( document.activeElement ).toBe( toggle );
	} );
} );
