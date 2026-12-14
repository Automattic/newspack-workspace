import { setupChangePasswordModal } from './change-password-modal';

const render = ( { errors = false, openOnLoad = errors } = {} ) => {
	document.body.innerHTML = `
		<section id="account-password">
			<a id="toggle" href="?change-password=1" data-change-password-toggle ${ openOnLoad ? 'data-open-on-load' : '' }>Change password</a>
			<dialog id="newspack-my-account__change-password" data-state="closed">
				<form>
					<input id="current_password" type="password" ${
						errors ? 'aria-invalid="true" aria-describedby="current_password-error password_2-error" data-autofocus' : ''
					} />
					${ errors ? '<span id="current_password-error" data-password-field-error>Wrong</span>' : '' }
					<input id="password_1" type="password" />
					<input id="password_2" type="password" ${ errors ? 'aria-invalid="true" aria-describedby="password_2-error"' : '' } />
					${ errors ? '<span id="password_2-error" data-password-field-error>No match</span>' : '' }
				</form>
			</dialog>
		</section>`;
	const root = document.getElementById( 'account-password' );
	setupChangePasswordModal( root );
	return {
		toggle: document.getElementById( 'toggle' ),
		modal: document.getElementById( 'newspack-my-account__change-password' ),
		input: document.getElementById( 'current_password' ),
		confirm: document.getElementById( 'password_2' ),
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

	it( 'says the link opens a dialog and acts as a button', () => {
		const { toggle } = render();
		expect( toggle.getAttribute( 'role' ) ).toBe( 'button' );
		expect( toggle.getAttribute( 'aria-haspopup' ) ).toBe( 'dialog' );
		expect( toggle.getAttribute( 'aria-controls' ) ).toBe( 'newspack-my-account__change-password' );
		expect( toggle.getAttribute( 'href' ) ).toBe( '?change-password=1' );
	} );

	it( 'opens on Space, as a button does', () => {
		const { toggle, modal } = render();
		const event = new KeyboardEvent( 'keydown', { key: ' ', bubbles: true, cancelable: true } );
		toggle.dispatchEvent( event );
		expect( event.defaultPrevented ).toBe( true );
		expect( modal.getAttribute( 'data-state' ) ).toBe( 'open' );
	} );

	it.each( [
		[ 'Cmd', { metaKey: true } ],
		[ 'Ctrl', { ctrlKey: true } ],
		[ 'Shift', { shiftKey: true } ],
		[ 'Alt', { altKey: true } ],
		[ 'middle', { button: 1 } ],
	] )( 'lets a %s click follow the link', ( _, init ) => {
		const { toggle, modal } = render();
		const event = new MouseEvent( 'click', { bubbles: true, cancelable: true, ...init } );
		toggle.dispatchEvent( event );
		expect( event.defaultPrevented ).toBe( false );
		expect( modal.getAttribute( 'data-state' ) ).toBe( 'closed' );
	} );

	it( 'opens on load when the page asks for it', () => {
		expect( render( { openOnLoad: true } ).modal.getAttribute( 'data-state' ) ).toBe( 'open' );
		expect( render().modal.getAttribute( 'data-state' ) ).toBe( 'closed' );
	} );

	it( 'clears typed values and errors when it closes', () => {
		const { modal, input, confirm } = render( { errors: true } );
		input.value = 'secret';
		modal.dispatchEvent( new CustomEvent( 'closeModal' ) );
		expect( input.value ).toBe( '' );
		expect( modal.querySelectorAll( '[data-password-field-error]' ) ).toHaveLength( 0 );
		for ( const field of [ input, confirm ] ) {
			expect( field.hasAttribute( 'aria-invalid' ) ).toBe( false );
			expect( field.hasAttribute( 'aria-describedby' ) ).toBe( false );
		}
		expect( input.hasAttribute( 'data-autofocus' ) ).toBe( false );
	} );

	it( 'lets the strength meter catch up with the cleared new password', () => {
		const { modal } = render();
		const password = document.getElementById( 'password_1' );
		password.value = 'weak';
		const seen = [];
		document.body.addEventListener( 'change', event => seen.push( [ event.target, event.target.value ] ) );
		modal.dispatchEvent( new CustomEvent( 'closeModal' ) );
		expect( seen ).toEqual( [ [ password, '' ] ] );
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
