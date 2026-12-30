import { alignCloseButton, getCutoutPath } from './close-button';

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

const align = ( content, { blockTheme = true, before = '' } = {} ) => {
	document.body.innerHTML = `<div class="newspack-lightbox ${
		blockTheme ? 'newspack-popup--block-theme' : ''
	}"><div class="newspack-popup-wrapper">${ before }<div class="newspack-popup__content" style="padding: 32px">${ content }</div><button class="newspack-lightbox__close" data-width="40"></button></div></div>`;
	const prompt = document.querySelector( '.newspack-lightbox' );
	alignCloseButton( prompt );
	return {
		top: prompt.style.getPropertyValue( '--newspack-popup-close-top' ),
		isAbove: prompt.classList.contains( 'newspack-popup--close-above' ),
		text: document.querySelector( '.newspack-popup__beside-close' )?.textContent ?? null,
		cutout: document.querySelector( '.newspack-popup__cutout' )?.tagName ?? null,
	};
};

describe( 'alignCloseButton', () => {
	beforeEach( mockLayout );
	afterEach( () => jest.restoreAllMocks() );

	it.each( [
		[ 'a title', HEADING + TEXT, 'Title', '40px' ],
		[ 'a title with padding of its own', HEADING.replace( 'style="', 'style="padding-top: 20px; ' ), 'Title', '60px' ],
		[ 'a title in a group', `<div class="wp-block-group">${ HEADING }${ TEXT }</div>`, 'Title', '40px' ],
		[ 'the title in the last column', columns( column( IMAGE ), column( HEADING, 100 ) ), 'Title', '40px' ],
		[
			'the title of a registration block',
			`<div class="newspack-registration"><form><div class="newspack-registration__header" data-top="32">${ HEADING }</div>${ TEXT }</form></div>`,
			'Title',
			'40px',
		],
		[ 'the place of a title when there is only text', '<p data-top="32">Text</p>', 'Text', '34px' ],
		[ 'the same place when the title starts lower', columns( column( IMAGE ), column( HEADING.replace( '32', '60' ), 100 ) ), 'Title', '34px' ],
	] )( 'lines up with %s', ( _, content, text, top ) => {
		expect( align( content ) ).toEqual( { top, isAbove: false, text, cutout: null } );
	} );

	it.each( [
		[ 'an image', IMAGE + TEXT, 'IMG' ],
		[ 'an image in the last column', columns( column( HEADING ), column( IMAGE, 100 ) ), 'IMG' ],
	] )( 'cuts the corner of %s', ( _, content, cutout ) => {
		expect( align( content ) ).toEqual( { top: '22px', isAbove: false, text: null, cutout } );
	} );

	it( 'cuts the corner of a featured image', () => {
		const before = '<div class="newspack-popup__featured-image" data-width="400"></div>';
		expect( align( HEADING, { before } ) ).toEqual( { top: '4px', isAbove: false, text: null, cutout: 'DIV' } );
	} );

	it.each( [
		[ 'a form', '<div class="wp-block-newspack-blocks-donate" data-top="32"></div>' ],
		[ 'a circular image', IMAGE.replace( '<img', '<img style="border-top-right-radius: 9999px"' ) ],
		[ 'an image too small to cut', IMAGE.replace( '<img', '<img data-height="60"' ) ],
		[ 'a group with a section style', `<div class="wp-block-group is-style-section-boxed" data-top="32">${ HEADING }</div>` ],
		[ 'text with a background', '<p class="has-background" data-top="32">Text</p>' ],
		[ 'a group with a background', `<div class="wp-block-group has-background" data-top="32">${ HEADING }</div>` ],
	] )( 'gets a row of its own above %s', ( _, content ) => {
		expect( align( content ) ).toEqual( { top: '16px', isAbove: true, text: null, cutout: null } );
	} );

	it( 'leaves an image that ends before the button alone', () => {
		const logo = IMAGE.replace( '<img', '<img data-width="100" data-left="150"' );
		expect( align( logo ) ).toEqual( { top: '34px', isAbove: false, text: null, cutout: null } );
	} );

	it( 'does nothing outside a block theme', () => {
		expect( align( HEADING, { blockTheme: false } ) ).toEqual( { top: '', isAbove: false, text: null, cutout: null } );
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
