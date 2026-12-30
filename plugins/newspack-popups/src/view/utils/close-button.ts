const TEXT = 'h1, h2, h3, h4, h5, h6, p, .wp-block-list, .newspack-registration__header';
const CONTAINERS =
	'.wp-block-group, .wp-block-columns, .wp-block-column, .wp-block-gallery, .wp-block-media-text, .wp-block-media-text__media, .wp-block-media-text__content, .wp-block-newspack-reader-registration, .newspack-registration, .newspack-registration form';

const COLORED = '.has-background, .has-border-color, [class*="is-style-section-"]';

const ICON_SIZE = 20;
const GAP = 4;
// How far down a block can start and still meet the button.
const REACH = 48;

const isVisible = ( element: HTMLElement ): boolean => element.offsetWidth > 0 && element.offsetHeight > 0;

const getOffset = ( element: HTMLElement, wrapper: HTMLElement ): { left: number; top: number } => {
	const parent = element.offsetParent as HTMLElement | null;
	const { left, top } = parent && parent !== wrapper && wrapper.contains( parent ) ? getOffset( parent, wrapper ) : { left: 0, top: 0 };
	return { left: element.offsetLeft + left, top: element.offsetTop + top };
};

/**
 * The block at the top right of the content (top left in a right-to-left language).
 *
 * Read from the layout rather than the markup, because columns, rows and floats can sit side by side or stack.
 *
 * @param content Element that holds the prompt's blocks.
 * @param isRTL   Whether the prompt reads from right to left.
 */
const getCornerBlock = ( content: HTMLElement, isRTL: boolean ): HTMLElement | null => {
	const getEnd = ( { offsetLeft, offsetWidth }: HTMLElement ) => ( isRTL ? -offsetLeft : offsetLeft + offsetWidth );
	let block: HTMLElement | null = content;
	while ( block && ( block === content || ( block.matches( CONTAINERS ) && ! block.matches( COLORED ) ) ) ) {
		const children: HTMLElement[] = [ ...block.children ].filter(
			( child ): child is HTMLElement => child instanceof HTMLElement && isVisible( child )
		);
		const top = Math.min( ...children.map( child => child.offsetTop ) );
		const row = children.filter( child => child.offsetTop < top + REACH );
		block = row.length ? row.reduce( ( corner, child ) => ( getEnd( child ) > getEnd( corner ) + 1 ? child : corner ) ) : null;
	}
	return block;
};

/**
 * The outline of an image with its top right corner cut away, using the image's own corner radius.
 *
 * @param width  Width of the image.
 * @param height Height of the image.
 * @param cutX   Width of the cutout.
 * @param cutY   Height of the cutout.
 * @param radius Corner radius.
 * @param isRTL  Whether to cut the top left corner instead.
 */
export const getCutoutPath = ( width: number, height: number, cutX: number, cutY: number, radius: number, isRTL: boolean ): string => {
	const r = Math.min( radius, cutX / 2, cutY / 2 );
	const x = ( value: number ) => ( isRTL ? value : width - value );
	const [ convex, concave ] = isRTL ? [ 0, 1 ] : [ 1, 0 ];
	const start = x( width );
	return [
		`M${ start } 0`,
		`H${ x( cutX + r ) }`,
		`A${ r } ${ r } 0 0 ${ convex } ${ x( cutX ) } ${ r }`,
		`V${ cutY - r }`,
		`A${ r } ${ r } 0 0 ${ concave } ${ x( cutX - r ) } ${ cutY }`,
		`H${ x( r ) }`,
		`A${ r } ${ r } 0 0 ${ convex } ${ x( 0 ) } ${ cutY + r }`,
		`V${ height }`,
		`H${ start }`,
		'Z',
	].join( '' );
};

