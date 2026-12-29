const STORAGE_KEY = 'newspack_save_story_intent';

/**
 * How long a reader has to sign in on the sign-in page and come back, in milliseconds.
 */
const MAX_AGE = 30 * 60 * 1000;

/** A save carried across a page load. */
interface Intent {
	postId: number;
	/** Whether the story is already saved, and only the reader hasn't been told. */
	done: boolean;
	time: number;
}

/**
 * Remember a save across the page load that signing in can cause. It stays in this tab.
 *
 * @param postId The story's ID.
 * @param done   Whether the story is already saved.
 */
export function rememberIntent( postId: number, done = false ): void {
	try {
		window.sessionStorage.setItem( STORAGE_KEY, JSON.stringify( { postId, done, time: Date.now() } ) );
	} catch {
		// Without storage the save still goes through; only the message after a reload is lost.
	}
}

/**
 * Forget the remembered save.
 */
export function forgetIntent(): void {
	try {
		window.sessionStorage.removeItem( STORAGE_KEY );
	} catch {
		// Nothing was stored.
	}
}

/**
 * Get the save remembered for a story.
 *
 * @param postId The story's ID.
 * @return The intent, or null when there is none for this story or it is too old.
 */
export function getIntent( postId: number ): Intent | null {
	try {
		const intent: Intent | null = JSON.parse( window.sessionStorage.getItem( STORAGE_KEY ) || 'null' );
		return intent && intent.postId === postId && Date.now() - intent.time < MAX_AGE ? intent : null;
	} catch {
		return null;
	}
}
