/**
 * External dependencies
 */
import { DURATION_REVEAL, travelDuration } from 'newspack-motion';

/**
 * Internal dependencies
 */
import { setupPasswordDisclosure } from './password-disclosure';

const TRANSITION_TIME = 300;

jest.mock( '../../newspack-ui/js/utils', () => ( {
	...jest.requireActual( '../../newspack-ui/js/utils' ),
	getTransitionTime: () => TRANSITION_TIME,
} ) );

const render = ( { open = false } = {} ) => {
	document.body.innerHTML = `
		<section id="account-password">
			<div>
				<h2>Password</h2>
				<div>
					<a href="/account/?change-password=1#account-password" role="button" aria-expanded="${ open }" aria-controls="newspack-my-account__password-form" data-password-toggle ${
						open ? 'hidden' : ''
					}>Change password</a>
					<a href="/account/#account-password" role="button" aria-expanded="true" aria-controls="newspack-my-account__password-form" data-password-cancel ${
						open ? '' : 'hidden'
					}>Cancel</a>
				</div>
			</div>
			<form id="newspack-my-account__password-form" ${ open ? '' : 'hidden' }>
				<input type="password" id="current_password" />
				<input type="password" id="password_1" />
				<input type="hidden" name="action" value="newspack_my_account_reset_password" />
				<button type="submit">Save password</button>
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

const pressSpace = ( element, repeat = false ) => {
	const event = new KeyboardEvent( 'keydown', { key: ' ', repeat, bubbles: true, cancelable: true } );
	element.dispatchEvent( event );
	return event;
};

describe( 'setupPasswordDisclosure', () => {
	it( 'opens the form in place, puts Cancel where the toggle was and moves focus to the first field', () => {
		const { toggle, form, cancel } = render();
		expect( cancel.hidden ).toBe( true );
		const event = click( toggle );
		expect( event.defaultPrevented ).toBe( true );
		expect( form.hidden ).toBe( false );
		expect( toggle.hidden ).toBe( true );
		expect( cancel.hidden ).toBe( false );
		expect( cancel.parentElement ).toBe( toggle.parentElement );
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
		expect( cancel.hidden ).toBe( true );
		expect( toggle.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		expect( document.getElementById( 'current_password' ).value ).toBe( '' );
		expect( document.activeElement ).toBe( toggle );
	} );

	it( 'clears the errors of a failed save, so reopening starts clean', () => {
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

	it( 'ignores a held Space key, so holding it on Cancel does not reopen the form', () => {
		const { toggle, form, cancel } = render( { open: true } );
		pressSpace( cancel );
		pressSpace( toggle, true );
		expect( form.hidden ).toBe( true );
		expect( toggle.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
	} );

	it( 'closes with the Space key on Cancel, as a button does', () => {
		const { toggle, form, cancel } = render( { open: true } );
		expect( pressSpace( cancel ).defaultPrevented ).toBe( true );
		expect( form.hidden ).toBe( true );
		expect( document.activeElement ).toBe( toggle );
	} );

	describe( 'motion', () => {
		const COLLAPSE = '--newspack-my-account-password-collapse';
		const DURATION = '--newspack-my-account-password-duration';
		const FORM_HEIGHT = 433;
		const FORM_MARGIN = 24;
		const FULL = FORM_HEIGHT + FORM_MARGIN;
		const ERROR_HEIGHT = 40;

		/**
		 * Render the row with the form's measurements, and record what the script
		 * sets on the form.
		 *
		 * @param {Object} options Render options.
		 */
		const renderWithLayout = options => {
			const elements = render( options );
			const { form } = elements;
			form.getClientRects = () => ( form.hidden && ! form.dataset.passwordMotion ? [] : [ {} ] );
			form.getBoundingClientRect = () => ( {
				height: FORM_HEIGHT + ( form.querySelector( '[data-password-field-error]' ) ? ERROR_HEIGHT : 0 ),
			} );
			form.style.marginTop = `${ FORM_MARGIN }px`;
			const calls = [];
			const setProperty = form.style.setProperty.bind( form.style );
			form.style.setProperty = ( name, value ) => {
				calls.push( [ name, value ] );
				setProperty( name, value );
			};
			const values = name => calls.filter( ( [ property ] ) => property === name ).map( ( [ , value ] ) => value );
			return { ...elements, calls, values };
		};

		const flushPromises = async () => {
			for ( let i = 0; i < 5; i++ ) {
				await Promise.resolve();
			}
		};

		const mockReducedMotion = matches => {
			window.matchMedia = jest.fn().mockImplementation( query => ( { matches, media: query } ) );
		};

		beforeEach( () => {
			jest.useFakeTimers();
			mockReducedMotion( false );
		} );

		afterEach( () => {
			jest.useRealTimers();
			delete window.matchMedia;
		} );

		it( 'opens the space from closed, over the travel duration for the distance', () => {
			const { toggle, form, values } = renderWithLayout();
			click( toggle );
			const start = FULL;
			expect( values( COLLAPSE ) ).toEqual( [ `${ start }px`, '0px' ] );
			expect( values( DURATION ).pop() ).toBe( `${ travelDuration( start, DURATION_REVEAL ) }ms` );
			expect( form.dataset.passwordMotion ).toBe( 'open' );
			expect( form.hasAttribute( 'inert' ) ).toBe( false );
			expect( document.activeElement.id ).toBe( 'current_password' );

			jest.runAllTimers();
			expect( form.dataset.passwordMotion ).toBeUndefined();
			expect( form.style.getPropertyValue( COLLAPSE ) ).toBe( '' );
			expect( form.style.getPropertyValue( DURATION ) ).toBe( '' );
		} );

		it( 'closes the space over the same duration, keeping the form out of reach until it has closed', () => {
			const { toggle, form, cancel, values } = renderWithLayout();
			click( toggle );
			jest.runAllTimers();
			const opened = values( DURATION ).pop();

			click( cancel );
			expect( values( COLLAPSE ).slice( -2 ) ).toEqual( [ '0px', `${ FULL }px` ] );
			expect( values( DURATION ).pop() ).toBe( opened );
			expect( form.hidden ).toBe( true );
			expect( form.dataset.passwordMotion ).toBe( 'closed' );
			expect( form.hasAttribute( 'inert' ) ).toBe( true );
			expect( document.activeElement ).toBe( toggle );

			jest.runAllTimers();
			expect( form.dataset.passwordMotion ).toBeUndefined();
			expect( form.hasAttribute( 'inert' ) ).toBe( false );
			expect( form.hidden ).toBe( true );
		} );

		it( 'reverses from where the space is when Cancel comes partway through opening', () => {
			const { toggle, form, cancel, values } = renderWithLayout();
			click( toggle );
			const stillClosed = 200;
			form.style.marginBottom = `-${ stillClosed }px`;

			click( cancel );
			const start = stillClosed;
			expect( values( COLLAPSE ).slice( -2 ) ).toEqual( [ `${ start }px`, `${ FULL }px` ] );
			expect( values( DURATION ).pop() ).toBe( `${ travelDuration( FULL - start, DURATION_REVEAL ) }ms` );
			expect( form.dataset.passwordMotion ).toBe( 'closed' );
			expect( document.activeElement ).toBe( toggle );
		} );

		it( 'keeps a close that interrupts an open from being cut short by the open finishing', () => {
			const { toggle, form, cancel } = renderWithLayout();
			click( toggle );
			jest.advanceTimersByTime( TRANSITION_TIME - 100 );
			click( cancel );
			jest.advanceTimersByTime( 150 );
			expect( form.dataset.passwordMotion ).toBe( 'closed' );
			expect( form.hasAttribute( 'inert' ) ).toBe( true );
			expect( jest.getTimerCount() ).toBe( 1 );

			jest.runAllTimers();
			expect( form.dataset.passwordMotion ).toBeUndefined();
			expect( form.hasAttribute( 'inert' ) ).toBe( false );
		} );

		it( 'reopens from where the space is when the toggle comes back partway through closing', () => {
			const { toggle, form, cancel, values } = renderWithLayout();
			click( toggle );
			jest.runAllTimers();
			click( cancel );
			const stillClosed = 300;
			form.style.marginBottom = `-${ stillClosed }px`;

			click( toggle );
			const start = stillClosed;
			expect( values( COLLAPSE ).slice( -2 ) ).toEqual( [ `${ start }px`, '0px' ] );
			expect( values( DURATION ).pop() ).toBe( `${ travelDuration( start, DURATION_REVEAL ) }ms` );
			expect( form.dataset.passwordMotion ).toBe( 'open' );
			expect( form.hasAttribute( 'inert' ) ).toBe( false );
			expect( document.activeElement.id ).toBe( 'current_password' );
			expect( jest.getTimerCount() ).toBe( 1 );
		} );

		const failSave = () => {
			const input = document.getElementById( 'current_password' );
			input.setAttribute( 'aria-invalid', 'true' );
			input.setAttribute( 'aria-describedby', 'current_password-error' );
			input.insertAdjacentHTML( 'afterend', '<span id="current_password-error" data-password-field-error>That password didn’t work.</span>' );
			return input;
		};

		it( 'keeps the errors of a failed save while the form closes, so nothing below moves', () => {
			const { form, cancel, values } = renderWithLayout( { open: true } );
			const input = failSave();

			click( cancel );
			expect( form.querySelector( '[data-password-field-error]' ) ).not.toBeNull();
			expect( input.hasAttribute( 'aria-invalid' ) ).toBe( false );
			expect( input.hasAttribute( 'aria-describedby' ) ).toBe( false );
			expect( values( COLLAPSE ) ).toEqual( [ '0px', `${ FULL + ERROR_HEIGHT }px` ] );
		} );

		it( 'reopens from where the space is when the toggle comes back while a failed save is closing', () => {
			const { toggle, form, cancel, values } = renderWithLayout( { open: true } );
			failSave();
			click( cancel );
			const stillClosed = 300;
			form.style.marginBottom = `-${ stillClosed }px`;

			click( toggle );
			const start = stillClosed - ERROR_HEIGHT;
			expect( values( COLLAPSE ).slice( -2 ) ).toEqual( [ `${ start }px`, '0px' ] );
		} );

		it( 'keeps only the fades under reduced motion: the form closes at once and the toggle still fades in', async () => {
			mockReducedMotion( true );
			const { toggle, form, cancel, values } = renderWithLayout();
			click( toggle );
			expect( values( COLLAPSE ) ).toEqual( [ '0px', '0px' ] );
			expect( values( DURATION ).pop() ).toBe( '0s' );
			expect( form.dataset.passwordMotion ).toBe( 'open' );
			jest.runAllTimers();

			let finishFade;
			toggle.getAnimations = () => [ { animationName: 'fade', finished: new Promise( resolve => ( finishFade = resolve ) ) } ];
			click( cancel );
			expect( form.hidden ).toBe( true );
			expect( form.dataset.passwordMotion ).toBeUndefined();
			expect( form.hasAttribute( 'inert' ) ).toBe( false );
			expect( toggle.dataset.passwordMotion ).toBe( 'enter' );
			expect( document.activeElement ).toBe( toggle );

			finishFade();
			await flushPromises();
			expect( toggle.dataset.passwordMotion ).toBeUndefined();
		} );

		it( 'fades in whichever of the toggle and Cancel takes the place of the other', () => {
			const { toggle, cancel } = renderWithLayout();
			click( toggle );
			expect( cancel.dataset.passwordMotion ).toBe( 'enter' );
			expect( toggle.dataset.passwordMotion ).toBeUndefined();

			click( cancel );
			expect( toggle.dataset.passwordMotion ).toBe( 'enter' );
			expect( cancel.dataset.passwordMotion ).toBeUndefined();
		} );

		it( 'leaves a form the server rendered open still on load, and closes it from its full space', () => {
			const { form, cancel, calls, values } = renderWithLayout( { open: true } );
			expect( form.dataset.passwordMotion ).toBeUndefined();
			expect( form.hasAttribute( 'inert' ) ).toBe( false );
			expect( calls ).toEqual( [] );
			expect( jest.getTimerCount() ).toBe( 0 );

			click( cancel );
			expect( values( COLLAPSE ) ).toEqual( [ '0px', `${ FULL }px` ] );
			expect( form.dataset.passwordMotion ).toBe( 'closed' );
		} );
	} );
} );
