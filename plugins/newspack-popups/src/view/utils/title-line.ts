/**
 * Tell the stylesheet where the middle of an overlay's title is, so the close button can line up with its first line.
 *
 * Only a heading on the first row of the content counts. Without one, the stylesheet uses the same place a title would take.
 *
 * @param prompt Overlay prompt element.
 */
export const alignCloseButton = ( prompt: HTMLElement ): void => {
	const wrapper = prompt.querySelector< HTMLElement >( '.newspack-popup-wrapper' );
	const content = prompt.querySelector< HTMLElement >( '.newspack-popup__content' );
	const title = content?.querySelector< HTMLElement >( 'h1, h2, h3, h4, h5, h6' );
	if ( ! wrapper || ! content || ! title ) {
		return;
	}

	const getTop = ( element: HTMLElement ): number => {
		const parent = element.offsetParent as HTMLElement | null;
		return element.offsetTop + ( parent && parent !== wrapper && wrapper.contains( parent ) ? getTop( parent ) : 0 );
	};
	const update = () => {
		const top = getTop( title );
		const firstRow = getTop( content ) + parseFloat( getComputedStyle( content ).paddingTop );
		const { lineHeight, fontSize } = getComputedStyle( title );
		const line = parseFloat( lineHeight ) || parseFloat( fontSize ) * 1.2;
		if ( Math.abs( top - firstRow ) < 2 ) {
			prompt.style.setProperty( '--newspack-popup-title-center', `${ top + line / 2 }px` );
		} else {
			prompt.style.removeProperty( '--newspack-popup-title-center' );
		}
	};

	update();
	if ( 'ResizeObserver' in window ) {
		new ResizeObserver( update ).observe( title );
	}
};
