/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';
import { useCallback, useEffect } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { getConfig } from './config';
import { useDocumentChange } from './dom';
import { store, type Scheme } from './store';

const CANVAS_FRAMES = 'iframe[name="editor-canvas"], iframe[name="style-book-canvas"]';

// Where the canvas is when core does not put it in an iframe.
const CANVAS_WRAPPER = '.editor-visual-editor .editor-styles-wrapper';

const STYLE_ID = 'newspack-dark-mode-css';

/**
 * Print the dark styles in the canvas. They go after the body, where core does
 * not redraw them when the template or the global styles change.
 */
const setCss = ( parent: Element, css: string ) => {
	const style = parent.querySelector( `:scope > #${ STYLE_ID }` );
	if ( ! css ) {
		style?.remove();
		return;
	}
	const next = style ?? Object.assign( parent.ownerDocument.createElement( 'style' ), { id: STYLE_ID } );
	if ( next.textContent !== css ) {
		next.textContent = css;
	}
	if ( next !== parent.lastElementChild ) {
		parent.appendChild( next );
	}
};

const applyScheme = ( root: Element, scheme: Scheme ) => {
	if ( root.getAttribute( 'data-newspack-scheme' ) === scheme ) {
		return;
	}
	root.setAttribute( 'data-newspack-scheme', scheme );
	// Core sets this class from the canvas background, and only when its own
	// styles change. It keeps block outlines visible on a dark canvas.
	( root.querySelector( 'body' ) ?? root ).classList.toggle( 'is-dark-theme', scheme === 'dark' );
};

/**
 * Keep the canvas on the scheme picked in the preview menu. Switching template,
 * post or mode can replace the canvas, so it is set on each new one.
 */
export const useCanvasScheme = () => {
	const { scheme, css } = useSelect(
		select => ( {
			scheme: select( store ).getScheme(),
			css: select( store ).getLivePalette()?.css ?? getConfig().css ?? '',
		} ),
		[]
	);

	const sync = useCallback( () => {
		document.querySelectorAll< HTMLIFrameElement >( CANVAS_FRAMES ).forEach( frame => {
			const root = frame.contentDocument?.documentElement;
			if ( root ) {
				applyScheme( root, scheme );
				setCss( root, css );
			}
		} );
		const wrapper = document.querySelector( CANVAS_WRAPPER );
		if ( wrapper ) {
			applyScheme( wrapper, scheme );
		}
		setCss( document.head, wrapper ? css : '' );
	}, [ scheme, css ] );

	useDocumentChange( sync );

	// A frame gets a new document when it loads. Load events do not bubble, so
	// this listens on the way down.
	useEffect( () => {
		document.addEventListener( 'load', sync, true );
		return () => document.removeEventListener( 'load', sync, true );
	}, [ sync ] );
};
