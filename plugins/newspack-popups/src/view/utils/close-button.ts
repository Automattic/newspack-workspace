const TEXT = 'h1, h2, h3, h4, h5, h6, p, .wp-block-list, .newspack-registration__header';
const CONTAINERS =
	'.wp-block-group, .wp-block-columns, .wp-block-column, .wp-block-newspack-reader-registration, .newspack-registration, .newspack-registration form';
const MEDIA = '.wp-block-image, .wp-block-cover, .wp-block-gallery, .wp-block-media-text, .wp-block-video, .wp-block-embed, .has-background, img';

const isVisible = ( element: HTMLElement ): boolean => element.offsetWidth > 0 && element.offsetHeight > 0;

/**
 * The block at the top right of the content (top left in a right-to-left language).
 *
 * Read from the layout rather than the markup, because columns and rows can sit side by side or stack.
 *
 * @param content Element that holds the prompt's blocks.
 */
const getCornerBlock = ( content: HTMLElement ): HTMLElement | null => {
	let block: HTMLElement | null = content;
	while ( block && ( block === content || ( block.matches( CONTAINERS ) && ! block.matches( MEDIA ) ) ) ) {
		const children: HTMLElement[] = [ ...block.children ].filter(
			( child ): child is HTMLElement => child instanceof HTMLElement && isVisible( child )
		);
		const [ first ] = children;
		const row = children.filter( child => child.offsetTop < first.offsetTop + first.offsetHeight );
		block = row[ row.length - 1 ] ?? null;
	}
	return block;
};

const getTop = ( element: HTMLElement, wrapper: HTMLElement ): number => {
	const parent = element.offsetParent as HTMLElement | null;
	return element.offsetTop + ( parent && parent !== wrapper && wrapper.contains( parent ) ? getTop( parent, wrapper ) : 0 );
};

const placeCloseButton = ( prompt: HTMLElement, wrapper: HTMLElement, content: HTMLElement ): void => {
	prompt.classList.remove( 'newspack-popup--close-beside-text', 'newspack-popup--close-above' );
	content.querySelectorAll( '.newspack-popup__beside-close' ).forEach( element => element.classList.remove( 'newspack-popup__beside-close' ) );

	const featuredImage = prompt.querySelector< HTMLElement >( '.newspack-popup__featured-image' );
	const block = getCornerBlock( content );
	if ( ! block || ( featuredImage && isVisible( featuredImage ) ) || block.matches( MEDIA ) ) {
		return;
	}
	if ( ! block.matches( TEXT ) ) {
		prompt.classList.add( 'newspack-popup--close-above' );
		return;
	}

	const title = block.matches( '.newspack-registration__header' ) ? block.querySelector< HTMLElement >( 'h1, h2, h3, h4, h5, h6' ) ?? block : block;
	const { borderTopWidth, fontSize, lineHeight, paddingTop } = getComputedStyle( title );
	// Without a title, the button goes where it would sit beside the first line of a default one.
	const defaultLine = window.innerWidth < 600 ? 30 : 44;
	const line = /^H[1-6]$/.test( title.tagName ) ? parseFloat( lineHeight ) || parseFloat( fontSize ) * 1.2 : defaultLine;
	const center = getTop( title, wrapper ) + ( parseFloat( borderTopWidth ) || 0 ) + ( parseFloat( paddingTop ) || 0 ) + line / 2;

	block.classList.add( 'newspack-popup__beside-close' );
	prompt.style.setProperty( '--newspack-popup-close-center', `${ center }px` );
	prompt.classList.add( 'newspack-popup--close-beside-text' );
};

/**
 * Place the close button of an overlay in a block theme, and keep it in place when the layout changes.
 *
 * It lines up with the first line of text, sits over media, and gets room of its own above anything else, such as a form.
 *
 * @param prompt Prompt element.
 */
export const alignCloseButton = ( prompt: HTMLElement ): void => {
	const wrapper = prompt.querySelector< HTMLElement >( '.newspack-popup-wrapper' );
	const content = prompt.querySelector< HTMLElement >( '.newspack-popup__content' );
	if ( ! wrapper || ! content || ! prompt.classList.contains( 'newspack-popup--block-theme' ) ) {
		return;
	}

	placeCloseButton( prompt, wrapper, content );
	if ( 'ResizeObserver' in window ) {
		new ResizeObserver( () => placeCloseButton( prompt, wrapper, content ) ).observe( content, { box: 'border-box' } );
	}
};
