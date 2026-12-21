import { getInitialFocus, isProgrammaticFocus } from '../newspack-ui/js/focus';
import { getApiNonce, refreshApiNonce } from '../reader-activation/session';

/**
 * Listeners of the current open, dropped on close or the next open so they never stack.
 *
 * @type {AbortController|null}
 */
let currentController: AbortController | null = null;

/**
 * How long an open modal waits for the reader's lists, in milliseconds.
 */
const REFRESH_TIMEOUT = 10000;

const LOADING_CLASS = 'newspack-newsletters-signup--loading';

/**
 * Get the newsletters signup modal container.
 *
 * @return {HTMLElement} The modal container.
 */
export function getModalContainer(): NewspackNewslettersSignupContainer | null {
	return document.querySelector< NewspackNewslettersSignupContainer >( '.newspack-newsletters-signup-modal .newspack-newsletters-signup' );
}

/**
 * Request the signup form for the current reader.
 *
 * @return {Promise<HTMLFormElement|null>} The form, or null if it can't be had.
 */
async function fetchForm(): Promise< HTMLFormElement | null > {
	try {
		// Signing in and verifying an email each start a session, which the page's nonce, if it
		// has one, doesn't belong to. If a new one can't be had, the page's own may still be good,
		// and is refused if not. A reader who isn't signed in gets a visitor's lists.
		const nonce = ( await refreshApiNonce() ) || getApiNonce();
		if ( ! nonce ) {
			return null;
		}
		const newslettersUrl =
			window.newspack_reader_activation_newsletters?.newsletters_url || '/wp-json/newspack/v1/reader-newsletter-signup-lists';
		const res = await fetch( newslettersUrl, {
			credentials: 'same-origin',
			headers: 'string' === typeof nonce ? { 'X-WP-Nonce': nonce } : {},
		} );
		if ( ! res.ok ) {
			return null;
		}
		const { html } = await res.json();
		return new DOMParser().parseFromString( html || '', 'text/html' ).querySelector< HTMLFormElement >( '.newspack-newsletters-signup form' );
	} catch {
		return null;
	}
}

/**
 * Refresh the newsletters signup modal content. Lists the reader can see are left as they are.
 *
 * The state is kept on the container because several scripts on the page bundle
 * their own copy of this module, and the one that refreshes may not be the one that opens.
 */
export async function refreshNewslettersSignupModal() {
	const container = getModalContainer();
	if ( ! container ) {
		return;
	}

	const refresh: Promise< void > = fetchForm().then( newForm => {
		if ( container.pendingRefresh !== refresh ) {
			// A later refresh knows more about the reader.
			return;
		}
		container.pendingRefresh = undefined;
		const isOpen = 'open' === container.closest< HTMLElement >( '.newspack-newsletters-signup-modal' )?.dataset.state;
		if ( ! newForm || ( isOpen && ! container.classList.contains( LOADING_CLASS ) ) ) {
			return;
		}
		container.querySelector( 'form' )?.remove();
		container.appendChild( newForm );
		container.outdated = false;
		container.dispatchEvent( new Event( 'newspack:refresh' ) );
	} );
	container.outdated = true;
	container.pendingRefresh = refresh;
	await refresh;
}

/**
 * Wait for the pending refresh, and for any that replaces it meanwhile.
 *
 * @param {HTMLElement} container The modal container.
 */
async function refreshed( container: NewspackNewslettersSignupContainer ) {
	while ( container.pendingRefresh ) {
		await container.pendingRefresh;
	}
}

/**
 * Open the newsletters signup modal.
 *
 * @param {Object} config Configuration object.
 *
 * @return {void}
 */
