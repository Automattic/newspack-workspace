const segmented = id => `
	<div class="newspack-color-scheme-switch is-style-segmented">
		<div class="newspack-ui__segmented-control__tabs" role="radiogroup">
			<label class="newspack-ui__button"><input type="radio" name="${ id }" value="light" />Light</label>
			<label class="newspack-ui__button"><input type="radio" name="${ id }" value="dark" />Dark</label>
		</div>
	</div>`;

const simple = `
	<div class="newspack-color-scheme-switch">
		<button type="button" class="newspack-color-scheme-switch__button">
			<span class="newspack-color-scheme-switch__to-light"><span class="screen-reader-text">Switch to light mode</span></span>
			<span class="newspack-color-scheme-switch__to-dark"><span class="screen-reader-text">Switch to dark mode</span></span>
		</button>
	</div>`;

const toggle = `
	<div class="newspack-color-scheme-switch is-style-toggle">
		<button type="button" class="newspack-color-scheme-switch__toggle" role="switch" aria-checked="false">
			<span class="newspack-color-scheme-switch__track"><span class="newspack-color-scheme-switch__thumb"></span></span>
			<span class="newspack-color-scheme-switch__label">Dark mode</span>
		</button>
	</div>`;

const checked = () => [ ...document.querySelectorAll( 'input:checked' ) ].map( input => input.value );
const selected = () => [ ...document.querySelectorAll( 'label.selected input' ) ].map( input => input.value );
const simpleButton = () => document.querySelector( '.newspack-color-scheme-switch__button' );
const toggleButton = () => document.querySelector( '[role="switch"]' );

describe( 'Light and Dark Switch view script', () => {
	let scheme;
	const change = value => {
		scheme = value;
		document.dispatchEvent( new CustomEvent( 'newspack-dark-mode-change', { detail: { scheme } } ) );
	};
	const load = () => jest.isolateModules( () => require( './view' ) );

	beforeEach( () => {
		scheme = 'light';
		document.body.innerHTML = segmented( 'one' ) + segmented( 'two' ) + simple + toggle;
		window.newspackDarkMode = { get: () => scheme, set: jest.fn( change ), system: () => 'light' };
	} );

	afterEach( () => {
		delete window.newspackDarkMode;
	} );

	it( 'gives every switch the state of the scheme on screen', () => {
		scheme = 'dark';
		load();
		expect( checked() ).toEqual( [ 'dark', 'dark' ] );
		expect( selected() ).toEqual( [ 'dark', 'dark' ] );
		expect( simpleButton() ).toHaveAttribute( 'aria-label', 'Switch to light mode' );
		expect( simpleButton() ).toHaveAttribute( 'title', 'Switch to light mode' );
		expect( toggleButton() ).toHaveAttribute( 'aria-checked', 'true' );
	} );

	it( 'labels the Simple button with the scheme it switches to', () => {
		load();
		expect( simpleButton() ).toHaveAttribute( 'aria-label', 'Switch to dark mode' );
		expect( toggleButton() ).toHaveAttribute( 'aria-checked', 'false' );
	} );

	it( 'passes a segment choice to the theme, and the other switches follow', () => {
		load();
		document.querySelector( 'input[value="dark"]' ).click();
		expect( window.newspackDarkMode.set ).toHaveBeenCalledTimes( 1 );
		expect( window.newspackDarkMode.set ).toHaveBeenCalledWith( 'dark' );
		expect( checked() ).toEqual( [ 'dark', 'dark' ] );
		expect( simpleButton() ).toHaveAttribute( 'title', 'Switch to light mode' );
		expect( toggleButton() ).toHaveAttribute( 'aria-checked', 'true' );
	} );

	it( 'switches to the other scheme from the Simple button', () => {
		load();
		simpleButton().querySelector( 'span' ).click();
		expect( window.newspackDarkMode.set ).toHaveBeenCalledWith( 'dark' );
		simpleButton().click();
		expect( window.newspackDarkMode.set ).toHaveBeenLastCalledWith( 'light' );
		expect( simpleButton() ).toHaveAttribute( 'aria-label', 'Switch to dark mode' );
	} );

	it( 'switches to the other scheme from the toggle', () => {
		load();
		toggleButton().click();
		expect( window.newspackDarkMode.set ).toHaveBeenCalledTimes( 1 );
		expect( window.newspackDarkMode.set ).toHaveBeenCalledWith( 'dark' );
		expect( selected() ).toEqual( [ 'dark', 'dark' ] );
	} );

	it( 'follows a change made elsewhere without choosing anything', () => {
		load();
		change( 'dark' );
		expect( checked() ).toEqual( [ 'dark', 'dark' ] );
		expect( toggleButton() ).toHaveAttribute( 'aria-checked', 'true' );
		expect( window.newspackDarkMode.set ).not.toHaveBeenCalled();
	} );

	it( 'removes the switch on a page that has no dark version', () => {
		delete window.newspackDarkMode;
		load();
		expect( document.querySelector( '.newspack-color-scheme-switch' ) ).toBeNull();
	} );
} );
