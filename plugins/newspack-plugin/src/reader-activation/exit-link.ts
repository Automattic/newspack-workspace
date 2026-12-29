/**
 * My Account's exit link, beside Sign out. The server renders it pointing at
 * the homepage; when the reader opened My Account from a story in this tab,
 * it returns them to that story instead.
 */

export const STORY_STORAGE_KEY = 'newspack_my_account_story';

const EXIT_LINK_SELECTOR = '.newspack-my-account__home-link[data-story-label]';

const EXIT_LINK_LABEL_SELECTOR = '.newspack-my-account__home-link-label';

function getSessionStorage(): Storage | null {
	try {
		return window.sessionStorage;
	} catch {
		return null;
	}
}

function isSameOrigin( url: string, origin: string ): boolean {
	try {
		const parsed = new URL( url, origin );
		return parsed.origin === origin && [ 'http:', 'https:' ].includes( parsed.protocol );
	} catch {
		return false;
	}
}

function rememberPage( role: unknown, storyUrl: unknown, storage: Storage ): void {
	if ( 'story' === role ) {
		if ( 'string' === typeof storyUrl && isSameOrigin( storyUrl, window.location.origin ) ) {
			storage.setItem( STORY_STORAGE_KEY, storyUrl );
		}
	} else if ( 'forget' === role ) {
		storage.removeItem( STORY_STORAGE_KEY );
	}
}

/**
 * Remember or forget the story for this page view, and point any exit link
 * on the page at the remembered story.
 *
 * @param role     'story', 'keep' or 'forget', from Newspack\My_Account::get_exit_link_page_role().
 * @param storyUrl The story's own URL when `role` is 'story', from Newspack\My_Account::get_exit_link_story_url().
 */
export default function setupExitLink( role: unknown, storyUrl?: unknown ): void {
	try {
		// Pages framed by another, like the checkout modal, are not where the reader is.
		if ( window.self !== window.top ) {
			return;
		}
		const storage = getSessionStorage();
		if ( ! storage ) {
			return;
		}
		const links = Array.from( document.querySelectorAll< HTMLAnchorElement >( EXIT_LINK_SELECTOR ) ).map( link => {
			const labelElement = link.querySelector< HTMLElement >( EXIT_LINK_LABEL_SELECTOR ) || link;
			return {
				link,
				labelElement,
				href: link.href,
				label: labelElement.textContent || '',
			};
		} );

		const refresh = () => {
			try {
				rememberPage( role, storyUrl, storage );
				const story = storage.getItem( STORY_STORAGE_KEY );
				const hasStory = !! story && isSameOrigin( story, window.location.origin );
				links.forEach( ( { link, labelElement, href, label } ) => {
					link.href = hasStory ? ( story as string ) : href;
					labelElement.textContent = hasStory ? ( link.dataset.storyLabel as string ) : label;
				} );
			} catch {
				// Storage that refuses writes (a full quota, or blocked by the browser) leaves the homepage link in place.
			}
		};

		refresh();
		// A page restored from the back/forward cache runs no scripts again, but it is the latest page the reader saw.
		window.addEventListener( 'pageshow', event => {
			if ( event.persisted ) {
				refresh();
			}
		} );
	} catch {
		// The exit link must never stop the rest of reader activation from starting.
	}
}
