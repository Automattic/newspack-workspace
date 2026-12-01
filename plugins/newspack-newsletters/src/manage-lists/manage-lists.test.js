import { initManageLists, submitListForm, submitUnsubscribeAll } from './manage-lists';

beforeEach( () => {
	jest.useRealTimers();
} );

function renderList( { subscribed = false } = {} ) {
	document.body.innerHTML = `
		<form class="newspack-newsletters__manage-list-form" method="post">
			<input type="hidden" name="newspack_newsletters_subscription" value="nonce" />
			<input type="hidden" name="newspack_newsletters_list" value="the-evening" />
			<input type="hidden" name="newspack_newsletters_list_action" value="${ subscribed ? 'unsubscribe' : 'subscribe' }" />
			<button
				type="submit"
				class="newspack-ui__button ${ subscribed ? 'newspack-ui__button--secondary' : 'newspack-ui__button--primary' }"
				aria-label="${ subscribed ? 'Unsubscribe from The Evening' : 'Sign up for The Evening' }"
				data-subscribe-label="Sign up"
				data-subscribe-name="Sign up for The Evening"
				data-unsubscribe-label="Unsubscribe"
				data-unsubscribe-name="Unsubscribe from The Evening"
			><span>${ subscribed ? 'Unsubscribe' : 'Sign up' }</span></button>
		</form>`;
	const form = document.querySelector( 'form' );
	form.submit = jest.fn();
	return { form, button: form.querySelector( 'button' ), action: form.querySelector( '[name="newspack_newsletters_list_action"]' ) };
}

function respondWith( body ) {
	window.fetch = jest.fn().mockResolvedValue( { json: () => Promise.resolve( body ) } );
}

describe( 'submitListForm', () => {
	let createNotice;

	beforeEach( () => {
		createNotice = jest.fn();
		window.newspackUI = { notices: { createNotice } };
		window.newspackRAS = [];
	} );

	it( 'posts to the page asking for JSON, then flips the button and confirms a sign-up', async () => {
		const { form, button, action } = renderList();
		respondWith( { success: true, data: { subscribed: true, message: "You're signed up for The Evening.", lists_to_add: [ 'the-evening' ] } } );

		await submitListForm( form );

		const [ url, request ] = window.fetch.mock.calls[ 0 ];
		expect( url ).toBe( window.location.href );
		expect( request.body.get( 'newspack_newsletters_response' ) ).toBe( 'json' );
		expect( button.textContent ).toBe( 'Unsubscribe' );
		expect( button.getAttribute( 'aria-label' ) ).toBe( 'Unsubscribe from The Evening' );
		expect( button.classList.contains( 'newspack-ui__button--secondary' ) ).toBe( true );
		expect( button.classList.contains( 'newspack-ui__button--loading' ) ).toBe( false );
		expect( action.value ).toBe( 'unsubscribe' );
		expect( createNotice ).toHaveBeenCalledWith( "You're signed up for The Evening.", 'success' );
		expect( window.newspackRAS ).toHaveLength( 1 );
	} );

	it( 'keeps the button as it was and shows the error when the server refuses', async () => {
		const { form, button, action } = renderList( { subscribed: true } );
		respondWith( { success: false, data: { message: "We couldn't unsubscribe you from The Evening." } } );

		await submitListForm( form );

		expect( button.textContent ).toBe( 'Unsubscribe' );
		expect( action.value ).toBe( 'unsubscribe' );
		expect( createNotice ).toHaveBeenCalledWith( "We couldn't unsubscribe you from The Evening.", 'error' );
		expect( form.submit ).not.toHaveBeenCalled();
	} );

	it( 'posts the form the regular way when the response is not JSON', async () => {
		const { form } = renderList();
		window.fetch = jest.fn().mockResolvedValue( { json: () => Promise.reject( new SyntaxError( 'Unexpected token <' ) ) } );

		await submitListForm( form );

		expect( form.submit ).toHaveBeenCalled();
		expect( form.dataset.busy ).toBe( 'true' );
		expect( createNotice ).not.toHaveBeenCalled();
	} );

	it( 'posts the form the regular way for an error when the page has no snackbar to show it', async () => {
		delete window.newspackUI;
		const { form } = renderList();
		respondWith( { success: false, data: { message: 'This newsletter is not available.' } } );

		await submitListForm( form );

		expect( form.submit ).toHaveBeenCalled();
		expect( form.dataset.busy ).toBe( 'true' );
	} );

	it( 'announces a confirmation through a live region that exists before it, when there is no snackbar', async () => {
		delete window.newspackUI;
		const { form } = renderList();
		initManageLists();
		const region = document.querySelector( '[role="status"]' );
		expect( region.textContent ).toBe( '' );
		respondWith( { success: true, data: { subscribed: true, message: "You're signed up for The Evening.", lists_to_add: [] } } );

		await submitListForm( form );

		expect( document.querySelector( '[role="status"]' ) ).toBe( region );
		expect( region.textContent ).toBe( "You're signed up for The Evening." );
		expect( window.newspackRAS ).toHaveLength( 0 );
	} );
} );

