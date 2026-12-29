const jetpackTrigger = `
	<a class="newspack-overlay-search__trigger jetpack-search-filter__link" href="/?s">Search</a>`;

const overlayTrigger = `
	<button type="button" class="newspack-overlay-search__trigger" aria-expanded="false" aria-controls="panel">Search</button>
	<div id="panel" class="newspack-overlay-search__panel" aria-hidden="true" inert></div>`;

const load = () => jest.isolateModules( () => require( './view' ) );
const trigger = () => document.querySelector( '.newspack-overlay-search__trigger' );
const key = ( type, options = {} ) => {
	const event = new KeyboardEvent( type, { key: ' ', bubbles: true, cancelable: true, ...options } );
	trigger().dispatchEvent( event );
	return event;
};

describe( 'Overlay Search view script, Jetpack trigger', () => {
	let onClick;

	beforeEach( () => {
		document.body.innerHTML = jetpackTrigger;
		load();
		onClick = jest.fn( event => event.preventDefault() );
		trigger().addEventListener( 'click', onClick );
	} );

	it( 'is announced as a button and keeps its link', () => {
		expect( trigger().getAttribute( 'role' ) ).toBe( 'button' );
		expect( trigger().getAttribute( 'href' ) ).toBe( '/?s' );
	} );

	it( 'clicks once on Space release without scrolling the page', () => {
		const pressed = key( 'keydown' );
		expect( onClick ).not.toHaveBeenCalled();
		key( 'keyup' );

		expect( pressed.defaultPrevented ).toBe( true );
		expect( onClick ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'clicks once however long Space is held', () => {
		key( 'keydown' );
		const repeated = key( 'keydown', { repeat: true } );
		key( 'keydown', { repeat: true } );
		key( 'keyup' );

		expect( repeated.defaultPrevented ).toBe( true );
		expect( onClick ).toHaveBeenCalledTimes( 1 );
	} );

	it.each( [ 'altKey', 'ctrlKey', 'metaKey', 'shiftKey' ] )( 'leaves Space with %s alone', modifier => {
		const pressed = key( 'keydown', { [ modifier ]: true } );
		key( 'keyup', { [ modifier ]: true } );

		expect( pressed.defaultPrevented ).toBe( false );
		expect( onClick ).not.toHaveBeenCalled();
	} );

	it( 'ignores a Space that was pressed somewhere else', () => {
		key( 'keydown', { repeat: true } );
		key( 'keyup' );

		expect( onClick ).not.toHaveBeenCalled();
	} );

	it( 'drops a pending Space when focus leaves', () => {
		key( 'keydown' );
		trigger().dispatchEvent( new FocusEvent( 'blur' ) );
		key( 'keyup' );

		expect( onClick ).not.toHaveBeenCalled();
	} );
} );

describe( 'Overlay Search view script, own overlay trigger', () => {
	it( 'leaves the native button to handle Space', () => {
		document.body.innerHTML = overlayTrigger;
		load();

		const pressed = key( 'keydown' );

		expect( pressed.defaultPrevented ).toBe( false );
		expect( trigger().hasAttribute( 'role' ) ).toBe( false );
	} );
} );
