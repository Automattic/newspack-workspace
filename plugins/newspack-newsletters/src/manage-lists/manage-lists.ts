type ListAction = 'subscribe' | 'unsubscribe';

interface ListUpdateResponse {
	success: boolean;
	data?: {
		subscribed?: boolean;
		message?: string;
		lists_to_add?: string[];
		removed?: string[];
	};
}

const FORM_SELECTOR = '.newspack-newsletters__manage-list-form';
const ACTION_FIELD = 'newspack_newsletters_list_action';
const RESPONSE_FIELD = 'newspack_newsletters_response';
const LOADING_CLASS = 'newspack-ui__button--loading';
const LIVE_REGION_ID = 'newspack-newsletters-manage-lists-status';
const LIST_FIELD = 'newspack_newsletters_list';
const UNSUBSCRIBE_ALL_SECTION = '.newspack-newsletters__manage-unsubscribe-all';
const UNSUBSCRIBE_ALL_BUTTON = '.newspack-newsletters__manage-unsubscribe-all-button';
const UNSUBSCRIBE_ALL_FORM = '.newspack-newsletters__manage-unsubscribe-all-form';
const UNSUBSCRIBE_ALL_PREMIUM_NOTE = '.newspack-newsletters__manage-unsubscribe-all-premium';
const PREMIUM_UNSUBSCRIBE_FORM = '.newspack-newsletters__manage-premium-unsubscribe-form';

function getSnackbar(): ( ( message: string, type?: string ) => unknown ) | null {
	const createNotice = window.newspackUI?.notices?.createNotice;
	return typeof createNotice === 'function' ? createNotice : null;
}

/**
 * Add the live region used when newspack-ui's snackbar is not on the page. It has to
 * exist before its first message, or screen readers may not announce that message.
 */
function ensureLiveRegion(): HTMLElement {
	let region = document.getElementById( LIVE_REGION_ID );
	if ( ! region ) {
		region = document.createElement( 'div' );
		region.id = LIVE_REGION_ID;
		region.className = 'screen-reader-text';
		region.setAttribute( 'role', 'status' );
		document.body.appendChild( region );
	}
	return region;
}

/**
 * Set a list's button and hidden action field to match whether the reader is on the list.
 *
 * @param form       The list's form.
 * @param subscribed Whether the reader is on the list.
 */
export function setListState( form: HTMLFormElement, subscribed: boolean ): void {
	const button = form.querySelector< HTMLButtonElement >( 'button[type="submit"]' );
	const actionField = form.querySelector< HTMLInputElement >( `input[name="${ ACTION_FIELD }"]` );
	if ( ! button || ! actionField ) {
		return;
	}
	const nextAction: ListAction = subscribed ? 'unsubscribe' : 'subscribe';
	actionField.value = nextAction;
	if ( 'true' === form.dataset.locked ) {
		form.hidden = ! subscribed;
	}
	button.classList.toggle( 'newspack-ui__button--primary', ! subscribed );
	button.classList.toggle( 'newspack-ui__button--secondary', subscribed );
	const label = button.dataset[ `${ nextAction }Label` ] || '';
	const name = button.dataset[ `${ nextAction }Name` ] || label;
	const labelElement = button.querySelector( 'span' );
	if ( labelElement ) {
		labelElement.textContent = label;
	}
	button.setAttribute( 'aria-label', name );
}

/**
 * Whether the reader is on any of the lists whose forms match a selector.
 *
 * @param selector Selector for the list forms.
 */
function isOnAnyList( selector: string ): boolean {
	return [ ...document.querySelectorAll< HTMLInputElement >( `${ selector } input[name="${ ACTION_FIELD }"]` ) ].some(
		field => 'unsubscribe' === field.value
	);
}

/**
 * Show "Unsubscribe from all" only while the reader is on at least one list, and its
 * note about subscriber-only newsletters only while they are on one of those.
 */
