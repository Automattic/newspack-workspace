/* globals newspack_recaptcha_checkout_data */

import { getToken, needsToken, withToken } from './token';

/**
 * Adds a reCAPTCHA token to a Store API place-order request: the Checkout block's, or
 * an express button's under v3. A middleware is the one point that can wait for a
 * token just before the request, and its fresh token per attempt lets a reader retry
 * after a declined card.
 */
window.wp.apiFetch.use( async ( options, next ) => {
	const { site_key: siteKey, version } = newspack_recaptcha_checkout_data;
	if ( ! needsToken( options, version ) ) {
		return next( options );
	}
	const token = await getToken( siteKey, version );
	return next( token ? withToken( options, token ) : options );
} );
