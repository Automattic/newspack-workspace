import { getSignInPageUrl, isPageMode, isStaleSignInHref } from './sign-in-page';

const ACCOUNT_URL = 'https://example.test/my-account/';

beforeEach( () => {
	window.newspack_ras_config = { account_url: ACCOUNT_URL };
} );

afterEach( () => {
	delete window.newspack_ras_config;
} );

describe( 'isPageMode', () => {
	it( 'is true only when the sign-in display is the page', () => {
		expect( isPageMode() ).toBe( false );
		window.newspack_ras_config.sign_in_display = 'modal';
		expect( isPageMode() ).toBe( false );
		window.newspack_ras_config.sign_in_display = 'page';
		expect( isPageMode() ).toBe( true );
	} );
} );

describe( 'getSignInPageUrl', () => {
	it( 'adds the page as the return URL, without its hash', () => {
		expect( getSignInPageUrl( 'https://example.test/story/#signin_modal' ) ).toBe(
			'https://example.test/my-account/?redirect=https%3A%2F%2Fexample.test%2Fstory%2F'
		);
	} );

	it( 'drops an off-site return URL', () => {
		expect( getSignInPageUrl( 'https://evil.test/' ) ).toBe( ACCOUNT_URL );
	} );

	it( 'drops a non-http return URL', () => {
		expect( getSignInPageUrl( 'javascript:alert(1)' ) ).toBe( ACCOUNT_URL );
	} );

	it( 'does not return a reader to the account page itself', () => {
		expect( getSignInPageUrl( ACCOUNT_URL ) ).toBe( ACCOUNT_URL );
		expect( getSignInPageUrl( `${ ACCOUNT_URL }#verify_modal` ) ).toBe( ACCOUNT_URL );
	} );
} );

describe( 'isStaleSignInHref', () => {
	it( 'is true for an account link that carries a return URL', () => {
		expect( isStaleSignInHref( 'https://example.test/my-account/?redirect=x' ) ).toBe( true );
	} );

	it( 'is false for the modal link and the plain account URL', () => {
		expect( isStaleSignInHref( '#' ) ).toBe( false );
		expect( isStaleSignInHref( ACCOUNT_URL ) ).toBe( false );
	} );
} );