function renderPageWithUnsubscribeAll() {
	const row = id => `
		<form class="newspack-newsletters__manage-list-form" method="post">
			<input type="hidden" name="newspack_newsletters_list" value="${ id }" />
			<input type="hidden" name="newspack_newsletters_list_action" value="unsubscribe" />
			<button type="submit" class="newspack-ui__button newspack-ui__button--secondary"
				data-subscribe-label="Sign up" data-subscribe-name="Sign up for ${ id }"
				data-unsubscribe-label="Unsubscribe" data-unsubscribe-name="Unsubscribe from ${ id }"
			><span>Unsubscribe</span></button>
		</form>`;
	document.body.innerHTML = `
		${ row( 'the-morning' ) }
		${ row( 'the-evening' ) }
		<section class="newspack-newsletters__manage-unsubscribe-all"></section>
		<dialog class="newspack-ui__modal-container" data-state="open">
			<form class="newspack-newsletters__manage-unsubscribe-all-form" method="post">
				<input type="hidden" name="newspack_newsletters_unsubscribe_all" value="1" />
				<button type="submit" class="newspack-ui__modal__close"><span>Cancel</span></button>
				<button type="submit" class="confirm"><span>Unsubscribe from all</span></button>
			</form>
		</dialog>`;
	const form = document.querySelector( '.newspack-newsletters__manage-unsubscribe-all-form' );
	form.submit = jest.fn();
	const actionOf = id =>
		document.querySelector( `input[value="${ id }"]` ).parentElement.querySelector( '[name="newspack_newsletters_list_action"]' ).value;
	return { form, actionOf, section: document.querySelector( '.newspack-newsletters__manage-unsubscribe-all' ) };
}

describe( 'submitUnsubscribeAll', () => {
	let createNotice;

	beforeEach( () => {
		createNotice = jest.fn();
		window.newspackUI = { notices: { createNotice } };
	} );

	it( 'sets every row to Sign up, hides the section, closes the dialog and confirms', async () => {
		const { form, actionOf, section } = renderPageWithUnsubscribeAll();
		respondWith( { success: true, data: { removed: [ 'the-morning', 'the-evening' ], message: "You've unsubscribed from all newsletters." } } );

		await submitUnsubscribeAll( form );

		expect( window.fetch.mock.calls[ 0 ][ 1 ].body.get( 'newspack_newsletters_unsubscribe_all' ) ).toBe( '1' );
		expect( actionOf( 'the-morning' ) ).toBe( 'subscribe' );
		expect( actionOf( 'the-evening' ) ).toBe( 'subscribe' );
		expect( section.hidden ).toBe( true );
		expect( form.closest( 'dialog' ).dataset.state ).toBe( 'closed' );
		expect( createNotice ).toHaveBeenCalledWith( "You've unsubscribed from all newsletters.", 'success' );
	} );

	it( 'after a partial failure, sets only the rows the server reports as left and keeps the section', async () => {
		const { form, actionOf, section } = renderPageWithUnsubscribeAll();
		respondWith( { success: false, data: { removed: [ 'the-morning' ], message: "We couldn't unsubscribe you from every newsletter." } } );

		await submitUnsubscribeAll( form );

		expect( actionOf( 'the-morning' ) ).toBe( 'subscribe' );
		expect( actionOf( 'the-evening' ) ).toBe( 'unsubscribe' );
		expect( section.hidden ).toBe( false );
		expect( createNotice ).toHaveBeenCalledWith( "We couldn't unsubscribe you from every newsletter.", 'error' );
	} );

	it( 'posts the form the regular way when the response is not JSON', async () => {
		const { form } = renderPageWithUnsubscribeAll();
		window.fetch = jest.fn().mockResolvedValue( { json: () => Promise.reject( new SyntaxError( 'Unexpected token <' ) ) } );

		await submitUnsubscribeAll( form );

		expect( form.submit ).toHaveBeenCalled();
		expect( form.querySelector( '.confirm' ).classList.contains( 'newspack-ui__button--loading' ) ).toBe( true );
		expect( form.querySelector( '.newspack-ui__modal__close' ).classList.contains( 'newspack-ui__button--loading' ) ).toBe( false );
	} );
} );

