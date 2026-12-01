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
import { getNoticeIcon } from '../../newspack-ui/js/icons';

type AvatarResponse = {
	success: boolean;
	message: string;
	has_avatar: boolean;
	avatar_urls?: Record< string, string >;
};

const AVATAR_SELECTOR = '.newspack-my-account__avatar-preview, .newspack-my-account__avatar';
const ERROR_CLASS = 'newspack-my-account__avatar-error';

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

/**
 * Remove an error shown for the photo form.
 *
 * @param form The photo form.
 */
function clearError( form: HTMLFormElement ): void {
	const next = form.nextElementSibling;
	if ( next?.classList.contains( ERROR_CLASS ) ) {
		next.remove();
	}
}

/**
 * Show an error below the photo row, as the inline error notice the page prints
 * after a form post, and announce it.
 *
 * @param form    The photo form.
 * @param message Error message.
 */
function showError( form: HTMLFormElement, message: string ): void {
	clearError( form );
	const notice = document.createElement( 'div' );
	notice.className = `newspack-ui__notice newspack-ui__notice--error newspack-ui__spacing-bottom--5 ${ ERROR_CLASS }`;
	const icon = getNoticeIcon( 'error' );
	if ( icon ) {
		notice.appendChild( icon );
	}
	const text = document.createElement( 'p' );
	text.className = 'newspack-ui__spacing-top--0 newspack-ui__spacing-bottom--0';
	text.textContent = message;
	notice.appendChild( text );
	const announce = window.newspackUI?.announce;
	if ( typeof announce !== 'function' ) {
		notice.setAttribute( 'role', 'alert' );
	}
	form.after( notice );
	if ( typeof announce === 'function' ) {
		announce( message, true );
	}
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
	const hintId = input.getAttribute( 'aria-describedby' );
	if ( hintId ) {
		button.setAttribute( 'aria-describedby', hintId );
	}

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

	const setHasAvatar = ( hasAvatar: boolean ) => {
		const label = hasAvatar ? form.dataset.labelChange : form.dataset.labelUpload;
		if ( label ) {
			button.textContent = label;
		}
		if ( removeButton ) {
			removeButton.hidden = ! hasAvatar;
			removeButton.classList.toggle( 'hidden', ! hasAvatar );
		}
	};

	const send = async ( operation: 'upload' | 'remove', acting: HTMLButtonElement ) => {
		clearError( form );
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
			showError( form, result?.message || fallback );
			acting.focus();
			return;
		}
		updateAvatars( result.avatar_urls || {} );
		setHasAvatar( Boolean( result.has_avatar ) );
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
			showError( form, form.dataset.errorTooLarge || '' );
			button.focus();
			return;
		}
		send( 'upload', button );
	} );
}

domReady( () => {
	document.querySelectorAll< HTMLFormElement >( '.newspack-my-account__avatar-form' ).forEach( enhanceAvatarForm );
} );
