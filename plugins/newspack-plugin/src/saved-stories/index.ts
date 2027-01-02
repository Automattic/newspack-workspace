/**
 * The Save button on a story.
 *
 * The page may come from a cache, so the button is always printed as Save. This script turns
 * it to Saved for a reader who saved the story, and never keeps that state in the browser: it
 * comes from the server on each page, so it can't outlive the reader's session.
 */

/**
 * Internal dependencies
 */
import { domReady } from '../utils';
import { getCookie } from '../reader-activation/utils';
import { goToSignInPage, isPageMode } from '../reader-activation-auth/sign-in-page';
import { getErrorMessage, getStory, removeStory, SavedStoriesError, saveStory, type SavedState } from './api';
import {
	claimIntent,
	forgetAllIntents,
	forgetIntent,
	getIntent,
	identifyIntent,
	isFromThisTab,
	onIntentTaken,
	rememberIntent,
	tryIntent,
} from './intent';
import { onActivate, showError, showMessage, type Dismiss } from './snackbar';

import './style.scss';

const BUTTON_SELECTOR = '[data-newspack-save-story]';
const AUTH_COOKIE = 'np_auth_reader';

/**
 * Set up the page's Save buttons.
 *
 * @param ras The reader activation library.
 */
function init( ras: NewspackReaderActivation ): void {
	const data = window.newspack_saved_stories;
	const buttons = [ ...document.querySelectorAll< HTMLElement >( BUTTON_SELECTOR ) ];
	if ( ! data?.button || ! buttons.length ) {
		return;
	}
	const { labels, button: buttonLabels } = data;
	const postId = Number( data.post_id );
	let isSaved = false;
	let isBusy = false;
	let isToggleQueued = false;
	let hasActed = false;
	let isAwaitingSignIn = false;
	let isAuthenticated = !! ras.getReader()?.authenticated;
	let lastUsed = buttons[ 0 ];
	let dismissLast: Dismiss | null = null;

	/**
	 * Clear the last message about the story. Once the reader saves or removes it again, the
	 * message is out of date, and its Undo would do the wrong thing.
	 */
	const clearMessage = () => {
		dismissLast?.( lastUsed );
		dismissLast = null;
	};

	const tell = ( message: string, onUndo?: () => void ) => {
		clearMessage();
		dismissLast = showMessage( message, onUndo );
	};

	const tellError = ( message: string ) => {
		clearMessage();
		dismissLast = showError( message );
	};

	const show = ( saved: boolean ) => {
		isSaved = saved;
		buttons.forEach( button => {
			button.setAttribute( 'aria-pressed', String( saved ) );
			button.setAttribute( 'aria-label', saved ? buttonLabels.saved_name : buttonLabels.save_name );
			const label = button.querySelector( '.newspack-save-story__label' );
			if ( label ) {
				label.textContent = saved ? buttonLabels.saved : buttonLabels.save;
			}
		} );
	};

	const getEmail = () => getCookie( AUTH_COOKIE ) || ras.getReader()?.email || '';

	const isSignedIn = () => !! window.newspack_ras_config?.is_logged_in || !! ras.getReader()?.authenticated || !! getCookie( AUTH_COOKIE );

	/**
	 * Wait for the sign-in flow to leave the screen, then run a callback. Some flows end by
	 * reloading the page, which stays on screen until the next one arrives; the callback then
	 * never runs here, and the next page picks it up.
	 */
	const whenModalsClose = ( callback: () => void ) => {
		let quietChecks = 0;
		const stop = () => {
			clearInterval( interval );
			window.removeEventListener( 'beforeunload', stop );
		};
		window.addEventListener( 'beforeunload', stop );
		const interval = setInterval( () => {
			const isOpen = ras.overlays.get().length > 0 || !! document.querySelector( '.newspack-ui__modal-container[data-state="open"]' );
			quietChecks = isOpen ? 0 : quietChecks + 1;
			if ( quietChecks > 1 ) {
				stop();
				callback();
			}
		}, 150 );
	};

	/**
	 * Tell the reader the story is saved. Undo is only for a save that added it, since it would
	 * otherwise delete an earlier save and its date.
	 */
	const announceSave = ( created: boolean ) => tell( labels.saved, created ? () => undo( false ) : undefined );

	/**
	 * Tell a reader who just signed in that the story is saved. The next page can still tell
	 * them again for a moment, in case this one is about to reload.
	 */
	const announceAfterSignIn = ( created: boolean ) => {
		announceSave( created );
		setTimeout( () => forgetIntent( postId ), 2000 );
	};

	/**
	 * Save or remove the story, showing the result at once and taking it back on failure.
	 */
	const setSaved = async ( saved: boolean, savedAt = 0, triedAgo = 0 ): Promise< SavedState | null > => {
		if ( isBusy ) {
			return null;
		}
		const previous = isSaved;
		clearMessage();
		isBusy = true;
		hasActed = true;
		show( saved );
		try {
			const state = await ( saved ? saveStory( postId, savedAt, triedAgo ) : removeStory( postId ) );
			if ( isToggleQueued ) {
				setTimeout( toggle );
			}
			return state;
		} catch ( error ) {
			const reason = error instanceof SavedStoriesError ? error.reason : 'failed';
			show( 'signed_out' === reason || 'account_changed' === reason ? false : previous );
			throw error;
		} finally {
			isBusy = false;
			isToggleQueued = false;
		}
	};

	const handleFailure = ( error: unknown, saved: boolean ) => {
		if ( error instanceof SavedStoriesError && 'signed_out' === error.reason ) {
			try {
				ras.setAuthenticated( false );
			} catch {
				// The library knows of no reader to sign out.
			}
			if ( saved ) {
				signIn();
				return;
			}
		}
		tellError( getErrorMessage( error, saved ? labels.save_failed : labels.remove_failed ) );
	};

	const undo = async ( saved: boolean, savedAt = 0 ) => {
		forgetIntent( postId );
		lastUsed.focus();
		try {
			if ( await setSaved( saved, savedAt ) ) {
				tell( saved ? labels.saved : labels.removed );
			}
		} catch ( error ) {
			handleFailure( error, saved );
		}
	};

	const toggle = async () => {
		forgetIntent( postId );
		const saved = ! isSaved;
		try {
			const result = await setSaved( saved );
			if ( ! result ) {
				return;
			}
			if ( saved ) {
				announceSave( !! result.created );
			} else {
				tell( labels.removed, () => undo( true, result.saved_at ) );
			}
		} catch ( error ) {
			handleFailure( error, saved );
		}
	};

	/**
	 * Save the story for a reader who has just signed in, and tell them once the page is theirs again.
	 * A page that reloads meanwhile cuts the request short, which is no failure: the next page saves.
	 */
	const saveAfterSignIn = async () => {
		let isLeaving = false;
		const leave = () => {
			isLeaving = true;
		};
		window.addEventListener( 'beforeunload', leave );
		if ( getIntent( postId ) ) {
			identifyIntent( postId, getEmail() );
		} else {
			rememberIntent( postId, getEmail() );
		}
		try {
			const result = await setSaved( true, 0, tryIntent( postId ) );
			if ( ! result ) {
				return;
			}
			whenModalsClose( () => announceAfterSignIn( !! result.created ) );
		} catch ( error ) {
			if ( isLeaving ) {
				return;
			}
			forgetIntent( postId );
			whenModalsClose( () => tellError( getErrorMessage( error, labels.save_failed ) ) );
		} finally {
			window.removeEventListener( 'beforeunload', leave );
		}
	};

	const signIn = () => {
		const hasModal = !! document.querySelector( '.newspack-reader-auth-modal .newspack-reader-auth' );
		rememberIntent( postId, getEmail() );
		if ( isPageMode() || ! hasModal || ! ras.openAuthModal ) {
			goToSignInPage();
			return;
		}
		const text = document.createElement( 'p' );
		text.className = 'newspack-ui__color-text-gray';
		text.dataset.action = 'signin';
		text.textContent = labels.sign_in_text;
		isAwaitingSignIn = true;
		ras.openAuthModal( {
			skipAuthenticatedCheck: true,
			skipSuccess: true,
			closeOnSuccess: true,
			trigger: lastUsed,
			labels: {
				signin: { ...window.newspack_reader_activation_labels.signin, title: labels.sign_in_title },
				register: window.newspack_reader_activation_labels.register,
			},
			content: text.outerHTML,
			onDismiss: () => {
				isAwaitingSignIn = false;
				forgetIntent( postId );
			},
		} );
	};

	/**
	 * Show what the server says, for a page that may be older than the reader's session.
	 */
	const showFromServer = () => {
		hasActed = false;
		getStory( postId )
			.then( state => ! hasActed && show( state.saved ) )
			.catch( () => {} );
	};

	show( !! data.is_saved );

	buttons.forEach( button =>
		onActivate( button, () => {
			lastUsed = button;
			if ( isBusy ) {
				isToggleQueued = ! isToggleQueued;
				return;
			}
			if ( isSignedIn() ) {
				toggle();
			} else {
				signIn();
			}
		} )
	);

	ras.on( 'reader', () => {
		const wasAuthenticated = isAuthenticated;
		isAuthenticated = !! ras.getReader()?.authenticated;
		if ( isAuthenticated && isAwaitingSignIn ) {
			isAwaitingSignIn = false;
			saveAfterSignIn();
		} else if ( isAwaitingSignIn ) {
			identifyIntent( postId, getEmail() );
		} else if ( wasAuthenticated && ! isAuthenticated ) {
			forgetAllIntents();
			show( false );
		}
	} );

	// The emailed link opens another tab, which saves the story there.
	onIntentTaken( postId, () => {
		isAwaitingSignIn = false;
	} );

	ras.on( 'session', ( { detail } ) => {
		const savedStories = detail?.saved_stories;
		// The list may predate a save made on this page.
		if ( ! hasActed && Array.isArray( savedStories ) ) {
			show( savedStories.map( Number ).includes( postId ) );
		}
	} );

	// The browser can bring back a page as it was left, after the reader signed out or changed.
	let cookieWhenLeft = '';
	window.addEventListener( 'pagehide', () => {
		cookieWhenLeft = getCookie( AUTH_COOKIE );
	} );
	window.addEventListener( 'pageshow', event => {
		if ( event.persisted && ! isAwaitingSignIn && ! getCookie( AUTH_COOKIE ) && isFromThisTab( postId ) ) {
			forgetIntent( postId );
		}
		if ( event.persisted && getCookie( AUTH_COOKIE ) !== cookieWhenLeft ) {
			show( false );
			if ( getCookie( AUTH_COOKIE ) ) {
				showFromServer();
			}
		}
	} );

	if ( ! isSignedIn() ) {
		// The reader came back to this tab without signing in.
		if ( isFromThisTab( postId ) ) {
			forgetIntent( postId );
		}
	} else if ( claimIntent( postId, getEmail() ) ) {
		saveAfterSignIn();
	} else if ( ! window.newspack_ras_config?.is_logged_in && getCookie( AUTH_COOKIE ) ) {
		// The browser kept a copy of the page from before the reader signed in.
		showFromServer();
	}
}

window.newspackRAS = window.newspackRAS || [];
window.newspackRAS.push( ras => domReady( () => init( ras ) ) );
