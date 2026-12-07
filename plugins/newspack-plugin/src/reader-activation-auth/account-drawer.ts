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

const LIST_TEMPLATE_SELECTOR = 'template.newspack-reader-account-drawer__list-template';

const ALERT_SELECTOR = '.newspack-reader-account-drawer__alert';

const MENU_ALERT_TEMPLATE_SELECTOR = 'template.newspack-reader-account-drawer__menu-alert-template';

const ALERT_TEMPLATE_SELECTOR = 'template.newspack-reader-account-drawer__alert-template';

const PAYMENT_NOTICE_SELECTOR = '.newspack-ui__snackbar__item[data-notice-group="payment-needed"]';

const SIGN_OUT_SELECTOR = '.newspack-my-account__navigation-footer .newspack-my-account__sign-out-link';

/** The payment problem the drawer leads with. */
interface AccountAlert {
	kind: string;
	type: string;
	message: string;
	url: string;
	label: string;
	context?: string;
}

/** One of the reader's My Account pages. */
interface AccountItem {
	endpoint: string;
	label: string;
	url: string;
	alert?: string | null;
}

const itemRequests = new WeakMap< HTMLElement, Promise< void > >();

const stateObservers = new WeakMap< HTMLElement, MutationObserver >();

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
 * Fill a link with its label, and the warning line of a page that fixes a payment
 * problem, built from the template the page prints with the sidebar's markup.
 *
 * @param drawer The drawer element.
 * @param link   The link.
 * @param label  The page's label.
 * @param alert  The warning line, if any.
 */
function fillLink( drawer: HTMLElement, link: HTMLAnchorElement, label: string, alert?: string | null ) {
	const template = alert ? drawer.querySelector< HTMLTemplateElement >( MENU_ALERT_TEMPLATE_SELECTOR ) : null;
	const line = template?.content.firstElementChild?.cloneNode( true ) as HTMLElement | undefined;
	const lineLabel = line?.querySelector( '.newspack-my-account__nav-alert-label' );
	if ( ! alert || ! line || ! lineLabel ) {
		link.textContent = label;
		return;
	}
	const text = document.createElement( 'span' );
	text.className = 'newspack-my-account__nav-label';
	text.textContent = label;
	lineLabel.textContent = alert;
	link.replaceChildren( text, line );
}

/**
 * A list of links built from the template the page prints with the My Account
 * sidebar's list markup, so the shared styles give both the same look.
 *
 * @param drawer The drawer element.
 * @param links  The links' labels and URLs, and their endpoints and warning lines when known.
 * @return The list element, or null when the page has no template.
 */
function createList(
	drawer: HTMLElement,
	links: Array< Pick< AccountItem, 'label' | 'url' > & Partial< Pick< AccountItem, 'endpoint' | 'alert' > > >
): HTMLElement | null {
	const template = drawer.querySelector< HTMLTemplateElement >( LIST_TEMPLATE_SELECTOR );
	const list = template?.content.firstElementChild?.cloneNode( true ) as HTMLElement | undefined;
	const prototype = list?.querySelector( 'li' );
	if ( ! list || ! prototype ) {
		return null;
	}
	prototype.remove();
	links.forEach( ( { endpoint, label, url, alert } ) => {
		const item = prototype.cloneNode( true ) as HTMLElement;
		const link = item.querySelector( 'a' );
		if ( ! link ) {
			return;
		}
		if ( endpoint ) {
			item.classList.add( `woocommerce-MyAccount-navigation-link--${ endpoint }` );
		}
		link.href = url;
		fillLink( drawer, link, label, alert );
		list.appendChild( item );
	} );
	return list;
}

/**
 * Match Sign out to the one the My Account sidebar shows the reader: its label,
 * or none at all.
 *
 * @param drawer  The drawer element.
 * @param signOut The label, or null when the sidebar shows no Sign out.
 */
function applySignOut( drawer: HTMLElement, signOut: string | null ) {
	const item = drawer.querySelector( SIGN_OUT_SELECTOR );
	if ( null === signOut ) {
		item?.remove();
		return;
	}
	const label = item?.querySelector( '.newspack-my-account__sign-out-label' );
	if ( label && signOut ) {
		label.textContent = signOut;
	}
}

/**
 * Hide the snackbar that asks for a payment while the open drawer asks for one too, and
 * bring it back once the drawer closes. It is never dismissed, so readers who don't
 * open the drawer still see it.
 *
 * @param drawer The drawer element.
 */
export function syncPaymentNotices( drawer: HTMLElement ) {
	const hide = 'open' === drawer.dataset.state && 'payment' === drawer.dataset.alertKind;
	document.querySelectorAll< HTMLElement >( PAYMENT_NOTICE_SELECTOR ).forEach( notice => {
		if ( hide ) {
			notice.style.setProperty( 'display', 'none' );
		} else {
			notice.style.removeProperty( 'display' );
		}
	} );
}

/**
 * Show the alert the drawer leads with, built from the notice the page prints for its
 * type, or none.
 *
 * @param drawer The drawer element.
 * @param alert  The alert, or null when nothing needs the reader.
 */
function renderAlert( drawer: HTMLElement, alert: AccountAlert | null ) {
	const container = drawer.querySelector< HTMLElement >( ALERT_SELECTOR );
	if ( ! container ) {
		return;
	}
	const template = alert
		? [ ...drawer.querySelectorAll< HTMLTemplateElement >( ALERT_TEMPLATE_SELECTOR ) ].find( item => item.dataset.type === alert.type )
		: undefined;
	const notice = template?.content.firstElementChild?.cloneNode( true ) as HTMLElement | undefined;
	const message = notice?.querySelector( 'p' );
	const button = notice?.querySelector( 'a' );
	if ( ! alert || ! notice || ! message || ! button ) {
		container.replaceChildren();
		container.hidden = true;
		delete drawer.dataset.alertKind;
		syncPaymentNotices( drawer );
		return;
	}
	message.textContent = alert.message;
	button.href = alert.url;
	button.textContent = alert.label;
	if ( alert.context ) {
		const context = document.createElement( 'span' );
		context.className = 'screen-reader-text';
		context.textContent = alert.context;
		button.append( ' ', context );
	}
	container.replaceChildren( notice );
	container.hidden = false;
	drawer.dataset.alertKind = alert.kind;
	syncPaymentNotices( drawer );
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
	const list = createList( drawer, links );
	if ( list ) {
		nav.replaceChildren( list );
	}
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
			return response.json() as Promise< { items?: AccountItem[]; sign_out?: string | null; alert?: AccountAlert | null } >;
		} )
		.then( data => {
			renderAlert( drawer, data?.alert && typeof data.alert === 'object' ? data.alert : null );
			renderAccountItems( drawer, nav, Array.isArray( data?.items ) ? data.items : null );
			if ( data && 'sign_out' in data ) {
				applySignOut( drawer, data.sign_out ?? null );
			}
		} )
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
	if ( ! stateObservers.has( drawer ) ) {
		const observer = new MutationObserver( () => syncPaymentNotices( drawer ) );
		observer.observe( drawer, { attributes: true, attributeFilter: [ 'data-state' ] } );
		stateObservers.set( drawer, observer );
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
