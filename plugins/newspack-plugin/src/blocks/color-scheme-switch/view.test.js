const simple = `
	<div class="newspack-color-scheme-switch">
		<button type="button" class="newspack-color-scheme-switch__button">
			<span class="newspack-color-scheme-switch__to-light"><span class="screen-reader-text">Switch to light mode</span></span>
			<span class="newspack-color-scheme-switch__to-dark"><span class="screen-reader-text">Switch to dark mode</span></span>
		</button>
	</div>`;

const toggle = `
	<div class="newspack-color-scheme-switch is-style-toggle">
		<label class="newspack-ui__switch newspack-ui__switch--inherit-color newspack-color-scheme-switch__toggle">
			<span class="newspack-ui__switch__label">Dark mode</span>
			<input type="checkbox" role="switch" class="newspack-ui__switch__input" autocomplete="off">
			<span class="newspack-ui__switch__track" aria-hidden="true"><span class="newspack-ui__switch__knob"></span></span>
		</label>
	</div>`;

const dayNight = `
	<div class="newspack-color-scheme-switch is-style-day-night">
		<label class="newspack-ui__switch newspack-ui__switch--inherit-color newspack-ui__switch--icons newspack-color-scheme-switch__toggle">
			<span class="newspack-ui__switch__label screen-reader-text">Dark mode</span>
			<input type="checkbox" role="switch" class="newspack-ui__switch__input" autocomplete="off">
			<span class="newspack-ui__switch__track" aria-hidden="true"><span class="newspack-ui__switch__knob"></span></span>
		</label>
	</div>`;

const switchStates = () => [ ...document.querySelectorAll( '[role="switch"]' ) ].map( input => input.checked );
const simpleButton = () => document.querySelector( '.newspack-color-scheme-switch__button' );
const toggleInput = () => document.querySelector( '.is-style-toggle input' );
const toggleLabel = () => document.querySelector( '.is-style-toggle .newspack-ui__switch__label' );
const dayNightInput = () => document.querySelector( '.is-style-day-night input' );

describe( 'Light and Dark Switch view script', () => {
	let scheme;
	const change = value => {
		scheme = value;
		document.dispatchEvent( new CustomEvent( 'newspack-dark-mode-change', { detail: { scheme } } ) );
	};
	const load = () => jest.isolateModules( () => require( './view' ) );

	beforeEach( () => {
		scheme = 'light';
		document.body.innerHTML = simple + toggle + dayNight;
		window.newspackDarkMode = { get: () => scheme, set: jest.fn( change ), system: () => 'light' };
	} );

	afterEach( () => {
		delete window.newspackDarkMode;
	} );

	it( 'gives every switch the state of the scheme on screen', () => {
		scheme = 'dark';
		load();
		expect( simpleButton() ).toHaveAttribute( 'aria-label', 'Switch to light mode' );
		expect( simpleButton() ).toHaveAttribute( 'title', 'Switch to light mode' );
		expect( switchStates() ).toEqual( [ true, true ] );
	} );

	it( 'labels the Simple button with the scheme it switches to', () => {
		load();
		expect( simpleButton() ).toHaveAttribute( 'aria-label', 'Switch to dark mode' );
		expect( switchStates() ).toEqual( [ false, false ] );
	} );

	it( 'switches from Day and night, and the other switches follow', () => {
		load();
		dayNightInput().click();
		expect( window.newspackDarkMode.set ).toHaveBeenCalledTimes( 1 );
		expect( window.newspackDarkMode.set ).toHaveBeenCalledWith( 'dark' );
		expect( simpleButton() ).toHaveAttribute( 'title', 'Switch to light mode' );
		expect( switchStates() ).toEqual( [ true, true ] );
	} );

	it( 'switches to the other scheme from the Simple button', () => {
		load();
		simpleButton().querySelector( 'span' ).click();
		expect( window.newspackDarkMode.set ).toHaveBeenCalledWith( 'dark' );
		simpleButton().click();
		expect( window.newspackDarkMode.set ).toHaveBeenLastCalledWith( 'light' );
		expect( simpleButton() ).toHaveAttribute( 'aria-label', 'Switch to dark mode' );
	} );

	it( 'switches from the toggle and back, once per click', () => {
		load();
		toggleInput().click();
		expect( window.newspackDarkMode.set ).toHaveBeenCalledTimes( 1 );
		expect( window.newspackDarkMode.set ).toHaveBeenCalledWith( 'dark' );
		expect( dayNightInput().checked ).toBe( true );
		toggleInput().click();
		expect( window.newspackDarkMode.set ).toHaveBeenLastCalledWith( 'light' );
		expect( switchStates() ).toEqual( [ false, false ] );
	} );

	it( 'switches from a click on the visible label', () => {
		load();
		toggleLabel().click();
		expect( window.newspackDarkMode.set ).toHaveBeenCalledTimes( 1 );
		expect( window.newspackDarkMode.set ).toHaveBeenCalledWith( 'dark' );
	} );

	it( 'leaves a Newspack UI switch outside the block alone', () => {
		document.body.innerHTML += '<input type="checkbox" role="switch" class="newspack-ui__switch__input" id="other">';
		scheme = 'dark';
		load();
		const other = document.getElementById( 'other' );
		expect( other.checked ).toBe( false );
		other.click();
		expect( window.newspackDarkMode.set ).not.toHaveBeenCalled();
	} );

	it( 'follows a change made elsewhere without choosing anything', () => {
		load();
		change( 'dark' );
		expect( switchStates() ).toEqual( [ true, true ] );
		expect( window.newspackDarkMode.set ).not.toHaveBeenCalled();
	} );

	it( 'removes the switch on a page that has no dark version', () => {
		delete window.newspackDarkMode;
		load();
		expect( document.querySelector( '.newspack-color-scheme-switch' ) ).toBeNull();
	} );
} );
