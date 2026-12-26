/**
 * Internal dependencies
 */
import { addHiddenV3Field } from './utils';

describe( 'addHiddenV3Field', () => {
	beforeEach( () => {
		jest.useFakeTimers();
		global.newspack_recaptcha_data = { site_key: 'test-site-key', version: 'v3', api_url: '', error: '' };
		global.grecaptcha = { execute: jest.fn( () => Promise.resolve( 'test-token' ) ) };
		// Neither Newspack theme loads jQuery on the front end.
		delete global.jQuery;
	} );

	afterEach( () => {
		jest.clearAllTimers();
		jest.useRealTimers();
		delete global.grecaptcha;
		delete global.newspack_recaptcha_data;
	} );

	it( 'sets up the token field without throwing on a page without jQuery', async () => {
		const form = document.createElement( 'form' );
		form.setAttribute( 'data-newspack-recaptcha', 'test_action' );

		expect( () => addHiddenV3Field( form ) ).not.toThrow();
		await Promise.resolve();

		expect( global.grecaptcha.execute ).toHaveBeenCalledWith( 'test-site-key', { action: 'test_action' } );
		expect( form.querySelector( 'input[name="g-recaptcha-response"]' ).value ).toBe( 'test-token' );
	} );
} );
