/**
 * The optional steps a group's buyer can take on the confirmation screen: name the
 * group, then invite people. Both are skippable, and the Continue button that follows
 * appears once they are done.
 */
const q = ( root, selector ) => root.querySelector( selector );
export function initGroupSetup() {
	const panel = q( document, '.newspack-group-setup' );
	if ( ! panel ) {
		return;
	}
	const {
		subscriptionId,
		restUrl,
		nonce,
		errorText = '',
		unfinishedText = '',
		copiedText = '',
		copyFailedText = '',
		invalidEmailText = '',
	} = {
		subscriptionId: Number( panel.dataset.subscriptionId ),
		restUrl: panel.dataset.restUrl || '',
		nonce: panel.dataset.nonce || '',
		errorText: panel.dataset.errorText,
		unfinishedText: panel.dataset.unfinishedText,
		copiedText: panel.dataset.copiedText,
		copyFailedText: panel.dataset.copyFailedText,
		invalidEmailText: panel.dataset.invalidEmailText,
	};
	const steps = [ ...panel.querySelectorAll( '.newspack-group-setup__step' ) ];
	const outcome = q( panel, '.newspack-group-setup__outcome' );
	const outcomeText = q( outcome, 'p' );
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
		steps.forEach( step => ( step.hidden = true ) );
		panel.classList.add( 'is-complete' );
		if ( ! outcome.classList.contains( 'hidden' ) ) {
			outcome.focus();
		} else {
			const heading = document.getElementById( 'modal-checkout-product-details' );
			heading?.focus();
		}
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
		errorElement.textContent = message;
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
				await request( '/name', 'POST', { subscription_id: subscriptionId, name: input.value, keep_existing: true } );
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
		const fileInput = q( form, 'input[type="file"]' );
		const fileRow = q( form, '.newspack-group-setup__file-row' );
		const fileName = q( form, '.newspack-group-setup__filename' );
		const fileStatus = q( form, '.newspack-group-setup__file-status' );
		const upload = q( form, '.newspack-group-setup__upload' );
		const uploadHelp = q( form, '.newspack-group-setup__csv-help' );
		const removeFile = q( form, '.newspack-group-setup__remove-file' );
		const submit = q( form, 'button[type="submit"]' );
		const submitLabel = q( submit, 'span' );
		const copyLink = q( form, '.newspack-group-setup__copy-link' );
		const emailCheck = Object.assign( document.createElement( 'input' ), { type: 'email' } );
		const copyLabel = q( copyLink, 'span' );
		const copyLabelText = copyLabel.textContent || '';
		let inviteUrl = '';
		const hasFile = () => !! fileInput.files?.length;
		const entries = () => textarea.value.split( /[\s,;]+/ ).filter( Boolean );
		const isList = () => hasFile() || entries().length > 1;
		const updateForm = () => {
			submitLabel.textContent = submit.getAttribute( isList() ? 'data-several-label' : 'data-single-label' );
		};
		const showFileName = () => {
			const name = fileInput.files?.[ 0 ]?.name || '';
			fileName.textContent = name;
			fileStatus.textContent = name ? ( fileStatus.dataset.template || '%s' ).replace( '%s', name ) : '';
			fileRow.classList.toggle( 'hidden', ! name );
			[ upload, uploadHelp ].forEach( element => element.classList.toggle( 'hidden', !! name ) );
			updateForm();
			showError( textarea, error, '' );
		};
		textarea.addEventListener( 'input', () => {
			updateForm();
			showError( textarea, error, '' );
		} );
		upload.addEventListener( 'click', () => fileInput.click() );
		fileInput.addEventListener( 'change', () => {
			showFileName();
			if ( hasFile() ) {
				removeFile.focus();
			}
		} );
		removeFile.addEventListener( 'click', () => {
			fileInput.value = '';
			showFileName();
			upload.focus();
		} );
		const showOutcome = ( message, type ) => {
			outcomeText.textContent = message;
			outcome.classList.remove( 'hidden', 'newspack-ui__notice--success', 'newspack-ui__notice--warning' );
			outcome.classList.add( `newspack-ui__notice--${ type }` );
		};
		form.addEventListener( 'submit', async event => {
			event.preventDefault();
			if ( isBusy( submit ) ) {
				return;
			}
			if ( ! isList() ) {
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
				const file = fileInput.files?.[ 0 ];
				const data = await request( '/invite-bulk', 'POST', {
					subscription_id: subscriptionId,
					emails: textarea.value,
					csv: file ? await file.text() : '',
					confirm: true,
				} );
				if ( ! data.to_invite?.length ) {
					showError( textarea, error, data.outcome || errorText );
					return;
				}
				const needsAttention = [ data.not_sent, data.failed, data.invalid, data.not_eligible ].some( list => list?.length );
				showOutcome( data.outcome || '', needsAttention ? 'warning' : 'success' );
				finish();
			} catch ( requestError ) {
				const failure = requestError;
				if ( failure.unfinished ) {
					showOutcome( unfinishedText, 'warning' );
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
			try {
				if ( ! inviteUrl ) {
					inviteUrl = ( await request( '/invite-link', 'POST', { subscription_id: subscriptionId } ) ).url || '';
				}
				await navigator.clipboard.writeText( inviteUrl );
				showError( textarea, error, '' );
				copyLabel.textContent = copiedText;
				window.setTimeout( () => ( copyLabel.textContent = copyLabelText ), 2000 );
			} catch ( requestError ) {
				showError( textarea, error, copyFailedText );
			} finally {
				setBusy( copyLink, false );
			}
		} );
	}
}
