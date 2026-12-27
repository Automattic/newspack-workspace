/**
 * Internal dependencies
 */
import { getModalContainer, openNewslettersSignupModal, refreshNewslettersSignupModal } from './newsletters-modal';
import { EVENTS, on } from '../reader-activation/events';

import { domReady } from '../utils';

import './newsletters-form';

// The page can learn of a new session on its own, such as a sign-in in the checkout frame.
// A flow that signs the reader in here has already asked for a refresh.
on( EVENTS.session, () => {
	if ( undefined === getModalContainer()?.outdated ) {
		refreshNewslettersSignupModal();
	}
} );

window.newspackRAS = window.newspackRAS || [];
window.newspackRAS.push( readerActivation => {
	domReady( function () {
		/** Expose the openNewslettersSignupModal function to the RAS scope */
		readerActivation._openNewslettersSignupModal = openNewslettersSignupModal;
		readerActivation.refreshNewslettersSignupModal = refreshNewslettersSignupModal;
	} );
} );