export function openNewslettersSignupModal( config: NewspackNewslettersSignupModalConfig = {} ) {
	const container = getModalContainer();
	if ( ! container ) {
		if ( config?.onSuccess && typeof config.onSuccess === 'function' ) {
			config.onSuccess();
		}
		return;
	}

	const modal = container.closest< NewspackNewslettersSignupModalElement >( '.newspack-newsletters-signup-modal' );
	if ( ! modal ) {
		if ( config?.onSuccess && typeof config.onSuccess === 'function' ) {
			config.onSuccess();
		}
		return;
	}

	currentController?.abort();
	const controller = new AbortController();
	currentController = controller;
	const { signal } = controller;

	/**
	 * Close the modal.
	 *
	 * @param {boolean} dismiss Whether it's a dismiss action.
	 */
	const close = ( dismiss = true ) => {
		controller.abort();
		container.config = {};
		modal.setAttribute( 'data-state', 'closed' );
		if ( modal?.overlayId && window?.newspackReaderActivation?.overlays ) {
			window.newspackReaderActivation.overlays.remove( modal.overlayId );
		}
		const openerContent = container.querySelector( '.opener-content' );
		if ( openerContent ) {
			openerContent.remove();
		}
		if ( dismiss && config.onDismiss && typeof config.onDismiss === 'function' ) {
			config.onDismiss();
		}
	};

	const closeButtons = modal.querySelectorAll( 'button[data-close], .newspack-ui__modal__close' );
	if ( closeButtons?.length ) {
		closeButtons.forEach( closeButton => {
			closeButton.addEventListener(
				'click',
				function ( ev ) {
					ev.preventDefault();
					close();
				},
				{ signal }
			);
		} );
	}

	// Escape dismisses it like the close buttons, once the modal script has let it close or
	// the browser closes it anyway on a repeated Escape.
	modal.addEventListener(
		'cancel',
		event => {
			if ( event.target === modal && ( 'closed' === modal.dataset.state || ! event.cancelable ) ) {
				close();
			}
		},
		{ signal }
	);

	config.labels = {
		...config?.labels,
	};

	/** Attach config to the container. */
	container.config = config;

	container.newslettersSignupCallback = ( message, data ) => {
		if ( config?.closeOnSuccess ) {
			close( false );
		}
		if ( config?.onSuccess && typeof config.onSuccess === 'function' ) {
			config.onSuccess( message, data );
		}
	};

	if ( window?.newspackReaderActivation?.overlays ) {
		modal.overlayId = window.newspackReaderActivation.overlays.add();
	}

	// Populate email if not already set.
	const emailInput = modal.querySelector< HTMLElement >( 'strong.email' );
	if ( emailInput && ! emailInput.innerText ) {
		const reader = window?.newspackReaderActivation?.getReader();

		if ( reader?.email ) {
			emailInput.textContent = reader.email;
		} else {
			// Remove parent element of emailInput if no email is found.
			emailInput.parentElement!.remove();
		}
	}

	const prepareForm = () => {
		const form = container.querySelector( 'form' )!;

		if ( config?.content ) {
			const openerContent = document.createElement( 'div' );
			openerContent.classList.add( 'opener-content' );
			openerContent.innerHTML = config.content;
			form.insertBefore( openerContent, form.firstChild );
		}

		if ( config?.signupMethod ) {
			form.setAttribute( 'data-signup-method', config.signupMethod );
		}
	};

	if ( config?.replacesAuthModal ) {
		const authModal = document.querySelector< HTMLElement >( '.newspack-reader-auth-modal' );
		if ( authModal ) {
			authModal.style.display = 'none';
		}
	}
	modal.toggleAttribute( 'data-replaces-modal', !! config?.replacesAuthModal );

	container.classList.toggle( LOADING_CLASS, !! container.outdated );
	if ( ! container.outdated ) {
		prepareForm();
		modal.setAttribute( 'data-state', 'open' );
		return;
	}

	if ( ! container.pendingRefresh ) {
		// The last refresh failed.
		refreshNewslettersSignupModal();
	}
	modal.setAttribute( 'data-state', 'open' );

	const timeout = new Promise( resolve => setTimeout( resolve, REFRESH_TIMEOUT ) );
	Promise.race( [ refreshed( container ), timeout ] ).then( () => {
		if ( signal.aborted ) {
			return;
		}
		if ( container.outdated ) {
			// Nothing to offer. The lists on the page are a visitor's, so the reader moves on.
			close( false );
			if ( config?.onSuccess && typeof config.onSuccess === 'function' ) {
				config.onSuccess();
			}
			return;
		}
		prepareForm();
		container.classList.remove( LOADING_CLASS );
		// Focus goes where it would have gone had the lists been there, unless the reader moved it.
		const focused = modal.ownerDocument.activeElement;
		if ( modal.contains( focused ) && isProgrammaticFocus( focused ) ) {
			getInitialFocus( modal ).focus();
		}
	} );
}
