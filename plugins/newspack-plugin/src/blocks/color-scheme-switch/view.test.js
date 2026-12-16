const markup = id => `
	<div class="newspack-color-scheme-switch">
		<div role="radiogroup">
			<label><input type="radio" name="${ id }" value="light" />Light</label>
			<label><input type="radio" name="${ id }" value="dark" />Dark</label>
		</div>
	</div>`;

const checked = () => [ ...document.querySelectorAll( 'input:checked' ) ].map( input => input.value );

describe( 'Light and Dark Switch view script', () => {
	let scheme;
	const change = value => {
		scheme = value;
		document.dispatchEvent( new CustomEvent( 'newspack-dark-mode-change', { detail: { scheme } } ) );
	};
	const load = () => jest.isolateModules( () => require( './view' ) );

	beforeEach( () => {
		scheme = 'light';
		document.body.innerHTML = markup( 'one' ) + markup( 'two' );
		window.newspackDarkMode = { get: () => scheme, set: jest.fn( change ), system: () => 'light' };
	} );

	afterEach( () => {
		delete window.newspackDarkMode;
	} );

	it( 'checks the scheme on screen in every switch', () => {
		scheme = 'dark';
		load();
		expect( checked() ).toEqual( [ 'dark', 'dark' ] );
	} );

	it( 'passes the choice to the theme, and the other switches follow', () => {
		load();
		document.querySelector( 'input[value="dark"]' ).click();
		expect( window.newspackDarkMode.set ).toHaveBeenCalledTimes( 1 );
		expect( window.newspackDarkMode.set ).toHaveBeenCalledWith( 'dark' );
		expect( checked() ).toEqual( [ 'dark', 'dark' ] );
	} );

	it( 'follows a change made elsewhere without choosing anything', () => {
		load();
		change( 'dark' );
		expect( checked() ).toEqual( [ 'dark', 'dark' ] );
		expect( window.newspackDarkMode.set ).not.toHaveBeenCalled();
	} );

	it( 'removes the switch on a page that has no dark version', () => {
		delete window.newspackDarkMode;
		load();
		expect( document.querySelector( '.newspack-color-scheme-switch' ) ).toBeNull();
	} );
} );
