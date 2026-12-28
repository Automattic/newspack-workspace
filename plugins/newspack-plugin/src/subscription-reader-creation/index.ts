/* globals newspackSubscriptionReaderCreation */

/**
 * Adds a "Create a new reader" option under the Customer field of the
 * WooCommerce Subscriptions add/edit subscription screen.
 */

/**
 * WordPress dependencies
 */
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import './index.scss';

const BASE_CLASS = 'newspack-subscription-reader-creation';

// Error codes of the endpoint that mean the address itself was refused.
const EMAIL_ERROR_CODES = [ 'newspack_subscription_reader_invalid_email', 'newspack_subscription_reader_exists' ];

type MessageType = 'success' | 'warning' | 'error';

type CreatedReader = { id: number; text: string; email_sent: boolean };

/**
 * Create an element with a class and, optionally, text.
 */
function createElement< K extends keyof HTMLElementTagNameMap >( tag: K, className: string, text = '' ): HTMLElementTagNameMap[ K ] {
	const element = document.createElement( tag );
	element.className = className;
	element.textContent = text;
	return element;
}

/**
 * Create a labelled input. The subscription form it sits in must ignore it: it
 * has no `name`, so the form doesn't submit it, and it is a text input whatever
 * it holds, so a half-typed email can't fail the form's validation and block a save.
 */
function createField( id: string, label: string, inputMode = 'text' ): { label: HTMLLabelElement; input: HTMLInputElement } {
	const labelElement = createElement( 'label', '', label );
	labelElement.htmlFor = id;
	const input = createElement( 'input', '' );
	input.type = 'text';
	input.inputMode = inputMode;
	input.id = id;
	input.autocomplete = 'off';
	return { label: labelElement, input };
}

function init() {
	const customerSelect = document.querySelector< HTMLSelectElement >( 'select#customer_user' );
	const customerField = customerSelect?.closest( '.form-field' );
	if ( ! customerSelect || ! customerField || document.querySelector( `.${ BASE_CLASS }` ) ) {
		return;
	}
	const { path, labels } = newspackSubscriptionReaderCreation;

	const container = createElement( 'div', `${ BASE_CLASS } form-field form-field-wide` );
	const openButton = createElement( 'button', 'button-link', labels.open );
	openButton.type = 'button';

	const fields = createElement( 'div', `${ BASE_CLASS }__fields` );
	fields.hidden = true;
	fields.setAttribute( 'role', 'group' );
	fields.setAttribute( 'aria-label', labels.open );
	const email = createField( `${ BASE_CLASS }-email`, labels.email, 'email' );
	email.input.setAttribute( 'aria-required', 'true' );
	const firstName = createField( `${ BASE_CLASS }-first-name`, labels.first_name );
	const lastName = createField( `${ BASE_CLASS }-last-name`, labels.last_name );
	const inputs = [ email.input, firstName.input, lastName.input ];

	const actions = createElement( 'div', `${ BASE_CLASS }__actions` );
	const submitButton = createElement( 'button', 'button', labels.submit );
	submitButton.type = 'button';
	const cancelButton = createElement( 'button', 'button-link', labels.cancel );
	cancelButton.type = 'button';
	const spinner = createElement( 'span', 'spinner' );
	actions.append( submitButton, cancelButton, spinner );

	const help = createElement( 'p', `${ BASE_CLASS }__help description`, labels.help );
	help.id = `${ BASE_CLASS }-help`;

	// Outside the collapsible fields, so the result stays on screen once they close.
	const message = createElement( 'div', `${ BASE_CLASS }__message` );
	message.id = `${ BASE_CLASS }-message`;

	fields.append( email.label, email.input, firstName.label, firstName.input, lastName.label, lastName.input, help, actions );
	container.append( openButton, fields, message );
	customerField.after( container );

	/**
	 * Show a result and announce it. An error takes focus back to the email
	 * field, and the field points at the error when the address is what's wrong.
	 */
	const setMessage = ( text: string, type: MessageType = 'success', isEmailError = false ) => {
		const isError = type === 'error' && text !== '';
		message.textContent = text;
		message.className = `${ BASE_CLASS }__message${ text ? ` notice inline notice-${ type }` : '' }`;
		if ( isError && isEmailError ) {
			email.input.setAttribute( 'aria-invalid', 'true' );
			email.input.setAttribute( 'aria-describedby', `${ message.id } ${ help.id }` );
		} else {
			email.input.removeAttribute( 'aria-invalid' );
			email.input.setAttribute( 'aria-describedby', help.id );
		}
		if ( isError ) {
			email.input.focus();
		}
		if ( text ) {
			speak( text, isError ? 'assertive' : 'polite' );
		}
	};

	const toggle = ( isOpen: boolean ) => {
		fields.hidden = ! isOpen;
		openButton.hidden = isOpen;
		if ( isOpen ) {
			setMessage( '' );
			email.input.focus();
		} else {
			inputs.forEach( input => ( input.value = '' ) );
		}
	};

	// The request can't be taken back once sent, so nothing is editable or cancellable while it runs.
	// The subscription can't be saved either: it would save without the customer being created.
	customerSelect.form?.addEventListener( 'submit', event => {
		if ( submitButton.disabled ) {
			event.preventDefault();
		}
	} );
	const setBusy = ( isBusy: boolean ) => {
		[ submitButton, cancelButton, ...inputs ].forEach( control => ( control.disabled = isBusy ) );
		spinner.classList.toggle( 'is-active', isBusy );
		fields.setAttribute( 'aria-busy', String( isBusy ) );
	};

	const cancel = () => {
		if ( submitButton.disabled ) {
			return;
		}
		toggle( false );
		setMessage( '' );
		openButton.focus();
	};

	const createReader = async () => {
		if ( submitButton.disabled ) {
			return;
		}
		const emailValue = email.input.value.trim();
		// A coarse check to catch typos early; the server decides what a valid address is.
		if ( ! /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( emailValue ) ) {
			setMessage( labels.invalid_email, 'error', true );
			return;
		}
		setMessage( '' );
		setBusy( true );
		speak( labels.creating, 'polite' );
		try {
			const reader = await apiFetch< CreatedReader >( {
				path,
				method: 'POST',
				data: {
					email: emailValue,
					first_name: firstName.input.value.trim(),
					last_name: lastName.input.value.trim(),
				},
			} );
			setBusy( false );
			// The field's enhanced select and WooCommerce's own handlers follow the native change event.
			customerSelect.append( new Option( reader.text, String( reader.id ), true, true ) );
			customerSelect.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			toggle( false );
			if ( reader.email_sent ) {
				setMessage( labels.created );
			} else {
				setMessage( labels.created_quiet, 'warning' );
			}
			openButton.focus();
		} catch ( error ) {
			setBusy( false );
			const { message: errorMessage, code } = ( error ?? {} ) as { message?: string; code?: string };
			setMessage( errorMessage || labels.error, 'error', EMAIL_ERROR_CODES.includes( code ?? '' ) );
		}
	};

	openButton.addEventListener( 'click', () => toggle( true ) );
	cancelButton.addEventListener( 'click', cancel );
	submitButton.addEventListener( 'click', createReader );
	inputs.forEach( input =>
		input.addEventListener( 'keydown', event => {
			// Enter that confirms composed text (Japanese, Chinese, Korean input) is not a submit.
			if ( event.isComposing ) {
				return;
			}
			if ( event.key === 'Enter' ) {
				// It would otherwise submit the whole subscription form.
				event.preventDefault();
				createReader();
			} else if ( event.key === 'Escape' ) {
				cancel();
			}
		} )
	);
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}
