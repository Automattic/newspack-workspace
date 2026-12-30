import { makeRoomForCloseButton } from './close-button';

const HEADING = '<h2 data-top="32" style="line-height: 56px">Title</h2>';
const TEXT = '<p data-top="120">Text</p>';
const IMAGE = '<figure class="wp-block-image" data-top="32"><img data-top="32" /></figure>';

const column = ( content, left = 0 ) => `<div class="wp-block-column" data-top="32" data-left="${ left }">${ content }</div>`;
const columns = ( ...contents ) => `<div class="wp-block-columns">${ contents.join( '' ) }</div>`;

const mockLayout = () => {
	const define = ( name, get ) => jest.spyOn( HTMLElement.prototype, name, 'get' ).mockImplementation( get );
	const read = ( name, fallback ) =>
		function () {
			return Number( this.dataset[ name ] ?? fallback );
		};
	define( 'offsetTop', read( 'top', 0 ) );
	define( 'offsetLeft', read( 'left', 0 ) );
	define( 'offsetWidth', read( 'width', 368 ) );
	define( 'offsetHeight', read( 'height', 200 ) );
	define( 'offsetParent', function () {
		return this.closest( '.newspack-popup-wrapper' );
	} );
	jest.spyOn( Element.prototype, 'clientWidth', 'get' ).mockImplementation( () => 400 );
};

const makeRoom = ( content, { blockTheme = true, before = '' } = {} ) => {
	document.body.innerHTML = `<div class="newspack-lightbox ${
		blockTheme ? 'newspack-popup--block-theme' : ''
	}"><div class="newspack-popup-wrapper">${ before }<div class="newspack-popup__content">${ content }</div><button class="newspack-lightbox__close" data-top="16" data-left="346" data-width="40" data-height="40"></button></div></div>`;
	const prompt = document.querySelector( '.newspack-lightbox' );
	makeRoomForCloseButton( prompt );
	return {
		isAbove: prompt.classList.contains( 'newspack-popup--close-above' ),
		text: [ ...document.querySelectorAll( '.newspack-popup__beside-close' ) ].map( element => element.textContent ),
		image: document.querySelector( '.newspack-popup__under-close' )?.tagName ?? null,
	};
};

describe( 'makeRoomForCloseButton', () => {
	beforeEach( mockLayout );
	afterEach( () => jest.restoreAllMocks() );

	it.each( [
		[ 'a title', HEADING + TEXT, [ 'Title' ] ],
		[ 'every line beside the button', '<p data-top="32">Label</p>' + HEADING.replace( '32', '50' ) + TEXT, [ 'Label', 'Title' ] ],
		[ 'a title in a group', `<div class="wp-block-group" data-top="32">${ HEADING }${ TEXT }</div>`, [ 'Title' ] ],
		[ 'the title in the last column', columns( column( IMAGE ), column( HEADING, 10 ) ), [ 'Title' ] ],
		[
			'the title of a registration block',
			`<div class="newspack-registration" data-top="32"><form data-top="32"><div class="newspack-registration__header" data-top="32">${ HEADING }</div>${ TEXT }</form></div>`,
			[ 'Title' ],
		],
	] )( 'wraps %s', ( _, content, text ) => {
		expect( makeRoom( content ) ).toEqual( { isAbove: false, text, image: null } );
	} );

	it.each( [
		[ 'an image', IMAGE + TEXT ],
		[ 'an image in the last column', columns( column( HEADING ), column( IMAGE, 10 ) ) ],
		[ 'an image with less padding around it', IMAGE.replaceAll( '32', '8' ) + TEXT ],
	] )( 'puts %s under the button', ( _, content ) => {
		expect( makeRoom( content ) ).toEqual( { isAbove: false, text: [], image: 'IMG' } );
	} );

	it.each( [
		[ 'an image from the classic editor', `<p data-top="32"><img data-top="32" /></p>` ],
		[ 'an image after a short label', '<p data-top="8" data-height="20">Label</p>' + IMAGE.replaceAll( '32', '40' ) ],
	] )( 'puts %s under the button too', ( _, content ) => {
		expect( makeRoom( content ).image ).toBe( 'IMG' );
	} );

	it.each( [
		[ 'a form after a short label', '<p data-top="8">Label</p><div class="wp-block-newspack-blocks-donate" data-top="40"></div>' ],
		[
			'a form after a hidden field',
			'<p data-top="8">Label</p><input type="hidden" data-width="0" /><div class="wp-block-newspack-blocks-donate" data-top="40"></div>',
		],
		[ 'text in a narrow column', columns( column( HEADING ), column( HEADING.replace( '<h2', '<h2 data-left="240" data-width="128"' ), 240 ) ) ],
		[ 'a form', '<div class="wp-block-newspack-blocks-donate" data-top="32"></div>' ],
		[ 'an image too small to go under it', IMAGE.replace( '<img', '<img data-height="40"' ) ],
		[ 'a group with a section style', `<div class="wp-block-group is-style-section-boxed" data-top="32">${ HEADING }</div>` ],
		[ 'text with a background', '<p class="has-background" data-top="32">Text</p>' ],
	] )( 'moves %s below the button', ( _, content ) => {
		expect( makeRoom( content ) ).toEqual( { isAbove: true, text: [], image: null } );
	} );

	it.each( [
		[ 'the button is in the padding', HEADING.replace( '32', '64' ), {} ],
		[ 'there is a featured image', HEADING, { before: '<div class="newspack-popup__featured-image"></div>' } ],
		[ 'a spacer comes first', `<div class="wp-block-spacer" data-top="32"></div>${ HEADING.replace( '32', '90' ) }`, {} ],
		[ 'an image ends before the button', IMAGE.replace( '<img', '<img data-width="100" data-left="150"' ), {} ],
		[ 'the theme is not a block theme', HEADING, { blockTheme: false } ],
	] )( 'changes nothing when %s', ( _, content, options ) => {
		expect( makeRoom( content, options ) ).toEqual( { isAbove: false, text: [], image: null } );
	} );

	it.each( [
		[ 'an image', IMAGE, {}, true ],
		[ 'a featured image', HEADING, { before: '<div class="newspack-popup__featured-image"></div>' }, true ],
		[ 'text', HEADING, {}, false ],
	] )( 'raises the button over %s only when it is an image', ( _, content, options, expected ) => {
		makeRoom( content, options );
		expect( document.querySelector( '.newspack-lightbox' ).classList.contains( 'newspack-popup--close-over-image' ) ).toBe( expected );
	} );
} );
