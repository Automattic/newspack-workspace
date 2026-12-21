import { getApiNonce, refreshApiNonce } from '../reader-activation/session';
import { EVENTS, on } from '../reader-activation/events';

/**
 * Listeners of the current open, dropped on close or the next open so they never stack.
 *
 * @type {AbortController|null}
 */
let currentController: AbortController | null = null;

/**
 * How long opening the modal waits for a refresh, in milliseconds.
 */
const REFRESH_TIMEOUT = 5000;

/**
 * Get the newsletters signup modal container.
 *
 * @return {HTMLElement} The modal container.
 */
export function getModalContainer(): NewspackNewslettersSignupContainer | null {
	return document.querySelector< NewspackNewslettersSignupContainer >( '.newspack-newsletters-signup-modal .newspack-newsletters-signup' );
}

/**
 * Request the modal's markup for the current reader.
 *
 * @param {string|symbol|null} nonce API nonce. Anything but a string requests it as a visitor.
 *
 * @return {Promise<Response>} The response.
 */
function fetchModal( nonce: string | symbol | null ): Promise< Response > {
	const newslettersUrl = window.newspack_reader_activation_newsletters?.newsletters_url || '/wp-json/newspack/v1/reader-newsletter-signup-lists';
	return fetch( newslettersUrl, {
		credentials: 'same-origin',
		headers: 'string' === typeof nonce ? { 'X-WP-Nonce': nonce } : {},
	} );
}

/**
 * Request the signup form for the current reader.
 *
 * @return {Promise<HTMLFormElement|null>} The form, or null if it can't be had.
 */
async function fetchForm(): Promise< HTMLFormElement | null > {
	try {
		// Session hydration works once per login, so after a checkout it may have gone to the
		// checkout frame and left this page without a nonce.
		let res = await fetchModal( getApiNonce() || ( await refreshApiNonce() ) );
		if ( 403 === res.status ) {
			// Verifying an email starts a new session, which the page's nonce doesn't belong to.
			res = await fetchModal( await refreshApiNonce() );
		}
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
 * Refresh the newsletters signup modal content. An open modal is left as it is.
 *
 * The pending refresh is kept on the container because several scripts on the page bundle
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
		if ( ! newForm || 'open' === container.closest< HTMLElement >( '.newspack-newsletters-signup-modal' )?.dataset.state ) {
			return;
		}
		container.querySelector( 'form' )?.remove();
		container.appendChild( newForm );
		container.dispatchEvent( new Event( 'newspack:refresh' ) );
	} );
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

// Automatically refresh newsletter modal when session is hydrated.
on( EVENTS.session, refreshNewslettersSignupModal );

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

	// Claimed before the wait, so nothing else opens over the page in the meantime.
	if ( window?.newspackReaderActivation?.overlays ) {
		modal.overlayId = window.newspackReaderActivation.overlays.add();
	}

	const show = () => {
		if ( signal.aborted ) {
			return;
		}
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

		modal.setAttribute( 'data-state', 'open' );
	};

	if ( container.pendingRefresh ) {
		// The lists on the page are out of date, and can't change once the reader sees them.
		const timeout = new Promise( resolve => setTimeout( resolve, REFRESH_TIMEOUT ) );
		Promise.race( [ refreshed( container ), timeout ] ).then( show );
	} else {
		show();
	}
}
