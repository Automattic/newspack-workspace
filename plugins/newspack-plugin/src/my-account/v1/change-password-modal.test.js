import { setupChangePasswordModal } from './change-password-modal';

const render = ( { errors = false } = {} ) => {
	document.body.innerHTML = `
		<section id="account-password">
			<a id="toggle" href="?change-password=1" data-change-password-toggle>Change password</a>
			<dialog id="newspack-my-account__change-password" data-state="${ errors ? 'open' : 'closed' }">
				<form>
					<input id="current_password" type="password" ${ errors ? 'aria-invalid="true" aria-describedby="current_password-error" data-autofocus' : '' } />
					${ errors ? '<span id="current_password-error" data-password-field-error>Wrong</span>' : '' }
				</form>
			</dialog>
		</section>`;
	const root = document.getElementById( 'account-password' );
	setupChangePasswordModal( root );
	return {
		toggle: document.getElementById( 'toggle' ),
		modal: document.getElementById( 'newspack-my-account__change-password' ),
		input: document.getElementById( 'current_password' ),
	};
};

describe( 'change password modal', () => {
	it( 'opens from the Change password link instead of following it', () => {
		const { toggle, modal } = render();
		const event = new MouseEvent( 'click', { bubbles: true, cancelable: true } );
		toggle.dispatchEvent( event );
		expect( event.defaultPrevented ).toBe( true );
		expect( modal.getAttribute( 'data-state' ) ).toBe( 'open' );
	} );

	it( 'clears typed values and errors when it closes', () => {
		const { modal, input } = render( { errors: true } );
		input.value = 'secret';
		modal.dispatchEvent( new CustomEvent( 'closeModal' ) );
		expect( input.value ).toBe( '' );
		expect( document.getElementById( 'current_password-error' ) ).toBeNull();
		expect( input.hasAttribute( 'aria-invalid' ) ).toBe( false );
		expect( input.hasAttribute( 'aria-describedby' ) ).toBe( false );
		expect( input.hasAttribute( 'data-autofocus' ) ).toBe( false );
	} );

	it( 'returns focus to the link when nothing else has it', () => {
		const { toggle, modal } = render( { errors: true } );
		modal.dispatchEvent( new CustomEvent( 'closeModal' ) );
		expect( document.activeElement ).toBe( toggle );
	} );

	it( 'returns focus to the link when it is still on a button inside the closed modal', () => {
		const { toggle, modal } = render();
		const button = document.createElement( 'button' );
		modal.querySelector( 'form' ).appendChild( button );
		button.focus();
		modal.dispatchEvent( new CustomEvent( 'closeModal' ) );
		expect( document.activeElement ).toBe( toggle );
	} );

	it( 'does nothing without the link or the modal', () => {
		document.body.innerHTML = '<section id="account-password"></section>';
		expect( () => setupChangePasswordModal( document.getElementById( 'account-password' ) ) ).not.toThrow();
	} );
} );
