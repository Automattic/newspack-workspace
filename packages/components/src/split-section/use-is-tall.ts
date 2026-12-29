/**
 * WordPress dependencies
 */
import { useLayoutEffect, useState } from '@wordpress/element';

/**
 * Whether an element is too tall to be read in full while stuck at its `top`
 * offset.
 *
 * @param element          Element to measure.
 * @param pageHeaderHeight Height of the page header, part of the offset.
 * @return True when the element would run past the bottom of the window.
 */
const useIsTall = ( element: HTMLElement | null, pageHeaderHeight: number ): boolean => {
	const [ isTall, setIsTall ] = useState( false );

	useLayoutEffect( () => {
		if ( ! element ) {
			return undefined;
		}
		const measure = (): void => {
			const offset = parseFloat( window.getComputedStyle( element ).top ) || 0;
			setIsTall( offset + element.offsetHeight > window.innerHeight );
		};
		measure();
		window.addEventListener( 'resize', measure );
		const resizeObserver = window.ResizeObserver ? new window.ResizeObserver( measure ) : null;
		resizeObserver?.observe( element );
		return () => {
			window.removeEventListener( 'resize', measure );
			resizeObserver?.disconnect();
		};
	}, [ element, pageHeaderHeight ] );

	return isTall;
};

export default useIsTall;
