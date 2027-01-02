const errors = new Set< HTMLElement >();

/** Close a message and turn off its Undo, moving focus to an element if it was on the message. */
export type Dismiss = ( focusTarget: HTMLElement ) => void;

/**
 * Get the function that dismisses a notice.
 *
 * @param notice    The notice.
 * @param onDismiss What else to do.
 * @return The function.
 */
const getDismiss =
	( notice?: HTMLElement, onDismiss?: () => void ): Dismiss =>
	focusTarget => {
		onDismiss?.();
		if ( ! notice?.classList.contains( 'active' ) ) {
			return;
		}
		if ( notice.contains( notice.ownerDocument.activeElement ) ) {
			focusTarget.focus();
		}
		window.newspackUI?.notices?.closeNotice( notice );
	};

/**
 * Run a callback when a link that acts as a button is used, with the pointer or either key.
 *
 * @param element  The link.
 * @param callback The callback.
 */
export function onActivate( element: HTMLElement, callback: ( event: Event ) => void ): void {
	element.addEventListener( 'click', event => {
		event.preventDefault();
		callback( event );
	} );
	element.addEventListener( 'keydown', event => {
		if ( ' ' === event.key ) {
			event.preventDefault();
			if ( ! event.repeat ) {
				callback( event );
			}
		}
	} );
}

/**
 * Tell the reader what happened, with a way to undo it. Clears earlier errors, which stay
 * open until closed and would contradict it.
 *
 * @param message The message.
 * @param onUndo  What Undo does. Leave out for no Undo.
 * @return Dismisses the message.
 */
export function showMessage( message: string, onUndo?: () => void ): Dismiss {
	const notices = window.newspackUI?.notices;
	if ( ! notices ) {
		return getDismiss();
	}
	errors.forEach( error => error.classList.contains( 'active' ) && notices.closeNotice( error ) );
	errors.clear();
	if ( ! onUndo ) {
		return getDismiss( notices.createNotice( message ) );
	}
	const item = document.createElement( 'div' );
	item.className = 'newspack-ui__snackbar__item';
	item.dataset.type = 'success';
	item.dataset.autohide = 'true';
	const content = document.createElement( 'div' );
	content.className = 'newspack-ui__snackbar__content';
	const undo = document.createElement( 'a' );
	undo.href = '#';
	undo.setAttribute( 'role', 'button' );
	undo.textContent = window.newspack_saved_stories!.labels.undo;
	let used = false;
	onActivate( undo, () => {
		if ( used ) {
			return;
		}
		used = true;
		notices.closeNotice( item );
		onUndo();
	} );
	content.append( message, ' ', undo );
	item.append( content );
	notices.openNotice( item );
	return getDismiss( item, () => {
		used = true;
	} );
}

/**
 * Tell the reader something failed. The same error is announced again each time.
 *
 * @param message The message.
 * @return Dismisses the error.
 */
export function showError( message: string ): Dismiss {
	const notice = window.newspackUI?.notices?.createNotice( message, 'error' );
	if ( notice ) {
		errors.add( notice );
	}
	return getDismiss( notice );
}
