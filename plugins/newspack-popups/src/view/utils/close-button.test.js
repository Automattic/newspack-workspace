import { makeRoomForCloseButton, getCutoutPath } from './close-button';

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
		cutout: document.querySelector( '.newspack-popup__cutout' )?.tagName ?? null,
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
		expect( makeRoom( content ) ).toEqual( { isAbove: false, text, cutout: null } );
	} );

	it.each( [
		[ 'an image', IMAGE + TEXT, {}, 'IMG' ],
		[ 'an image in the last column', columns( column( HEADING ), column( IMAGE, 10 ) ), {}, 'IMG' ],
		[ 'a featured image', HEADING, { before: '<div class="newspack-popup__featured-image" data-width="400"></div>' }, 'DIV' ],
	] )( 'cuts the corner of %s', ( _, content, options, cutout ) => {
		expect( makeRoom( content, options ) ).toEqual( { isAbove: false, text: [], cutout } );
	} );

	it.each( [
		[ 'a form', '<div class="wp-block-newspack-blocks-donate" data-top="32"></div>' ],
		[ 'a circular image', IMAGE.replace( '<img', '<img style="border-top-right-radius: 9999px"' ) ],
		[ 'an image too small to cut', IMAGE.replace( '<img', '<img data-height="40"' ) ],
		[ 'a group with a section style', `<div class="wp-block-group is-style-section-boxed" data-top="32">${ HEADING }</div>` ],
		[ 'text with a background', '<p class="has-background" data-top="32">Text</p>' ],
	] )( 'moves %s below the button', ( _, content ) => {
		expect( makeRoom( content ) ).toEqual( { isAbove: true, text: [], cutout: null } );
	} );

	it.each( [
		[ 'the button is in the padding', HEADING.replace( '32', '64' ), {} ],
		[ 'an image ends before the button', IMAGE.replace( '<img', '<img data-width="100" data-left="150"' ), {} ],
		[ 'the theme is not a block theme', HEADING, { blockTheme: false } ],
	] )( 'changes nothing when %s', ( _, content, options ) => {
		expect( makeRoom( content, options ) ).toEqual( { isAbove: false, text: [], cutout: null } );
	} );
} );

describe( 'getCutoutPath', () => {
	it( 'uses the corner radius of the image', () => {
		expect( getCutoutPath( 300, 200, 34, 34, 16, false ) ).toBe(
			'M0 0H250A16 16 0 0 1 266 16V18A16 16 0 0 0 282 34H284A16 16 0 0 1 300 50V200H0Z'
		);
	} );

	it( 'keeps two rounded corners within each side of the cutout', () => {
		expect( getCutoutPath( 300, 200, 34, 34, 40, false ) ).toBe( getCutoutPath( 300, 200, 34, 34, 17, false ) );
	} );

	it( 'cuts the top left corner in a right-to-left language', () => {
		expect( getCutoutPath( 300, 200, 34, 34, 0, true ) ).toBe( 'M300 0H34A0 0 0 0 0 34 0V34A0 0 0 0 1 34 34H0A0 0 0 0 0 0 34V200H300Z' );
	} );
} );
