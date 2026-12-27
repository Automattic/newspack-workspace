/**
 * Internal dependencies
 */
import { getOverlapMaskStyle } from './utils';

const getCutout = value => {
	const svg = decodeURIComponent( value.match( /^url\("data:image\/svg\+xml,(.+)"\)$/ )[ 1 ] );
	const rect = svg.match( /<rect ([^>]*)fill='black'\/>/ )[ 1 ];
	return Object.fromEntries( [ ...rect.matchAll( /(\w+)='([^']*)'/g ) ].map( ( [ , name, attr ] ) => [ name, attr ] ) );
};

describe( 'getOverlapMaskStyle', () => {
	it( 'cuts the next avatar grown by 2px, where it overlaps', () => {
		const style = getOverlapMaskStyle( { className: 'is-style-overlapped', size: 48, linkToAuthorArchive: false } );

		expect( getCutout( style[ '--overlap-mask' ] ) ).toEqual( {
			x: '37.6',
			y: '-2',
			width: '52',
			height: '52',
			rx: '26',
			ry: '26',
		} );
	} );

	it( 'mirrors the cutout to the left edge for RTL', () => {
		const style = getOverlapMaskStyle( { className: 'is-style-overlapped', size: 48, linkToAuthorArchive: false } );

		expect( getCutout( style[ '--overlap-mask-rtl' ] ) ).toMatchObject( { x: '-41.6', y: '-2', width: '52' } );
	} );

	it( 'grows a custom radius by the gap', () => {
		const style = getOverlapMaskStyle( {
			className: 'is-style-overlapped',
			size: 40,
			linkToAuthorArchive: false,
			style: { border: { radius: '8px' } },
		} );

		expect( getCutout( style[ '--overlap-mask' ] ) ).toMatchObject( { x: '31', rx: '10' } );
	} );

	it( 'skips the notch for a radius it cannot resolve', () => {
		const style = getOverlapMaskStyle( {
			className: 'is-style-overlapped',
			size: 48,
			linkToAuthorArchive: false,
			style: { border: { radius: 'var:preset|border-radius|medium' } },
		} );

		expect( style ).toEqual( {} );
	} );

	it.each( [
		[ 'without a block style class', undefined ],
		[ 'with the legacy default style class', 'is-style-default' ],
	] )( 'cuts the notch by default, %s', ( _label, className ) => {
		expect( getOverlapMaskStyle( { className, size: 48, linkToAuthorArchive: false } ) ).toHaveProperty( '--overlap-mask' );
	} );

	it( 'skips the notch with the Spaced style', () => {
		expect( getOverlapMaskStyle( { className: 'is-style-spaced', size: 48, linkToAuthorArchive: false } ) ).toEqual( {} );
	} );
} );
