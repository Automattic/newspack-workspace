const TEXT = 'h1, h2, h3, h4, h5, h6, p, .wp-block-list, .newspack-registration__header';
const CONTAINERS =
	'.wp-block-group, .wp-block-columns, .wp-block-column, .wp-block-gallery, .wp-block-media-text, .wp-block-media-text__media, .wp-block-media-text__content, .wp-block-newspack-reader-registration, .newspack-registration, .newspack-registration form';

const COLORED = '.has-background, .has-border-color, [class*="is-style-section-"]';

const GAP = 4;
// How far down a block can start and still meet the button.
const REACH = 48;

// Only these lose their clip path again: an image can have one of its own.
const clippedImages = new WeakSet< HTMLElement >();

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

const makeRoom = ( prompt: HTMLElement, wrapper: HTMLElement, content: HTMLElement, button: HTMLElement ): void => {
	prompt.classList.remove( 'newspack-popup--close-above' );
	content.querySelectorAll( '.newspack-popup__beside-close' ).forEach( element => element.classList.remove( 'newspack-popup__beside-close' ) );
	content.querySelectorAll< HTMLElement >( '.newspack-popup__under-close' ).forEach( image => {
		image.classList.remove( 'newspack-popup__under-close' );
		if ( clippedImages.delete( image ) ) {
			image.style.removeProperty( 'clip-path' );
		}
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

	const featuredImage = wrapper.querySelector< HTMLElement >( '.newspack-popup__featured-image' );
	if ( featuredImage && isVisible( featuredImage ) ) {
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
	if ( ! image || image.offsetWidth < 2 * button.offsetWidth || image.offsetHeight < 2 * button.offsetHeight ) {
		prompt.style.setProperty( '--newspack-popup-close-bottom', `${ buttonBottom }px` );
		prompt.classList.add( 'newspack-popup--close-above' );
		return;
	}

	image.classList.add( 'newspack-popup__under-close' );
	// The round button hides the image under it. When it crosses both edges, a sliver of the corner would be left on its far side.
	const cornerX = getEnd( button ) + button.offsetWidth / 2 - getEnd( image );
	const cornerY = button.offsetTop + button.offsetHeight / 2 - getTop( image );
	const crossesEdges = getEnd( button ) <= getEnd( image ) && button.offsetTop <= getTop( image );
	if ( crossesEdges && cornerX > 0 && cornerY > 0 && ( getComputedStyle( image ).clipPath || 'none' ) === 'none' ) {
		const x = ( value: string ) => ( isRTL ? value : `calc(100% - ${ value })` );
		clippedImages.add( image );
		image.style.setProperty(
			'clip-path',
			`polygon(${ x( '100%' ) } 0, ${ x( `${ cornerX }px` ) } 0, ${ x( `${ cornerX }px` ) } ${ cornerY }px, ${ x(
				'0px'
			) } ${ cornerY }px, ${ x( '0px' ) } 100%, ${ x( '100%' ) } 100%)`
		);
	}
};

/**
 * Make room for the close button of an overlay in a block theme, and keep it when the layout changes.
 *
 * The button stays in one place in every prompt. Text wraps before it, an image goes under it, and anything else, such as a form, moves below it.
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
