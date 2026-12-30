const TEXT = 'h1, h2, h3, h4, h5, h6, p, .wp-block-list, .newspack-registration__header';
const CONTAINERS =
	'.wp-block-group, .wp-block-columns, .wp-block-column, .wp-block-gallery, .wp-block-media-text, .wp-block-media-text__media, .wp-block-media-text__content, .wp-block-newspack-reader-registration, .newspack-registration, .newspack-registration form';

const COLORED = '.has-background, .has-border-color, [class*="is-style-section-"]';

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

const makeRoom = ( prompt: HTMLElement, wrapper: HTMLElement, content: HTMLElement, button: HTMLElement ): void => {
	prompt.classList.remove( 'newspack-popup--close-above' );
	content.querySelectorAll( '.newspack-popup__beside-close' ).forEach( element => element.classList.remove( 'newspack-popup__beside-close' ) );
	wrapper.querySelectorAll< HTMLElement >( '.newspack-popup__cutout' ).forEach( element => {
		element.classList.remove( 'newspack-popup__cutout' );
		element.style.removeProperty( 'clip-path' );
	} );

	if ( ! isVisible( button ) ) {
		return;
	}
	const isRTL = getComputedStyle( content ).direction === 'rtl';
	const getEnd = ( element: HTMLElement ) => {
		const { left } = getOffset( element, wrapper );
		return isRTL ? left : wrapper.clientWidth - left - element.offsetWidth;
	};
	const getTop = ( element: HTMLElement ) => getOffset( element, wrapper ).top;
	const buttonBottom = button.offsetTop + button.offsetHeight + GAP;
	const buttonStart = getEnd( button ) + button.offsetWidth + GAP;
	const isUnderButton = ( element: HTMLElement ) => getTop( element ) < buttonBottom && getEnd( element ) < buttonStart;

	const cutOut = ( image: HTMLElement ) => {
		const { offsetWidth: width, offsetHeight: height } = image;
		const cutX = buttonStart - getEnd( image );
		const cutY = buttonBottom - getTop( image );
		const style = getComputedStyle( image );
		const radius = parseFloat( isRTL ? style.borderTopLeftRadius : style.borderTopRightRadius ) || 0;
		const isShaped = radius > button.offsetWidth || style.borderTopRightRadius.includes( '%' ) || ( style.clipPath || 'none' ) !== 'none';
		if ( isShaped || width < 2 * cutX || height < 2 * cutY ) {
			return false;
		}
		image.classList.add( 'newspack-popup__cutout' );
		image.style.setProperty( 'clip-path', `path("${ getCutoutPath( width, height, cutX, cutY, radius, isRTL ) }")` );
		return true;
	};

	const featuredImage = wrapper.querySelector< HTMLElement >( '.newspack-popup__featured-image' );
	if ( featuredImage && isVisible( featuredImage ) ) {
		cutOut( featuredImage );
		return;
	}

	const block = getCornerBlock( content, isRTL );
	if ( ! block || ! isUnderButton( block ) ) {
		return;
	}

	if ( block.matches( TEXT ) && ! block.matches( COLORED ) ) {
		prompt.style.setProperty( '--newspack-popup-close-room', `${ buttonStart - getEnd( block ) }px` );
		let text: Element | null = block;
		while ( text instanceof HTMLElement && text.matches( TEXT ) && isUnderButton( text ) ) {
			text.classList.add( 'newspack-popup__beside-close' );
			text = text.nextElementSibling;
		}
		return;
	}

	const image = block.matches( 'img' ) ? block : block.matches( '.wp-block-image, a' ) && block.querySelector< HTMLElement >( 'img' );
	if ( image && ! isUnderButton( image ) ) {
		return;
	}
	if ( ! image || ! cutOut( image ) ) {
		prompt.style.setProperty( '--newspack-popup-close-bottom', `${ buttonBottom }px` );
		prompt.classList.add( 'newspack-popup--close-above' );
	}
};

/**
 * Make room for the close button of an overlay in a block theme, and keep it when the layout changes.
 *
 * The button stays in one place in every prompt. Text wraps before it, an image loses the corner it covers, and anything else, such as a form, moves below it.
 *
 * @param prompt Prompt element.
 */
export const makeRoomForCloseButton = ( prompt: HTMLElement ): void => {
	const wrapper = prompt.querySelector< HTMLElement >( '.newspack-popup-wrapper' );
	const content = prompt.querySelector< HTMLElement >( '.newspack-popup__content' );
	const button = prompt.querySelector< HTMLElement >( '.newspack-lightbox__close' );
	if ( ! wrapper || ! content || ! button || ! prompt.classList.contains( 'newspack-popup--block-theme' ) ) {
		return;
	}

	const scroller = content.parentElement;
	const update = () => {
		const scrollTop = scroller?.scrollTop;
		makeRoom( prompt, wrapper, content, button );
		if ( scroller && scrollTop ) {
			scroller.scrollTop = scrollTop;
		}
	};

	update();
	content.addEventListener( 'load', update, true );
	if ( 'ResizeObserver' in window ) {
		const observer = new ResizeObserver( update );
		observer.observe( wrapper );
		observer.observe( content, { box: 'border-box' } );
		const featuredImage = prompt.querySelector( '.newspack-popup__featured-image' );
		if ( featuredImage ) {
			observer.observe( featuredImage );
		}
	}
};
