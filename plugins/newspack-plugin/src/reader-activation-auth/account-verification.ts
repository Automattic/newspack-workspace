import { getModalContainer, openAuthModal } from './auth-modal';
import { sendVerificationOTP } from './inline-verification';

type VerificationRas = NewspackReaderActivation & {
	setOTPTimer: () => void;
	getOTPTimeRemaining: () => number;
};

/**
 * Open the modal on its verification step for a signed-in reader who asked for
 * My Account and has not verified their email, then take them to the page they
 * asked for.
 *
 * A reader who is already verified goes straight on. If the code can't be sent,
 * they go to the account page, which keeps its own verification prompt.
 *
 * @param {Object} readerActivation The reader activation library.
 *
 * @return {void}
 */
export function openAccountVerification( readerActivation: VerificationRas ) {
	const returnUrl = newspack_ras_config.account_return_url;
	const nonce = newspack_ras_config.account_verification_nonce;

	if ( ! newspack_ras_config.is_logged_in ) {
		openAuthModal( { closeOnSuccess: true, onSuccess: () => returnUrl && window.location.assign( returnUrl ) } );
		return;
	}
	if ( ! returnUrl ) {
		return;
	}

	// Any query string keeps the account page, so the reader is not sent back here.
	const showVerifyPrompt = () => {
		const url = new URL( returnUrl );
		url.searchParams.set( 'verify', 'manual' );
		window.location.replace( url.toString() );
	};

	if ( ! nonce ) {
		showVerifyPrompt();
		return;
	}

	const openVerification = () => {
		let finished = false;
		const goToReturnUrl = () => {
			if ( finished ) {
				return;
			}
			finished = true;
			window.location.assign( returnUrl );
		};
		const labels = newspack_reader_activation_labels;
		openAuthModal( {
			skipAuthenticatedCheck: true,
			verifyingAccount: true,
			skipNewslettersSignup: true,
			backButtonClosesModal: true,
			initialState: 'otp',
			closeOnSuccess: true,
			skipSuccess: false,
			labels: { ...labels, signin: { ...labels.signin, ...labels.verify_modal } },
			onSuccess: goToReturnUrl,
			onClose: () => {
				const step = getModalContainer()?.querySelector< HTMLInputElement >( 'input[name="action"]' );
				if ( 'success' === step?.value ) {
					goToReturnUrl();
				}
			},
		} );
	};

	// A code sent a moment ago is still good, and sending another is rate limited.
	if ( readerActivation.getOTPTimeRemaining() > 0 ) {
		openVerification();
		return;
	}

	sendVerificationOTP( { url: newspack_ras_config.verification_url, nonce, redirectUrl: returnUrl } )
		.then( () => {
			readerActivation.setOTPTimer();
			openVerification();
		} )
		.catch( showVerifyPrompt );
}
