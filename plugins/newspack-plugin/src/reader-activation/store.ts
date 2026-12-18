/* globals newspack_reader_data */
window.newspack_reader_data = window.newspack_reader_data || {};

import { EVENTS, emit, on } from './events';
import { getApiNonce, LOGGED_OUT, refreshApiNonce } from './session';

/**
 * The public reader data store (readerActivation.store).
 */
export type ReaderActivationStore = NewspackReaderActivationStore;

/**
 * The internal, destructive clear() kept off the public store object.
 */
export type ReaderActivationStoreClear = () => void;

/**
 * A merge strategy used to reconcile server and client values on rehydration.
 */
type MergeStrategy = ( serverValue: unknown, clientValue: unknown ) => unknown;

/**
 * A switched session (an admin browsing as a reader through User Switching)
 * keeps its store in sessionStorage and never syncs, like a temporary one, but
 * unlike a temporary one it still hydrates the reader's server items: prompts
 * read the reader's stored snapshot, so the browser must hold it.
 */
const isSwitchedSession = () => !! newspack_reader_data?.is_switched_session;

/**
 * Whether this session keeps its writes to itself. Such a session must not
 * mark keys as pending sync: a switched session hydrates on every page load
 * and rehydrate() skips pending keys, so a mark that can never clear would
 * hide the reader's stored value for the rest of the tab's visit.
 *
 * A page also stops syncing, part way through its life, once another reader
 * holds the session. session.js records that as account_changed.
 */
const neverSyncs = () => !! newspack_reader_data?.is_temporary || isSwitchedSession() || !! newspack_reader_data?.account_changed;

/**
 * Whether a key lives only in this browser (see Reader_Data::get_local_keys()).
 * Such a key is never sent, and never hydrated: the server may still hold a
 * copy from before the key became browser-only, and it must not overwrite the
 * browser's value.
 *
 * @param {string} key Store key.
 *
 * @return {boolean} Whether the key is browser-only.
 */
const isLocalKey = ( key: string ) => ( newspack_reader_data?.local_keys || [] ).includes( key );

/**
 * Keys this page has marked as pending sync.
 *
 * @type {Set<string>}
 */
const ownPendingKeys = new Set< string >();

/**
 * Store configuration.
 *
 * @type {Object}
 * @property {string}  storePrefix          Prefix for store items.
 * @property {Storage} storage              Storage object.
 * @property {Object}  collections          Configuration of collections that are created through store.add().
 * @property {number}  collections.maxItems Maximum number of items in a collection.
 * @property {number}  collections.maxAge   Maximum age of a collection item if 'timestamp' is set.
 */
const config = {
	storePrefix: newspack_reader_data?.store_prefix || 'np_reader_',
	storage: neverSyncs() ? window.sessionStorage : window.localStorage,
	collections: {
		maxItems: 1000,
		maxAge: 1000 * 60 * 60 * 24 * 30, // 30 days.
	},
};

/**
 * Registry of merge strategies for rehydration.
 *
 * @type {Map<string, Function>}
 */
const mergeStrategies = new Map< string, MergeStrategy >();

/**
 * Key under which each store's internal clear() is stashed on the public store
 * object so the singleton guard in Store() can recover it. A global-registry
 * Symbol ( Symbol.for ) is shared across separately-bundled copies of this
 * module, so a fresh module instance that hits the singleton guard still finds
 * the live store's clear() — without exposing it on the enumerable public API
 * as readerActivation.store.clear(). See NPPM-2721.
 *
 * @type {symbol}
 */
const INTERNAL_CLEAR = Symbol.for( 'newspack.reader_activation.store.internal_clear' );

/**
 * Read the persisted unsynced-keys queue. The value is JSON round-tripped
 * through storage, so it is narrowed at this single boundary.
 *
 * @return {string[]} The unsynced keys.
 */
function getUnsyncedKeys(): string[] {
	return ( _get( 'unsynced', true ) || [] ) as string[];
}

