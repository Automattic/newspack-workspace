/**
 * A merge tag bound to a criteria is filled in from the reader data after the
 * page loads, and again whenever that data changes. The value is shown as plain
 * text, so a criteria that returns markup-like text shows those characters
 * literally instead of adding elements to the page.
 */

let mockValue;
jest.mock( '../../criteria/utils', () => ( {
	getCriteria: id => ( 'test_criteria' === id ? { getValue: () => mockValue } : undefined ),
} ) );
jest.mock( '../utils', () => ( {
	domReady: cb => cb(),
} ) );

const runMergeTags = () => {
	const listeners = [];
	const ras = { on: ( event, cb ) => 'data' === event && listeners.push( cb ) };
	window.newspackRAS = [];
	jest.isolateModules( () => require( './index' ) );
	window.newspackRAS.forEach( cb => cb( ras ) );
	return () => listeners.forEach( cb => cb() );
};

describe( 'merge tags', () => {
	beforeEach( () => {
		document.body.innerHTML = '<span class="merge-tag" data-criteria="test_criteria"></span>';
	} );

	it( 'shows a markup-like value as plain text, on load and after a data change', () => {
		mockValue = '<img src="x">';
		const emitData = runMergeTags();
		const mergeTag = document.querySelector( '.merge-tag' );

		expect( mergeTag.textContent ).toBe( '<img src="x">' );
		expect( mergeTag.children ).toHaveLength( 0 );

		mockValue = '<b>2</b>';
		emitData();

		expect( mergeTag.textContent ).toBe( '<b>2</b>' );
		expect( mergeTag.children ).toHaveLength( 0 );
	} );
} );
