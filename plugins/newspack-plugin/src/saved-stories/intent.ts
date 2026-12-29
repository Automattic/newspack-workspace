/**
 * A save a visitor asked for before signing in, kept until they are signed in.
 *
 * Signing in can reload the page, pass through the sign-in page, or carry on in the new tab
 * that the emailed link opens, so the save is kept in storage the site's tabs share.
 */

const STORAGE_KEY = 'newspack_save_story_intent';

/**
 * How long a visitor has to sign in, in milliseconds. The emailed link works for as long.
 */
const MAX_AGE = 30 * 60 * 1000;

/** A save waiting for its reader to sign in. */
interface Intent {
	/** The address given to sign in with, once known. */
	email: string;
	time: number;
	/** When the save was first sent, if it was. */
	triedAt?: number;
}

type Intents = Record< string, Intent >;

/**
 * Read the stored saves, keyed by story ID.
 */
function readIntents(): Intents {
	try {
		return JSON.parse( window.localStorage.getItem( STORAGE_KEY ) || '{}' ) || {};
	} catch {
		return {};
	}
}

/**
 * Store the saves that haven't expired.
 *
 * @param intents The saves, keyed by story ID.
 */
function writeIntents( intents: Intents ): void {
	const current = Object.entries( intents ).filter( ( [ , { time } ] ) => Date.now() - time < MAX_AGE );
	try {
		if ( current.length ) {
			window.localStorage.setItem( STORAGE_KEY, JSON.stringify( Object.fromEntries( current ) ) );
		} else {
			window.localStorage.removeItem( STORAGE_KEY );
		}
	} catch {
		// Without storage a save still goes through when signing in keeps the page open.
	}
}

/**
 * Remember, or forget, the story this tab is signing in for.
 *
 * @param postId The story's ID, or nothing to forget it.
 */
function markTab( postId?: number ): void {
	try {
		if ( postId ) {
			window.sessionStorage.setItem( STORAGE_KEY, String( postId ) );
		} else {
			window.sessionStorage.removeItem( STORAGE_KEY );
		}
	} catch {
		// The address still tells whose save it is.
	}
}

/**
 * Whether this tab is the one the save was asked for in.
 *
 * @param postId The story's ID.
 */
export function isFromThisTab( postId: number ): boolean {
	try {
		return window.sessionStorage.getItem( STORAGE_KEY ) === String( postId );
	} catch {
		return false;
	}
}

/**
 * Remember a save until its reader signs in.
 *
 * @param postId The story's ID.
 * @param email  The address the visitor is known by, if any.
 */
export function rememberIntent( postId: number, email = '' ): void {
	writeIntents( { ...readIntents(), [ postId ]: { email, time: Date.now() } } );
	markTab( postId );
}

/**
 * Note the address the visitor gave to sign in with. A save that is gone stays gone.
 *
 * @param postId The story's ID.
 * @param email  The address.
 */
export function identifyIntent( postId: number, email: string ): void {
	const intents = readIntents();
	if ( intents[ postId ] ) {
		writeIntents( { ...intents, [ postId ]: { ...intents[ postId ], email, time: Date.now() } } );
	}
}

/**
 * Note that a save is being sent.
 *
 * @param postId The story's ID.
 * @return How many seconds ago it was first sent, rounded up, or 0 for the first time.
 */
export function tryIntent( postId: number ): number {
	const intents = readIntents();
	const intent = intents[ postId ];
	if ( intent?.triedAt ) {
		return Math.ceil( ( Date.now() - intent.triedAt ) / 1000 ) + 1;
	}
	if ( intent ) {
		writeIntents( { ...intents, [ postId ]: { ...intent, triedAt: Date.now() } } );
	}
	return 0;
}

/**
 * Forget a story's save.
 *
 * @param postId The story's ID.
 */
export function forgetIntent( postId: number ): void {
	const intents = readIntents();
	delete intents[ postId ];
	writeIntents( intents );
	markTab();
}

/**
 * Forget every save.
 */
export function forgetAllIntents(): void {
	writeIntents( {} );
	markTab();
}

/**
 * Get the save remembered for a story.
 *
 * @param postId The story's ID.
 * @return The save, or null when there is none for this story or it has expired.
 */
export function getIntent( postId: number ): Intent | null {
	const intent = readIntents()[ postId ];
	return intent && Date.now() - intent.time < MAX_AGE ? intent : null;
}

/**
 * Whether a save was asked for by the reader who is signed in now: it was in this tab, or
 * they signed in with the address given for it.
 *
 * @param postId The story's ID.
 * @param email  The signed-in reader's address.
 */
export function isIntentOf( postId: number, email: string ): boolean {
	const intent = getIntent( postId );
	return !! intent && ( isFromThisTab( postId ) || ( !! email && intent.email.toLowerCase() === email.toLowerCase() ) );
}

/**
 * Run a callback when another tab finishes or drops a story's save.
 *
 * @param postId   The story's ID.
 * @param callback The callback.
 */
export function onIntentTaken( postId: number, callback: () => void ): void {
	window.addEventListener( 'storage', event => {
		if ( ( null === event.key || STORAGE_KEY === event.key ) && ! readIntents()[ postId ] ) {
			callback();
		}
	} );
}
