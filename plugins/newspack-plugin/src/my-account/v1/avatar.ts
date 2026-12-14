/**
 * Profile photo: one button opens the file picker, and choosing a photo uploads it
 * without leaving the page, so unsaved edits elsewhere on it are kept. Remove works
 * the same way. Without JavaScript the form keeps its visible file field and
 * submit buttons and posts normally.
 */

/**
 * Internal dependencies.
 */
import { domReady, setButtonLoading } from '../../utils';
import { announce } from '../../newspack-ui/js/announce';
import { getNoticeIcon } from '../../newspack-ui/js/icons';

type AvatarResponse = {
	success: boolean;
	message: string;
	has_avatar: boolean;
	has_gravatar?: boolean;
	avatar_urls?: Record< string, string >;
};

const AVATAR_SELECTOR = '.newspack-my-account__avatar-preview, .newspack-my-account__avatar';

/**
 * Point every avatar of the reader on the page at their new photo, keeping each
 * at the size it was printed.
 *
 * @param urls Avatar URLs keyed by size in pixels.
 */
function updateAvatars( urls: Record< string, string > ): void {
	document.querySelectorAll< HTMLImageElement >( AVATAR_SELECTOR ).forEach( image => {
		const size = parseInt( image.getAttribute( 'width' ) || '', 10 );
		if ( ! size || ! urls[ size ] ) {
			return;
		}
		image.src = urls[ size ];
		if ( urls[ size * 2 ] ) {
			image.srcset = `${ urls[ size * 2 ] } 2x`;
		} else {
			image.removeAttribute( 'srcset' );
		}
	} );
}

export function enhanceAvatarForm( form: HTMLFormElement ): void {
	const input = form.querySelector< HTMLInputElement >( 'input[type="file"]' );
	const button = form.querySelector< HTMLButtonElement >( 'button[value="upload"]' );
	if ( ! input || ! button ) {
		return;
	}
	const removeButton = form.querySelector< HTMLButtonElement >( 'button[value="remove"]' );

	form.classList.add( 'is-enhanced' );
	input.tabIndex = -1;
	input.setAttribute( 'aria-hidden', 'true' );
	const gravatarItems = form.querySelectorAll< HTMLElement >( '.newspack-my-account__avatar-gravatar' );
	const gravatarNoteId = `${ input.id || input.name }_gravatar`;
	const hintId = ( input.getAttribute( 'aria-describedby' ) || '' )
		.split( ' ' )
		.filter( id => id && id !== gravatarNoteId )
		.join( ' ' );
	const errorId = `${ input.id || input.name }_error`;
	const errorParent = form.querySelector( '.newspack-my-account__avatar-control' ) || form;

	const isGravatarShown = () => Boolean( form.querySelector( `#${ gravatarNoteId }:not([hidden])` ) );

	const describe = ( target: HTMLButtonElement, withError: boolean ) => {
		const ids = [ target === button && isGravatarShown() ? gravatarNoteId : '', target === button ? hintId : '', withError ? errorId : '' ]
			.filter( Boolean )
			.join( ' ' );
		if ( ids ) {
			target.setAttribute( 'aria-describedby', ids );
		} else {
			target.removeAttribute( 'aria-describedby' );
		}
	};

	const clearError = () => {
		form.querySelector( `#${ errorId }` )?.remove();
		describe( button, false );
		if ( removeButton ) {
			describe( removeButton, false );
		}
	};

	const showError = ( message: string, acting: HTMLButtonElement ) => {
		clearError();
		const error = document.createElement( 'span' );
		error.id = errorId;
		error.className = 'newspack-ui__inline-error';
		error.textContent = message;
		const icon = getNoticeIcon( 'error' );
		if ( icon ) {
			error.prepend( icon );
		}
		errorParent.appendChild( error );
		describe( acting, true );
		announce( message, true );
	};

	describe( button, false );

	const isBusy = () => form.getAttribute( 'aria-busy' ) === 'true';

	const setBusy = ( acting: HTMLButtonElement, busy: boolean ) => {
		if ( busy ) {
			form.setAttribute( 'aria-busy', 'true' );
		} else {
			form.removeAttribute( 'aria-busy' );
		}
		setButtonLoading( acting, busy );
		if ( removeButton && removeButton !== acting ) {
			removeButton.disabled = busy;
		}
	};

	const setHasAvatar = ( hasAvatar: boolean, hasGravatar: boolean ) => {
		const label = hasAvatar ? form.dataset.labelChange : form.dataset.labelUpload;
		if ( label ) {
			button.textContent = label;
		}
		if ( removeButton ) {
			removeButton.hidden = ! hasAvatar;
			removeButton.classList.toggle( 'hidden', ! hasAvatar );
		}
		const showGravatar = hasGravatar && ! hasAvatar;
		gravatarItems.forEach( item => {
			item.hidden = ! showGravatar;
			item.classList.toggle( 'hidden', ! showGravatar );
		} );
		describe( button, false );
	};

	const send = async ( operation: 'upload' | 'remove', acting: HTMLButtonElement ) => {
		clearError();
		setBusy( acting, true );
		const data = new FormData( form );
		data.set( button.name, operation );
		if ( 'remove' === operation ) {
			data.delete( input.name );
		}
		const fallback = ( 'remove' === operation ? form.dataset.errorRemove : form.dataset.errorUpload ) || '';
		let result: AvatarResponse | null = null;
		try {
			// The form's `action` property would return its hidden `action` field, so read the attribute.
			const response = await fetch( form.getAttribute( 'action' ) || window.location.href, {
				method: 'POST',
				body: data,
				credentials: 'same-origin',
				headers: { Accept: 'application/json' },
			} );
			result = await response.json();
		} catch {
			result = null;
		}
		input.value = '';
		setBusy( acting, false );

		if ( ! result || typeof result.message !== 'string' || ! result.success ) {
			showError( result?.message || fallback, acting );
			acting.focus();
			return;
		}
		updateAvatars( result.avatar_urls || {} );
		setHasAvatar( Boolean( result.has_avatar ), Boolean( result.has_gravatar ) );
		window.newspackUI?.notices?.createNotice( result.message );
		button.focus();
	};

	button.addEventListener( 'click', event => {
		event.preventDefault();
		if ( ! isBusy() ) {
			input.click();
		}
	} );

	removeButton?.addEventListener( 'click', event => {
		event.preventDefault();
		if ( ! isBusy() ) {
			send( 'remove', removeButton );
		}
	} );

	input.addEventListener( 'change', () => {
		// The visible label still opens the picker while a photo is uploading.
		if ( isBusy() ) {
			input.value = '';
			return;
		}
		const file = input.files?.[ 0 ];
		if ( ! file ) {
			return;
		}
		const maxSize = parseInt( form.querySelector< HTMLInputElement >( 'input[name="MAX_FILE_SIZE"]' )?.value || '', 10 );
		if ( maxSize && file.size > maxSize ) {
			input.value = '';
			showError( form.dataset.errorTooLarge || '', button );
			button.focus();
			return;
		}
		send( 'upload', button );
	} );
}

domReady( () => {
	document.querySelectorAll< HTMLFormElement >( '.newspack-my-account__avatar-form' ).forEach( enhanceAvatarForm );
} );
