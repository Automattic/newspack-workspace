/**
 * Internal dependencies
 */
import { getBlockGridSpans, getGridSpans } from './spans';
import cases from '../../../../tests/fixtures/columns-grid-spans.json';

describe( 'getGridSpans', () => {
	it.each( cases.map( ( { name, widths, spans } ) => [ name, widths, spans ] ) )( '%s', ( _name, widths, spans ) => {
		expect( getGridSpans( widths ) ).toEqual( spans );
	} );
} );

describe( 'getBlockGridSpans', () => {
	it( 'reads each column width', () => {
		const blocks = [
			{ name: 'core/column', attributes: { width: '72%' } },
			{ name: 'core/column', attributes: { width: '28%' } },
		];
		expect( getBlockGridSpans( blocks ) ).toEqual( [ 9, 3 ] );
	} );

	it( 'treats a column without a width as auto', () => {
		const blocks = [ { name: 'core/column', attributes: {} }, { name: 'core/column' } ];
		expect( getBlockGridSpans( blocks ) ).toEqual( [ 6, 6 ] );
	} );

	it( 'leaves blocks with a non-column child off the grid', () => {
		const blocks = [
			{ name: 'core/column', attributes: { width: '50%' } },
			{ name: 'core/paragraph', attributes: {} },
		];
		expect( getBlockGridSpans( blocks ) ).toBeNull();
	} );

	it( 'leaves a block without children off the grid', () => {
		expect( getBlockGridSpans( [] ) ).toBeNull();
	} );
} );
