/**
 * The site's account links open the sign-in modal, which sends someone who is
 * already signed in straight on. Administrators and editors are signed in without
 * being readers, so the reader library alone doesn't know about them.
 */

import { openAuthModal } from './auth-modal';

/**
 * Render a closed sign-in modal for a visitor in the given state.
 *
 * @param {Object}  state            State.
 * @param {boolean} state.isReader   Whether the reader library knows a signed-in reader.
 * @param {boolean} state.isLoggedIn Whether the page was served to a signed-in user.
 * @return {HTMLElement} The modal.
 */
function renderModal( { isReader, isLoggedIn } ) {
	document.body.innerHTML = `
		<div class="newspack-reader-auth-modal" data-state="closed">
			<h2></h2>
			<div class="newspack-reader-auth"><form></form></div>
		</div>
	`;
	window.newspack_ras_config = { is_logged_in: isLoggedIn };
	window.newspack_reader_activation_labels = {};
	window.newspackReaderActivation = { getReader: () => ( { authenticated: isReader } ), hasAuthLink: () => false };
	return document.querySelector( '.newspack-reader-auth-modal' );
}

describe( 'openAuthModal()', () => {
	it.each( [
		[ 'a signed-in reader', { isReader: true, isLoggedIn: true } ],
		[ 'a reader who signed in after the page loaded', { isReader: true, isLoggedIn: false } ],
		[ 'a signed-in user who is not a reader', { isReader: false, isLoggedIn: true } ],
	] )( 'sends %s on without opening the modal', ( _, state ) => {
		const modal = renderModal( state );
		const onSuccess = jest.fn();
		openAuthModal( { onSuccess } );
		expect( onSuccess ).toHaveBeenCalledTimes( 1 );
		expect( modal.dataset.state ).toBe( 'closed' );
	} );

	it( 'opens the modal for a signed-out visitor', () => {
		const modal = renderModal( { isReader: false, isLoggedIn: false } );
		const onSuccess = jest.fn();
		openAuthModal( { onSuccess } );
		expect( onSuccess ).not.toHaveBeenCalled();
		expect( modal.dataset.state ).toBe( 'open' );
	} );

	it( 'opens the modal for a signed-in user when the opener skips the check', () => {
		const modal = renderModal( { isReader: false, isLoggedIn: true } );
		openAuthModal( { skipAuthenticatedCheck: true } );
		expect( modal.dataset.state ).toBe( 'open' );
	} );
} );
