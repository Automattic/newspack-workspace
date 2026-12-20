/**
 * Internal dependencies
 */
import './view.scss';
import { getLoadMoreParams } from '../homepage-articles/load-more-params';

type LoadMoreResponse = {
	items: { html: string }[];
	next: string;
};

declare global {
	interface Window {
		newspackBlocksIsFetching?: boolean;
		newspackBlocksFetchQueue?: ( () => void )[];
	}
}

const FETCH_RETRIES = 3;

const isLoadMoreResponse = ( data: unknown ): data is LoadMoreResponse => {
	const response = data as LoadMoreResponse;
	return (
		Boolean( response ) &&
		Array.isArray( response.items ) &&
		typeof response.next === 'string' &&
		response.items.every( item => typeof item?.html === 'string' )
	);
};

const fetchWithRetry = async ( url: string, retries: number ): Promise< unknown > => {
	let response: Response | null = null;
	try {
		response = await fetch( url, { credentials: 'same-origin' } );
	} catch {}
	if ( response?.ok ) {
		return response.json();
	}
	if ( retries > 0 && ( ! response || response.status >= 500 ) ) {
		return fetchWithRetry( url, retries - 1 );
	}
	throw new Error( 'Load more failed' );
};

/**
 * Wire a Content Loop v2 block's Load more button and infinite scroll. Requests
 * from every Content Loop on the page run one at a time, so each excludes the
 * posts the others have just loaded.
 *
 * @param blockEl The block's wrapper element.
 */
export const setUpLoadMore = ( blockEl: HTMLElement ): void => {
	const button = blockEl.querySelector< HTMLButtonElement >( ':scope > .wp-block-newspack-blocks-content-loop-load-more button[data-next]' );
	const itemsEl = blockEl.querySelector( ':scope > [data-posts] > .wp-block-newspack-blocks-content-loop-item' );
	if ( ! button || ! itemsEl ) {
		return;
	}
	window.newspackBlocksIsFetching = window.newspackBlocksIsFetching || false;
	window.newspackBlocksFetchQueue = window.newspackBlocksFetchQueue || [];

	const status = blockEl.querySelector< HTMLElement >( ':scope > .wp-block-newspack-blocks-content-loop-load-more > .status' );
	const say = ( key: string, count = 0 ) => {
		if ( ! status ) {
			return;
		}
		const text =
			key === 'loaded'
				? ( count === 1 ? status.dataset.loadedOne : status.dataset.loadedMany?.replace( '%d', String( count ) ) ) ?? ''
				: status.dataset[ key ] ?? '';
		status.textContent = text;
	};

	let isPending = false;
	let isEnd = false;
	let isKeyboard = false;

	const focusFirstNewItem = ( newItems: Element[] ) => {
		const first = newItems[ 0 ];
		const target =
			first?.querySelector< HTMLElement >( 'h1 a, h2 a, h3 a, h4 a, h5 a, h6 a' ) ?? first?.querySelector< HTMLElement >( 'a[href]' );
		if ( target ) {
			target.focus();
			return;
		}
		const container = itemsEl.closest< HTMLElement >( '[data-posts]' );
		if ( container ) {
			container.setAttribute( 'tabindex', '-1' );
			container.focus();
		}
	};

	const finish = () => {
		window.newspackBlocksIsFetching = false;
		blockEl.classList.remove( 'is-loading' );
		button.removeAttribute( 'aria-busy' );
		isKeyboard = false;
		isPending = false;
		window.newspackBlocksFetchQueue?.shift()?.();
	};

	const load = () => {
		if ( isEnd ) {
			isPending = false;
			return;
		}
		if ( window.newspackBlocksIsFetching ) {
			window.newspackBlocksFetchQueue?.push( load );
			return;
		}
		window.newspackBlocksIsFetching = true;
		blockEl.classList.remove( 'is-error' );
		blockEl.classList.add( 'is-loading' );
		button.setAttribute( 'aria-busy', 'true' );
		say( 'loading' );

		const url = button.getAttribute( 'data-next' ) + '&' + getLoadMoreParams( blockEl );
		fetchWithRetry( url, FETCH_RETRIES )
			.then( data => {
				if ( ! isLoadMoreResponse( data ) ) {
					throw new Error( 'Unexpected response' );
				}
				const template = document.createElement( 'template' );
				template.innerHTML = data.items.map( item => item.html ).join( '' );
				const newItems = Array.from( template.content.children );
				itemsEl.append( template.content );
				if ( data.next ) {
					button.setAttribute( 'data-next', data.next );
				}
				if ( ! data.items.length || ! data.next ) {
					isEnd = true;
				}
				const hadFocus = button.contains( button.ownerDocument.activeElement );
				if ( isKeyboard || ( isEnd && hadFocus ) ) {
					focusFirstNewItem( newItems );
				}
				if ( isEnd ) {
					blockEl.classList.remove( 'has-more-button' );
				}
				if ( newItems.length ) {
					say( 'loaded', newItems.length );
				}
				if ( isEnd ) {
					const loaded = status?.textContent ?? '';
					say( 'end' );
					if ( newItems.length && status ) {
						status.textContent = loaded + '. ' + status.textContent;
					}
				}
			} )
			.catch( () => {
				blockEl.classList.add( 'is-error' );
				if ( status ) {
					status.textContent = '';
				}
			} )
			.finally( finish );
	};

	const maybeLoad = () => {
		if ( ! isPending ) {
			isPending = true;
			load();
		}
	};

	button.addEventListener( 'click', event => {
		isKeyboard = event.detail === 0;
		maybeLoad();
	} );

	if ( button.hasAttribute( 'data-infinite-scroll' ) && 'IntersectionObserver' in window ) {
		new IntersectionObserver( entries => entries.forEach( entry => entry.isIntersecting && maybeLoad() ), { threshold: 1 } ).observe( button );
	}
};

document.querySelectorAll< HTMLElement >( '.wp-block-newspack-blocks-content-loop.has-more-button' ).forEach( setUpLoadMore );
