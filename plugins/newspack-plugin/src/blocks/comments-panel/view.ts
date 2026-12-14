/**
 * Comments Panel Block — Frontend Script
 *
 * One panel per page (id="newspack-comments-panel"), controlled by any number of
 * trigger buttons. Handles opening and closing the panel, plus the comment-specific
 * behaviors inside it: inline pagination, inline form submission, loading state,
 * and auto-opening when the page loads on a comment link or paginated view.
 */

/**
 * WordPress dependencies
 */
import domReady from '@wordpress/dom-ready';
import { travelDuration } from 'newspack-motion';

/**
 * Internal dependencies
 */
import { lockScrollbarGutter, unlockScrollbarGutter } from '../../shared/js/scrollbar-gutter';

import { getNoticeIcon } from '../../newspack-ui/js/icons';
import { getTransitionTime } from '../../newspack-ui/js/utils';

const PANEL_ID = 'newspack-comments-panel';
const BODY_OPEN_CLASS = 'comments-panel-open';

// Authors can type any id or class into post content, so panel and trigger
// markup found inside it is skipped. This narrows what the script picks up but
// isn't a boundary: stray closing tags can move markup out of the wrapper. The
// URL and response-type checks below are what limit what the panel can load.
const POST_CONTENT_SELECTOR = '.wp-block-post-content, .entry-content';
const isOutsidePostContent = ( el: Element ) => ! el.closest( POST_CONTENT_SELECTOR );

/**
 * Returns the server-rendered panel in a document, skipping copies in post content.
 *
 * @param root Document to search.
 * @return The panel element, or undefined.
 */
const findPanel = ( root: Document ): HTMLElement | undefined =>
	Array.from( root.querySelectorAll< HTMLElement >( `[id="${ PANEL_ID }"]` ) ).find( isOutsidePostContent );

const isSameOrigin = ( href: string ): boolean => new URL( href, window.location.href ).origin === window.location.origin;

const sameValues = ( a: string[], b: string[] ) => a.length === b.length && a.every( ( value, i ) => value === b[ i ] );

/**
 * Whether a URL is one of the post's comment pages: the post's permalink plus a
 * comment page number. Core's numbered page links carry over the reader's own
 * query parameters (a `utm_source`, say) while its next/previous links don't,
 * so a link may also carry parameters from the reader's address, but only for
 * keys the permalink doesn't use. Keys the permalink does use (`p` on plain
 * permalinks) must match it exactly, every value included.
 *
 * @param href URL to check.
 * @return Whether the URL can be loaded into the panel.
 */
const isOwnCommentPage = ( href: string ): boolean => {
	// Printed by the panel's render callback in an inline script, which post
	// content can't write; panel markup can be faked from post content.
	const permalink = window.newspackCommentsPanel?.permalink;
	if ( typeof permalink !== 'string' || ! permalink ) {
		return false;
	}
	const link = new URL( href, window.location.href );
	const post = new URL( permalink, window.location.href );
	const basePath = ( url: URL ) => url.pathname.replace( /\/comment-page-\d+\/?$/i, '' ).replace( /\/+$/, '' );
	if ( ! isSameOrigin( link.href ) || link.origin !== post.origin || basePath( link ) !== basePath( post ) ) {
		return false;
	}
	const current = new URLSearchParams( window.location.search );
	const linkParams = new URLSearchParams( link.search );
	const postParams = new URLSearchParams( post.search );
	const keys = new Set( [ ...linkParams.keys(), ...postParams.keys() ] );
	keys.delete( 'cpage' );
	return Array.from( keys ).every( key =>
		postParams.has( key )
			? sameValues( linkParams.getAll( key ), postParams.getAll( key ) )
			: sameValues( linkParams.getAll( key ), current.getAll( key ) )
	);
};

/**
 * Whether a form action is this site's comment handler.
 *
 * @param action Form action URL.
 * @return Whether the form can be submitted inline.
 */
