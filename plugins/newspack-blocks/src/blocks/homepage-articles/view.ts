/**
 * VIEW
 * JavaScript used on front of site.
 */

/**
 * Style dependencies
 */
import './view.scss';

// "Load more" fetch-queueing state, local to this view script (not a
// workspace-wide global), so the augmentation lives here rather than in the
// shared src/types/ ambient declarations.
declare global {
	interface Window {
		newspackBlocksIsFetching: boolean;
		newspackBlocksFetchQueue: Array< () => void >;
		// Printed by the server with this script; see getTrustedArticlesUrl().
		newspackBlocksHomepageArticles?: { articlesUrl?: unknown };
	}
}

// The "Load more" posts endpoint payload shape (see isPostsDataValid's JSDoc below).
type LoadMoreResponse = {
	items: { html: string }[];
	next: string | null;
};

const fetchRetryCount = 3;

/**
 * Load More Button Handling
 *
 * Calls Array.prototype.forEach for IE11 compatibility.
 *
 * @see https://developer.mozilla.org/en-US/docs/Web/API/NodeList
 */
Array.prototype.forEach.call( document.querySelectorAll( '.wp-block-newspack-blocks-homepage-articles.has-more-button' ), buildLoadMoreHandler );

/**
 * Builds a function to handle clicks on the load more button.
 * Creates internal state via closure to ensure all state is
 * isolated to a single Block + button instance.
 *
 * @param {HTMLElement} blockWrapperEl the block's wrapper element
 */
function buildLoadMoreHandler( blockWrapperEl: HTMLElement ) {
	// Scoped to the wrapper's own direct children, since the button is one of
	// them in the server-rendered markup.
	const btnEl = Array.from( blockWrapperEl.children ).find( el => el.hasAttribute( 'data-next' ) );
	if ( ! btnEl ) {
		return;
	}
	const postsContainerEl = blockWrapperEl.querySelector( '[data-posts]' ) as Element;
	const isInfiniteScroll = btnEl.getAttribute( 'data-infinite-scroll' );

	// Set initial state flags.
	window.newspackBlocksIsFetching = window.newspackBlocksIsFetching || false;
	window.newspackBlocksFetchQueue = window.newspackBlocksFetchQueue || [];
	let isEndOfData = false;
	let isPending = false;

	const maybeLoadMore = () => {
		if ( isPending ) {
			return;
		}
		isPending = true;
		loadMore();
	};

	const loadMore = () => {
		// Early return if no more posts to render.
		if ( isEndOfData ) {
			return false;
		}

		blockWrapperEl.classList.remove( 'is-error' );
		blockWrapperEl.classList.add( 'is-loading' );

		// The wrapper is matched by CSS class alone, which content elsewhere
		// on the page can also carry, so the URL has to be checked before
		// it's fetched - checking which element it came from isn't enough.
		// Resolved once, the same way the browser resolves it when the
		// request is actually made, and reused below: checking one string
		// and fetching another is itself a way to drift past the check.
		const resolvedNextUrl = resolveUrl( btnEl.getAttribute( 'data-next' ) );

		if ( ! resolvedNextUrl || ! isNextUrlTrusted( resolvedNextUrl ) ) {
			// This instance never joined the shared fetch queue for this
			// attempt, so failing here must not touch the lock or queue
			// another block's in-progress fetch is relying on.
			blockWrapperEl.classList.remove( 'is-loading' );
			blockWrapperEl.classList.add( 'is-error' );
			isPending = false;
			return false;
		}

		// Set currently rendered posts' IDs as a query param (e.g.
		// exclude_ids=1,2,3), through the URL API rather than string
		// concatenation: a raw `+'&exclude_ids='+` append lets a value
		// containing its own `&key=value` pair add a query parameter the
		// check above never saw. Only numeric IDs are sent - the values come
		// from data-post-id attributes, which kses lets post content carry
		// too, so they're no more trusted than the next URL itself.
		const excludeIds = getRenderedPostsIds().filter( ( id ): id is string => typeof id === 'string' && /^\d+$/.test( id ) );
		resolvedNextUrl.searchParams.set( 'exclude_ids', excludeIds.join( ',' ) );
		const requestURL = resolvedNextUrl.href;

		// If there's already a fetch in progress, queue this one to run after it ends.
		if ( window.newspackBlocksIsFetching ) {
			window.newspackBlocksFetchQueue.push( loadMore );
			return false;
		}

		window.newspackBlocksIsFetching = true;
		fetchWithRetry( { url: requestURL, onSuccess, onError }, fetchRetryCount );
	};

	/**
	 * Removes the entering state once the fade finishes, or at once when no fade runs.
	 *
	 * @param {Element} articleEl Article element.
	 */
	function settleEntering( articleEl: HTMLElement ) {
		const clear = () => {
			articleEl.classList.remove( 'is-entering' );
			articleEl.style.removeProperty( '--wpnbha-enter-index' );
			articleEl.removeEventListener( 'transitionend', handleEnd );
			articleEl.removeEventListener( 'transitioncancel', handleEnd );
		};
		const handleEnd = ( event: TransitionEvent ) => {
			if ( event.target === articleEl && 'opacity' === event.propertyName ) {
				clear();
			}
		};
		articleEl.addEventListener( 'transitionend', handleEnd );
		articleEl.addEventListener( 'transitioncancel', handleEnd );
		requestAnimationFrame( () =>
			requestAnimationFrame( () => {
				if ( ! articleEl.getAnimations().length && articleEl.classList.contains( 'is-entering' ) ) {
					clear();
				}
			} )
		);
	}

	/**
	 * @param {Object} data Post data
	 */
	function onSuccess( data: unknown ) {
		// Validate received data.
		if ( ! isPostsDataValid( data ) ) {
			return onError();
		}

		if ( data.items.length ) {
			// Render posts' HTML from string.
			const template = document.createElement( 'template' );
			template.innerHTML = data.items.map( item => item.html ).join( '' );
			// Mark new posts before they enter the DOM, so @starting-style applies to their first style.
			Array.from( template.content.children )
				.filter( ( el ): el is HTMLElement => el.matches( 'article' ) )
				.forEach( ( articleEl, index ) => {
					articleEl.classList.add( 'is-entering' );
					articleEl.style.setProperty( '--wpnbha-enter-index', String( Math.min( index, 5 ) ) );
					settleEntering( articleEl );
				} );
			postsContainerEl.append( template.content );
		}

		const trustedNext = data.next && isNextUrlTrusted( resolveUrl( data.next ) ) ? data.next : null;

		if ( trustedNext ) {
			// Save next URL as button's attribute.
			// btnEl is narrowed non-null by the early return above, but that
			// narrowing doesn't persist into this nested function declaration.
			btnEl!.setAttribute( 'data-next', trustedNext );
		}

		if ( ! data.items.length || ! trustedNext ) {
			isEndOfData = true;
			blockWrapperEl.classList.remove( 'has-more-button' );
		}

		onEnd();
	}

	/**
	 * Handle fetching error
	 */
	function onError() {
		blockWrapperEl.classList.add( 'is-error' );
		onEnd();
	}

	/**
	 * Callback to run after a fetch request is completed.
	 */
	function onEnd() {
		window.newspackBlocksIsFetching = false;
		blockWrapperEl.classList.remove( 'is-loading' );

		// If there are queued fetches, run the next one.
		if ( window.newspackBlocksFetchQueue.length ) {
			// The length check above guarantees shift() returns an element here.
			window.newspackBlocksFetchQueue.shift()!();
		}
		isPending = false;
	}

	btnEl.addEventListener( 'click', maybeLoadMore );

	if ( isInfiniteScroll ) {
		// Create an intersection observer instance
		const btnObserver = new IntersectionObserver(
			entries => {
				entries.forEach( entry => {
					if ( entry.isIntersecting ) {
						maybeLoadMore();
					}
				} );
			},
			{
				root: null,
				rootMargin: '0px',
				threshold: 1,
			}
		);
		btnObserver.observe( btnEl );
	}
}

