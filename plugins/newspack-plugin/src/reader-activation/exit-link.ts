/**
 * My Account's exit link, beside Sign out. The server renders it pointing at
 * the homepage; when the reader opened My Account from a story in this tab,
 * it returns them to that story instead.
 */

export const STORY_STORAGE_KEY = 'newspack_my_account_story';

const EXIT_LINK_SELECTOR = '.newspack-my-account__home-link[data-story-label]';

function getSessionStorage(): Storage | null {
	try {
		return window.sessionStorage;
	} catch {
		return null;
	}
}

/**
 * Whether a URL is a web page on this site.
 *
 * @param url    URL to check.
 * @param origin This site's origin.
 */
export function isSameOrigin( url: string, origin: string ): boolean {
	try {
		const parsed = new URL( url, origin );
		return parsed.origin === origin && [ 'http:', 'https:' ].includes( parsed.protocol );
	} catch {
		return false;
	}
}

/**
 * Remember the current page as the story to return to, or forget the
 * remembered one, depending on what the server says this page is.
 *
 * @param role    'story', 'keep' or 'forget', from Newspack\My_Account::get_exit_link_page_role().
 * @param url     The current page's URL.
 * @param storage Where the story is kept.
 */
export function rememberPage( role: unknown, url: string, storage: Storage ): void {
	if ( 'story' === role ) {
		storage.setItem( STORY_STORAGE_KEY, url.split( '#' )[ 0 ] );
	} else if ( 'forget' === role ) {
		storage.removeItem( STORY_STORAGE_KEY );
	}
}

/**
 * Point the exit link at the remembered story, if there is one on this site.
 *
 * @param link    The exit link.
 * @param storage Where the story is kept.
 * @param origin  This site's origin.
 */
export function pointExitLinkAtStory( link: HTMLAnchorElement, storage: Storage, origin: string ): void {
	const label = link.dataset.storyLabel;
	const story = storage.getItem( STORY_STORAGE_KEY );
	if ( ! label || ! story || ! isSameOrigin( story, origin ) ) {
		return;
	}
	link.href = story;
	link.textContent = label;
}

export default function setupExitLink( role: unknown ): void {
	// Pages framed by another, like the checkout modal, are not where the reader is.
	if ( window.self !== window.top ) {
		return;
	}
	const storage = getSessionStorage();
	if ( ! storage ) {
		return;
	}
	try {
		rememberPage( role, window.location.href, storage );
		document.querySelectorAll< HTMLAnchorElement >( EXIT_LINK_SELECTOR ).forEach( link => {
			pointExitLinkAtStory( link, storage, window.location.origin );
		} );
	} catch {
		// Storage that refuses writes (a full quota, or blocked by the browser) leaves the homepage link in place.
	}
}