/**
 * Rehydrate a single item from server data, using the registered merge
 * strategy if one exists. Falls back to a direct overwrite.
 *
 * A null server value means the server holds the key with nothing in it, which
 * is how an integration pull stores a field the reader left blank. The store
 * cannot hold null, so a key without a merge strategy is removed instead, which
 * also clears a value an earlier page load left in the browser. A key with a
 * merge strategy takes the merged value, and keeps its browser value if the
 * strategy fails: such a key may be pending sync, and a removed pending key is
 * sent to the server as a delete.
 *
 * Callers must leave out a null that means "no answer" rather than "blank".
 *
 * @param {string} key         Store key.
 * @param {any}    serverValue Decoded value from the server.
 */
function rehydrateItem( key: string, serverValue: unknown ): void {
	const merge = mergeStrategies.get( key );
	let value = serverValue;
	if ( merge ) {
		try {
			const merged = merge( serverValue, _get( key ) );
			if ( merged === undefined || merged === null ) {
				throw new Error( 'Merge strategy returned no value.' );
			}
			value = merged;
		} catch ( err ) {
			// A failing merge strategy must not block the server value.
			// eslint-disable-next-line no-console
			console.warn( `Unable to rehydrate ${ key }`, err );
			if ( serverValue === undefined || serverValue === null ) {
				return;
			}
		}
	}
	// One key that cannot be written must not stop the keys after it.
	try {
		if ( value === undefined || value === null ) {
			if ( '_' === key[ 0 ] ) {
				throw new Error( 'Key cannot start with an underscore.' );
			}
			const storageKey = getStoreItemKey( key );
			if ( config.storage.getItem( storageKey ) !== null ) {
				config.storage.removeItem( storageKey );
				emit( EVENTS.data, { key, value: undefined } );
			}
			return;
		}
		_set( key, value );
	} catch ( err ) {
		// eslint-disable-next-line no-console
		console.warn( `Unable to store ${ key } for rehydration`, err );
	}
}

/**
 * Clear the keys this page has left pending.
 *
 * Pending marks live in storage shared with whoever logs in next, whose next page
 * load would send them. Marks have no owner, so only this page's keys are cleared.
 *
 * @param {string[]} keys Keys to clear, along with the ones this page marked.
 *
 * @return {string[]} The cleared keys.
 */
function dropPendingKeys( keys: string[] ): string[] {
	const droppedKeys = [ ...keys, ...ownPendingKeys ];
	droppedKeys.forEach( clearPendingSync );
	return droppedKeys;
}

/**
 * Keep this page away from the storage it shares with another reader's tabs,
 * which read every value this page leaves there.
 *
 * @param {string[]} keys Keys this page was still syncing.
 *
 * @return {void}
 */
function leaveSharedStorage( keys: string[] ): void {
	if ( config.storage === window.sessionStorage ) {
		return;
	}
	dropPendingKeys( keys ).forEach( key => config.storage.removeItem( getStoreItemKey( key ) ) );
	config.storage = window.sessionStorage;
}

/**
 * Initialize sync interval.
 *
 * Each tick sends every queued key in one request. Every request costs the
 * site a full WordPress load, and a single page view can change several keys.
 *
 * @param {string[]} queue Store items keys to sync.
 *
 * @return {void}
 */
function initializeSyncInterval( queue: string[] ): void {
	setInterval( () => {
		if ( newspack_reader_data?.account_changed ) {
			leaveSharedStorage( queue.splice( 0 ) );
			return;
		}
		// Bail if there are no items to sync or if the session never syncs.
		if ( ! queue.length || neverSyncs() ) {
			return;
		}
		const keys = [ ...new Set( queue.splice( 0 ) ) ];
		syncItems( keys )
			.then( synced => {
				for ( const key of keys ) {
					if ( synced.includes( key ) ) {
						clearPendingSync( key );
					} else {
						setPendingSync( key );
					}
				}
			} )
			.catch( reason => {
				if ( newspack_reader_data?.account_changed ) {
					leaveSharedStorage( [ ...keys, ...queue.splice( 0 ) ] );
				} else if ( LOGGED_OUT === reason ) {
					dropPendingKeys( keys );
				} else {
					keys.forEach( key => setPendingSync( key ) );
				}
			} );
	}, 1000 );
}

