/**
 * The v2 client renders a widget for each protected form once the form scrolls into view.
 */
describe( 'reCAPTCHA v2 client', () => {
	beforeEach( () => {
		jest.useFakeTimers();
		delete window.newspack_grecaptcha;
		global.newspack_recaptcha_data = { site_key: 'test-site-key', version: 'v2_invisible', api_url: '', error: 'Test error' };
		global.grecaptcha = { ready: callback => callback(), render: jest.fn( () => 7 ), reset: jest.fn(), execute: jest.fn() };
		// Neither Newspack theme loads jQuery on the front end.
		delete global.jQuery;
		// Report every observed form as visible straight away.
		global.IntersectionObserver = class {
			constructor( callback ) {
				this.callback = callback;
			}
			observe( target ) {
				this.callback( [ { isIntersecting: true, target } ] );
			}
			unobserve() {}
			disconnect() {}
		};
		jest.isolateModules( () => {
			require( './index' );
		} );
	} );

	afterEach( () => {
		jest.clearAllTimers();
		jest.useRealTimers();
		document.body.replaceChildren();
		delete window.newspack_grecaptcha;
		delete global.grecaptcha;
		delete global.newspack_recaptcha_data;
	} );

	it( 'attaches the widget to a form on a page without jQuery', () => {
		const form = document.createElement( 'form' );
		document.body.append( form );

		window.newspack_grecaptcha.render( [ form ] );
		jest.advanceTimersByTime( 250 );

		expect( global.grecaptcha.render ).toHaveBeenCalledTimes( 1 );
		expect( form.getAttribute( 'data-recaptcha-widget-id' ) ).toBe( '7' );
	} );
} );
