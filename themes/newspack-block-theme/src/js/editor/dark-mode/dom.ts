/**
 * WordPress dependencies
 */
import { useEffect } from '@wordpress/element';

const callbacks = new Set< () => void >();
let observer: MutationObserver | undefined;

/**
 * Run a callback now and after every change to the editor's own document. Core
 * has no extension point for the places this is used, so the markup has to be
 * watched. When the canvas is an iframe, typing in it does not trigger this;
 * when it is not, every edit does, so callbacks must stay cheap.
 */
export const useDocumentChange = ( callback: () => void ) =>
	useEffect( () => {
		callback();
		callbacks.add( callback );
		if ( ! observer ) {
			observer = new window.MutationObserver( () => callbacks.forEach( run => run() ) );
			observer.observe( document.body, { childList: true, subtree: true } );
		}
		return () => {
			callbacks.delete( callback );
			if ( ! callbacks.size ) {
				observer?.disconnect();
				observer = undefined;
			}
		};
	}, [ callback ] );