/**
 * Returns unique IDs for posts that are currently in the DOM.
 */
function getRenderedPostsIds() {
	const postEls = document.querySelectorAll( "[class^='wp-block-newspack-blocks'] [data-post-id]" );
	const postIds = Array.from( postEls ).map( el => el.getAttribute( 'data-post-id' ) );

	// Assumed present, matching every other unguarded query in this file.
	postIds.push( ( document.querySelector( 'div[data-current-post-id]' ) as Element ).getAttribute( 'data-current-post-id' ) );

	return [ ...new Set( postIds ) ]; // Make values unique with Set
}

/**
 * Wrapper for XMLHttpRequest that performs given number of retries when error
 * occurs.
 *
 * @param {Object}   options           XMLHttpRequest options
 * @param {string}   options.url       Request URL.
 * @param {Function} options.onSuccess Called with the parsed JSON response on success.
 * @param {Function} options.onError   Called once retries are exhausted.
 * @param {number}   n                 retry count before throwing
 */
function fetchWithRetry( options: { url: string; onSuccess: ( data: unknown ) => void; onError: () => void }, n: number ) {
	const xhr = new XMLHttpRequest();

	xhr.onreadystatechange = () => {
		// Return if the request is completed.
		if ( xhr.readyState !== 4 ) {
			return;
		}

		// Call onSuccess with parsed JSON if the request is successful.
		if ( xhr.status >= 200 && xhr.status < 300 ) {
			const data = JSON.parse( xhr.responseText );

			return options.onSuccess( data );
		}

		// Call onError if the request has failed n + 1 times (or if n is undefined).
		if ( ! n ) {
			return options.onError();
		}

		// Retry fetching if request has failed and n > 0.
		return fetchWithRetry( options, n - 1 );
	};

	xhr.open( 'GET', options.url );
	xhr.send();
}

