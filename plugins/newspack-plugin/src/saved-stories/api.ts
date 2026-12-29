/**
 * Internal dependencies
 */
import { getApiNonce, LOGGED_OUT, refreshApiNonce } from '../reader-activation/session';

/** Why a request failed, when it says more than "try again". */
export type FailureReason = 'signed_out' | 'account_changed' | 'refused' | 'failed';

/** A failed request. A refusal carries the server's message, written for the reader. */
export class SavedStoriesError extends Error {
	reason: FailureReason;

	constructor( reason: FailureReason, message = '' ) {
		super( message );
		this.reason = reason;
	}
}

/** Whether a story is saved, and when it was saved, or had been before a removal. */
export interface SavedState {
	id: number;
	saved: boolean;
	saved_at: number;
	/** Whether the save added the story, rather than finding it saved before. */
	created?: boolean;
}

/** Part of the reader's list. */
export interface SavedStoriesList {
	stories: Array< { id: number; html: string } >;
	total: number;
}

/**
 * Get a nonce for the reader's session in place of one that is missing or expired.
 *
 * @return The nonce.
 */
async function getNewNonce(): Promise< string > {
	const nonce = await refreshApiNonce();
	if ( LOGGED_OUT === nonce ) {
		throw new SavedStoriesError( 'signed_out' );
	}
	if ( 'string' !== typeof nonce ) {
		throw new SavedStoriesError( window.newspack_reader_data?.account_changed ? 'account_changed' : 'failed' );
	}
	return nonce;
}

/**
 * Send a request as the signed-in reader, once more with a new nonce if the page's expired.
 *
 * Requests outlive the page, since signing in can reload it right after a save is sent.
 *
 * @param url    The URL.
 * @param method The method.
 * @return The response's body.
 */
async function request< T >( url: string, method: string ): Promise< T > {
	const send = ( nonce: string ) =>
		fetch( url, { method, credentials: 'same-origin', keepalive: 'GET' !== method, headers: { 'X-WP-Nonce': nonce } } );
	const nonce = getApiNonce();
	let response: Response;
	let body: { code?: string; message?: string } | null;
	try {
		response = await send( nonce || ( await getNewNonce() ) );
		body = await response.json();
		if ( nonce && 403 === response.status && 'rest_cookie_invalid_nonce' === body?.code ) {
			response = await send( await getNewNonce() );
			body = await response.json();
		}
	} catch ( error ) {
		throw error instanceof SavedStoriesError ? error : new SavedStoriesError( 'failed' );
	}
	if ( 401 === response.status ) {
		throw new SavedStoriesError( 'signed_out' );
	}
	if ( ! response.ok || ! body ) {
		const isRefusal = response.status < 500 && body?.code?.startsWith( 'newspack_' );
		throw new SavedStoriesError( isRefusal ? 'refused' : 'failed', isRefusal ? body?.message : '' );
	}
	return body as T;
}

/**
 * Build an API URL. The site may use plain permalinks, whose REST URLs already have a query.
 *
 * @param path  Path after the route.
 * @param query Query parameters.
 * @return The URL.
 */
function getUrl( path: string, query: Record< string, string | number > = {} ): string {
	const url = new URL( window.newspack_saved_stories!.api_url );
	const route = url.searchParams.get( 'rest_route' );
	if ( route ) {
		url.searchParams.set( 'rest_route', route + path );
	} else {
		url.pathname += path;
	}
	Object.entries( query ).forEach( ( [ key, value ] ) => url.searchParams.set( key, String( value ) ) );
	return url.toString();
}

/**
 * Save a story.
 *
 * @param id       The story's ID.
 * @param savedAt  When it was first saved, for a story being put back.
 * @param triedAgo How many seconds ago this same save was first sent, when its answer never came.
 * @return The story's state.
 */
export const saveStory = ( id: number, savedAt = 0, triedAgo = 0 ): Promise< SavedState > =>
	request( getUrl( `/${ id }`, { ...( savedAt && { saved_at: savedAt } ), ...( triedAgo && { tried_ago: triedAgo } ) } ), 'POST' );

/**
 * Remove a story.
 *
 * @param id The story's ID.
 * @return The story's state.
 */
export const removeStory = ( id: number ): Promise< SavedState > => request( getUrl( `/${ id }` ), 'DELETE' );

/**
 * Get whether the reader saved a story.
 *
 * @param id The story's ID.
 * @return The story's state.
 */
export const getStory = ( id: number ): Promise< SavedState > => request( getUrl( `/${ id }` ), 'GET' );

/**
 * Get part of the reader's list.
 *
 * @param order  The list's order.
 * @param offset Stories to skip.
 * @param number Stories to get.
 * @return The stories, and how many the list holds in all.
 */
export const getStories = ( order: string, offset: number, number: number ): Promise< SavedStoriesList > =>
	request( getUrl( '', { order, offset, per_page: number } ), 'GET' );

/**
 * What to tell the reader about a failed request.
 *
 * @param error    The error.
 * @param fallback The message when the error has none of its own.
 * @return The message.
 */
export function getErrorMessage( error: unknown, fallback: string ): string {
	if ( error instanceof SavedStoriesError ) {
		if ( 'signed_out' === error.reason || 'account_changed' === error.reason ) {
			return window.newspack_saved_stories!.labels[ error.reason ];
		}
		if ( error.message ) {
			return error.message;
		}
	}
	return fallback;
}
