/**
 * Renaming a group runs inside a newspack-ui modal, alongside the modal script's own
 * submit handling. A save has to send exactly one request however often it's
 * pressed, and release the button afterwards.
 */

/**
 * Render the group page's rename modal and load both scripts in page order.
 *
 * @param {string} content Markup for inside the group content, such as invite link controls.
 */
function renderRenameModal( content = '' ) {
	document.body.innerHTML = `
		<div class="newspack-my-account__group_subscription__content" data-subscription-id="12" data-invite-link="https://example.test/join/abc">${ content }</div>
		<h2 data-group-name>Newsroom</h2>
		<div id="newspack-my-account__group_subscription--rename" class="newspack-ui__modal-container" data-state="open">
			<div class="newspack-ui__modal">
				<form class="newspack-ui__modal__content newspack-my-account__group--rename-form" data-subscription-id="12" data-error-text="Could not rename.">
					<input type="text" class="newspack-my-account__group--rename-input" name="group_name" value="Newsroom">
					<button type="submit" class="newspack-ui__button newspack-my-account__group--rename-save"><span>Save</span></button>
				</form>
			</div>
		</div>
	`;
	jest.isolateModules( () => {
		require( '../../newspack-ui/js/modals' );
		require( './group-subscriptions' );
	} );
	return {
		form: document.querySelector( '.newspack-my-account__group--rename-form' ),
		button: document.querySelector( '.newspack-my-account__group--rename-save' ),
	};
}

let resolveFetch;

/**
 * Wait until a condition holds, polling between tasks.
 *
 * @param {Function} condition Returns true once the wait is over.
 */
async function waitFor( condition ) {
	const deadline = Date.now() + 2000;
	while ( ! condition() && Date.now() < deadline ) {
		await new Promise( resolve => setTimeout( resolve, 20 ) );
	}
}

beforeEach( () => {
	global.newspackMyAccountV1 = {
		rest: { base_url: 'https://example.test/wp-json/', namespaces: { group: 'newspack/v1/group' }, nonce: 'nonce-123' },
		labels: {},
	};
	global.newspackUI = { notices: { createNotice: jest.fn() } };
	global.fetch = jest.fn(
		() =>
			new Promise( resolve => {
				resolveFetch = () => resolve( { ok: true, json: () => Promise.resolve( { name: 'Newsroom' } ) } );
			} )
	);
} );

afterEach( () => {
	delete global.fetch;
	delete global.newspackMyAccountV1;
	delete global.newspackUI;
	document.body.innerHTML = '';
} );

describe( 'group rename', () => {
	it( 'sends one request while saving, and releases the button when done', async () => {
		const { form, button } = renderRenameModal();

		form.requestSubmit( button );
		form.requestSubmit( button );

		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		expect( global.fetch.mock.calls[ 0 ][ 0 ] ).toBe( 'https://example.test/wp-json/newspack/v1/group/name' );
		expect( button.getAttribute( 'aria-busy' ) ).toBe( 'true' );

		resolveFetch();
		await waitFor( () => ! button.hasAttribute( 'aria-busy' ) );

		expect( button.hasAttribute( 'aria-busy' ) ).toBe( false );
		expect( button.hasAttribute( 'aria-disabled' ) ).toBe( false );
	} );

	it( 'clears the error from a failed save once a retry succeeds', async () => {
		const errorNotice = document.createElement( 'div' );
		errorNotice.classList.add( 'active' );
		global.newspackUI.notices.createNotice.mockImplementation( ( message, type ) =>
			'error' === type ? errorNotice : document.createElement( 'div' )
		);
		global.newspackUI.notices.closeNotice = jest.fn();
		global.fetch
			.mockResolvedValueOnce( { ok: false, json: () => Promise.resolve( { message: 'Could not rename.' } ) } )
			.mockResolvedValueOnce( { ok: true, json: () => Promise.resolve( { name: 'Newsroom' } ) } );
		const { form, button } = renderRenameModal();

		form.requestSubmit( button );
		await waitFor( () => ! button.hasAttribute( 'aria-busy' ) );
		expect( global.newspackUI.notices.closeNotice ).not.toHaveBeenCalled();

		form.requestSubmit( button );
		await waitFor( () => global.newspackUI.notices.closeNotice.mock.calls.length > 0 );

		expect( global.newspackUI.notices.closeNotice ).toHaveBeenCalledWith( errorNotice );
	} );

	it( "leaves another action's error alone when a save succeeds", async () => {
		const copyError = document.createElement( 'div' );
		copyError.classList.add( 'active' );
		global.newspackUI.notices.createNotice.mockImplementation( ( message, type ) =>
			'error' === type ? copyError : document.createElement( 'div' )
		);
		global.newspackUI.notices.closeNotice = jest.fn();
		global.fetch.mockResolvedValueOnce( { ok: true, json: () => Promise.resolve( { name: 'Newsroom' } ) } );
		const { form, button } = renderRenameModal( '<button class="newspack-my-account__group_subscription__invite-link__copy">Copy</button>' );

		document.querySelector( '.newspack-my-account__group_subscription__invite-link__copy' ).click();
		await waitFor( () => global.newspackUI.notices.createNotice.mock.calls.some( ( [ , type ] ) => 'error' === type ) );
		expect( global.newspackUI.notices.createNotice ).toHaveBeenCalledWith( expect.stringContaining( 'https://example.test/join/abc' ), 'error' );
		form.requestSubmit( button );
		await waitFor( () => ! button.hasAttribute( 'aria-busy' ) );

		expect( global.newspackUI.notices.createNotice ).toHaveBeenCalledWith( 'Name updated.', 'success' );
		expect( global.newspackUI.notices.closeNotice ).not.toHaveBeenCalled();
	} );
} );