/**
 * Get store item key
 *
 * @param {boolean} internal Whether it's an internal (bookkeeping) prefix.
 *
 * @return {string} Store prefix string.
 */
function getStorePrefix( internal = false ): string {
	const parts = [ config.storePrefix ];
	if ( internal ) {
		parts.push( '_' );
	}
	return parts.join( '' );
}

/**
 * Get store item key
 *
 * @param {string}  key      Key to get.
 * @param {boolean} internal Whether it's an internal value.
 *
 * @return {string} Store item key.
 */
export function getStoreItemKey( key: string, internal = false ): string {
	if ( ! key ) {
		throw new Error( 'Key is required.' );
	}
	return getStorePrefix( internal ) + key;
}

/**
 * Set a key as pending sync.
 *
 * @param {string} key
 */
function setPendingSync( key: string ): void {
	ownPendingKeys.add( key );
	const unsynced = getUnsyncedKeys();
	if ( unsynced.includes( key ) ) {
		return;
	}
	unsynced.push( key );
	_set( 'unsynced', unsynced, true );
}

/**
 * Clear a key from pending sync.
 *
 * @param {string} key
 */
function clearPendingSync( key: string ): void {
	ownPendingKeys.delete( key );
	const unsynced = getUnsyncedKeys();
	if ( ! unsynced.includes( key ) ) {
		return;
	}
	unsynced.splice( unsynced.indexOf( key ), 1 );
	_set( 'unsynced', unsynced, true );
}

/**
 * Send data items to the server in one batch, retried once on an invalid nonce.
 *
 * @param {string[]} keys Data keys.
 *
 * @return {Promise<string[]>} Promise that resolves with the keys the server now holds.
 */
function syncItems( keys: string[] ): Promise< string[] > {
	const apiNonce = getApiNonce();
	if ( ! newspack_reader_data.api_url || ! apiNonce ) {
		return Promise.reject( 'API not available.' );
	}

	const serverItems = newspack_reader_data.items || {};
	const items: Record< string, string | null > = {};
	const inSync: string[] = [];
	for ( const key of keys ) {
		let value: unknown;
		try {
			value = _get( key );
		} catch {
			// An unreadable value stays pending without holding back the others.
			continue;
		}
		// A falsy value deletes the key on the server.
		const encoded = value ? JSON.stringify( value ) : null;
		// Skip values the server already holds.
		if ( serverItems[ key ] === ( encoded ?? undefined ) ) {
			inSync.push( key );
			continue;
		}
		items[ key ] = encoded;
	}
	if ( ! Object.keys( items ).length ) {
		return Promise.resolve( inSync );
	}

	return sendItems( items, apiNonce )
		.catch( async req => {
			const refreshed = isInvalidNonceResponse( req ) && ( await refreshApiNonce() );
			if ( ! refreshed || LOGGED_OUT === refreshed ) {
				throw refreshed || req;
			}
			return sendItems( items, refreshed );
		} )
		.then( req => {
			// The server applies keys independently and reports the ones it rejected.
			let errors: Record< string, unknown > = {};
			try {
				errors = JSON.parse( req.responseText )?.errors || {};
			} catch {
				// The request succeeded; an unreadable body reports no rejections.
			}
			const synced = Object.keys( items ).filter( key => ! errors[ key ] );
			// Update the known server values.
			newspack_reader_data.items = newspack_reader_data.items || {};
			for ( const key of synced ) {
				newspack_reader_data.items[ key ] = items[ key ] ?? undefined;
			}
			return [ ...inSync, ...synced ];
		} );
}

/**
 * Whether a failed request was rejected for carrying a nonce from another session.
 *
 * @param {XMLHttpRequest} req Failed request.
 *
 * @return {boolean} Whether the request failed the nonce check.
 */
