/**
 * Segment IDs carried in from a newsletter click. The server resolves the
 * reader's account ID (with a valid newsletter pass on the same link) to their
 * last-known matched segments and hands them off
 * in a session cookie, which every page and tab of the browsing session reads.
 *
 * Segmentation-only and transient: never written to the reader-data store
 * (link-supplied, and a forwarded newsletter carries its recipient's
 * segments), never grants content access.
 */

const COOKIE_PREFIX = 'np_carried_segments';

/**
 * The handoff cookie's name for this site. Per site because the cookie path is
 * `/`: on a subdirectory multisite, siblings would otherwise read each other's
 * cookie. Mirrors get_carried_segments_cookie_name() in
 * class-newspack-popups-segmentation.php — keep in sync.
 *
 * @return {string} Cookie name.
 */
const cookieName = (): string => `${ COOKIE_PREFIX }_${ window.newspack_popups_view?.site_id || 0 }`;

/**
 * Cookie value asserting the reader matched no segments, distinct from an
 * absent cookie (no handoff). Mirrors CARRIED_SEGMENTS_NONE in
 * class-newspack-popups-segmentation.php — keep in sync. Needs no
 * special-casing: filterKnown() drops it like any unknown ID, yielding `[]`.
 */
export const CARRIED_SEGMENTS_NONE = 'none';

/**
 * Expire the handoff cookie.
 */
const deleteCookie = (): void => {
	document.cookie = `${ cookieName() }=; path=/; max-age=0`;
};

/**
 * Read the handoff cookie.
 *
 * @return {string|null} Raw cookie value, or null when there is no handoff.
 */
const readCookie = (): string | null => {
	const match = document.cookie.match( new RegExp( `(?:^|;\\s*)${ cookieName() }=([^;]*)` ) );
	if ( ! match ) {
		return null;
	}
	try {
		return decodeURIComponent( match[ 1 ] );
	} catch ( e ) {
		// Not a value the server writes, so it says nothing about the reader.
		// Cleared, or it would fail the same way on every page of the session.
		deleteCookie();
		return null;
	}
};

/**
 * Split a stored value into IDs the page actually knows about, dropping stale
 * or unknown ones.
 *
 * @param {string}   value    Comma-joined segment IDs.
 * @param {string[]} knownIds Segment IDs present on the page.
 *
 * @return {string[]} Validated segment IDs.
 */
const filterKnown = ( value: string | null, knownIds: string[] ): string[] =>
	String( value || '' )
		.split( ',' )
		.map( id => id.trim() )
		.filter( id => id && knownIds.includes( id ) );

/**
 * The segment IDs carried in from a newsletter click, for this browsing session.
 *
 * @param {string[]} knownIds Segment IDs present on the page.
 *
 * @return {string[]} Validated carried segment IDs.
 */
export const getCarriedSegmentIds = ( knownIds: string[] = [] ): string[] => filterKnown( readCookie(), knownIds );
