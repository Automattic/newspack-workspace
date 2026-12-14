/**
 * Report every observed form as visible straight away.
 */
const stubIntersectionObserver = () => {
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
};

/**
 * A stand-in for Google's API once it has fully loaded.
 */
const createGrecaptchaStub = () => ( { ready: callback => callback(), render: jest.fn( () => 7 ), reset: jest.fn(), execute: jest.fn() } );

/**
 * The v2 client renders a widget for each protected form once the form scrolls into view.
 */
describe( 'reCAPTCHA v2 client', () => {
	beforeEach( () => {
		jest.useFakeTimers();
		delete window.newspack_grecaptcha;
		global.newspack_recaptcha_data = { site_key: 'test-site-key', version: 'v2_invisible', api_url: '', error: 'Test error' };
		global.grecaptcha = createGrecaptchaStub();
		// Neither Newspack theme loads jQuery on the front end.
		delete global.jQuery;
		stubIntersectionObserver();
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

/**
 * A consent tool can hold back Google's API script and release it after the client has started.
 * The client must wait for the API instead of throwing, then protect the forms once it loads.
 */
describe( 'reCAPTCHA client before the Google API script has loaded', () => {
	let readyState;

	beforeEach( () => {
		jest.useFakeTimers();
		// The page has finished parsing, so domReady() runs its callback at once, as it does for this footer script.
		readyState = jest.spyOn( document, 'readyState', 'get' ).mockReturnValue( 'interactive' );
		delete window.newspack_grecaptcha;
		delete window.___grecaptcha_cfg;
		delete global.grecaptcha;
		global.newspack_recaptcha_data = { site_key: 'test-site-key', version: 'v2_invisible', api_url: '', error: 'Test error' };
		delete global.jQuery;
		stubIntersectionObserver();
	} );

	afterEach( () => {
		jest.clearAllTimers();
		jest.useRealTimers();
		readyState.mockRestore();
		document.body.replaceChildren();
		delete window.newspack_grecaptcha;
		delete window.___grecaptcha_cfg;
		delete global.grecaptcha;
		delete global.newspack_recaptcha_data;
	} );

	/**
	 * Simulate Google's API finishing loading.
	 */
	const loadGoogleApi = () => {
		global.grecaptcha = createGrecaptchaStub();
		window.___grecaptcha_cfg.fns.forEach( callback => callback() );
	};

	it( 'starts without throwing and protects the page forms once the API loads', () => {
		const form = document.createElement( 'form' );
		form.setAttribute( 'data-newspack-recaptcha', 'submit' );
		document.body.append( form );

		expect( () =>
			jest.isolateModules( () => {
				require( './index' );
			} )
		).not.toThrow();
		expect( window.___grecaptcha_cfg.fns ).toHaveLength( 1 );

		loadGoogleApi();
		jest.advanceTimersByTime( 250 );

		expect( global.grecaptcha.render ).toHaveBeenCalledTimes( 1 );
		expect( form.getAttribute( 'data-recaptcha-widget-id' ) ).toBe( '7' );
	} );

	it( 'waits for the API when another script renders a form first', () => {
		jest.isolateModules( () => {
			require( './index' );
		} );
		// Without data-newspack-recaptcha the startup pass skips this form, so only
		// render()'s own wait can protect it.
		const form = document.createElement( 'form' );
		document.body.append( form );

		expect( () => window.newspack_grecaptcha.render( [ form ] ) ).not.toThrow();
		// The form is on screen before the API arrives: render() must still be waiting.
		expect( () => jest.advanceTimersByTime( 250 ) ).not.toThrow();

		loadGoogleApi();
		jest.advanceTimersByTime( 250 );

		expect( global.grecaptcha.render ).toHaveBeenCalledTimes( 1 );
		expect( form.getAttribute( 'data-recaptcha-widget-id' ) ).toBe( '7' );
	} );
} );
