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
const LOADING_CLASS = 'newspack-ui__button--loading';

/**
 * Show a confirmation or error, through newspack-ui's snackbar when the page has it,
 * otherwise through a visually hidden live region.
 *
 * @param message Message to show.
 * @param type    'success' or 'error'.
 */
export function notify( message: string, type: 'success' | 'error' ): void {
	if ( ! message ) {
		return;
	}
	const createNotice = window.newspackUI?.notices?.createNotice;
	if ( typeof createNotice === 'function' ) {
		createNotice( message, type );
		return;
	}
	const id = `newspack-newsletters-manage-lists-${ type }`;
	let region = document.getElementById( id );
	if ( ! region ) {
		region = document.createElement( 'div' );
		region.id = id;
		region.className = 'screen-reader-text';
		region.setAttribute( 'role', 'error' === type ? 'alert' : 'status' );
		document.body.appendChild( region );
	}
	region.textContent = message;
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
 * Send one list's sign-up or unsubscribe without reloading the page. Falls back to a
 * regular form post when the request cannot complete, so the server shows its own notice.
 *
 * @param form The list's form.
 */
export async function submitListForm( form: HTMLFormElement ): Promise< void > {
	const config = window.newspackNewslettersManageLists;
	const button = form.querySelector< HTMLButtonElement >( 'button[type="submit"]' );
	if ( ! config || ! button || form.dataset.busy ) {
		return;
	}
	form.dataset.busy = 'true';
	button.classList.add( LOADING_CLASS );
	button.setAttribute( 'aria-busy', 'true' );

	const body = new FormData( form );
	body.append( 'action', config.action );

	let response: ListUpdateResponse | null = null;
	try {
		const request = await window.fetch( config.ajaxUrl, { method: 'POST', body, credentials: 'same-origin' } );
		response = ( await request.json() ) as ListUpdateResponse;
	} catch {
		response = null;
	}

	button.classList.remove( LOADING_CLASS );
	button.removeAttribute( 'aria-busy' );
	delete form.dataset.busy;

	if ( ! response || typeof response.success !== 'boolean' ) {
		form.submit();
		return;
	}
	if ( ! response.success ) {
		notify( response.data?.message || '', 'error' );
		return;
	}
	setListState( form, Boolean( response.data?.subscribed ) );
	notify( response.data?.message || '', 'success' );
	dispatchSignupActivity( response.data?.lists_to_add || [] );
}

/**
 * Handle the list forms inside a container.
 *
 * @param container Element holding the Newsletters page.
 */
export function initManageLists( container: ParentNode = document ): void {
	container.querySelectorAll< HTMLFormElement >( FORM_SELECTOR ).forEach( form => {
		form.addEventListener( 'submit', event => {
			event.preventDefault();
			submitListForm( form );
		} );
	} );
}
