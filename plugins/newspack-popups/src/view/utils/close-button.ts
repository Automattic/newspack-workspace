const TEXT = 'h1, h2, h3, h4, h5, h6, p, .wp-block-list, .newspack-registration__header';
const CONTAINERS =
	'.newspack-popup__content, .wp-block-group, .wp-block-columns, .wp-block-column, .wp-block-gallery, .wp-block-media-text, .wp-block-media-text__media, .wp-block-media-text__content, .wp-block-newspack-reader-registration, .newspack-registration, .newspack-registration form';

const COLORED = '.has-background, .has-border-color, [class*="is-style-section-"]';

const GAP = 4;
// How far down a block can start and still meet the button.
const REACH = 48;
// Text squeezed into less than this breaks its words.
const MIN_TEXT_WIDTH = 140;

const isVisible = ( element: HTMLElement ): boolean => element.offsetWidth > 0 && element.offsetHeight > 0;

const getOffset = ( element: HTMLElement, wrapper: HTMLElement ): { left: number; top: number } => {
	const parent = element.offsetParent as HTMLElement | null;
	const { left, top } = parent && parent !== wrapper && wrapper.contains( parent ) ? getOffset( parent, wrapper ) : { left: 0, top: 0 };
	return { left: element.offsetLeft + left, top: element.offsetTop + top };
};

/**
 * The block at the top right of an element (top left in a right-to-left language).
 *
 * Read from the layout rather than the markup, because columns, rows and floats can sit side by side or stack.
 *
 * @param root  Element to look into.
 * @param isRTL Whether the prompt reads from right to left.
 */
const getCornerBlock = ( root: HTMLElement, isRTL: boolean ): HTMLElement | null => {
	const getEnd = ( { offsetLeft, offsetWidth }: HTMLElement ) => ( isRTL ? -offsetLeft : offsetLeft + offsetWidth );
	let block: HTMLElement | null = root;
	while ( block && block.matches( CONTAINERS ) && ! block.matches( COLORED ) ) {
		const children: HTMLElement[] = [ ...block.children ].filter(
			( child ): child is HTMLElement => child instanceof HTMLElement && isVisible( child ) && ! child.matches( '.wp-block-spacer' )
		);
		const top = Math.min( ...children.map( child => child.offsetTop ) );
		const row = children.filter( child => child.offsetTop < top + REACH );
		block = row.length ? row.reduce( ( corner, child ) => ( getEnd( child ) > getEnd( corner ) + 1 ? child : corner ) ) : null;
	}
	return block;
};

/**
 * The element below another one, which can be outside its group or columns.
 *
 * @param element Element to start from.
 * @param content Element that holds the prompt's blocks.
 */
const getElementBelow = ( element: HTMLElement, content: HTMLElement ): HTMLElement | null => {
	let current: HTMLElement | null = element;
	while ( current && current !== content ) {
		let next = current.matches( '.wp-block-column' ) ? null : current.nextElementSibling;
		while ( next ) {
			if ( next instanceof HTMLElement && isVisible( next ) ) {
				return next;
			}
			next = next.nextElementSibling;
		}
		current = current.parentElement;
	}
	return null;
};

const getImage = ( block: HTMLElement ): HTMLElement | null => {
	if ( block.matches( 'img' ) ) {
		return block;
	}
	const isWrapper = block.matches( '.wp-block-image, .wp-caption, a' ) || ( block.matches( 'p' ) && ! block.textContent?.trim() );
	return isWrapper ? block.querySelector< HTMLElement >( 'img' ) : null;
};

const makeRoom = ( prompt: HTMLElement, wrapper: HTMLElement, content: HTMLElement, button: HTMLElement ): void => {
	const reset = () => {
		prompt.classList.remove( 'newspack-popup--close-above', 'newspack-popup--close-on-corner', 'newspack-popup--close-over-image' );
		content.querySelectorAll( '.newspack-popup__beside-close, .newspack-popup__under-close' ).forEach( element => {
			element.classList.remove( 'newspack-popup__beside-close', 'newspack-popup__under-close' );
		} );
	};
	reset();

	if ( ! isVisible( button ) ) {
		return;
	}
	const featuredImage = wrapper.querySelector< HTMLElement >( '.newspack-popup__featured-image' );
	if ( featuredImage && isVisible( featuredImage ) ) {
		prompt.classList.add( 'newspack-popup--close-over-image' );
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

	const wrapText = ( text: HTMLElement ): boolean => {
		const { paddingLeft, paddingRight, textAlign } = getComputedStyle( text );
		const own = parseFloat( isRTL ? paddingLeft : paddingRight ) || 0;
		const room = Math.max( own, buttonStart - getEnd( text ) );
		if ( text.offsetWidth - room * ( textAlign === 'center' ? 2 : 1 ) < MIN_TEXT_WIDTH ) {
			return false;
		}
		text.style.setProperty( '--newspack-popup-close-room', `${ room }px` );
		text.classList.add( 'newspack-popup__beside-close' );
		return true;
	};

	const goUnder = ( image: HTMLElement ): boolean => {
		if ( image.offsetWidth < 2 * button.offsetWidth || image.offsetHeight < 2 * button.offsetHeight ) {
			return false;
		}
		image.classList.add( 'newspack-popup__under-close' );
		prompt.classList.add( 'newspack-popup--close-over-image' );
		// Where the round button crosses the top and side of an image, a sliver of the image's corner would show past it.
		prompt.classList.toggle( 'newspack-popup--close-on-corner', getEnd( button ) <= getEnd( image ) && button.offsetTop <= getTop( image ) );
		return true;
	};

	let block = getCornerBlock( content, isRTL );
	while ( block && isUnderButton( block ) ) {
		const image = getImage( block );
		const isText = block.matches( TEXT ) && ! block.matches( COLORED );
		if ( image && ! isUnderButton( image ) ) {
			return;
		}
		if ( image ? ! goUnder( image ) : ! isText || ! wrapText( block ) ) {
			reset();
			prompt.style.setProperty( '--newspack-popup-close-bottom', `${ buttonBottom }px` );
			prompt.classList.add( 'newspack-popup--close-above' );
			return;
		}
		const below = getElementBelow( block, content );
		block = below && getCornerBlock( below, isRTL );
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
	const markScrolled = () => prompt.classList.toggle( 'newspack-popup--scrolled', !! scroller?.scrollTop );
	const update = () => {
		const scrollTop = scroller?.scrollTop;
		makeRoom( prompt, wrapper, content, button );
		if ( scroller && scrollTop ) {
			scroller.scrollTop = scrollTop;
		}
	};

	update();
	content.addEventListener( 'load', update, true );
	scroller?.addEventListener( 'scroll', markScrolled, { passive: true } );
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
