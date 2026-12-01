import { initManageLists, submitListForm } from './manage-lists';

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
