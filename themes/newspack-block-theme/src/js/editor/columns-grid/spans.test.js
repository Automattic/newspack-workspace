/**
 * Internal dependencies
 */
import { getBlockGridSpans } from './spans';
import cases from '../../../../tests/fixtures/columns-grid-spans.json';

const toBlocks = ( widths, visibility = [] ) =>
	widths.map( ( width, index ) => {
		const attributes = { width };
		if ( visibility[ index ] !== undefined && visibility[ index ] !== null ) {
			attributes.metadata = { blockVisibility: visibility[ index ] };
		}
		return { name: 'core/column', attributes };
	} );

describe( 'getBlockGridSpans', () => {
	it.each( cases.map( ( { name, widths, visibility, spans } ) => [ name, widths, visibility, spans ] ) )(
		'%s',
		( _name, widths, visibility, spans ) => {
			expect( getBlockGridSpans( toBlocks( widths, visibility ) ) ).toEqual( spans );
		}
	);

	it( 'treats a column without attributes as auto', () => {
		expect( getBlockGridSpans( [ { name: 'core/column' }, { name: 'core/column' } ] ) ).toEqual( [ 6, 6 ] );
	} );

	it( 'leaves blocks with a non-column child off the grid', () => {
		const blocks = [
			{ name: 'core/column', attributes: { width: '50%' } },
			{ name: 'core/paragraph', attributes: {} },
		];
		expect( getBlockGridSpans( blocks ) ).toBeNull();
	} );
} );