export function updateUnsubscribeAllVisibility(): void {
	const section = document.querySelector< HTMLElement >( UNSUBSCRIBE_ALL_SECTION );
	if ( section ) {
		section.hidden = ! isOnAnyList( FORM_SELECTOR );
	}
	const onPremiumList = isOnAnyList( `${ FORM_SELECTOR }[data-premium-title]` );
	document.querySelectorAll< HTMLElement >( UNSUBSCRIBE_ALL_PREMIUM_NOTE ).forEach( note => {
		note.hidden = ! onPremiumList;
	} );
}

/**
 * Move focus to the nearest list button still shown, after a list's own button hides.
 *
 * @param form The list's form, now hidden.
 */
function focusNearestListButton( form: HTMLFormElement ): void {
	const forms = [ ...document.querySelectorAll< HTMLFormElement >( FORM_SELECTOR ) ];
	const index = forms.indexOf( form );
	const nearest = [ ...forms.slice( index + 1 ), ...forms.slice( 0, Math.max( index, 0 ) ).reverse() ].find( candidate => ! candidate.hidden );
	nearest?.querySelector< HTMLButtonElement >( 'button[type="submit"]' )?.focus();
}

/**
 * Report a sign-up to Audience Management, as the full-page flow does after its redirect.
 *
 * @param lists Lists the reader just joined.
 */
function dispatchSignupActivity( lists: string[] ): void {
	if ( ! lists.length ) {
		return;
	}
	window.newspackRAS = window.newspackRAS || [];
	window.newspackRAS.push( ras => {
		const getReader = ras.getReader as ( () => { email?: string; authenticated?: boolean } | null ) | undefined;
		const reader = typeof getReader === 'function' ? getReader() : null;
		if ( reader?.email && reader?.authenticated ) {
			ras.dispatchActivity( 'newsletter_signup', {
				email: reader.email,
				lists,
				newsletters_subscription_method: 'my-account',
			} );
		}
	} );
}

/**
 * Post a form to the page asking for JSON.
 *
 * @param form The form to post.
 * @return The parsed response, or null when the request failed or the reply isn't the expected JSON.
 */
async function postForJson( form: HTMLFormElement ): Promise< ListUpdateResponse | null > {
	const body = new FormData( form );
	body.append( RESPONSE_FIELD, 'json' );
	try {
		const request = await window.fetch( form.action || window.location.href, { method: 'POST', body, credentials: 'same-origin' } );
		const response = ( await request.json() ) as ListUpdateResponse;
		return typeof response?.success === 'boolean' ? response : null;
	} catch {
		return null;
	}
}

/**
 * Send one list's sign-up or unsubscribe without reloading the page. The request goes to
 * the page itself, so the server sees the same lists the reader was shown. When it cannot
 * complete, or fails with no snackbar to show why, the form is posted the regular way so
 * the server shows its own notice.
 *
 * @param form The list's form.
 */
export async function submitListForm( form: HTMLFormElement ): Promise< void > {
	const button = form.querySelector< HTMLButtonElement >( 'button[type="submit"]' );
	if ( ! button || form.dataset.busy ) {
		return;
	}
	form.dataset.busy = 'true';
	button.classList.add( LOADING_CLASS );
	button.setAttribute( 'aria-busy', 'true' );

	const response = await postForJson( form );
	const snackbar = getSnackbar();
	if ( ! response || ( ! response.success && ! snackbar ) ) {
		form.submit();
		return;
	}

	button.classList.remove( LOADING_CLASS );
	button.removeAttribute( 'aria-busy' );
	delete form.dataset.busy;
	const message = response.data?.message || '';
	if ( ! response.success ) {
		snackbar?.( message, 'error' );
		return;
	}
	setListState( form, Boolean( response.data?.subscribed ) );
	updateUnsubscribeAllVisibility();
	if ( form.hidden ) {
		focusNearestListButton( form );
	}
	if ( snackbar ) {
		snackbar( message, 'success' );
	} else {
		ensureLiveRegion().textContent = message;
	}
	dispatchSignupActivity( response.data?.lists_to_add || [] );
}