describe( 'signing up after leaving every list', () => {
	it( 'shows the Unsubscribe from all section again', async () => {
		const { section } = renderPageWithUnsubscribeAll();
		section.hidden = true;
		document.querySelectorAll( '[name="newspack_newsletters_list_action"]' ).forEach( field => ( field.value = 'subscribe' ) );
		const form = document.querySelector( '.newspack-newsletters__manage-list-form' );
		window.newspackUI = { notices: { createNotice: jest.fn() } };
		respondWith( { success: true, data: { subscribed: true, message: 'ok', lists_to_add: [] } } );

		await submitListForm( form );

		expect( section.hidden ).toBe( false );
	} );
} );

describe( 'focus after Unsubscribe from all', () => {
	beforeEach( () => {
		window.newspackUI = { notices: { createNotice: jest.fn() } };
		jest.useFakeTimers();
	} );

	it( 'moves to the first row when the section hides', async () => {
		const { form } = renderPageWithUnsubscribeAll();
		respondWith( { success: true, data: { removed: [ 'the-morning', 'the-evening' ], message: 'done' } } );

		await submitUnsubscribeAll( form );
		jest.runAllTimers();

		expect( document.activeElement ).toBe( document.querySelector( '.newspack-newsletters__manage-list-form button' ) );
	} );

	it( 'stays put when the section is still shown', async () => {
		const { form } = renderPageWithUnsubscribeAll();
		const opener = document.createElement( 'button' );
		document.body.appendChild( opener );
		opener.focus();
		respondWith( { success: false, data: { removed: [], message: 'failed' } } );

		await submitUnsubscribeAll( form );
		jest.runAllTimers();

		expect( document.activeElement ).toBe( opener );
	} );
} );

describe( 'opening Unsubscribe from all', () => {
	function renderWithOpener() {
		renderPageWithUnsubscribeAll();
		const modal = document.querySelector( 'dialog' );
		modal.dataset.state = 'closed';
		const opener = document.createElement( 'a' );
		opener.className = 'newspack-newsletters__manage-unsubscribe-all-button';
		opener.href = '?newspack_newsletters_unsubscribe_all=1';
		document.querySelector( '.newspack-newsletters__manage-unsubscribe-all' ).appendChild( opener );
		window.newspackUI = { notices: { createNotice: jest.fn() } };
		initManageLists();
		return { modal, opener };
	}

	it( 'opens the dialog as a button, including with Space', () => {
		const { modal, opener } = renderWithOpener();

		opener.dispatchEvent( new KeyboardEvent( 'keydown', { key: ' ', bubbles: true, cancelable: true } ) );

		expect( opener.getAttribute( 'role' ) ).toBe( 'button' );
		expect( modal.dataset.state ).toBe( 'open' );
	} );

	it( 'waits while a list request is in flight', () => {
		const { modal, opener } = renderWithOpener();
		document.querySelector( '.newspack-newsletters__manage-list-form' ).dataset.busy = 'true';

		opener.click();

		expect( modal.dataset.state ).toBe( 'closed' );
	} );
} );
