/**
 * WordPress dependencies
 */
import { useLayoutEffect, useState } from '@wordpress/element';

/**
 * Whether a section's header should stay in view while its fields scroll: only
 * when the section can't be seen whole below the header's `top` offset, and the
 * header itself can.
 *
 * @param header           Header of the section.
 * @param pageHeaderHeight Height of the page header, part of the offset.
 * @return True when the header should stick.
 */
const useIsSticky = ( header: HTMLElement | null, pageHeaderHeight: number ): boolean => {
	const [ isSticky, setIsSticky ] = useState( false );

	useLayoutEffect( () => {
		const section = header?.closest< HTMLElement >( '.newspack-split-section' );
		if ( ! header || ! section ) {
			return undefined;
		}
		const measure = (): void => {
			const offset = parseFloat( window.getComputedStyle( header ).top ) || 0;
			const available = window.innerHeight - offset;
			setIsSticky( section.offsetHeight > available && header.offsetHeight <= available );
		};
		measure();
		window.addEventListener( 'resize', measure );
		const resizeObserver = window.ResizeObserver ? new window.ResizeObserver( measure ) : null;
		resizeObserver?.observe( header );
		resizeObserver?.observe( section );
		return () => {
			window.removeEventListener( 'resize', measure );
			resizeObserver?.disconnect();
		};
	}, [ header, pageHeaderHeight ] );

	return isSticky;
};

export default useIsSticky;
