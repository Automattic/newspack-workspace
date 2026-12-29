/**
 * A save a visitor asked for before signing in, kept until they are signed in.
 *
 * Signing in can reload the page, pass through the sign-in page, or carry on in the new tab
 * that the emailed link opens, so the save is kept in storage the site's tabs share. After a
 * page load it only goes to a reader signed in with the address given for it.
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
	/** The story's address, which the sign-in page is told to return to. */
	url: string;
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
		// Only saves that pass through the sign-in page need the mark.
	}
}

/**
 * The story this tab is signing in for, or 0.
 */
function getTabStory(): number {
	try {
		return Number( window.sessionStorage.getItem( STORAGE_KEY ) );
	} catch {
		return 0;
	}
}

/**
 * Whether this tab is the one the save was asked for in.
 *
 * @param postId The story's ID.
 */
export const isFromThisTab = ( postId: number ): boolean => getTabStory() === postId;

/**
 * Whether two URLs lead to the same page.
 *
 * @param first  A URL.
 * @param second Another one.
 */
function isSamePage( first: string, second: string ): boolean {
	const [ a, b ] = [ first, second ].map( url => {
		const link = document.createElement( 'a' );
		link.href = url;
		link.hash = '';
		return link.href;
	} );
	return a === b;
}

/**
 * Remember a save until its reader signs in.
 *
 * @param postId The story's ID.
 * @param email  The address the visitor is known by, if any.
 */
export function rememberIntent( postId: number, email = '' ): void {
	writeIntents( { ...readIntents(), [ postId ]: { email, url: window.location.href, time: Date.now() } } );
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
	if ( isFromThisTab( postId ) ) {
		markTab();
	}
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
 * Claim a story's save for the reader who is signed in now, which takes the address given for
 * it. A save that turns out to be someone else's, or was left behind in this tab, is dropped.
 *
 * @param postId The story's ID.
 * @param email  The signed-in reader's address.
 * @return Whether the save is theirs.
 */
export function claimIntent( postId: number, email: string ): boolean {
	const intent = getIntent( postId );
	if ( ! intent ) {
		return false;
	}
	const isTheirs = !! email && intent.email.toLowerCase() === email.toLowerCase();
	if ( ! isTheirs && ( intent.email || isFromThisTab( postId ) ) ) {
		forgetIntent( postId );
	}
	return isTheirs;
}

/**
 * On the sign-in page, note the address given for the save this tab came from.
 *
 * Only what the reader does on this page counts: the library also reports sign-ins from other
 * tabs, which may be someone else's. A visit to the page for anything else means the save was
 * left behind, except on the lost password form, which drops the return address on the way.
 *
 * @param ras            The reader activation library.
 * @param isLostPassword Whether the page shows the lost password form.
 */
export function followSignInPage( ras: Pick< NewspackReaderActivation, 'on' >, isLostPassword = false ): void {
	const postId = getTabStory();
	if ( ! postId ) {
		return;
	}
	const returnUrl = new URLSearchParams( window.location.search ).get( 'redirect' );
	if ( ! returnUrl && isLostPassword ) {
		return;
	}
	const intent = getIntent( postId );
	if ( ! intent || ! returnUrl || ! isSamePage( returnUrl, intent.url ) ) {
		forgetIntent( postId );
		return;
	}
	const identify = ( email: unknown ) => {
		if ( 'string' === typeof email && email.includes( '@' ) ) {
			identifyIntent( postId, email.trim() );
		}
	};
	document.addEventListener( 'submit', ( { target } ) => {
		const form = target as HTMLFormElement;
		if ( form.matches( '.newspack-reader-auth form, form.lost_reset_password' ) ) {
			identify( form.querySelector< HTMLInputElement >( '[name="npe"], [name="user_login"]' )?.value );
		}
	} );
	ras.on( 'activity', ( { detail } ) => {
		if ( detail.data?.sso ) {
			identify( detail.data.email );
		}
	} );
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
