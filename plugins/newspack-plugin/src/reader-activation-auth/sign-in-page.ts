/**
 * Parse a URL, or null when it does not parse.
 *
 * @param url  The URL.
 * @param base The base to resolve a relative URL against.
 */
function parseUrl( url: string, base?: string ): URL | null {
	try {
		return new URL( url, base );
	} catch {
		return null;
	}
}

/**
 * Whether sign-in links go to the sign-in page rather than the modal.
 */
export function isPageMode(): boolean {
	return 'page' === window.newspack_ras_config?.sign_in_display;
}

/**
 * The sign-in page's URL, returning the reader to a page on this site once they sign in.
 *
 * @param returnUrl The page to return the reader to.
 */
export function getSignInPageUrl( returnUrl: string ): string {
	const accountUrl = window.newspack_ras_config?.account_url ?? '';
	const signInPage = parseUrl( accountUrl );
	const target = parseUrl( returnUrl, window.location.href );
	if ( ! signInPage || ! target ) {
		return accountUrl;
	}
	if ( ! [ 'http:', 'https:' ].includes( target.protocol ) || target.origin !== signInPage.origin || target.pathname === signInPage.pathname ) {
		return accountUrl;
	}
	target.hash = '';
	signInPage.searchParams.set( 'redirect', target.toString() );
	return signInPage.toString();
}

/**
 * Send the reader to the sign-in page.
 *
 * @param returnUrl The page to return the reader to. Defaults to the current page.
 */
export function goToSignInPage( returnUrl?: string ): void {
	window.location.assign( getSignInPageUrl( returnUrl ?? window.location.href ) );
}

/**
 * Whether an account link's href is the sign-in page's, rendered while sign-in
 * used the page and served from a cache after it moved back to the modal.
 *
 * @param href The link's href.
 */
export function isStaleSignInHref( href: string ): boolean {
	const accountUrl = window.newspack_ras_config?.account_url;
	if ( ! accountUrl || ! href.startsWith( accountUrl ) ) {
		return false;
	}
	return !! parseUrl( href )?.searchParams.has( 'redirect' );
}