function isInvalidNonceResponse( req: XMLHttpRequest ): boolean {
	if ( 403 !== req.status ) {
		return false;
	}
	try {
		return 'rest_cookie_invalid_nonce' === JSON.parse( req.responseText )?.code;
	} catch {
		return false;
	}
}

/**
 * Send a sync request to the server.
 *
 * @param {Object} items Encoded values by key.
 * @param {string} nonce API nonce.
 *
 * @return {Promise<XMLHttpRequest>} Resolves on 200, rejects with the request otherwise.
 */
function sendItems( items: Record< string, string | null >, nonce: string ): Promise< XMLHttpRequest > {
	return new Promise( ( resolve, reject ) => {
		const req = new XMLHttpRequest();
		req.open( 'POST', newspack_reader_data.api_url as string, true );
		req.setRequestHeader( 'Content-Type', 'application/json' );
		req.setRequestHeader( 'X-WP-Nonce', nonce );
		req.onreadystatechange = () => {
			if ( 4 !== req.readyState ) {
				return;
			}
			if ( 200 !== req.status ) {
				return reject( req );
			}
			return resolve( req );
		};
		req.send( JSON.stringify( { items } ) );
	} );
}

/**
 * Encode object to be stored.
 *
 * @param {Object} object Object to encode.
 *
 * @return {string} Encoded object.
 */
function encode( object: unknown ): string {
	return JSON.stringify( object );
}

/**
 * Decode object to be read.
 *
 * @param {string} str String to decode.
 *
 * @return {Object} Decoded string.
 */
function decode( str: unknown ): unknown {
	if ( ! str || 'string' !== typeof str ) {
		return str;
	}
	return JSON.parse( str );
}

/**
 * Browser-only key recording when this browser last submitted a newsletter
 * signup form, in seconds since the epoch. It is never synced and is a
 * segmentation hint, not proof of a subscription; the server-managed
 * `is_newsletter_subscriber` is the latter. For a logged-in reader, campaigns
 * read it only for a day. Where the site can check the ESP, the server value
 * has reached the browser by then, and a reader who later unsubscribes stops
 * matching. Where it can't, the signup stops counting after the day. A
 * logged-out reader never receives that value, so for them the hint keeps
 * counting.
 *
 * @type {string}
 */
export const NEWSLETTER_SIGNUP_CLIENT_KEY = 'newsletter_signup_client';

/**
 * Read-only keys already reported by set() or add(), so each warns once per page load.
 *
 * @type {Set<string>}
 */
const warnedReadOnlyKeys = new Set< string >();

/**
 * Assert that a key is not read-only.
 *
 * @param {string} key Key to check.
 * @throws {Error} If the key is read-only.
 */
function assertNotReadOnly( key: string ): void {
	if ( ( newspack_reader_data?.read_only_keys || [] ).includes( key ) ) {
		throw new Error( `Key '${ key }' is read-only.` );
	}
}

/**
 * Whether a write to the key should be dropped because the key is read-only,
 * warning the first time. Server-managed keys are ignored rather than thrown on,
 * so a caller written for a site where the key is writable keeps working.
 *
 * @param {string} key Key to check.
 * @return {boolean} True when the key is read-only and the write must not happen.
 */
function dropReadOnlyWrite( key: string ): boolean {
	if ( ! ( newspack_reader_data?.read_only_keys || [] ).includes( key ) ) {
		return false;
	}
	if ( ! warnedReadOnlyKeys.has( key ) ) {
		warnedReadOnlyKeys.add( key );
		// eslint-disable-next-line no-console
		console.warn( `Key '${ key }' is read-only and was not written.` );
	}
	return true;
}

/**
 * Internal get function to fetch data from storage.
 *
 * @param {string}  key      Key to get.
 * @param {boolean} internal Whether it's an internal value.
 *
 * @return {any|null} Value. Null if not set.
 */
function _get( key: string, internal = false ): unknown {
	if ( ! key ) {
		throw new Error( 'Key is required.' );
	}
	return decode( config.storage.getItem( getStoreItemKey( key, internal ) ) );
}

