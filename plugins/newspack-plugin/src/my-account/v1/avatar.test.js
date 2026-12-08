/**
 * Profile photo: with JavaScript, the Upload photo button opens the file picker and
 * choosing a photo sends the form with fetch, so the page stays put; Remove does too.
 */

import { enhanceAvatarForm } from './avatar';
import { announce } from '../../newspack-ui/js/announce';

jest.mock( '../../newspack-ui/js/announce', () => ( { announce: jest.fn() } ) );

const DEFAULT_URLS = {
	32: 'https://example.test/default-32.png',
	64: 'https://example.test/default-64.png',
	72: 'https://example.test/default-72.png',
	144: 'https://example.test/default-144.png',
};
const PHOTO_URLS = {
	32: 'https://example.test/photo.webp',
	64: 'https://example.test/photo.webp?64',
	72: 'https://example.test/photo.webp?72',
	144: 'https://example.test/photo.webp?144',
};

/**
 * Render the photo form as the server prints it, with the account menu's avatar.
 *
 * @param {Object}  options             Options.
 * @param {boolean} options.hasAvatar   Whether the reader has a photo.
 * @param {boolean} options.hasGravatar Whether the avatar shown is their Gravatar.
 * @return {Object} The form, its file input, its buttons and its Gravatar note and link.
 */
function renderForm( { hasAvatar = false, hasGravatar = false } = {} ) {
	const gravatarHidden = hasGravatar ? '' : 'hidden';
	document.body.innerHTML = `
		<img class="avatar newspack-my-account__avatar" src="${ DEFAULT_URLS[ 32 ] }" srcset="${ DEFAULT_URLS[ 64 ] } 2x" width="32" height="32" />
		<form class="newspack-my-account__avatar-form" method="post" action="" enctype="multipart/form-data"
			data-label-upload="Upload photo"
			data-label-change="Change photo"
			data-error-upload="We couldn't upload your photo. Try again."
			data-error-remove="We couldn't remove your photo. Try again."
			data-error-too-large="That photo is over 5 MB. Try a smaller one.">
			<img class="avatar newspack-my-account__avatar-preview" src="${ DEFAULT_URLS[ 72 ] }" srcset="${ DEFAULT_URLS[ 144 ] } 2x" width="72" height="72" />
			<div class="newspack-my-account__avatar-control">
			<label for="newspack_avatar">Profile photo</label>
			<span class="newspack-my-account__avatar-gravatar ${ gravatarHidden }" id="newspack_avatar_gravatar" ${ gravatarHidden }>This photo is from Gravatar.</span>
			<span id="newspack_avatar_hint">Up to 5 MB.</span>
			<input type="hidden" name="MAX_FILE_SIZE" value="5242880" />
			<input type="file" id="newspack_avatar" name="newspack_avatar" aria-describedby="${
				hasGravatar ? 'newspack_avatar_gravatar ' : ''
			}newspack_avatar_hint" />
			<input type="hidden" name="newspack_my_account_avatar_nonce" value="abc" />
			<input type="hidden" name="action" value="newspack_my_account_avatar" />
			<button type="submit" name="newspack_avatar_action" value="upload">${ hasAvatar ? 'Change photo' : 'Upload photo' }</button>
			<button type="submit" name="newspack_avatar_action" value="remove" class="${ hasAvatar ? '' : 'hidden' }" ${
				hasAvatar ? '' : 'hidden'
			}>Remove photo</button>
			<a href="https://gravatar.com/profile/avatars" class="newspack-my-account__avatar-gravatar newspack-my-account__avatar-gravatar-link ${ gravatarHidden }" target="_blank" ${ gravatarHidden }>Change on Gravatar</a>
			</div>
		</form>
	`;
	const form = document.querySelector( 'form' );
	form.requestSubmit = jest.fn();
	return {
		form,
		input: form.querySelector( 'input[type="file"]' ),
		button: form.querySelector( 'button[value="upload"]' ),
		removeButton: form.querySelector( 'button[value="remove"]' ),
		gravatarNote: form.querySelector( '#newspack_avatar_gravatar' ),
		gravatarLink: form.querySelector( '.newspack-my-account__avatar-gravatar-link' ),
	};
}