/**
 * Unsubscribe from every list from the confirmation dialog, then set each row the
 * server reports as left to "Sign up". Falls back to a regular form post when the
 * request cannot complete.
 *
 * @param form The dialog's form.
 */
export async function submitUnsubscribeAll( form: HTMLFormElement ): Promise< void > {
	if ( form.dataset.busy ) {
		return;
	}
	const button = form.querySelector< HTMLButtonElement >( 'button[type="submit"]:not(.newspack-ui__modal__close)' );
	form.dataset.busy = 'true';
	button?.classList.add( LOADING_CLASS );
	button?.setAttribute( 'aria-busy', 'true' );

	const response = await postForJson( form );
	if ( ! response ) {
		form.submit();
		return;
	}

	delete form.dataset.busy;
	button?.classList.remove( LOADING_CLASS );
	button?.removeAttribute( 'aria-busy' );

	const removed = response.data?.removed || [];
	document.querySelectorAll< HTMLFormElement >( FORM_SELECTOR ).forEach( listForm => {
		const listField = listForm.querySelector< HTMLInputElement >( `input[name="${ LIST_FIELD }"]` );
		if ( listField && removed.includes( listField.value ) ) {
			setListState( listForm, false );
		}
	} );
	updateUnsubscribeAllVisibility();

	form.closest( '.newspack-ui__modal-container' )?.setAttribute( 'data-state', 'closed' );
	if ( document.querySelector< HTMLElement >( UNSUBSCRIBE_ALL_SECTION )?.hidden ) {
		window.setTimeout( () => document.querySelector< HTMLButtonElement >( `${ FORM_SELECTOR }:not([hidden]) button[type="submit"]` )?.focus() );
	}
	getSnackbar()?.( response.data?.message || '', response.success ? 'success' : 'error' );
}

/**
 * Unsubscribe from a subscriber-only list from its confirmation dialog, then update
 * the list's row. Falls back to a regular post of the dialog's form, which carries the
 * confirmation, when the request cannot complete.
 *
 * @param form     The dialog's form.
 * @param listForm The form of the list being left.
 */
export async function submitPremiumUnsubscribe( form: HTMLFormElement, listForm: HTMLFormElement ): Promise< void > {
	if ( form.dataset.busy ) {
		return;
	}
	const button = form.querySelector< HTMLButtonElement >( 'button[type="submit"]:not(.newspack-ui__modal__close)' );
	form.dataset.busy = 'true';
	button?.classList.add( LOADING_CLASS );
	button?.setAttribute( 'aria-busy', 'true' );

	const response = await postForJson( form );
	if ( ! response ) {
		form.submit();
		return;
	}

	delete form.dataset.busy;
	button?.classList.remove( LOADING_CLASS );
	button?.removeAttribute( 'aria-busy' );
	if ( response.success ) {
		setListState( listForm, Boolean( response.data?.subscribed ) );
		updateUnsubscribeAllVisibility();
	}
	form.closest( '.newspack-ui__modal-container' )?.setAttribute( 'data-state', 'closed' );
	getSnackbar()?.( response.data?.message || '', response.success ? 'success' : 'error' );
}

/**
 * Set up the dialog that confirms leaving a subscriber-only list.
 *
 * @return Opens the dialog for a list's form, or null when the dialog can't be used.
 */
function initPremiumUnsubscribe(): ( ( listForm: HTMLFormElement ) => void ) | null {
	const form = document.querySelector< HTMLFormElement >( PREMIUM_UNSUBSCRIBE_FORM );
	const modal = form?.closest< HTMLElement >( '.newspack-ui__modal-container' );
	const listField = form?.querySelector< HTMLInputElement >( `input[name="${ LIST_FIELD }"]` );
	if ( ! form || ! modal || ! listField || ! getSnackbar() ) {
		return null;
	}
	const description = form.querySelector< HTMLElement >( '.newspack-newsletters__manage-premium-unsubscribe-description' );
	if ( description ) {
		description.id = 'newspack-newsletters-premium-unsubscribe-description';
		modal.setAttribute( 'aria-describedby', description.id );
	}
	const title = modal.querySelector< HTMLElement >( '.newspack-ui__modal__header h2' );
	let listForm: HTMLFormElement | null = null;
	form.addEventListener( 'submit', event => {
		event.preventDefault();
		if ( listForm ) {
			submitPremiumUnsubscribe( form, listForm );
		}
	} );
	return ( nextListForm: HTMLFormElement ) => {
		listForm = nextListForm;
		listField.value = nextListForm.querySelector< HTMLInputElement >( `input[name="${ LIST_FIELD }"]` )?.value || '';
		if ( title ) {
			title.textContent = nextListForm.dataset.premiumTitle || '';
		}
		modal.setAttribute( 'data-state', 'open' );
	};
}

