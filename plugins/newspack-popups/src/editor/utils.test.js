/**
 * Watching for the editor canvas wrapper. From WordPress 7.1 the canvas iframe
 * fires its load event before Gutenberg renders the body that carries the
 * prompt's colors, so the wrapper turns up some time after it.
 */

/**
 * Internal dependencies
 */
import { whenEditorReady } from './utils';

// utils.ts imports it for a color helper, and the real package pulls in DataViews, which can't load under Jest.
jest.mock( 'newspack-components', () => ( { getContrastColor: () => '#000000' } ) );

const addCanvas = () => {
	const iframe = document.createElement( 'iframe' );
	iframe.setAttribute( 'name', 'editor-canvas' );
	document.body.appendChild( iframe );
	return iframe;
};

const addWrapper = doc => {
	const wrapper = doc.createElement( 'div' );
	wrapper.className = 'editor-styles-wrapper';
	doc.body.appendChild( wrapper );
	return wrapper;
};

describe( 'whenEditorReady', () => {
	let stop;

	beforeEach( () => {
		jest.useFakeTimers();
		document.body.innerHTML = '';
		stop = undefined;
	} );

	afterEach( () => {
		stop?.();
		jest.useRealTimers();
	} );

	it( 'waits for the canvas body, which can arrive after the iframe load event', () => {
		const iframe = addCanvas();
		const callback = jest.fn();
		stop = whenEditorReady( callback );
		iframe.dispatchEvent( new Event( 'load' ) );
		expect( callback ).not.toHaveBeenCalled();

		addWrapper( iframe.contentDocument );
		jest.advanceTimersByTime( 250 );
		expect( callback ).toHaveBeenCalledTimes( 1 );

		jest.advanceTimersByTime( 1000 );
		expect( callback ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'runs again when the canvas is rebuilt', () => {
		addWrapper( addCanvas().contentDocument );
		const callback = jest.fn();
		stop = whenEditorReady( callback );
		expect( callback ).toHaveBeenCalledTimes( 1 );

		document.body.innerHTML = '';
		addWrapper( addCanvas().contentDocument );
		jest.advanceTimersByTime( 250 );
		expect( callback ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'runs at once when the editor is not iframed', () => {
		addWrapper( document );
		const callback = jest.fn();
		stop = whenEditorReady( callback );
		expect( callback ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'waits for the wrapper when the editor is not iframed', () => {
		const callback = jest.fn();
		stop = whenEditorReady( callback );
		expect( callback ).not.toHaveBeenCalled();

		addWrapper( document );
		jest.advanceTimersByTime( 250 );
		expect( callback ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'stops watching after cleanup', () => {
		const iframe = addCanvas();
		const callback = jest.fn();
		whenEditorReady( callback )();

		addWrapper( iframe.contentDocument );
		jest.advanceTimersByTime( 1000 );
		expect( callback ).not.toHaveBeenCalled();
	} );
} );
