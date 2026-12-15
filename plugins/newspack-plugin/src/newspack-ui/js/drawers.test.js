/**
 * A side drawer opens from the side of the viewport its trigger is on, slides for a
 * time that grows with its width, keeps its triggers' aria-expanded in step, and
 * closes when its backdrop is clicked or the page comes back from the back-forward cache.
 */

import { applyDrawerState, connectDrawerTrigger, getDrawerSide, getTriggerSide, openDrawer, setupDrawer } from './drawers';

/**
 * Render a drawer and a trigger.
 *
 * @return {{ drawer: HTMLElement, trigger: HTMLElement }} The elements.
 */
function renderDrawer() {
	document.body.innerHTML = `
		<a id="trigger" href="https://example.test/my-account/">My Account</a>
		<dialog id="drawer" class="newspack-ui__modal-container newspack-ui__modal-container--drawer" data-state="closed">
			<div class="newspack-ui__modal-container__overlay"></div>
			<div class="newspack-ui__modal"></div>
		</dialog>
	`;
	return { drawer: document.getElementById( 'drawer' ), trigger: document.getElementById( 'trigger' ) };
}

/**
 * Place an element at a horizontal position.
 *
 * @param {HTMLElement} element The element.
 * @param {number}      left    Its left edge.
 * @param {number}      width   Its width.
 */
function placeAt( element, left, width ) {
	const height = width ? 20 : 0;
	element.getBoundingClientRect = () => ( { left, width, height, top: 0, right: left + width, bottom: height } );
}

beforeEach( () => {
	Object.defineProperty( document.documentElement, 'clientWidth', { configurable: true, value: 1000 } );
} );

afterEach( () => {
	document.body.innerHTML = '';
} );

describe( 'getDrawerSide', () => {
	it( 'opens from the left for a trigger in the left half', () => {
		expect( getDrawerSide( 100, 80, 1000 ) ).toBe( 'left' );
		expect( getDrawerSide( 400, 98, 1000 ) ).toBe( 'left' );
	} );

	it( 'opens from the right for a trigger in the right half', () => {
		expect( getDrawerSide( 820, 80, 1000 ) ).toBe( 'right' );
		expect( getDrawerSide( 502, 2, 1000 ) ).toBe( 'right' );
	} );

	it( 'opens from the end of the line for a trigger on the center line', () => {
		expect( getDrawerSide( 450, 100, 1000 ) ).toBe( 'right' );
		expect( getDrawerSide( 450, 100, 1000, true ) ).toBe( 'left' );
	} );

	it( 'keeps physical sides in right-to-left text', () => {
		expect( getDrawerSide( 100, 80, 1000, true ) ).toBe( 'left' );
		expect( getDrawerSide( 820, 80, 1000, true ) ).toBe( 'right' );
	} );
} );

describe( 'getTriggerSide', () => {
	it( 'measures the trigger against the viewport', () => {
		const { trigger } = renderDrawer();
		placeAt( trigger, 20, 100 );
		expect( getTriggerSide( trigger ) ).toBe( 'left' );
		placeAt( trigger, 880, 100 );
		expect( getTriggerSide( trigger ) ).toBe( 'right' );
	} );

	it( 'opens from the end of the line for a trigger with no box', () => {
		const { trigger } = renderDrawer();
		placeAt( trigger, 0, 0 );
		expect( getTriggerSide( trigger ) ).toBe( 'right' );
		document.documentElement.style.direction = 'rtl';
		expect( getTriggerSide( trigger ) ).toBe( 'left' );
		document.documentElement.style.direction = '';
	} );
} );

