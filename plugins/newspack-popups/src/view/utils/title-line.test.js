import { alignCloseButton } from './title-line';

const PROPERTY = '--newspack-popup-title-center';

const createPrompt = ( content, tops ) => {
	document.body.innerHTML = `<div class="newspack-lightbox"><div class="newspack-popup-wrapper"><div class="newspack-popup__content" style="padding-top: 32px">${ content }</div></div></div>`;
	const wrapper = document.querySelector( '.newspack-popup-wrapper' );
	Object.entries( tops ).forEach( ( [ selector, top ] ) => {
		const element = document.querySelector( selector );
		Object.defineProperty( element, 'offsetTop', { value: top } );
		Object.defineProperty( element, 'offsetParent', { value: wrapper } );
	} );
	return document.querySelector( '.newspack-lightbox' );
};

describe( 'alignCloseButton', () => {
	it( 'uses the middle of the first line of a title on the first row', () => {
		const prompt = createPrompt( '<h2 style="line-height: 56px">Title</h2>', { '.newspack-popup__content': 0, h2: 32 } );
		alignCloseButton( prompt );
		expect( prompt.style.getPropertyValue( PROPERTY ) ).toBe( '60px' );
	} );

	it.each( [
		[ 'a title below other content', '<p>Text</p><h2 style="line-height: 56px">Title</h2>', { '.newspack-popup__content': 0, h2: 120 } ],
		[ 'no title', '<p>Text</p>', { '.newspack-popup__content': 0 } ],
	] )( 'leaves the default place with %s', ( _, content, tops ) => {
		const prompt = createPrompt( content, tops );
		alignCloseButton( prompt );
		expect( prompt.style.getPropertyValue( PROPERTY ) ).toBe( '' );
	} );
} );
