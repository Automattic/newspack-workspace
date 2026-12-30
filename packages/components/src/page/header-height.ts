/**
 * WordPress dependencies.
 */
import { createContext, useLayoutEffect, useState } from '@wordpress/element';

/**
 * Height in pixels of the sticky header of the surrounding `Page`, or 0 outside
 * of one, so content below it can stick without sliding underneath.
 */
export const PageHeaderHeightContext = createContext( 0 );

/**
 * Tracks the rendered height of an element.
 *
 * @param element Element to measure.
 * @return Height in pixels, 0 until measured.
 */
export const useElementHeight = ( element: HTMLElement | null ): number => {
	const [ height, setHeight ] = useState( 0 );

	useLayoutEffect( () => {
		if ( ! element ) {
			return undefined;
		}
		const measure = (): void => setHeight( element.offsetHeight );
		measure();
		if ( ! window.ResizeObserver ) {
			return undefined;
		}
		const resizeObserver = new window.ResizeObserver( measure );
		resizeObserver.observe( element );
		return () => resizeObserver.disconnect();
	}, [ element ] );

	return height;
};
