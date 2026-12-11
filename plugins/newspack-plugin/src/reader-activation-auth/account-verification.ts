import { openAuthModal } from './auth-modal';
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
	if ( ! nonce ) {
		window.location.replace( returnUrl );
		return;
	}

	const openVerification = () => {
		let finished = false;
		const labels = newspack_reader_activation_labels as NewspackAuthModalLabels & { verify_modal?: Record< string, string > };
		openAuthModal( {
			skipAuthenticatedCheck: true,
			skipNewslettersSignup: true,
			backButtonClosesModal: true,
			initialState: 'otp',
			closeOnSuccess: true,
			skipSuccess: false,
			labels: { ...labels, signin: { ...labels.signin, ...labels.verify_modal } },
			onSuccess: () => {
				if ( finished ) {
					return;
				}
				finished = true;
				window.location.assign( returnUrl );
			},
		} );
	};

	// Any query string keeps the account page, so the reader is not sent back here.
	const showVerifyPrompt = () => {
		const url = new URL( returnUrl );
		url.searchParams.set( 'verify', 'manual' );
		window.location.replace( url.toString() );
	};

	// A code sent a moment ago is still good, and sending another is rate limited.
	if ( readerActivation.getOTPTimeRemaining() > 0 ) {
		openVerification();
		return;
	}

	sendVerificationOTP( { url: newspack_ras_config.verification_url, nonce, redirectUrl: returnUrl } ).then( () => {
		readerActivation.setOTPTimer();
		openVerification();
	}, showVerifyPrompt );
}