const placeCloseButton = ( prompt: HTMLElement, wrapper: HTMLElement, content: HTMLElement, button: HTMLElement ): void => {
	prompt.classList.remove( 'newspack-popup--close-placed', 'newspack-popup--close-above' );
	content.querySelectorAll( '.newspack-popup__beside-close' ).forEach( element => element.classList.remove( 'newspack-popup__beside-close' ) );
	wrapper.querySelectorAll< HTMLElement >( '.newspack-popup__cutout' ).forEach( element => {
		element.classList.remove( 'newspack-popup__cutout' );
		element.style.removeProperty( 'clip-path' );
	} );

	const size = button.offsetWidth;
	if ( ! size ) {
		return;
	}
	const { direction, paddingLeft, paddingRight, paddingTop } = getComputedStyle( content );
	const isRTL = direction === 'rtl';
	const padding = parseFloat( isRTL ? paddingLeft : paddingRight ) || 0;
	const contentTop = getOffset( content, wrapper ).top + ( parseFloat( paddingTop ) || 0 );
	const isPhone = window.innerWidth < 600;

	const iconInset = ( size - ICON_SIZE ) / 2;

	const getEnd = ( element: HTMLElement ) => {
		const { left } = getOffset( element, wrapper );
		return isRTL ? left : wrapper.clientWidth - left - element.offsetWidth;
	};
	// Not always zero: a scrollbar takes up space, and a full-width prompt centers its content.
	const contentEnd = getEnd( content );

	const place = ( top: number, end = contentEnd + padding - iconInset ) => {
		prompt.style.setProperty( '--newspack-popup-close-top', `${ Math.max( 0, top ) }px` );
		prompt.style.setProperty( '--newspack-popup-close-end', `${ Math.max( contentEnd + GAP, end ) }px` );
		prompt.classList.add( 'newspack-popup--close-placed' );
	};
	const placeBesideLine = ( top: number, height = isPhone ? 30 : 44 ) => place( top + ( height - size ) / 2 );
	const placeAbove = () => {
		place( isPhone ? 12 : Math.max( 16, padding / 2 ) );
		prompt.classList.add( 'newspack-popup--close-above' );
	};
	const placeInCutout = ( image: HTMLElement ) => {
		const { top } = getOffset( image, wrapper );
		const { offsetWidth: width, offsetHeight: height } = image;
		const end = getEnd( image );
		const buttonTop = Math.max( GAP, top - iconInset );
		const buttonEnd = Math.max( contentEnd + GAP, end - iconInset );
		const cutX = buttonEnd + size + GAP - end;
		const cutY = buttonTop + size + GAP - top;
		const style = getComputedStyle( image );
		const radius = parseFloat( isRTL ? style.borderTopLeftRadius : style.borderTopRightRadius ) || 0;
		const isShaped = radius > size || style.borderTopRightRadius.includes( '%' ) || ( style.clipPath || 'none' ) !== 'none';
		if ( isShaped || end > contentEnd + padding + 2 || width < 2 * cutX || height < 2 * cutY ) {
			return false;
		}
		image.classList.add( 'newspack-popup__cutout' );
		image.style.setProperty( 'clip-path', `path("${ getCutoutPath( width, height, cutX, cutY, radius, isRTL ) }")` );
		place( buttonTop, buttonEnd );
		return true;
	};

	const featuredImage = wrapper.querySelector< HTMLElement >( '.newspack-popup__featured-image' );
	if ( featuredImage && isVisible( featuredImage ) ) {
		placeInCutout( featuredImage );
		return;
	}

	const block = getCornerBlock( content, isRTL );
	const offset = block ? getOffset( block, wrapper ).top - contentTop : 0;
	if ( ! block || offset > REACH ) {
		placeBesideLine( contentTop );
		return;
	}

	if ( block.matches( TEXT ) && ! block.matches( COLORED ) ) {
		block.classList.add( 'newspack-popup__beside-close' );
		const title = block.matches( 'h1, h2, h3, h4, h5, h6' ) ? block : block.querySelector< HTMLElement >( 'h1, h2, h3, h4, h5, h6' );
		// Text that starts lower, such as a title centered beside an image, would pull the button down with it.
		if ( ! title || offset > 2 ) {
			placeBesideLine( contentTop );
		} else {
			const style = getComputedStyle( title );
			const inset = ( parseFloat( style.borderTopWidth ) || 0 ) + ( parseFloat( style.paddingTop ) || 0 );
			placeBesideLine( getOffset( title, wrapper ).top + inset, parseFloat( style.lineHeight ) || parseFloat( style.fontSize ) * 1.2 );
		}
		// A short first line, such as a label above the title, leaves the next one beside the button too.
		const bottom = parseFloat( prompt.style.getPropertyValue( '--newspack-popup-close-top' ) ) + size;
		let next = block.nextElementSibling;
		while ( next instanceof HTMLElement && next.matches( TEXT ) && getOffset( next, wrapper ).top < bottom ) {
			next.classList.add( 'newspack-popup__beside-close' );
			next = next.nextElementSibling;
		}
		return;
	}

	const image = block.matches( 'img' ) ? block : block.matches( '.wp-block-image, a' ) && block.querySelector< HTMLElement >( 'img' );
	if ( image && getEnd( image ) > contentEnd + Math.max( GAP, padding - iconInset ) + size ) {
		placeBesideLine( contentTop );
	} else if ( ! image || offset > 2 || ! placeInCutout( image ) ) {
		placeAbove();
	}
};

/**
 * Place the close button of an overlay in a block theme, and keep it in place when the layout changes.
 *
 * It lines up with the first line of text, sits in a cutout in the corner of an image, and gets a row of its own above anything else, such as a form.
 *
 * @param prompt Prompt element.
 */
export const alignCloseButton = ( prompt: HTMLElement ): void => {
	const wrapper = prompt.querySelector< HTMLElement >( '.newspack-popup-wrapper' );
	const content = prompt.querySelector< HTMLElement >( '.newspack-popup__content' );
	const button = prompt.querySelector< HTMLElement >( '.newspack-lightbox__close' );
	if ( ! wrapper || ! content || ! button || ! prompt.classList.contains( 'newspack-popup--block-theme' ) ) {
		return;
	}

	const scroller = content.parentElement;
	const place = () => {
		const scrollTop = scroller?.scrollTop;
		placeCloseButton( prompt, wrapper, content, button );
		if ( scroller && scrollTop ) {
			scroller.scrollTop = scrollTop;
		}
	};

	place();
	content.addEventListener( 'load', place, true );
	if ( 'ResizeObserver' in window ) {
		const observer = new ResizeObserver( place );
		observer.observe( wrapper );
		observer.observe( content, { box: 'border-box' } );
		const featuredImage = prompt.querySelector( '.newspack-popup__featured-image' );
		if ( featuredImage ) {
			observer.observe( featuredImage );
		}
	}
};
