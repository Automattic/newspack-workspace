type ListAction = 'subscribe' | 'unsubscribe';

interface ListUpdateResponse {
	success: boolean;
	data?: {
		subscribed?: boolean;
		message?: string;
		lists_to_add?: string[];
	};
}

const FORM_SELECTOR = '.newspack-newsletters__manage-list-form';
const ACTION_FIELD = 'newspack_newsletters_list_action';
const RESPONSE_FIELD = 'newspack_newsletters_response';
const LOADING_CLASS = 'newspack-ui__button--loading';
const LIVE_REGION_ID = 'newspack-newsletters-manage-lists-status';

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

	const body = new FormData( form );
	body.append( RESPONSE_FIELD, 'json' );

	let response: ListUpdateResponse | null = null;
	try {
		const request = await window.fetch( form.action || window.location.href, { method: 'POST', body, credentials: 'same-origin' } );
		response = ( await request.json() ) as ListUpdateResponse;
	} catch {
		response = null;
	}

	const snackbar = getSnackbar();
	if ( ! response || typeof response.success !== 'boolean' || ( ! response.success && ! snackbar ) ) {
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
	if ( snackbar ) {
		snackbar( message, 'success' );
	} else {
		ensureLiveRegion().textContent = message;
	}
	dispatchSignupActivity( response.data?.lists_to_add || [] );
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
		forms.forEach( form => {
			delete form.dataset.busy;
			const button = form.querySelector< HTMLButtonElement >( 'button[type="submit"]' );
			button?.classList.remove( LOADING_CLASS );
			button?.removeAttribute( 'aria-busy' );
		} );
	} );
	forms.forEach( form => {
		form.addEventListener( 'submit', event => {
			event.preventDefault();
			submitListForm( form );
		} );
	} );
}