const isCommentHandler = ( action: string ): boolean => {
	return isSameOrigin( action ) && new URL( action, window.location.href ).pathname.endsWith( '/wp-comments-post.php' );
};

// Only HTML pages are parsed and swapped in; any other response type could carry
// markup that becomes live once parsed as HTML.
const isHtmlResponse = ( response: Response ): boolean => ( response.headers.get( 'content-type' ) || '' ).toLowerCase().startsWith( 'text/html' );

const getScrollBehavior = () => ( window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ? 'auto' : 'smooth' );

// Focusable element selector.
const FOCUSABLE_SELECTOR =
	'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), ' +
	'textarea:not([disabled]), [tabindex]:not([tabindex="-1"]), iframe, object, embed, ' +
	'[contenteditable="true"]';

/**
 * Returns all visible, focusable elements within a container.
 *
 * @param container
 * @return Visible, focusable elements within the container.
 */
const getVisibleFocusable = ( container: HTMLElement ): HTMLElement[] =>
	Array.from( container.querySelectorAll< HTMLElement >( FOCUSABLE_SELECTOR ) ).filter( el => {
		try {
			const rect = el.getBoundingClientRect();
			const style = window.getComputedStyle( el );
			return rect.width > 0 && rect.height > 0 && style.visibility !== 'hidden' && style.display !== 'none' && ! el.hasAttribute( 'hidden' );
		} catch {
			return false;
		}
	} );

/**
 * Creates the single comments panel controller for the page.
 *
 * @param panel    The panel element (#newspack-comments-panel).
 * @param triggers All trigger buttons that control the panel.
 */
