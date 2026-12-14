/**
 * Bring the Edit Lists modal's order in step with the block.
 *
 * The modal shows every list. The block only stores the lists that are on,
 * in form order, so where a list that is off sits is only known to the editor,
 * for the session. This keeps that order while it still agrees with the block,
 * and rebuilds it (lists that are on first, in form order, then the rest) when
 * it doesn't: on first load, after an undo, or when a list is added or removed.
 *
 * @param order  Every list ID in modal order, as last known.
 * @param lists  IDs of the lists that are on, in form order.
 * @param allIds IDs of every list that exists.
 * @return The modal order. The same array when nothing changed.
 */
export const syncListOrder = ( order: string[], lists: string[], allIds: string[] ): string[] => {
	const enabled = lists.filter( id => allIds.includes( id ) );
	const sameMembers = order.length === allIds.length && allIds.every( id => order.includes( id ) );
	const enabledNow = order.filter( id => enabled.includes( id ) );
	const agrees = sameMembers && enabledNow.length === enabled.length && enabledNow.every( ( id, index ) => id === enabled[ index ] );
	if ( agrees ) {
		return order;
	}
	return [ ...enabled, ...allIds.filter( id => ! enabled.includes( id ) ) ];
};

/**
 * The saved lists a block keeps once the lists config has loaded.
 *
 * The config holds every active list, since the editor asks for the edit
 * context, and is empty when the request fails. A saved list it lacks is
 * dropped, unless that would leave the block with none: a form with no lists
 * renders for no reader, so the saved ones stay.
 *
 * @param saved  List IDs saved on the block.
 * @param config Lists config keyed by list ID. An empty array when there are no lists.
 * @return The list IDs to keep.
 */
export const listsToKeep = ( saved: string[], config: Record< string, unknown > | unknown[] ): string[] => {
	const available = saved.filter( id => Object.prototype.hasOwnProperty.call( config || {}, id ) );
	return available.length ? available : saved;
};

/**
 * Whether an access gate restricts a list.
 *
 * @param listGates Gates keyed by list ID. May be missing.
 * @param listId    ID of the list.
 * @return True when at least one gate restricts the list.
 */
export const isListGated = ( listGates: Record< string, ListGate[] > | undefined, listId: string ): boolean =>
	Array.isArray( listGates?.[ listId ] ) && listGates![ listId ].length > 0;

/**
 * Whether the site has any gated list.
 *
 * @param listGates Gates keyed by list ID. May be missing.
 * @return True when any list is gated.
 */
export const hasGatedLists = ( listGates: Record< string, ListGate[] > | undefined ): boolean =>
	Object.keys( listGates || {} ).some( listId => isListGated( listGates, listId ) );

/**
 * Whether the button should render as the site's own button.
 *
 * Mirrors the front end: on a block theme, a button left at both default colors
 * takes its fill and text from the theme. A cleared color counts as its default. If either color was set, both come from the block.
 *
 * @param backgroundColor The block's background color.
 * @param textColor       The block's text color.
 * @param isBlockTheme    Whether the site runs a block theme.
 * @return Whether the colors are left to the theme.
 */
export const usesSiteButtonStyle = (
	backgroundColor: string | undefined,
	textColor: string | undefined,
	isBlockTheme: boolean = !! window.newspackIsBlockTheme
): boolean => isBlockTheme && ( backgroundColor ?? '#dd3333' ) === '#dd3333' && ( textColor ?? '#ffffff' ) === '#ffffff';

/** The verification fields of a subscribe response. */
type VerificationResponse = { registered?: boolean; verified?: boolean; verification_nonce?: string };

/**
 * Whether a signup should open the verification modal.
 *
 * Only on a page with a content gate: a gate that requires verification stays
 * closed until the reader verifies, and the page may offer no other way to.
 * Elsewhere the reader verifies later from My Account.
 *
 * @param status      HTTP status of the subscribe response.
 * @param response    The subscribe response.
 * @param pageHasGate Whether the page shows a content gate.
 * @return Whether to open the modal.
 */
export const shouldOfferVerification = ( status: number, response: VerificationResponse | undefined, pageHasGate: boolean ): boolean =>
	pageHasGate && 200 === status && !! response?.registered && true !== response?.verified && !! response?.verification_nonce;

/**
 * Whether the block uses the Modern Grid style.
 *
 * @param className The block's classes.
 * @return True when the grid style class is present.
 */
export const isGridStyle = ( className: string | undefined ): boolean => /(^|\s)is-style-modern--grid(\s|$)/.test( className || '' );

/**
 * The most columns the Modern Grid style may show its lists in. Mirrors
 * get_list_columns() in index.php.
 *
 * @param className   The block's classes.
 * @param listColumns The block's listColumns attribute.
 * @return 2 to 5, or 0 for Auto, when the grid picks the count from its width.
 */
export const getListColumns = ( className: string | undefined, listColumns: unknown ): number => {
	if ( ! isGridStyle( className ) ) {
		return 0;
	}
	const columns = Number( listColumns );
	return Number.isInteger( columns ) && columns >= 2 && columns <= 5 ? columns : 0;
};