/**
 * Open the "Unsubscribe from all" confirmation in newspack-ui's dialog. Without the
 * dialog the button's link leads to the confirmation step on the page instead.
 */
function initUnsubscribeAll(): void {
	const opener = document.querySelector< HTMLAnchorElement >( UNSUBSCRIBE_ALL_BUTTON );
	const form = document.querySelector< HTMLFormElement >( UNSUBSCRIBE_ALL_FORM );
	const modal = form?.closest< HTMLElement >( '.newspack-ui__modal-container' );
	if ( ! opener || ! form || ! modal || ! getSnackbar() ) {
		return;
	}
	const description = form.querySelector< HTMLElement >( '.newspack-newsletters__manage-unsubscribe-all-description' );
	if ( description ) {
		description.id = 'newspack-newsletters-unsubscribe-all-description';
		modal.setAttribute( 'aria-describedby', description.id );
	}
	opener.setAttribute( 'role', 'button' );
	opener.setAttribute( 'aria-haspopup', 'dialog' );
	const open = ( event: Event ) => {
		event.preventDefault();
		if ( document.querySelector( `${ FORM_SELECTOR }[data-busy]` ) ) {
			return;
		}
		modal.setAttribute( 'data-state', 'open' );
	};
	opener.addEventListener( 'click', open );
	opener.addEventListener( 'keydown', event => {
		if ( ' ' === event.key ) {
			open( event );
		}
	} );
	form.addEventListener( 'submit', event => {
		event.preventDefault();
		submitUnsubscribeAll( form );
	} );
}

/**
 * Handle the list forms inside a container.
 *
 * @param container Element holding the Newsletters page.
 */
export function initManageLists( container: ParentNode = document ): void {
	const forms = container.querySelectorAll< HTMLFormElement >( FORM_SELECTOR );
	if ( ! forms.length ) {
		return;
	}
	if ( ! getSnackbar() ) {
		ensureLiveRegion();
	}
	window.addEventListener( 'pageshow', event => {
		if ( ! event.persisted ) {
			return;
		}
		document
			.querySelectorAll< HTMLFormElement >( `${ FORM_SELECTOR }, ${ UNSUBSCRIBE_ALL_FORM }, ${ PREMIUM_UNSUBSCRIBE_FORM }` )
			.forEach( form => {
				delete form.dataset.busy;
				form.querySelectorAll< HTMLButtonElement >( 'button[type="submit"]' ).forEach( button => {
					button.classList.remove( LOADING_CLASS );
					button.removeAttribute( 'aria-busy' );
				} );
			} );
	} );
	const openPremiumUnsubscribe = initPremiumUnsubscribe();
	forms.forEach( form => {
		form.addEventListener( 'submit', event => {
			const leavingPremium =
				form.dataset.premiumTitle && 'unsubscribe' === form.querySelector< HTMLInputElement >( `input[name="${ ACTION_FIELD }"]` )?.value;
			if ( leavingPremium && ! openPremiumUnsubscribe ) {
				return;
			}
			event.preventDefault();
			if ( leavingPremium && openPremiumUnsubscribe ) {
				if ( ! form.dataset.busy ) {
					openPremiumUnsubscribe( form );
				}
				return;
			}
			submitListForm( form );
		} );
	} );
	initUnsubscribeAll();
}
