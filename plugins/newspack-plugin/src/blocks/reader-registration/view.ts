/**
 * Internal dependencies
 */
import './style.scss';
import { domReady, setButtonLoading } from '../../utils';
import { openAuthModal } from '../../reader-activation-auth/auth-modal';
import { openVerificationModal } from '../../reader-activation-auth/verification-modal';
import { maybeConfirmRegistration } from '../../reader-activation-auth/confirmation-modal';
import { getModalContainer as getNewslettersModal, openNewslettersSignupModal } from '../../reader-activation-newsletters/newsletters-modal';
import { wireInlineVerificationBox } from '../../reader-activation-auth/inline-verification';
import { getNoticeIcon } from '../../newspack-ui/js/icons';
import { announce } from '../../newspack-ui/js/announce';

// Config localized by the Reader Registration block's front-end script.
declare const reader_registration_block_config: {
	verification_url: string;
	verification_nonce: string;
	verification_error?: string;
};

// Audience Management front-end config localized as `newspack_ras_config`.
declare const newspack_ras_config: { verify_new_reader_accounts?: string | boolean };

/**
 * Shape of the `data` member of the registration endpoint's JSON response.
 */
type RegistrationResponseData = {
	existing_user?: boolean;
	authenticated?: boolean;
	action?: string;
	email?: string;
	verified?: boolean | null;
	sso?: boolean;
	verification_nonce?: string;
	errors?: Record< string, unknown >;
	metadata?: {
		login_method?: string;
		registration_method?: string;
	};
};

/**
 * The reader-activation client members this script uses beyond the shared
 * NewspackReaderActivation contract.
 */
type ReaderActivationApi = NewspackReaderActivation & {
	getOTPHash: () => unknown;
	setOTPTimer: () => void;
	dispatchActivity: ( action: string, data: Record< string, unknown > ) => void;
};

const EMAIL_ERROR_CODES = [ 'invalid_email', 'newspack_register_reader_empty_email' ];

window.newspackRAS = window.newspackRAS || [];