describe( 'invite by email', () => {
	const renderInvite = ( disabled = false ) => {
		renderRenameModal( `
			<button type="button" class="newspack-my-account__subscription--invite"${ disabled ? ' aria-disabled="true"' : '' }>Invite by email</button>
			<dialog id="newspack-my-account__group_subscription--invite" class="newspack-ui__modal-container">
				<div class="newspack-ui__modal">
					<button class="newspack-ui__modal__close">Close</button>
					<div class="newspack-my-account__group_subscription__invite__error hidden"><p></p></div>
					<form class="newspack-my-account__group_subscription__invite__input" method="post" action="https://example.test/wp-admin/admin-post.php" data-error-text="Could not process.">
						<textarea name="newspack-group-subscription-invite-email" required></textarea>
						<input type="file" class="newspack-my-account__group_subscription__invite__file" hidden>
						<button type="button" class="newspack-ui__link newspack-my-account__group_subscription__invite__upload">Upload email addresses</button>
						<span class="newspack-my-account__group_subscription__invite__csv-help">Use a spreadsheet saved as a CSV file.</span>
						<div class="newspack-my-account__group_subscription__invite__file-row hidden">
							<span class="newspack-my-account__group_subscription__invite__filename"></span>
							<button type="button" class="newspack-my-account__group_subscription__invite__remove-file">Remove file</button>
						</div>
						<span class="newspack-my-account__group_subscription__invite__file-status" aria-live="polite" data-template="%s attached."></span>
						<button type="submit" data-single-label="Send invitation" data-review-label="Review invitations"><span>Send invitation</span></button>
					</form>
					<div class="newspack-my-account__group_subscription__invite__review hidden" tabindex="-1">
						<ul class="newspack-my-account__group_subscription__invite__summary"></ul>
						<button type="button" class="newspack-my-account__group_subscription__invite__send"><span>Send invitations</span></button>
						<button type="button" class="newspack-my-account__group_subscription__invite__back">Back</button>
						<a href="https://example.test/group/12/?activeTab=invites" class="newspack-my-account__group_subscription__invite__done hidden">Done</a>
					</div>
				</div>
			</dialog>
		` );
		const form = document.querySelector( '.newspack-my-account__group_subscription__invite__input' );
		const submitted = [];
		// Registered after the script's own handler, so it sees whether that handler kept the
		// form from posting, then stops jsdom from attempting the navigation.
		form.addEventListener( 'submit', event => {
			submitted.push( ! event.defaultPrevented );
			event.preventDefault();
		} );
		return {
			button: document.querySelector( '.newspack-my-account__subscription--invite' ),
			modal: document.getElementById( 'newspack-my-account__group_subscription--invite' ),
			form,
			textarea: form.querySelector( 'textarea' ),
			submit: form.querySelector( 'button[type="submit"]' ),
			review: document.querySelector( '.newspack-my-account__group_subscription__invite__review' ),
			fileInput: form.querySelector( 'input[type="file"]' ),
			submitted,
		};
	};
	const type = ( textarea, value ) => {
		textarea.value = value;
		textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	};

	it( 'opens the invite dialog', () => {
		const { button, modal } = renderInvite();
		button.click();
		expect( modal.getAttribute( 'data-state' ) ).toBe( 'open' );
	} );

	it( 'stays closed while the group has no free seat', () => {
		const { button, modal } = renderInvite( true );
		button.click();
		expect( modal.getAttribute( 'data-state' ) ).not.toBe( 'open' );
	} );

	it( 'posts the form for one address', () => {
		const { form, textarea, submit, submitted } = renderInvite();
		type( textarea, '  maya.chen@yourgroovydomain.com\n' );

		expect( submit.textContent ).toBe( 'Send invitation' );
		form.requestSubmit( submit );

		expect( submitted ).toEqual( [ true ] );
		expect( global.fetch ).not.toHaveBeenCalled();
	} );

	it( 'posts one address without the separators around it', () => {
		const { form, textarea, submit, submitted } = renderInvite();
		type( textarea, 'maya.chen@yourgroovydomain.com,' );

		form.requestSubmit( submit );

		expect( submitted ).toEqual( [ true ] );
		expect( new FormData( form ).get( 'newspack-group-subscription-invite-email' ) ).toBe( 'maya.chen@yourgroovydomain.com' );
	} );

	it( 'reviews an attached CSV file before sending it', async () => {
		global.fetch.mockResolvedValueOnce( {
			ok: true,
			json: () => Promise.resolve( { summary: [ '2 new addresses to invite.' ], to_invite: [ 'a', 'b' ] } ),
		} );
		const { form, submit, review, fileInput, submitted } = renderInvite();
		const csv = 'email\nmaya.chen@yourgroovydomain.com\nsam.ortiz@yourgroovydomain.com\n';
		Object.defineProperty( fileInput, 'files', { value: [ { name: 'team.csv', text: () => Promise.resolve( csv ) } ], configurable: true } );
		fileInput.dispatchEvent( new Event( 'change' ) );

		expect( submit.textContent ).toBe( 'Review invitations' );
		expect( document.querySelector( '.newspack-my-account__group_subscription__invite__upload' ).classList.contains( 'hidden' ) ).toBe( true );
		expect( document.querySelector( '.newspack-my-account__group_subscription__invite__file-status' ).textContent ).toBe( 'team.csv attached.' );
		form.requestSubmit( submit );
		await waitFor( () => ! review.classList.contains( 'hidden' ) );

		expect( submitted ).toEqual( [ false ] );
		expect( JSON.parse( global.fetch.mock.calls[ 0 ][ 1 ].body ) ).toEqual( { subscription_id: 12, emails: '', csv } );
	} );

	it( 'starts again from the list when reopened without sending', async () => {
		global.fetch.mockResolvedValueOnce( {
			ok: true,
			json: () => Promise.resolve( { summary: [ '2 new addresses to invite.' ], to_invite: [ 'a', 'b' ] } ),
		} );
		const { button, modal, form, textarea, submit, review } = renderInvite();
		button.click();
		type( textarea, 'maya.chen@yourgroovydomain.com sam.ortiz@yourgroovydomain.com' );
		form.requestSubmit( submit );
		await waitFor( () => ! review.classList.contains( 'hidden' ) );

		modal.setAttribute( 'data-state', 'closed' );
		button.click();

		expect( form.classList.contains( 'hidden' ) ).toBe( false );
		expect( review.classList.contains( 'hidden' ) ).toBe( true );
		expect( review.querySelector( 'ul' ).children ).toHaveLength( 0 );
	} );

	it( 'keeps an address the browser rejects in the modal', () => {
		const { form, textarea, submit, submitted } = renderInvite();
		type( textarea, 'maya.chen' );

		form.requestSubmit( submit );

		expect( submitted ).toEqual( [ false ] );
		expect( textarea.validationMessage ).not.toBe( '' );
		expect( global.fetch ).not.toHaveBeenCalled();
	} );

	it( 'reviews several addresses before sending them', async () => {
		global.fetch.mockResolvedValueOnce( {
			ok: true,
			json: () => Promise.resolve( { summary: [ '3 new addresses to invite.' ], to_invite: [ 'a', 'b', 'c' ] } ),
		} );
		const { form, textarea, submit, review, submitted } = renderInvite();
		const emails = 'maya.chen@yourgroovydomain.com, sam.ortiz@yourgroovydomain.com\npriya.nair@yourgroovydomain.com';
		type( textarea, emails );

		expect( submit.textContent ).toBe( 'Review invitations' );
		form.requestSubmit( submit );
		await waitFor( () => ! review.classList.contains( 'hidden' ) );

		expect( submitted ).toEqual( [ false ] );
		expect( global.fetch.mock.calls[ 0 ][ 0 ] ).toBe( 'https://example.test/wp-json/newspack/v1/group/invite-bulk' );
		expect( JSON.parse( global.fetch.mock.calls[ 0 ][ 1 ].body ) ).toEqual( { subscription_id: 12, emails, csv: '' } );
		expect( review.textContent ).toContain( '3 new addresses to invite.' );
		expect( form.classList.contains( 'hidden' ) ).toBe( true );
	} );

	it( 'goes back to one invite when the list shrinks to one address', () => {
		const { textarea, submit } = renderInvite();
		type( textarea, 'maya.chen@yourgroovydomain.com sam.ortiz@yourgroovydomain.com' );
		type( textarea, 'maya.chen@yourgroovydomain.com' );

		expect( submit.textContent ).toBe( 'Send invitation' );
	} );
} );