/**
 * Choose a file in the picker.
 *
 * @param {HTMLInputElement} input File input.
 * @param {number}           size  File size in bytes.
 * @return {File} The file.
 */
function chooseFile( input, size = 1 ) {
	const file = new File( [ 'x'.repeat( size ) ], 'photo.jpg', { type: 'image/jpeg' } );
	Object.defineProperty( input, 'files', { value: [ file ], configurable: true } );
	input.dispatchEvent( new Event( 'change' ) );
	return file;
}

/**
 * A fetch stand-in that answers once `respond` is called.
 *
 * @return {Object} The mock and its resolver.
 */
function deferredFetch() {
	let respond;
	global.fetch = jest.fn(
		() =>
			new Promise( resolve => {
				respond = body => resolve( { ok: body.success, json: () => Promise.resolve( body ) } );
			} )
	);
	return { respond: body => respond( body ) };
}

const flush = () => new Promise( resolve => setTimeout( resolve, 0 ) );

const getError = () => document.getElementById( 'newspack_avatar_error' );

describe( 'enhanceAvatarForm', () => {
	let createNotice;

	beforeEach( () => {
		createNotice = jest.fn();
		announce.mockClear();
		window.newspackUI = { notices: { createNotice } };
	} );

	afterEach( () => {
		delete window.newspackUI;
		delete global.fetch;
	} );

	it( 'takes the file field out of the tab order and describes the button with the hint', () => {
		const { form, input, button } = renderForm();
		enhanceAvatarForm( form );

		expect( form.classList.contains( 'is-enhanced' ) ).toBe( true );
		expect( input.tabIndex ).toBe( -1 );
		expect( button.getAttribute( 'aria-describedby' ) ).toBe( 'newspack_avatar_hint' );
	} );

	it( 'opens the file picker instead of submitting when the button is pressed', () => {
		const { form, input, button } = renderForm();
		const pick = jest.spyOn( input, 'click' );
		enhanceAvatarForm( form );

		button.click();

		expect( pick ).toHaveBeenCalledTimes( 1 );
		expect( form.requestSubmit ).not.toHaveBeenCalled();
	} );

	it( 'uploads a chosen photo with fetch, showing the form busy until the reply', async () => {
		const { form, input, button, removeButton } = renderForm();
		const { respond } = deferredFetch();
		enhanceAvatarForm( form );

		const file = chooseFile( input );

		expect( form.requestSubmit ).not.toHaveBeenCalled();
		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		const [ url, options ] = global.fetch.mock.calls[ 0 ];
		expect( url ).toBe( window.location.href );
		expect( options.method ).toBe( 'POST' );
		expect( options.headers.Accept ).toBe( 'application/json' );
		expect( options.body.get( 'newspack_avatar_action' ) ).toBe( 'upload' );
		expect( options.body.get( 'newspack_avatar' ) ).toEqual( file );
		expect( options.body.get( 'action' ) ).toBe( 'newspack_my_account_avatar' );
		expect( options.body.get( 'newspack_my_account_avatar_nonce' ) ).toBe( 'abc' );
		expect( form.getAttribute( 'aria-busy' ) ).toBe( 'true' );
		expect( button.classList.contains( 'newspack-ui__button--loading' ) ).toBe( true );
		expect( button.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		expect( removeButton.disabled ).toBe( true );

		respond( { success: true, message: 'Profile photo updated.', has_avatar: true, avatar_urls: PHOTO_URLS } );
		await flush();

		expect( form.hasAttribute( 'aria-busy' ) ).toBe( false );
		expect( button.classList.contains( 'newspack-ui__button--loading' ) ).toBe( false );
		expect( removeButton.disabled ).toBe( false );
		expect( createNotice ).toHaveBeenCalledWith( 'Profile photo updated.' );
		expect( document.querySelector( '.newspack-my-account__avatar-preview' ).getAttribute( 'src' ) ).toBe( PHOTO_URLS[ 72 ] );
		expect( document.querySelector( '.newspack-my-account__avatar-preview' ).getAttribute( 'srcset' ) ).toBe( `${ PHOTO_URLS[ 144 ] } 2x` );
		expect( document.querySelector( '.newspack-my-account__avatar' ).getAttribute( 'src' ) ).toBe( PHOTO_URLS[ 32 ] );
		expect( document.querySelector( '.newspack-my-account__avatar' ).getAttribute( 'srcset' ) ).toBe( `${ PHOTO_URLS[ 64 ] } 2x` );
		expect( button.textContent ).toBe( 'Change photo' );
		expect( removeButton.hidden ).toBe( false );
		expect( removeButton.classList.contains( 'hidden' ) ).toBe( false );
		expect( document.activeElement ).toBe( button );
	} );

	it( 'removes the photo with fetch without sending a file, then offers Upload photo with focus on it', async () => {
		const { form, button, removeButton } = renderForm( { hasAvatar: true } );
		const { respond } = deferredFetch();
		enhanceAvatarForm( form );

		removeButton.focus();
		removeButton.click();

		expect( form.requestSubmit ).not.toHaveBeenCalled();
		const [ , options ] = global.fetch.mock.calls[ 0 ];
		expect( options.body.get( 'newspack_avatar_action' ) ).toBe( 'remove' );
		expect( options.body.has( 'newspack_avatar' ) ).toBe( false );
		expect( form.getAttribute( 'aria-busy' ) ).toBe( 'true' );
		expect( removeButton.classList.contains( 'newspack-ui__button--loading' ) ).toBe( true );

		respond( { success: true, message: 'Profile photo removed.', has_avatar: false, avatar_urls: DEFAULT_URLS } );
		await flush();

		expect( createNotice ).toHaveBeenCalledWith( 'Profile photo removed.' );
		expect( button.textContent ).toBe( 'Upload photo' );
		expect( removeButton.hidden ).toBe( true );
		expect( removeButton.classList.contains( 'hidden' ) ).toBe( true );
		expect( document.querySelector( '.newspack-my-account__avatar-preview' ).getAttribute( 'src' ) ).toBe( DEFAULT_URLS[ 72 ] );
		expect( document.activeElement ).toBe( button );
	} );

	it( 'describes the button with the Gravatar note when the photo is from Gravatar', () => {
		const { form, button } = renderForm( { hasGravatar: true } );
		enhanceAvatarForm( form );

		expect( button.getAttribute( 'aria-describedby' ) ).toBe( 'newspack_avatar_gravatar newspack_avatar_hint' );
	} );

	it( 'hides the Gravatar note and link once a photo is uploaded', async () => {
		const { form, input, button, removeButton, gravatarNote, gravatarLink } = renderForm( { hasGravatar: true } );
		const { respond } = deferredFetch();
		enhanceAvatarForm( form );

		chooseFile( input );
		respond( { success: true, message: 'Profile photo updated.', has_avatar: true, has_gravatar: false, avatar_urls: PHOTO_URLS } );
		await flush();

		expect( button.textContent ).toBe( 'Change photo' );
		expect( removeButton.hidden ).toBe( false );
		expect( gravatarNote.hidden ).toBe( true );
		expect( gravatarNote.classList.contains( 'hidden' ) ).toBe( true );
		expect( gravatarLink.hidden ).toBe( true );
		expect( gravatarLink.classList.contains( 'hidden' ) ).toBe( true );
		expect( button.getAttribute( 'aria-describedby' ) ).toBe( 'newspack_avatar_hint' );
	} );

	it( 'shows the Gravatar note and link again when the removed photo leaves their Gravatar', async () => {
		const { form, button, removeButton, gravatarNote, gravatarLink } = renderForm( { hasAvatar: true } );
		const { respond } = deferredFetch();
		enhanceAvatarForm( form );

		expect( button.getAttribute( 'aria-describedby' ) ).toBe( 'newspack_avatar_hint' );

		removeButton.click();
		respond( { success: true, message: 'Profile photo removed.', has_avatar: false, has_gravatar: true, avatar_urls: DEFAULT_URLS } );
		await flush();

		expect( button.textContent ).toBe( 'Upload photo' );
		expect( removeButton.hidden ).toBe( true );
		expect( gravatarNote.hidden ).toBe( false );
		expect( gravatarNote.classList.contains( 'hidden' ) ).toBe( false );
		expect( gravatarLink.hidden ).toBe( false );
		expect( gravatarLink.classList.contains( 'hidden' ) ).toBe( false );
		expect( button.getAttribute( 'aria-describedby' ) ).toBe( 'newspack_avatar_gravatar newspack_avatar_hint' );
	} );

	it( 'keeps the Gravatar note and link hidden when the removed photo leaves no Gravatar', async () => {
		const { form, removeButton, gravatarNote, gravatarLink } = renderForm( { hasAvatar: true } );
		const { respond } = deferredFetch();
		enhanceAvatarForm( form );

		removeButton.click();
		respond( { success: true, message: 'Profile photo removed.', has_avatar: false, has_gravatar: false, avatar_urls: DEFAULT_URLS } );
		await flush();

		expect( gravatarNote.hidden ).toBe( true );
		expect( gravatarLink.hidden ).toBe( true );
	} );

	it( 'shows a refused upload as an inline error, announces it, and keeps the photo and focus', async () => {
		const { form, input, button, removeButton } = renderForm( { hasAvatar: true } );
		const { respond } = deferredFetch();
		enhanceAvatarForm( form );

		chooseFile( input );
		respond( { success: false, message: 'That file isn’t a photo we can use. Try a JPG or PNG.', has_avatar: true, avatar_urls: PHOTO_URLS } );
		await flush();

		const error = getError();
		expect( error.classList.contains( 'newspack-ui__inline-error' ) ).toBe( true );
		expect( error.parentElement.classList.contains( 'newspack-my-account__avatar-control' ) ).toBe( true );
		expect( button.getAttribute( 'aria-describedby' ) ).toBe( 'newspack_avatar_hint newspack_avatar_error' );
		expect( error.textContent ).toContain( 'That file isn’t a photo we can use.' );
		expect( announce ).toHaveBeenCalledWith( 'That file isn’t a photo we can use. Try a JPG or PNG.', true );
		expect( createNotice ).not.toHaveBeenCalled();
		expect( document.querySelector( '.newspack-my-account__avatar-preview' ).getAttribute( 'src' ) ).toBe( DEFAULT_URLS[ 72 ] );
		expect( button.textContent ).toBe( 'Change photo' );
		expect( removeButton.hidden ).toBe( false );
		expect( form.hasAttribute( 'aria-busy' ) ).toBe( false );
		expect( document.activeElement ).toBe( button );

		chooseFile( input );
		expect( getError() ).toBeNull();
		expect( button.getAttribute( 'aria-describedby' ) ).toBe( 'newspack_avatar_hint' );
	} );

	it( 'falls back to its own error when the request fails, linked to the button used', async () => {
		const { form, removeButton } = renderForm( { hasAvatar: true } );
		global.fetch = jest.fn( () => Promise.reject( new Error( 'offline' ) ) );
		enhanceAvatarForm( form );

		removeButton.click();
		await flush();

		expect( getError().textContent ).toContain( "We couldn't remove your photo. Try again." );
		expect( removeButton.getAttribute( 'aria-describedby' ) ).toBe( 'newspack_avatar_error' );
		expect( form.querySelector( 'button[value="upload"]' ).getAttribute( 'aria-describedby' ) ).toBe( 'newspack_avatar_hint' );
		expect( removeButton.hidden ).toBe( false );
		expect( removeButton.classList.contains( 'newspack-ui__button--loading' ) ).toBe( false );
		expect( document.activeElement ).toBe( removeButton );
	} );

	it( 'falls back to its own error when the reply is not JSON', async () => {
		const { form, input } = renderForm();
		global.fetch = jest.fn( () => Promise.resolve( { ok: true, json: () => Promise.reject( new SyntaxError( 'Unexpected token <' ) ) } ) );
		enhanceAvatarForm( form );

		chooseFile( input );
		await flush();

		expect( getError().textContent ).toContain( "We couldn't upload your photo. Try again." );
	} );

	it( 'refuses a photo over the size limit without uploading it', () => {
		const { form, input, button } = renderForm();
		global.fetch = jest.fn();
		enhanceAvatarForm( form );

		chooseFile( input, 5242881 );

		expect( global.fetch ).not.toHaveBeenCalled();
		expect( getError().textContent ).toContain( 'That photo is over 5 MB. Try a smaller one.' );
		expect( announce ).toHaveBeenCalledWith( 'That photo is over 5 MB. Try a smaller one.', true );
		expect( form.hasAttribute( 'aria-busy' ) ).toBe( false );
		expect( document.activeElement ).toBe( button );
	} );

	it( 'does nothing when the picker is closed without a photo', () => {
		const { form, input } = renderForm();
		global.fetch = jest.fn();
		enhanceAvatarForm( form );

		Object.defineProperty( input, 'files', { value: [] } );
		input.dispatchEvent( new Event( 'change' ) );

		expect( global.fetch ).not.toHaveBeenCalled();
		expect( form.hasAttribute( 'aria-busy' ) ).toBe( false );
	} );

	it( 'ignores Remove while an upload is in progress', () => {
		const { form, input, removeButton } = renderForm( { hasAvatar: true } );
		deferredFetch();
		enhanceAvatarForm( form );

		chooseFile( input );
		removeButton.click();

		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'ignores a photo chosen through the label while an upload is in progress', () => {
		const { form, input } = renderForm();
		deferredFetch();
		enhanceAvatarForm( form );

		chooseFile( input );
		chooseFile( input );

		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		expect( getError() ).toBeNull();
	} );

	it( 'leaves a form missing its file field or upload button as a plain form', () => {
		document.body.innerHTML = `
			<form class="newspack-my-account__avatar-form" id="no-file-field" method="post">
				<button type="submit" name="newspack_avatar_action" value="upload">Upload photo</button>
			</form>
			<form class="newspack-my-account__avatar-form" id="no-upload-button" method="post" enctype="multipart/form-data">
				<input type="file" id="newspack_avatar" name="newspack_avatar" />
			</form>
		`;
		for ( const form of document.querySelectorAll( 'form' ) ) {
			expect( () => enhanceAvatarForm( form ) ).not.toThrow();
			expect( form.classList.contains( 'is-enhanced' ) ).toBe( false );
		}
		expect( document.getElementById( 'newspack_avatar' ).tabIndex ).toBe( 0 );
	} );

	it( 'leaves the form usable when the picker opens and is closed without a photo', () => {
		document.body.innerHTML = `
			<form class="newspack-my-account__avatar-form newspack-ui__stack newspack-ui__stack--horizontal" method="post" enctype="multipart/form-data">
				<div class="newspack-my-account__avatar-control newspack-ui__stack newspack-ui__stack--vertical">
					<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--wrap newspack-ui__stack--align-baseline">
						<label for="newspack_avatar">Profile photo</label>
						<span class="newspack-ui__helper-text" id="newspack_avatar_hint">Up to 5 MB.</span>
					</div>
					<input type="file" id="newspack_avatar" name="newspack_avatar" aria-describedby="newspack_avatar_hint" />
					<div class="newspack-ui__stack newspack-ui__stack--horizontal">
						<button type="submit" name="newspack_avatar_action" value="upload" class="newspack-ui__button newspack-ui__button--outline newspack-ui__button--small">Change photo</button>
						<button type="submit" name="newspack_avatar_action" value="remove" class="newspack-ui__button newspack-ui__button--ghost newspack-ui__button--small">Remove photo</button>
					</div>
				</div>
			</form>
		`;
		jest.isolateModules( () => {
			require( './global' );
			require( './avatar' );
		} );
		const form = document.querySelector( 'form' );
		const input = form.querySelector( 'input[type="file"]' );
		jest.spyOn( input, 'click' ).mockImplementation( () => {} );

		form.querySelector( 'button[value="upload"]' ).click();

		expect( input.click ).toHaveBeenCalledTimes( 1 );
		expect( document.querySelector( '.newspack-ui--loading' ) ).toBeNull();
	} );
} );