window.newspackRAS.push( function ( readerActivation: ReaderActivationApi ) {
	const openAuth = ( initialState = 'otp', overrides = {} ) => {
		openAuthModal( {
			skipAuthenticatedCheck: true,
			skipNewslettersSignup: true,
			backButtonClosesModal: true,
			initialState,
			closeOnSuccess: true,
			skipSuccess: false,
			onClose: () => window.location.reload(),
			...overrides,
		} );
	};

	/**
	 * Show the post-checkout newsletters signup modal (if available) before reloading the page.
	 * Falls back to an immediate reload when the modal isn't on the page.
	 */
	const reloadAfterNewslettersSignup = () => {
		openNewslettersSignupModal( {
			onSuccess: () => window.location.reload(),
			onDismiss: () => window.location.reload(),
			closeOnSuccess: true,
			signupMethod: 'reader-registration',
			replacesAuthModal: true,
		} );
	};

	/**
	 * Open the auth modal in OTP state to finish the post-registration verification flow.
	 * Whether the reader submits the OTP form or dismisses it, the newsletters signup modal
	 * is offered (if configured) before the page reload, in place of the success step.
	 */
	const openAuthForVerification = () => {
		openAuth( 'otp', {
			onClose: null,
			// The reader is signed in already, so only the code finishes this.
			verifyingAccount: true,
			skipSuccess: !! getNewslettersModal(),
			onSuccess: reloadAfterNewslettersSignup,
			onDismiss: reloadAfterNewslettersSignup,
		} );
	};

	domReady( function () {
		// Wire up inline verification boxes (rendered by the block when the reader is logged in but unverified).
		// The global verification modal is handled by openVerificationModal() instead.
		const inlineVerificationBoxes = [ ...document.querySelectorAll< HTMLElement >( '.newspack__reader-verification' ) ].filter(
			box => ! box.querySelector( '.newspack-ui__modal-container' )
		);
		inlineVerificationBoxes.forEach( box => {
			wireInlineVerificationBox( box, {
				url: reader_registration_block_config.verification_url,
				nonce: reader_registration_block_config.verification_nonce,
				errorText: reader_registration_block_config.verification_error,
				onSent: () => {
					readerActivation.setOTPTimer();
					openAuth( 'otp' );
				},
			} );
		} );

		document.querySelectorAll( '.newspack-registration' ).forEach( container => {
			const form = container.querySelector( 'form' );

			// Form-specific logic
			if ( ! form ) {
				return;
			}

			let body = new FormData( form );
			let flowCompleted = false; // Guard to prevent re-running endLoginFlow
			let registrationPending = false; // Set while a registration request from this form or its Google button is pending
			// Present in the registration markup; assert type and non-null at the DOM boundary.
			const messageElement = container.querySelector( '.newspack-registration__response' ) as HTMLElement;
			const submitElement = form.querySelector( 'button[type="submit"]' );
			const emailInput = form.querySelector( 'input[name="npe"]' );

			const setLoading = ( isLoading: boolean ) => {
				setButtonLoading( submitElement, isLoading );
				container.classList.toggle( 'newspack-registration--in-progress', isLoading );
			};

			const emailErrorId = `${ form.id || 'newspack-registration' }-email-error`;
			const setEmailError = ( message = '' ) => {
				if ( ! emailInput ) {
					return;
				}
				form.querySelector( `#${ emailErrorId }` )?.remove();
				if ( message ) {
					const errorElement = document.createElement( 'span' );
					errorElement.id = emailErrorId;
					errorElement.className = 'newspack-ui__inline-error';
					errorElement.textContent = message;
					const errorIcon = getNoticeIcon( 'error' );
					if ( errorIcon ) {
						errorElement.prepend( errorIcon );
					}
					emailInput.after( errorElement );
					emailInput.setAttribute( 'aria-invalid', 'true' );
					emailInput.setAttribute( 'aria-describedby', emailErrorId );
					announce( message, true );
				} else {
					emailInput.removeAttribute( 'aria-invalid' );
					emailInput.removeAttribute( 'aria-describedby' );
				}
			};

			form.startLoginFlow = () => {
				messageElement.classList.add( 'newspack-registration--hidden' );
				messageElement.innerHTML = '';
				setEmailError();
				setLoading( true );
			};

			// The auth cookie arrives with a registration response's headers, before its body is read.
			// Keep the 'reader' listener from ending the flow as an existing reader's login until
			// endLoginFlow() gets the response. The Google sign-in script calls this too.
			form.markRegistrationPending = () => {
				registrationPending = true;
			};

			form.endLoginFlow = ( message: string | null = null, status = 500, data: RegistrationResponseData | null = null ) => {
				const wasRegistrationPending = registrationPending;
				registrationPending = false;

				// Prevent re-running after successful completion
				if ( flowCompleted ) {
					return;
				}

				// A reader who signed in some other way while the registration was pending is signed in,
				// whatever the response says. Finish as the 'reader' listener would have.
				if ( wasRegistrationPending && ! data?.authenticated && readerActivation.getReader().authenticated ) {
					form.endLoginFlow( null, 200, { existing_user: true } );
					return;
				}

				let messageNode;

				// For existing users, open the auth modal with the appropriate state
				if ( data?.existing_user && ! data?.authenticated && data?.action ) {
					const email = data.email || form.npe?.value;
					setLoading( false );

					// Set the reader email before opening the modal
					readerActivation.setReaderEmail( email );

					// For OTP action, check if we have a valid OTP hash cookie
					if ( data.action === 'otp' ) {
						if ( readerActivation.getOTPHash() ) {
							// Valid OTP hash exists, just open the modal
							readerActivation.setOTPTimer();
							openAuth( 'otp' );
						} else {
							// No valid OTP hash, request a fresh one using the email we already have
							const otpBody = new FormData();
							otpBody.set( 'reader-activation-auth-form', '1' );
							otpBody.set( 'npe', email );
							otpBody.set( 'action', 'link' );

							fetch( form.getAttribute( 'action' ) || window.location.pathname, {
								method: 'POST',
								headers: { Accept: 'application/json' },
								body: otpBody,
							} )
								.then( res => {
									if ( res.status === 200 ) {
										readerActivation.setOTPTimer();
										openAuth( 'otp' );
									} else {
										openAuth( 'signin' );
									}
								} )
								.catch( () => openAuth( 'signin' ) );
						}
						return;
					}

					// For password or other actions, just open the modal
					openAuth( data.action );
					return;
				}

				// Check if this is a new registration that needs email verification
				// Note: verified can be false, null, or undefined - we need verification if it's not true
				const needsVerification = ! data?.existing_user && newspack_ras_config.verify_new_reader_accounts && data?.verified !== true;

				// Hide success element first to ensure clean state
				const successElement = container.querySelector( '.newspack-registration__registration-success' );
				successElement?.classList.add( 'newspack-registration--hidden' );

				if ( message ) {
					messageNode = document.createElement( 'p' );
					messageNode.textContent = message;

					const defaultMessage = successElement?.querySelector( 'p' );
					if ( defaultMessage && data?.sso ) {
						defaultMessage.replaceWith( messageNode );
					}
				}

				const isSuccess = status === 200;
				container.classList.add( `newspack-registration--${ isSuccess ? 'success' : 'error' }` );
				if ( isSuccess ) {
					// Set flowCompleted early to prevent 'reader' event listener from interfering
					flowCompleted = true;
					if ( ! needsVerification && ! data?.existing_user ) {
						form.remove();
						successElement!.classList.remove( 'newspack-registration--hidden' );
					}
					if ( data?.email ) {
						body = new FormData( form );
						readerActivation.setReaderEmail( data.email );
						readerActivation.setAuthenticated( data?.authenticated );

						if ( needsVerification ) {
							// The newsletters modal opens next if the reader dismisses the verification.
							readerActivation.refreshNewslettersSignupModal?.();
							// Use the fresh nonce from the registration response (session changed after login).
							if ( data.verification_nonce ) {
								reader_registration_block_config.verification_nonce = data.verification_nonce;
							}
							openVerificationModal( {
								email: data.email,
								verificationNonce: reader_registration_block_config.verification_nonce,
								setOTPTimer: readerActivation.setOTPTimer,
								onSendCode: openAuthForVerification,
								onDismiss: reloadAfterNewslettersSignup,
							} );
						}
						if ( data.authenticated && ! needsVerification ) {
							const baseActivity: Record< string, unknown > = { email: data.email };
							const lists = body.getAll( 'lists[]' );
							if ( body.has( 'newspack_popup_id' ) ) {
								baseActivity.newspack_popup_id = body.get( 'newspack_popup_id' );
							}
							if ( body.has( 'gate_post_id' ) ) {
								baseActivity.gate_post_id = body.get( 'gate_post_id' );
							}
							if ( data?.sso ) {
								baseActivity.sso = true;
							}
							if ( lists?.length ) {
								readerActivation.dispatchActivity( 'newsletter_signup', {
									...baseActivity,
									newsletters_subscription_method: 'reader-registration',
									lists,
								} );
							}
							if ( data?.existing_user ) {
								readerActivation.dispatchActivity( 'reader_logged_in', {
									...baseActivity,
									login_method: data?.metadata?.login_method || 'registration-block',
								} );
							} else {
								readerActivation.dispatchActivity( 'reader_registered', {
									...baseActivity,
									registration_method: data?.metadata?.registration_method || 'registration-block',
								} );
							}
						}
					}
				} else if ( message && EMAIL_ERROR_CODES.some( code => data?.errors?.[ code ] ) ) {
					setEmailError( message );
				} else if ( messageNode ) {
					messageNode.classList.add( 'newspack-ui__inline-error' );
					messageNode.setAttribute( 'role', 'alert' );
					const errorIcon = getNoticeIcon( 'error' );
					if ( errorIcon ) {
						messageNode.prepend( errorIcon );
					}
					messageElement.appendChild( messageNode );
					messageElement.classList.remove( 'newspack-registration--hidden' );
				}
				setLoading( false );
			};

			const endWithInvalidEmail = () => {
				const message =
					( window as Window & { newspack_reader_activation_labels?: { invalid_email?: string } } ).newspack_reader_activation_labels
						?.invalid_email || 'Please enter a valid email address.';
				return form.endLoginFlow( message, 400, { errors: { invalid_email: [ message ] } } );
			};

			form.addEventListener( 'submit', ev => {
				ev.preventDefault();
				form.startLoginFlow();

				if ( ! form.npe?.value ) {
					return endWithInvalidEmail();
				}

				body = new FormData( form );
				if ( ! body.has( 'npe' ) || ! body.get( 'npe' ) ) {
					return endWithInvalidEmail();
				}

				const submitForm = () => {
					form.markRegistrationPending();
					fetch( form.getAttribute( 'action' ) || window.location.pathname, {
						method: 'POST',
						headers: { Accept: 'application/json' },
						body,
					} )
						.then( res => {
							res.json()
								.then( ( { message, data } ) => form.endLoginFlow( message, res.status, data ) )
								// A body that can't be read says nothing about the registration, so it's an error whatever the status.
								.catch( () => form.endLoginFlow( 'An error occurred.', 400 ) );
						} )
						.catch( e => {
							form.endLoginFlow( e?.message || 'An error occurred.', 400 );
						} );
				};

				// When post-registration verification is OFF, intercept new-email submissions with a
				// "You're about to create an account for X" confirmation step. Cancel reverts the
				// in-progress UI state so the reader can edit the email and try again.
				maybeConfirmRegistration( {
					email: body.get( 'npe' ) as string,
					onProceed: submitForm,
					onCancel: () => {
						flowCompleted = false;
						setLoading( false );
					},
				} );
			} );

			readerActivation.on( 'reader', ( { detail } ) => {
				if ( detail.authenticated && ! flowCompleted && ! registrationPending ) {
					form.endLoginFlow( null, 200, { existing_user: true } );
				}
			} );
		} );
	} );
} as ( ras: NewspackReaderActivation ) => void );