/**
 * Validates the "Load more" posts endpoint schema:
 * {
 * 	"type": "object",
 * 	"properties": {
 * 		"items": {
 * 			"type": "array",
 * 			"items": {
 * 				"type": "object",
 * 				"properties": {
 * 					"html": {
 * 						"type": "string"
 * 					}
 * 				},
 * 				"required": ["html"]
 * 			},
 * 			"required": ["items"]
 * 		},
 * 		"next": {
 * 			"type": ["string", "null"]
 * 		}
 * 	},
 * 	"required": ["items", "next"]
 * }
 *
 * @param {Object} data posts endpoint payload
 */
function isPostsDataValid( data: unknown ): data is LoadMoreResponse {
	let isValid = false;

	// NOTE: pre-existing behavior, not changed here: the schema above documents
	// `next` as `string | null`, but this check requires `typeof === 'string'`,
	// so a legitimate `next: null` "end of pagination" response is treated as
	// invalid data (routed to onError()) rather than as a valid final page.
	if (
		data &&
		hasOwnProp( data, 'items' ) &&
		Array.isArray( ( data as { items: unknown } ).items ) &&
		hasOwnProp( data, 'next' ) &&
		typeof ( data as { next: unknown } ).next === 'string'
	) {
		isValid = true;

		const items = ( data as { items: unknown[] } ).items;
		if ( items.length && ! ( hasOwnProp( items[ 0 ], 'html' ) && typeof ( items[ 0 ] as { html: unknown } ).html === 'string' ) ) {
			isValid = false;
		}
	}

	return isValid;
}

/**
 * Checks if object has own property.
 *
 * @param {Object} obj  Object
 * @param {string} prop Property to check
 */
function hasOwnProp( obj: unknown, prop: string ) {
	return Object.prototype.hasOwnProperty.call( obj, prop );
}

/**
 * Resolves a candidate URL the same way the browser resolves it when the
 * value is actually used as a request URL (XMLHttpRequest.open() resolves a
 * relative string against the current document, not just its origin) -
 * checking one resolution and fetching another is itself a way for a value
 * to pass validation while requesting something else.
 *
 * @param {string|null} url candidate URL
 */
function resolveUrl( url: string | null ): URL | null {
	if ( null === url ) {
		return null;
	}
	try {
		return new URL( url, window.location.href );
	} catch {
		return null;
	}
}

/**
 * The articles endpoint, as the server printed it with the script. Script data
 * is never built from post content, so unlike a `data-next` attribute it can't
 * be spoofed by anything kses lets through.
 */
function getTrustedArticlesUrl(): URL | null {
	const data = window.newspackBlocksHomepageArticles;

	return data && typeof data.articlesUrl === 'string' ? resolveUrl( data.articlesUrl ) : null;
}

/**
 * A query parameter name this plugin's own server-generated URLs can ever
 * carry: plain identifier characters, followed by zero or more `[...]`
 * groups for an array- or object-valued block attribute. `add_query_arg()`
 * renders every such attribute this way - a flat array as `name[0]`, and a
 * nested one (e.g. this block's custom-taxonomy filters) as
 * `name[0][slug]` or `name[0][terms][0]` - and several default to a
 * non-empty value. PHP folds characters outside this set (a dot, a space, a
 * null byte, ...) into a query key in ways that don't match how
 * `URLSearchParams` reads them, so rather than mirroring that folding, a
 * key carrying any of them is treated as untrustworthy on sight, whatever
 * it would normalize to. A bracket-suffixed `rest_route` is no exception to
 * reject specially: PHP builds it into an array value, which WordPress's
 * REST router can't use as a route and always answers with an error.
 */
const SAFE_QUERY_KEY = /^[A-Za-z0-9_-]+(\[[A-Za-z0-9_-]*\])*$/;

/**
 * Checks whether a URL resolves to this site's own articles REST route -
 * not just whether its path looks right, since a query parameter can make
 * WordPress route an otherwise-correct-looking URL somewhere else.
 *
 * @param {URL|null} parsed a URL already resolved with resolveUrl()
 */
function isNextUrlTrusted( parsed: URL | null ): boolean {
	const articlesUrl = getTrustedArticlesUrl();

	// Paths are matched exactly, not by suffix, since an ordinary page's
	// permalink can also end in the route.
	if ( ! parsed || ! articlesUrl || parsed.origin !== articlesUrl.origin || parsed.pathname !== articlesUrl.pathname ) {
		return false;
	}

	const keys = Array.from( parsed.searchParams.keys() );

	if ( keys.some( key => ! SAFE_QUERY_KEY.test( key ) ) ) {
		return false;
	}

	const expectedRoutes = articlesUrl.searchParams.getAll( 'rest_route' );
	const routeValues = parsed.searchParams.getAll( 'rest_route' );

	if ( ! expectedRoutes.length ) {
		// Pretty permalinks: the path names the route, so nothing may override it.
		return ! routeValues.length;
	}

	// Plain permalinks: the route travels in rest_route, and exactly one is
	// accepted. PHP reads a repeated key's last value, but stops reading the
	// query string at `max_input_vars`, which a host can set low enough that
	// an earlier value wins instead. With a single occurrence, and PHP's
	// default `&` separator, there is nothing else for PHP to fall back to.
	return routeValues.length === 1 && routeValues[ 0 ] === expectedRoutes[ 0 ];
}
