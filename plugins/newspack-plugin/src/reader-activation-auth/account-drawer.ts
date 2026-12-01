/**
 * The My Account drawer: for a signed-in reader, the account link and the My Account
 * button open a side drawer instead of going to the My Account page. The drawer is
 * only on the page for a signed-in reader, so without it every link keeps going to
 * the page, and the signed-out sign-in modal is untouched. Building the reader's list
 * of account pages is costly, so the page renders the drawer without it and loads it
 * once the reader shows intent to open the drawer. Opening and wiring the drawer go
 * through window.newspackUI, so the drawer code ships once, in the newspack-ui script.
 */

const ACCOUNT_DRAWER_ID = 'newspack-reader-account-drawer';

const TRIGGER_SELECTOR = '.newspack-reader__account-link, [data-newspack-reader-account-link]';

const NAV_SELECTOR = '.newspack-reader-account-drawer__nav';

/** One of the reader's My Account pages. */
interface AccountItem {
	endpoint: string;
	label: string;
	url: string;
}

const itemRequests = new WeakMap< HTMLElement, Promise< void > >();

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
function isDrawerReady( drawer: HTMLElement ): boolean {
	return drawer.hasAttribute( 'data-drawer-ready' );
}

/**
 * A list of links with the My Account sidebar's markup, so the shared styles give
 * both the same look.
 *
 * @param links The links' labels and URLs, and their endpoints when known.
 * @return The list element.
 */
function createList( links: Array< Pick< AccountItem, 'label' | 'url' > & Partial< Pick< AccountItem, 'endpoint' > > > ): HTMLUListElement {
	const list = document.createElement( 'ul' );
	list.className = 'newspack-my-account__navigation-list newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-half';
	links.forEach( ( { endpoint, label, url } ) => {
		const link = document.createElement( 'a' );
		link.className = 'newspack-ui__button newspack-ui__button--ghost';
		link.href = url;
		link.textContent = label;
		const item = document.createElement( 'li' );
		item.className = 'woocommerce-MyAccount-navigation-link' + ( endpoint ? ` woocommerce-MyAccount-navigation-link--${ endpoint }` : '' );
		item.appendChild( link );
		list.appendChild( item );
	} );
	return list;
}

/**
 * Put the reader's account pages in the drawer's navigation, or a link to the My
 * Account page when they couldn't be loaded. Focus stays where it is; a screen
 * reader hears the navigation's name when they arrive with the drawer open.
 *
 * @param drawer The drawer element.
 * @param nav    The drawer's navigation.
 * @param items  The account pages, or null when they couldn't be loaded.
 */
function renderAccountItems( drawer: HTMLElement, nav: HTMLElement, items: AccountItem[] | null ) {
	const links = items?.length ? items : [ { label: nav.dataset.accountLabel || '', url: nav.dataset.accountUrl || '' } ];
	nav.replaceChildren( createList( links ) );
	if ( 'open' === drawer.dataset.state ) {
		window.newspackUI?.announce?.( nav.getAttribute( 'aria-label' ) || '', false );
	}
}

/**
 * Load the reader's account pages into the drawer, once per page. A failed load
 * shows the fallback link and is tried again on the next intent or open.
 *
 * @param drawer The drawer element.
 * @return Settles once the pages, or the fallback link, are in place.
 */
export function loadAccountItems( drawer: HTMLElement ): Promise< void > {
	const pending = itemRequests.get( drawer );
	if ( pending ) {
		return pending;
	}
	const nav = drawer.querySelector< HTMLElement >( NAV_SELECTOR );
	if ( ! nav?.dataset.itemsUrl ) {
		return Promise.resolve();
	}
	const request = fetch( nav.dataset.itemsUrl, {
		credentials: 'same-origin',
		headers: { 'X-WP-Nonce': nav.dataset.nonce || '' },
	} )
		.then( response => {
			if ( ! response.ok ) {
				throw new Error( String( response.status ) );
			}
			return response.json() as Promise< { items?: AccountItem[] } >;
		} )
		.then( data => renderAccountItems( drawer, nav, Array.isArray( data?.items ) ? data.items : null ) )
		.catch( () => {
			itemRequests.delete( drawer );
			renderAccountItems( drawer, nav, null );
		} );
	itemRequests.set( drawer, request );
	return request;
}

/**
 * Start loading the account pages when the reader reaches for a trigger.
 */
function handleTriggerIntent() {
	const drawer = getAccountDrawer();
	if ( drawer && isDrawerReady( drawer ) ) {
		loadAccountItems( drawer );
	}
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
	window.newspackUI?.openDrawer?.( drawer, event.currentTarget as HTMLElement );
	loadAccountItems( drawer );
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
		window.newspackUI?.connectDrawerTrigger?.( trigger, drawer );
		trigger.addEventListener( 'click', handleTriggerClick );
		trigger.addEventListener( 'pointerenter', handleTriggerIntent );
		trigger.addEventListener( 'focus', handleTriggerIntent );
		trigger.addEventListener( 'touchstart', handleTriggerIntent, { passive: true } );
	} );
}
