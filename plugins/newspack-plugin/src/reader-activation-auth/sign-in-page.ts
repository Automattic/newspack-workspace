import { sendVerificationOTP } from './inline-verification';

import type { AuthContainerElement } from './types';

/**
 * Parse a URL, or null when it does not parse.
 *
 * @param url  The URL.
 * @param base The base to resolve a relative URL against.
 */
function parseUrl( url: string, base?: string ): URL | null {
	try {
		return new URL( url, base );
	} catch {
		return null;
	}
}

/**
 * Whether sign-in links go to the sign-in page rather than the modal.
 */
export function isPageMode(): boolean {
	return 'page' === window.newspack_ras_config?.sign_in_display;
}

/**
 * The sign-in page's URL, returning the reader to a page on this site once they sign in.
 *
 * @param returnUrl The page to return the reader to.
 */
export function getSignInPageUrl( returnUrl: string ): string {
	const accountUrl = window.newspack_ras_config?.account_url ?? '';
	const signInPage = parseUrl( accountUrl );
	const target = parseUrl( returnUrl, window.location.href );
	if ( ! signInPage || ! target ) {
		return accountUrl;
	}
	if ( ! [ 'http:', 'https:' ].includes( target.protocol ) || target.origin !== signInPage.origin || target.pathname === signInPage.pathname ) {
		return accountUrl;
	}
	target.hash = '';
	signInPage.searchParams.set( 'redirect', target.toString() );
	return signInPage.toString();
}

/**
 * Send the reader to the sign-in page.
 *
 * @param returnUrl The page to return the reader to. Defaults to the current page.
 */
export function goToSignInPage( returnUrl?: string ): void {
	window.location.assign( getSignInPageUrl( returnUrl ?? window.location.href ) );
}

/**
 * Whether an account link's href is the sign-in page's, rendered while sign-in
 * used the page and served from a cache after it moved back to the modal.
 *
 * @param href The link's href.
 */
export function isStaleSignInHref( href: string ): boolean {
	const account = parseUrl( window.newspack_ras_config?.account_url ?? '' );
	const link = parseUrl( href );
	if ( ! account || ! link || link.origin !== account.origin || link.pathname !== account.pathname ) {
		return false;
	}
	return link.searchParams.has( 'redirect' );
}

/**
 * Ask a signed-in reader who must verify their email for the code on the
 * sign-in page's own form, then take them where they were headed.
 *
 * If the code can't be sent they go to the account page, which keeps its own
 * verification prompt.
 *
 * @param readerActivation                     The reader activation library.
 * @param readerActivation.setOTPTimer         Starts the resend countdown.
 * @param readerActivation.getOTPTimeRemaining Seconds left before another code can be sent.
 */
export function startPageVerification( readerActivation: { setOTPTimer: () => void; getOTPTimeRemaining: () => number } ): void {
	const container = document.querySelector< AuthContainerElement >( '.newspack-sign-in-page .newspack-reader-auth' );
	const config = window.newspack_ras_config;
	if ( ! container || ! config ) {
		return;
	}
	container.hidden = true;
	const returnUrl = config.sign_in_return_url as string;
	const labels = newspack_reader_activation_labels;
	const verifyLabels = { ...labels.signin, ...labels.verify_modal };

	// Set before the code is sent: the form otherwise ends the flow for a reader who is already signed in.
	container.config = {
		...container.config,
		verifyingAccount: true,
		skipNewslettersSignup: true,
		labels: { ...labels, signin: verifyLabels },
	};
	container.authCallback = () => window.location.assign( returnUrl );

	const heading = container.querySelector( 'h2[data-action]' );
	if ( heading && labels.verify_modal ) {
		heading.textContent = labels.verify_modal.title;
		heading.setAttribute( 'data-action', 'signin otp' );
	}
	container.formActionCallback = () => {
		container.querySelectorAll< HTMLElement >( '[data-back-target]' ).forEach( control => {
			control.hidden = true;
		} );
	};

	const showVerifyPrompt = () => {
		const url = new URL( config.account_url as string );
		url.searchParams.set( 'verify', 'manual' );
		window.location.assign( url.toString() );
	};
	const showCodeStep = () => {
		container.hidden = false;
		container.setFormAction( 'otp', true );
	};

	if ( readerActivation.getOTPTimeRemaining() > 0 ) {
		showCodeStep();
		return;
	}
	sendVerificationOTP( { url: config.verification_url as string, nonce: config.account_verification_nonce as string, redirectUrl: returnUrl } )
		.then( () => {
			readerActivation.setOTPTimer();
			showCodeStep();
		} )
		.catch( showVerifyPrompt );
}
