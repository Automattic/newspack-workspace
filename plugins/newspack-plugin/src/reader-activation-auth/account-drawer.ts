/**
 * The My Account drawer: for a signed-in reader, the account link and the My Account
 * button open a side drawer instead of going to the My Account page. The drawer is
 * only on the page for a signed-in reader, so without it every link keeps going to
 * the page, and the signed-out sign-in modal is untouched.
 */

/**
 * Internal dependencies
 */
import { connectDrawerTrigger, openDrawer } from '../newspack-ui/js/drawers';

export const ACCOUNT_DRAWER_ID = 'newspack-reader-account-drawer';

const TRIGGER_SELECTOR = '.newspack-reader__account-link, [data-newspack-reader-account-link]';

/**
 * The My Account drawer, if this page has one.
 *
 * @return The drawer element, or null.
 */
export function getAccountDrawer(): HTMLElement | null {
	return document.getElementById( ACCOUNT_DRAWER_ID );
}

/**
 * Whether a click is a plain primary click, which would follow the link in the
 * same tab. Modified and middle clicks keep the browser's own behavior.
 *
 * @param event The click event.
 * @return Whether it's a plain click.
 */
export function isPlainClick( event: MouseEvent ): boolean {
	return 0 === event.button && ! event.metaKey && ! event.ctrlKey && ! event.shiftKey && ! event.altKey;
}

/**
 * Whether the newspack-ui script has set the drawer up, so opening it will show it.
 * Until then, or if that script never runs, account links keep going to the page.
 *
 * @param drawer The drawer element.
 * @return Whether it's ready.
 */
export function isDrawerReady( drawer: HTMLElement ): boolean {
	return drawer.hasAttribute( 'data-drawer-ready' );
}

/**
 * Open the drawer from a plain click on one of its triggers.
 *
 * @param event The click event.
 */
function handleTriggerClick( event: MouseEvent ) {
	const drawer = getAccountDrawer();
	if ( ! drawer || ! isDrawerReady( drawer ) || event.defaultPrevented || ! isPlainClick( event ) ) {
		return;
	}
	event.preventDefault();
	openDrawer( drawer, event.currentTarget as HTMLElement );
}

/**
 * Turn the account links on the page into drawer triggers. Safe to call again
 * after the page changes, as each link is only set up once.
 *
 * @param accountUrl The My Account page URL, so other links to it open the drawer too.
 */
export function initAccountDrawer( accountUrl?: string ) {
	const drawer = getAccountDrawer();
	if ( ! drawer ) {
		return;
	}
	const selector = accountUrl ? `${ TRIGGER_SELECTOR }, a[href="${ accountUrl.replace( /["\\]/g, '\\$&' ) }"]` : TRIGGER_SELECTOR;
	document.querySelectorAll< HTMLElement >( selector ).forEach( trigger => {
		if ( drawer.contains( trigger ) ) {
			return;
		}
		connectDrawerTrigger( trigger, drawer );
		trigger.addEventListener( 'click', handleTriggerClick );
	} );
}
