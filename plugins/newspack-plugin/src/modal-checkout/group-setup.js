/**
 * The optional steps a group's buyer can take after checkout: name the group, then invite
 * people. Pressing Continue on the confirmation screen opens them, and finishing or skipping
 * the last one carries on with whatever Continue does without them.
 */
const q = ( root, selector ) => root.querySelector( selector );
const getNewspackUI = () => {
	// The snackbar belongs on the page behind the checkout iframe, which outlives the modal.
	const frames = [ window.parent, window ];
	for ( const frame of frames ) {
		try {
			const ui = frame.newspackUI;
			if ( typeof ui?.notices?.createNotice === 'function' ) {
				return ui;
			}
		} catch ( error ) {
			// A cross-origin parent can't be read; the next frame is tried.
		}
	}
	return window.newspackUI;
};
const notify = ( message, type ) => {
	const ui = getNewspackUI();
	if ( typeof ui?.notices?.createNotice === 'function' ) {
		ui.notices.createNotice( message, type );
	} else {
		ui?.announce?.( message, 'error' === type );
	}
};
export function initGroupSetup() {
	const panel = q( document, '.newspack-group-setup' );
	const continueButton = q( document, '#checkout-after-success' );
	if ( ! panel || ! continueButton ) {
		return;
	}
	try {
		setUp( panel, continueButton );
	} catch ( error ) {
		// Nothing intercepts Continue until setUp has finished, so it behaves as it does without the steps.
	}
}
function setUp( panel, continueButton ) {
	const {
		subscriptionId,
		restUrl,
		nonce,
		errorText = '',
		unfinishedText = '',
		copiedText = '',
		copyFailedText = '',
		copyBlockedText = '',
		invalidEmailText = '',
	} = {
		subscriptionId: Number( panel.dataset.subscriptionId ),
		restUrl: panel.dataset.restUrl || '',
		nonce: panel.dataset.nonce || '',
		errorText: panel.dataset.errorText,
		unfinishedText: panel.dataset.unfinishedText,
		copiedText: panel.dataset.copiedText,
		copyFailedText: panel.dataset.copyFailedText,
		copyBlockedText: panel.dataset.copyBlockedText,
		invalidEmailText: panel.dataset.invalidEmailText,
	};
	const container = panel.parentElement;
	const continueForm = continueButton.closest( 'form' );
	const steps = [ ...panel.querySelectorAll( '.newspack-group-setup__step' ) ];
	let proceeding = false;
	const request = async ( path, method, body ) => {
		let response;
		let data;
		try {
			response = await fetch( `${ restUrl }${ path }`, {
				method,
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
				body: JSON.stringify( body ),
			} );
			data = await response.json();
		} catch ( error ) {
			throw Object.assign( new Error( errorText ), { unfinished: true } );
		}
		if ( ! response.ok ) {
			throw Object.assign( new Error( data?.message || errorText ), {
				unfinished: response.status >= 500,
				shortfall: data?.data?.shortfall,
			} );
		}
		return data;
	};
	const setBusy = ( button, isBusy ) => {
		button.classList.toggle( 'newspack-ui__button--loading', isBusy );
		button.toggleAttribute( 'aria-busy', isBusy );
		button.toggleAttribute( 'aria-disabled', isBusy );
	};
	const isBusy = button => button.getAttribute( 'aria-busy' ) === 'true';
	const finish = () => {
		proceeding = true;
		continueButton.click();
	};
	const showStep = index => {
		const step = steps[ index ];
		if ( ! step ) {
			finish();
			return;
		}
		steps.forEach( other => ( other.hidden = other !== step ) );
		q( step, 'h3' )?.focus();
	};
	const next = current => showStep( steps.indexOf( current ) + 1 );
	const showError = ( field, errorElement, message ) => {
		( q( errorElement, '.newspack-group-setup__error-text' ) || errorElement ).textContent = message;
		errorElement.classList.toggle( 'hidden', ! message );
		if ( message ) {
			field?.setAttribute( 'aria-invalid', 'true' );
		} else {
			field?.removeAttribute( 'aria-invalid' );
		}
	};
	steps.forEach( step => {
		q( step, '[data-skip]' )?.addEventListener( 'click', () => next( step ) );
	} );
	const nameStep = steps.find( step => step.dataset.step === 'name' );
	if ( nameStep ) {
		const form = q( nameStep, 'form' );
		const input = q( form, 'input[name="name"]' );
		const error = q( form, '.newspack-group-setup__error' );
		const submit = q( form, 'button[type="submit"]' );
		input.addEventListener( 'input', () => showError( input, error, '' ) );
		form.addEventListener( 'submit', async event => {
			event.preventDefault();
			if ( isBusy( submit ) ) {
				return;
			}
			if ( ! input.value.trim() ) {
				next( nameStep );
				return;
			}
			setBusy( submit, true );
			try {
				const { kept } = await request( '/name', 'POST', { subscription_id: subscriptionId, name: input.value, keep_existing: true } );
				if ( kept ) {
					input.value = '';
				}
				next( nameStep );
			} catch ( requestError ) {
				showError( input, error, requestError.message );
			} finally {
				setBusy( submit, false );
			}
		} );
	}
	const inviteStep = steps.find( step => step.dataset.step === 'invite' );
	if ( inviteStep ) {
		const form = q( inviteStep, 'form' );
		const textarea = q( form, 'textarea' );
		const error = q( form, '.newspack-group-setup__error' );
		const submit = q( form, 'button[type="submit"]' );
		const submitLabel = q( submit, 'span' );
		const copyLink = q( form, '.newspack-group-setup__copy-link' );
		const copyError = q( form, '.newspack-group-setup__copy-error' );
		const copyFallback = q( form, '.newspack-group-setup__copy-fallback' );
		const emailCheck = Object.assign( document.createElement( 'input' ), { type: 'email' } );
		let inviteUrl = '';
		const entries = () => textarea.value.split( /[\s,;]+/ ).filter( Boolean );
		const updateForm = () => {
			submitLabel.textContent = submit.getAttribute( entries().length > 1 ? 'data-several-label' : 'data-single-label' );
		};
		textarea.addEventListener( 'input', () => {
			updateForm();
			showError( textarea, error, '' );
		} );
		form.addEventListener( 'submit', async event => {
			event.preventDefault();
			if ( isBusy( submit ) ) {
				return;
			}
			if ( entries().length < 2 ) {
				const [ address = '' ] = entries();
				emailCheck.value = address;
				if ( ! address || ! emailCheck.checkValidity() ) {
					showError( textarea, error, invalidEmailText );
					textarea.focus();
					return;
				}
			}
			setBusy( submit, true );
			showError( textarea, error, '' );
			try {
				const data = await request( '/invite-bulk', 'POST', { subscription_id: subscriptionId, emails: textarea.value, confirm: true } );
				if ( ! data.to_invite?.length ) {
					showError( textarea, error, data.outcome || errorText );
					return;
				}
				const needsAttention = [ data.not_sent, data.failed, data.invalid, data.not_eligible ].some( list => list?.length );
				notify( data.outcome || '', needsAttention ? 'warning' : 'success' );
				finish();
			} catch ( requestError ) {
				const failure = requestError;
				if ( failure.unfinished ) {
					notify( unfinishedText, 'warning' );
					finish();
					return;
				}
				showError( textarea, error, failure.shortfall || failure.message );
			} finally {
				setBusy( submit, false );
			}
		} );
		copyLink.addEventListener( 'click', async () => {
			if ( isBusy( copyLink ) ) {
				return;
			}
			setBusy( copyLink, true );
			showError( null, copyError, '' );
			try {
				if ( ! inviteUrl ) {
					inviteUrl = ( await request( '/invite-link', 'POST', { subscription_id: subscriptionId } ) ).url || '';
				}
				if ( ! inviteUrl ) {
					throw new Error( copyFailedText );
				}
			} catch ( requestError ) {
				notify( copyFailedText, 'error' );
				setBusy( copyLink, false );
				return;
			}
			try {
				await navigator.clipboard.writeText( inviteUrl );
				copyFallback.classList.add( 'hidden' );
				notify( copiedText, 'success' );
			} catch ( clipboardError ) {
				copyFallback.value = inviteUrl;
				copyFallback.classList.remove( 'hidden' );
				showError( null, copyError, copyBlockedText );
				copyFallback.focus();
				copyFallback.select();
			} finally {
				setBusy( copyLink, false );
			}
		} );
	}
	continueForm.addEventListener(
		'click',
		event => {
			if ( proceeding || ! continueButton.contains( event.target ) ) {
				return;
			}
			event.preventDefault();
			event.stopPropagation();
			try {
				container.classList.add( 'newspack-group-setup-open' );
				panel.hidden = false;
				showStep( 0 );
			} catch ( error ) {
				container.classList.remove( 'newspack-group-setup-open' );
				finish();
			}
		},
		true
	);
}
