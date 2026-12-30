import { alignCloseButton } from './close-button';

const CENTER = '--newspack-popup-close-center';
const HEADING = '<h2 data-top="32" style="line-height: 56px">Title</h2>';
const TEXT = '<p data-top="120">Text</p>';
const IMAGE = '<figure class="wp-block-image" data-top="32"></figure>';

const column = ( content, left = 0, top = 32 ) => `<div class="wp-block-column" data-top="${ top }" data-left="${ left }">${ content }</div>`;

const mockLayout = () => {
	const define = ( name, get ) => jest.spyOn( HTMLElement.prototype, name, 'get' ).mockImplementation( get );
	define( 'offsetTop', function () {
		return Number( this.dataset.top || 0 );
	} );
	define( 'offsetLeft', function () {
		return Number( this.dataset.left || 0 );
	} );
	define( 'offsetHeight', () => 40 );
	define( 'offsetWidth', () => 100 );
	define( 'offsetParent', function () {
		return this.closest( '.newspack-popup-wrapper' );
	} );
};

const align = ( content, { blockTheme = true, before = '' } = {} ) => {
	document.body.innerHTML = `<div class="newspack-lightbox ${
		blockTheme ? 'newspack-popup--block-theme' : ''
	}"><div class="newspack-popup-wrapper">${ before }<div class="newspack-popup__content" style="padding-top: 32px">${ content }</div></div></div>`;
	const prompt = document.querySelector( '.newspack-lightbox' );
	alignCloseButton( prompt );
	return {
		center: prompt.style.getPropertyValue( CENTER ),
		isAbove: prompt.classList.contains( 'newspack-popup--close-above' ),
		text: document.querySelector( '.newspack-popup__beside-close' )?.textContent ?? null,
	};
};

describe( 'alignCloseButton', () => {
	beforeEach( mockLayout );
	afterEach( () => jest.restoreAllMocks() );

	it.each( [
		[ 'a title', HEADING + TEXT, 'Title', '60px' ],
		[ 'a title with padding of its own', HEADING.replace( 'style="', 'style="padding-top: 20px; ' ), 'Title', '80px' ],
		[ 'a title in a group', `<div class="wp-block-group">${ HEADING }${ TEXT }</div>`, 'Title', '60px' ],
		[ 'text without a title', '<p data-top="32">Text</p>', 'Text', '54px' ],
		[ 'the title in the last column', `<div class="wp-block-columns">${ column( IMAGE ) }${ column( HEADING, 100 ) }</div>`, 'Title', '60px' ],
		[
			'the title of a registration block',
			`<div class="newspack-registration"><form><div class="newspack-registration__header" data-top="32">${ HEADING }</div>${ TEXT }</form></div>`,
			'Title',
			'60px',
		],
	] )( 'lines up with %s', ( _, content, text, center ) => {
		expect( align( content ) ).toEqual( { center, isAbove: false, text } );
	} );

	it.each( [
		[ 'an image', IMAGE + TEXT, {} ],
		[ 'an image in the last column', `<div class="wp-block-columns">${ column( HEADING ) }${ column( IMAGE, 100 ) }</div>`, {} ],
		[ 'text centered beside an image', `<div class="wp-block-columns">${ column( IMAGE ) }${ column( HEADING, 100, 160 ) }</div>`, {} ],
		[ 'an image floated beside text', IMAGE + HEADING, {} ],
		[ 'a featured image', HEADING, { before: '<div class="newspack-popup__featured-image"></div>' } ],
		[ 'the classic theme', HEADING, { blockTheme: false } ],
	] )( 'keeps the corner with %s', ( _, content, options ) => {
		expect( align( content, options ) ).toEqual( { center: '', isAbove: false, text: null } );
	} );

	it( 'keeps the corner when the title starts below the top, but still makes room', () => {
		const lowHeading = HEADING.replace( 'data-top="32"', 'data-top="60"' );
		const content = `<div class="wp-block-columns">${ column( IMAGE ) }${ column( lowHeading, 100 ) }</div>`;
		expect( align( content ) ).toEqual( { center: '', isAbove: false, text: 'Title' } );
	} );

	it( 'makes room above a form', () => {
		expect( align( '<div class="wp-block-newspack-blocks-donate" data-top="32"></div>' ) ).toEqual( { center: '', isAbove: true, text: null } );
	} );
} );