describe( 'openDrawer', () => {
	it( 'sets the side from the trigger, focuses the trigger and opens', () => {
		const { drawer, trigger } = renderDrawer();
		placeAt( trigger, 20, 100 );
		openDrawer( drawer, trigger );
		expect( drawer.dataset.side ).toBe( 'left' );
		expect( drawer.dataset.state ).toBe( 'open' );
		expect( document.activeElement ).toBe( trigger );
	} );

	it( 'moves to the new side without a slide, then sets the slide duration, before opening', () => {
		const { drawer, trigger } = renderDrawer();
		const panel = drawer.querySelector( '.newspack-ui__modal' );
		const reads = [];
		Object.defineProperty( panel, 'offsetWidth', {
			configurable: true,
			get: () => {
				reads.push( { side: drawer.dataset.side, transition: panel.style.transition } );
				return 300;
			},
		} );
		drawer.dataset.side = 'right';
		placeAt( trigger, 20, 100 );
		let atOpen = null;
		const setAttribute = drawer.setAttribute.bind( drawer );
		drawer.setAttribute = ( name, value ) => {
			if ( 'data-state' === name && 'open' === value ) {
				atOpen = {
					side: drawer.dataset.side,
					transition: panel.style.transition,
					duration: drawer.style.getPropertyValue( '--newspack-ui-drawer-duration' ),
				};
			}
			setAttribute( name, value );
		};
		openDrawer( drawer, trigger );
		expect( reads[ 0 ] ).toEqual( { side: 'left', transition: 'none' } );
		expect( atOpen ).toEqual( { side: 'left', transition: '', duration: '265ms' } );
	} );

	it( 'opens from the right without a trigger', () => {
		const { drawer } = renderDrawer();
		openDrawer( drawer );
		expect( drawer.dataset.side ).toBe( 'right' );
		expect( drawer.dataset.state ).toBe( 'open' );
	} );

	it( 'keeps the side of a drawer that is already open', () => {
		const { drawer, trigger } = renderDrawer();
		drawer.dataset.state = 'open';
		drawer.dataset.side = 'right';
		placeAt( trigger, 20, 100 );
		openDrawer( drawer, trigger );
		expect( drawer.dataset.side ).toBe( 'right' );
	} );
} );

describe( 'applyDrawerState', () => {
	it( 'keeps every trigger’s aria-expanded in step', () => {
		const { drawer, trigger } = renderDrawer();
		const other = document.createElement( 'button' );
		document.body.appendChild( other );
		connectDrawerTrigger( trigger, drawer );
		connectDrawerTrigger( other, drawer );
		applyDrawerState( drawer, 'open' );
		expect( trigger.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		expect( other.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		applyDrawerState( drawer, 'closed' );
		expect( trigger.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		expect( other.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
	} );
} );

describe( 'connectDrawerTrigger', () => {
	it( 'points the trigger at the drawer', () => {
		const { drawer, trigger } = renderDrawer();
		connectDrawerTrigger( trigger, drawer );
		expect( trigger.getAttribute( 'aria-controls' ) ).toBe( 'drawer' );
		expect( trigger.getAttribute( 'aria-haspopup' ) ).toBe( 'dialog' );
		expect( trigger.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
	} );
} );

describe( 'setupDrawer', () => {
	it( 'starts on the right, marks itself ready, and closes when the backdrop is clicked', () => {
		const { drawer } = renderDrawer();
		setupDrawer( drawer );
		expect( drawer.dataset.side ).toBe( 'right' );
		expect( drawer.hasAttribute( 'data-drawer-ready' ) ).toBe( true );
		drawer.dataset.state = 'open';
		drawer.querySelector( '.newspack-ui__modal-container__overlay' ).click();
		expect( drawer.dataset.state ).toBe( 'closed' );
	} );

	it( 'closes without a slide when the page comes back from the back-forward cache', () => {
		const { drawer } = renderDrawer();
		setupDrawer( drawer );
		drawer.dataset.state = 'open';
		const layers = [ drawer, drawer.querySelector( '.newspack-ui__modal' ), drawer.querySelector( '.newspack-ui__modal-container__overlay' ) ];
		let transitionsAtClose = null;
		const setAttribute = drawer.setAttribute.bind( drawer );
		drawer.setAttribute = ( name, value ) => {
			if ( 'data-state' === name && 'closed' === value ) {
				transitionsAtClose = layers.map( layer => layer.style.transition );
			}
			setAttribute( name, value );
		};

		window.dispatchEvent( Object.assign( new Event( 'pageshow' ), { persisted: false } ) );
		expect( drawer.dataset.state ).toBe( 'open' );

		window.dispatchEvent( Object.assign( new Event( 'pageshow' ), { persisted: true } ) );
		expect( drawer.dataset.state ).toBe( 'closed' );
		expect( transitionsAtClose ).toEqual( [ 'none', 'none', 'none' ] );
		expect( layers.map( layer => layer.style.transition ) ).toEqual( [ '', '', '' ] );
	} );

	it( 'stays open while a request is in flight', () => {
		const { drawer } = renderDrawer();
		setupDrawer( drawer );
		drawer.dataset.state = 'open';
		drawer.querySelector( '.newspack-ui__modal' ).setAttribute( 'aria-busy', 'true' );
		drawer.querySelector( '.newspack-ui__modal-container__overlay' ).click();
		expect( drawer.dataset.state ).toBe( 'open' );
	} );
} );