/**
 * Internal set function to set data in storage.
 *
 * @param {string}  key      Key to set.
 * @param {any}     value    Value to set.
 * @param {boolean} internal Whether it's an internal value.
 */
function _set( key: string, value: unknown, internal = false ): void {
	if ( ! key ) {
		throw new Error( 'Key is required.' );
	}
	if ( value === undefined || value === null ) {
		throw new Error( 'Value cannot be undefined or null.' );
	}
	if ( '_' === key[ 0 ] ) {
		throw new Error( 'Key cannot start with an underscore.' );
	}
	config.storage.setItem( getStoreItemKey( key, internal ), encode( value ) );
	if ( ! internal ) {
		emit( EVENTS.data, { key, value } );
	}
}

/**
 * Store.
 *
 * Returns a two-element tuple: the public store object (assigned to
 * `readerActivation.store` and therefore reachable by third-party code) and an
 * internal `clear()` that is deliberately kept off the public object. `clear()`
 * wipes the whole reader namespace and bypasses read-only-key protections, so
 * only init()'s post-logout handler should call it. See NPPM-2721.
 *
 * @return {[Object, Function]} `[ publicStore, internalClear ]`.
 */
export default function Store(): [ ReaderActivationStore, ReaderActivationStoreClear ] {
	/**
	 * There should only be one store instance.
	 */
	if ( window.newspackRASInitialized && window.newspackReaderActivation?.store ) {
		const existingStore = window.newspackReaderActivation.store;
		return [ existingStore, ( existingStore as ReaderActivationStore & Record< symbol, ReaderActivationStoreClear > )[ INTERNAL_CLEAR ] ];
	}

	/**
	 * Queue of keys to sync with the server every second.
	 *
	 * @type {string[]} Array of keys.
	 */
	const syncQueue: string[] = [];
	initializeSyncInterval( syncQueue );

	// Push unsynced items to the sync queue, pruning existing read-only and
	// browser-only keys in order to address the upgrade case.
	const readOnlyKeys = newspack_reader_data?.read_only_keys || [];
	const unsynced = getUnsyncedKeys().filter( key => ! readOnlyKeys.includes( key ) && ! isLocalKey( key ) );
	_set( 'unsynced', unsynced, true );
	for ( const key of unsynced ) {
		if ( ! syncQueue.includes( key ) ) {
			syncQueue.push( key );
		}
	}

	// When session hydration provides a nonce, rehydrate server items
	// and re-queue any unsynced items.
	on( EVENTS.session, ( { detail } ) => {
		const items = detail?.reader_data_items || {};
		newspack_reader_data.items = items;
		rehydrate( items );
		// Re-queue unsynced items.
		const unsyncedKeys = getUnsyncedKeys();
		for ( const key of unsyncedKeys ) {
			if ( ! syncQueue.includes( key ) ) {
				syncQueue.push( key );
			}
		}
	} );

	/**
	 * Rehydrate items from server data. Must be called after all merge
	 * strategies have been registered via store.register().
	 *
	 * Merge strategies must be registered synchronously before this
	 * method runs — async registration is not supported.
	 *
	 * @param {Object} items Items to rehydrate. Defaults to newspack_reader_data.items.
	 */
	function rehydrate( items: Record< string, unknown > | undefined = newspack_reader_data?.items ): void {
		if ( ! items || newspack_reader_data?.is_temporary ) {
			return;
		}
		const unsyncedKeys = getUnsyncedKeys();
		for ( const key of Object.keys( items ) ) {
			if ( isLocalKey( key ) ) {
				continue;
			}
			// Skip unsynced items unless they have a merge strategy,
			// which is the authority on how to reconcile values.
			if ( unsyncedKeys.includes( key ) && ! mergeStrategies.has( key ) ) {
				continue;
			}
			// Decode inside the loop's own guard: a single unparseable stored
			// value (e.g. a legacy comma list, see NPPM-3205) must skip only
			// its key, not abort hydration of every key after it.
			let value: unknown;
			try {
				value = decode( items[ key ] );
			} catch ( err ) {
				// eslint-disable-next-line no-console
				console.warn( `Unable to decode ${ key } for rehydration`, err );
				continue;
			}
			rehydrateItem( key, value );
		}
	}

	/**
	 * Drain both the in-memory and persisted sync queues so no stale
	 * write fires on a subsequent sync tick. Module-internal — called by
	 * clear() but not exposed on the public store API.
	 */
	function drainSyncQueue(): void {
		syncQueue.length = 0;
		_set( 'unsynced', [], true );
	}

	/**
	 * Wipe the entire reader-data namespace from storage and reseed an
	 * anonymous reader stub. Kept off the public store object (returned
	 * separately from Store()) because it bypasses read-only-key protections
	 * and would silently destroy reader state if called by third-party code.
	 * Only init()'s post-logout divergence handler should call it (NPPM-2721).
	 */
	function clear(): void {
		const prefix = getStorePrefix( false );
		// Guard against an empty prefix: newspack_reader_data.store_prefix is
		// PHP-filterable, and an accidental '' would make startsWith('') match
		// every key in the storage backend — wiping unrelated app/3rd-party
		// localStorage. Bail rather than nuke the whole origin.
		if ( ! prefix ) {
			return;
		}
		const internalPrefix = getStorePrefix( true );
		const keysToRemove: string[] = [];
		for ( let i = 0; i < config.storage.length; i++ ) {
			const storageKey = config.storage.key( i );
			if ( storageKey && storageKey.startsWith( prefix ) ) {
				keysToRemove.push( storageKey );
			}
		}
		for ( const storageKey of keysToRemove ) {
			config.storage.removeItem( storageKey );
			// Emit a per-key data event for each wiped public key, mirroring
			// delete(), so consumers that invalidate caches keyed by detail.key
			// don't silently keep stale data. Skip internal bookkeeping keys and
			// the 'reader' key (reseeded below, which emits its own data event).
			if ( ! storageKey.startsWith( internalPrefix ) ) {
				const key = storageKey.slice( prefix.length );
				if ( key && 'reader' !== key ) {
					emit( EVENTS.data, { key, value: undefined } );
				}
			}
		}
		drainSyncQueue();
		// Reset the in-memory server-known-items cache that syncItems reads to
		// short-circuit no-op writes. window.newspack_reader_data is initialized
		// at module load (top of this file), so no presence guard is needed.
		//
		// Load-bearing: this REASSIGNS the property to a fresh object rather than
		// mutating it in place. init()'s account-switch restore (NPPM-2899) captures a
		// reference to the prior items object *before* calling clear() and replays it
		// after the wipe to rehydrate the switched-in reader's own server data. That
		// relies on the captured reference staying intact — switching to in-place key
		// deletion (e.g. `delete items[k]`) would silently empty it and break the restore.
		window.newspack_reader_data!.items = {};
		// Reseed via _set (not public set) so the reseed itself doesn't enqueue a
		// server write — and so init()'s trailing equality check skips its own
		// store.set('reader', ...) call. _set emits EVENTS.data for 'reader';
		// init() emits EVENTS.reader after calling clear(), so the reader-state
		// change is signalled without clear() double-emitting it.
		_set( 'reader', { authenticated: false } );
	}

	const publicStore: ReaderActivationStore = {
		/**
		 * Get a value from the store.
		 *
		 * @param {string} key Key to get.
		 *
		 * @return {any} Value. Undefined if not set.
		 */
		get: ( key: string ): unknown => {
			if ( ! key ) {
				throw new Error( 'Key is required.' );
			}
			return _get( key );
		},
		/**
		 * Get all values from the store.
		 *
		 * Iterates over keys in storage, filtering by our
		 * store prefix to ensure only relevant items are included.
		 *
		 * @return {Object} Plain object with all key-value pairs.
		 */
		getAll: (): Record< string, unknown > => {
			const data: Record< string, unknown > = {};
			const prefix = getStorePrefix( false );
			const internalPrefix = getStorePrefix( true );
			for ( let i = 0; i < config.storage.length; i++ ) {
				const storageKey = config.storage.key( i );
				if ( ! storageKey ) {
					continue;
				}
				if ( storageKey.startsWith( prefix ) && ! storageKey.startsWith( internalPrefix ) ) {
					const key = storageKey.slice( prefix.length );
					data[ key ] = decode( config.storage.getItem( storageKey ) );
				}
			}
			return data;
		},
		/**
		 * Set a value in the store.
		 *
		 * @param {string}  key   Key to set.
		 * @param {any}     value Value to set.
		 * @param {boolean} sync  Whether to sync the value with the server. Default true.
		 */
		set: ( key: string, value: unknown, sync = true ): void => {
			if ( dropReadOnlyWrite( key ) ) {
				return;
			}
			_set( key, value, false );
			if ( sync && ! neverSyncs() && ! isLocalKey( key ) ) {
				setPendingSync( key );
				syncQueue.push( key );
			}
		},
		/**
		 * Delete a value from the store.
		 *
		 * @param {string} key Key to delete.
		 */
		delete: ( key: string ): void => {
			if ( ! key ) {
				throw new Error( 'Key is required.' );
			}
			assertNotReadOnly( key );
			config.storage.removeItem( getStoreItemKey( key ) );
			emit( EVENTS.data, { key, value: undefined } );
			if ( ! neverSyncs() && ! isLocalKey( key ) ) {
				setPendingSync( key );
				syncQueue.push( key );
			}
		},
		/**
		 * Add a value to a collection.
		 *
		 * @param {string} key             Collection key to add to.
		 * @param {any}    value           Value to add.
		 * @param {number} value.timestamp Optional timestamp to use for max age.
		 */
		add: ( key: string, value: unknown ): void => {
			if ( ! key ) {
				throw new Error( 'Key cannot be empty.' );
			}
			if ( dropReadOnlyWrite( key ) ) {
				return;
			}
			if ( ! value ) {
				throw new Error( 'Value cannot be empty.' );
			}
			let collection = ( _get( key ) || [] ) as unknown[];
			if ( ! Array.isArray( collection ) ) {
				throw new Error( `Store key '${ key }' is not an array.` );
			}

			// Remove items older than max age if `timestamp` is set.
			if ( config.collections.maxAge ) {
				const now = Date.now();
				collection = collection.filter( item => {
					const timestamp = ( item as { timestamp?: unknown } ).timestamp;
					return ! timestamp || now - ( timestamp as number ) < config.collections.maxAge;
				} );
			}

			collection.push( value );

			// Remove items if max items is reached.
			collection = collection.slice( -config.collections.maxItems );

			_set( key, collection );
		},
		/**
		 * Register a merge strategy for a store key. The merge function is
		 * called during rehydration to reconcile server and client values.
		 *
		 * @param {string}   key           Store key.
		 * @param {Object}   options       Options.
		 * @param {Function} options.merge Merge function: (serverValue, clientValue) => resolvedValue.
		 */
		register: ( key: string, { merge }: { merge?: MergeStrategy } = {} ): void => {
			if ( typeof merge !== 'function' ) {
				throw new Error( `Store key '${ key }' requires a merge function.` );
			}
			if ( mergeStrategies.has( key ) ) {
				// eslint-disable-next-line no-console
				console.warn( `Store key '${ key }' already has a merge strategy registered. Overwriting.` );
			}
			mergeStrategies.set( key, merge );
		},
		/**
		 * Rehydrate items from server data. Must be called after all merge
		 * strategies have been registered.
		 */
		rehydrate,
	};

	// Stash clear() on the store under a non-enumerable, global-registry Symbol so
	// the singleton guard above can recover it from the live store (even from a
	// separately-bundled module instance), without exposing it on the enumerable
	// public API as readerActivation.store.clear() (NPPM-2721). Callers get it as
	// the tuple's second element; third-party code iterating the store never sees it.
	Object.defineProperty( publicStore, INTERNAL_CLEAR, { value: clear } );
	return [ publicStore, clear ];
}
