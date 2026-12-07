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
				<a href="/account/#account-password" data-password-cancel>Cancel</a>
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

describe( 'setupPasswordDisclosure', () => {
	it( 'returns false when the row has no disclosure', () => {
		document.body.innerHTML = '<section><a id="newspack-my-account__reset-password" href="?reset-password=1">Create a password</a></section>';
		expect( setupPasswordDisclosure( document.body ) ).toBe( false );
	} );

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
		const event = new KeyboardEvent( 'keydown', { key: ' ', bubbles: true, cancelable: true } );
		toggle.dispatchEvent( event );
		expect( event.defaultPrevented ).toBe( true );
		expect( form.hidden ).toBe( false );
	} );

	it( 'closes on Cancel, clears what was typed and returns focus to the toggle', () => {
		const { toggle, form, cancel } = render();
		click( toggle );
		document.getElementById( 'current_password' ).value = 'typed';
		const event = click( cancel );
		expect( event.defaultPrevented ).toBe( true );
		expect( form.hidden ).toBe( true );
		expect( toggle.hidden ).toBe( false );
		expect( toggle.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		expect( document.getElementById( 'current_password' ).value ).toBe( '' );
		expect( document.activeElement ).toBe( toggle );
	} );

	it( 'closes a row the server rendered open after a failed save', () => {
		const { toggle, form, cancel } = render( { open: true } );
		click( cancel );
		expect( form.hidden ).toBe( true );
		expect( toggle.hidden ).toBe( false );
		expect( document.activeElement ).toBe( toggle );
	} );
} );