const createCommentsPanel = ( panel: HTMLElement, triggers: HTMLElement[] ) => {
	const closeBtn = panel.querySelector< HTMLElement >( '.comments-panel__close' );

	let isOpen = false;
	let lastFocused: HTMLElement | null = null;
	let focusTrapCleanup: ( () => void ) | null = null;
	let escCleanup: ( () => void ) | null = null;

	// Move the panel to document.body once so position:fixed works regardless of
	// ancestor CSS transforms / stacking contexts.
	document.body.appendChild( panel );

	const scrim = document.createElement( 'div' );
	scrim.className = 'comments-panel__scrim alignfull';
	scrim.setAttribute( 'aria-hidden', 'true' );
	if ( panel.dataset.overlayColor ) {
		scrim.style.background = panel.dataset.overlayColor;
	}
	panel.after( scrim );

	// ─── Open/close: overlay, slide animation, focus trap, and trigger wiring ────

	const slideIn = () => {
		void panel.offsetHeight;
		panel.classList.add( 'comments-panel__panel--open' );
	};

	const slideOut = () => {
		panel.classList.remove( 'comments-panel__panel--open' );
	};

	const trapFocus = () => {
		const handleKeyDown = ( e: KeyboardEvent ) => {
			if ( e.key !== 'Tab' ) {
				return;
			}
			const focusable = getVisibleFocusable( panel );
			if ( ! focusable.length ) {
				e.preventDefault();
				return;
			}
			const first = focusable[ 0 ];
			const last = focusable[ focusable.length - 1 ];
			const active = panel.ownerDocument.activeElement;
			if ( e.shiftKey && active === first ) {
				e.preventDefault();
				last.focus();
			} else if ( ! e.shiftKey && active === last ) {
				e.preventDefault();
				first.focus();
			}
		};
		// Tab presses inside iframes (e.g. Disqus) never reach this document, so
		// also pull focus back if it lands outside the panel.
		const handleFocusIn = ( e: FocusEvent ) => {
			if ( panel.contains( e.target as Node ) ) {
				return;
			}
			const first = getVisibleFocusable( panel )[ 0 ] || closeBtn;
			if ( first ) {
				first.focus();
			}
		};
		document.addEventListener( 'keydown', handleKeyDown, true );
		document.addEventListener( 'focusin', handleFocusIn );
		return () => {
			document.removeEventListener( 'keydown', handleKeyDown, true );
			document.removeEventListener( 'focusin', handleFocusIn );
		};
	};

	const openPanel = () => {
		if ( isOpen ) {
			return;
		}
		isOpen = true;
		lastFocused = panel.ownerDocument.activeElement as HTMLElement | null;

		const duration = `${ travelDuration( panel.offsetWidth ) }ms`;
		panel.style.setProperty( '--comments-panel-slide-duration', duration );
		scrim.style.setProperty( '--comments-panel-slide-duration', duration );

		slideIn();

		triggers.forEach( t => t.setAttribute( 'aria-expanded', 'true' ) );
		panel.setAttribute( 'aria-hidden', 'false' );
		panel.removeAttribute( 'inert' );
		lockScrollbarGutter();
		document.body.classList.add( BODY_OPEN_CLASS );

		scrim.classList.add( 'comments-panel__scrim--open' );

		focusTrapCleanup = trapFocus();

		const onEsc = ( e: KeyboardEvent ) => {
			if ( e.key === 'Escape' ) {
				closePanel();
			}
		};
		document.addEventListener( 'keydown', onEsc );
		escCleanup = () => document.removeEventListener( 'keydown', onEsc );

		setTimeout( () => {
			const firstFocusable = getVisibleFocusable( panel )[ 0 ] || closeBtn;
			if ( firstFocusable && document.contains( firstFocusable ) ) {
				firstFocusable.focus();
			}
		}, 50 );
	};

	const closePanel = () => {
		if ( ! isOpen ) {
			return;
		}
		isOpen = false;

		if ( focusTrapCleanup ) {
			focusTrapCleanup();
			focusTrapCleanup = null;
		}
		if ( escCleanup ) {
			escCleanup();
			escCleanup = null;
		}

		triggers.forEach( t => t.setAttribute( 'aria-expanded', 'false' ) );
		panel.setAttribute( 'aria-hidden', 'true' );
		panel.setAttribute( 'inert', '' );
		document.body.classList.remove( BODY_OPEN_CLASS );
		unlockScrollbarGutter();

		if ( lastFocused && document.contains( lastFocused ) ) {
			lastFocused.focus();
		}

		scrim.classList.remove( 'comments-panel__scrim--open' );
		slideOut();
	};

	triggers.forEach( trigger => {
		trigger.addEventListener( 'click', () => ( isOpen ? closePanel() : openPanel() ) );
	} );

	scrim.addEventListener( 'click', closePanel );

	if ( closeBtn ) {
		closeBtn.addEventListener( 'click', e => {
			e.preventDefault();
			closePanel();
		} );
	}

	// ─── Comment behaviors: inline pagination and form submission ────────────────

	const getCommentIds = () => new Set( Array.from( panel.querySelectorAll( '[id^="comment-"]' ), el => el.id ) );

	// The swap removes whatever had focus, so move it to the new comment or the
	// comments heading to keep keyboard and screen reader users inside the panel.
	const focusWithin = ( el: Element | null ) => {
		if ( ! isOpen || ! el ) {
			return;
		}
		if ( ! el.hasAttribute( 'tabindex' ) ) {
			el.setAttribute( 'tabindex', '-1' );
		}
		( el as HTMLElement ).focus( { preventScroll: true } );
	};

	// Swaps the .wp-block-comments element inside the panel with the one in the
	// fetched document, updates the URL, and moves scroll and focus. Pass the
	// comment IDs present before a submission to land on the newly posted comment;
	// the redirect's #comment-N can't be used because Response.url drops fragments.
	const swapCommentsBlock = ( doc: Document, finalUrl: string, previousCommentIds: Set< string > | null = null ): boolean => {
		const commentsBlock = panel.querySelector( '.wp-block-comments' );
		if ( ! commentsBlock ) {
			return false;
		}
		const newBlock = findPanel( doc )?.querySelector( '.wp-block-comments' );
		if ( ! newBlock ) {
			return false;
		}
		commentsBlock.replaceWith( newBlock );

		// Take the highest unseen ID: comment IDs only increase, and when the redirect
		// lands on a different comments page every comment on it is unseen.
		// Reassigned inside the forEach closure below; widen the initializer so flow
		// analysis keeps `Element | null` rather than narrowing to the `null` literal.
		let newComment: Element | null = null as Element | null;
		if ( previousCommentIds ) {
			const commentNumber = ( el: Element ) => parseInt( el.id.replace( 'comment-', '' ), 10 );
			Array.from( newBlock.querySelectorAll( '[id^="comment-"]' ) )
				.filter( el => /^comment-\d+$/.test( el.id ) && ! previousCommentIds.has( el.id ) )
				.forEach( el => {
					if ( ! newComment || commentNumber( el ) > commentNumber( newComment ) ) {
						newComment = el;
					}
				} );
		}

		const url = new URL( finalUrl );
		if ( newComment ) {
			url.hash = newComment.id;
		}
		history.replaceState( null, doc.title, url.href );

		if ( newComment ) {
			focusWithin( newComment );
			setTimeout( () => ( newComment as Element ).scrollIntoView( { behavior: getScrollBehavior(), block: 'start' } ), 100 );
		} else {
			// Scroll to the heading rather than the panel top: the comment form sits
			// above it and would otherwise hide where focus went.
			const heading = newBlock.querySelector( '.wp-block-comments-title' );
			focusWithin( heading || newBlock );
			if ( heading ) {
				heading.scrollIntoView( { block: 'start' } );
			} else {
				panel.scrollTop = 0;
			}
		}

		return true;
	};

	const setLoading = ( block: HTMLElement, loading: boolean ) => {
		block.style.opacity = loading ? '0.4' : '';
		block.style.pointerEvents = loading ? 'none' : '';
	};

	const loadCommentPage = ( url: string ) => {
		const commentsBlock = panel.querySelector< HTMLElement >( '.wp-block-comments' );
		if ( ! commentsBlock ) {
			return;
		}
		setLoading( commentsBlock, true );
		fetch( url )
			.then( response => {
				// A redirect can land elsewhere, so check where the response came from too.
				if ( ! response.ok || ! isHtmlResponse( response ) || ! isSameOrigin( response.url ) ) {
					throw new Error( response.statusText );
				}
				const finalUrl = response.url;
				return response.text().then( html => ( { html, finalUrl } ) );
			} )
			.then( ( { html, finalUrl } ) => {
				const doc = new DOMParser().parseFromString( html, 'text/html' );
				if ( ! swapCommentsBlock( doc, finalUrl ) ) {
					window.location.href = finalUrl;
				}
			} )
			.catch( () => {
				window.location.href = url;
			} );
	};

	const showCommentFormError = ( form: HTMLFormElement, message: string ) => {
		let noticeEl: Element | null = form.querySelector( '.newspack-ui__notice--error' );
		if ( ! noticeEl ) {
			const wrapper = document.createElement( 'div' );
			wrapper.className = 'newspack-ui';
			noticeEl = document.createElement( 'p' );
			noticeEl.className = 'newspack-ui__notice newspack-ui__notice--error';
			noticeEl.setAttribute( 'role', 'alert' );
			wrapper.appendChild( noticeEl );
			form.prepend( wrapper );
		}
		noticeEl.textContent = message;
		const icon = getNoticeIcon( 'error' );
		if ( icon ) {
			noticeEl.prepend( icon );
		}
	};

	let isSubmitting = false;

	const submitCommentForm = ( form: HTMLFormElement ) => {
		const commentsBlock = panel.querySelector< HTMLElement >( '.wp-block-comments' );
		if ( ! commentsBlock ) {
			return;
		}
		isSubmitting = true;
		const previousCommentIds = getCommentIds();
		setLoading( commentsBlock, true );

		const showError = ( message?: string ) => {
			isSubmitting = false;
			setLoading( commentsBlock, false );
			showCommentFormError( form, ( message || panel.dataset.errorMessage ) as string );
		};

		fetch( form.action, {
			method: 'POST',
			body: new FormData( form ),
			redirect: 'follow',
		} ).then(
			response => {
				if ( response.status === 429 ) {
					showError( panel.dataset.rateLimitMessage );
					return;
				}
				// Core only redirects once the comment is saved, so a redirect is followed
				// rather than reported as a failure. A redirect to another site usually
				// never gets here: the browser blocks reading it and the request fails.
				if ( ! isHtmlResponse( response ) || ! isSameOrigin( response.url ) ) {
					// Never parse a body from here.
					if ( response.ok && response.redirected ) {
						window.location.href = response.url;
						return;
					}
					showError();
					return;
				}
				// The server has handled the comment from here on, so never re-submit it:
				// that would post it twice or replay the same error. Validation and
				// duplicate errors come back as a wp_die() page, so surface its message.
				return response
					.text()
					.then( html => {
						const doc = new DOMParser().parseFromString( html, 'text/html' );
						if ( response.ok && swapCommentsBlock( doc, response.url, previousCommentIds ) ) {
							isSubmitting = false;
							return;
						}
						// The destination has no comments to swap in (e.g. a filtered thank-you
						// page), so go there.
						if ( response.ok && response.redirected ) {
							window.location.href = response.url;
							return;
						}
						showError( doc.querySelector( '.wp-die-message' )?.textContent!.trim() );
					} )
					.catch( () => showError() );
			},
			() => {
				// The request never got a response, so fall back to a regular submission.
				// WordPress's comment form has <input name="submit"> which shadows the
				// native form.submit(); call the prototype method directly.
				HTMLFormElement.prototype.submit.call( form );
			}
		);
	};

	// Load this post's comment pages inline; any other link navigates normally.
	panel.addEventListener( 'click', event => {
		const link = ( event.target as Element ).closest< HTMLAnchorElement >( '.wp-block-comments-pagination a' );
		if ( ! link || ! isOwnCommentPage( link.href ) ) {
			return;
		}
		event.preventDefault();
		loadCommentPage( link.href );
	} );

	// Submit comments inline to keep the panel open; any other form submits normally.
	panel.addEventListener( 'submit', event => {
		const form = ( event.target as Element ).closest< HTMLFormElement >( '#commentform' );
		if ( ! form || ! isCommentHandler( form.action ) ) {
			return;
		}
		event.preventDefault();
		// Enter in a field can submit again while the first request is pending.
		if ( isSubmitting ) {
			return;
		}
		submitCommentForm( form );
	} );

	// Auto-open on comment pagination (?cpage / /comment-page-N) or a comment link
	// (#comment-N, or core's #comments / #respond from comment-count links).
	const isCommentPagination =
		new URLSearchParams( window.location.search ).has( 'cpage' ) || /\/comment-page-\d+(\/|$)/i.test( window.location.pathname );
	const commentHash = /^#(comment-\d+|comments|respond)$/.test( window.location.hash ) ? window.location.hash : null;

	if ( isCommentPagination || commentHash ) {
		openPanel();
		if ( commentHash ) {
			setTimeout( () => {
				const target = document.querySelector( commentHash );
				if ( target ) {
					focusWithin( target );
					target.scrollIntoView( { behavior: getScrollBehavior(), block: 'start' } );
				}
			}, getTransitionTime( panel ) );
		}
	}
};

// Initialization.
domReady( () => {
	const panel = findPanel( document );
	const triggers = Array.from( document.querySelectorAll< HTMLElement >( '.comments-panel__trigger' ) ).filter( isOutsidePostContent );
	if ( ! panel || ! triggers.length ) {
		return;
	}
	createCommentsPanel( panel, triggers );
} );
