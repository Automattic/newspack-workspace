/**
 * The optional steps a group's buyer can take on the confirmation screen: name the
 * group, then invite people. Both are skippable, and the Continue button that follows
 * appears once they are done.
 */

interface InviteResponse {
	message?: string;
	outcome?: string;
	to_invite?: unknown[];
	not_sent?: unknown[];
	failed?: unknown[];
	invalid?: unknown[];
	not_eligible?: unknown[];
	url?: string;
	data?: { shortfall?: string };
}

interface RequestError extends Error {
	unfinished?: boolean;
	shortfall?: string;
}

const q = < T extends Element = HTMLElement >( root: ParentNode, selector: string ) => root.querySelector< T >( selector );

export function initGroupSetup(): void {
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
	const steps = [ ...panel.querySelectorAll< HTMLElement >( '.newspack-group-setup__step' ) ];
	const outcome = q( panel, '.newspack-group-setup__outcome' )!;
	const outcomeText = q( outcome, 'p' )!;

	const request = async ( path: string, method: string, body: object ): Promise< InviteResponse > => {
		let response: Response;
		let data: InviteResponse | undefined;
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
		return data as InviteResponse;
	};

	const setBusy = ( button: HTMLElement, isBusy: boolean ) => {
		button.classList.toggle( 'newspack-ui__button--loading', isBusy );
		button.toggleAttribute( 'aria-busy', isBusy );
		button.toggleAttribute( 'aria-disabled', isBusy );
	};
	const isBusy = ( button: HTMLElement ) => button.getAttribute( 'aria-busy' ) === 'true';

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
	const showStep = ( index: number ) => {
		const step = steps[ index ];
		if ( ! step ) {
			finish();
			return;
		}
		steps.forEach( other => ( other.hidden = other !== step ) );
		q( step, 'h3' )?.focus();
	};
	const next = ( current: HTMLElement ) => showStep( steps.indexOf( current ) + 1 );

	const showError = ( field: HTMLElement | null, errorElement: HTMLElement, message: string ) => {
		errorElement.textContent = message;
		errorElement.classList.toggle( 'hidden', ! message );
		if ( message ) {
			field?.setAttribute( 'aria-invalid', 'true' );
		} else {
			field?.removeAttribute( 'aria-invalid' );
		}
	};

	steps.forEach( step => {
		q< HTMLButtonElement >( step, '[data-skip]' )?.addEventListener( 'click', () => next( step ) );
	} );

	const nameStep = steps.find( step => step.dataset.step === 'name' );
	if ( nameStep ) {
		const form = q< HTMLFormElement >( nameStep, 'form' )!;
		const input = q< HTMLInputElement >( form, 'input[name="name"]' )!;
		const error = q( form, '.newspack-group-setup__error' )!;
		const submit = q< HTMLButtonElement >( form, 'button[type="submit"]' )!;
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
				showError( input, error, ( requestError as RequestError ).message );
			} finally {
				setBusy( submit, false );
			}
		} );
	}

	const inviteStep = steps.find( step => step.dataset.step === 'invite' );
	if ( inviteStep ) {
		const form = q< HTMLFormElement >( inviteStep, 'form' )!;
		const textarea = q< HTMLTextAreaElement >( form, 'textarea' )!;
		const error = q( form, '.newspack-group-setup__error' )!;
		const fileInput = q< HTMLInputElement >( form, 'input[type="file"]' )!;
		const fileRow = q( form, '.newspack-group-setup__file-row' )!;
		const fileName = q( form, '.newspack-group-setup__filename' )!;
		const fileStatus = q( form, '.newspack-group-setup__file-status' )!;
		const upload = q< HTMLButtonElement >( form, '.newspack-group-setup__upload' )!;
		const uploadHelp = q( form, '.newspack-group-setup__csv-help' )!;
		const removeFile = q< HTMLButtonElement >( form, '.newspack-group-setup__remove-file' )!;
		const submit = q< HTMLButtonElement >( form, 'button[type="submit"]' )!;
		const submitLabel = q( submit, 'span' )!;
		const copyLink = q< HTMLButtonElement >( form, '.newspack-group-setup__copy-link' )!;
		const emailCheck = Object.assign( document.createElement( 'input' ), { type: 'email' } );
		const copyLabel = q( copyLink, 'span' )!;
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

		const showOutcome = ( message: string, type: 'success' | 'warning' ) => {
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
				const failure = requestError as RequestError;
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
