/* globals newspackMyAccountV1, newspackUI */

/**
 * Initialize functions for the Subscriptions page.
 */

import { domReady, setButtonLoading } from '../../utils';
import { initGroupMemberSearch } from './group-member-search';

/** Response from the invite-bulk endpoint (review and send both return this shape). */
interface BulkInviteResponse {
	message?: string;
	summary?: string[];
	over_limit?: string;
	to_invite?: unknown[];
}

/** The invite-bulk request payload; `confirm` is set only on the send step. */
interface BulkInviteBody {
	subscription_id: number;
	emails: string;
	csv: string;
	confirm?: boolean;
}

/** A failed invite-bulk request, flagged `unfinished` when the server state is unknown. */
interface BulkInviteError extends Error {
	unfinished?: boolean;
}

domReady( function () {
	const content = document.querySelector( '.newspack-my-account__group_subscription__content' );
	if ( ! content ) {
		return;
	}

	initGroupMemberSearch( content );

	const subId = parseInt( content.getAttribute( 'data-subscription-id' ) as string, 10 );
	const baseUrl = newspackMyAccountV1?.rest?.base_url;
	const namespace = newspackMyAccountV1?.rest?.namespaces?.group;
	const nonce = newspackMyAccountV1?.rest?.nonce;
	// Errors stay until closed, so a later success of the same action clears them rather than
	// contradicting them. Other actions' errors stay: a failed copy shows the only visible link.
	const errorNotices = new Map< string, Set< HTMLElement > >();
	const showSnackbar = ( msg: string, type: string, action: string ) => {
		const notices = newspackUI?.notices;
		if ( typeof notices?.createNotice !== 'function' ) {
			console.warn( '[group-subscriptions]', type, msg ); // eslint-disable-line no-console
			return;
		}
		const errors = errorNotices.get( action ) || new Set< HTMLElement >();
		errorNotices.set( action, errors );
		if ( 'error' === type ) {
			errors.add( notices.createNotice( msg, type ) );
			return;
		}
		errors.forEach( notice => notice.classList.contains( 'active' ) && notices.closeNotice( notice ) );
		errors.clear();
		notices.createNotice( msg, type );
	};

	// Invite by email: one address posts the modal's form as is, so a single invite behaves as it
	// always has. Several addresses or a CSV go to the server twice instead, once for a review and
	// once to send, so the server's parser and seat check decide both and the reader confirms what
	// is sent.
	const inviteModal = document.getElementById( 'newspack-my-account__group_subscription--invite' );
	const inviteForm = inviteModal?.querySelector< HTMLFormElement >( '.newspack-my-account__group_subscription__invite__input' );
	const inviteReview = inviteModal?.querySelector< HTMLElement >( '.newspack-my-account__group_subscription__invite__review' );
	let resetInvite = () => {};
	if ( inviteModal ) {
		[ ...document.querySelectorAll( '.newspack-my-account__subscription--invite' ) ].forEach( open => {
			open.addEventListener( 'click', event => {
				event.preventDefault();
				if ( 'true' === open.getAttribute( 'aria-disabled' ) ) {
					return;
				}
				resetInvite();
				inviteModal.setAttribute( 'data-state', 'open' );
			} );
		} );
	}
	if ( inviteForm && inviteReview ) {
		const summary = inviteReview.querySelector( '.newspack-my-account__group_subscription__invite__summary' ) as HTMLElement;
		const errorNotice = inviteModal!.querySelector( '.newspack-my-account__group_subscription__invite__error' ) as HTMLElement;
		const sendButton = inviteReview.querySelector( '.newspack-my-account__group_subscription__invite__send' ) as HTMLElement;
		const backButton = inviteReview.querySelector( '.newspack-my-account__group_subscription__invite__back' ) as HTMLElement;
		const doneLink = inviteReview.querySelector( '.newspack-my-account__group_subscription__invite__done' ) as HTMLAnchorElement;
		const textarea = inviteForm.querySelector( 'textarea' ) as HTMLTextAreaElement;
		const fileInput = inviteForm.querySelector( 'input[type="file"]' ) as HTMLInputElement;
		const fileRow = inviteForm.querySelector( '.newspack-my-account__group_subscription__invite__file-row' ) as HTMLElement;
		const fileName = inviteForm.querySelector( '.newspack-my-account__group_subscription__invite__filename' ) as HTMLElement;
		const removeFile = inviteForm.querySelector( '.newspack-my-account__group_subscription__invite__remove-file' ) as HTMLElement;
		const uploadButton = inviteForm.querySelector( '.newspack-my-account__group_subscription__invite__upload' ) as HTMLElement;
		const uploadHelp = inviteForm.querySelector( '.newspack-my-account__group_subscription__invite__csv-help' ) as HTMLElement;
		const fileStatus = inviteForm.querySelector( '.newspack-my-account__group_subscription__invite__file-status' ) as HTMLElement;
		const submitButton = inviteForm.querySelector( 'button[type="submit"]' ) as HTMLButtonElement;
		const submitLabel = submitButton.querySelector( 'span' ) as HTMLElement;
		const closeButtons = [ ...inviteModal!.querySelectorAll( '.newspack-ui__modal__close' ) ];
		const errorText = inviteForm.getAttribute( 'data-error-text' ) as string;
		const unfinishedText = inviteForm.getAttribute( 'data-unfinished-text' ) as string;
		// Borrows the browser's own email check and its localized message for a single address,
		// which the textarea can't give the way an email input did.
		const emailCheck = document.createElement( 'input' );
		emailCheck.type = 'email';
		emailCheck.required = true;
		let sent = false;

		const hasFile = () => !! fileInput.files?.length;
		const entries = () => textarea.value.split( /[\s,;]+/ ).filter( Boolean );
		const needsReview = () => hasFile() || entries().length > 1;
		const updateForm = () => {
			submitLabel.textContent = submitButton.getAttribute( needsReview() ? 'data-review-label' : 'data-single-label' );
			textarea.required = ! hasFile();
			textarea.setCustomValidity( '' );
		};
		textarea.addEventListener( 'input', updateForm );

		// Each step hides the button that had focus, so focus moves with the step.
		const showStep = ( isReview: boolean ) => {
			inviteForm.classList.toggle( 'hidden', isReview );
			inviteReview.classList.toggle( 'hidden', ! isReview );
			( isReview ? inviteReview : textarea ).focus();
		};
		const showError = ( message: string ) => {
			errorNotice.classList.toggle( 'hidden', ! message );
			errorNotice.querySelector( 'p' )!.textContent = message || '';
		};
		// Lines come from the server and may echo what the reader typed, so they are set as text.
		const renderSummary = ( lines?: string[] ) => {
			summary.replaceChildren(
				...( lines || [] ).map( line => {
					const item = document.createElement( 'li' );
					item.textContent = line;
					return item;
				} )
			);
		};
		const readInput = async (): Promise< BulkInviteBody > => {
			const file = fileInput.files?.[ 0 ];
			return {
				subscription_id: subId,
				emails: textarea.value,
				csv: file ? await file.text() : '',
			};
		};
		// A refusal comes back as a JSON error with a reason. Anything else (a dropped
		// connection, a timeout page) says nothing about what the server got through.
		const postBulk = async ( body: BulkInviteBody ): Promise< BulkInviteResponse > => {
			let response: Response;
			let data: BulkInviteResponse | undefined;
			try {
				response = await fetch( `${ baseUrl }${ namespace }/invite-bulk`, {
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': nonce,
					},
					body: JSON.stringify( body ),
				} );
				data = await response.json();
			} catch ( error ) {
				throw Object.assign( new Error( errorText ), { unfinished: true } );
			}
			if ( ! response.ok ) {
				throw Object.assign( new Error( data?.message || errorText ), { unfinished: response.status >= 500 } );
			}
			return data as BulkInviteResponse;
		};

		// The file row takes the upload link's place, so focus follows whichever is showing.
		const showFileName = () => {
			const name = fileInput.files?.[ 0 ]?.name || '';
			fileName.textContent = name;
			fileStatus.textContent = name ? ( fileStatus.getAttribute( 'data-template' ) || '%s' ).replace( '%s', name ) : '';
			fileRow.classList.toggle( 'hidden', ! name );
			[ uploadButton, uploadHelp ].forEach( element => element.classList.toggle( 'hidden', !! name ) );
			updateForm();
		};
		uploadButton.addEventListener( 'click', () => fileInput.click() );
		fileInput.addEventListener( 'change', () => {
			showFileName();
			if ( hasFile() ) {
				removeFile.focus();
			}
		} );
		removeFile.addEventListener( 'click', event => {
			event.preventDefault();
			fileInput.value = '';
			showFileName();
			uploadButton.focus();
		} );
		// A browser can restore the field's text after a reload, so the label follows it from the start.
		updateForm();

		// Send stays focusable while it can't be used, so a keyboard user can reach it and
		// hear why; the click handler refuses instead.
		const setSendable = ( sendable: boolean ) => {
			sendButton.setAttribute( 'aria-disabled', sendable ? 'false' : 'true' );
			sendButton.classList.toggle( 'disabled', ! sendable );
		};

		// Once something was sent, closing the modal reloads the Invitations tab, as Done does.
		closeButtons.forEach( close => {
			close.addEventListener( 'click', () => {
				if ( sent ) {
					window.location.href = doneLink.href;
				}
			} );
		} );

		inviteForm.addEventListener( 'submit', event => {
			if ( ! needsReview() ) {
				const [ address = '' ] = entries();
				emailCheck.value = address;
				if ( ! emailCheck.checkValidity() ) {
					event.preventDefault();
					textarea.setCustomValidity( emailCheck.validationMessage );
					textarea.reportValidity();
					return;
				}
				// Posts the address without the stray separators around it, which the server
				// would otherwise read as a list.
				textarea.value = address;
				return;
			}
			event.preventDefault();
			return withLoadingButton( submitButton, async () => {
				showError( '' );
				try {
					const data = await postBulk( await readInput() );
					renderSummary( data.summary );
					showError( data.over_limit || '' );
					setSendable( ! data.over_limit && !! data.to_invite?.length );
					sendButton.classList.remove( 'hidden' );
					backButton.classList.remove( 'hidden' );
					doneLink.classList.add( 'hidden' );
					showStep( true );
				} catch ( error ) {
					showError( ( error as Error ).message );
				}
			} );
		} );

		backButton.addEventListener( 'click', event => {
			event.preventDefault();
			showError( '' );
			showStep( false );
		} );

		// A review left open without sending is stale by the next open, which starts again from the list.
		resetInvite = () => {
			if ( sent ) {
				return;
			}
			inviteForm.classList.remove( 'hidden' );
			inviteReview.classList.add( 'hidden' );
			renderSummary( [] );
			showError( '' );
		};

		// Focus goes to the outcome, so it is read before Done.
		const showDone = () => {
			sendButton.classList.add( 'hidden' );
			backButton.classList.add( 'hidden' );
			doneLink.classList.remove( 'hidden' );
			inviteReview.focus();
		};

		sendButton.addEventListener( 'click', event => {
			event.preventDefault();
			if ( 'true' === sendButton.getAttribute( 'aria-disabled' ) ) {
				return;
			}
			// Nothing else in the modal may act while the send is in flight. Closing it then
			// would leave a review whose list may already have been sent, so a close during
			// or after a send reloads the Invitations tab, as Done does.
			sent = true;
			[ backButton, ...closeButtons ].forEach( button => button.setAttribute( 'disabled', '' ) );
			let refused = false;
			return withLoadingButton( sendButton, async () => {
				showError( '' );
				try {
					const data = await postBulk( { ...( await readInput() ), confirm: true } );
					renderSummary( data.summary );
					showDone();
				} catch ( error ) {
					const bulkError = error as BulkInviteError;
					if ( bulkError.unfinished ) {
						renderSummary( [] );
						showError( unfinishedText );
						showDone();
						return;
					}
					// A refusal, the seat check included, sends nothing, so the review stays
					// open, and the same list can't be sent again until it changes.
					refused = true;
					sent = false;
					showError( bulkError.message );
				}
			} ).finally( () => {
				[ backButton, ...closeButtons ].forEach( button => button.removeAttribute( 'disabled' ) );
				if ( refused ) {
					setSendable( false );
				}
			} );
		} );
	}

	// Handle remove-member confirm modal via event delegation.
	const removeMemberModal = document.getElementById( 'newspack-my-account__group_subscription--confirm-remove-member' );
	if ( removeMemberModal ) {
		const memberIdInput = removeMemberModal.querySelector< HTMLInputElement >( '[data-remove-member-id]' );
		const memberNameSlot = removeMemberModal.querySelector< HTMLElement >( '[data-member-name]' );
		document.addEventListener( 'click', event => {
			const trigger = ( event.target as HTMLElement ).closest( '.newspack-my-account__group_subscription__remove-member' );
			if ( ! trigger ) {
				return;
			}
			event.preventDefault();
			if ( memberIdInput ) {
				memberIdInput.value = trigger.getAttribute( 'data-member-id' ) || '';
			}
			if ( memberNameSlot ) {
				memberNameSlot.textContent = trigger.getAttribute( 'data-member-name' ) || '';
			}
			removeMemberModal.setAttribute( 'data-state', 'open' );
		} );
	}

	// Invite-link: copy / create / regenerate / disable flow.
	const restUrl = `${ baseUrl }${ namespace }/invite-link`;
	const copyButtons = [ ...document.querySelectorAll( '.newspack-my-account__group_subscription__invite-link__copy' ) ];
	const regenerateButtons = [ ...document.querySelectorAll( '.newspack-my-account__group_subscription__invite-link__regenerate' ) ];
	const disableButtons = [ ...document.querySelectorAll( '.newspack-my-account__group_subscription__invite-link__disable' ) ];
	const regenerateModal = document.getElementById( 'newspack-my-account__group_subscription--confirm-regenerate-link' );
	const disableModal = document.getElementById( 'newspack-my-account__group_subscription--confirm-disable-link' );
	const openRegenerateModal = [ ...document.querySelectorAll( '.newspack-my-account__group_subscription__invite-link__confirm-regenerate' ) ];
	const openDisableModal = [ ...document.querySelectorAll( '.newspack-my-account__group_subscription__invite-link__confirm-disable' ) ];
	if ( regenerateModal ) {
		openRegenerateModal.forEach( open => {
			open.addEventListener( 'click', event => {
				event.preventDefault();
				regenerateModal.setAttribute( 'data-state', 'open' );
			} );
		} );
	}
	if ( disableModal ) {
		openDisableModal.forEach( open => {
			open.addEventListener( 'click', event => {
				event.preventDefault();
				disableModal.setAttribute( 'data-state', 'open' );
			} );
		} );
	}

	// After an invite link is created or deleted, close open modals and show or hide invite link controls.
	const afterInviteLink = ( show = true ) => {
		[ ...openRegenerateModal, ...openDisableModal ].forEach( button => {
			const parent = button.closest( 'li' );
			const el = parent || button;
			if ( show ) {
				const wasHidden = el.classList.contains( 'hidden' );
				el.classList.remove( 'hidden' );
				if ( wasHidden ) {
					el.classList.add( 'newspack-my-account__group_subscription__entering' );
					if ( parseFloat( getComputedStyle( el ).animationDuration ) > 0 ) {
						el.addEventListener( 'animationend', () => el.classList.remove( 'newspack-my-account__group_subscription__entering' ), {
							once: true,
						} );
					} else {
						el.classList.remove( 'newspack-my-account__group_subscription__entering' );
					}
				}
			} else {
				el.classList.add( 'hidden' );
			}
		} );
		[ ...document.querySelectorAll( '.newspack-ui__modal-container[data-state="open"]' ) ].forEach( modal =>
			modal.setAttribute( 'data-state', 'closed' )
		);
	};
	const copyToClipboard = async ( text: string ) => {
		if ( ! text ) {
			return false;
		}
		try {
			await navigator.clipboard.writeText( text );
			return true;
		} catch ( e ) {
			// Legacy fallback for insecure contexts / blocked clipboard permission.
			try {
				const textarea = document.createElement( 'textarea' );
				textarea.value = text;
				textarea.setAttribute( 'readonly', '' );
				textarea.style.position = 'fixed';
				textarea.style.opacity = '0';
				document.body.appendChild( textarea );
				textarea.select();
				const ok = document.execCommand( 'copy' );
				document.body.removeChild( textarea );
				return ok;
			} catch ( e2 ) {
				return false;
			}
		}
	};

	const copyFailedMessage = ( url: string ) => {
		const text = newspackMyAccountV1?.labels?.invite_link_copy_failed || "Couldn't copy the invite link to your clipboard. Copy it manually:";
		return `${ text } ${ url }`;
	};
	// Minimum loading duration so the spinner reads as "system thinking" even when the API is instant.
	const MIN_LOADING_MS = 500;
	const now = () => ( typeof performance !== 'undefined' && performance.now ? performance.now() : Date.now() );
	const waitForMinLoading = ( start: number ) => {
		const elapsed = now() - start;
		return elapsed < MIN_LOADING_MS ? new Promise( resolve => setTimeout( resolve, MIN_LOADING_MS - elapsed ) ) : Promise.resolve();
	};

	// Run an async action while a button shows its loading state, always restoring the
	// button afterwards. A press while its action is still running does nothing, even
	// if something else has cleared the button's loading state in the meantime. The
	// action owns its own waitForMinLoading() timing.
	const runningButtons = new WeakSet< HTMLElement >();
	const withLoadingButton = async ( button: HTMLElement, action: () => void | Promise< void > ) => {
		if ( runningButtons.has( button ) ) {
			return;
		}
		runningButtons.add( button );
		setButtonLoading( button, true );
		try {
			return await action();
		} finally {
			runningButtons.delete( button );
			setButtonLoading( button, false );
		}
	};

	const generateLink = ( e: Event ) =>
		withLoadingButton( e.currentTarget as HTMLElement, async () => {
			const errorText = ( e.currentTarget as HTMLElement ).getAttribute( 'data-error-text' ) as string;
			const loadingStart = now();
			try {
				const response = await fetch( restUrl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': nonce,
					},
					body: JSON.stringify( { subscription_id: subId } ),
				} );
				const data: { url?: string; message?: string } = await response.json();
				await waitForMinLoading( loadingStart );
				if ( ! response.ok || ! data || ! data.url ) {
					const message = ( data && data.message ) || errorText;
					showSnackbar( message, 'error', 'link' );
					return;
				}
				const isRegenerate = !! content.getAttribute( 'data-invite-link' );
				content.setAttribute( 'data-invite-link', data.url );
				afterInviteLink( true );
				if ( await copyToClipboard( data.url ) ) {
					const message = isRegenerate
						? newspackMyAccountV1?.labels?.invite_link_regenerated || 'New invite link copied. Any older link no longer works.'
						: newspackMyAccountV1?.labels?.invite_link_copied || 'Invite link copied.';
					showSnackbar( message, 'success', 'link' );
				} else {
					showSnackbar( copyFailedMessage( data.url ), 'error', 'link' );
				}
			} catch ( error ) {
				await waitForMinLoading( loadingStart );
				showSnackbar( errorText, 'error', 'link' );
			}
		} );

	const deleteLink = ( e: Event ) =>
		withLoadingButton( e.currentTarget as HTMLElement, async () => {
			const errorText = ( e.currentTarget as HTMLElement ).getAttribute( 'data-error-text' ) as string;
			const loadingStart = now();
			try {
				const response = await fetch( restUrl, {
					method: 'DELETE',
					credentials: 'same-origin',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': nonce,
					},
					body: JSON.stringify( { subscription_id: subId } ),
				} );
				const data: { message?: string } = await response.json();
				await waitForMinLoading( loadingStart );
				if ( ! response.ok ) {
					const message = ( data && data.message ) || errorText;
					showSnackbar( message, 'error', 'disable' );
					return;
				}
				showSnackbar(
					newspackMyAccountV1?.labels?.invite_link_disabled || 'Invite link disabled. You can create a new link any time.',
					'success',
					'disable'
				);
				content.removeAttribute( 'data-invite-link' );
				afterInviteLink( false );
			} catch ( error ) {
				await waitForMinLoading( loadingStart );
				showSnackbar( errorText, 'error', 'disable' );
			}
		} );

	copyButtons.forEach( button => {
		button.addEventListener( 'click', async e => {
			e.preventDefault();
			const inviteLink = content.getAttribute( 'data-invite-link' );
			if ( inviteLink ) {
				if ( await copyToClipboard( inviteLink ) ) {
					showSnackbar( newspackMyAccountV1?.labels?.invite_link_copied || 'Invite link copied.', 'success', 'link' );
				} else {
					showSnackbar( copyFailedMessage( inviteLink ), 'error', 'link' );
				}
			} else {
				generateLink( e );
			}
		} );
	} );
	regenerateButtons.forEach( button => {
		button.addEventListener( 'click', async e => {
			e.preventDefault();
			generateLink( e );
		} );
	} );
	disableButtons.forEach( button => {
		button.addEventListener( 'click', async e => {
			e.preventDefault();
			deleteLink( e );
		} );
	} );

	// Rename group: the "Rename" action in the header (More menu at large viewports, plain button at small ones) opens a modal; saving POSTs the new name and
	// updates the header (and any other) group-name element in place.
	const renameModal = document.getElementById( 'newspack-my-account__group_subscription--rename' );
	const renameForm = renameModal?.querySelector( '.newspack-my-account__group--rename-form' );
	const renameInput = renameModal?.querySelector< HTMLInputElement >( '.newspack-my-account__group--rename-input' );
	const renameTriggers = [ ...document.querySelectorAll( '.newspack-my-account__group--rename' ) ];
	const groupNameEls = [ ...document.querySelectorAll( '[data-group-name]' ) ];
	if ( renameModal && renameForm && renameInput ) {
		// The rename request targets the subscription id carried on the form itself (always
		// rendered server-side), rather than reusing the invite panel's id — a missing
		// attribute then surfaces as a failed request instead of silently renaming the wrong
		// group. The input is seeded with the stored custom name (empty when the group uses an
		// inherited fallback), tracked here so it survives a rename without a page reload; the
		// resolved fallback shows as the input's placeholder.
		const renameSubId = parseInt( renameForm.getAttribute( 'data-subscription-id' ) as string, 10 );
		let customName = renameInput.value;
		renameTriggers.forEach( trigger => {
			trigger.addEventListener( 'click', event => {
				event.preventDefault();
				renameInput.value = customName;
				renameModal.setAttribute( 'data-state', 'open' );
				window.requestAnimationFrame( () => {
					renameInput.focus();
					renameInput.select();
				} );
			} );
		} );

		renameForm.addEventListener( 'submit', event => {
			event.preventDefault();
			const saveButton = renameForm.querySelector( '.newspack-my-account__group--rename-save' ) as HTMLElement;
			const errorText = renameForm.getAttribute( 'data-error-text' ) as string;
			const name = renameInput.value.trim();
			return withLoadingButton( saveButton, async () => {
				const loadingStart = now();
				try {
					const response = await fetch( `${ baseUrl }${ namespace }/name`, {
						method: 'POST',
						credentials: 'same-origin',
						headers: {
							'Content-Type': 'application/json',
							'X-WP-Nonce': nonce,
						},
						body: JSON.stringify( { subscription_id: renameSubId, name } ),
					} );
					const data: { name?: string; message?: string } = await response.json();
					await waitForMinLoading( loadingStart );
					if ( ! response.ok || ! data || typeof data.name !== 'string' ) {
						showSnackbar( ( data && data.message ) || errorText, 'error', 'rename' );
						return;
					}
					// Track what the user actually typed (empty when cleared) for the next open,
					// while the header shows the resolved name (which may be the inherited fallback).
					customName = name;
					groupNameEls.forEach( el => {
						// Narrowed to a string by the typeof guard above; the closure re-widens it.
						el.textContent = data.name as string;
					} );
					renameModal.setAttribute( 'data-state', 'closed' );
					showSnackbar( newspackMyAccountV1?.labels?.group_name_updated || 'Name updated.', 'success', 'rename' );
				} catch ( error ) {
					await waitForMinLoading( loadingStart );
					showSnackbar( errorText, 'error', 'rename' );
				}
			} );
		} );
	}
} );
