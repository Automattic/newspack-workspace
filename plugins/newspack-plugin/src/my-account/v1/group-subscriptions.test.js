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
					<form class="newspack-my-account__group_subscription__invite__input" method="post" action="https://example.test/wp-admin/admin-post.php" data-error-text="Couldn't send." data-unfinished-text="Unfinished.">
						<textarea name="newspack-group-subscription-invite-email" required></textarea>
						<span class="newspack-my-account__group_subscription__invite__error hidden" role="alert">
							<span class="newspack-my-account__group_subscription__invite__error-text"></span>
						</span>
						<input type="file" class="newspack-my-account__group_subscription__invite__file" hidden>
						<button type="button" class="newspack-ui__link newspack-my-account__group_subscription__invite__upload">Upload email addresses</button>
						<span class="newspack-my-account__group_subscription__invite__csv-help">Use a spreadsheet saved as a CSV file.</span>
						<div class="newspack-my-account__group_subscription__invite__file-row hidden">
							<span class="newspack-my-account__group_subscription__invite__filename"></span>
							<button type="button" class="newspack-my-account__group_subscription__invite__remove-file">Remove file</button>
						</div>
						<span class="newspack-my-account__group_subscription__invite__file-status" aria-live="polite" data-template="%s attached."></span>
						<button type="submit" data-single-label="Send invitation" data-several-label="Send invitations"><span>Send invitation</span></button>
					</form>
					<div class="newspack-my-account__group_subscription__invite__result hidden" tabindex="-1">
						<div class="newspack-my-account__group_subscription__invite__outcome"><p></p></div>
						<a href="https://example.test/group/12/?activeTab=invites" class="newspack-my-account__group_subscription__invite__done">Done</a>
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
			error: form.querySelector( '.newspack-my-account__group_subscription__invite__error' ),
			result: document.querySelector( '.newspack-my-account__group_subscription__invite__result' ),
			fileInput: form.querySelector( 'input[type="file"]' ),
			submitted,
		};
	};
	const type = ( textarea, value ) => {
		textarea.value = value;
		textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	};
	const sentResponse = ( body = {} ) => ( {
		ok: true,
		json: () =>
			Promise.resolve( {
				to_invite: [ 'a', 'b', 'c' ],
				not_sent: [],
				failed: [],
				outcome: '3 people invited.',
				notice: 'Zk3p9QwX7LmN2aVb8cDe',
				...body,
			} ),
	} );
	const shownOutcome = result => result.querySelector( '.newspack-my-account__group_subscription__invite__outcome' );
	// jsdom can't navigate, so the page's location is swapped for a plain object to read back.
	let realLocation;
	const stubLocation = () => {
		realLocation = window.location;
		delete window.location;
		window.location = { href: realLocation.href };
	};
	afterEach( () => {
		if ( realLocation ) {
			window.location = realLocation;
			realLocation = undefined;
		}
	} );
	const reloadedWith = () => {
		const url = new URL( window.location.href );
		return {
			activeTab: url.searchParams.get( 'activeTab' ),
			notice: url.searchParams.get( 'newspack_notice' ),
			message: url.searchParams.get( 'message' ),
		};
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

	it( 'keeps an address the browser rejects in the modal', () => {
		const { form, textarea, submit, submitted } = renderInvite();
		type( textarea, 'maya.chen' );

		form.requestSubmit( submit );

		expect( submitted ).toEqual( [ false ] );
		expect( textarea.validationMessage ).not.toBe( '' );
		expect( global.fetch ).not.toHaveBeenCalled();
	} );

	it( 'sends several addresses straight away and reloads the Invitations tab with a snackbar', async () => {
		global.fetch.mockResolvedValueOnce( sentResponse() );
		stubLocation();
		const { form, textarea, submit, result, submitted } = renderInvite();
		const emails = 'maya.chen@yourgroovydomain.com, sam.ortiz@yourgroovydomain.com\npriya.nair@yourgroovydomain.com';
		type( textarea, emails );

		expect( submit.textContent ).toBe( 'Send invitations' );
		form.requestSubmit( submit );
		await waitFor( () => window.location.href.includes( 'newspack_notice' ) );

		expect( submitted ).toEqual( [ false ] );
		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		expect( global.fetch.mock.calls[ 0 ][ 0 ] ).toBe( 'https://example.test/wp-json/newspack/v1/group/invite-bulk' );
		expect( JSON.parse( global.fetch.mock.calls[ 0 ][ 1 ].body ) ).toEqual( { subscription_id: 12, emails, csv: '', confirm: true } );
		expect( reloadedWith() ).toEqual( { activeTab: 'invites', notice: 'Zk3p9QwX7LmN2aVb8cDe', message: null } );
		expect( result.classList.contains( 'hidden' ) ).toBe( true );
		expect( submit.getAttribute( 'aria-busy' ) ).toBe( 'true' );
		expect( global.newspackUI.notices.createNotice ).not.toHaveBeenCalled();
	} );

	it( 'treats addresses that were already invited or in the group as a clean send', async () => {
		global.fetch.mockResolvedValueOnce(
			sentResponse( {
				to_invite: [ 'a' ],
				invalid: [],
				not_eligible: [],
				outcome: "1 person invited. 1 address already had an invitation, so it wasn't sent again.",
			} )
		);
		stubLocation();
		const { form, textarea, submit, result } = renderInvite();
		type( textarea, 'a@example.test b@example.test' );

		form.requestSubmit( submit );
		await waitFor( () => window.location.href.includes( 'newspack_notice' ) );

		expect( reloadedWith().notice ).toBe( 'Zk3p9QwX7LmN2aVb8cDe' );
		expect( window.location.href ).not.toContain( 'invited' );
		expect( result.classList.contains( 'hidden' ) ).toBe( true );
	} );

	it( 'sends an attached CSV file', async () => {
		global.fetch.mockResolvedValueOnce( sentResponse( { to_invite: [ 'a', 'b' ], outcome: '2 people invited.' } ) );
		stubLocation();
		const { form, submit, fileInput, submitted } = renderInvite();
		const csv = 'email\nmaya.chen@yourgroovydomain.com\nsam.ortiz@yourgroovydomain.com\n';
		Object.defineProperty( fileInput, 'files', { value: [ { name: 'team.csv', text: () => Promise.resolve( csv ) } ], configurable: true } );
		fileInput.dispatchEvent( new Event( 'change' ) );

		expect( submit.textContent ).toBe( 'Send invitations' );
		expect( document.querySelector( '.newspack-my-account__group_subscription__invite__upload' ).classList.contains( 'hidden' ) ).toBe( true );
		expect( document.querySelector( '.newspack-my-account__group_subscription__invite__file-status' ).textContent ).toBe( 'team.csv attached.' );
		form.requestSubmit( submit );
		await waitFor( () => window.location.href.includes( 'newspack_notice' ) );

		expect( submitted ).toEqual( [ false ] );
		expect( JSON.parse( global.fetch.mock.calls[ 0 ][ 1 ].body ) ).toEqual( { subscription_id: 12, emails: '', csv, confirm: true } );
		expect( window.location.href ).not.toContain( 'invited' );
		expect( reloadedWith().notice ).toBe( 'Zk3p9QwX7LmN2aVb8cDe' );
	} );

	it( 'shows the seat shortfall under the field and stays on the form', async () => {
		global.fetch.mockResolvedValueOnce( {
			ok: false,
			status: 409,
			json: () =>
				Promise.resolve( {
					code: 'newspack_group_subscription_bulk_invite_over_limit',
					message: "There aren't enough free seats for this list.",
					data: {
						status: 409,
						requested: 100,
						seats_available: 5,
						shortfall: 'You entered 100 new addresses, but your group has 5 free seats.',
					},
				} ),
		} );
		const { form, textarea, submit, error, result } = renderInvite();
		type( textarea, 'maya.chen@yourgroovydomain.com sam.ortiz@yourgroovydomain.com' );

		form.requestSubmit( submit );
		await waitFor( () => ! error.classList.contains( 'hidden' ) );

		expect( error.querySelector( '.newspack-my-account__group_subscription__invite__error-text' ).textContent ).toBe(
			'You entered 100 new addresses, but your group has 5 free seats.'
		);
		expect( textarea.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( result.classList.contains( 'hidden' ) ).toBe( true );
		expect( form.classList.contains( 'hidden' ) ).toBe( false );
	} );

	it( 'stays on the form with the reasons when nothing could be sent', async () => {
		global.fetch.mockResolvedValueOnce(
			sentResponse( { to_invite: [], outcome: "No invitations were sent. 2 addresses aren't valid: a@, b.com." } )
		);
		const { form, textarea, submit, error, result } = renderInvite();
		type( textarea, 'a@ b.com' );

		form.requestSubmit( submit );
		await waitFor( () => ! error.classList.contains( 'hidden' ) );

		expect( error.textContent ).toContain( "2 addresses aren't valid: a@, b.com." );
		expect( result.classList.contains( 'hidden' ) ).toBe( true );
	} );

	it( 'keeps a send with addresses to fix in the modal', async () => {
		global.fetch.mockResolvedValueOnce(
			sentResponse( { to_invite: [ 'a' ], invalid: [ 'b.com' ], outcome: "1 person invited. 1 address isn't valid: b.com." } )
		);
		const { form, textarea, submit, result } = renderInvite();
		type( textarea, 'a@example.test b.com' );

		form.requestSubmit( submit );
		await waitFor( () => ! result.classList.contains( 'hidden' ) );

		expect( shownOutcome( result ).textContent ).toBe( "1 person invited. 1 address isn't valid: b.com." );
		expect( form.classList.contains( 'hidden' ) ).toBe( true );
		expect( document.activeElement ).toBe( result );
		expect( window.location.href ).not.toContain( 'is_success' );
	} );

	it( "keeps a send with an email that didn't go out in the modal", async () => {
		global.fetch.mockResolvedValueOnce(
			sentResponse( { not_sent: [ 'c' ], outcome: "2 people invited. 1 invitation was saved, but its email didn't go out." } )
		);
		const { form, textarea, submit, result } = renderInvite();
		type( textarea, 'a@example.test b@example.test c@example.test' );

		form.requestSubmit( submit );
		await waitFor( () => ! result.classList.contains( 'hidden' ) );

		expect( shownOutcome( result ).textContent ).toBe( "2 people invited. 1 invitation was saved, but its email didn't go out." );
		expect( window.location.href ).not.toContain( 'is_success' );
	} );

	describe.each( [
		[ 'the request fails', () => Promise.reject( new Error( 'offline' ) ) ],
		[
			'the server answers with a non-JSON error',
			() => Promise.resolve( { ok: false, status: 502, json: () => Promise.reject( new SyntaxError( 'Unexpected token <' ) ) } ),
		],
	] )( 'when %s', ( label, respond ) => {
		it( 'shows the unfinished warning and reloads the Invitations tab on close', async () => {
			global.fetch.mockImplementationOnce( respond );
			const { modal, form, textarea, submit, result } = renderInvite();
			type( textarea, 'a@example.test b@example.test' );

			form.requestSubmit( submit );
			await waitFor( () => ! result.classList.contains( 'hidden' ) );

			expect( shownOutcome( result ).textContent ).toBe( 'Unfinished.' );
			expect( document.activeElement ).toBe( result );

			const { location } = window;
			delete window.location;
			window.location = { href: '' };
			try {
				modal.querySelector( '.newspack-ui__modal__close' ).click();
				expect( window.location.href ).toBe( 'https://example.test/group/12/?activeTab=invites' );
			} finally {
				window.location = location;
			}
		} );
	} );

	it( 'starts clean when reopened after an error', async () => {
		global.fetch.mockResolvedValueOnce( sentResponse( { to_invite: [], outcome: 'No invitations were sent.' } ) );
		const { button, modal, form, textarea, submit, error } = renderInvite();
		button.click();
		type( textarea, 'a@ b.com' );
		form.requestSubmit( submit );
		await waitFor( () => ! error.classList.contains( 'hidden' ) );

		modal.setAttribute( 'data-state', 'closed' );
		button.click();

		expect( error.classList.contains( 'hidden' ) ).toBe( true );
		expect( form.classList.contains( 'hidden' ) ).toBe( false );
	} );

	it( 'goes back to one invite when the list shrinks to one address', () => {
		const { textarea, submit } = renderInvite();
		type( textarea, 'maya.chen@yourgroovydomain.com sam.ortiz@yourgroovydomain.com' );
		type( textarea, 'maya.chen@yourgroovydomain.com' );

		expect( submit.textContent ).toBe( 'Send invitation' );
	} );
} );

describe( 'message after a redirect', () => {
	afterEach( () => window.history.replaceState( null, '', '/' ) );

	it( 'drops the notice from the address, keeping the tab', () => {
		window.history.replaceState( null, '', '/group/12/?activeTab=invites&newspack_notice=Zk3p9QwX7LmN2aVb8cDe' );

		renderRenameModal();

		expect( window.location.pathname ).toBe( '/group/12/' );
		expect( window.location.search ).toBe( '?activeTab=invites' );
	} );

	it( 'leaves an address without a message alone', () => {
		window.history.replaceState( null, '', '/group/12/?activeTab=members' );
		const replaceState = jest.spyOn( window.history, 'replaceState' );

		renderRenameModal();

		expect( replaceState ).not.toHaveBeenCalled();
		replaceState.mockRestore();
	} );
} );
